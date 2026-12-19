<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Parameters;

/**
 * An adapter whose parameters are a typed object. Searcher maps the search's array into it,
 * stores it on the search, and the adapter reads it with SearchInterface::getAdapterConfig().
 */
interface TypedParametersAdapterInterface
{
    /**
     * @return class-string<AdapterParametersInterface>
     */
    public static function parametersClass(): string;
}
