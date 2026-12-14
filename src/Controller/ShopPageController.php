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

namespace WSC\SuluSyliusHeadlessBundle\Controller;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Twig\Environment;
use WSC\SuluSyliusHeadlessBundle\Cache\CatalogCacheContext;
use WSC\SuluSyliusHeadlessBundle\Context\ShopContextResolver;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopContextException;
use WSC\SuluSyliusHeadlessBundle\Exception\ShopUnavailableException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiException;
use WSC\SuluSyliusHeadlessBundle\Exception\SyliusApiNotFoundException;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopDeliveredAddress;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopResourceType;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRouteRegistrar;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;
use WSC\SuluSyliusHeadlessBundle\Switcher\CurrentPage;

/**
 * Der gemeinsame Ablauf einer Shop-Seite.
 *
 * Drei Dinge passieren hier, und zwar in dieser Reihenfolge:
 *
 * 1. **Laden.** Kennt der Shop den Code nicht mehr, ist die Seite weg — 404.
 * 2. **Merken.** Die ausgelieferte Adresse wandert in Sulus Route-Tabelle.
 *    Erst dadurch kann eine später geänderte Adresse weiterleiten.
 * 3. **Vergleichen.** Weicht die aufgerufene Adresse von der gültigen ab, wird
 *    dauerhaft umgeleitet. Das deckt beide Fälle mit derselben Zeile ab: einen
 *    veralteten Slug und einen Aufruf ohne die Shop-Seite davor.
 *
 * `$variantCode` ist nur bei einer Variantenadresse gesetzt (#21): Sulu hat
 * sie über {@see \WSC\SuluSyliusHeadlessBundle\Routing\VariantRouteDefaultsProvider}
 * gefunden und `$code` bleibt dabei der Code des **Produkts** — geladen wird
 * also immer dasselbe Produkt, gleich über welche der beiden Adressen. Was
 * sich mit der Variante ändert, entscheidet {@see self::deliveredAddress()}.
 *
 * @template T of object
 */
abstract readonly class ShopPageController
{
    /**
     * So lange soll ein Client warten, bevor er es erneut versucht.
     */
    private const int RETRY_AFTER_SECONDS = 120;

    public function __construct(
        protected ShopRequestContext $requestContext,
        protected ShopContextResolver $contextResolver,
        protected ShopRouteRegistrar $registrar,
        protected ShopUrlGenerator $urls,
        protected Environment $twig,
        protected LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function __invoke(Request $request, string $code, ?string $variantCode = null): Response
    {
        $webspaceKey = $this->requestContext->webspace($request);

        if (null === $webspaceKey) {
            throw new NotFoundHttpException('Zur Anfrage gehört kein Sulu-Webspace.');
        }

        $locale = $request->getLocale();

        try {
            $context = $this->contextResolver->forWebspace($webspaceKey, $locale);
            $subject = $this->load($code, $context);
        } catch (SyliusApiNotFoundException $exception) {
            // Der Shop antwortet und kennt den Eintrag nicht: Die Seite gibt es
            // nicht mehr. Eine Suchmaschine darf sie austragen.
            throw new NotFoundHttpException(
                \sprintf('Der Shop kennt "%s" nicht mehr.', $code),
                $exception,
            );
        } catch (SyliusApiException $exception) {
            // Der Shop ist gerade nicht da — als ShopUnavailableException aus
            // der Kontextauflösung oder als Zeitüberschreitung beim Laden des
            // Eintrags. Das ist etwas anderes als „weg",
            // und es darf **nie** ein 404 werden: Ein 404 lädt Suchmaschinen
            // ein, den halben Katalog auszutragen, weil der Shop fünf Minuten
            // stand.
            throw $this->unavailable($code, $exception);
        } catch (ShopContextException $exception) {
            // Fehlkonfiguration — etwa ein Hostname, zu dem der Shop keinen
            // Channel führt. Für die Besucherin ist die Seite damit genauso
            // vorübergehend unbedienbar; die Ursache im Klartext steht im
            // Protokoll, nicht auf der Seite.
            throw $this->unavailable($code, $exception);
        }

        // Welche Adresse diese Auslieferung "ist": normalerweise die eigene,
        // bei einer Produktseite über eine Variantenadresse deren eigene
        // (#21) — siehe die Klasse dort.
        $address = $this->deliveredAddress($code, $subject, $context, $variantCode);

        // Meldet der Domain-Switcher (#33), welcher Artikel hier gezeigt wird — der Code ist
        // sprachneutral und lässt sich im Zielkanal wiederfinden.
        $request->attributes->set(CurrentPage::REQUEST_ATTRIBUTE, [$this->type()->value, $code]);

        $slugPath = $this->urls->slugPath($address->type, $address->slug, $webspaceKey, $locale);

        $this->registrar->remember($address->type, $address->resourceId, $slugPath, $webspaceKey, $locale);

        // Die gültige Adresse dieser Seite. Sie wird zweimal gebraucht: für die
        // Weiterleitung und im Template als Ausgangspunkt für Canonical und
        // Listenverweise. Sie hier zu bilden ist der Grund, warum kein
        // Unter-Controller den Webspace erneut aus der Anfrage suchen muss.
        $pageUrl = $this->urls->generate($address->type, $address->slug, $webspaceKey, $locale);

        if ($this->requestContext->slug($request) !== $slugPath) {
            return new RedirectResponse($pageUrl, Response::HTTP_MOVED_PERMANENTLY);
        }

        return new Response($this->twig->render($this->template(), [
            'pageUrl' => $pageUrl,
            ...$this->templateVariables($subject, $context, $request, $variantCode),
        ]));
    }

    /**
     * Die Antwort auf eine Störung: 503 mit Bitte um Wiederkommen.
     *
     * `Retry-After` ist kein Schmuck — es sagt Suchmaschinen und Zwischen-
     * speichern, dass die Adresse gültig bleibt und nur gerade nicht bedient
     * werden kann.
     */
    private function unavailable(string $code, \Throwable $exception): ServiceUnavailableHttpException
    {
        $this->logger->error(
            'Shop-Seite "{code}" konnte nicht ausgeliefert werden: {reason}',
            ['code' => $code, 'reason' => $exception->getMessage()],
        );

        return new ServiceUnavailableHttpException(
            self::RETRY_AFTER_SECONDS,
            'Der Shop ist gerade nicht erreichbar.',
            $exception,
        );
    }

    /**
     * @return T
     *
     * @throws SyliusApiNotFoundException
     */
    abstract protected function load(string $code, CatalogCacheContext $context): object;

    /**
     * @param T $subject
     */
    abstract protected function slugOf(object $subject): string;

    /**
     * Die Adresse, die diese Auslieferung gerade "ist".
     *
     * Für Kategorien und für eine Produktseite ohne Variantenauswahl ist das
     * immer die eigene Adresse — deshalb hier als konkrete, nicht als
     * abstrakte Methode: Nur {@see \WSC\SuluSyliusHeadlessBundle\Controller\ProductPageController}
     * überschreibt sie.
     *
     * @param T $subject
     */
    protected function deliveredAddress(
        string $code,
        object $subject,
        CatalogCacheContext $context,
        ?string $variantCode,
    ): ShopDeliveredAddress {
        return new ShopDeliveredAddress($this->type(), $code, $this->slugOf($subject));
    }

    /**
     * @param T $subject
     *
     * @return array<string, mixed>
     */
    abstract protected function templateVariables(
        object $subject,
        CatalogCacheContext $context,
        Request $request,
        ?string $variantCode = null,
    ): array;

    abstract protected function template(): string;

    abstract protected function type(): ShopResourceType;
}
