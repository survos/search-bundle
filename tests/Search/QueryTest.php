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

namespace Survos\SearchBundle\Tests\Search;

use PHPUnit\Framework\TestCase;
use Survos\SearchBundle\Search\Filter\TermFilter;
use Survos\SearchBundle\Search\Query;

class QueryTest extends TestCase
{
    private Query $query;

    protected function setUp(): void
    {
        $this->query = new Query();
    }

    public function testSetActiveFilters(): void
    {
        $colorFilter = new TermFilter('color', ['red', 'green']);
        $this->query->setActiveFilters([$colorFilter]);

        $this->assertTrue($this->query->hasActiveFilter('color'));
        $this->assertSame($colorFilter, $this->query->getActiveFilter('color'));
    }

    public function testAddActiveFilters(): void
    {
        $colorFilter = new TermFilter('color', ['red', 'green']);
        $this->query->addActiveFilter($colorFilter);

        $this->assertTrue($this->query->hasActiveFilter('color'));
        $this->assertSame($colorFilter, $this->query->getActiveFilter('color'));
    }

    /** The plain-array form (live component, instant-search gateway) keeps dates as dates too. */
    public function testDateRangesSurviveTheArrayForm(): void
    {
        [$filter] = Query::filtersFromArray(['computedAt' => ['min' => '2026-12-01', 'max' => '2026-12-31']]);

        self::assertInstanceOf(\Survos\SearchBundle\Search\Filter\RangeFilter::class, $filter);
        self::assertSame('2026-12-01 00:00:00', $filter->getMin()->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-31 23:59:59', $filter->getMax()->format('Y-m-d H:i:s'));

        $query = (new Query())->addActiveFilter($filter);
        self::assertSame(['computedAt' => ['min' => '2026-12-01', 'max' => '2026-12-31']], $query->filtersToArray());
    }
}
