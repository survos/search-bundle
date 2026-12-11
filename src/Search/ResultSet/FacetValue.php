<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Search\ResultSet;

/**
 * One facet value found by a facet value search ({@see \Survos\SearchBundle\Adapter\FacetValueSearchAdapterInterface}).
 *
 * `value` is what a filter on the facet accepts back (the stored keyword, or the related id);
 * `label` is what to show. For a plain facet they are the same.
 */
final readonly class FacetValue implements \JsonSerializable
{
    /**
     * @param array<string, mixed> $details extra display fields of a relation value
     */
    public function __construct(
        public string $value,
        public int $count,
        public ?string $label = null,
        public bool $checked = false,
        public array $details = [],
    ) {
    }

    public function getLabel(): string
    {
        return $this->label ?? $this->value;
    }

    /** @return array{value: string, label: string, count: int, checked: bool, details: array<string, mixed>} */
    public function jsonSerialize(): array
    {
        return [
            'value' => $this->value,
            'label' => $this->getLabel(),
            'count' => $this->count,
            'checked' => $this->checked,
            'details' => $this->details,
        ];
    }
}
