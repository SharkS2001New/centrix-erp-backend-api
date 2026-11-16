<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class EffectiveSaleDate
{
    private static ?bool $columnExists = null;

    private static ?bool $completedColumnExists = null;

    public static function resolve(?Carbon $completedAt, ?Carbon $createdAt = null): string
    {
        // Prefer placed/created date so reports match the sales list "Placed date"
        // and do not shift orders onto a later completion day.
        $timestamp = $createdAt ?? $completedAt ?? now();

        return $timestamp->toDateString();
    }

    public static function columnExists(): bool
    {
        if (self::$columnExists !== null) {
            return self::$columnExists;
        }

        self::$columnExists = (bool) Cache::remember(
            'schema.sales.effective_sale_date',
            86400,
            fn () => Schema::hasTable('sales')
                && Schema::hasColumn('sales', 'effective_sale_date'),
        );

        return self::$columnExists;
    }

    /**
     * @param  EloquentBuilder<mixed>|QueryBuilder  $query
     */
    public static function applyFromToDateFilter(
        EloquentBuilder|QueryBuilder $query,
        ?string $from,
        ?string $to,
        string $alias = 'sales',
    ): void {
        if ($from === null && $to === null) {
            return;
        }

        if (self::columnExists()) {
            if ($from !== null) {
                $query->where("{$alias}.effective_sale_date", '>=', $from);
            }
            if ($to !== null) {
                $query->where("{$alias}.effective_sale_date", '<=', $to);
            }

            return;
        }

        $expression = "DATE(COALESCE({$alias}.completed_at, {$alias}.created_at))";
        if ($from !== null) {
            $query->whereRaw("{$expression} >= ?", [$from]);
        }
        if ($to !== null) {
            $query->whereRaw("{$expression} <= ?", [$to]);
        }
    }

    /**
     * Apply the legacy payment/KRA sale-date rule without wrapping indexed columns.
     *
     * These reports intentionally use completed_at when it exists and created_at as
     * the fallback. Keep that behavior distinct from effective_sale_date, which is
     * the order's placed date.
     *
     * @param  EloquentBuilder<mixed>|QueryBuilder  $query
     */
    public static function applyCompletedOrCreatedDateFilter(
        EloquentBuilder|QueryBuilder $query,
        ?string $from,
        ?string $to,
        string $alias = 'sales',
    ): void {
        if ($from === null && $to === null) {
            return;
        }

        if (self::completedColumnExists()) {
            if ($from !== null) {
                $query->where("{$alias}.completed_sale_date", '>=', $from);
            }
            if ($to !== null) {
                $query->where("{$alias}.completed_sale_date", '<=', $to);
            }

            return;
        }

        $fromTimestamp = $from !== null
            ? Carbon::parse($from)->startOfDay()->toDateTimeString()
            : null;
        $toExclusive = $to !== null
            ? Carbon::parse($to)->addDay()->startOfDay()->toDateTimeString()
            : null;

        $query->where(function ($dateQuery) use ($alias, $fromTimestamp, $toExclusive) {
            $dateQuery->where(function ($completed) use ($alias, $fromTimestamp, $toExclusive) {
                $completed->whereNotNull("{$alias}.completed_at");
                if ($fromTimestamp !== null) {
                    $completed->where("{$alias}.completed_at", '>=', $fromTimestamp);
                }
                if ($toExclusive !== null) {
                    $completed->where("{$alias}.completed_at", '<', $toExclusive);
                }
            })->orWhere(function ($created) use ($alias, $fromTimestamp, $toExclusive) {
                $created->whereNull("{$alias}.completed_at");
                if ($fromTimestamp !== null) {
                    $created->where("{$alias}.created_at", '>=', $fromTimestamp);
                }
                if ($toExclusive !== null) {
                    $created->where("{$alias}.created_at", '<', $toExclusive);
                }
            });
        });
    }

    public static function completedColumnExists(): bool
    {
        if (self::$completedColumnExists !== null) {
            return self::$completedColumnExists;
        }

        self::$completedColumnExists = (bool) Cache::remember(
            'schema.sales.completed_sale_date',
            86400,
            fn () => Schema::hasTable('sales')
                && Schema::hasColumn('sales', 'completed_sale_date'),
        );

        return self::$completedColumnExists;
    }

    /** SQL expression for grouping sales by calendar day in metrics queries. */
    public static function daySqlExpression(string $alias = 'sales'): string
    {
        if (self::columnExists()) {
            return "{$alias}.effective_sale_date";
        }

        return "DATE(COALESCE({$alias}.completed_at, {$alias}.created_at))";
    }

    /**
     * @param  EloquentBuilder<mixed>|QueryBuilder  $query
     */
    public static function applyRange(
        EloquentBuilder|QueryBuilder $query,
        string $from,
        string $to,
        string $column = 'sales.effective_sale_date',
    ): void {
        $query->where($column, '>=', $from)
            ->where($column, '<=', $to);
    }

    /**
     * @param  EloquentBuilder<mixed>|QueryBuilder  $query
     */
    public static function applyRequiredDateRange(
        EloquentBuilder|QueryBuilder $query,
        string $from,
        string $to,
        string $alias = 'sales',
    ): void {
        $query->whereBetween("{$alias}.required_date", [$from, $to]);
    }
}
