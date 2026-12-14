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
use WSC\SuluSyliusHeadlessBundle\Exception\SearchIndexException;
use WSC\SuluSyliusHeadlessBundle\Search\IndexManager;
use WSC\SuluSyliusHeadlessBundle\Search\IndexSchema;
use WSC\SuluSyliusHeadlessBundle\Search\OpenSearchClient;
use WSC\SuluSyliusHeadlessBundle\Search\SearchTargets;

/**
 * Richtet die Suchindizes ein: einen je Webspace und Sprache.
 *
 * Legt zu jedem Ziel einen neuen Index an und lässt den Alias darauf zeigen.
 * Der bisherige Index wird dabei abgelöst und entfernt — der Index ist ein
 * abgeleiteter Zwischenspeicher, er lässt sich jederzeit neu füllen.
 *
 * Gefüllt wird hier nichts; das tun die Indexer aus #58, Schritt 3 und 4.
 */
#[AsCommand(
    name: 'wsc:sylius:search:index-create',
    description: 'Legt die Suchindizes an und lässt die Aliase darauf zeigen',
)]
final class CreateSearchIndexCommand extends Command
{
    public function __construct(
        private readonly OpenSearchClient $client,
        private readonly IndexManager $indexManager,
        private readonly SearchTargets $targets,
        private readonly IndexSchema $schema,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('webspace', null, InputOption::VALUE_REQUIRED, 'Nur diesen Sulu-Webspace')
            ->addOption('locale', null, InputOption::VALUE_REQUIRED, 'Nur diese Sulu-Sprache, etwa de')
            ->addOption('keep-old', null, InputOption::VALUE_NONE, 'Abgelöste Indizes stehen lassen');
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

        $webspace = $this->stringOption($input, 'webspace');
        $locale = $this->stringOption($input, 'locale');
        $keepOld = true === $input->getOption('keep-old');

        try {
            $version = $this->client->info()['version'] ?? null;
            $io->text(\sprintf(
                'Suchindex unter %s%s',
                (string) $this->client->baseUrl(),
                \is_array($version) && \is_scalar($version['number'] ?? null)
                    ? ', OpenSearch ' . $version['number']
                    : '',
            ));

            $rows = [];

            foreach ($this->targets->select($webspace, $locale) as $target) {
                $index = $this->indexManager->create($target);
                $replaced = $this->indexManager->publish($target, $index, !$keepOld);

                $rows[] = [
                    $target->describe(),
                    $this->indexManager->aliasFor($target),
                    $index,
                    $this->schema->analyzerFor($target->suluLocale),
                    [] === $replaced ? '–' : \implode(', ', $replaced),
                ];
            }
        } catch (SearchIndexException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        $io->table(['Ziel', 'Alias', 'Index', 'Analyzer', $keepOld ? 'abgelöst' : 'abgelöst und gelöscht'], $rows);
        $io->success(\sprintf(
            '%d Index/Indizes angelegt. Gefüllt werden sie von den Indexern; bis dahin findet die Suche nichts.',
            \count($rows),
        ));

        return Command::SUCCESS;
    }

    /**
     * Konsolenoptionen sind laut Symfony `mixed`; PHPStan Level 8 verlangt die
     * Prüfung, und ein leerer Wert soll wie „nicht angegeben" wirken.
     */
    private function stringOption(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);

        return \is_string($value) && '' !== $value ? $value : null;
    }
}
