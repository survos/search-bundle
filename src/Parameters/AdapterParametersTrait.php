<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Parameters;

/**
 * fromArray()/toArray() for an AdapterParametersInterface class, through ParameterMapper.
 */
trait AdapterParametersTrait
{
    /**
     * @param array<string, mixed> $parameters
     */
    public static function fromArray(array $parameters): static
    {
        return ParameterMapper::map(static::class, $parameters);
    }

    /**
     * A copy with some parameters changed, validated like fromArray().
     *
     * @param array<string, mixed> $changes
     */
    public function with(array $changes): static
    {
        return self::fromArray($changes + $this->toArray());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ParameterMapper::toArray($this);
    }
}
