<?php

namespace App\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * ?per_page=N, clamped to 1..100 (default 25).
     */
    protected function perPage(Request $request): int
    {
        return max(1, min(100, $request->integer('per_page', 25)));
    }

    /**
     * Case-insensitive "contains" search over several columns. Portable across
     * SQLite and PostgreSQL (whose LIKE is case-sensitive), with LIKE
     * wildcards in the term escaped.
     *
     * @param  Builder<Model>  $query
     * @param  list<string>  $columns  trusted column names (never user input)
     */
    protected function applySearch(Builder $query, string $term, array $columns): void
    {
        $term = trim($term);
        if ($term === '') {
            return;
        }

        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($term)).'%';

        $query->where(function (Builder $where) use ($columns, $like): void {
            foreach ($columns as $column) {
                $where->orWhereRaw("lower({$column}) like ? escape '\\'", [$like]);
            }
        });
    }
}
