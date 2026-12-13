<?php

declare(strict_types=1);

namespace Nvl\Metafields\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Nvl\Metafields\Models\Metafield;
use Nvl\Metafields\Models\MetafieldDefinitionAssignment;
use Nvl\Metafields\Relations\ExactOwnerTextColumn;
use Nvl\Metafields\Relations\TextColumnComparison;

/** Exact text identity comparisons across integer, UUID and case-insensitive SQL storage. */
final class MetafieldOwnerPredicate
{
    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     */
    public static function equal(Builder $query, string $column, string $value): void
    {
        if (self::isPackageTextColumn($query, $column)) {
            $query->where($column, $value);
        }

        $query->whereRaw(new TextColumnComparison(self::text($query, $column), '?'), [$value]);
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     */
    public static function columns(Builder $query, string $left, string $right): void
    {
        if (self::isPackageTextColumn($query, $left)) {
            $grammar = $query->getQuery()->getGrammar();
            $wrappedLeft = $grammar->wrap($left);
            $wrappedRight = $grammar->wrap($right);
            $driver = $query->getModel()->getConnection()->getDriverName();
            if ($driver === 'pgsql') {
                $query->whereRaw(new TextColumnComparison($wrappedLeft, "CAST({$wrappedRight} AS TEXT) COLLATE \"default\""));
            } elseif ($driver === 'sqlite') {
                $query->whereRaw(new TextColumnComparison($wrappedLeft, "CAST({$wrappedRight} AS TEXT)"));
            }
        }

        $query->whereRaw(new TextColumnComparison(self::text($query, $left), self::text($query, $right)));
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @param  list<string>  $ids
     */
    public static function identifiers(Builder $query, string $column, array $ids): void
    {
        if (self::isPackageTextColumn($query, $column)) {
            $query->whereIn($column, $ids);
        }

        $query->whereIn(new ExactOwnerTextColumn($column, $query->getModel()->getConnection()), $ids);
    }

    /**
     * Determine whether the target column belongs to a Metafields varchar table column so plain B-tree equality is safe.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $query
     */
    private static function isPackageTextColumn(Builder $query, string $column): bool
    {
        $model = $query->getModel();
        if (! $model instanceof Metafield && ! $model instanceof MetafieldDefinitionAssignment) {
            return false;
        }

        $parts = explode('.', $column);
        $leaf = end($parts);

        return in_array($leaf, ['metafieldable_type', 'metafieldable_id', 'owner_type', 'value'], true);
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     */
    private static function text(Builder $query, string $column): string
    {
        return (new ExactOwnerTextColumn($column, $query->getModel()->getConnection()))->getValue($query->getQuery()->getGrammar());
    }
}
