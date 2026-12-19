<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Parameters;

/**
 * One parameter as ParameterMapper reads it from a constructor argument and its #[Param].
 */
final readonly class ParameterDefinition
{
    /**
     * @param list<string> $types builtin names (string, int, …) or class names, in declared order
     */
    public function __construct(
        public string $name,
        public array $types,
        public bool $nullable,
        public bool $required,
        public mixed $default,
        public Param $param,
    ) {
    }

    /** The backed enum among the types, if any. */
    public function enum(): ?string
    {
        foreach ($this->types as $type) {
            if (is_subclass_of($type, \BackedEnum::class)) {
                return $type;
            }
        }

        return null;
    }

    /** The type as it would be written in PHP, e.g. "string|int" or "?RetrievalMode". */
    public function typeLabel(): string
    {
        $short = static fn (string $type): string => match ($type) {
            \Closure::class => 'callable', // any callable is accepted and converted
            default => substr(strrchr('\\'.$type, '\\') ?: $type, 1),
        };
        $types = $this->types;
        if (in_array(\Traversable::class, $types, true) && in_array('array', $types, true)) {
            // PHP reports `iterable` as Traversable|array.
            $types = [...array_diff($types, [\Traversable::class, 'array']), 'iterable'];
        }
        $types = array_map($short, $types);
        if (null !== $this->param->items && ['array'] === $this->types) {
            $types = [$this->param->items.'[]'];
        }

        return ($this->nullable && 1 === count($types) ? '?' : '').implode('|', $types).($this->nullable && count($types) > 1 ? '|null' : '');
    }
}
