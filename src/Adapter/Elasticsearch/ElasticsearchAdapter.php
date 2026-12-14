<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Adapter\Elasticsearch;

use Survos\SearchBundle\Adapter\AdapterInterface;
use Survos\SearchBundle\Adapter\FacetValueSearchAdapterInterface;
use Survos\SearchBundle\Adapter\SemanticSearchAdapterInterface;
use Survos\SearchBundle\Contract\EmbeddingProviderInterface;
use Survos\SearchBundle\Search\Filter\RangeFilter;
use Survos\SearchBundle\Search\Filter\TermFilter;
use Survos\SearchBundle\Search\Query;
use Survos\SearchBundle\Search\RelationFacet;
use Survos\SearchBundle\Search\ResultSet\FacetStat;
use Survos\SearchBundle\Search\ResultSet\FacetTermDistribution;
use Survos\SearchBundle\Search\ResultSet\FacetValue;
use Survos\SearchBundle\Search\ResultSet\Hit;
use Survos\SearchBundle\Search\ResultSet\ResultSet;
use Survos\SearchBundle\Search\SearchInterface;
use Survos\SearchBundle\Service\ElasticIndexNameResolver;
use Symfony\Component\OptionsResolver\OptionsResolver;

final readonly class ElasticsearchAdapter implements AdapterInterface, SemanticSearchAdapterInterface, FacetValueSearchAdapterInterface, \Survos\SearchBundle\Adapter\HybridSearchAdapterInterface
{
    public function __construct(
        private ElasticsearchClientInterface $client,
        private ElasticsearchQueryBuilder $queryBuilder,
        // DI always supplies the configured resolver; this default only serves direct
        // instantiation in tests, where sharing the namespace is deliberate.
        private ElasticIndexNameResolver $nameResolver = new ElasticIndexNameResolver(''),
    ) {
    }

    public function configureParameters(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'index' => null,
            // A cluster-wide index another app writes (e.g. folio-bundle's folio_item): queried by
            // its own name, without this app's index_prefix. Read it with baseFilters, never write it.
            'sharedIndex' => false,
            // Filter clauses every query carries, the scope of this search within its index.
            'baseFilters' => [],
            // Scoring-only clauses (bool `should`): they reorder hits, never drop one. E.g.
            // {"constant_score": {"filter": {"term": {"hasImage": true}}, "boost": 100}} ranks rows
            // with an image first, each group still by relevance.
            'rankBoosts' => [],
            'searchFields' => [],
            'sourceFields' => [],
            // Fields indexed for matching but never stored in _source (e.g. a bill's full text):
            // written into the mapping as _source.excludes when elastic-bundle creates the index.
            // They are searchable but never returned or highlighted; changing the list needs a rebuild.
            'sourceExcludes' => [],
            'facetFields' => [],
            'sortFields' => [],
            'mappings' => [],
            'idField' => 'id',
            'documentProvider' => null,
            'documentMapper' => null,
            'embeddingText' => null,
            'embeddingProvider' => null,
            'queryVector' => null,
            'retrievalMode' => 'lexical',
            'minimumSimilarity' => 0.35,
            // Meilisearch's typo thresholds: none below 5 characters, one up to 8, two from 9.
            // Plain AUTO allows a typo from 3 characters, so "geo" matched "seo" and "gen".
            'fuzziness' => 'AUTO:5,9',
            // Leading characters a typo may not touch. 1 keeps "geo" from reaching "seo" even in
            // a longer word, and makes the fuzzy expansion far cheaper.
            'fuzzyPrefixLength' => 1,
            'prefixSearch' => true,
            'vectorField' => 'embedding',
            'vectorDimensions' => null,
            'vectorSimilarity' => 'cosine',
            'k' => 20,
            'numCandidates' => 100,
            'rankConstant' => 60,
            'rankWindowSize' => 100,
            'maxFacetValues' => 100,
            // Mirrors index.max_result_window. Elasticsearch rejects from + size beyond this
            // outright ("Result window is too large"), so the Pagination component clamps the page
            // count against it rather than rendering links that are guaranteed to 400. Raise it
            // only alongside the index setting -- and prefer search_after (survos/mono#42 item 7),
            // since the cost of a deep `from` is what the limit is protecting the cluster from.
            'maxResultWindow' => 10000,
            'highlight' => true,
            'explain' => false,
        ]);

        $resolver->setAllowedTypes('minimumSimilarity', ['int', 'float']);
        $resolver->setAllowedValues('minimumSimilarity', static fn (int|float $value): bool => is_finite((float) $value) && $value >= -1 && $value <= 1);
        $resolver->setAllowedTypes('index', ['null', 'string']);
        $resolver->setAllowedTypes('sharedIndex', 'bool');
        $resolver->setAllowedTypes('baseFilters', 'array');
        $resolver->setAllowedTypes('rankBoosts', 'array');
        $resolver->setAllowedTypes('searchFields', 'string[]');
        $resolver->setAllowedTypes('sourceFields', 'string[]');
        $resolver->setAllowedTypes('sourceExcludes', 'string[]');
        $resolver->setAllowedTypes('facetFields', 'array');
        $resolver->setAllowedTypes('sortFields', 'array');
        $resolver->setAllowedTypes('mappings', 'array');
        $resolver->setAllowedTypes('idField', 'string');
        $resolver->setAllowedTypes('documentProvider', ['null', 'iterable', 'callable']);
        $resolver->setAllowedTypes('documentMapper', ['null', 'callable']);
        $resolver->setAllowedTypes('embeddingText', ['null', 'callable']);
        $resolver->setAllowedTypes('embeddingProvider', ['null', 'callable', EmbeddingProviderInterface::class]);
        $resolver->setAllowedTypes('queryVector', ['null', 'array', 'callable']);
        $resolver->setAllowedValues('retrievalMode', ['lexical', 'vector', 'hybrid']);
        $resolver->setAllowedTypes('vectorField', 'string');
        $resolver->setAllowedTypes('vectorDimensions', ['null', 'int']);
        $resolver->setAllowedValues('vectorSimilarity', ['cosine', 'dot_product', 'l2_norm', 'max_inner_product']);
        foreach (['k', 'numCandidates', 'rankConstant', 'rankWindowSize', 'maxFacetValues', 'maxResultWindow'] as $integer) {
            $resolver->setAllowedTypes($integer, 'int');
        }
        $resolver->setAllowedTypes('fuzziness', ['string', 'int']);
        $resolver->setAllowedTypes('fuzzyPrefixLength', 'int');
        $resolver->setAllowedTypes('prefixSearch', 'bool');
        $resolver->setAllowedTypes('highlight', 'bool');
        $resolver->setAllowedTypes('explain', 'bool');
    }

    public function supportsSemanticSearch(SearchInterface $search): bool
    {
        $parameters = $search->getResolvedAdapterParameters() ?: $search->getAdapterParameters();

        return ($parameters['vectorSimilarity'] ?? 'cosine') === 'cosine'
            && (($parameters['queryVector'] ?? null) !== null || ($parameters['embeddingProvider'] ?? null) !== null);
    }

    public function supportsHybridSearch(SearchInterface $search): bool
    {
        return $this->supportsSemanticSearch($search);
    }

    public function search(Query $query, SearchInterface $search): ResultSet
    {
        $index = $this->indexName($search);
        try {
            $response = $this->client->search($index, $this->queryBuilder->build($query, $search));
        } catch (\Throwable $exception) {
            if (('hybrid' === $search->getResolvedAdapterParameter('retrievalMode') || 'hybrid' === $query->getSearchMode())
                && str_contains($exception->getMessage(), 'Reciprocal Rank Fusion (RRF)')) {
                $response = $this->clientSideRrf($index, $query, $search);
            } else {
                throw new \RuntimeException(sprintf('Elasticsearch search failed for index "%s": %s', $index, $exception->getMessage()), 0, $exception);
            }
        }

        $hits = [];
        foreach (($response['hits']['hits'] ?? []) as $rawHit) {
            if (!is_array($rawHit)) {
                continue;
            }
            $source = is_array($rawHit['_source'] ?? null) ? $rawHit['_source'] : [];
            $source['_id'] ??= (string) ($rawHit['_id'] ?? '');
            $hits[] = new Hit(
                $source,
                (float) ($rawHit['_score'] ?? 0.0),
                array_filter([
                    'engine' => 'elasticsearch',
                    'mode' => 'lexical' !== $query->getSearchMode() ? $query->getSearchMode() : $search->getResolvedAdapterParameter('retrievalMode'),
                    'index' => $rawHit['_index'] ?? $index,
                    'highlight' => $rawHit['highlight'] ?? null,
                    'explanation' => $rawHit['_explanation'] ?? null,
                    'rrf' => $rawHit['_search_bundle_rrf'] ?? null,
                ], static fn (mixed $value): bool => null !== $value),
            );
        }

        $total = $response['hits']['total'] ?? 0;
        if (is_array($total)) {
            $total = $total['value'] ?? 0;
        }

        [$distributions, $stats] = $this->facets($response, $query, $search);

        return (new ResultSet())
            ->setIndexUid($index)
            ->setHits($hits)
            ->setTotalResults((int) $total)
            ->setFacetDistributions($distributions)
            ->setFacetStats($stats)
            ->setMetadata([
                'engine' => 'elasticsearch',
                'mode' => 'lexical' !== $query->getSearchMode() ? $query->getSearchMode() : $search->getResolvedAdapterParameter('retrievalMode'),
                'took' => (int) ($response['took'] ?? 0),
                'timedOut' => (bool) ($response['timed_out'] ?? false),
                'shards' => $response['_shards'] ?? [],
                'hybridImplementation' => $response['_search_bundle_hybrid'] ?? (
                    'hybrid' === $search->getResolvedAdapterParameter('retrievalMode') ? 'native_rrf' : null
                ),
            ]);
    }

    /** @param array<string, mixed> $response
     * @return array{0: list<FacetTermDistribution>, 1: list<FacetStat>}
     */
    private function facets(array $response, Query $query, SearchInterface $search): array
    {
        $distributions = [];
        $stats = [];
        foreach ($search->getFacets() as $facet) {
            $property = $facet->getProperty();
            $aggregation = $response['aggregations'][$property] ?? [];
            $terms = $aggregation['values'] ?? $aggregation;
            $values = $this->bucketCounts($terms['buckets'] ?? []);
            $filter = $query->getActiveFilter($property);
            $checked = $filter instanceof TermFilter ? array_map('strval', $filter->getValues()) : [];
            // Selected values outside the top buckets still show, with their count under the current
            // query (0 when nothing matches any more) -- never silently dropped from the list.
            $selectedCounts = $this->bucketCounts($aggregation['selected']['buckets'] ?? $response['aggregations'][$property.'__selected']['buckets'] ?? []);
            // Selected values lead the list (InstantSearch's isRefined sort), then the top buckets.
            $selected = [];
            foreach ($checked as $value) {
                $selected[$value] = $values[$value] ?? $selectedCounts[$value] ?? 0;
            }
            $values = $selected + $values;
            $distribution = (new FacetTermDistribution())
                ->setProperty($property)
                ->setValues($values)
                ->setCheckedValues($filter instanceof TermFilter ? $filter->getValues() : [])
                // More distinct values exist than the terms agg returned: the search box must ask the server.
                ->setComplete(0 === (int) ($terms['sum_other_doc_count'] ?? 0));
            if (null !== ($relation = $facet->getRelation())) {
                $documents = $this->relationDocuments($relation, array_map('strval', array_keys($values)));
                $distribution
                    ->setLabels(array_map(fn (array $document): string => $this->relationLabel($relation, $document), $documents))
                    ->setDetails(array_map(fn (array $document): array => $this->relationDetails($relation, $document), $documents))
                    ->setComplete(false);
            }
            $distributions[] = $distribution;

            $rawStats = $response['aggregations'][$property]['stats'] ?? $response['aggregations'][$property.'__stats'] ?? null;
            if (is_array($rawStats)) {
                // On a date field the stats come back as epoch milliseconds.
                $isDate = 'date' === ($search->getResolvedAdapterParameter('mappings')[$property]['type'] ?? null) && null !== $rawStats['min'];
                $bound = static fn (mixed $value): float|\DateTimeImmutable => $isDate
                    ? (\DateTimeImmutable::createFromFormat('U.u', sprintf('%.3F', (float) $value / 1000)) ?: (float) $value)
                    : (float) $value;
                $stats[] = new FacetStat(
                    $property,
                    $bound($rawStats['min']),
                    $bound($rawStats['max']),
                    $filter instanceof RangeFilter ? $filter->getMin() : null,
                    $filter instanceof RangeFilter ? $filter->getMax() : null,
                );
            }
        }

        return [$distributions, $stats];
    }

    public function supportsFacetValueSearch(SearchInterface $search, string $property): bool
    {
        foreach ($search->getFacets() as $facet) {
            if ($facet->getProperty() !== $property) {
                continue;
            }
            if ($facet->isRelation()) {
                return true;
            }
            // A terms include pattern only applies to string terms; numbers, dates and booleans are
            // few enough to list in full instead.
            $type = $search->getResolvedAdapterParameter('mappings')[$property]['type'] ?? 'keyword';

            return in_array($type, ['keyword', 'text', 'constant_keyword', 'wildcard'], true);
        }

        return false;
    }

    public function searchFacetValues(Query $query, SearchInterface $search, string $property, string $text, int $limit = 20): array
    {
        if (!$this->supportsFacetValueSearch($search, $property)) {
            throw new \InvalidArgumentException(sprintf('Facet "%s" does not support value search.', $property));
        }
        $limit = max(1, min($limit, 100));
        $index = $this->indexName($search);
        $filter = $query->getActiveFilter($property);
        $checked = $filter instanceof TermFilter ? array_map('strval', $filter->getValues()) : [];
        $relation = $search->getFacet($property)?->getRelation();

        if (null === $relation) {
            $response = $this->client->search($index, $this->queryBuilder->facetValuesBody($query, $search, $property, $text, $limit));
            $values = [];
            foreach ($this->bucketCounts($response['aggregations']['values']['buckets'] ?? []) as $value => $count) {
                $values[] = new FacetValue((string) $value, $count, null, in_array((string) $value, $checked, true));
            }

            return $values;
        }

        // 1. Which related entities match the text: the relation index, by relevance.
        $text = trim($text);
        $candidates = [];
        if ('' === $text) {
            $counts = $this->bucketCounts($this->client->search($index, $this->queryBuilder->facetValuesBody($query, $search, $property, '', $limit))['aggregations']['values']['buckets'] ?? []);
            $candidates = $this->relationDocuments($relation, array_map('strval', array_keys($counts)));
        } else {
            $response = $this->client->search($this->relationIndexName($relation), [
                'size' => $relation->candidates,
                '_source' => $relation->getSourceFields(),
                'query' => ['multi_match' => ['query' => $text, 'type' => 'bool_prefix', 'operator' => 'and', 'fields' => $relation->getSearchFields()]],
            ]);
            foreach (($response['hits']['hits'] ?? []) as $hit) {
                $source = is_array($hit['_source'] ?? null) ? $hit['_source'] : [];
                $id = $source[$relation->idField] ?? $hit['_id'] ?? null;
                if (is_scalar($id)) {
                    $candidates[(string) $id] = $source;
                }
            }
            if ([] === $candidates) {
                return [];
            }
            // 2. How many of the current results each candidate has: a terms agg on the id field,
            // restricted to the candidates, under the same scope as the facet list.
            $counts = $this->bucketCounts($this->client->search($index, $this->queryBuilder->relationCountsBody($query, $search, $property, array_map('strval', array_keys($candidates))))['aggregations']['values']['buckets'] ?? []);
        }

        $values = [];
        foreach ($counts as $id => $count) {
            $id = (string) $id;
            if ($count < 1) {
                continue;
            }
            $document = $candidates[$id] ?? [];
            $values[] = new FacetValue($id, $count, [] === $document ? null : $this->relationLabel($relation, $document), in_array($id, $checked, true), $this->relationDetails($relation, $document));
        }
        usort($values, static fn (FacetValue $a, FacetValue $b): int => $b->count <=> $a->count ?: strcmp($a->getLabel(), $b->getLabel()));

        return array_slice($values, 0, $limit);
    }

    /**
     * @return array<string, int>
     */
    private function bucketCounts(mixed $buckets): array
    {
        $values = [];
        foreach (is_array($buckets) ? $buckets : [] as $bucket) {
            if (is_array($bucket) && isset($bucket['key'])) {
                // Booleans bucket as 1/0 and dates as epoch millis; key_as_string is what a
                // filter on the facet accepts back ("true", "2026-10-13").
                $values[(string) ($bucket['key_as_string'] ?? $bucket['key'])] = (int) ($bucket['doc_count'] ?? 0);
            }
        }

        return $values;
    }

    /**
     * Relation documents by id, for labels. One ids query; ids missing from the relation index are
     * simply absent (their value then shows as the raw id).
     *
     * @param list<string> $ids
     *
     * @return array<string, array<string, mixed>>
     */
    private function relationDocuments(RelationFacet $relation, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (string $id): bool => '' !== $id)));
        if ([] === $ids) {
            return [];
        }
        $response = $this->client->search($this->relationIndexName($relation), [
            'size' => count($ids),
            '_source' => $relation->getSourceFields(),
            'query' => '_id' === $relation->idField ? ['ids' => ['values' => $ids]] : ['terms' => [$relation->idField => $ids]],
        ]);
        $documents = [];
        foreach (($response['hits']['hits'] ?? []) as $hit) {
            $source = is_array($hit['_source'] ?? null) ? $hit['_source'] : [];
            $id = '_id' === $relation->idField ? ($hit['_id'] ?? null) : ($source[$relation->idField] ?? $hit['_id'] ?? null);
            if (is_scalar($id)) {
                $documents[(string) $id] = $source;
            }
        }

        return $documents;
    }

    /** @param array<string, mixed> $document */
    private function relationLabel(RelationFacet $relation, array $document): string
    {
        $label = $document[$relation->labelField] ?? null;

        return is_scalar($label) ? (string) $label : (string) ($document[$relation->idField] ?? '');
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed>
     */
    private function relationDetails(RelationFacet $relation, array $document): array
    {
        $details = [];
        foreach ($relation->displayFields as $field) {
            if (isset($document[$field]) && '' !== $document[$field] && [] !== $document[$field]) {
                $details[$field] = $document[$field];
            }
        }

        return $details;
    }

    /** The relation index is this app's like any other: prefixed once, idempotently. */
    private function relationIndexName(RelationFacet $relation): string
    {
        return $this->nameResolver->uidForRaw(strtolower($relation->index));
    }

    /**
     * Never derive an index name here. ElasticIndexNameResolver is the single source of truth,
     * shared with the write path in elastic-bundle — this method used to have its own fallback and
     * its own sanitiser, and they disagreed with the write path's. See survos/mono#44.
     */
    private function indexName(SearchInterface $search): string
    {
        return $this->nameResolver->uid($search);
    }

    /** @return array<string, mixed> */
    private function clientSideRrf(string $index, Query $query, SearchInterface $search): array
    {
        $candidateQuery = clone $query;
        $candidateQuery->setActiveSort(null);
        $candidateQuery
            ->setCurrentPage(1)
            ->setActiveHitsPerPage(max(
                (int) $search->getResolvedAdapterParameter('rankWindowSize'),
                'hybrid' === $query->getSearchMode() ? $query->getSemanticCandidates() : $query->getCurrentPage() * $query->getActiveHitsPerPage(),
            ));
        $lexical = $this->client->search($index, $this->queryBuilder->build($candidateQuery, $search, 'lexical'));
        $vector = $this->client->search($index, $this->queryBuilder->build($candidateQuery, $search, 'vector'));
        $constant = max(1, (int) $search->getResolvedAdapterParameter('rankConstant'));
        $fused = [];

        foreach (['lexical' => $lexical, 'vector' => $vector] as $source => $response) {
            foreach (($response['hits']['hits'] ?? []) as $offset => $hit) {
                if (!is_array($hit) || !isset($hit['_id'])) {
                    continue;
                }
                $id = (string) $hit['_id'];
                if (!isset($fused[$id])) {
                    $fused[$id] = $hit;
                    $fused[$id]['_score'] = 0.0;
                }
                $contribution = 1.0 / ($constant + $offset + 1);
                $fused[$id]['_score'] = (float) $fused[$id]['_score'] + $contribution;
                $fused[$id]['_search_bundle_rrf'][$source] = [
                    'rank' => $offset + 1,
                    'score' => $hit['_score'] ?? null,
                    'contribution' => $contribution,
                ];
            }
        }
        usort($fused, static fn (array $a, array $b): int => $b['_score'] <=> $a['_score']);
        $size = max(1, $query->getActiveHitsPerPage());
        $page = max(0, $query->getCurrentPage() - 1);
        $hits = array_slice($fused, $page * $size, $size);
        $aggregations = [];
        if ([] !== $search->getFacets()) {
            // Basic-license RRF still needs facets over the same bounded union as its hits/total.
            $facetBody = $this->queryBuilder->build((clone $query)->setQueryString(''), $search, 'lexical');
            $facetBody['query'] = ['ids' => ['values' => array_column($fused, '_id')]];
            $facetBody['size'] = 0;
            $facetBody['from'] = 0;
            unset($facetBody['post_filter'], $facetBody['sort'], $facetBody['highlight']);
            $aggregations = $this->client->search($index, $facetBody)['aggregations'] ?? [];
        }

        return [
            'took' => (int) ($lexical['took'] ?? 0) + (int) ($vector['took'] ?? 0),
            'timed_out' => (bool) ($lexical['timed_out'] ?? false) || (bool) ($vector['timed_out'] ?? false),
            '_shards' => $lexical['_shards'] ?? $vector['_shards'] ?? [],
            '_search_bundle_hybrid' => 'client_rrf',
            'aggregations' => $aggregations,
            'hits' => [
                'total' => ['value' => count($fused), 'relation' => 'eq'],
                'hits' => $hits,
            ],
        ];
    }
}
