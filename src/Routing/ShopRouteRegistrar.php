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

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sulu\Route\Domain\Model\Route;
use Sulu\Route\Domain\Repository\RouteRepositoryInterface;

/**
 * Merkt sich ausgelieferte Shop-Adressen in Sulus Route-Tabelle.
 *
 * Damit löst sich die Aufgabe, die Sylius selbst nicht löst: Der Shop führt
 * **keine** Slug-Historie — ein geänderter Slug ist dort sofort unbekannt.
 * Sulu dagegen bringt beides mit: Wird der Slug eines Eintrags geändert, legt
 * `RouteChangedUpdater` die Historie an, und `RouteHistoryDefaultsProvider`
 * beantwortet die alte Adresse ab dann mit einer dauerhaften Weiterleitung.
 *
 * Gemerkt wird erst beim Ausliefern, nicht beim Auflösen: Was jemand anfragt,
 * ist nicht der Rede wert — was tatsächlich als Seite erschienen ist, schon.
 *
 * Gespeichert werden **nur** Adresse und Code. Name, Preis und Bild bleiben
 * beim Shop; die Regel aus Projekt.md gilt unverändert.
 */
final readonly class ShopRouteRegistrar
{
    public function __construct(
        private RouteRepositoryInterface $routes,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Hält fest, unter welcher Adresse ein Code erreichbar ist.
     *
     * Der Rückgabewert sagt, ob sich etwas geändert hat — der Aufrufer kann
     * daraufhin auf die neue Adresse umleiten.
     */
    public function remember(
        ShopResourceType $type,
        string $code,
        string $slug,
        string $webspaceKey,
        string $locale,
    ): bool {
        try {
            $known = $this->routes->findOneBy([
                'resourceKey' => $type->value,
                'resourceId' => $code,
                'locale' => $locale,
                'webspace' => $webspaceKey,
            ]);

            if (null === $known) {
                return $this->create($type, $code, $slug, $webspaceKey, $locale);
            }

            if ($known->getSlug() === $slug) {
                return false;
            }

            $this->clearOwnHistory($type, $code, $slug, $webspaceKey, $locale);

            // Der Slug im Shop hat sich geändert. Das Ändern des Eintrags ist
            // zugleich die Weiterleitung: Sulu schreibt die alte Adresse in
            // die Historie.
            $known->setSlug($slug);
            $this->entityManager->flush();

            $this->logger->info(
                'Adresse für {type} "{code}" ist jetzt "{slug}"; die bisherige leitet dorthin weiter.',
                ['type' => $type->value, 'code' => $code, 'slug' => $slug],
            );

            return true;
        } catch (\Throwable $exception) {
            // Eine Seite darf nicht daran scheitern, dass ihre Adresse nicht
            // vermerkt werden konnte.
            $this->logger->error(
                'Adresse "{slug}" konnte nicht vermerkt werden: {reason}',
                ['slug' => $slug, 'reason' => $exception->getMessage()],
            );

            return false;
        }
    }

    private function create(
        ShopResourceType $type,
        string $code,
        string $slug,
        string $webspaceKey,
        string $locale,
    ): bool {
        $this->clearOwnHistory($type, $code, $slug, $webspaceKey, $locale);

        $occupied = $this->routes->findOneBy([
            'slug' => $slug,
            'locale' => $locale,
            'webspaceOrNull' => $webspaceKey,
        ]);

        if (null !== $occupied) {
            // Die Adresse gehört bereits etwas anderem — einer redaktionellen
            // Seite oder einem anderen Artikel. Sie zu übernehmen würde diese
            // Seite unerreichbar machen.
            return false;
        }

        $this->routes->add(new Route($type->value, $code, $locale, $slug, $webspaceKey));
        $this->entityManager->flush();

        return false;
    }

    /**
     * Räumt eine frühere Weiterleitung auf die jetzt wieder gültige Adresse weg.
     *
     * Der Fall tritt auf, sobald jemand im Shop einen Slug ändert und später
     * zurücknimmt: Die Adresse steht dann noch als Historie in der Tabelle, und
     * die Eindeutigkeit von Webspace, Sprache und Slug lässt den Eintrag nicht
     * dorthin zurückkehren. Ohne dieses Aufräumen bliebe eine Weiterleitung
     * stehen, die im Kreis zeigt — am laufenden System genau so aufgetreten.
     *
     * Entfernt wird ausschliesslich die eigene Historie: ein Eintrag, der auf
     * eben dieses Produkt oder diese Kategorie verweist. Fremde Adressen bleiben
     * unangetastet.
     */
    private function clearOwnHistory(
        ShopResourceType $type,
        string $code,
        string $slug,
        string $webspaceKey,
        string $locale,
    ): void {
        $existing = $this->routes->findOneBy([
            'slug' => $slug,
            'locale' => $locale,
            'webspaceOrNull' => $webspaceKey,
        ]);

        if (null === $existing
            || Route::HISTORY_RESOURCE_KEY !== $existing->getResourceKey()
            || $existing->getResourceId() !== $type->value . '::' . $code
        ) {
            return;
        }

        $this->routes->remove($existing);
        $this->entityManager->flush();

        $this->logger->info(
            'Frühere Weiterleitung von "{slug}" entfernt: Die Adresse gilt wieder selbst.',
            ['slug' => $slug],
        );
    }
}
