<?php

namespace App\Support\Sort;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The «by unit» ordering: building first, then the unit number, both in natural order
 * (2 before 10 before 101). It is the default of every list that shows a unit.
 *
 * The `+ 0` cast reads the leading number of a name, so it works the same on MySQL, MariaDB and
 * the SQLite the tests run on. Rows without a unit (e.g. a building-level reservation) sort last.
 */
final class UnitOrder
{
    public static function apply(EloquentBuilder|QueryBuilder $query, string $building, ?string $unit = null, string $dir = 'asc'): void
    {
        $dir = strtolower($dir) === 'desc' ? 'desc' : 'asc';

        $query->orderByRaw("({$building} is null) asc");
        $query->orderByRaw("(coalesce({$building}, '') + 0) {$dir}");
        $query->orderByRaw("coalesce({$building}, '') {$dir}");
        if ($unit !== null) {
            $query->orderByRaw("({$unit} is null) asc");
            $query->orderByRaw("(coalesce({$unit}, '') + 0) {$dir}");
            $query->orderByRaw("coalesce({$unit}, '') {$dir}");
        }
    }
}
