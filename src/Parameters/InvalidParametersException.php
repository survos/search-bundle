<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Parameters;

use Symfony\Component\OptionsResolver\Exception\InvalidArgumentException;

/**
 * Every problem with a parameter array, reported together.
 *
 * Extends OptionsResolver's InvalidArgumentException so code that caught the resolver's
 * UndefinedOptionsException/InvalidOptionsException through that parent still catches this.
 */
final class InvalidParametersException extends InvalidArgumentException
{
    /**
     * @param class-string $class
     * @param list<string> $errors
     */
    public function __construct(public readonly string $class, public readonly array $errors)
    {
        $short = substr(strrchr('\\'.$class, '\\') ?: $class, 1);

        parent::__construct(sprintf("Invalid %s:\n - %s", $short, implode("\n - ", $errors)));
    }
}
