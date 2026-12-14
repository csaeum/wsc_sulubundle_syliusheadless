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

use Sulu\Component\Webspace\Analyzer\RequestAnalyzerInterface;
use Sulu\Content\Domain\Model\DimensionContentInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopRequestContext;
use WSC\SuluSyliusHeadlessBundle\Routing\ShopResourceType;
use WSC\SuluSyliusHeadlessBundle\Switcher\CurrentPage;
use WSC\SuluSyliusHeadlessBundle\Switcher\DomainGroups;
use WSC\SuluSyliusHeadlessBundle\Switcher\SwitchTarget;
use WSC\SuluSyliusHeadlessBundle\Switcher\TargetResolver;

/**
 * Die Twig-Funktion `wsc_sylius_domain_switcher()` (#33).
 *
 * Sie steht in der Kopfzeile eines Themes und gibt die Auswahl der anderen Länder und Sprachen
 * aus — oder nichts, wenn es keine gibt. Anders als die übrigen Shop-Bausteine hängt sie nicht an
 * einem Controller des Bundles: Der Switcher gehört auf **jede** Seite, auch auf redaktionelle.
 * Deshalb liest sie die laufende Anfrage selbst.
 *
 * Eine Shop-Seite meldet ihren Artikel über das Request-Attribut
 * {@see CurrentPage::REQUEST_ATTRIBUTE}; eine redaktionelle Seite erkennt die Funktion an der
 * Ressource, die Sulu an die Anfrage hängt.
 */
final class DomainSwitcherExtension extends AbstractExtension
{
    public function __construct(
        private readonly RequestStack $requests,
        private readonly ShopRequestContext $requestContext,
        private readonly DomainGroups $groups,
        private readonly TargetResolver $resolver,
        private readonly ?RequestAnalyzerInterface $requestAnalyzer = null,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction(
                'wsc_sylius_domain_switcher',
                $this->render(...),
                ['needs_environment' => true, 'is_safe' => ['html']],
            ),
            new TwigFunction('wsc_sylius_domain_targets', $this->targets(...)),
        ];
    }

    /**
     * @return list<TwigFilter>
     */
    public function getFilters(): array
    {
        return [new TwigFilter('wsc_sylius_flag', $this->flag(...))];
    }

    /**
     * Flaggen-Emoji zu einem Ländercode (`DE` → 🇩🇪); leer bei allem, was kein Ländercode ist.
     *
     * Reine Zierde: Das Template setzt sie auf `aria-hidden`, der Name steht daneben als Text.
     */
    public function flag(?string $country): string
    {
        if (null === $country || 1 !== \preg_match('/^[A-Za-z]{2}$/', $country)) {
            return '';
        }

        $flag = '';

        foreach (\str_split(\strtoupper($country)) as $letter) {
            $flag .= \mb_chr(0x1F1E6 + \ord($letter) - \ord('A'));
        }

        return $flag;
    }

    /**
     * Gibt die fertige Auswahl aus; im Projekt-Theme über das Template überschreibbar.
     */
    public function render(Environment $twig): string
    {
        $request = $this->requests->getMainRequest();

        if (null === $request) {
            return '';
        }

        $webspace = $this->webspace($request);
        $current = null !== $webspace ? $this->groups->current($webspace, $this->locale($request)) : null;
        $targets = $this->targets();

        if (null === $current || [] === $targets) {
            return '';
        }

        return $twig->render('@WSCSuluSyliusHeadless/switcher/switcher.html.twig', [
            'current' => $current,
            'targets' => $targets,
        ]);
    }

    /**
     * Die Ziele mit ihrer Adresse — für Themes, die die Auswahl ganz anders aufbauen wollen.
     *
     * @return list<SwitchTarget>
     */
    public function targets(): array
    {
        $request = $this->requests->getMainRequest();

        if (null === $request) {
            return [];
        }

        $webspace = $this->webspace($request);

        if (null === $webspace) {
            return [];
        }

        $page = $this->currentPage($request);
        $targets = [];

        foreach ($this->groups->alternatives($webspace, $this->locale($request)) as $entry) {
            $target = $this->resolver->resolve($entry, $page, $webspace, $request->getHost(), $request->getScheme());

            if (null !== $target) {
                $targets[] = $target;
            }
        }

        return $targets;
    }

    /**
     * Auf Shop-Seiten steht der Webspace an der Anfrage, auf redaktionellen Seiten liefert ihn
     * Sulus RequestAnalyzer.
     */
    private function webspace(Request $request): ?string
    {
        return $this->requestContext->webspace($request) ?? $this->requestAnalyzer?->getWebspace()?->getKey();
    }

    private function locale(Request $request): string
    {
        return $this->requestAnalyzer?->getCurrentLocalization()?->getLocale() ?? $request->getLocale();
    }

    private function currentPage(Request $request): CurrentPage
    {
        $shop = $request->attributes->get(CurrentPage::REQUEST_ATTRIBUTE);

        if (\is_array($shop) && 2 === \count($shop) && \is_string($shop[0] ?? null) && \is_string($shop[1] ?? null)) {
            $type = ShopResourceType::tryFrom($shop[0]);

            if (null !== $type) {
                return CurrentPage::shop($type, $shop[1]);
            }
        }

        $object = $request->attributes->get('object');

        if ($object instanceof DimensionContentInterface) {
            return CurrentPage::editorial($object::getResourceKey(), (string) $object->getResource()->getId());
        }

        return CurrentPage::unknown();
    }
}
