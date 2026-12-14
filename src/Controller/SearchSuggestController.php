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
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use WSC\SuluSyliusHeadlessBundle\Exception\SearchIndexException;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopUrlGenerator;
use WSC\SuluSyliusHeadlessBundle\Search\Page\Searcher;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchHit;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchQuery;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchQueryFactory;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchResultGroup;
use WSC\SuluSyliusHeadlessBundle\Search\Page\SearchResultUrls;
use WSC\SuluSyliusHeadlessBundle\Search\SearchGroup;

/**
 * Die Sofortsuche: wenige Treffer als JSON, während jemand tippt (#60).
 *
 * Bedient dieselbe Suche wie die Seite, nur mit kleinerer Trefferzahl. Was hier
 * **nicht** passiert, ist ebenso wichtig:
 *
 * - **Kein Cache.** Suchbegriffe sind ein langer Schwanz aus Einzelfällen; ein
 *   Zwischenspeicher träfe fast nie und hielte dafür Tippfehler fest.
 * - **Kein Fehler im Seitenkopf.** Ist der Index gestört, kommt `503` mit einer
 *   leeren Liste zurück. Das Skript blendet das Overlay dann einfach nicht ein
 *   — das Formular bleibt bedienbar, die Seite unberührt.
 * - **Keine zweite Suchlogik.** Gewichtung, Filter und Ausschnitt stammen aus
 *   `IndexSchema`, wie bei der Ergebnisseite.
 *
 * Die Antwort trägt die Adresse jedes Treffers bereits fertig. Das Skript soll
 * keine Adressen zusammensetzen müssen — es kennt weder Marker-Segmente noch
 * Sprachpräfixe.
 */
final readonly class SearchSuggestController
{
    public function __construct(
        private ShopRequestContext $requestContext,
        private ShopUrlGenerator $urls,
        private SearchResultUrls $resultUrls,
        private SearchQueryFactory $queries,
        private Searcher $searcher,
        private int $suggestionsPerGroup = 5,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $query = $this->queries->fromRequest($request);
        $webspaceKey = $this->requestContext->webspace($request);
        $locale = $request->getLocale();

        $payload = [
            'term' => $query->term,
            'total' => 0,
            'url' => null === $webspaceKey ? '' : $this->pageUrl($query, $webspaceKey, $locale),
            'groups' => [],
        ];

        if (!$query->hasTerm() || null === $webspaceKey) {
            return $this->json($payload);
        }

        try {
            $results = $this->searcher->search($query, $webspaceKey, $locale, $this->suggestionsPerGroup);
        } catch (SearchIndexException $exception) {
            $this->logger->error(
                'Die Sofortsuche nach "{term}" konnte nicht ausgeführt werden: {reason}',
                ['term' => $query->term, 'reason' => $exception->getMessage()],
            );

            return $this->json($payload, Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $payload['total'] = $results->totalHits;
        $payload['groups'] = $this->groups($results->groups, $webspaceKey, $locale);

        return $this->json($payload);
    }

    /**
     * @param array<string, SearchResultGroup> $groups
     *
     * @return list<array<string, mixed>>
     */
    private function groups(array $groups, string $webspaceKey, string $locale): array
    {
        $payload = [];

        foreach ($groups as $group) {
            if ($group->isEmpty()) {
                // Eine leere Gruppe ist im Overlay eine Überschrift ohne
                // Inhalt — sie kommt gar nicht erst mit.
                continue;
            }

            $payload[] = [
                'key' => $group->group->value,
                'label' => $this->label($group->group),
                'total' => $group->totalHits,
                'hits' => \array_map(
                    fn (SearchHit $hit): array => $this->hit($hit, $webspaceKey, $locale),
                    $group->hits,
                ),
            ];
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function hit(SearchHit $hit, string $webspaceKey, string $locale): array
    {
        return [
            'title' => $hit->title,
            'teaser' => $hit->teaser,
            'imageUrl' => $hit->imageUrl,
            'url' => $this->resultUrls->forHit($hit, $webspaceKey, $locale),
        ];
    }

    private function label(SearchGroup $group): string
    {
        return match ($group) {
            SearchGroup::Products => 'Produkte',
            SearchGroup::Content => 'Seiten',
        };
    }

    private function pageUrl(SearchQuery $query, string $webspaceKey, string $locale): string
    {
        $base = $this->urls->forSearch($webspaceKey, $locale);
        $parameters = \http_build_query($query->toParameters(), '', '&', \PHP_QUERY_RFC3986);

        return '' === $parameters ? $base : $base . '?' . $parameters;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(array $payload, int $status = Response::HTTP_OK): JsonResponse
    {
        $response = new JsonResponse($payload, $status);

        // Eine Suchanfrage ist niemandes Zwischenspeicher wert — und was
        // jemand tippt, gehört nicht in einen fremden Proxy.
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
