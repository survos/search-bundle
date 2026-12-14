<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Adapter\Elasticsearch;

use Survos\SearchBundle\Contract\EmbeddingProviderInterface;
use Survos\SearchBundle\Search\Filter\RangeFilter;
use Survos\SearchBundle\Search\Filter\TermFilter;
use Survos\SearchBundle\Search\Query;
use Survos\SearchBundle\Search\SearchInterface;

final readonly class ElasticsearchQueryBuilder
{
    /** @return array<string, mixed> */
    public function build(Query $query, SearchInterface $search, ?string $forcedMode = null): array
    {
        $mode = $forcedMode ?? ('lexical' !== $query->getSearchMode() ? $query->getSearchMode() : $search->getResolvedAdapterParameter('retrievalMode'));
        $queryString = trim($query->getQueryString());
        $filters = $this->filters($query, $search);
        // The search's scope within its index (baseFilters): part of the query itself, never the
        // post_filter, so facet counts are scoped too — a shared index holds far more than one search's rows.
        $base = array_values($search->getResolvedAdapterParameter('baseFilters') ?? []);
        $lexical = $this->lexicalQuery($queryString, $search, [...$base, ...$filters]);

        $body = [
            'size' => max(1, $query->getActiveHitsPerPage()),
            'from' => max(0, $query->getCurrentPage() - 1) * max(1, $query->getActiveHitsPerPage()),
            'track_total_hits' => true,
            'track_scores' => true,
        ];

        $sourceFields = $search->getResolvedAdapterParameter('sourceFields');
        if ([] !== $sourceFields) {
            $body['_source'] = $sourceFields;
        }

        if ($search->getResolvedAdapterParameter('highlight')) {
            // searchFields may carry query-time boosts (title^3); highlight wants bare field names.
            // Fields kept out of _source have no text to highlight from.
            $highlightFields = array_values(array_diff(
                array_unique(array_map(static fn (string $field): string => explode('^', $field, 2)[0], $search->getResolvedAdapterParameter('searchFields'))),
                $search->getResolvedAdapterParameter('sourceExcludes') ?? [],
            ));
            $body['highlight'] = ['encoder' => 'html', 'pre_tags' => ['<mark>'], 'post_tags' => ['</mark>'], 'fields' => array_fill_keys($highlightFields, ['number_of_fragments' => 0])];
        }

        if ($search->getResolvedAdapterParameter('explain')) {
            $body['explain'] = true;
        }

        if ('lexical' === $mode || '' === $queryString) {
            $body['query'] = $this->lexicalQuery($queryString, $search, $base);
            if ([] !== $filters) {
                $body['post_filter'] = ['bool' => ['filter' => $filters]];
            }
            $sort = $this->sort($query, $search);
            if ([] !== $sort) {
                $body['sort'] = $sort;
            }
        } elseif ('semantic' === $mode) {
            $body['query'] = $this->semanticQuery($queryString, $query, $search, $base);
            if ([] !== $filters) {
                $body['post_filter'] = ['bool' => ['filter' => $filters]];
            }
            // Semantic results rank by similarity even when the lexical tab had a column sort.
            unset($body['highlight']);
        } elseif ('vector' === $mode) {
            $vector = $this->queryVector($queryString, $search, 'lexical' !== $query->getSearchMode());
            $body['retriever'] = ['knn' => $this->knn($vector, $search, [...$base, ...$filters], $query)];
        } else {
            $vector = $this->queryVector($queryString, $search, 'lexical' !== $query->getSearchMode());
            $body['retriever'] = [
                'rrf' => [
                    'retrievers' => [
                        ['standard' => ['query' => $lexical]],
                        ['knn' => $this->knn($vector, $search, [...$base, ...$filters], $query)],
                    ],
                    'rank_constant' => $search->getResolvedAdapterParameter('rankConstant'),
                    'rank_window_size' => max($search->getResolvedAdapterParameter('rankWindowSize'), 'hybrid' === $query->getSearchMode() ? $query->getSemanticCandidates() : 0),
                ],
            ];
        }

        $aggs = [];
        foreach ($search->getFacets() as $facet) {
            $property = $facet->getProperty();
            $field = $this->facetField($search, $property);
            $values = ['terms' => ['field' => $field, 'size' => $search->getResolvedAdapterParameter('maxFacetValues')]];
            $scoped = in_array($mode, ['lexical', 'semantic'], true) || '' === $queryString;
            $aggs[$property] = $scoped
                ? ['filter' => ['bool' => ['filter' => $this->filters($query, $search, $property)]], 'aggs' => ['values' => $values]]
                : $values;
            // Selected values are always reported with their counts, even when they fall outside the
            // top `maxFacetValues` for the current query: a separate terms agg restricted to them.
            $selected = $this->selectedValues($query, $property);
            if ([] !== $selected) {
                $selectedAgg = ['terms' => ['field' => $field, 'size' => count($selected), 'include' => $selected]];
                if ($scoped) {
                    $aggs[$property]['aggs']['selected'] = $selectedAgg;
                } else {
                    $aggs[$property.'__selected'] = $selectedAgg;
                }
            }
            $component = $facet->getDisplayComponent();
            if (in_array($search->getResolvedAdapterParameter('mappings')[$property]['type'] ?? '', ['long', 'integer', 'double', 'float'], true)
                || (is_string($component)
                && is_subclass_of($component, \Survos\SearchBundle\Twig\Components\Facet\AbstractFacet::class)
                && $component::usesFacetStats())) {
                if ($scoped) {
                    $aggs[$property]['aggs']['stats'] = ['stats' => ['field' => $field]];
                } else {
                    $aggs[$property.'__stats'] = ['stats' => ['field' => $field]];
                }
            }
        }
        if ([] !== $aggs) {
            $body['aggs'] = $aggs;
        }

        return $body;
    }

    /**
     * Body of a facet value search on a plain (keyword) facet: the values of `$property` containing
     * `$text`, case-insensitively, with their counts under the current query and every filter but the
     * facet's own. Matching runs on the facet's own keyword field through a terms `include` pattern, so
     * buckets carry the stored value (original case, exactly what a filter accepts back) and no
     * normalized sub-field or reindex is needed.
     *
     * @return array<string, mixed>
     */
    public function facetValuesBody(Query $query, SearchInterface $search, string $property, string $text, int $size): array
    {
        $terms = ['field' => $this->facetField($search, $property), 'size' => max(1, $size)];
        $pattern = self::includePattern($text);
        if (null !== $pattern) {
            $terms['include'] = $pattern;
        }

        return [
            'size' => 0,
            'track_total_hits' => false,
            'query' => $this->facetScopeQuery($query, $search, $property),
            'aggs' => ['values' => ['terms' => $terms]],
        ];
    }

    /**
     * Body counting documents per related id for a relation facet's candidates (ids from the relation
     * index matching the typed text), under the same scope as {@see facetValuesBody()}.
     *
     * @param list<string> $ids
     *
     * @return array<string, mixed>
     */
    public function relationCountsBody(Query $query, SearchInterface $search, string $property, array $ids): array
    {
        return [
            'size' => 0,
            'track_total_hits' => false,
            'query' => $this->facetScopeQuery($query, $search, $property),
            'aggs' => ['values' => ['terms' => [
                'field' => $this->facetField($search, $property),
                'size' => max(1, count($ids)),
                'include' => array_values($ids),
            ]]],
        ];
    }

    /**
     * The query a facet's counts are taken under: text, base scope, and every active filter except
     * `$property`'s own. Lexical and semantic tabs match the facet list exactly; vector and hybrid
     * retrieval have no exhaustive match set to aggregate, so their facet search counts the keyword
     * matches for the same text.
     *
     * @return array<string, mixed>
     */
    public function facetScopeQuery(Query $query, SearchInterface $search, string $property): array
    {
        $mode = 'lexical' !== $query->getSearchMode() ? $query->getSearchMode() : $search->getResolvedAdapterParameter('retrievalMode');
        $queryString = trim($query->getQueryString());
        $filters = [...array_values($search->getResolvedAdapterParameter('baseFilters') ?? []), ...$this->filters($query, $search, $property)];

        if ('semantic' === $mode && '' !== $queryString) {
            return $this->semanticQuery($queryString, $query, $search, $filters);
        }

        return $this->lexicalQuery($queryString, $search, $filters);
    }

    /**
     * A terms `include` regular expression matching `$text` anywhere in a value, ignoring case.
     *
     * Lucene regular expressions have no case-insensitive flag in a terms include, so each letter
     * becomes a [xX] class. Typed spaces match one or more spaces. Null for empty text.
     */
    public static function includePattern(string $text): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ('' === $text) {
            return null;
        }
        $pattern = '';
        foreach (mb_str_split($text) as $char) {
            if (' ' === $char) {
                $pattern .= ' +';
                continue;
            }
            $lower = mb_strtolower($char);
            $upper = mb_strtoupper($char);
            if ($lower !== $upper && 1 === mb_strlen($lower) && 1 === mb_strlen($upper)) {
                $pattern .= '['.$lower.$upper.']';
            } else {
                // Lucene's reserved characters: . ? + * | { } [ ] ( ) " \ # @ & < > ~
                $pattern .= str_contains('.?+*|{}[]()"\\#@&<>~', $char) ? '\\'.$char : $char;
            }
        }

        return '.*'.$pattern.'.*';
    }

    public function facetField(SearchInterface $search, string $property): string
    {
        return $search->getResolvedAdapterParameter('facetFields')[$property] ?? $property;
    }

    /** @return list<string> */
    private function selectedValues(Query $query, string $property): array
    {
        $filter = $query->getActiveFilter($property);
        if (!$filter instanceof TermFilter) {
            return [];
        }

        return array_values(array_unique(array_map('strval', array_filter($filter->getValues(), 'is_scalar'))));
    }

    /**
     * Exact cosine cutoff over the eligible corpus, not a truncated kNN candidate set. Putting
     * min_score inside script_score also filters aggregation collection.
     *
     * @param list<array<string, mixed>> $filters
     *
     * @return array<string, mixed>
     */
    private function semanticQuery(string $queryString, Query $query, SearchInterface $search, array $filters): array
    {
        $field = $search->getResolvedAdapterParameter('vectorField');
        $cutoff = $query->getMinimumSimilarity() ?? $search->getResolvedAdapterParameter('minimumSimilarity');

        return ['script_score' => [
            'query' => ['bool' => ['filter' => [...$filters, ['exists' => ['field' => $field]]]]],
            'script' => [
                'source' => 'cosineSimilarity(params.vector, params.field) + 1.0',
                'params' => ['vector' => $this->queryVector($queryString, $search, true), 'field' => $field],
            ],
            'min_score' => 1.0 + $cutoff,
        ]];
    }

    /** @param list<array<string, mixed>> $filters
     * @return array<string, mixed>
     */
    private function lexicalQuery(string $query, SearchInterface $search, array $filters): array
    {
        $boosts = array_values($search->getResolvedAdapterParameter('rankBoosts') ?? []);
        if ('' === $query) {
            return ['bool' => ['must' => [['match_all' => new \stdClass()]], 'filter' => $filters] + ([] === $boosts ? [] : ['should' => $boosts])];
        }
        $fields = $search->getResolvedAdapterParameter('searchFields');
        // Quotes constrain the lexical query; unquoted terms retain OCR tolerance.
        preg_match_all('/"([^"\\r\\n]+)"/u', $query, $phrases);
        if ([] !== $phrases[1]) {
            $must = [];
            foreach ($phrases[1] as $phrase) {
                if ('' !== trim($phrase)) {
                    $must[] = ['multi_match' => ['query' => trim($phrase), 'fields' => $fields, 'type' => 'phrase', 'slop' => 0]];
                }
            }
            $remaining = trim(preg_replace('/"([^"\\r\\n]+)"/u', ' ', $query));
            if ('' !== $remaining) {
                $must[] = $this->lexicalQuery($remaining, $search, []);
            }
            if ([] !== $must) {
                return ['bool' => ['must' => $must, 'filter' => $filters] + ([] === $boosts ? [] : ['should' => $boosts])];
            }
        }
        $exact = ['query' => $query, 'fields' => $fields, 'type' => 'best_fields', 'operator' => 'and'];
        $clauses = [
            ['multi_match' => $exact + ['boost' => 3]],
            ['multi_match' => $exact + [
                'fuzziness' => $search->getResolvedAdapterParameter('fuzziness'),
                'prefix_length' => $search->getResolvedAdapterParameter('fuzzyPrefixLength'),
                'max_expansions' => 50,
            ]],
        ];
        if ($search->getResolvedAdapterParameter('prefixSearch')) {
            $clauses[] = ['multi_match' => ['query' => $query, 'fields' => $fields, 'type' => 'bool_prefix', 'operator' => 'and', 'boost' => 2]];
        }

        return ['bool' => ['must' => [['dis_max' => ['queries' => $clauses]]], 'filter' => $filters] + ([] === $boosts ? [] : ['should' => $boosts])];
    }

    /** @return list<float> */
    private function queryVector(string $query, SearchInterface $search, bool $semantic = false): array
    {
        if ('' === $query || (!$semantic && 'lexical' === $search->getResolvedAdapterParameter('retrievalMode'))) {
            return [];
        }

        $vector = $search->getResolvedAdapterParameter('queryVector');
        if (is_callable($vector)) {
            $vector = $vector($query);
        }
        if (null === $vector) {
            $provider = $search->getResolvedAdapterParameter('embeddingProvider');
            $vector = $provider instanceof EmbeddingProviderInterface
                ? $provider->embed($query)
                : (is_callable($provider) ? $provider($query) : null);
        }
        if (!is_array($vector) || [] === $vector) {
            throw new \LogicException('Vector and hybrid retrieval require a queryVector array or callable.');
        }

        return array_map(static fn (mixed $value): float => (float) $value, array_values($vector));
    }

    /** @param list<float> $vector
     * @param list<array<string, mixed>> $filters
     *
     * @return array<string, mixed>
     */
    private function knn(array $vector, SearchInterface $search, array $filters, Query $query): array
    {
        $knn = [
            'field' => $search->getResolvedAdapterParameter('vectorField'),
            'query_vector' => $vector,
            'k' => $search->getResolvedAdapterParameter('k'),
            'num_candidates' => $search->getResolvedAdapterParameter('numCandidates'),
        ];
        if ('hybrid' === $query->getSearchMode()) {
            $knn['k'] = $query->getSemanticCandidates();
            $knn['num_candidates'] = max($knn['num_candidates'], $knn['k']);
            $knn['similarity'] = $query->getMinimumSimilarity() ?? $search->getResolvedAdapterParameter('minimumSimilarity');
        }
        if ([] !== $filters) {
            $knn['filter'] = ['bool' => ['filter' => $filters]];
        }

        return $knn;
    }

    /** @return list<array<string, mixed>> */
    private function filters(Query $query, SearchInterface $search, ?string $except = null): array
    {
        $filters = [];
        $facetFields = $search->getResolvedAdapterParameter('facetFields');
        foreach ($query->getActiveFilters() as $filter) {
            if ($filter->getProperty() === $except) {
                continue;
            }
            $field = $facetFields[$filter->getProperty()] ?? $filter->getProperty();
            if ($filter instanceof TermFilter && [] !== $filter->getValues()) {
                $filters[] = ['terms' => [$field => array_values($filter->getValues())]];
            }
            if ($filter instanceof RangeFilter) {
                $range = array_filter(
                    // A date facet's bounds go as ISO 8601 with milliseconds, which the default
                    // date format (strict_date_optional_time||epoch_millis) reads.
                    array_map(
                        static fn (mixed $bound): mixed => $bound instanceof \DateTimeInterface ? $bound->format('Y-m-d\\TH:i:s.vP') : $bound,
                        ['gte' => $filter->getMin(), 'lte' => $filter->getMax()],
                    ),
                    static fn (mixed $value): bool => null !== $value,
                );
                if ([] !== $range) {
                    $filters[] = ['range' => [$field => $range]];
                }
            }
        }

        return $filters;
    }

    /** @return list<array<string, array{order: string}>> */
    private function sort(Query $query, SearchInterface $search): array
    {
        $id = $search->getResolvedAdapterParameter('idField');
        $mapping = $search->getResolvedAdapterParameter('mappings')[$id] ?? [];
        $idSort = [] === $mapping ? null : (($mapping['type'] ?? null) === 'text' ? $id.'.keyword' : $id);
        $activeSort = $query->getActiveSort();
        if (!is_string($activeSort) || !str_contains($activeSort, ':')) {
            return null === $idSort ? [] : [['_score' => 'desc'], [$idSort => ['order' => 'asc']]];
        }
        [$property, $direction] = explode(':', $activeSort, 2);
        $field = $search->getResolvedAdapterParameter('sortFields')[$property] ?? null;
        $direction = strtolower($direction);
        if (!is_string($field) || !in_array($direction, ['asc', 'desc'], true)) {
            return [];
        }

        $sort = [[$field => ['order' => $direction, 'missing' => '_last']]];
        if (null !== $idSort && $idSort !== $field) {
            $sort[] = [$idSort => ['order' => 'asc']];
        }

        return $sort;
    }
}
