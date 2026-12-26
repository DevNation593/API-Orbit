<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * LIKE conditions that behave the same on PostgreSQL and SQLite: they ignore
 * case and treat wildcards in the searched text as literals.
 */
final class CaseInsensitiveLike
{
    /** @param string $expression Trusted SQL expression, never user input. */
    public static function contains(Builder $query, string $expression, string $value, string $boolean = 'and'): Builder
    {
        return self::apply($query, $expression, '%'.self::escape($value).'%', $boolean);
    }

    /** @param string $expression Trusted SQL expression, never user input. */
    public static function startsWith(Builder $query, string $expression, string $value): Builder
    {
        return self::apply($query, $expression, self::escape($value).'%', 'and');
    }

    private static function apply(Builder $query, string $expression, string $pattern, string $boolean): Builder
    {
        return $query->whereRaw("LOWER(CAST({$expression} AS TEXT)) LIKE LOWER(?) ESCAPE '!'", [$pattern], $boolean);
    }

    private static function escape(string $value): string
    {
        return strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }
}
