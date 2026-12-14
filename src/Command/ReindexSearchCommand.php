<?php

/*
 * This file is part of WSC_SuluBundle_SyliusHeadless.
 *
 * (c) Christian Säum <Christian.Saeum@Web-SEO-Consulting.eu> - Web-SEO-Consulting.eu
 *
 * This source file is subject to the GNU Affero General Public License v3
 * that is bundled with this source code in the file LICENSE.
 */

declare(strict_types=1);

namespace WSC\SuluSyliusHeadlessBundle\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\SearchIndexException;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Search\Indexer\ContentIndexer;
use WSC\SuluSyliusHeadlessBundle\Search\Indexer\ProductIndexer;
use WSC\SuluSyliusHeadlessBundle\Search\IndexManager;
use WSC\SuluSyliusHeadlessBundle\Search\OpenSearchClient;
use WSC\SuluSyliusHeadlessBundle\Search\SearchTarget;
use WSC\SuluSyliusHeadlessBundle\Search\SearchTargets;

/**
 * Baut die Suchindizes neu auf.
 *
 * Für jedes Ziel: neuen Index anlegen, füllen, **erst dann** den Alias
 * umhängen. Scheitert der Lauf — Shop nicht erreichbar, Dokument abgelehnt —,
 * bleibt die Suche unverändert auf dem alten Stand; der halbfertige Index wird
 * wieder entfernt.
 *
 * Gefüllt wird mit Produkten aus dem Shop **und** den Sulu-Inhalten derselben
 * Sprache. `--only` grenzt das auf eine der beiden Quellen ein — der Ablauf
 * bleibt derselbe, damit niemand den Alias von Hand umhängen muss.
 */
#[AsCommand(
    name: 'wsc:sylius:search:reindex',
    description: 'Baut die Suchindizes neu auf und schaltet sie nach dem Füllen scharf',
)]
final class ReindexSearchCommand extends Command
{
    private const string ONLY_PRODUCTS = 'products';

    private const string ONLY_CONTENT = 'content';

    public function __construct(
        private readonly OpenSearchClient $client,
        private readonly IndexManager $indexManager,
        private readonly ProductIndexer $productIndexer,
        private readonly ContentIndexer $contentIndexer,
        private readonly SearchTargets $targets,
        private readonly ShopContextResolver $contextResolver,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('webspace', null, InputOption::VALUE_REQUIRED, 'Nur diesen Sulu-Webspace')
            ->addOption('locale', null, InputOption::VALUE_REQUIRED, 'Nur diese Sulu-Sprache, etwa de')
            ->addOption('keep-old', null, InputOption::VALUE_NONE, 'Abgelösten Index stehen lassen')
            ->addOption(
                'only',
                null,
                InputOption::VALUE_REQUIRED,
                \sprintf('Nur eine Quelle: %s oder %s', self::ONLY_PRODUCTS, self::ONLY_CONTENT),
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->client->isConfigured()) {
            $io->error(
                'Für den Suchindex ist keine Adresse hinterlegt. Sie gehört unter '
                . '"wsc_sulu_sylius_headless.search.base_url" und wird aus einer '
                . 'Umgebungsvariablen gelesen, etwa http://opensearch:9200.',
            );

            return Command::FAILURE;
        }

        $keepOld = true === $input->getOption('keep-old');
        $only = $this->stringOption($input, 'only');

        if (null !== $only && !\in_array($only, [self::ONLY_PRODUCTS, self::ONLY_CONTENT], true)) {
            $io->error(\sprintf(
                'Unbekannte Quelle "%s". Möglich sind "%s" und "%s"; ohne Angabe wird beides aufgenommen.',
                $only,
                self::ONLY_PRODUCTS,
                self::ONLY_CONTENT,
            ));

            return Command::FAILURE;
        }

        $rows = [];

        try {
            $targets = $this->targets->select(
                $this->stringOption($input, 'webspace'),
                $this->stringOption($input, 'locale'),
            );
        } catch (SearchIndexException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        foreach ($targets as $target) {
            $result = $this->rebuild($target, $io, $output, $keepOld, $only);

            if (null === $result) {
                return Command::FAILURE;
            }

            $rows[] = $result;
        }

        $io->table(['Ziel', 'Index', 'Produkte', 'Inhalte', 'Dauer'], $rows);
        $io->success(null === $only
            ? 'Neuaufbau abgeschlossen. Die Aliase zeigen auf die neuen Indizes.'
            : 'Aktualisierung abgeschlossen. Die Aliase blieben unverändert.');

        return Command::SUCCESS;
    }

    /**
     * Baut einen Index neu auf — oder frischt eine Quelle im laufenden auf.
     *
     * **Mit `--only` wird nicht neu gebaut.** Ein Neuaufbau, der nur eine
     * Quelle schreibt, ergäbe einen Index ohne die andere; beim Ausprobieren
     * waren nach `--only=content` prompt alle Produkte verschwunden.
     * Geschrieben wird deshalb in den Index, auf den der Alias bereits zeigt —
     * gleiche Kennung, gleiches Dokument, also überschreibt der Lauf sauber.
     *
     * @return array{string, string, int|string, int|string, string}|null null, wenn der Lauf gescheitert ist
     */
    private function rebuild(
        SearchTarget $target,
        SymfonyStyle $io,
        OutputInterface $output,
        bool $keepOld,
        ?string $only,
    ): ?array {
        $io->section($target->describe());
        $startedAt = \microtime(true);
        $fresh = null;
        $published = false;

        try {
            $context = $this->contextResolver->forWebspace($target->webspaceKey, $target->suluLocale);

            if (null === $only) {
                $index = $fresh = $this->indexManager->create($target);
            } else {
                $index = $this->liveIndex($target);
            }

            $verbose = $output->isVerbose();

            $productProgress = static function (int $done, int $total) use ($io): void {
                $io->text(\sprintf('Produkte: %d von %d', $done, $total));
            };

            $contentProgress = static function (int $done) use ($io): void {
                $io->text(\sprintf('Inhalte: %d', $done));
            };

            $products = self::ONLY_CONTENT === $only
                ? null
                : $this->productIndexer->index($index, $context, $verbose ? $productProgress : null);

            $contents = self::ONLY_PRODUCTS === $only
                ? null
                : $this->contentIndexer->index($index, $target, $verbose ? $contentProgress : null);

            $replaced = null !== $fresh ? $this->indexManager->publish($target, $fresh, !$keepOld) : [];
            $published = true;
        } catch (SearchIndexException | ShopContextException | SyliusApiException $exception) {
            $io->error($exception->getMessage());

            return null;
        } finally {
            // Auch bei einer Ausnahme, mit der hier niemand gerechnet hat: Ein
            // angelegter, aber nie scharf geschalteter Index bliebe sonst als
            // Leiche stehen. Beim Ausprobieren ist genau das passiert, als
            // Sulu beim Laden der Inhalte abbrach.
            if (!$published) {
                $this->discard($fresh, $io);
            }
        }

        $io->text(\sprintf(
            '%s in %s geschrieben%s.',
            \implode(' und ', \array_filter([
                null !== $products ? $products . ' Produkte' : null,
                null !== $contents ? $contents . ' Inhalte' : null,
            ])),
            $index,
            [] === $replaced ? '' : ', abgelöst: ' . \implode(', ', $replaced),
        ));

        return [
            $target->describe(),
            $index,
            $products ?? '–',
            $contents ?? '–',
            \sprintf('%.1f s', \microtime(true) - $startedAt),
        ];
    }

    /**
     * Der Index, auf den der Alias dieses Ziels zeigt.
     *
     * @throws SearchIndexException
     */
    private function liveIndex(SearchTarget $target): string
    {
        $indices = $this->indexManager->liveIndices($target);

        if ([] === $indices) {
            throw new SearchIndexException(\sprintf(
                'Für %s gibt es noch keinen Index, in den geschrieben werden könnte. '
                . 'Einmal ohne "--only" laufen lassen — dabei entsteht er.',
                $target->describe(),
            ));
        }

        return $indices[0];
    }

    /**
     * Entfernt den halbfertigen Index nach einem Abbruch.
     *
     * Der Alias wurde noch nicht umgehängt — er bleibt also unberührt, und die
     * Suche läuft auf dem alten Stand weiter. Scheitert auch das Aufräumen,
     * bleibt ein verwaister Index stehen; das ist eine Zeile in `_cat/indices`
     * und keinen zweiten Fehlerpfad wert.
     */
    private function discard(?string $index, SymfonyStyle $io): void
    {
        if (null === $index) {
            return;
        }

        try {
            $this->client->deleteIndex($index);
            $io->text(\sprintf('Der halbfertige Index %s wurde entfernt; der Alias blieb unverändert.', $index));
        } catch (SearchIndexException $exception) {
            $io->warning(\sprintf('Der Index %s blieb stehen: %s', $index, $exception->getMessage()));
        }
    }

    private function stringOption(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);

        return \is_string($value) && '' !== $value ? $value : null;
    }
}
