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

use Survos\SearchBundle\Parameters\AdapterParametersInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

interface SearchInterface
{
    /**
     * @param array<string, mixed> $options
     */
    public function create(array $options = []): static;

    /**
     * @param array<string, mixed> $options
     */
    public function build(array $options = []): void;

    public function getIndexName(): ?string;

    public function getAdapterName(): ?string;

    /**
     * @return int[]
     */
    public function getAvailableHitsPerPage(): array;

    /**
     * @param int[] $availableHitsPerPage
     */
    public function setAvailableHitsPerPage(array $availableHitsPerPage): static;

    public function addAvailableSort(?string $key, string $label): static;

    /**
     * @return Sort[]
     */
    public function getAvailableSorts(): array;

    /**
     * @param array<string, mixed> $props
     */
    public function addFacet(string $property, string $label, ?string $displayComponent = null, array $props = [], ?string $group = null): static;

    /**
     * @return Facet[]
     */
    public function getFacets(): array;

    public function getFacet(string $property): ?Facet;

    public function getEventDispatcher(): EventDispatcher;

    public function addEventSubscriber(EventSubscriberInterface $eventSubscriber): static;

    public function addEventListener(string $eventName, callable $listener, int $priority = 0): static;

    /**
     * @return array<string, mixed>
     */
    public function getAdapterParameters(): array;

    /**
     * An array, or the adapter's typed parameters object (e.g. ElasticsearchParameters), which is
     * stored as its array form.
     *
     * @param array<string, mixed>|AdapterParametersInterface $adapterParameters
     */
    public function setAdapterParameters(array|AdapterParametersInterface $adapterParameters): static;

    /**
     * @return array<string, mixed>
     */
    public function getResolvedAdapterParameters(): array;

    public function getResolvedAdapterParameter(string $name): mixed;

    /**
     * @param array<string, mixed> $resolvedAdapterParameters
     */
    public function setResolvedAdapterParameters(array $resolvedAdapterParameters): static;

    /**
     * The adapter's resolved parameters as its typed object. Searcher stores it before each
     * search; when only an array was resolved (or nothing yet), it is mapped from that.
     *
     * @template T of AdapterParametersInterface
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    public function getAdapterConfig(string $class): AdapterParametersInterface;

    /** Stores the typed parameters and their array form for getResolvedAdapterParameter(). */
    public function setAdapterConfig(AdapterParametersInterface $config): static;

    public function createQuery(): Query;

    public function hasUrlRewriting(): bool;

    public function enableUrlRewriting(): static;

    public function getUrlFormater(): string;

    public function setUrlFormater(string $urlFormater): static;
}
