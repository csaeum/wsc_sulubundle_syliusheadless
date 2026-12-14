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

namespace WSC\SuluSyliusHeadlessBundle\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use WSC\SuluSyliusHeadlessBundle\WSCSuluSyliusHeadlessBundle;

/**
 * Prüft, dass die Bundle-Konfiguration im Container ankommt und eine
 * Fehlkonfiguration früh und verständlich scheitert.
 *
 * Die Tests bauen nur den Container und brauchen weder einen laufenden
 * Sylius-Shop noch eine Datenbank.
 */
#[CoversClass(WSCSuluSyliusHeadlessBundle::class)]
final class BundleConfigurationTest extends TestCase
{
    public function testConfigurationIsAvailableAsContainerParameters(): void
    {
        $container = $this->buildContainer([
            'api' => [
                'base_url' => 'https://shop.example.com/api/v2/shop',
                'timeout' => 2.5,
                'max_duration' => 7.5,
            ],
            'channels' => [
                'website' => [
                    'channel_code' => 'FASHION_WEB',
                    'locales' => ['de' => 'de_DE'],
                ],
            ],
        ]);

        self::assertSame(
            'https://shop.example.com/api/v2/shop',
            $container->getParameter('wsc_sulu_sylius_headless.api.base_url'),
        );
        self::assertSame(2.5, $container->getParameter('wsc_sulu_sylius_headless.api.timeout'));
        self::assertSame(7.5, $container->getParameter('wsc_sulu_sylius_headless.api.max_duration'));
        self::assertSame(
            [
                'website' => [
                    'channel_code' => 'FASHION_WEB',
                    'locales' => ['de' => 'de_DE'],
                    // Ohne Angabe keine globale Voreinstellung; die
                    // eingebaute Voreinstellung von RobotsResolver entscheidet
                    // dann allein (#22).
                    'robots_default' => null,
                    // Ohne Angabe bleibt der Adress-Abschnitt leer; die
                    // Standard-Marker entstehen erst beim Lesen (#16).
                    'routes' => ['product' => [], 'category' => [], 'search' => [], 'cart' => []],
                ],
            ],
            $container->getParameter('wsc_sulu_sylius_headless.channels'),
        );
    }

    public function testTimeoutsFallBackToDefaults(): void
    {
        $container = $this->buildContainer([
            'api' => ['base_url' => 'https://shop.example.com/api/v2/shop'],
        ]);

        self::assertSame(5.0, $container->getParameter('wsc_sulu_sylius_headless.api.timeout'));
        self::assertSame(10.0, $container->getParameter('wsc_sulu_sylius_headless.api.max_duration'));
        self::assertFalse($container->getParameter('wsc_sulu_sylius_headless.api.debug'));
        self::assertSame(1000.0, $container->getParameter('wsc_sulu_sylius_headless.api.slow_call_ms'));
        self::assertSame([], $container->getParameter('wsc_sulu_sylius_headless.channels'));
        self::assertSame(24, $container->getParameter('wsc_sulu_sylius_headless.catalog.items_per_page'));
    }

    public function testThePageSizeOfACategoryIsConfigurable(): void
    {
        $container = $this->buildContainer([
            'api' => ['base_url' => 'https://shop.example.com/api/v2/shop'],
            'catalog' => ['items_per_page' => 12],
        ]);

        self::assertSame(12, $container->getParameter('wsc_sulu_sylius_headless.catalog.items_per_page'));
    }

    public function testSearchIsOffWithoutAnAddressButKeepsItsDefaults(): void
    {
        // Ohne Adresse ist die Suche nicht eingerichtet. Das ist ein gültiger
        // Zustand: Der Katalog kommt ohne Index aus (#58).
        $container = $this->buildContainer([
            'api' => ['base_url' => 'https://shop.example.com/api/v2/shop'],
        ]);

        self::assertNull($container->getParameter('wsc_sulu_sylius_headless.search.base_url'));
        self::assertSame('wsc_search', $container->getParameter('wsc_sulu_sylius_headless.search.index_prefix'));
        self::assertSame(
            ['de' => 'german', 'en' => 'english'],
            $container->getParameter('wsc_sulu_sylius_headless.search.analyzers'),
        );
    }

    public function testSearchSettingsReachTheContainer(): void
    {
        $container = $this->buildContainer([
            'api' => ['base_url' => 'https://shop.example.com/api/v2/shop'],
            'search' => [
                'base_url' => 'http://opensearch:9200',
                'index_prefix' => 'kunde_a',
                'timeout' => 1.5,
                'max_duration' => 30.0,
                'analyzers' => ['de' => 'german'],
            ],
        ]);

        self::assertSame('http://opensearch:9200', $container->getParameter('wsc_sulu_sylius_headless.search.base_url'));
        self::assertSame('kunde_a', $container->getParameter('wsc_sulu_sylius_headless.search.index_prefix'));
        self::assertSame(1.5, $container->getParameter('wsc_sulu_sylius_headless.search.timeout'));
        self::assertSame(30.0, $container->getParameter('wsc_sulu_sylius_headless.search.max_duration'));
        self::assertSame(['de' => 'german'], $container->getParameter('wsc_sulu_sylius_headless.search.analyzers'));
    }

    public function testDomainGroupsReachTheContainerWithDefaults(): void
    {
        $container = $this->buildContainer([
            'api' => ['base_url' => 'https://shop.example.com/api/v2/shop'],
            'domain_groups' => [
                'dach' => ['entries' => [
                    'de' => ['webspace' => 'shop_de', 'locale' => 'de', 'channel_code' => 'DE_WEB'],
                ]],
            ],
        ]);

        self::assertSame(
            [
                'dach' => ['entries' => [
                    'de' => [
                        'webspace' => 'shop_de',
                        'locale' => 'de',
                        'channel_code' => 'DE_WEB',
                        'country' => null,
                        'label' => null,
                        'api_base_url' => null,
                        'enabled' => true,
                    ],
                ]],
            ],
            $container->getParameter('wsc_sulu_sylius_headless.domain_groups'),
        );
    }

    public function testWithoutDomainGroupsTheParameterIsEmpty(): void
    {
        $container = $this->buildContainer(['api' => ['base_url' => 'https://shop.example.com/api/v2/shop']]);

        self::assertSame([], $container->getParameter('wsc_sulu_sylius_headless.domain_groups'));
    }

    public function testTheSameWebspaceAndLocaleInTwoGroupsFails(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('shop_de/de');

        $this->buildContainer([
            'api' => ['base_url' => 'https://shop.example.com/api/v2/shop'],
            'domain_groups' => [
                'a' => ['entries' => ['x' => ['webspace' => 'shop_de', 'locale' => 'de', 'channel_code' => 'DE_WEB']]],
                'b' => ['entries' => ['y' => ['webspace' => 'shop_de', 'locale' => 'de', 'channel_code' => 'DE_WEB']]],
            ],
        ]);
    }

    public function testMissingBaseUrlFailsWithAnExplicitMessage(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessageMatches('/wsc_sulu_sylius_headless\.api\.base_url/');

        // Ohne jede Konfiguration wird der Knoten "api" nie erzeugt, deshalb greift
        // isRequired() im Schema nicht — die Prüfung in loadExtension() muss es auffangen.
        $this->buildContainer([]);
    }

    /**
     * Baut den Container mit dem Bundle und der übergebenen Konfiguration.
     *
     * @param array<string, mixed> $config
     */
    private function buildContainer(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();

        // AbstractBundle lädt die Dienste über einen ContainerConfigurator, der die
        // Kernel-Parameter voraussetzt. Ausserhalb eines Kernels müssen sie gesetzt werden.
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.debug', true);
        $container->setParameter('kernel.project_dir', \dirname(__DIR__, 2));
        $container->setParameter('kernel.build_dir', \sys_get_temp_dir());

        $bundle = new WSCSuluSyliusHeadlessBundle();

        $extension = $bundle->getContainerExtension();
        self::assertNotNull($extension);

        $container->registerExtension($extension);
        $container->loadFromExtension($extension->getAlias(), $config);
        $container->getCompilerPassConfig()->setRemovingPasses([]);
        $container->compile();

        return $container;
    }
}
