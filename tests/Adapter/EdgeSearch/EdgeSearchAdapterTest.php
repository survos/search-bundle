<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Tests\Adapter\EdgeSearch;

use PHPUnit\Framework\TestCase;
use Survos\SearchBundle\Adapter\EdgeSearch\EdgeSearchFactory;
use Survos\SearchBundle\Adapter\EdgeSearch\EdgeSearchParameters;
use Survos\SearchBundle\Search\AbstractSearch;
use Survos\SearchBundle\Search\Filter\RangeFilter;
use Survos\SearchBundle\Search\Filter\TermFilter;
use Survos\SearchBundle\Search\Query;
use Survos\SearchBundle\Search\ResultSet\ResultSet;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class EdgeSearchAdapterTest extends TestCase
{
    /** @var list<array{url: string, body: array<string, mixed>, headers: list<string>}> */
    private array $requests = [];

    /**
     * @param array<string, mixed>       $parameters
     * @param list<array<string, mixed>> $responses  one per request; the last one repeats
     */
    private function search(Query $query, array $parameters = [], array $responses = [[]], int $status = 200, string $dsn = 'edge-search://s%2Fcret@search.test:7801'): ResultSet
    {
        $search = new class extends AbstractSearch {
            public function build(array $options = []): void
            {
                $this->addFacet('kind', 'Kind')->addFacet('year', 'Year');
            }
        };
        $search->build();
        $search->setAdapterConfig(EdgeSearchParameters::fromArray($parameters + ['collection' => 'paper', 'rangeFacets' => ['year']]));
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses, $status): MockResponse {
            $this->requests[] = ['url' => $method.' '.$url, 'body' => json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR), 'headers' => $options['headers']];
            $body = count($responses) > 1 ? array_shift($responses) : $responses[0];

            return new MockResponse(json_encode($body + [
                'hits' => [], 'total' => 0, 'totalExact' => true, 'facets' => new \stdClass(), 'facetsExact' => true,
                'stats' => new \stdClass(), 'partial' => false, 'took' => 1.4,
            ], \JSON_THROW_ON_ERROR), ['http_code' => $status]);
        });

        return (new EdgeSearchFactory($client))->createAdapter($dsn)->search($query, $search);
    }

    public function testSendsTheQueryFiltersFacetsAndSort(): void
    {
        $this->search((new Query())->setQueryString('"for sale"')->setCurrentPage(3)->setActiveHitsPerPage(24)->setActiveSort('date:desc')
            ->addActiveFilter(new TermFilter('kind', ['ad', 'story']))
            ->addActiveFilter(new RangeFilter('year', 1952)), ['baseFilters' => ['paper' => 'rappnews'], 'maxFacetValues' => 50]);

        self::assertSame('POST http://search.test:7801/collections/paper/search', $this->requests[0]['url']);
        self::assertContains('Authorization: Bearer s/cret', $this->requests[0]['headers']);
        self::assertEquals([
            'q' => '"for sale"',
            'filters' => ['paper' => 'rappnews', 'kind' => ['any' => ['ad', 'story']], 'year' => ['gte' => 1952]],
            'facets' => ['kind'], 'disjunctiveFacets' => true, 'facetLimit' => 51, 'stats' => ['year'],
            'sort' => [['field' => 'date', 'dir' => 'desc']], 'highlight' => ['snippetWords' => 30],
            'fuzzy' => true, 'prefix' => true, 'partial' => false, 'page' => 3, 'limit' => 24,
        ], $this->requests[0]['body']);
    }

    public function testAnEmptyQueryOmitsWhatItDoesNotNeed(): void
    {
        $this->search(new Query(), dsn: 'edge-search+https://search.test');

        self::assertSame('POST https://search.test/collections/paper/search', $this->requests[0]['url']);
        foreach (['q', 'filters', 'sort', 'highlight', 'fields'] as $key) {
            self::assertArrayNotHasKey($key, $this->requests[0]['body']);
        }
        self::assertSame([], array_filter($this->requests[0]['headers'], static fn (string $h): bool => str_starts_with($h, 'Authorization')));
    }

    public function testMapsHitsFacetsAndRanges(): void
    {
        $result = $this->search((new Query())->setQueryString('sale')->addActiveFilter(new TermFilter('kind', ['story'])), responses: [[
            'hits' => [['id' => 'a', 'score' => 2.5, 'doc' => ['id' => 'a', 'title' => 'Farm for sale'], 'highlights' => ['title' => 'Farm for <mark>sale</mark>']]],
            'total' => 450, 'facets' => ['kind' => ['ad' => 400, 'story' => 50]], 'stats' => ['year' => ['min' => 1952, 'max' => 1954]],
        ]]);

        self::assertSame(450, $result->getTotalResults());
        $hit = $result->getHits()[0];
        self::assertSame(['_id' => 'a', 'id' => 'a', 'title' => 'Farm for sale'], $hit->getData());
        self::assertSame(['title' => ['Farm for <mark>sale</mark>']], $hit->getMetadata()['highlight']);
        self::assertSame(['story' => 50, 'ad' => 400], $result->getFacetDistributions()['kind']->getValues());
        self::assertTrue($result->getFacetDistributions()['kind']->isComplete());
        self::assertSame(1952, $result->getFacetStats()['year']->getMin());
        self::assertTrue($result->getMetadata()['totalExact']);
    }

    public function testASelectedValueBeyondTheListKeepsItsRealCount(): void
    {
        $result = $this->search((new Query())->addActiveFilter(new TermFilter('kind', ['rare'])), ['maxFacetValues' => 2], [
            ['facets' => ['kind' => ['a' => 9, 'b' => 8, 'c' => 7]]],
            ['facets' => ['kind' => ['a' => 9, 'b' => 8, 'c' => 7, 'rare' => 1]]],
        ]);

        self::assertSame(['rare' => 1, 'a' => 9, 'b' => 8], $result->getFacetDistributions()['kind']->getValues());
        self::assertFalse($result->getFacetDistributions()['kind']->isComplete());
        self::assertCount(2, $this->requests);
        self::assertSame(['kind' => ['any' => ['rare']]], $this->requests[1]['body']['filters']);
    }

    public function testDatesTravelAsIsoStrings(): void
    {
        $result = $this->search((new Query())->addActiveFilter(new RangeFilter('year', null, new \DateTimeImmutable('1954-12-30'))), responses: [
            ['stats' => ['year' => ['min' => '1952-01-03', 'max' => '1954-12-30']]],
        ]);

        self::assertSame(['year' => ['lte' => '1954-12-30']], $this->requests[0]['body']['filters']);
        self::assertEquals(new \DateTimeImmutable('1952-01-03'), $result->getFacetStats()['year']->getMin());
    }

    public function testAVisitorCannotReplaceTheScope(): void
    {
        $this->expectException(\LogicException::class);
        $this->search((new Query())->addActiveFilter(new TermFilter('paper', ['other'])), ['baseFilters' => ['paper' => 'rappnews']]);
    }

    public function testRejectsUnknownSortsAndVectorModes(): void
    {
        foreach ([(new Query())->setActiveSort('newest'), (new Query())->setSearchMode('semantic')] as $query) {
            try {
                $this->search($query);
                self::fail('Expected an exception.');
            } catch (\LogicException) {
                self::assertSame([], $this->requests);
            }
        }
    }

    public function testServerErrorsNameTheCollectionButNotTheToken(): void
    {
        try {
            $this->search(new Query(), responses: [['error' => 'field nope is not filterable']], status: 400);
            self::fail('Expected an exception.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('"paper" (400): field nope is not filterable', $exception->getMessage());
            self::assertStringNotContainsString('s/cret', $exception->getMessage());
        }
    }

    public function testFactorySupportsOnlyItsSchemes(): void
    {
        $factory = new EdgeSearchFactory();
        self::assertTrue($factory->support('edge-search://localhost'));
        self::assertTrue($factory->support('edge-search+https://localhost'));
        self::assertFalse($factory->support('elasticsearch://localhost'));
    }
}
