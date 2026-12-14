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

namespace Survos\SearchBundle\Tests\Adapter\Doctrine;

use Survos\SearchBundle\Adapter\Doctrine\DoctrineAdapter;
use Survos\SearchBundle\Search\AbstractSearch;
use Survos\SearchBundle\Search\Filter\RangeFilter;
use Survos\SearchBundle\Search\Filter\TermFilter;
use Survos\SearchBundle\Search\ResultSet\ResultSet;
use Survos\SearchBundle\Tests\Fixtures\Adapter\Doctrine\CategoryEnum;
use Survos\SearchBundle\Tests\Fixtures\Adapter\Doctrine\Foo;
use Symfony\Component\OptionsResolver\OptionsResolver;

class DoctrineAdapterTest extends AbstractDoctrineTestCase
{
    public function testSearch(): void
    {
        $this->createDatabase([
            new Foo('A', '1', 10),
            new Foo('A', '1', 11),
            new Foo('B', '2', 12),
            new Foo('C', '2', 13),
        ]);

        $resultSet = $this->adapter->search($this->query, $this->search);

        $this->assertInstanceOf(ResultSet::class, $resultSet);
        $this->assertEquals(4, $resultSet->getTotalResults());
        $this->assertCount(4, $resultSet->getHits());

        $this->assertEquals([
            'A' => 2,
            'B' => 1,
            'C' => 1,
        ], $resultSet->getFacetDistribution('o.type')->getValues());

        $this->assertEquals([
            '1' => 2,
            '2' => 2,
        ], $resultSet->getFacetDistribution('o.brand')->getValues());

        $this->assertEquals(10, $resultSet->getFacetStat('o.price')->getMin());
        $this->assertEquals(13, $resultSet->getFacetStat('o.price')->getMax());
    }

    public function testSearchWithoutFetchJoinCollectionAndCountDistinct(): void
    {
        $this->createDatabase([
            new Foo('A', '1', 10),
            new Foo('A', '1', 11),
            new Foo('B', '2', 12),
            new Foo('C', '2', 13),
        ]);

        $this->search->setResolvedAdapterParameters([
            ...$this->search->getResolvedAdapterParameters(),
            DoctrineAdapter::COUNT_DISTINCT => false,
            DoctrineAdapter::FETCH_JOIN_COLLECTION => false,
        ]);

        $resultSet = $this->adapter->search($this->query, $this->search);

        $this->assertInstanceOf(ResultSet::class, $resultSet);
        $this->assertEquals(4, $resultSet->getTotalResults());
        $this->assertCount(4, $resultSet->getHits());

        $this->assertEquals([
            'A' => 2,
            'B' => 1,
            'C' => 1,
        ], $resultSet->getFacetDistribution('o.type')->getValues());
    }

    public function testSearchWithFilter(): void
    {
        $this->createDatabase([
            new Foo('A', '1', 10, CategoryEnum::PHARMACY),
            new Foo('A', '1', 13, CategoryEnum::PHARMACY),  // filtered
            new Foo('B', '2', 12, CategoryEnum::PHARMACY),  // filtered
            new Foo('C', '2', 13, CategoryEnum::PHARMACY),  // filtered
            new Foo('D', '2', 25, CategoryEnum::GRILL), // filtered
        ]);

        $this->query->addActiveFilter(new RangeFilter('o.price', 10, 12));
        $this->query->addActiveFilter(new TermFilter('o.type', ['A']));
        $this->query->addActiveFilter(new TermFilter('o.category', [CategoryEnum::PHARMACY]));

        $resultSet = $this->adapter->search($this->query, $this->search);

        $this->assertInstanceOf(ResultSet::class, $resultSet);
        $this->assertEquals(1, $resultSet->getTotalResults());
        $this->assertCount(1, $resultSet->getHits());

        $this->assertEquals(10, $resultSet->getFacetStat('o.price')->getMin());
        $this->assertEquals(10, $resultSet->getFacetStat('o.price')->getUserMin());
        $this->assertEquals(13, $resultSet->getFacetStat('o.price')->getMax());
        $this->assertEquals(12, $resultSet->getFacetStat('o.price')->getUserMax());

        $this->assertEquals([
            'A' => 1,
            'B' => 1,
        ], $resultSet->getFacetDistribution('o.type')->getValues());

        $this->assertEquals([
            '1' => 1,
        ], $resultSet->getFacetDistribution('o.brand')->getValues());
    }

    public function testSearchWithCustomAlias(): void
    {
        $this->createDatabase([
            new Foo('A', '1', 10),
            new Foo('B', '2', 12),
        ]);

        $customAliasSearch = new class extends AbstractSearch {
            public function getIndexName(): ?string
            {
                return Foo::class;
            }

            public function build(array $options = []): void
            {
                $this->setAdapterParameters([
                    DoctrineAdapter::QUERY_BUILDER_ALIAS => 'custom',
                    DoctrineAdapter::SEARCH_FIELDS => ['custom.type'],
                ]);

                $this->addFacet('custom.type', 'Type');
                $this->addFacet('custom.price', 'Price');
            }
        };

        $customAliasSearch->build();

        $optionResolver = new OptionsResolver();
        $this->adapter->configureParameters($optionResolver);
        $customAliasSearch->setResolvedAdapterParameters($optionResolver->resolve($customAliasSearch->getAdapterParameters()));

        $query = $customAliasSearch->createQuery();
        $resultSet = $this->adapter->search($query, $customAliasSearch);

        $this->assertInstanceOf(ResultSet::class, $resultSet);
        $this->assertEquals(2, $resultSet->getTotalResults());
        $this->assertEquals([
            'A' => 1,
            'B' => 1,
        ], $resultSet->getFacetDistribution('custom.type')->getValues());
    }

    /** Dates reach the database as dates, and a date facet gets date stats instead of none. */
    public function testDateRangeFilter(): void
    {
        $foos = [];
        foreach (['2026-11-30 23:00', '2026-12-01 08:00', '2026-12-31 22:00', '2027-01-01 00:00'] as $i => $when) {
            $foos[$i] = new Foo('A', '1', 10);
            $foos[$i]->createdAt = new \DateTimeImmutable($when);
        }
        $this->createDatabase($foos);

        $this->query->addActiveFilter(new RangeFilter('o.createdAt', new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-31 23:59:59.999999')));
        $resultSet = $this->adapter->search($this->query, $this->search);

        $this->assertEquals(2, $resultSet->getTotalResults());
        $stat = $resultSet->getFacetStat('o.createdAt');
        $this->assertEquals(new \DateTimeImmutable('2026-11-30 23:00'), $stat->getMin());
        $this->assertEquals(new \DateTimeImmutable('2027-01-01 00:00'), $stat->getMax());
        $this->assertEquals(new \DateTimeImmutable('2026-12-01'), $stat->getUserMin());
    }
}
