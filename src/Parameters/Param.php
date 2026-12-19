<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Parameters;

/**
 * Describes one adapter parameter: a constructor argument of an AdapterParametersInterface class.
 *
 * The name, type and default come from the constructor itself; this adds what PHP cannot say.
 * ParameterMapper enforces the limits, and `survos:search:params` prints all of it.
 */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
final readonly class Param
{
    public function __construct(
        public string $description = '',
        /** Lowest allowed number; for an int|float parameter, or a string|int one given an int. */
        public int|float|null $min = null,
        public int|float|null $max = null,
        /** Type every element of an array parameter must have: string, int, float or bool. */
        public ?string $items = null,
        /** Regular expression a string value must match. */
        public ?string $pattern = null,
        /** Shown in docs and `survos:search:params`; never used as a default. */
        public mixed $example = null,
    ) {
    }
}
