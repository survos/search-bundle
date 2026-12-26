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

namespace Survos\SearchBundle\Tests\Search\Url;

use PHPUnit\Framework\TestCase;
use Survos\SearchBundle\Search\Facet;
use Survos\SearchBundle\Search\Filter\RangeFilter;
use Survos\SearchBundle\Search\Filter\TermFilter;
use Survos\SearchBundle\Search\Query;
use Survos\SearchBundle\Search\SearchInterface;
use Survos\SearchBundle\Search\Sort;
use Survos\SearchBundle\Search\Url\CurrentRequest;
use Survos\SearchBundle\Search\Url\DefaultUrlFormater;
use Survos\SearchBundle\Twig\Components\Facet\RangeInput;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class DefaultUrlFormaterTest extends TestCase
{
    public function testSemanticStateSurvivesUrlRoundTripAndLexicalSwitch(): void
    {
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(static fn ($route, $params): string => 'https://example.com/search?'.http_build_query($params));
        $formatter = new DefaultUrlFormater($router);
        $search = $this->createStub(SearchInterface::class);
        $search->method('getFacets')->willReturn([new Facet('year', 'Year'), new Facet('kind', 'Kind')]);
        $search->method('getAvailableHitsPerPage')->willReturn([12, 24]);
        $query = (new Query())->setQueryString('tech gifts')->setSearchMode('semantic')->setMinimumSimilarity(0.4)->setCurrentPage(2)->setActiveHitsPerPage(24)
            ->addActiveFilter(new RangeFilter('year', 1950, 2000))->addActiveFilter(new TermFilter('kind', ['painting']));
        $url = $formatter->generateUrl(new CurrentRequest('search', []), $search, $query);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $restored = new Query();
        $formatter->applyFilters(new CurrentRequest('search', $params), $search, $restored);
        self::assertSame('semantic', $restored->getSearchMode());
        self::assertSame('tech gifts', $restored->getQueryString());
        self::assertSame(0.4, $restored->getMinimumSimilarity());
        self::assertSame(2, $restored->getCurrentPage());
        self::assertSame(24, $restored->getActiveHitsPerPage());
        self::assertEquals(1950, $restored->getActiveFilter('year')->getMin());
        self::assertSame(['painting'], $restored->getActiveFilter('kind')->getValues());
        $restored->setSearchMode('hybrid')->setSemanticCandidates(75);
        $hybridUrl = $formatter->generateUrl(new CurrentRequest('search', $params), $search, $restored);
        parse_str(parse_url($hybridUrl, PHP_URL_QUERY), $hybridParams);
        $hybrid = new Query();
        $formatter->applyFilters(new CurrentRequest('search', $hybridParams), $search, $hybrid);
        self::assertSame('hybrid', $hybrid->getSearchMode());
        self::assertSame(75, $hybrid->getSemanticCandidates());
        self::assertSame(0.4, $hybrid->getMinimumSimilarity());
        self::assertSame(['painting'], $hybrid->getActiveFilter('kind')->getValues());
        $restored->setSearchMode('lexical')->setQueryString('');
        $url = $formatter->generateUrl(new CurrentRequest('search', $params), $search, $restored);
        self::assertStringNotContainsString('searchMode=', $url);
        self::assertStringNotContainsString('query=', $url);
    }

    public function testGenerateUrl(): void
    {
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $formater = new DefaultUrlFormater($urlGenerator);

        $currentRequest = new CurrentRequest('search_route', ['query' => 'test', 'sortBy' => 'price_asc', 'page' => 1]);
        $query = new Query();
        $query->setQueryString('test');
        $query->setCurrentPage(2)->setActiveSort('price_desc');
        $query->addActiveFilter(new TermFilter('category', ['books', 'electronics']));
        $query->addActiveFilter(new RangeFilter('price', 10.5, 99.9));
        $query->addActiveFilter(new TermFilter('o_type', ['accessories']));

        $search = $this->createStub(SearchInterface::class);
        $search->method('getFacets')->willReturn([]);

        $urlGenerator->expects($this->once())
            ->method('generate')
            ->with(
                'search_route',
                [
                    'query' => 'test',
                    'sortBy' => 'price_desc',
                    'page' => 2,
                    'category' => 'books~~electronics',
                    'priceMin' => 10.5,
                    'priceMax' => 99.9,
                    'o_type' => 'accessories',
                ],
                UrlGeneratorInterface::ABSOLUTE_URL
            )
            ->willReturn('https://example.com/search?sortBy=price_desc&page=2&category=books~~electronics&priceMin=10.5&priceMax=99.9&o_type=accessories')
        ;

        $result = $formater->generateUrl($currentRequest, $search, $query);

        $this->assertSame('https://example.com/search?sortBy=price_desc&page=2&category=books~~electronics&priceMin=10.5&priceMax=99.9&o_type=accessories', $result);
    }

    public function testGenerateUrlWithoutParams(): void
    {
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $formater = new DefaultUrlFormater($urlGenerator);

        $currentRequest = new CurrentRequest('search_route', ['other_param' => 'test']);
        $query = new Query();
        $query->setCurrentPage(1);

        $search = $this->createStub(SearchInterface::class);
        $search->method('getFacets')->willReturn([]);

        $urlGenerator->expects($this->once())
            ->method('generate')
            ->with(
                'search_route',
                ['other_param' => 'test'],
                UrlGeneratorInterface::ABSOLUTE_URL
            )
            ->willReturn('https://example.com/search?other_param=test')
        ;

        $result = $formater->generateUrl($currentRequest, $search, $query);

        $this->assertSame('https://example.com/search?other_param=test', $result);
    }

    public function testApplyFilters(): void
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $formater = new DefaultUrlFormater($urlGenerator);

        $currentRequest = new CurrentRequest('search_route', [
            'query' => 'test',
            'page' => '3',
            'sortBy' => 'popularity',
            'category' => 'music~~movies',
            'priceMin' => '20',
            'priceMax' => '200',
            'o_type' => 'accessories',
            'o_popularityMin' => '0',
            'o_popularityMax' => '5',
        ]);

        $query = new Query();
        $search = $this->createStub(SearchInterface::class);
        $search->method('getFacets')->willReturn([
            new Facet('category', 'category'),
            new Facet('price', 'price', RangeInput::class),
            new Facet('o.type', 'accessories'),
            new Facet('o.popularity', 'popularity', RangeInput::class),
        ]);
        $search->method('getAvailableSorts')->willReturn([
            new Sort(null, 'Relevance'),
            new Sort('price', 'Price'),
            new Sort('popularity', 'Popularity'),
        ]);

        $formater->applyFilters($currentRequest, $search, $query);

        $this->assertSame('test', $query->getQueryString());

        $this->assertSame(3, $query->getCurrentPage());
        $this->assertSame('popularity', $query->getActiveSort());

        $filters = $query->getActiveFilters();
        $this->assertCount(4, $filters);

        /** @var TermFilter $termFilter */
        $termFilter = $filters['category'];
        $this->assertInstanceOf(TermFilter::class, $termFilter);
        $this->assertSame('category', $termFilter->getProperty());
        $this->assertSame(['music', 'movies'], $termFilter->getValues());

        /** @var RangeFilter $rangeFilter */
        $rangeFilter = $filters['price'];
        $this->assertInstanceOf(RangeFilter::class, $rangeFilter);
        $this->assertSame('price', $rangeFilter->getProperty());
        $this->assertSame(20.0, $rangeFilter->getMin());
        $this->assertSame(200.0, $rangeFilter->getMax());

        /** @var TermFilter $termFilter */
        $termFilter = $filters['o.type'];
        $this->assertInstanceOf(TermFilter::class, $termFilter);
        $this->assertSame('o.type', $termFilter->getProperty());
        $this->assertSame(['accessories'], $termFilter->getValues());

        /** @var RangeFilter $rangeFilter */
        $rangeFilter = $filters['o.popularity'];
        $this->assertInstanceOf(RangeFilter::class, $rangeFilter);
        $this->assertSame('o.popularity', $rangeFilter->getProperty());
        $this->assertSame(0.0, $rangeFilter->getMin());
        $this->assertSame(5.0, $rangeFilter->getMax());
    }

    public function testClearParameters(): void
    {
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $formater = new DefaultUrlFormater($urlGenerator);

        $currentRequest = new CurrentRequest('search_route', [
            'page' => 2,
            'sortBy' => 'price_asc',
            'extraParam' => 'value',
        ]);

        $search = $this->createStub(SearchInterface::class);
        $search->method('getFacets')->willReturn([
            new Facet('category', 'category'),
        ]);

        $query = new Query();
        $query->setCurrentPage(2)->setActiveSort('price_asc');

        $urlGenerator->expects($this->once())
            ->method('generate')
            ->with(
                'search_route',
                ['extraParam' => 'value', 'sortBy' => 'price_asc', 'page' => 2],
                UrlGeneratorInterface::ABSOLUTE_URL
            );

        $formater->generateUrl($currentRequest, $search, $query);
    }

    public function testApplyFiltersWithInvalidSort(): void
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $formater = new DefaultUrlFormater($urlGenerator);

        $currentRequest = new CurrentRequest('search_route', [
            'sortBy' => 'malicious_sort',
        ]);

        $query = new Query();
        $search = $this->createStub(SearchInterface::class);
        $search->method('getFacets')->willReturn([]);
        $search->method('getAvailableSorts')->willReturn([
            new Sort('price', 'Price'),
            new Sort('name', 'Name'),
        ]);

        $formater->applyFilters($currentRequest, $search, $query);

        $this->assertNull($query->getActiveSort());
    }

    public function testApplyFiltersWithNegativePage(): void
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $formater = new DefaultUrlFormater($urlGenerator);

        $currentRequest = new CurrentRequest('search_route', [
            'page' => '-5',
        ]);

        $query = new Query();
        $search = $this->createStub(SearchInterface::class);
        $search->method('getFacets')->willReturn([]);

        $formater->applyFilters($currentRequest, $search, $query);

        $this->assertSame(1, $query->getCurrentPage());
    }

    public function testApplyFiltersWithLongQueryString(): void
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $formater = new DefaultUrlFormater($urlGenerator);

        $longQuery = str_repeat('a', 1500);
        $currentRequest = new CurrentRequest('search_route', [
            'query' => $longQuery,
        ]);

        $query = new Query();
        $search = $this->createStub(SearchInterface::class);
        $search->method('getFacets')->willReturn([]);

        $formater->applyFilters($currentRequest, $search, $query);

        $this->assertSame(1000, mb_strlen($query->getQueryString()));
        $this->assertSame(str_repeat('a', 1000), $query->getQueryString());
    }

    public function testApplyFiltersWithEmptyTermValues(): void
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $formater = new DefaultUrlFormater($urlGenerator);

        $currentRequest = new CurrentRequest('search_route', [
            'category' => 'books~~~~electronics',
        ]);

        $query = new Query();
        $search = $this->createStub(SearchInterface::class);
        $search->method('getFacets')->willReturn([
            new Facet('category', 'Category'),
        ]);

        $formater->applyFilters($currentRequest, $search, $query);

        $filters = $query->getActiveFilters();
        $this->assertCount(1, $filters);

        /** @var TermFilter $termFilter */
        $termFilter = $filters['category'];

        $this->assertSame(['books', 'electronics'], $termFilter->getValues());
    }

    public function testApplyFiltersWithTooManyTermValues(): void
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $formater = new DefaultUrlFormater($urlGenerator);

        $values = array_map(static fn ($i) => 'value'.$i, range(1, 150));
        $currentRequest = new CurrentRequest('search_route', [
            'category' => implode('~~', $values),
        ]);

        $query = new Query();
        $search = $this->createStub(SearchInterface::class);
        $search->method('getFacets')->willReturn([
            new Facet('category', 'Category'),
        ]);

        $formater->applyFilters($currentRequest, $search, $query);

        $filters = $query->getActiveFilters();
        $this->assertCount(1, $filters);

        /** @var TermFilter $termFilter */
        $termFilter = $filters['category'];

        $this->assertCount(100, $termFilter->getValues());
    }

    public function testApplyFiltersWithInvalidRangeMinMax(): void
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $formater = new DefaultUrlFormater($urlGenerator);

        $currentRequest = new CurrentRequest('search_route', [
            'priceMin' => '100',
            'priceMax' => '50',
        ]);

        $query = new Query();
        $search = $this->createStub(SearchInterface::class);
        $search->method('getFacets')->willReturn([
            new Facet('price', 'Price', RangeInput::class),
        ]);

        $formater->applyFilters($currentRequest, $search, $query);

        $this->assertCount(0, $query->getActiveFilters());
    }

    public function testApplyFiltersIgnoresNonExistentFacets(): void
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $formater = new DefaultUrlFormater($urlGenerator);

        $currentRequest = new CurrentRequest('search_route', [
            'maliciousFacet' => 'value1~~value2',
            'anotherBadFacet' => 'test',
        ]);

        $query = new Query();
        $search = $this->createStub(SearchInterface::class);
        $search->method('getFacets')->willReturn([
            new Facet('category', 'Category'),
        ]);

        $formater->applyFilters($currentRequest, $search, $query);

        $this->assertCount(0, $query->getActiveFilters());
    }

    public function testApplyFiltersWithValidRangeValues(): void
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $formater = new DefaultUrlFormater($urlGenerator);

        $currentRequest = new CurrentRequest('search_route', [
            'priceMin' => '10.5',
            'priceMax' => '99.9',
        ]);

        $query = new Query();
        $search = $this->createStub(SearchInterface::class);
        $search->method('getFacets')->willReturn([
            new Facet('price', 'Price', RangeInput::class),
        ]);

        $formater->applyFilters($currentRequest, $search, $query);

        $this->assertCount(1, $query->getActiveFilters());

        /** @var RangeFilter $rangeFilter */
        $rangeFilter = $query->getActiveFilters()['price'];
        $this->assertInstanceOf(RangeFilter::class, $rangeFilter);
        $this->assertSame(10.5, $rangeFilter->getMin());
        $this->assertSame(99.9, $rangeFilter->getMax());
    }

    /**
     * A date facet (Widget::Date, RangeInput) puts dates in the URL. Casting them to float turned
     * computedAtMin=2026-12-01 into 2026, which PostgreSQL rejects as a timestamp.
     */
    public function testDateRangeParametersStayDates(): void
    {
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturnCallback(static fn ($route, $params): string => 'https://example.com/search?'.http_build_query($params));
        $formatter = new DefaultUrlFormater($router);
        $search = $this->createStub(SearchInterface::class);
        $search->method('getFacets')->willReturn([new Facet('computedAt', 'Computed', RangeInput::class), new Facet('score', 'Score', RangeInput::class)]);
        $search->method('getAvailableHitsPerPage')->willReturn([12]);

        $query = new Query();
        $formatter->applyFilters(new CurrentRequest('search', ['computedAtMin' => '2026-12-01', 'computedAtMax' => '2026-12-31', 'scoreMin' => '0.5']), $search, $query);

        $filter = $query->getActiveFilter('computedAt');
        self::assertInstanceOf(RangeFilter::class, $filter);
        self::assertInstanceOf(\DateTimeImmutable::class, $filter->getMin());
        self::assertSame('2026-12-01 00:00:00.000000', $filter->getMin()->format('Y-m-d H:i:s.u'));
        // A day given as the upper bound includes that whole day.
        self::assertSame('2026-12-31 23:59:59.999999', $filter->getMax()->format('Y-m-d H:i:s.u'));
        self::assertSame(0.5, $query->getActiveFilter('score')->getMin(), 'numbers are still numbers');

        $url = $formatter->generateUrl(new CurrentRequest('search', []), $search, $query);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        self::assertSame('2026-12-01', $params['computedAtMin']);
        self::assertSame('2026-12-31', $params['computedAtMax']);

        $timed = new Query();
        $formatter->applyFilters(new CurrentRequest('search', ['computedAtMin' => '2026-12-01T08:30:00+00:00']), $search, $timed);
        self::assertSame('2026-12-01T08:30:00+00:00', $timed->getActiveFilter('computedAt')->getMin()->format(\DateTimeInterface::ATOM));
    }

    public function testUnreadableOrInvertedDateRangesAreIgnored(): void
    {
        $formatter = new DefaultUrlFormater($this->createStub(UrlGeneratorInterface::class));
        $search = $this->createStub(SearchInterface::class);
        $search->method('getFacets')->willReturn([new Facet('computedAt', 'Computed', RangeInput::class)]);

        foreach ([
            ['computedAtMin' => 'yesterday-ish'],
            ['computedAtMin' => '2026-13-45'],
            ['computedAtMin' => '2026-12-31', 'computedAtMax' => '2026-12-01'],
            ['computedAtMin' => '2026-12-01', 'computedAtMax' => '5'],
        ] as $parameters) {
            $query = new Query();
            $formatter->applyFilters(new CurrentRequest('search', $parameters), $search, $query);
            self::assertNull($query->getActiveFilter('computedAt'), json_encode($parameters));
        }
    }
}
