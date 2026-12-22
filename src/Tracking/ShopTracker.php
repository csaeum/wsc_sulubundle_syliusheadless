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

namespace WSC\SuluSyliusHeadlessBundle\Tracking;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Die einzige Verbindung zum walkeros-Bundle (`wsc_sulubundle_walkeros`), und nur in eine Richtung (#68).
 *
 * Das walkeros-Bundle kennt dieses Bundle nicht und bekommt nur einfache Werte. Ist es nicht installiert
 * (`$walker` ist dann `null`, die Service-Referenz ist optional), liefert jede Methode einen leeren Text
 * und das HTML bleibt identisch zu dem ohne Tracking. Das Gleiche gilt bei abgeschaltetem Tagging oder
 * Event — das entscheiden die Funktionen des walkeros-Bundles selbst.
 *
 * Bewusst **kein** Typ auf die Klasse des walkeros-Bundles: Sie existiert nicht überall, und PHPStan
 * soll nicht an einer fehlenden Klasse scheitern.
 *
 * Dieses Bundle fragt keine Einwilligung ab und lädt kein Skript; es gibt nur Attribute aus.
 */
final readonly class ShopTracker
{
    public function __construct(
        private ?object $walker = null,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function isAvailable(): bool
    {
        return null !== $this->walker;
    }

    /**
     * Seitenweite Angaben für den `<body>`.
     *
     * @param array<string, mixed> $extra
     */
    public function globals(array $extra): string
    {
        return $this->call('globals', [$extra]);
    }

    /**
     * Attribute einer Entität samt Aktion, etwa `data-elb="product" data-elb-product="…" data-elbaction="load:view"`.
     *
     * @param array<string, mixed> $data
     */
    public function entity(string $entity, array $data, string $action, string $event): string
    {
        $entityAttributes = $this->call('entity', [$entity, $data, $event]);

        if ('' === $entityAttributes) {
            return '';
        }

        return $entityAttributes . ' ' . $this->call('action', [$action, $event]);
    }

    /**
     * Attribute einer verschachtelten Entität ohne Aktion, etwa eine Position innerhalb von `order`.
     *
     * @param array<string, mixed> $data
     */
    public function child(string $entity, array $data, string $event): string
    {
        return $this->call('entity', [$entity, $data, $event]);
    }

    /**
     * @param list<mixed> $arguments
     */
    private function call(string $method, array $arguments): string
    {
        if (null === $this->walker) {
            return '';
        }

        try {
            $callable = [$this->walker, $method];

            if (!\is_callable($callable)) {
                return '';
            }

            $result = $callable(...$arguments);

            return \is_string($result) ? $result : '';
        } catch (\Throwable $exception) {
            // Eine Seite bricht nie an einem Tracking-Attribut.
            $this->logger->warning('Tracking-Attribut übersprungen ({method}): {reason}', [
                'method' => $method,
                'reason' => $exception->getMessage(),
            ]);

            return '';
        }
    }
}
