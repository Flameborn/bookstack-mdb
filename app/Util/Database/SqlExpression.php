<?php

namespace BookStack\Util\Database;

use Illuminate\Support\Facades\DB;

/**
 * Builders for the handful of raw SQL fragments where the database systems we
 * support don't share a common syntax.
 */
class SqlExpression
{
    /**
     * Cast the given SQL expression to an integer.
     *
     * MySQL only accepts its own set of cast target types, of which "INTEGER"
     * is not one, whereas PostgreSQL and SQLite both use the standard name.
     */
    public static function castToInteger(string $expression): string
    {
        $type = DB::getDriverName() === 'mysql' ? 'SIGNED' : 'INTEGER';

        return "CAST({$expression} AS {$type})";
    }

    /**
     * Escape a value for use within a LIKE pattern, where it should be matched
     * literally rather than acting as a wildcard or escape character.
     *
     * MySQL and PostgreSQL both treat a backslash as LIKE's escape character, so a
     * literal one has to be doubled up. SQLite's LIKE has no escape character unless
     * given one via an ESCAPE clause, so a backslash is already matched literally
     * and doubling it would search for two of them.
     */
    public static function escapeLikeValue(string $value): string
    {
        if (DB::getDriverName() === 'sqlite') {
            return $value;
        }

        return str_replace('\\', '\\\\', $value);
    }

    /**
     * Build a comparison of a text column's value against the given number.
     *
     * MySQL compares a string column against a number by coercing the string,
     * treating anything non-numeric as zero. SQLite does the same via a cast, but
     * PostgreSQL raises an error rather than coercing, so rows which don't hold a
     * number are filtered out before the comparison is attempted.
     *
     * The column name and operator must both come from trusted input.
     */
    public static function numericComparison(string $column, string $operator, float $value): string
    {
        return match (DB::getDriverName()) {
            'pgsql' => "({$column} ~ '^\\s*-?[0-9]+(\\.[0-9]+)?\\s*$' and ({$column})::text::numeric {$operator} {$value})",
            'sqlite' => "CAST({$column} AS REAL) {$operator} {$value}",
            default => "CAST({$column} AS DECIMAL(30,10)) {$operator} {$value}",
        };
    }
}
