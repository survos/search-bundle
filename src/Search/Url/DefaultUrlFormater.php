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

namespace Survos\SearchBundle\Search\Url;

use Survos\SearchBundle\Search\Filter\RangeFilter;
use Survos\SearchBundle\Search\Filter\RangeValue;
use Survos\SearchBundle\Search\Filter\TermFilter;
use Survos\SearchBundle\Search\Query;
use Survos\SearchBundle\Search\SearchInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class DefaultUrlFormater implements UrlFormaterInterface
{
    private const string QUERY = 'query';

    private const string PAGE = 'page';

    private const string SORT_BY = 'sortBy';

    public function __construct(private readonly UrlGeneratorInterface $urlGenerator)
    {
    }

    public function generateUrl(CurrentRequest $currentRequest, SearchInterface $search, Query $query): string
    {
        $params = $this->clearParameters($currentRequest->parameters, $search);

        if ('' !== $query->getQueryString()) {
            $params[self::QUERY] = $query->getQueryString();
        }

        if ('lexical' !== $query->getSearchMode()) {
            $params['searchMode'] = $query->getSearchMode();
            if ('hybrid' === $query->getSearchMode()) {
                $params['semanticCandidates'] = $query->getSemanticCandidates();
            }
        }
        if (null !== $query->getMinimumSimilarity()) {
            $params['minimumSimilarity'] = $query->getMinimumSimilarity();
        }

        if ($query->getActiveSort()) {
            $params[self::SORT_BY] = $query->getActiveSort();
        }

        if (12 !== $query->getActiveHitsPerPage()) {
            $params['hitsPerPage'] = $query->getActiveHitsPerPage();
        }
        if ($query->getCurrentPage() > 1) {
            $params[self::PAGE] = $query->getCurrentPage();
        }

        foreach ($query->getActiveFilters() as $filter) {
            $propertyForUrl = str_replace('.', '_', $filter->getProperty());
            if ($filter instanceof TermFilter) {
                $params[$propertyForUrl] = implode('~~', $filter->getValues());
            }

            if ($filter instanceof RangeFilter) {
                $params[$propertyForUrl.'Min'] = RangeValue::format($filter->getMin());
                $params[$propertyForUrl.'Max'] = RangeValue::format($filter->getMax());
            }
        }

        return $this->urlGenerator->generate($currentRequest->route, $params, UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public function applyFilters(CurrentRequest $currentRequest, SearchInterface $search, Query $query): void
    {
        $mode = $currentRequest->parameters['searchMode'] ?? 'lexical';
        $query->setSearchMode(in_array($mode, ['lexical', 'semantic', 'hybrid'], true) ? $mode : 'lexical');
        $candidates = $currentRequest->parameters['semanticCandidates'] ?? null;
        if (is_scalar($candidates) && false !== filter_var($candidates, FILTER_VALIDATE_INT) && $candidates >= 1 && $candidates <= 1000) {
            $query->setSemanticCandidates((int) $candidates);
        }
        $cutoff = $currentRequest->parameters['minimumSimilarity'] ?? null;
        if (is_numeric($cutoff) && is_finite((float) $cutoff) && $cutoff >= -1 && $cutoff <= 1) {
            $query->setMinimumSimilarity((float) $cutoff);
        }
        if ($q = $currentRequest->parameters[self::QUERY] ?? null) {
            $sanitizedQuery = mb_substr((string) $q, 0, 1000);
            $query->setQueryString($sanitizedQuery);
        }

        if ($s = $currentRequest->parameters[self::SORT_BY] ?? null) {
            // getAvailableSorts() is a list of Sort objects, not a map keyed by sort key.
            foreach ($search->getAvailableSorts() as $sort) {
                if ($sort->getKey() === $s) {
                    $query->setActiveSort($s);
                    break;
                }
            }
        }

        $hitsPerPage = $currentRequest->parameters['hitsPerPage'] ?? null;
        if (is_scalar($hitsPerPage) && in_array((int) $hitsPerPage, $search->getAvailableHitsPerPage(), true)) {
            $query->setActiveHitsPerPage((int) $hitsPerPage);
        }
        if ($p = $currentRequest->parameters[self::PAGE] ?? null) {
            $pageNumber = (int) $p;
            if ($pageNumber >= 1) {
                $query->setCurrentPage($pageNumber);
            }
        }

        foreach ($search->getFacets() as $facet) {
            $property = $facet->getProperty();
            $propertyInUrl = str_replace('.', '_', $property);

            if ($value = $currentRequest->parameters[$propertyInUrl] ?? null) {
                $values = explode('~~', (string) $value);
                $values = array_filter($values, static fn ($v) => '' !== trim((string) $v));
                $values = \array_slice($values, 0, 100);

                if ([] !== $values) {
                    $query->addActiveFilter(new TermFilter($property, $values));
                }
            }

            $minValue = $currentRequest->parameters[$propertyInUrl.'Min'] ?? null;
            $maxValue = $currentRequest->parameters[$propertyInUrl.'Max'] ?? null;
            if ($minValue || $maxValue) {
                // Numbers or dates (a date facet's bounds), never a date cast to a number.
                $range = RangeValue::parseRange($minValue, $maxValue);
                if (null !== $range && (null !== $range[0] || null !== $range[1])) {
                    // URL numbers have always been floats.
                    $range = array_map(static fn (mixed $bound): mixed => is_int($bound) ? (float) $bound : $bound, $range);
                    $query->addActiveFilter(new RangeFilter($property, ...$range));
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function clearParameters(array $params, SearchInterface $search): array
    {
        $searchableParameterKeys = $this->getSearchableParameterKeys($search);

        return array_filter($params, static fn ($key) => !\in_array($key, $searchableParameterKeys), \ARRAY_FILTER_USE_KEY);
    }

    /**
     * @return string[]
     */
    private function getSearchableParameterKeys(SearchInterface $search): array
    {
        $keys = [self::QUERY, self::PAGE, self::SORT_BY, 'searchMode', 'minimumSimilarity', 'semanticCandidates', 'hitsPerPage'];
        foreach ($search->getFacets() as $facet) {
            $propertyInUrl = str_replace('.', '_', $facet->getProperty());
            $keys[] = $propertyInUrl;
            $keys[] = $propertyInUrl.'Min';
            $keys[] = $propertyInUrl.'Max';
        }

        return $keys;
    }
}
