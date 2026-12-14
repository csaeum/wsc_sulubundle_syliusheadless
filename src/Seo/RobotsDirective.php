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

namespace WSC\SuluSyliusHeadlessBundle\Seo;

/**
 * Die Werte, die im `<meta name="robots">`-Tag einer Shop-Seite stehen dürfen.
 *
 * Nur diese vier, weil sie die einzigen sind, die {@see RobotsResolver} auf
 * jeder Ebene entgegennimmt — Hauptartikel-Attribut und Konfigurationswert
 * gleichermassen. Ein fremder Wert an einer dieser Stellen ist kein Fehler,
 * sondern ein Anhängsel, das übergangen wird (#22), wie ein unbekannter
 * Sortierwert in der Adresse (#20) übergangen wird.
 */
enum RobotsDirective: string
{
    case IndexFollow = 'index,follow';
    case NoIndexFollow = 'noindex,follow';
    case NoIndexNoFollow = 'noindex,nofollow';
    case IndexNoFollow = 'index,nofollow';

    /**
     * Liest einen Wert aus dem Shop-Attribut oder der Bundle-Konfiguration.
     *
     * `null` bedeutet hier ausdrücklich "nichts gesetzt", nicht "ungültig
     * gesetzt" — beides führt zum selben Ergebnis: Die nächste Ebene
     * entscheidet.
     */
    public static function fromValue(mixed $value): ?self
    {
        return \is_string($value) ? self::tryFrom($value) : null;
    }

    /**
     * Darf diese Seite überhaupt in einem Index erscheinen (#23)?
     *
     * Massgeblich ist allein der erste Teil des Werts — `follow` oder
     * `nofollow` entscheidet nur, ob Verweisen auf der Seite gefolgt wird,
     * nicht, ob die Seite selbst gelistet werden soll.
     */
    public function isIndexable(): bool
    {
        return self::IndexFollow === $this || self::IndexNoFollow === $this;
    }
}
