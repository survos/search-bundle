<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Adapter\EdgeSearch;

use Survos\SearchBundle\Adapter\AdapterInterface;
use Survos\SearchBundle\Parameters\ParameterMapper;
use Survos\SearchBundle\Parameters\TypedParametersAdapterInterface;
use Survos\SearchBundle\Search\Filter\RangeFilter;
use Survos\SearchBundle\Search\Filter\TermFilter;
use Survos\SearchBundle\Search\Query;
use Survos\SearchBundle\Search\ResultSet\FacetStat;
use Survos\SearchBundle\Search\ResultSet\FacetTermDistribution;
use Survos\SearchBundle\Search\ResultSet\Hit;
use Survos\SearchBundle\Search\ResultSet\ResultSet;
use Survos\SearchBundle\Search\SearchInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Queries an edge-search-server collection over HTTP. That server owns the index and reads the text from DuckDB. */
final readonly class EdgeSearchAdapter implements AdapterInterface, TypedParametersAdapterInterface
{
    private const int TIMEOUT = 10;

    public function __construct(
        private HttpClientInterface $client,
        private string $url,
        #[\SensitiveParameter] private string $token = '',
    ) {
    }

    public static function parametersClass(): string
    {
        return EdgeSearchParameters::class;
    }

    public function configureParameters(OptionsResolver $resolver): void
    {
        ParameterMapper::configureResolver($resolver, EdgeSearchParameters::class);
    }

    public function search(Query $query, SearchInterface $search): ResultSet
    {
        if ('lexical' !== $query->getSearchMode()) {
            throw new \LogicException('edge-search has no vectors: only lexical search is available.');
        }
        $parameters = $search->getAdapterConfig(EdgeSearchParameters::class);
        $collection = $parameters->collection ?? $search->getIndexName() ?? '';
        $request = $this->request($query, $search, $parameters);
        $response = $this->send($collection, $request);

        $hits = array_map(static fn (array $hit): Hit => new Hit(
            ['_id' => $hit['id']] + ($hit['doc'] ?? []),
            (float) $hit['score'],
            array_filter([
                'engine' => 'edge-search',
                'mode' => 'lexical',
                'index' => $collection,
                // The same shape as Elasticsearch: a list of HTML-escaped fragments per field.
                'highlight' => array_map(static fn (string $fragment): array => [$fragment], $hit['highlights'] ?? []),
            ]),
        ), $response['hits']);
        [$distributions, $stats] = $this->facets($response, $request, $collection, $query, $search, $parameters);

        return (new ResultSet())
            ->setIndexUid($collection)
            ->setHits($hits)
            ->setTotalResults((int) $response['total'])
            ->setFacetDistributions($distributions)
            ->setFacetStats($stats)
            ->setMetadata([
                'engine' => 'edge-search',
                'mode' => 'lexical',
                'took' => (int) round($response['took']),
                'totalExact' => (bool) $response['totalExact'],
                'facetsExact' => (bool) $response['facetsExact'],
                'partial' => (bool) $response['partial'],
                'suggestion' => $response['suggestion'] ?? null,
            ]);
    }

    /** @return array<string, mixed> */
    private function request(Query $query, SearchInterface $search, EdgeSearchParameters $parameters): array
    {
        $terms = $ranges = [];
        foreach ($search->getFacets() as $facet) {
            if (in_array($facet->getProperty(), $parameters->rangeFacets, true)) {
                $ranges[] = $facet->getProperty();
            } else {
                $terms[] = $facet->getProperty();
            }
        }

        $filters = $parameters->baseFilters;
        foreach ([...$terms, ...$ranges, ...array_keys($query->getActiveFilters())] as $property) {
            // One field holds one condition on the server, so a visitor's filter would replace the scope.
            if (array_key_exists($property, $parameters->baseFilters)) {
                throw new \LogicException(sprintf('"%s" is a base filter of this search, so it cannot be a facet or filter too.', $property));
            }
        }
        foreach ($query->getActiveFilters() as $filter) {
            if (!$filter->hasValues()) {
                continue;
            }
            $filters[$filter->getProperty()] = match (true) {
                $filter instanceof TermFilter => ['any' => array_values($filter->getValues())],
                $filter instanceof RangeFilter => array_filter(
                    ['gte' => self::bound($filter->getMin()), 'lte' => self::bound($filter->getMax())],
                    static fn (mixed $bound): bool => null !== $bound,
                ),
                default => throw new \InvalidArgumentException('Unsupported edge-search filter for '.$filter->getProperty()),
            };
        }

        $sort = $query->getActiveSort();
        if (null !== $sort && '' !== $sort && 1 !== preg_match('/^[^:]+:(asc|desc)$/', $sort)) {
            throw new \InvalidArgumentException(sprintf('Unknown edge-search sort "%s": expected field:asc or field:desc.', $sort));
        }
        [$sortField, $direction] = explode(':', $sort ?: ':');

        return array_filter([
            'q' => $query->getQueryString(),
            'filters' => $filters,
            'facets' => $terms,
            // A facet's counts ignore its own selection, so other values stay selectable.
            'disjunctiveFacets' => [] !== $terms,
            'facetLimit' => $parameters->maxFacetValues + 1, // one more tells whether the list is complete
            'stats' => $ranges,
            'sort' => '' !== $sortField ? [['field' => $sortField, 'dir' => $direction]] : [],
            'fields' => $parameters->sourceFields,
            'highlight' => $parameters->highlight && '' !== trim($query->getQueryString())
                ? array_filter(['fields' => $parameters->highlightFields], static fn (array $fields): bool => [] !== $fields)
                    + ['snippetWords' => $parameters->snippetWords]
                : [],
        ], static fn (mixed $value): bool => [] !== $value && '' !== $value && false !== $value) + [
            'fuzzy' => $parameters->fuzzy,
            'prefix' => $parameters->prefixSearch,
            'partial' => $parameters->partialMatches,
            'page' => max(1, $query->getCurrentPage()),
            'limit' => max(1, $query->getActiveHitsPerPage()),
        ];
    }

    /**
     * @param array<string, mixed> $response
     * @param array<string, mixed> $request
     *
     * @return array{0: array<string, FacetTermDistribution>, 1: array<string, FacetStat>}
     */
    private function facets(array $response, array $request, string $collection, Query $query, SearchInterface $search, EdgeSearchParameters $parameters): array
    {
        $distributions = $stats = [];
        foreach ($search->getFacets() as $facet) {
            $property = $facet->getProperty();
            $filter = $query->getActiveFilter($property);
            $checked = $filter instanceof TermFilter ? array_map('strval', array_values($filter->getValues())) : [];
            $counts = $response['facets'][$property] ?? [];
            $complete = count($counts) <= $parameters->maxFacetValues;
            $listed = array_slice($counts, 0, $parameters->maxFacetValues, true);

            // Selected values lead the list and never drop out of it, even beyond the listed ones.
            $missing = array_diff($checked, array_map('strval', array_keys($counts)));
            if (!$complete && [] !== $missing) {
                $all = $this->send($collection, ['facets' => [$property], 'facetLimit' => 10000, 'limit' => 1] + array_diff_key($request, ['stats' => 0, 'highlight' => 0, 'page' => 0, 'sort' => 0]));
                $counts = $all['facets'][$property] ?? [];
            }
            $selected = [];
            foreach ($checked as $value) {
                $selected[$value] = $counts[$value] ?? 0;
            }
            $distributions[$property] = (new FacetTermDistribution())
                ->setProperty($property)
                ->setValues($selected + $listed)
                ->setCheckedValues($filter instanceof TermFilter ? $filter->getValues() : [])
                ->setComplete($complete);

            if (isset($response['stats'][$property])) {
                $stats[$property] = new FacetStat(
                    $property,
                    self::stat($response['stats'][$property]['min']),
                    self::stat($response['stats'][$property]['max']),
                    $filter instanceof RangeFilter ? $filter->getMin() : null,
                    $filter instanceof RangeFilter ? $filter->getMax() : null,
                );
            }
        }

        return [$distributions, $stats];
    }

    /** @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function send(string $collection, array $request): array
    {
        try {
            $response = $this->client->request('POST', $this->url.'/collections/'.rawurlencode($collection).'/search', [
                'json' => $request,
                'timeout' => self::TIMEOUT,
            ] + ('' !== $this->token ? ['auth_bearer' => $this->token] : []));
            $status = $response->getStatusCode();
            $body = $response->toArray(false);
        } catch (ExceptionInterface $exception) {
            throw new \RuntimeException(sprintf('edge-search failed for collection "%s": %s', $collection, $exception->getMessage()), 0, $exception);
        }
        if (200 !== $status) {
            throw new \RuntimeException(sprintf('edge-search failed for collection "%s" (%d): %s', $collection, $status, $body['error'] ?? 'unknown error'));
        }

        return $body;
    }

    /** Dates are indexed as ISO strings, which sort in date order. */
    private static function bound(int|float|\DateTimeImmutable|null $value): int|float|string|null
    {
        return $value instanceof \DateTimeImmutable ? $value->format('Y-m-d') : $value;
    }

    private static function stat(int|float|string $value): int|float|\DateTimeImmutable
    {
        return is_string($value) ? new \DateTimeImmutable($value) : $value;
    }
}
