<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Tests\Parameters;

use PHPUnit\Framework\TestCase;
use Survos\SearchBundle\Adapter\Elasticsearch\ElasticsearchAdapter;
use Survos\SearchBundle\Adapter\Elasticsearch\ElasticsearchClientInterface;
use Survos\SearchBundle\Adapter\Elasticsearch\ElasticsearchParameters;
use Survos\SearchBundle\Adapter\Elasticsearch\ElasticsearchQueryBuilder;
use Survos\SearchBundle\Adapter\Elasticsearch\RetrievalMode;
use Survos\SearchBundle\Adapter\Elasticsearch\VectorSimilarity;
use Survos\SearchBundle\Contract\EmbeddingProviderInterface;
use Survos\SearchBundle\Parameters\InvalidParametersException;
use Survos\SearchBundle\Parameters\ParameterMapper;
use Survos\SearchBundle\Search\AbstractSearch;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class ParameterMapperTest extends TestCase
{
    public function testDefaultsMatchTheFormerOptionsResolverDefaults(): void
    {
        $parameters = ElasticsearchParameters::fromArray([]);

        self::assertSame('AUTO:5,9', $parameters->fuzziness);
        self::assertSame(RetrievalMode::Lexical, $parameters->retrievalMode);
        self::assertSame(0.35, $parameters->minimumSimilarity);
        self::assertSame(10000, $parameters->maxResultWindow);
        self::assertSame('lexical', $parameters->toArray()['retrievalMode']);
    }

    public function testStringsBecomeEnumsAndIntsBecomeFloats(): void
    {
        $parameters = ElasticsearchParameters::fromArray([
            'retrievalMode' => 'hybrid',
            'vectorSimilarity' => 'dot_product',
            'minimumSimilarity' => 1,
            'fuzziness' => 0,
        ]);

        self::assertSame(RetrievalMode::Hybrid, $parameters->retrievalMode);
        self::assertSame(VectorSimilarity::DotProduct, $parameters->vectorSimilarity);
        self::assertSame(1.0, $parameters->minimumSimilarity);
        self::assertSame(0, $parameters->fuzziness);
    }

    public function testEveryProblemIsReportedAtOnce(): void
    {
        try {
            ElasticsearchParameters::fromArray([
                'fuzzyness' => '1',
                'fuzzyPrefixLength' => 99,
                'retrievalMode' => 'semantic',
                'searchFields' => ['title', 3],
                'fuzziness' => 'AUTO:5',
                'highlight' => 'yes',
            ]);
            self::fail('Expected InvalidParametersException.');
        } catch (InvalidParametersException $exception) {
            self::assertSame(ElasticsearchParameters::class, $exception->class);
            self::assertCount(6, $exception->errors);
            $message = $exception->getMessage();
            self::assertStringContainsString('Unknown option "fuzzyness"; did you mean "fuzziness"?', $message);
            self::assertStringContainsString('"fuzzyPrefixLength": 99 is above the maximum 10.', $message);
            self::assertStringContainsString("'semantic' is not one of 'lexical', 'vector', 'hybrid'.", $message);
            self::assertStringContainsString('"searchFields": element 1 must be string, got int.', $message);
            self::assertStringContainsString('"fuzziness": "AUTO:5" does not match', $message);
            self::assertStringContainsString('"highlight": must be bool, got string.', $message);
        }
    }

    public function testCrossFieldRule(): void
    {
        $this->expectException(InvalidParametersException::class);
        $this->expectExceptionMessage('"numCandidates" (10) must be at least "k" (20)');

        ElasticsearchParameters::fromArray(['numCandidates' => 10]);
    }

    public function testCallablesBecomeClosuresButProvidersStayObjects(): void
    {
        $provider = new class implements EmbeddingProviderInterface {
            public function embed(string $text): array
            {
                return [1.0];
            }

            public function __invoke(): never
            {
                throw new \LogicException('Must stay a provider, not become a closure.');
            }
        };

        $parameters = ElasticsearchParameters::fromArray([
            'documentProvider' => [new \ArrayObject([1]), 'getIterator'],
            'documentMapper' => 'array_values',
            'embeddingProvider' => $provider,
        ]);

        self::assertInstanceOf(\Closure::class, $parameters->documentProvider);
        self::assertInstanceOf(\Closure::class, $parameters->documentMapper);
        self::assertSame($provider, $parameters->embeddingProvider);
        self::assertTrue($parameters->supportsSemantic());

        // A plain iterable stays iterable.
        self::assertSame([['id' => 1]], ElasticsearchParameters::fromArray(['documentProvider' => [['id' => 1]]])->documentProvider);
    }

    public function testGeneratedOptionsResolverAgreesWithTheMapper(): void
    {
        $resolver = new OptionsResolver();
        (new ElasticsearchAdapter($this->createStub(ElasticsearchClientInterface::class), new ElasticsearchQueryBuilder()))->configureParameters($resolver);

        $resolved = $resolver->resolve(['retrievalMode' => 'hybrid', 'k' => 5]);
        self::assertSame('hybrid', $resolved['retrievalMode']);
        self::assertSame(ElasticsearchParameters::fromArray(['retrievalMode' => 'hybrid', 'k' => 5])->toArray(), $resolved);
        self::assertStringContainsString('Typo tolerance', (string) $resolver->getInfo('fuzziness'));

        $this->expectException(\Symfony\Component\OptionsResolver\Exception\InvalidOptionsException::class);
        $resolver->resolve(['fuzzyPrefixLength' => -1]);
    }

    public function testSearchAcceptsTheObjectAndMapsArraysLazily(): void
    {
        $search = new class extends AbstractSearch {};
        $search->setAdapterParameters(new ElasticsearchParameters(index: 'bills', fuzziness: '0'));

        self::assertSame('bills', $search->getAdapterParameters()['index']);
        $config = $search->getAdapterConfig(ElasticsearchParameters::class);
        self::assertSame('0', $config->fuzziness);
        self::assertSame($config, $search->getAdapterConfig(ElasticsearchParameters::class));

        // Resolving again (as a test or the CLI path does) replaces the cached object.
        $search->setResolvedAdapterParameters(['index' => 'other']);
        self::assertSame('other', $search->getAdapterConfig(ElasticsearchParameters::class)->index);
    }

    public function testDefinitionsDescribeEveryParameter(): void
    {
        $definitions = ParameterMapper::definitions(ElasticsearchParameters::class);

        self::assertSame(array_keys(ElasticsearchParameters::fromArray([])->toArray()), array_keys($definitions));
        foreach ($definitions as $name => $definition) {
            self::assertNotSame('', $definition->param->description, sprintf('%s has no description.', $name));
        }
        self::assertSame('string[]', $definitions['searchFields']->typeLabel());
        self::assertSame('?int', $definitions['vectorDimensions']->typeLabel());
        self::assertSame('string|int', $definitions['fuzziness']->typeLabel());
    }
}
