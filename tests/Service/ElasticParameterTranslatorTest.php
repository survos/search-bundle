<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Tests\Service;

use Doctrine\Persistence\ManagerRegistry;
use Survos\SearchBundle\Adapter\Elasticsearch\ElasticsearchAdapter;
use Survos\SearchBundle\Search\AbstractSearch;
use Survos\SearchBundle\Service\ElasticParameterTranslator;
use Survos\SearchBundle\Tests\Adapter\Doctrine\AbstractDoctrineTestCase;
use Survos\SearchBundle\Tests\Fixtures\Adapter\Doctrine\Foo;

final class ElasticParameterTranslatorTest extends AbstractDoctrineTestCase
{
    /**
     * FILTERABLE_FIELDS may name a path through relations (BillMatch: team.organization.name).
     * The Doctrine adapter joins it; Elasticsearch has to index it as a field of its own, or the
     * facet and its URL filter silently find nothing.
     */
    public function testRelationPathsBecomeKeywordFields(): void
    {
        $search = $this->translate(['brand' => 'brand', 'bar.parent.name' => 'bar.parent.name', 'bar.id' => 'bar.id']);
        $parameters = $search->getAdapterParameters();

        self::assertSame(['type' => 'keyword'], $parameters['mappings']['bar.parent.name']);
        self::assertSame('bar.parent.name', $parameters['facetFields']['bar.parent.name']);
        self::assertContains('bar.parent.name', $parameters['sourceFields']);

        // The leaf keeps its own type: a related id is a number, not a string.
        self::assertSame(['type' => 'long'], $parameters['mappings']['bar.id']);
        self::assertSame('bar.id', $parameters['facetFields']['bar.id']);

        // Own columns are unchanged.
        self::assertSame('brand.keyword', $parameters['facetFields']['brand']);
    }

    public function testAnUnresolvablePathIsStillDropped(): void
    {
        $parameters = $this->translate(['bar.nope' => 'bar.nope', 'brand.name' => 'brand.name'])->getAdapterParameters();

        self::assertArrayNotHasKey('bar.nope', $parameters['mappings']);
        self::assertArrayNotHasKey('brand.name', $parameters['facetFields']);
    }

    /** @param array<string, string> $facetColumns */
    private function translate(array $facetColumns): AbstractSearch
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($this->entityManager);

        $search = new class extends AbstractSearch {
            public function build(array $options = []): void
            {
            }
        };
        $search->setAdapterParameters(['facetColumns' => $facetColumns]);

        $adapter = (new \ReflectionClass(ElasticsearchAdapter::class))->newInstanceWithoutConstructor();
        (new ElasticParameterTranslator($registry))->translate($search, Foo::class, $adapter);

        return $search;
    }
}
