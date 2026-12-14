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

namespace Survos\SearchBundle\Adapter\Doctrine;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Survos\SearchBundle\Search\Facet;
use Survos\SearchBundle\Search\Filter\FilterInterface;
use Survos\SearchBundle\Search\Filter\RangeFilter;
use Survos\SearchBundle\Search\Filter\TermFilter;
use Survos\SearchBundle\Search\Query;
use Survos\SearchBundle\Search\SearchInterface;

use function Symfony\Component\String\u;

readonly class QueryBuilderHelper
{
    public function __construct(
        private EntityManagerInterface $manager,
        private Query $query,
        private SearchInterface $search,
    ) {
    }

    public function getTotalResultsQuery(): QueryBuilder
    {
        $qb = $this->createBaseQueryBuilder()
            ->select(\sprintf('%s AS total', $this->buildCountExpression($this->getIdentifierField())));

        $this->applyQueryString($qb);

        foreach ($this->query->getActiveFilters() as $filter) {
            $this->applyFilter($qb, $filter);
        }

        return $qb;
    }

    public function getResultsQuery(): QueryBuilder
    {
        $qb = $this->createBaseQueryBuilder();
        $this->applyPagination($qb);
        $this->applySort($qb);
        $this->applyQueryString($qb);

        foreach ($this->query->getActiveFilters() as $filter) {
            $this->applyFilter($qb, $filter);
        }

        return $qb;
    }

    public function getFacetTermQuery(Facet $facet): QueryBuilder
    {
        $qb = $this->createBaseQueryBuilder();

        [$alias, $property] = $this->joinPath($qb, $facet->getProperty());

        $qb
            ->select(\sprintf('%s.%s as value, %s AS total', $alias, $property, $this->buildCountExpression($this->getIdentifierField())))
            ->orderBy('total', \SortDirection::Descending)
            ->groupBy(\sprintf('%s.%s', $alias, $property))
            ->setMaxResults($this->search->getResolvedAdapterParameter(DoctrineAdapter::MAX_FACET_VALUES_PARAM));

        $this->applyQueryString($qb);

        foreach ($this->query->getActiveFilters() as $filter) {
            if ($filter->getProperty() === $facet->getProperty()) {
                continue;
            }

            $this->applyFilter($qb, $filter);
        }

        return $qb;
    }

    public function getFacetStatsQuery(mixed $facet): QueryBuilder
    {
        $qb = $this->createBaseQueryBuilder();

        [$alias, $property] = $this->joinPath($qb, $facet->getProperty());

        $qb
            ->select(\sprintf('min(%s.%s) as min, max(%s.%s) AS max', $alias, $property, $alias, $property));

        $this->applyQueryString($qb);

        foreach ($this->query->getActiveFilters() as $filter) {
            if ($filter->getProperty() === $facet->getProperty()) {
                continue;
            }

            $this->applyFilter($qb, $filter);
        }

        return $qb;
    }

    public function hasMultiValueFacet(string $property): bool
    {
        return isset($this->search->getResolvedAdapterParameter(DoctrineAdapter::MULTI_VALUE_FACETS)[$property]);
    }

    /** @return list<array{value: string, total: int}> */
    public function getMultiValueFacetTerms(Facet $facet): array
    {
        $qb = $this->createBaseQueryBuilder();
        $this->applyQueryString($qb);
        foreach ($this->query->getActiveFilters() as $filter) {
            if ($filter->getProperty() !== $facet->getProperty()) {
                $this->applyFilter($qb, $filter);
            }
        }
        $resolver = $this->search->getResolvedAdapterParameter(DoctrineAdapter::MULTI_VALUE_FACETS)[$facet->getProperty()];
        $counts = [];
        foreach ($resolver($qb) as $values) {
            foreach (array_unique($values) as $value) {
                $counts[$value] = ($counts[$value] ?? 0) + 1;
            }
        }
        arsort($counts);
        $filter = $this->query->getActiveFilter($facet->getProperty());
        $checked = $filter instanceof TermFilter ? $filter->getValues() : [];
        $limited = array_slice($counts, 0, $this->search->getResolvedAdapterParameter(DoctrineAdapter::MAX_FACET_VALUES_PARAM), true);
        foreach ($checked as $value) {
            $limited[$value] = $counts[$value] ?? 0;
        }

        $rows = [];
        foreach ($limited as $value => $total) {
            $rows[] = ['value' => (string) $value, 'total' => $total];
        }

        return $rows;
    }

    private function createBaseQueryBuilder(): QueryBuilder
    {
        $repository = $this->manager->getRepository($this->search->getIndexName()); // @phpstan-ignore argument.templateType
        $qb = $repository->createQueryBuilder($this->search->getResolvedAdapterParameter(DoctrineAdapter::QUERY_BUILDER_ALIAS));

        $this->search->getResolvedAdapterParameter(DoctrineAdapter::QUERY_BUILDER)($qb);

        return $qb;
    }

    /**
     * Extracts alias and property from a dot-notation property string.
     *
     * If the property contains a dot (e.g., "category.name"), it returns the parts as [alias, property].
     * Otherwise, it assumes the default alias 'o' is used (matching the QUERY_BUILDER_ALIAS parameter default).
     *
     * Note: This assumes the QUERY_BUILDER_ALIAS is 'o' when no alias is specified in the property.
     * If a custom alias is configured, properties must use dot notation (e.g., "customAlias.property").
     *
     * @return array{0: string, 1: string}
     */
    /**
     * Splits "brand", "o.brand", "bar.name" or "bar.parent.name" into the alias and property to
     * query, left-joining each association on the way. A nested association gets the alias of its
     * path ("bar_parent"), so two paths through the same relation share one join.
     *
     * @return array{string, string}
     */
    private function joinPath(QueryBuilder $qb, string $path): array
    {
        $baseAlias = $this->search->getResolvedAdapterParameter(DoctrineAdapter::QUERY_BUILDER_ALIAS);
        $segments = explode('.', $path);
        $property = array_pop($segments);
        if ($segments && $segments[0] === $baseAlias) {
            array_shift($segments);
        }

        $alias = $baseAlias;
        $class = $this->search->getIndexName();
        foreach ($segments as $segment) {
            $metadata = $this->manager->getClassMetadata($class);
            if (!\array_key_exists($segment, $metadata->associationMappings)) {
                // Not an association: an alias the search's own query builder joined.
                return [$segment, $property];
            }
            $joined = $alias === $baseAlias ? $segment : $alias.'_'.$segment;
            if (!\in_array($joined, $qb->getAllAliases(), true)) {
                $qb->leftJoin($alias.'.'.$segment, $joined);
            }
            $alias = $joined;
            $class = $metadata->getAssociationTargetClass($segment);
        }

        return [$alias, $property];
    }

    /**
     * Builds the count expression for total/facet queries.
     *
     * Uses count(DISTINCT ...) when the COUNT_DISTINCT adapter parameter is enabled
     * (required when a facet/filter introduces a to-many join), otherwise a plain
     * count(...) which avoids the redundant table sort the DISTINCT forces against a
     * unique identifier. See mezcalito/ux-search#46.
     */
    private function buildCountExpression(string $identifierField): string
    {
        if ($this->search->getResolvedAdapterParameter(DoctrineAdapter::COUNT_DISTINCT)) {
            return \sprintf('count(DISTINCT %s)', $identifierField);
        }

        return \sprintf('count(%s)', $identifierField);
    }

    private function getIdentifierField(): string
    {
        $metadata = $this->manager->getClassMetadata($this->search->getIndexName());

        return \sprintf('%s.%s',
            $this->search->getResolvedAdapterParameter(DoctrineAdapter::QUERY_BUILDER_ALIAS),
            $metadata->getIdentifier()[0]
        );
    }

    private function applyFilter(QueryBuilder $qb, FilterInterface $filter): void
    {
        if ($filter instanceof TermFilter && $filter->hasValues() && $this->hasMultiValueFacet($filter->getProperty())) {
            $resolver = $this->search->getResolvedAdapterParameter(DoctrineAdapter::MULTI_VALUE_FACETS)[$filter->getProperty()];
            $ids = [];
            foreach ($resolver($this->createBaseQueryBuilder()) as $id => $values) {
                if ([] !== array_intersect($filter->getValues(), $values)) {
                    $ids[] = $id;
                }
            }
            if ([] === $ids) {
                $qb->andWhere('1 = 0');
            } else {
                $parameter = 'multi_'.md5($filter->getProperty());
                $qb->andWhere($this->getIdentifierField().' IN (:'.$parameter.')')->setParameter($parameter, $ids);
            }

            return;
        }

        [$alias, $property] = $this->joinPath($qb, $filter->getProperty());

        if ($filter instanceof TermFilter && $filter->hasValues()) {
            $parameterName = u(\sprintf('%s_%s_terms', $alias, $property))->snake()->toString();

            $qb->andWhere(\sprintf('%s.%s in (:%s)', $alias, $property, $parameterName));
            $qb->setParameter($parameterName, array_values($filter->getValues()));
        }

        if ($filter instanceof RangeFilter && null !== $filter->getMax()) {
            $parameterName = u(\sprintf('%s_%s_max', $alias, $property))->snake()->toString();
            $qb->andWhere(\sprintf('%s.%s <= :%s ', $alias, $property, $parameterName));
            $qb->setParameter($parameterName, $filter->getMax());
        }

        if ($filter instanceof RangeFilter && null !== $filter->getMin()) {
            $parameterName = u(\sprintf('%s_%s_min', $alias, $property))->snake()->toString();
            $qb->andWhere(\sprintf('%s.%s >= :%s', $alias, $property, $parameterName));
            $qb->setParameter($parameterName, $filter->getMin());
        }
    }

    private function applyPagination(QueryBuilder $qb): void
    {
        $qb
            ->setFirstResult($this->query->getActiveHitsPerPage() * ($this->query->getCurrentPage() - 1))
            ->setMaxResults($this->query->getActiveHitsPerPage());
    }

    private function applySort(QueryBuilder $qb): void
    {
        if (!$this->query->getActiveSort()) {
            return;
        }

        $activeSort = $this->query->getActiveSort();
        $allowedSorts = array_map(static fn ($sort) => $sort->getKey(), $this->search->getAvailableSorts());

        if (!\in_array($activeSort, $allowedSorts, true)) {
            return;
        }

        if (!str_contains($activeSort, ':')) {
            return;
        }

        [$sort, $order] = explode(':', $activeSort, 2);

        if (!\in_array(strtoupper($order), ['ASC', 'DESC'], true)) {
            return;
        }

        $qb->orderBy($sort, $order);
    }

    private function applyQueryString(QueryBuilder $qb): void
    {
        $fields = $this->search->getResolvedAdapterParameter(DoctrineAdapter::SEARCH_FIELDS);
        if ('' === $this->query->getQueryString() || 0 === \count($fields)) {
            return;
        }

        $orX = $qb->expr()->orX();
        $predicate = $this->search->getResolvedAdapterParameters()[DoctrineAdapter::SEARCH_FIELD_PREDICATE] ?? null;
        foreach ($fields as $fieldName) {
            $orX->add($predicate?->__invoke($qb, $fieldName, 'queryString') ?? \sprintf('%s like :queryString', $fieldName));
        }

        $qb->andWhere($orX);

        $qb->setParameter('queryString', \sprintf('%%%s%%', $this->query->getQueryString()));
    }
}
