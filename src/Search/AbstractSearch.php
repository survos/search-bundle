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

namespace Survos\SearchBundle\Search;

use Survos\SearchBundle\Attribute\AsSearch;
use Survos\SearchBundle\Exception\SearchException;
use Survos\SearchBundle\Parameters\AdapterParametersInterface;
use Survos\SearchBundle\Search\Url\DefaultUrlFormater;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Service\ResetInterface;

abstract class AbstractSearch implements SearchInterface, ResetInterface
{
    /** @var int[] */
    private array $availableHitsPerPage = [12];

    /** @var Sort[] */
    private array $availableSorts = [];

    /** @var Facet[] */
    private array $facets = [];

    private ?EventDispatcher $eventDispatcher = null;

    /** @var array<string, mixed> */
    private array $adapterParameters = [];

    /** @var array<string, mixed> */
    private array $resolvedAdapterParameters = [];

    private ?AdapterParametersInterface $adapterConfig = null;

    private bool $urlRewriting = false;

    private ?string $urlFormater = null;

    /**
     * @param array<string, mixed> $options
     */
    public function create(array $options = []): static
    {
        $this->eventDispatcher = new EventDispatcher();
        // Searches are services, so one instance can be built more than once in a single
        // process: a Live Component re-render, two search widgets on a page, or worker-mode
        // request reuse. addFacet()/addAvailableSort() append, so without this the second
        // build() inherits the first one's facets -- and then anything derived from them
        // (adapter facetColumns, and the facetFields/stats aggregations built from those) is
        // computed for a different set than the template renders, giving
        // "Facet stat ... is not found" / "Facet distribution ... is not found".
        $this->reset();
        $this->build($options);

        return $this;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function build(array $options = []): void
    {
    }

    public function getIndexName(): ?string
    {
        if ($attribute = (new \ReflectionClass(static::class))->getAttributes(AsSearch::class)) {
            return $attribute[0]->newInstance()->index;
        }

        return null;
    }

    public function getAdapterName(): ?string
    {
        if ($attribute = (new \ReflectionClass(static::class))->getAttributes(AsSearch::class)) {
            return $attribute[0]->newInstance()->adapter;
        }

        return null;
    }

    /**
     * @return int[]
     */
    public function getAvailableHitsPerPage(): array
    {
        return $this->availableHitsPerPage;
    }

    /**
     * @param int[] $availableHitsPerPage
     */
    public function setAvailableHitsPerPage(array $availableHitsPerPage): static
    {
        $this->availableHitsPerPage = $availableHitsPerPage;

        return $this;
    }

    public function addAvailableSort(?string $key, string $label): static
    {
        $this->availableSorts[] = new Sort($key, $label);

        return $this;
    }

    /**
     * @return Sort[]
     */
    public function getAvailableSorts(): array
    {
        return $this->availableSorts;
    }

    /**
     * @param array<string, mixed> $props
     */
    public function addFacet(string $property, string $label, ?string $displayComponent = null, array $props = [], ?string $group = null): static
    {
        $this->facets[] = (new Facet($property, $label, $displayComponent, $props, $group));

        return $this;
    }

    /**
     * A facet over ids of a related entity: sponsors of a bill, authors of a book.
     *
     * The searched documents store the ids in `$property` (a keyword array); `$relationIndex` holds
     * one document per related entity with its label, display fields and searchable name. The facet
     * lists the most frequent ids under the current query with their labels, and its search box is an
     * autocomplete over the relation index whose suggestions carry their counts in the current results.
     * Filtering is by id. Elasticsearch adapter only.
     *
     *     $this->addRelationFacet('sponsorIds', 'Sponsor', relationIndex: 'sponsors',
     *         labelField: 'name', searchFields: ['name', 'name._2gram', 'name._3gram'],
     *         displayFields: ['party', 'jurisdiction']);
     *
     * @param list<string>         $searchFields  defaults to the label field
     * @param list<string>         $displayFields shown beside the label
     * @param array<string, mixed> $props         RefinementList props, as for addFacet()
     */
    public function addRelationFacet(
        string $property,
        string $label,
        string $relationIndex,
        string $labelField = 'name',
        array $searchFields = [],
        array $displayFields = [],
        string $relationIdField = 'id',
        int $candidates = 100,
        array $props = [],
        ?string $group = null,
    ): static {
        $this->facets[] = new Facet($property, $label, null, $props, $group, new RelationFacet(
            index: $relationIndex,
            labelField: $labelField,
            searchFields: $searchFields,
            displayFields: $displayFields,
            idField: $relationIdField,
            candidates: $candidates,
        ));

        return $this;
    }

    /**
     * @return Facet[]
     */
    public function getFacets(): array
    {
        return $this->facets;
    }

    public function getFacet(string $property): ?Facet
    {
        foreach ($this->getFacets() as $facet) {
            if ($facet->getProperty() === $property) {
                return $facet;
            }
        }

        throw SearchException::facetNotConfigured($property);
    }

    public function getEventDispatcher(): EventDispatcher
    {
        return $this->eventDispatcher;
    }

    public function addEventSubscriber(EventSubscriberInterface $eventSubscriber): static
    {
        $this->eventDispatcher->addSubscriber($eventSubscriber);

        return $this;
    }

    public function addEventListener(string $eventName, callable $listener, int $priority = 0): static
    {
        $this->eventDispatcher->addListener($eventName, $listener, $priority);

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getAdapterParameters(): array
    {
        return $this->adapterParameters;
    }

    /**
     * @param array<string, mixed>|AdapterParametersInterface $adapterParameters
     */
    public function setAdapterParameters(array|AdapterParametersInterface $adapterParameters): static
    {
        // Stored as an array either way: parameter translators and AutoEntitySearch edit it
        // as an array before the adapter resolves it.
        $this->adapterParameters = $adapterParameters instanceof AdapterParametersInterface ? $adapterParameters->toArray() : $adapterParameters;
        $this->adapterConfig = null;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getResolvedAdapterParameters(): array
    {
        return $this->resolvedAdapterParameters;
    }

    public function getResolvedAdapterParameter(string $name): mixed
    {
        return $this->resolvedAdapterParameters[$name] ?? null;
    }

    /**
     * @param array<string, mixed> $resolvedAdapterParameters
     */
    public function setResolvedAdapterParameters(array $resolvedAdapterParameters): static
    {
        $this->resolvedAdapterParameters = $resolvedAdapterParameters;
        $this->adapterConfig = null;

        return $this;
    }

    /**
     * @template T of AdapterParametersInterface
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    public function getAdapterConfig(string $class): AdapterParametersInterface
    {
        if (!$this->adapterConfig instanceof $class) {
            $this->adapterConfig = $class::fromArray($this->resolvedAdapterParameters ?: $this->adapterParameters);
        }

        return $this->adapterConfig;
    }

    public function setAdapterConfig(AdapterParametersInterface $config): static
    {
        $this->resolvedAdapterParameters = $config->toArray();
        $this->adapterConfig = $config;

        return $this;
    }

    public function createQuery(): Query
    {
        $query = new Query();

        if ([] !== $this->availableHitsPerPage) {
            $query->setActiveHitsPerPage(current($this->availableHitsPerPage));
        }

        if ([] !== $this->availableSorts) {
            $defaultSort = current($this->availableSorts);
            $query->setActiveSort($defaultSort->getKey());
        }

        return $query;
    }

    public function enableUrlRewriting(): static
    {
        $this->urlRewriting = true;

        return $this;
    }

    public function hasUrlRewriting(): bool
    {
        return $this->urlRewriting;
    }

    public function getUrlFormater(): string
    {
        return $this->urlFormater ?? DefaultUrlFormater::class;
    }

    public function setUrlFormater(string $urlFormater): static
    {
        $this->urlFormater = $urlFormater;

        return $this;
    }

    public function reset(): void
    {
        unset($this->availableSorts, $this->facets);

        $this->availableSorts = [];
        $this->facets = [];
    }
}
