<?php

/*
 * This file is part of the UxSearch project.
 *
 * (c) Mezcalito (https://www.mezcalito.fr)
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Survos\SearchBundle\Twig\Components\Facet;

use Survos\SearchBundle\Controller\FacetValuesController;
use Survos\SearchBundle\Search\ResultSet\FacetTermDistribution;
use Survos\SearchBundle\Search\Searcher;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\UX\TwigComponent\Attribute\ExposeInTemplate;

class RefinementList extends AbstractFacet
{
    public int $limit = 10;

    public bool $searchable = true;

    public ?string $valueType = null;

    /** How many matches the server-side facet search returns. */
    public int $searchLimit = 20;

    private ?UrlGeneratorInterface $urlGenerator = null;
    private ?UriSigner $uriSigner = null;
    private ?Searcher $searcher = null;

    /** Setter injection keeps the constructor free for app subclasses; without it the search box filters locally. */
    public function setFacetSearchServices(UrlGeneratorInterface $urlGenerator, UriSigner $uriSigner, Searcher $searcher): void
    {
        $this->urlGenerator = $urlGenerator;
        $this->uriSigner = $uriSigner;
        $this->searcher = $searcher;
    }

    #[ExposeInTemplate]
    public function isRelation(): bool
    {
        return $this->getFacet()->isRelation();
    }

    /**
     * Signed endpoint for server-side value search, or null when the rendered list is already the
     * whole facet (the search box then filters it locally) or the adapter cannot search values.
     */
    #[ExposeInTemplate]
    public function getFacetSearchUrl(): ?string
    {
        if (!$this->searchable || null === $this->urlGenerator || null === $this->uriSigner || null === $this->searcher) {
            return null;
        }
        $context = $this->contextProvider->getCurrentContext();
        $searchContext = $context->getFacetSearchContext();
        if (null === $searchContext || ($this->getDistribution()->isComplete() && !$this->isRelation())) {
            return null;
        }
        if (!$this->searcher->supportsFacetValueSearch($context->getSearch(), $this->property)) {
            return null;
        }

        return FacetValuesController::signedUrl($this->urlGenerator, $this->uriSigner, $searchContext);
    }

    /**
     * The public query state a facet search is counted under (fixed filters travel signed instead).
     *
     * @return array{query: string, searchMode: string, minimumSimilarity: float|null, filters: array<string, mixed>}
     */
    #[ExposeInTemplate]
    public function getFacetSearchState(): array
    {
        $query = $this->contextProvider->getCurrentContext()->getQuery();

        return [
            'query' => $query->getQueryString(),
            'searchMode' => $query->getSearchMode(),
            'minimumSimilarity' => $query->getMinimumSimilarity(),
            'filters' => $query->filtersToArray(),
        ];
    }

    #[ExposeInTemplate]
    public function getDistribution(): FacetTermDistribution
    {
        return $this->contextProvider->getCurrentContext()->getResults()->getFacetDistribution($this->property);
    }
}
