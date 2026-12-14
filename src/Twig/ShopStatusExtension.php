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

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
use WSC\SuluSyliusHeadlessBundle\Context\ShopAvailability;

/**
 * Beantwortet im Template, ob der Shop während dieser Anfrage geantwortet hat.
 *
 * Damit kann ein Block den Unterschied zeigen, den eine leere Liste sonst
 * verschweigt: „hier ist nichts gepflegt" gegen „der Shop ist gerade nicht
 * erreichbar" (#20).
 */
final class ShopStatusExtension extends AbstractExtension
{
    public function __construct(
        private readonly ShopAvailability $availability,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('wsc_sylius_shop_available', $this->available(...)),
        ];
    }

    public function available(): bool
    {
        return $this->availability->isAvailable();
    }
}
