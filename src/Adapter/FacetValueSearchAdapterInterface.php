<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Adapter;

use Survos\SearchBundle\Search\Query;
use Survos\SearchBundle\Search\ResultSet\FacetValue;
use Survos\SearchBundle\Search\SearchInterface;

/**
 * Server-side search within one facet's values, InstantSearch's `searchForFacetValues`.
 *
 * A facet list only carries its top values; this finds any value, however rare, by text. Counts
 * are taken under the current query and every active filter except the facet's own, the same
 * scope the facet list itself uses.
 */
interface FacetValueSearchAdapterInterface
{
    public function supportsFacetValueSearch(SearchInterface $search, string $property): bool;

    /**
     * @return list<FacetValue> matching values with at least one document, most documents first
     */
    public function searchFacetValues(Query $query, SearchInterface $search, string $property, string $text, int $limit = 20): array;
}
