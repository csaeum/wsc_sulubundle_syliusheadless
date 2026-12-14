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

use WSC\SuluSyliusHeadlessBundle\Routing\ShopResourceType;

/**
 * Was die laufende Seite ist — die Grundlage, ein Gegenstück im Zielkanal zu suchen (#33).
 *
 * Entweder eine Shop-Seite (Produkt oder Kategorie, erkannt am sprachneutralen Code),
 * eine redaktionelle Seite (Ressource von Sulu) oder keins von beiden.
 */
final readonly class CurrentPage
{
    /**
     * Request-Attribut, mit dem eine Shop-Seite ihre Ressource meldet: `[Typ-Wert, Code]`.
     */
    public const string REQUEST_ATTRIBUTE = '_wsc_sylius_resource';

    private function __construct(
        public ?ShopResourceType $shopType,
        public ?string $shopCode,
        public ?string $resourceKey,
        public ?string $resourceId,
    ) {
    }

    public static function shop(ShopResourceType $type, string $code): self
    {
        return new self($type, $code, null, null);
    }

    public static function editorial(string $resourceKey, string $resourceId): self
    {
        return new self(null, null, $resourceKey, $resourceId);
    }

    public static function unknown(): self
    {
        return new self(null, null, null, null);
    }

    public function isShop(): bool
    {
        return null !== $this->shopType && null !== $this->shopCode;
    }

    public function isEditorial(): bool
    {
        return null !== $this->resourceKey && null !== $this->resourceId;
    }
}
