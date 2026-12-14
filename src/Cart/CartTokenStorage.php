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

namespace WSC\SuluSyliusHeadlessBundle\Cart;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Hält den Order-Token des Besuchers in der Sulu-Session.
 *
 * Der Token ist je Channel getrennt abgelegt: Ein Token gilt nur in dem Channel,
 * in dem der Warenkorb entstand, und ein Besucher kann über mehrere Domains
 * (Phase 7) mehrere Warenkörbe haben.
 *
 * Ohne Anfrage oder ohne Session (Konsole, Tests) liest man nichts und schreibt
 * man nichts — das ist kein Fehler.
 */
class CartTokenStorage
{
    private const string KEY_PREFIX = 'wsc_sylius_headless.cart_token.';

    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    public function get(string $channelCode): ?string
    {
        $session = $this->session();
        if (null === $session) {
            return null;
        }

        $value = $session->get(self::KEY_PREFIX . $channelCode);

        return \is_string($value) && '' !== $value ? $value : null;
    }

    public function set(string $channelCode, string $token): void
    {
        $this->session()?->set(self::KEY_PREFIX . $channelCode, $token);
    }

    public function remove(string $channelCode): void
    {
        $this->session()?->remove(self::KEY_PREFIX . $channelCode);
    }

    private function session(): ?SessionInterface
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request || !$request->hasSession()) {
            return null;
        }

        return $request->getSession();
    }
}
