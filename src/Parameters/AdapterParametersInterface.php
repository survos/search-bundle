<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Parameters;

/**
 * An adapter's resolved parameters as one typed, immutable object.
 *
 * Implementations are final readonly classes whose promoted constructor arguments are the
 * parameters, each described with #[Param]. Build one from a search's array with fromArray(),
 * or pass one to SearchInterface::setAdapterParameters() directly.
 */
interface AdapterParametersInterface
{
    /**
     * @param array<string, mixed> $parameters
     */
    public static function fromArray(array $parameters): static;

    /**
     * The same values as the array form older code reads through getResolvedAdapterParameter():
     * enums as their backing value.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array;
}
