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

namespace Survos\SearchBundle\Search\Filter;

class RangeFilter extends AbstractFilter
{
    public function __construct(
        string $property,
        private int|float|\DateTimeImmutable|null $min = null,
        private int|float|\DateTimeImmutable|null $max = null,
    ) {
        parent::__construct($property);
    }

    public function getMin(): int|float|\DateTimeImmutable|null
    {
        return $this->min;
    }

    public function setMin(int|float|\DateTimeImmutable|null $min): static
    {
        $this->min = $min;

        return $this;
    }

    public function getMax(): int|float|\DateTimeImmutable|null
    {
        return $this->max;
    }

    public function setMax(int|float|\DateTimeImmutable|null $max): static
    {
        $this->max = $max;

        return $this;
    }

    public function hasValues(): bool
    {
        return null !== $this->min || null !== $this->max;
    }
}
