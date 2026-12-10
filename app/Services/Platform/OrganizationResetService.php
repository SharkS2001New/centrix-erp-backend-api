<?php

namespace App\Services\Platform;

use App\Models\Organization;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class OrganizationResetService
{
    private const PRESERVED_TABLES = [
        'organizations',
        'users',
        'roles',
        'permissions',
        'role_permissions',
        'mobile_role_permissions',
        'user_permission_overrides',
        'user_roles',
        'role_user',
        'model_has_roles',
        'model_has_permissions',
        'role_has_permissions',
        'branches',
        'locations',
        'warehouses',
        'organization_settings',
        'system_settings',
        'platform_plans',
        'platform_subscriptions',
        'organization_licenses',
        'organization_contracts',
        'personal_access_tokens',
    ];

    /**
     * @return array{message: string, deleted_records: int}
     */
    public function reset(Organization $organization): array
    {
        return DB::transaction(function () use ($organization): array {
            $organizationId = (int) $organization->id;
            $userIds = DB::table('users')
                ->where('organization_id', $organizationId)
                ->pluck('id')
                ->all();
            $tables = $this->baseTables();
            $tableSet = array_fill_keys($tables, true);
            $foreignKeysByParent = [];

            foreach ($tables as $childTable) {
                foreach (Schema::getForeignKeys($childTable) as $foreignKey) {
                    $parentTable = (string) ($foreignKey['foreign_table'] ?? '');
                    if (isset($tableSet[$parentTable])) {
                        $foreignKeysByParent[$parentTable][] = [
                            'table' => $childTable,
                            'columns' => $foreignKey['columns'],
                            'foreign_columns' => $foreignKey['foreign_columns'],
                        ];
                    }
                }
            }

            $keysByTable = [];
            $processedKeys = [];
            $queue = [];

            foreach ($tables as $table) {
                if (in_array($table, self::PRESERVED_TABLES, true)) {
                    continue;
                }
                if (! Schema::hasColumn($table, 'organization_id') && ! Schema::hasColumn($table, 'user_id')) {
                    continue;
                }

                $query = DB::table($table);
                if (Schema::hasColumn($table, 'organization_id')) {
                    $query->where('organization_id', $organizationId);
                } elseif ($userIds !== []) {
                    $query->whereIn('user_id', $userIds);
                } else {
                    continue;
                }

                $keys = $this->primaryKeys($table, $query);
                $this->addKeys($table, $keys, $keysByTable, $processedKeys, $queue);
            }

            while ($queue !== []) {
                [$parentTable, $parentKeys] = array_shift($queue);
                $parentKeyColumns = $this->identityColumns($parentTable);

                foreach ($foreignKeysByParent[$parentTable] ?? [] as $foreignKey) {
                    $childTable = $foreignKey['table'];
                    if (in_array($childTable, self::PRESERVED_TABLES, true)) {
                        continue;
                    }

                    $foreignColumns = $foreignKey['foreign_columns'];
                    $parentValues = collect();
                    foreach (array_chunk($parentKeys, 400) as $keyChunk) {
                        $parentValues = $parentValues->concat(
                            $this->queryByKeys($parentTable, $parentKeyColumns, $keyChunk)
                                ->distinct()
                                ->get($foreignColumns),
                        );
                    }
                    $parentTuples = $this->uniqueTuples(
                        $parentValues->map(fn ($row) => array_values((array) $row))->all(),
                    );
                    if ($parentTuples === []) {
                        continue;
                    }

                    $childQuery = DB::table($childTable);
                    $this->whereTuples($childQuery, $foreignKey['columns'], $parentTuples);
                    if (Schema::hasColumn($childTable, 'organization_id')) {
                        $childQuery->where('organization_id', $organizationId);
                    } elseif (Schema::hasColumn($childTable, 'user_id')) {
                        if ($userIds === []) {
                            continue;
                        }
                        $childQuery->whereIn('user_id', $userIds);
                    }

                    $childKeys = $this->primaryKeys($childTable, $childQuery);
                    $this->addKeys($childTable, $childKeys, $keysByTable, $processedKeys, $queue);
                }
            }

            $deletedRecords = 0;
            Schema::disableForeignKeyConstraints();
            try {
                foreach (array_reverse(array_keys($keysByTable)) as $table) {
                    $primaryKey = $this->identityColumns($table);
                    foreach (array_chunk($keysByTable[$table], 400) as $keyChunk) {
                        $deletedRecords += $this->queryByKeys($table, $primaryKey, $keyChunk)->delete();
                    }
                }
            } finally {
                Schema::enableForeignKeyConstraints();
            }

            $settings = is_array($organization->module_settings) ? $organization->module_settings : [];
            unset($settings['platform_demo']);
            $organization->module_settings = $settings;
            $organization->save();

            return [
                'message' => 'Organization data was reset. Organization settings, users, roles, permissions, branches, locations, and subscription access were preserved.',
                'deleted_records' => $deletedRecords,
            ];
        });
    }

    /** @return list<string> */
    private function baseTables(): array
    {
        if (DB::getDriverName() === 'mysql') {
            return array_map(
                fn ($row) => (string) $row->name,
                DB::select(
                    'SELECT TABLE_NAME AS name FROM information_schema.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = ?',
                    ['BASE TABLE'],
                ),
            );
        }

        return collect(Schema::getTables())->pluck('name')->map(fn ($name) => (string) $name)->all();
    }

    /** @return list<string> */
    private function identityColumns(string $table): array
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['primary'] ?? false) === true) {
                return $index['columns'];
            }
        }

        $nonNullableColumns = collect(Schema::getColumns($table))
            ->filter(fn (array $column) => ($column['nullable'] ?? true) === false)
            ->pluck('name')
            ->all();
        foreach (Schema::getIndexes($table) as $index) {
            if (
                ($index['unique'] ?? false) === true
                && array_diff($index['columns'], $nonNullableColumns) === []
            ) {
                return $index['columns'];
            }
        }

        throw new RuntimeException("Cannot safely reset organization data: table {$table} has no stable key.");
    }

    /**
     * @param  list<string>  $columns
     * @return list<list<mixed>>
     */
    private function primaryKeys(string $table, Builder $query): array
    {
        if (! $query->exists()) {
            return [];
        }

        $columns = $this->identityColumns($table);

        return $this->uniqueTuples(
            $query->select($columns)->distinct()->get()->map(
                fn ($row) => array_values((array) $row),
            )->all(),
        );
    }

    /**
     * @param  list<list<mixed>>  $keys
     * @param  array<string, list<list<mixed>>>  $keysByTable
     * @param  array<string, array<string, true>>  $processedKeys
     * @param  list<array{0: string, 1: list<list<mixed>>}>  $queue
     */
    private function addKeys(
        string $table,
        array $keys,
        array &$keysByTable,
        array &$processedKeys,
        array &$queue,
    ): void {
        $newKeys = [];
        foreach ($keys as $key) {
            $fingerprint = json_encode($key, JSON_THROW_ON_ERROR);
            if (isset($processedKeys[$table][$fingerprint])) {
                continue;
            }
            $processedKeys[$table][$fingerprint] = true;
            $keysByTable[$table][] = $key;
            $newKeys[] = $key;
        }
        if ($newKeys !== []) {
            $queue[] = [$table, $newKeys];
        }
    }

    /**
     * @param  list<string>  $columns
     * @param  list<list<mixed>>  $keys
     */
    private function queryByKeys(string $table, array $columns, array $keys): Builder
    {
        $query = DB::table($table);
        $this->whereTuples($query, $columns, $keys);

        return $query;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<list<mixed>>  $tuples
     */
    private function whereTuples(Builder $query, array $columns, array $tuples): void
    {
        foreach (array_chunk($tuples, 300) as $chunkIndex => $chunk) {
            $method = $chunkIndex === 0 ? 'where' : 'orWhere';
            $query->{$method}(function (Builder $tupleQuery) use ($columns, $chunk): void {
                foreach ($chunk as $tuple) {
                    $tupleQuery->orWhere(function (Builder $rowQuery) use ($columns, $tuple): void {
                        foreach ($columns as $index => $column) {
                            $rowQuery->where($column, $tuple[$index]);
                        }
                    });
                }
            });
        }
    }

    /**
     * @param  list<list<mixed>>  $tuples
     * @return list<list<mixed>>
     */
    private function uniqueTuples(array $tuples): array
    {
        $unique = [];
        foreach ($tuples as $tuple) {
            $unique[json_encode($tuple, JSON_THROW_ON_ERROR)] = $tuple;
        }

        return array_values($unique);
    }
}
