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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use WSC\SuluSyliusHeadlessBundle\Exception\SearchIndexException;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;
use WSC\SuluSyliusHeadlessBundle\Search\Page\Searcher;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchQuery;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchQueryFactory;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchResults;

/**
 * Die Suchseite.
 *
 * Erbt bewusst **nicht** von {@see ShopPageController}: Dessen Ablauf dreht
 * sich um einen Eintrag aus dem Shop — laden, Adresse merken, auf die
 * kanonische Adresse umleiten. Die Suche hat keinen Eintrag, ihre Adresse
 * steht in der Konfiguration, und gemerkt werden müsste dort nichts.
 *
 * Vier Ausgänge, und jeder ist ein eigener Zustand mit eigener Auskunft:
 *
 * 1. **Ohne Eingabe** — 200 mit dem Formular. Der Normalfall beim ersten
 *    Aufruf, kein Fehler.
 * 2. **Eingabe zu kurz** — 200 mit dem Hinweis, was fehlt.
 * 3. **Nichts gefunden** — 200. Eine leere Trefferliste ist eine Antwort.
 * 4. **Index nicht erreichbar** — **503**. Hier wird bewusst nicht so getan,
 *    als gäbe es nichts: Ein Ausfall als „keine Treffer" auszugeben ist die
 *    eine Auskunft, die niemand überprüfen kann. 503 hält ausserdem
 *    Suchmaschinen davon ab, die Störung als Inhalt zu übernehmen.
 */
final readonly class SearchPageController
{
    public function __construct(
        private ShopRequestContext $requestContext,
        private ShopUrlGenerator $urls,
        private SearchQueryFactory $queries,
        private Searcher $searcher,
        private Environment $twig,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $query = $this->queries->fromRequest($request);
        $webspaceKey = $this->requestContext->webspace($request);
        $locale = $request->getLocale();

        // Die Adresse der Seite selbst — Ausgangspunkt für das Formular und
        // für die Verweise der Seitennavigation. Sie hier zu bilden erspart
        // dem Template jedes Wissen über Webspace und Präfix.
        $pageUrl = $this->urls->forSearch($webspaceKey, $locale);

        // Auch die Adresse der Sofortsuche kennt die Seite bereits; das
        // Formular muss sie dann nicht erneut über den Webspace auflösen.
        $suggestUrl = $this->urls->forSuggest($webspaceKey, $locale);

        $results = null;
        $unavailable = false;

        if ($query->hasTerm() && null !== $webspaceKey) {
            try {
                $results = $this->searcher->search($query, $webspaceKey, $locale);
            } catch (SearchIndexException $exception) {
                // Protokolliert wird die Störung, angezeigt wird sie als
                // solche. Der Suchbegriff gehört mit ins Protokoll: Ohne ihn
                // lässt sich später nicht nachvollziehen, was nicht ging.
                $this->logger->error(
                    'Die Suche nach "{term}" konnte nicht ausgeführt werden: {reason}',
                    ['term' => $query->term, 'reason' => $exception->getMessage()],
                );

                $unavailable = true;
            }
        }

        return new Response(
            $this->twig->render('@WSCSuluSyliusHeadless/pages/search.html.twig', [
                'pageUrl' => $pageUrl,
                'suggestUrl' => $suggestUrl,
                'query' => $query,
                'results' => $results ?? SearchResults::of([]),
                'unavailable' => $unavailable,
                // Aus der Klasse, nicht als Zahl im Template: Die Grenze steht
                // an einer Stelle und der Hinweistext nennt genau sie.
                'minimumTermLength' => SearchQuery::MINIMUM_TERM_LENGTH,
            ]),
            $unavailable ? Response::HTTP_SERVICE_UNAVAILABLE : Response::HTTP_OK,
        );
    }
}
