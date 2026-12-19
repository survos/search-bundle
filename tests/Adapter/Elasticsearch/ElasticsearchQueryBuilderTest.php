<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Tests\Adapter\Elasticsearch;

use PHPUnit\Framework\TestCase;
use Survos\SearchBundle\Adapter\Elasticsearch\ElasticsearchParameters;
use Survos\SearchBundle\Adapter\Elasticsearch\ElasticsearchQueryBuilder;
use Survos\SearchBundle\Search\Filter\RangeFilter;
use Survos\SearchBundle\Search\Query;
use Survos\SearchBundle\Search\SearchInterface;

final class ElasticsearchQueryBuilderTest extends TestCase
{
    public function testLexicalQueryUsesMultiMatchAndPagination(): void
    {
        $query = (new Query())
            ->setQueryString('json rpc')
            ->setCurrentPage(2)
            ->setActiveHitsPerPage(10);

        $body = (new ElasticsearchQueryBuilder())->build($query, $this->search([
            'retrievalMode' => 'lexical',
            'searchFields' => ['name^3', 'description'],
        ]));

        self::assertSame(10, $body['size']);
        self::assertSame(10, $body['from']);
        self::assertSame('json rpc', $body['query']['bool']['must'][0]['dis_max']['queries'][0]['multi_match']['query']);
        self::assertArrayNotHasKey('retriever', $body);
    }

    /** A field kept out of _source has no text to highlight from, so it is matched but not highlighted. */
    public function testSourceExcludedFieldsAreSearchedButNotHighlighted(): void
    {
        $body = (new ElasticsearchQueryBuilder())->build((new Query())->setQueryString('budget'), $this->search([
            'searchFields' => ['title^4', 'fullText'],
            'sourceExcludes' => ['fullText'],
            'highlight' => true,
        ]));

        self::assertSame(['title'], array_keys($body['highlight']['fields']));
        self::assertSame(['title^4', 'fullText'], $body['query']['bool']['must'][0]['dis_max']['queries'][0]['multi_match']['fields']);
    }

    public function testFuzzyClauseKeepsTheFirstLetterAndShortWordsExact(): void
    {
        $body = (new ElasticsearchQueryBuilder())->build((new Query())->setQueryString('geo'), $this->search([]));

        $fuzzy = $body['query']['bool']['must'][0]['dis_max']['queries'][1]['multi_match'];
        self::assertSame('AUTO:5,9', $fuzzy['fuzziness']);
        self::assertSame(1, $fuzzy['prefix_length']);
    }

    public function testVectorQueryUsesProvidedVector(): void
    {
        $query = (new Query())->setQueryString('exchange data');

        $body = (new ElasticsearchQueryBuilder())->build($query, $this->search([
            'retrievalMode' => 'vector',
            'queryVector' => [0.1, 0.2, 0.3],
        ]));

        self::assertSame([0.1, 0.2, 0.3], $body['retriever']['knn']['query_vector']);
        self::assertSame('embedding', $body['retriever']['knn']['field']);
        self::assertArrayNotHasKey('query', $body);
    }

    public function testHybridQueryBuildsRrfRetriever(): void
    {
        $query = (new Query())->setQueryString('message between applications');

        $body = (new ElasticsearchQueryBuilder())->build($query, $this->search([
            'retrievalMode' => 'hybrid',
            'queryVector' => static fn (string $text): array => '' === $text ? [] : [1.0, 0.0],
        ]));

        $retrievers = $body['retriever']['rrf']['retrievers'];
        self::assertSame('message between applications', $retrievers[0]['standard']['query']['bool']['must'][0]['dis_max']['queries'][0]['multi_match']['query']);
        self::assertSame([1.0, 0.0], $retrievers[1]['knn']['query_vector']);
        self::assertSame(60, $body['retriever']['rrf']['rank_constant']);
    }

    /** A search scoped within a shared index carries its base filters on every query, text or not. */
    public function testBaseFiltersScopeEveryQuery(): void
    {
        $scope = [['term' => ['role' => 'record']]];
        foreach (['', 'portrait'] as $text) {
            $body = (new ElasticsearchQueryBuilder())->build((new Query())->setQueryString($text), $this->search(['baseFilters' => $scope]));
            self::assertSame($scope, $body['query']['bool']['filter'], 'query "'.$text.'"');
        }
    }

    public function testRankBoostsReorderWithoutFiltering(): void
    {
        $boost = [['constant_score' => ['filter' => ['term' => ['hasImage' => true]], 'boost' => 100]]];
        foreach (['', 'textile'] as $text) {
            $body = (new ElasticsearchQueryBuilder())->build((new Query())->setQueryString($text), $this->search(['rankBoosts' => $boost]));
            self::assertSame($boost, $body['query']['bool']['should'], 'query "'.$text.'"');
            self::assertSame([], $body['query']['bool']['filter']);
            self::assertArrayNotHasKey('minimum_should_match', $body['query']['bool'], 'a should beside a must only scores');
        }
        $plain = (new ElasticsearchQueryBuilder())->build((new Query())->setQueryString('textile'), $this->search([]));
        self::assertArrayNotHasKey('should', $plain['query']['bool']);
    }

    public function testQuotedPhraseDoesNotAllowFuzzyOrPrefixAlternatives(): void
    {
        $body = (new ElasticsearchQueryBuilder())->build((new Query())->setQueryString('"town council"'), $this->search(['searchFields' => ['title^3', 'ocrText']]));
        self::assertSame([['multi_match' => ['query' => 'town council', 'fields' => ['title^3', 'ocrText'], 'type' => 'phrase', 'slop' => 0]]], $body['query']['bool']['must']);
    }

    public function testMixedPhraseAndWordsRequiresBoth(): void
    {
        $body = (new ElasticsearchQueryBuilder())->build((new Query())->setQueryString('"town council" election'), $this->search([]));
        $must = $body['query']['bool']['must'];
        self::assertCount(2, $must);
        self::assertSame('phrase', $must[0]['multi_match']['type']);
        self::assertSame('election', $must[1]['bool']['must'][0]['dis_max']['queries'][0]['multi_match']['query']);
    }

    public function testSemanticModeOverridesLexicalRetrievalAndUsesCutoff(): void
    {
        $query = (new Query())->setSearchMode('semantic')->setQueryString('friends')->setMinimumSimilarity(0.6);
        $body = (new ElasticsearchQueryBuilder())->build($query, $this->search(['queryVector' => [1.0, 0.0]]));
        self::assertSame(1.6, $body['query']['script_score']['min_score']);
        self::assertSame([1.0, 0.0], $body['query']['script_score']['script']['params']['vector']);
        self::assertArrayNotHasKey('retriever', $body);
        self::assertArrayNotHasKey('highlight', $body);
    }

    public function testHybridTabScopesVectorCandidatesWithoutChangingKeywordQuery(): void
    {
        $query = (new Query())->setSearchMode('hybrid')->setQueryString('friends')->setMinimumSimilarity(0.6)->setSemanticCandidates(150);
        $body = (new ElasticsearchQueryBuilder())->build($query, $this->search(['queryVector' => [1.0, 0.0]]));
        $knn = $body['retriever']['rrf']['retrievers'][1]['knn'];
        self::assertSame(150, $knn['k']);
        self::assertSame(150, $knn['num_candidates']);
        self::assertSame(0.6, $knn['similarity']);
        self::assertSame(150, $body['retriever']['rrf']['rank_window_size']);
    }

    public function testDateRangeFilterIsSentAsIsoDates(): void
    {
        $query = (new Query())->addActiveFilter(new RangeFilter(
            'computedAt',
            new \DateTimeImmutable('2026-12-01 00:00:00', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-12-31 23:59:59.999999', new \DateTimeZone('UTC')),
        ));

        $body = (new ElasticsearchQueryBuilder())->build($query, $this->search(['facetFields' => ['computedAt' => 'computedAt']]));

        self::assertContains(
            ['range' => ['computedAt' => ['gte' => '2026-12-01T00:00:00.000+00:00', 'lte' => '2026-12-31T23:59:59.999+00:00']]],
            $body['post_filter']['bool']['filter'],
        );
    }

    private function search(array $overrides): SearchInterface
    {
        $parameters = $overrides + [
            'retrievalMode' => 'lexical',
            'baseFilters' => [], 'rankBoosts' => [],
            'fuzziness' => 'AUTO:5,9',
            'fuzzyPrefixLength' => 1,
            'prefixSearch' => true,
            'searchFields' => ['name', 'description'],
            'sourceFields' => [],
            'facetFields' => [],
            'sortFields' => [],
            'idField' => 'id',
            'mappings' => [],
            'queryVector' => null,
            'embeddingProvider' => null,
            'vectorField' => 'embedding',
            'k' => 20,
            'numCandidates' => 100,
            'rankConstant' => 60,
            'rankWindowSize' => 100,
            'maxFacetValues' => 100,
            'highlight' => false,
            'explain' => false,
        ];

        $search = $this->createStub(SearchInterface::class);
        $search->method('getResolvedAdapterParameter')
            ->willReturnCallback(static fn (string $name): mixed => $parameters[$name]);
        $search->method('getAdapterConfig')->willReturn(ElasticsearchParameters::fromArray($parameters));
        $search->method('getFacets')->willReturn([]);

        return $search;
    }
}
