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

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Leert den Zwischenspeicher der Katalogdaten.
 *
 * Gebraucht, wenn im Shop etwas geändert wurde und die Website es sofort zeigen
 * soll, ohne das Ende der Lebensdauer abzuwarten. Betroffen ist nur der eigene
 * Pool — der übrige Sulu-Cache bleibt unangetastet.
 */
#[AsCommand(
    name: 'wsc:sylius:cache:clear',
    description: 'Leert den Zwischenspeicher der Sylius-Katalogdaten',
)]
final class ClearCatalogCacheCommand extends Command
{
    public function __construct(private readonly CacheItemPoolInterface $catalogCache)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->catalogCache->clear()) {
            $io->error('Der Katalog-Zwischenspeicher konnte nicht geleert werden.');

            return Command::FAILURE;
        }

        $io->success('Katalog-Zwischenspeicher geleert. Der nächste Seitenaufruf holt die Daten frisch aus dem Shop.');

        return Command::SUCCESS;
    }
}
