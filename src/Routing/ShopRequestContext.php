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

namespace WSC\SuluSyliusHeadlessBundle\Routing;

use Sulu\Component\Webspace\Analyzer\Attributes\RequestAttributes;
use Sulu\Component\Webspace\PortalInformation;
use Sulu\Route\Domain\Value\RequestAttributeEnum;
use Symfony\Component\HttpFoundation\Request;

/**
 * Liest Webspace und Pfad aus einer Website-Anfrage.
 *
 * Beides setzt Sulu bereits vor dem Routing. Wichtig ist der **Slug**: Er ist
 * der Pfad ohne Sprach- und Portalpräfix. Wer stattdessen die URL zerschneidet,
 * baut ein Bundle, das in einem Webspace mit `/de/`-Präfix falsch rechnet.
 *
 * Der zweite Weg über `_sulu` ist der Rückfall für den Fall, dass Sulus
 * eigener Route-Loader die Attribute noch nicht gesetzt hat — er macht es an
 * genau derselben Stelle und aus derselben Quelle.
 */
final readonly class ShopRequestContext
{
    public function webspace(Request $request): ?string
    {
        $webspace = $request->attributes->get(RequestAttributeEnum::WEBSPACE->value);

        if (\is_string($webspace)) {
            return $webspace;
        }

        $portalInformation = $this->suluAttribute($request, 'portalInformation');

        return $portalInformation instanceof PortalInformation ? $portalInformation->getWebspaceKey() : null;
    }

    public function slug(Request $request): ?string
    {
        $slug = $request->attributes->get(RequestAttributeEnum::SLUG->value);

        if (\is_string($slug)) {
            return $slug;
        }

        $resourceLocator = $this->suluAttribute($request, 'resourceLocator');

        return \is_string($resourceLocator) ? $resourceLocator : null;
    }

    private function suluAttribute(Request $request, string $name): mixed
    {
        $sulu = $request->attributes->get('_sulu');

        return $sulu instanceof RequestAttributes ? $sulu->getAttribute($name) : null;
    }
}
