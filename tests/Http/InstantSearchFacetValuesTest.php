<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Tests\Http;

use PHPUnit\Framework\TestCase;
use Survos\SearchBundle\Adapter\AdapterFactoryInterface;
use Survos\SearchBundle\Adapter\AdapterProvider;
use Survos\SearchBundle\Adapter\Elasticsearch\ElasticsearchAdapter;
use Survos\SearchBundle\Adapter\Elasticsearch\ElasticsearchClientInterface;
use Survos\SearchBundle\Adapter\Elasticsearch\ElasticsearchQueryBuilder;
use Survos\SearchBundle\Context\ContextProvider;
use Survos\SearchBundle\Http\InstantSearchGateway;
use Survos\SearchBundle\Search\AbstractSearch;
use Survos\SearchBundle\Search\Searcher;
use Survos\SearchBundle\Search\SearchProvider;
use Symfony\Component\EventDispatcher\EventDispatcher;

/** InstantSearch's searchForFacetValues, sent through search() as {type: 'facet'}. */
final class InstantSearchFacetValuesTest extends TestCase
{
    public function testFacetRequestSearchesValuesServerSideUnderTheOtherFilters(): void
    {
        $bodies = [];
        $client = $this->createStub(ElasticsearchClientInterface::class);
        $client->method('search')->willReturnCallback(static function (string $index, array $body) use (&$bodies): array {
            $bodies[] = $body;

            return ['aggregations' => ['values' => ['buckets' => [['key' => 'adamquaile', 'doc_count' => 1]]]]];
        });

        $response = $this->gateway($client)->search([[
            'type' => 'facet', 'facet' => 'vendor', 'indexName' => 'packages',
            'params' => ['facetQuery' => 'QUAIL', 'maxFacetHits' => 10, 'query' => 'form', 'facetFilters' => [['sourceType:git']]],
        ]]);

        self::assertSame(
            [['value' => 'adamquaile', 'highlighted' => 'adam__ais-highlight__quail__/ais-highlight__e', 'count' => 1]],
            $response['results'][0]['facetHits'],
        );
        self::assertSame(['field' => 'vendor.keyword', 'size' => 10, 'include' => '.*[qQ][uU][aA][iI][lL].*'], $bodies[0]['aggs']['values']['terms']);
        $scope = json_encode($bodies[0]['query']);
        self::assertStringContainsString('"sourceType":["git"]', $scope);
        self::assertStringContainsString('form', $scope);
    }

    public function testFacetRequestRejectsUnknownFacetsAndOversizedQueries(): void
    {
        $gateway = $this->gateway($this->createStub(ElasticsearchClientInterface::class));
        foreach ([
            ['facet' => 'secret', 'params' => ['facetQuery' => 'a']],
            ['facet' => 'vendor', 'params' => ['facetQuery' => str_repeat('a', 101)]],
            ['facet' => 'vendor', 'params' => ['facetQuery' => 'a', 'maxFacetHits' => 1000]],
        ] as $request) {
            try {
                $gateway->search([['type' => 'facet', 'indexName' => 'packages'] + $request]);
                self::fail('Expected rejection of '.json_encode($request));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function gateway(ElasticsearchClientInterface $client): InstantSearchGateway
    {
        $adapter = new ElasticsearchAdapter($client, new ElasticsearchQueryBuilder());
        $factory = $this->createStub(AdapterFactoryInterface::class);
        $factory->method('support')->willReturn(true);
        $factory->method('createAdapter')->willReturn($adapter);
        $search = new class extends AbstractSearch {
            public function getAdapterName(): ?string
            {
                return 'es';
            }

            public function build(array $options = []): void
            {
                $this->addFacet('vendor', 'Vendor')->addFacet('sourceType', 'Source');
                $this->setAdapterParameters([
                    'index' => 'packages',
                    'searchFields' => ['name'],
                    'mappings' => ['vendor' => ['type' => 'text']],
                    'facetFields' => ['vendor' => 'vendor.keyword', 'sourceType' => 'sourceType'],
                    'highlight' => false,
                ]);
            }
        };
        $searcher = new Searcher(new AdapterProvider('es', ['es' => ['dsn' => 'elasticsearch://test']], [$factory]), new ContextProvider(), new EventDispatcher());

        return new InstantSearchGateway(new SearchProvider(['packages' => $search]), $searcher, ['packages']);
    }
}
