<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Adapter\Elasticsearch;

use Survos\SearchBundle\Contract\EmbeddingProviderInterface;
use Survos\SearchBundle\Parameters\AdapterParametersInterface;
use Survos\SearchBundle\Parameters\AdapterParametersTrait;
use Survos\SearchBundle\Parameters\Param;

/**
 * Everything a search can set for the Elasticsearch adapter.
 *
 * A search may keep passing an array to setAdapterParameters(); it is mapped into this class
 * before each search, and an unknown or out-of-range option fails with every problem listed.
 * Or pass `new ElasticsearchParameters(index: 'bills', fuzziness: '0', …)` directly.
 *
 * Query-language fragments (mappings, baseFilters, rankBoosts) stay plain arrays: they are
 * Elasticsearch JSON, written as the Elasticsearch docs show it.
 *
 * `bin/console survos:search:params es` lists these with their defaults and limits.
 */
final readonly class ElasticsearchParameters implements AdapterParametersInterface
{
    use AdapterParametersTrait;

    /**
     * Arrays are not required to be lists: the query builder reindexes them itself.
     *
     * @param array<array<string, mixed>>                      $baseFilters      Elasticsearch filter clauses
     * @param array<array<string, mixed>>                      $rankBoosts       Elasticsearch scoring clauses
     * @param array<string>                                    $searchFields
     * @param array<string>                                    $sourceFields
     * @param array<string>                                    $sourceExcludes
     * @param array<string, string>                            $facetFields
     * @param array<string, string>                            $sortFields
     * @param array<string, array<string, mixed>>              $mappings
     * @param iterable<mixed>|\Closure(): iterable<mixed>|null $documentProvider
     * @param list<float>|\Closure(string): list<float>|null   $queryVector
     */
    public function __construct(
        #[Param('Index name, before the app\'s index_prefix. Null derives it from the search.', example: 'bills')]
        public ?string $index = null,

        #[Param('A cluster-wide index another app writes (e.g. folio-bundle\'s folio_item): queried by its own name, without this app\'s index_prefix. Scope it with baseFilters; this app never creates, fills or drops it.')]
        public bool $sharedIndex = false,

        #[Param('Filter clauses every query carries: the scope of this search within its index. Part of the query itself, so facet counts are scoped too.', example: [['term' => ['collection' => 'rapp']]])]
        public array $baseFilters = [],

        #[Param('Scoring-only clauses (bool should): they reorder hits, never drop one.', example: [['constant_score' => ['filter' => ['term' => ['hasImage' => true]], 'boost' => 100]]])]
        public array $rankBoosts = [],

        #[Param('Fields the text query matches; ^n boosts a field.', items: 'string', example: ['title^4', 'body'])]
        public array $searchFields = [],

        #[Param('Fields returned in each hit (_source). Empty returns the whole document.', items: 'string')]
        public array $sourceFields = [],

        #[Param('Fields indexed for matching but never stored in _source (e.g. a bill\'s full text): searchable, never returned or highlighted. Changing the list needs a rebuild.', items: 'string')]
        public array $sourceExcludes = [],

        #[Param('Facet property => Elasticsearch field to aggregate on (usually a keyword field).', example: ['subjects' => 'subjects.keyword'])]
        public array $facetFields = [],

        #[Param('Sort property => Elasticsearch field to sort on.', example: ['year' => 'year'])]
        public array $sortFields = [],

        #[Param('Elasticsearch field mappings (the index\'s `properties`), written by elastic:index:create.', example: ['title' => ['type' => 'text'], 'year' => ['type' => 'integer']])]
        public array $mappings = [],

        #[Param('Document field holding the id; also the final sort tiebreaker.')]
        public string $idField = 'id',

        #[Param('Where elastic:index:populate reads documents: an iterable, or a callable returning one. Null iterates the entity through Doctrine.')]
        public iterable|\Closure|null $documentProvider = null,

        #[Param('Turns one source row or entity into the document array to index. Null reads sourceFields (or searchFields) from it.')]
        public ?\Closure $documentMapper = null,

        #[Param('Builds the text to embed for a document.')]
        public ?\Closure $embeddingText = null,

        #[Param('Embeds the query text for semantic, vector and hybrid search.')]
        public EmbeddingProviderInterface|\Closure|null $embeddingProvider = null,

        #[Param('A fixed query vector, or a callable that returns one for the query text. Takes precedence over embeddingProvider.')]
        public array|\Closure|null $queryVector = null,

        #[Param('How a query retrieves hits unless the UI asks for another mode.')]
        public RetrievalMode $retrievalMode = RetrievalMode::Lexical,

        #[Param('Cosine similarity a semantic hit must reach.', min: -1, max: 1)]
        public float $minimumSimilarity = 0.35,

        // AUTO:5,9 mirrors Meilisearch: no typo below 5 characters, one up to 8, two from 9.
        // Plain AUTO allows a typo from 3 characters, so "geo" matched "seo" and "gen".
        #[Param('Typo tolerance: 0, 1, 2, AUTO or AUTO:low,high. AUTO:5,9 = none under 5 characters, one up to 8, two from 9.', min: 0, max: 2, pattern: '/^(AUTO(:\d+,\d+)?|[012])$/')]
        public string|int $fuzziness = 'AUTO:5,9',

        #[Param('Leading characters a typo may not change. 1 keeps "geo" from reaching "seo" and makes fuzzy expansion far cheaper.', min: 0, max: 10)]
        public int $fuzzyPrefixLength = 1,

        #[Param('Also match the last word as a prefix (search-as-you-type).')]
        public bool $prefixSearch = true,

        #[Param('dense_vector field used by semantic, vector and hybrid search.')]
        public string $vectorField = 'embedding',

        #[Param('Dimensions of the vector field; set to map it at index creation.', min: 1, max: 4096)]
        public ?int $vectorDimensions = null,

        #[Param('dense_vector similarity in the mapping. Semantic search needs cosine.')]
        public VectorSimilarity $vectorSimilarity = VectorSimilarity::Cosine,

        #[Param('Nearest neighbours a kNN search returns.', min: 1, max: 10000)]
        public int $k = 20,

        #[Param('Candidates each shard considers for kNN; at least k.', min: 1, max: 10000)]
        public int $numCandidates = 100,

        #[Param('Reciprocal rank fusion constant: higher flattens the difference between ranks.', min: 1)]
        public int $rankConstant = 60,

        #[Param('Hits from each retriever that reciprocal rank fusion considers.', min: 1, max: 10000)]
        public int $rankWindowSize = 100,

        #[Param('Values a facet lists. Never raise it to make a value findable: use the facet search box or a relation facet.', min: 1, max: 10000)]
        public int $maxFacetValues = 100,

        // Elasticsearch rejects from + size beyond index.max_result_window ("Result window is
        // too large"), so the Pagination component clamps against it rather than linking pages
        // that are guaranteed to 400. Prefer search_after (survos/mono#42 item 7) to raising it.
        #[Param('Mirrors the index\'s max_result_window: pages past it are not linked. Raise only together with the index setting.', min: 1)]
        public int $maxResultWindow = 10000,

        #[Param('Return highlighted matches (<mark>) for searchFields.')]
        public bool $highlight = true,

        #[Param('Ask Elasticsearch to explain each hit\'s score (debugging; slow).')]
        public bool $explain = false,
    ) {
    }

    /**
     * Rules between parameters, checked by ParameterMapper after construction.
     *
     * @return list<string>
     */
    public function validate(): array
    {
        $errors = [];
        if ($this->numCandidates < $this->k) {
            $errors[] = sprintf('"numCandidates" (%d) must be at least "k" (%d); Elasticsearch rejects the kNN search otherwise.', $this->numCandidates, $this->k);
        }

        return $errors;
    }

    /** Whether semantic (and hence hybrid) search can run: cosine vectors and a way to embed the query. */
    public function supportsSemantic(): bool
    {
        return VectorSimilarity::Cosine === $this->vectorSimilarity
            && (null !== $this->queryVector || null !== $this->embeddingProvider);
    }
}
