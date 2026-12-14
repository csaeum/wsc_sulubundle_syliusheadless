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

namespace WSC\SuluSyliusHeadlessBundle\Switcher;

/**
 * Ein Ziel, wie die Auswahl es zeigt: Eintrag, Adresse und ob es die Entsprechung der Seite ist.
 *
 * `exact` ist `false`, wenn nur die Startseite des Ziels gefunden wurde. Das Template kann
 * das ausweisen — die Besucherin soll nicht überrascht sein, dass sie nicht auf derselben Seite landet.
 */
final readonly class SwitchTarget
{
    public function __construct(
        public DomainEntry $entry,
        public string $url,
        public bool $exact,
    ) {
    }
}
