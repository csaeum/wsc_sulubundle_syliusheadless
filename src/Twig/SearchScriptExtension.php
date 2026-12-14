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

namespace WSC\SuluSyliusHeadlessBundle\Twig;

use Symfony\Contracts\Service\ResetInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Sorgt dafür, dass das Skript der Sofortsuche nur einmal je Seite ausgeliefert
 * wird.
 *
 * Das Suchformular darf zweimal auf einer Seite stehen — im Kopf und im Inhalt,
 * auf der Suchseite ist das der Normalfall. Beide binden dasselbe Skript ein,
 * und zweimal acht Kilobyte im Quelltext sind zwei Kilobyte zu viel. Der Merker
 * im Skript selbst verhindert nur die doppelte **Ausführung**, nicht die
 * doppelte Übertragung.
 *
 * Twig kann das nicht selbst: Eine Variable, die ein Include setzt, wirkt nicht
 * auf das nächste zurück. Der Zustand gehört deshalb hierher — für die Dauer
 * **einer** Anfrage.
 *
 * `ResetInterface` ist die Versicherung für Betriebsarten, in denen der
 * Container zwischen Anfragen stehen bleibt (FrankenPHP, RoadRunner): Ohne sie
 * bekäme dort nur die erste Seite ihr Skript.
 */
final class SearchScriptExtension extends AbstractExtension implements ResetInterface
{
    private bool $delivered = false;

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('wsc_sylius_search_script_needed', $this->needed(...)),
        ];
    }

    /**
     * Wahr beim ersten Aufruf je Anfrage, danach falsch.
     */
    public function needed(): bool
    {
        if ($this->delivered) {
            return false;
        }

        $this->delivered = true;

        return true;
    }

    public function reset(): void
    {
        $this->delivered = false;
    }
}
