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

namespace Survos\SearchBundle\Search\ResultSet;

readonly class FacetStat
{
    public function __construct(
        private string $property,
        private int|float|\DateTimeImmutable $min,
        private int|float|\DateTimeImmutable $max,
        private int|float|\DateTimeImmutable|null $userMin = null,
        private int|float|\DateTimeImmutable|null $userMax = null,
    ) {
    }

    public function getProperty(): string
    {
        return $this->property;
    }

    public function getMin(): float|int|\DateTimeImmutable
    {
        return $this->min;
    }

    public function getMax(): float|int|\DateTimeImmutable
    {
        return $this->max;
    }

    public function getUserMin(): float|int|\DateTimeImmutable|null
    {
        return $this->userMin;
    }

    public function getUserMax(): float|int|\DateTimeImmutable|null
    {
        return $this->userMax;
    }
}
