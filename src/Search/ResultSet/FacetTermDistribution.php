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

class FacetTermDistribution
{
    private string $property;

    /** @var array<array-key, int> */
    private array $values = [];

    /** @var array<int, mixed> */
    private array $checkedValues = [];

    /** @var array<array-key, string> value => display label, for values whose label is not the value (relation facets) */
    private array $labels = [];

    /** @var array<array-key, array<string, mixed>> value => extra display fields (relation facets) */
    private array $details = [];

    /**
     * False when the engine holds more values than were returned: the facet's search box must then
     * ask the server ({@see \Survos\SearchBundle\Adapter\FacetValueSearchAdapterInterface}) rather
     * than filter the rendered list. Adapters that cannot tell leave it true.
     */
    private bool $complete = true;

    public function getProperty(): string
    {
        return $this->property;
    }

    public function setProperty(string $property): static
    {
        $this->property = $property;

        return $this;
    }

    /**
     * @return array<array-key, int>
     */
    public function getValues(): array
    {
        return $this->values;
    }

    /**
     * @param array<array-key, int> $values
     */
    public function setValues(array $values): static
    {
        $this->values = $values;

        return $this;
    }

    /**
     * @return array<int, mixed>
     */
    public function getCheckedValues(): array
    {
        return $this->checkedValues;
    }

    /**
     * @param array<int, mixed> $checkedValues
     */
    public function setCheckedValues(array $checkedValues): static
    {
        $this->checkedValues = $checkedValues;

        return $this;
    }

    public function isChecked(mixed $value): bool
    {
        return \in_array($value, $this->checkedValues);
    }

    /** @return array<array-key, string> */
    public function getLabels(): array
    {
        return $this->labels;
    }

    /** @param array<array-key, string> $labels */
    public function setLabels(array $labels): static
    {
        $this->labels = $labels;

        return $this;
    }

    public function getLabel(int|string $value): string
    {
        return $this->labels[$value] ?? (string) $value;
    }

    /** @return array<string, mixed> */
    public function getDetails(int|string $value): array
    {
        return $this->details[$value] ?? [];
    }

    /** @param array<array-key, array<string, mixed>> $details */
    public function setDetails(array $details): static
    {
        $this->details = $details;

        return $this;
    }

    public function isComplete(): bool
    {
        return $this->complete;
    }

    public function setComplete(bool $complete): static
    {
        $this->complete = $complete;

        return $this;
    }
}
