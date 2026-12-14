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

namespace WSC\SuluSyliusHeadlessBundle\Tests\Twig;

/**
 * Ersatz für die Twig-Erweiterung des walkeros-Bundles (#68): gleiche Methoden, einfache Ausgabe,
 * und er merkt sich jeden Aufruf. Das echte Bundle ist in dieser Test-Umgebung nicht installiert.
 */
final class FakeWalker
{
    /** @var list<array{entity: string, data: array<string, mixed>, event: ?string}> */
    public array $entities = [];

    /** @var list<array{action: string, event: ?string}> */
    public array $actions = [];

    public bool $throw = false;

    /**
     * @param array<string, mixed> $data
     */
    public function entity(string $entity, array $data = [], ?string $event = null): string
    {
        if ($this->throw) {
            throw new \InvalidArgumentException('kaputt');
        }

        $this->entities[] = ['entity' => $entity, 'data' => $data, 'event' => $event];

        return \sprintf('data-elb="%s" data-elb-%s="%s"', $entity, $entity, \json_encode($data, \JSON_THROW_ON_ERROR));
    }

    public function action(string $action, ?string $event = null): string
    {
        $this->actions[] = ['action' => $action, 'event' => $event];

        return \sprintf('data-elbaction="%s"', $action);
    }

    /**
     * @param array<string, mixed> $extra
     */
    public function globals(array $extra = []): string
    {
        return \sprintf('data-elbglobals="%s"', \json_encode($extra, \JSON_THROW_ON_ERROR));
    }
}
