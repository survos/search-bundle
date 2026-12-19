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

use Survos\SearchBundle\Adapter\AdapterInterface;
use Survos\SearchBundle\Adapter\AdapterProvider;
use Survos\SearchBundle\Adapter\FacetValueSearchAdapterInterface;
use Survos\SearchBundle\Context\ContextProvider;
use Survos\SearchBundle\Event\PostSearchEvent;
use Survos\SearchBundle\Event\PreSearchEvent;
use Survos\SearchBundle\EventSubscriber\ContextSubscriber;
use Survos\SearchBundle\Parameters\TypedParametersAdapterInterface;
use Survos\SearchBundle\Search\ResultSet\FacetValue;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

readonly class Searcher
{
    public function __construct(
        private AdapterProvider $adapterProvider,
        private ContextProvider $contextProvider,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public function supportsSemanticSearch(SearchInterface $search): bool
    {
        $adapter = $this->adapterProvider->getAdapter($search->getAdapterName());
        if ($adapter instanceof \Survos\SearchBundle\Adapter\SemanticSearchAdapterInterface) {
            return $adapter->supportsSemanticSearch($search);
        }

        // Existing Doctrine searches can supply their own semantic predicate hook.
        return (bool) ($search->getResolvedAdapterParameters()['smartSearchAvailable'] ?? false);
    }

    public function supportsHybridSearch(SearchInterface $search): bool
    {
        $adapter = $this->adapterProvider->getAdapter($search->getAdapterName());

        return $adapter instanceof \Survos\SearchBundle\Adapter\HybridSearchAdapterInterface
            && $adapter->supportsHybridSearch($search);
    }

    public function search(Query $query, SearchInterface $search): ResultSet\ResultSet
    {
        $searchEventDispatcher = $search->getEventDispatcher();
        $search->addEventSubscriber(new ContextSubscriber($this->contextProvider));

        // Dispatch on the search's own dispatcher (per-search subscribers, e.g.
        // ContextSubscriber) and on the global dispatcher so application/bundle
        // subscribers can hook search events the usual way.
        $preEvent = new PreSearchEvent($query, $search);
        $searchEventDispatcher->dispatch($preEvent);
        $this->eventDispatcher->dispatch($preEvent);

        $adapter = $this->resolveAdapter($search);

        if ('semantic' === $query->getSearchMode() && !$this->supportsSemanticSearch($search)) {
            throw new \LogicException('Smart Search is not available for this dataset and adapter.');
        }

        if ('hybrid' === $query->getSearchMode() && !$this->supportsHybridSearch($search)) {
            throw new \LogicException('Hybrid Search is not available for this dataset and adapter.');
        }

        $results = $adapter->search($query, $search);

        $postEvent = new PostSearchEvent($query, $search, $results);
        $searchEventDispatcher->dispatch($postEvent);
        $this->eventDispatcher->dispatch($postEvent);

        return $results;
    }

    public function supportsFacetValueSearch(SearchInterface $search, string $property): bool
    {
        $adapter = $this->adapterProvider->getAdapter($search->getAdapterName());
        if (!$adapter instanceof FacetValueSearchAdapterInterface) {
            return false;
        }
        if ([] === $search->getResolvedAdapterParameters()) {
            $this->resolveAdapter($search);
        }

        return $adapter->supportsFacetValueSearch($search, $property);
    }

    /**
     * Values of one facet matching `$text`, counted under `$query` without the facet's own filter.
     *
     * PreSearchEvent is dispatched as for a search, so listeners that scope or rewrite the query
     * (tenancy, fixed filters) apply to facet counts too.
     *
     * @return list<FacetValue>
     */
    public function searchFacetValues(Query $query, SearchInterface $search, string $property, string $text, int $limit = 20): array
    {
        $search->getFacet($property); // throws for an unconfigured facet
        $preEvent = new PreSearchEvent($query, $search);
        $search->getEventDispatcher()->dispatch($preEvent);
        $this->eventDispatcher->dispatch($preEvent);

        $adapter = $this->resolveAdapter($search);
        if (!$adapter instanceof FacetValueSearchAdapterInterface || !$adapter->supportsFacetValueSearch($search, $property)) {
            throw new \LogicException(sprintf('Facet "%s" of search "%s" does not support value search with this adapter.', $property, $search::class));
        }

        return $adapter->searchFacetValues($query, $search, $property, $text, $limit);
    }

    private function resolveAdapter(SearchInterface $search): AdapterInterface
    {
        $adapter = $this->adapterProvider->getAdapter($search->getAdapterName());

        if ($adapter instanceof TypedParametersAdapterInterface) {
            // Typed adapters validate through their parameters class: every problem at once,
            // with ranges and suggestions. The array form is stored alongside it.
            $search->setAdapterConfig($adapter::parametersClass()::fromArray($search->getAdapterParameters()));

            return $adapter;
        }

        $optionResolver = new OptionsResolver();
        $adapter->configureParameters($optionResolver);
        $search->setResolvedAdapterParameters($optionResolver->resolve($search->getAdapterParameters()));

        return $adapter;
    }
}
