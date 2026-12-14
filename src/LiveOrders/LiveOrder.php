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

namespace WSC\SuluSyliusHeadlessBundle\LiveOrders;

/**
 * Ein Eintrag des Widgets "aktuelle Bestellungen" (#47).
 *
 * Die Anonymisierung geschieht im Shop (`wsc_syliusbundle_suluintegration`, #17). Dieser Typ nimmt
 * deshalb nur diese fünf Werte an und prüft sie: Was die Schnittstelle sonst noch mitschickt, wird
 * hier nicht übernommen und kann nie in eine Vorlage gelangen.
 */
final readonly class LiveOrder
{
    public const array UNITS = ['minutes', 'hours', 'days'];

    private const int MAX_TEXT = 120;

    /**
     * @param 'minutes'|'hours'|'days' $ageUnit
     */
    public function __construct(
        public string $city,
        public string $product,
        public ?string $imageUrl,
        public string $ageUnit,
        public int $ageValue,
    ) {
    }

    /**
     * Liest einen Eintrag der Antwort; unbrauchbare Einträge ergeben null und werden still ausgelassen.
     */
    public static function fromArray(mixed $data): ?self
    {
        if (!\is_array($data) || !\is_array($data['age'] ?? null)) {
            return null;
        }

        $city = self::text($data['city'] ?? null);
        $product = self::text($data['product'] ?? null);
        $unit = $data['age']['unit'] ?? null;
        $value = $data['age']['value'] ?? null;

        if ('' === $city || '' === $product || !\in_array($unit, self::UNITS, true) || !\is_int($value) || $value < 1) {
            return null;
        }

        $image = $data['image'] ?? null;
        $image = \is_string($image) && 1 === \preg_match('#^https?://[^\s"<>]+$#', $image) ? $image : null;

        return new self($city, $product, $image, $unit, $value);
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? \trim(\mb_substr($value, 0, self::MAX_TEXT)) : '';
    }
}
