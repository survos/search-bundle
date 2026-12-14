<?php

declare(strict_types=1);

namespace Survos\SearchBundle\Search\Filter;

/**
 * The bounds of a {@see RangeFilter}: a number, or a date for a date facet (Widget::Date,
 * RangeInput on a datetime column).
 *
 * Every entry point (URL, live action, plain-array form) reads bounds through here, so a date
 * stays a date all the way to the adapter. Casting to float turned computedAtMin=2026-12-01 into
 * 2026, which PostgreSQL rejects as a timestamp.
 */
final class RangeValue
{
    private const string DAY = 'Y-m-d';

    /**
     * A number, a day ("2026-12-01") or an ISO 8601 date-time. A day given as an upper bound
     * means the end of that day, so max=2026-12-31 includes everything on the 31st.
     *
     * @return int|float|\DateTimeImmutable|false|null null when empty, false when given but unreadable
     */
    public static function parse(mixed $value, bool $upperBound = false): int|float|\DateTimeImmutable|false|null
    {
        if (null === $value || '' === $value) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? $value : false;
        }
        if (!is_string($value)) {
            return false;
        }
        if (is_numeric($value)) {
            $number = $value + 0;

            return is_finite((float) $number) ? $number : false;
        }

        $day = \DateTimeImmutable::createFromFormat('!'.self::DAY, $value);
        if (false !== $day && $day->format(self::DAY) === $value) {
            return $upperBound ? $day->setTime(23, 59, 59, 999999) : $day;
        }

        // ISO 8601 date-times only: no relative phrases ("yesterday") from a URL.
        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})?$/', $value)) {
            return false;
        }
        try {
            $date = new \DateTimeImmutable($value);
        } catch (\Exception) {
            return false;
        }

        // DateTimeImmutable rolls 2026-02-31 over to March: reject what does not round-trip.
        return $date->format(self::DAY) === substr($value, 0, 10) ? $date : false;
    }

    /**
     * Both bounds, or null when the pair cannot make a range: unreadable, a date against a
     * number, or min above max.
     *
     * @return array{0: int|float|\DateTimeImmutable|null, 1: int|float|\DateTimeImmutable|null}|null
     */
    public static function parseRange(mixed $min, mixed $max): ?array
    {
        $min = self::parse($min);
        $max = self::parse($max, upperBound: true);
        if (false === $min || false === $max) {
            return null;
        }
        if (null !== $min && null !== $max) {
            if (($min instanceof \DateTimeImmutable) !== ($max instanceof \DateTimeImmutable) || $min > $max) {
                return null;
            }
        }

        return [$min, $max];
    }

    /**
     * The URL / array form: a number as is, a date as a day when it falls on a day boundary
     * (the start of one, or the end-of-day an upper bound was widened to), else ISO 8601.
     */
    public static function format(int|float|\DateTimeImmutable|null $value): int|float|string|null
    {
        if (!$value instanceof \DateTimeImmutable) {
            return $value;
        }
        $time = $value->format('H:i:s.u');

        return '00:00:00.000000' === $time || '23:59:59.999999' === $time
            ? $value->format(self::DAY)
            : $value->format(\DateTimeInterface::ATOM);
    }
}
