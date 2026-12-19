<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Parameters;

use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Turns a search's adapter-parameter array into its typed parameters object, and back.
 *
 * The class is the single source of truth: constructor arguments give each parameter's name,
 * type and default, and #[Param] adds a description and limits. Every problem in an array is
 * reported at once, with a suggestion for a misspelled name, instead of OptionsResolver's
 * first-error-wins.
 *
 * Metadata is read once per class by reflection and kept for the process.
 */
final class ParameterMapper
{
    /** @var array<class-string, array<string, ParameterDefinition>> */
    private static array $definitions = [];

    /**
     * @template T of object
     *
     * @param class-string<T>      $class
     * @param array<string, mixed> $parameters
     *
     * @return T
     */
    public static function map(string $class, array $parameters): object
    {
        $definitions = self::definitions($class);
        $errors = [];

        foreach (array_keys($parameters) as $name) {
            if (!isset($definitions[$name])) {
                $suggestion = self::suggest((string) $name, array_keys($definitions));
                $errors[] = sprintf('Unknown option "%s"%s.', $name, null === $suggestion ? '' : sprintf('; did you mean "%s"?', $suggestion));
            }
        }

        $arguments = [];
        foreach ($definitions as $name => $definition) {
            if (!array_key_exists($name, $parameters)) {
                if ($definition->required) {
                    $errors[] = sprintf('"%s" is required.', $name);
                }
                continue;
            }
            [$value, $error] = self::coerce($definition, $parameters[$name]);
            if (null !== $error) {
                $errors[] = sprintf('"%s": %s', $name, $error);
                continue;
            }
            $arguments[$name] = $value;
        }

        if ([] !== $errors) {
            throw new InvalidParametersException($class, $errors);
        }

        $object = new $class(...$arguments);

        // Rules between parameters (k <= numCandidates) live on the class itself.
        if (method_exists($object, 'validate')) {
            $errors = $object->validate();
            if ([] !== $errors) {
                throw new InvalidParametersException($class, $errors);
            }
        }

        return $object;
    }

    /**
     * Enums become their backing value, so the result reads exactly like the array
     * OptionsResolver used to produce.
     *
     * @return array<string, mixed>
     */
    public static function toArray(object $parameters): array
    {
        $array = [];
        foreach (array_keys(self::definitions($parameters::class)) as $name) {
            $value = $parameters->{$name};
            $array[$name] = $value instanceof \BackedEnum ? $value->value : $value;
        }

        return $array;
    }

    /**
     * @param class-string $class
     *
     * @return array<string, ParameterDefinition>
     */
    public static function definitions(string $class): array
    {
        if (isset(self::$definitions[$class])) {
            return self::$definitions[$class];
        }

        $constructor = (new \ReflectionClass($class))->getConstructor()
            ?? throw new \LogicException(sprintf('%s has no constructor to read parameters from.', $class));

        $definitions = [];
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();
            $named = match (true) {
                $type instanceof \ReflectionNamedType => [$type],
                $type instanceof \ReflectionUnionType => $type->getTypes(),
                default => throw new \LogicException(sprintf('%s::$%s needs a declared type.', $class, $parameter->getName())),
            };
            $types = [];
            foreach ($named as $branch) {
                if (!$branch instanceof \ReflectionNamedType) {
                    throw new \LogicException(sprintf('%s::$%s: intersection types are not supported.', $class, $parameter->getName()));
                }
                if ('null' !== $branch->getName()) {
                    $types[] = $branch->getName();
                }
            }
            $attribute = $parameter->getAttributes(Param::class)[0] ?? null;

            $definitions[$parameter->getName()] = new ParameterDefinition(
                name: $parameter->getName(),
                types: $types,
                nullable: $type->allowsNull(),
                required: !$parameter->isDefaultValueAvailable(),
                default: $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null,
                param: $attribute?->newInstance() ?? new Param(),
            );
        }

        return self::$definitions[$class] = $definitions;
    }

    /**
     * Configures an OptionsResolver from the class, for code that still resolves adapter
     * parameters itself (AdapterInterface::configureParameters()). Names, defaults, types,
     * enum values, ranges and descriptions all come from the same metadata as map().
     *
     * @param class-string $class
     */
    public static function configureResolver(OptionsResolver $resolver, string $class): void
    {
        foreach (self::definitions($class) as $name => $definition) {
            if ($definition->required) {
                $resolver->setRequired($name);
            } else {
                $default = $definition->default;
                $resolver->setDefault($name, $default instanceof \BackedEnum ? $default->value : $default);
            }
            if ('' !== $definition->param->description) {
                $resolver->setInfo($name, $definition->param->description);
            }

            $allowed = [];
            foreach ($definition->types as $type) {
                $allowed = [...$allowed, ...match (true) {
                    'float' === $type => ['int', 'float'],
                    'array' === $type && null !== $definition->param->items => [$definition->param->items.'[]'],
                    \Closure::class === $type => ['callable'],
                    is_subclass_of($type, \BackedEnum::class) => [$type, get_debug_type($type::cases()[0]->value)],
                    default => [$type],
                }];
            }
            if ($definition->nullable) {
                $allowed[] = 'null';
            }
            $resolver->setAllowedTypes($name, array_values(array_unique($allowed)));
            $resolver->setAllowedValues($name, static fn (mixed $value): bool => null === self::coerce($definition, $value)[1]);
        }
    }

    /**
     * @return array{0: mixed, 1: ?string} the converted value, or an error
     */
    private static function coerce(ParameterDefinition $definition, mixed $value): array
    {
        if (null === $value) {
            return $definition->nullable ? [null, null] : [null, sprintf('must be %s, not null.', $definition->typeLabel())];
        }

        // An object of a declared class (an EmbeddingProviderInterface) stays that object even if
        // it is also invokable. Otherwise a callable wins over iterable, as ElasticIndexService
        // has always read documentProvider.
        $rank = static fn (string $type): int => match (true) {
            \Closure::class === $type => 1,
            \Traversable::class === $type => 2, // half of `iterable`, which a callable outranks
            class_exists($type) || interface_exists($type) => 0,
            default => 2,
        };
        $types = $definition->types;
        usort($types, static fn (string $a, string $b): int => $rank($a) <=> $rank($b));

        foreach ($types as $type) {
            [$matched, $converted, $error] = self::matchType($type, $value);
            if (null !== $error) {
                return [null, $error];
            }
            if ($matched) {
                return [$converted, self::checkLimits($definition->param, $converted)];
            }
        }

        return [null, sprintf('must be %s, got %s.', $definition->typeLabel(), get_debug_type($value))];
    }

    /**
     * @return array{0: bool, 1: mixed, 2: ?string} matched, converted value, a definite error
     */
    private static function matchType(string $type, mixed $value): array
    {
        return match ($type) {
            'mixed' => [true, $value, null],
            'string' => [is_string($value), $value, null],
            'int' => [is_int($value), $value, null],
            'float' => [is_int($value) || is_float($value), is_int($value) ? (float) $value : $value, null],
            'bool' => [is_bool($value), $value, null],
            'array' => [is_array($value), $value, null],
            'iterable' => [is_iterable($value), $value, null],
            \Closure::class => [is_callable($value), is_callable($value) ? \Closure::fromCallable($value) : $value, null],
            default => self::matchClass($type, $value),
        };
    }

    /**
     * @return array{0: bool, 1: mixed, 2: ?string}
     */
    private static function matchClass(string $type, mixed $value): array
    {
        if ($value instanceof $type) {
            return [true, $value, null];
        }
        if (is_subclass_of($type, \BackedEnum::class) && (is_string($value) || is_int($value))) {
            $case = $type::tryFrom($value);
            if (null === $case) {
                $values = array_map(static fn (\BackedEnum $case): string => var_export($case->value, true), $type::cases());

                return [false, null, sprintf('%s is not one of %s.', var_export($value, true), implode(', ', $values))];
            }

            return [true, $case, null];
        }

        return [false, null, null];
    }

    private static function checkLimits(Param $param, mixed $value): ?string
    {
        if ((is_int($value) || is_float($value)) && !is_finite((float) $value)) {
            return 'must be a finite number.';
        }
        if ((is_int($value) || is_float($value)) && null !== $param->min && $value < $param->min) {
            return sprintf('%s is below the minimum %s.', $value, $param->min);
        }
        if ((is_int($value) || is_float($value)) && null !== $param->max && $value > $param->max) {
            return sprintf('%s is above the maximum %s.', $value, $param->max);
        }
        if (is_string($value) && null !== $param->pattern && 1 !== preg_match($param->pattern, $value)) {
            return sprintf('"%s" does not match %s.', $value, $param->pattern);
        }
        if (is_array($value) && null !== $param->items) {
            foreach ($value as $key => $item) {
                $ok = match ($param->items) {
                    'string' => is_string($item),
                    'int' => is_int($item),
                    'float' => is_int($item) || is_float($item),
                    'bool' => is_bool($item),
                    default => true,
                };
                if (!$ok) {
                    return sprintf('element %s must be %s, got %s.', var_export($key, true), $param->items, get_debug_type($item));
                }
            }
        }

        return null;
    }

    /** @param list<string> $names */
    private static function suggest(string $name, array $names): ?string
    {
        $best = null;
        $distance = 4;
        foreach ($names as $candidate) {
            $d = levenshtein(strtolower($name), strtolower($candidate));
            if ($d < $distance) {
                [$best, $distance] = [$candidate, $d];
            }
        }

        return $best;
    }
}
