<?php

namespace App\Models\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * Belongs to a product using a tenant-local key and compatible branch scope.
 */
class BelongsToProductByOrganization extends BelongsTo
{
    /** @var array<string, bool> */
    private static array $branchColumnByTable = [];

    public function addConstraints()
    {
        if (static::$constraints) {
            parent::addConstraints();

            $this->query->where(
                $this->related->qualifyColumn('organization_id'),
                '=',
                $this->child->getAttribute('organization_id')
            );
            $this->applyBranchConstraint($this->child->getAttribute('branch_id'));
        }
    }

    public function addEagerConstraints(array $models)
    {
        $this->query->where(function (Builder $query) use ($models) {
            $added = false;

            foreach ($models as $model) {
                $productCode = $this->getForeignKeyFrom($model);
                $organizationId = $model->getAttribute('organization_id');

                if ($productCode === null || $organizationId === null) {
                    continue;
                }

                $added = true;
                $branchId = $model->getAttribute('branch_id');
                $query->orWhere(function (Builder $inner) use ($productCode, $organizationId, $branchId) {
                    $inner->where($this->getQualifiedOwnerKeyName(), '=', $productCode)
                        ->where($this->related->qualifyColumn('organization_id'), '=', $organizationId);
                    $this->applyBranchConstraintTo($inner, $branchId);
                });
            }

            if (! $added) {
                $query->whereRaw('0 = 1');
            }
        });

        $this->ensureOrganizationIdSelected();
    }

    public function match(array $models, Collection $results, $relation)
    {
        $dictionary = [];

        foreach ($results as $result) {
            $ownerKey = $this->getDictionaryKey($this->getRelatedKeyFrom($result));
            if ($ownerKey === null) {
                continue;
            }

            $dictionary[$result->getAttribute('organization_id').'|'.$ownerKey] = $result;
        }

        foreach ($models as $model) {
            $foreign = $this->getForeignKeyFrom($model);
            if ($foreign === null) {
                continue;
            }

            $key = $model->getAttribute('organization_id').'|'.$this->getDictionaryKey($foreign);
            if (isset($dictionary[$key])) {
                $model->setRelation($relation, $dictionary[$key]);
            }
        }

        return $models;
    }

    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        $query = parent::getRelationExistenceQuery($query, $parentQuery, $columns);

        $parentTable = $parentQuery->getModel()->getTable();

        $query->whereColumn(
            $this->related->qualifyColumn('organization_id'),
            '=',
            $parentTable.'.organization_id'
        );

        if (! $this->shouldApplyBranchScope()) {
            return $query;
        }

        return $query->where(function (Builder $branchScope) use ($parentTable): void {
            $branchScope->whereNull($this->related->qualifyColumn('branch_id'));
            if ($this->childTableHasBranchColumn()) {
                $branchScope->orWhereColumn(
                    $this->related->qualifyColumn('branch_id'),
                    '=',
                    $parentTable.'.branch_id',
                );
            }
        });
    }

    public function get($columns = ['*'])
    {
        $this->ensureOrganizationIdSelected();

        return parent::get($columns);
    }

    protected function ensureOrganizationIdSelected(): void
    {
        $columns = $this->query->getQuery()->columns;
        if ($columns === null) {
            return;
        }

        $orgColumn = $this->related->qualifyColumn('organization_id');
        foreach ($columns as $column) {
            if ($column === $orgColumn || $column === 'organization_id') {
                return;
            }
        }

        $this->query->addSelect($orgColumn);
    }

    protected function applyBranchConstraint($branchId): void
    {
        $this->applyBranchConstraintTo($this->query, $branchId);
    }

    protected function applyBranchConstraintTo(Builder $query, $branchId): void
    {
        if (! $this->shouldApplyBranchScope()) {
            return;
        }

        $query->where(function (Builder $scope) use ($branchId): void {
            $scope->whereNull($this->related->qualifyColumn('branch_id'));
            if ($this->childTableHasBranchColumn() && $branchId !== null) {
                $scope->orWhere($this->related->qualifyColumn('branch_id'), '=', $branchId);
            }
        });
    }

    private function shouldApplyBranchScope(): bool
    {
        return $this->childTableHasBranchColumn()
            || $this->getForeignKeyName() !== 'product_id'
            || $this->getOwnerKeyName() !== 'id';
    }

    protected function childTableHasBranchColumn(): bool
    {
        $table = $this->child->getTable();
        if (! array_key_exists($table, self::$branchColumnByTable)) {
            self::$branchColumnByTable[$table] = Schema::hasColumn($table, 'branch_id');
        }

        return self::$branchColumnByTable[$table];
    }
}
