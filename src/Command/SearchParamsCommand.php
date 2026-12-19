<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Command;

use Survos\SearchBundle\Adapter\AdapterProvider;
use Survos\SearchBundle\Parameters\ParameterDefinition;
use Survos\SearchBundle\Parameters\ParameterMapper;
use Survos\SearchBundle\Parameters\TypedParametersAdapterInterface;
use Survos\SearchBundle\Search\SearchProvider;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand('survos:search:params', 'List the parameters an adapter accepts, with types, defaults, limits and descriptions')]
final readonly class SearchParamsCommand
{
    /**
     * @param array<string, array<string, mixed>> $adapters
     */
    public function __construct(
        private AdapterProvider $adapterProvider,
        private SearchProvider $searchProvider,
        #[Autowire('%survos_search.adapters%')]
        private array $adapters = [],
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Adapter name from survos_search.adapters (e.g. es); omit to list the adapters')]
        ?string $adapter = null,
        #[Option('Also show the values this search resolves to (its adapter is used)')]
        ?string $search = null,
    ): int {
        $searchInstance = null === $search ? null : $this->searchProvider->getSearch($search)->create();
        if (null !== $searchInstance) {
            // The search's own adapter; null there means the configured default.
            $adapter = $searchInstance->getAdapterName() ?? $adapter ?? '';
        }

        if (null === $adapter) {
            $rows = [];
            foreach (array_keys($this->adapters) as $name) {
                $instance = $this->adapterProvider->getAdapter($name);
                $rows[] = [$name, $instance::class, $instance instanceof TypedParametersAdapterInterface ? $instance::parametersClass() : '(untyped: configureParameters only)'];
            }
            $io->table(['Adapter', 'Class', 'Parameters'], $rows);

            return Command::SUCCESS;
        }

        $instance = $this->adapterProvider->getAdapter('' === $adapter ? null : $adapter);
        if (!$instance instanceof TypedParametersAdapterInterface) {
            $io->warning(sprintf('%s has no typed parameters class yet; its options are defined in configureParameters().', $instance::class));

            return Command::SUCCESS;
        }

        $class = $instance::parametersClass();
        $values = $searchInstance?->getAdapterConfig($class)->toArray();

        $io->title(sprintf('%s (%s)', $adapter, $class));
        $rows = [];
        foreach (ParameterMapper::definitions($class) as $name => $definition) {
            $row = [$name, $definition->typeLabel(), self::format($definition->default), self::limits($definition), wordwrap($definition->param->description, 60)];
            if (null !== $values) {
                $value = $values[$name] ?? null;
                $default = $definition->default instanceof \BackedEnum ? $definition->default->value : $definition->default;
                $row[] = ($value === $default ? '' : '* ').self::format($value);
            }
            $rows[] = $row;
        }
        $io->table(['Name', 'Type', 'Default', 'Limits', 'Description', ...(null === $values ? [] : [sprintf('%s (* = set)', $search)])], $rows);

        return Command::SUCCESS;
    }

    private static function limits(ParameterDefinition $definition): string
    {
        $param = $definition->param;
        $limits = [];
        if (null !== $param->min || null !== $param->max) {
            $limits[] = sprintf('%s..%s', $param->min ?? '', $param->max ?? '');
        }
        if (null !== $param->pattern) {
            $limits[] = $param->pattern;
        }
        if (null !== ($enum = $definition->enum())) {
            $limits[] = implode('|', array_map(static fn (\BackedEnum $case): string => (string) $case->value, $enum::cases()));
        }

        return implode("\n", $limits);
    }

    private static function format(mixed $value): string
    {
        return match (true) {
            null === $value => 'null',
            $value instanceof \BackedEnum => (string) $value->value,
            $value instanceof \Closure => 'callable',
            is_object($value) => $value::class,
            is_bool($value) => $value ? 'true' : 'false',
            is_array($value) => [] === $value ? '[]' : mb_strimwidth((string) json_encode($value, \JSON_UNESCAPED_SLASHES), 0, 50, '…'),
            default => (string) $value,
        };
    }
}
