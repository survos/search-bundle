<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Tests\Adapter\Elasticsearch;

use PHPUnit\Framework\TestCase;
use Survos\SearchBundle\Adapter\Elasticsearch\ElasticsearchAdapter;
use Survos\SearchBundle\Adapter\Elasticsearch\ElasticsearchClientInterface;
use Survos\SearchBundle\Adapter\Elasticsearch\ElasticsearchQueryBuilder;
use Survos\SearchBundle\Search\AbstractSearch;
use Survos\SearchBundle\Search\Filter\TermFilter;
use Survos\SearchBundle\Search\Query;
use Survos\SearchBundle\Service\ElasticIndexNameResolver;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** Large facets: server-side value search, selected values always shown, relation facets. */
final class FacetValueSearchTest extends TestCase
{
    public function testIncludePatternIsCaseInsensitiveAndEscaped(): void
    {
        self::assertSame('.*[vV][iI][rR][gG].*', ElasticsearchQueryBuilder::includePattern(' Virg '));
        self::assertSame('.*[sS][tT]\. +[mM][aA][rR][yY].*', ElasticsearchQueryBuilder::includePattern('st.  mary'));
        self::assertSame('.*[éÉ]\(1\).*', ElasticsearchQueryBuilder::includePattern('É(1)'));
        self::assertNull(ElasticsearchQueryBuilder::includePattern('   '));
    }

    public function testFacetValuesBodyCountsUnderQueryAndOtherFiltersButNotItsOwn(): void
    {
        $search = $this->search();
        $query = (new Query())->setQueryString('budget')
            ->addActiveFilter(new TermFilter('jurisdiction', ['Ohio']))
            ->addActiveFilter(new TermFilter('chamber', ['upper']));

        $body = (new ElasticsearchQueryBuilder())->facetValuesBody($query, $search, 'jurisdiction', 'virg', 15);

        self::assertSame(0, $body['size']);
        self::assertSame(['field' => 'jurisdiction', 'size' => 15, 'include' => '.*[vV][iI][rR][gG].*'], $body['aggs']['values']['terms']);
        $encoded = json_encode($body['query']);
        self::assertStringContainsString('"chamber":["upper"]', $encoded);
        self::assertStringNotContainsString('Ohio', $encoded, 'the facet\'s own filter is excluded, as in the facet list');
        self::assertStringContainsString('budget', $encoded);
    }

    public function testSelectedValuesGetTheirOwnAggregation(): void
    {
        $search = $this->search();
        $query = (new Query())->addActiveFilter(new TermFilter('jurisdiction', ['Virginia', 'Guam']));

        $body = (new ElasticsearchQueryBuilder())->build($query, $search);

        self::assertSame(
            ['terms' => ['field' => 'jurisdiction', 'size' => 2, 'include' => ['Virginia', 'Guam']]],
            $body['aggs']['jurisdiction']['aggs']['selected'],
        );
        self::assertArrayNotHasKey('selected', $body['aggs']['chamber']['aggs']);
    }

    public function testSelectedValueOutsideTopBucketsIsKeptWithItsCountAndIncompleteIsReported(): void
    {
        $client = $this->createStub(ElasticsearchClientInterface::class);
        $client->method('search')->willReturn([
            'hits' => ['total' => ['value' => 10], 'hits' => []],
            'aggregations' => [
                'jurisdiction' => [
                    'values' => ['sum_other_doc_count' => 900, 'buckets' => [['key' => 'Ohio', 'doc_count' => 50]]],
                    'selected' => ['buckets' => [['key' => 'Virginia', 'doc_count' => 7]]],
                ],
                'chamber' => ['values' => ['sum_other_doc_count' => 0, 'buckets' => [['key' => 'upper', 'doc_count' => 10]]]],
                'sponsorIds' => ['values' => ['sum_other_doc_count' => 0, 'buckets' => []]],
            ],
        ]);
        $search = $this->search();
        $query = (new Query())->addActiveFilter(new TermFilter('jurisdiction', ['Virginia', 'Gone']));

        $results = (new ElasticsearchAdapter($client, new ElasticsearchQueryBuilder()))->search($query, $search);

        $jurisdiction = $results->getFacetDistribution('jurisdiction');
        self::assertSame(['Virginia' => 7, 'Gone' => 0, 'Ohio' => 50], $jurisdiction->getValues(), 'selected values first');
        self::assertFalse($jurisdiction->isComplete());
        self::assertTrue($results->getFacetDistribution('chamber')->isComplete());
    }

    public function testPlainFacetValueSearchReturnsStoredValuesWithCounts(): void
    {
        $bodies = [];
        $client = $this->createStub(ElasticsearchClientInterface::class);
        $client->method('search')->willReturnCallback(static function (string $index, array $body) use (&$bodies): array {
            $bodies[] = [$index, $body];

            return ['aggregations' => ['values' => ['buckets' => [
                ['key' => 'Virginia', 'doc_count' => 35407],
                ['key' => 'West Virginia', 'doc_count' => 23925],
            ]]]];
        });
        $query = (new Query())->addActiveFilter(new TermFilter('jurisdiction', ['Virginia']));

        $values = (new ElasticsearchAdapter($client, new ElasticsearchQueryBuilder()))
            ->searchFacetValues($query, $this->search(), 'jurisdiction', 'VIRG', 10);

        self::assertSame('bills', $bodies[0][0]);
        self::assertSame(['Virginia', 'West Virginia'], array_map(static fn ($v) => $v->value, $values));
        self::assertTrue($values[0]->checked);
        self::assertSame(35407, $values[0]->count);
        self::assertFalse($values[1]->checked);
    }

    public function testNumericFacetDoesNotSupportValueSearch(): void
    {
        $adapter = new ElasticsearchAdapter($this->createStub(ElasticsearchClientInterface::class), new ElasticsearchQueryBuilder());

        self::assertFalse($adapter->supportsFacetValueSearch($this->search(), 'year'));
        self::assertTrue($adapter->supportsFacetValueSearch($this->search(), 'jurisdiction'));
        self::assertTrue($adapter->supportsFacetValueSearch($this->search(), 'sponsorIds'));
        self::assertFalse($adapter->supportsFacetValueSearch($this->search(), 'unknown'));
    }

    public function testRelationFacetSearchesTheRelationIndexThenCountsCandidates(): void
    {
        $calls = [];
        $client = $this->createStub(ElasticsearchClientInterface::class);
        $client->method('search')->willReturnCallback(static function (string $index, array $body) use (&$calls): array {
            $calls[] = [$index, $body];
            if ('app_sponsors' === $index) {
                return ['hits' => ['hits' => [
                    ['_id' => 'p1', '_source' => ['id' => 'p1', 'name' => 'Tim Kaine', 'party' => 'Democratic']],
                    ['_id' => 'p2', '_source' => ['id' => 'p2', 'name' => 'Timothy Kaine', 'party' => null]],
                    ['_id' => 'p3', '_source' => ['id' => 'p3', 'name' => 'Kaine Ross', 'party' => 'Republican']],
                ]]];
            }

            return ['aggregations' => ['values' => ['buckets' => [
                ['key' => 'p2', 'doc_count' => 5],
                ['key' => 'p1', 'doc_count' => 9],
            ]]]];
        });
        $adapter = new ElasticsearchAdapter($client, new ElasticsearchQueryBuilder(), new ElasticIndexNameResolver('app_'));

        $values = $adapter->searchFacetValues(new Query(), $this->search(), 'sponsorIds', 'kaine', 10);

        self::assertSame('app_sponsors', $calls[0][0]);
        self::assertSame('bool_prefix', $calls[0][1]['query']['multi_match']['type']);
        self::assertSame(['name', 'name._2gram'], $calls[0][1]['query']['multi_match']['fields']);
        self::assertSame(['p1', 'p2', 'p3'], $calls[1][1]['aggs']['values']['terms']['include']);
        // Most documents first; a candidate with no document under the query (p3) is dropped.
        self::assertSame(['p1', 'p2'], array_map(static fn ($v) => $v->value, $values));
        self::assertSame('Tim Kaine', $values[0]->label);
        self::assertSame(9, $values[0]->count);
        self::assertSame(['party' => 'Democratic'], $values[0]->details);
        self::assertSame([], $values[1]->details);
    }

    public function testRelationFacetListIsLabelledFromTheRelationIndex(): void
    {
        $client = $this->createStub(ElasticsearchClientInterface::class);
        $client->method('search')->willReturnCallback(static function (string $index, array $body): array {
            if ('app_sponsors' === $index) {
                self::assertEqualsCanonicalizing(['p1', 'p9'], $body['query']['terms']['id']);

                return ['hits' => ['hits' => [['_id' => 'p1', '_source' => ['id' => 'p1', 'name' => 'Tim Kaine', 'party' => 'Democratic']]]]];
            }

            return ['hits' => ['total' => ['value' => 3], 'hits' => []], 'aggregations' => [
                'sponsorIds' => [
                    'values' => ['sum_other_doc_count' => 0, 'buckets' => [['key' => 'p1', 'doc_count' => 3]]],
                    'selected' => ['buckets' => []],
                ],
            ]];
        });
        $query = (new Query())->addActiveFilter(new TermFilter('sponsorIds', ['p9']));

        $results = (new ElasticsearchAdapter($client, new ElasticsearchQueryBuilder(), new ElasticIndexNameResolver('app_')))
            ->search($query, $this->search());

        $sponsors = $results->getFacetDistribution('sponsorIds');
        self::assertSame(['p9' => 0, 'p1' => 3], $sponsors->getValues());
        self::assertSame('Tim Kaine', $sponsors->getLabel('p1'));
        self::assertSame('p9', $sponsors->getLabel('p9'), 'an id missing from the relation index shows as itself');
        self::assertSame(['party' => 'Democratic'], $sponsors->getDetails('p1'));
        self::assertFalse($sponsors->isComplete(), 'a relation facet always searches the server');
    }

    private function search(): AbstractSearch
    {
        $search = new class extends AbstractSearch {
            public function build(array $options = []): void
            {
                $this->addFacet('jurisdiction', 'Jurisdiction')
                    ->addFacet('chamber', 'Chamber')
                    ->addFacet('year', 'Year')
                    ->addRelationFacet('sponsorIds', 'Sponsor', relationIndex: 'sponsors', labelField: 'name',
                        searchFields: ['name', 'name._2gram'], displayFields: ['party']);
                $this->setAdapterParameters([
                    'index' => 'bills',
                    'searchFields' => ['title'],
                    'mappings' => ['year' => ['type' => 'integer'], 'jurisdiction' => ['type' => 'keyword']],
                    'highlight' => false,
                ]);
            }
        };
        $search->create();
        $resolver = new OptionsResolver();
        (new ElasticsearchAdapter($this->createStub(ElasticsearchClientInterface::class), new ElasticsearchQueryBuilder()))->configureParameters($resolver);
        $search->setResolvedAdapterParameters($resolver->resolve($search->getAdapterParameters()));

        return $search;
    }
}
