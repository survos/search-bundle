<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Adapter\EdgeSearch;

use Survos\SearchBundle\Parameters\AdapterParametersInterface;
use Survos\SearchBundle\Parameters\AdapterParametersTrait;
use Survos\SearchBundle\Parameters\Param;

/**
 * What a search tells the edge-search adapter. Fields, facets, sorts and text analysis belong to the
 * server's collection config; these options only choose among them.
 *
 * `bin/console survos:search:params <adapter>` lists these with their defaults and limits.
 */
final readonly class EdgeSearchParameters implements AdapterParametersInterface
{
    use AdapterParametersTrait;

    /**
     * @param array<string, mixed> $baseFilters
     * @param array<string>        $rangeFacets
     * @param array<string>        $sourceFields
     * @param array<string>        $highlightFields
     */
    public function __construct(
        #[Param('Collection name on the server. Null uses the search\'s index name.', example: 'rappnews5254')]
        public ?string $collection = null,

        #[Param('edge-search filters every query carries: the scope of this search. Facet counts are scoped too. A facet may not use the same field.', example: ['paper' => 'rappnews'])]
        public array $baseFilters = [],

        #[Param('Facets shown as a range, which need their lowest and highest value. Sortable on the server.', items: 'string', example: ['year'])]
        public array $rangeFacets = [],

        #[Param('Fields returned in each hit. Empty returns the whole row.', items: 'string')]
        public array $sourceFields = [],

        #[Param('Return highlighted matches (<mark>).')]
        public bool $highlight = true,

        #[Param('Fields to highlight. Empty highlights every text field that matched.', items: 'string')]
        public array $highlightFields = [],

        #[Param('Words kept around the best match in a long field; 0 never cuts.', min: 0, max: 1000)]
        public int $snippetWords = 30,

        #[Param('Typo tolerance: one edit from 4 letters, two from 8.')]
        public bool $fuzzy = true,

        #[Param('Also match the last word as a prefix (search-as-you-type).')]
        public bool $prefixSearch = true,

        #[Param('When no document holds every word, return those holding some of them.')]
        public bool $partialMatches = false,

        #[Param('Values a facet lists.', min: 1, max: 9999)]
        public int $maxFacetValues = 100,

        #[Param('Results the server pages through: pages past it are not linked.', min: 1, max: 10000)]
        public int $maxResultWindow = 10000,
    ) {
    }
}
