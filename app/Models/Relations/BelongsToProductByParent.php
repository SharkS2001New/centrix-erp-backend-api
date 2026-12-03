<?php

namespace App\Models\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class BelongsToProductByParent extends BelongsTo
{
    /** @var array<int, object> */
    protected array $parentContexts = [];

    public function __construct(
        Builder $query,
        Model $child,
        string $foreignKey,
        string $ownerKey,
        string $relationName,
        protected string $parentTable,
        protected string $parentForeignKey,
    ) {
        parent::__construct($query, $child, $foreignKey, $ownerKey, $relationName);
    }

    public function addConstraints()
    {
        if (! static::$constraints) {
            return;
        }

        parent::addConstraints();
        $parentId = $this->child->getAttribute($this->parentForeignKey);
        $context = $parentId === null
            ? null
            : DB::table($this->parentTable)
                ->where('id', $parentId)
                ->first(['organization_id', 'branch_id']);

        if (! $context) {
            $this->query->whereRaw('0 = 1');

            return;
        }

        $this->applyContextConstraint($this->query, $context);
    }

    public function addEagerConstraints(array $models)
    {
        $parentIds = collect($models)
            ->map(fn (Model $model) => $model->getAttribute($this->parentForeignKey))
            ->filter()
            ->unique()
            ->values();

        $this->parentContexts = $parentIds->isEmpty()
            ? []
            : DB::table($this->parentTable)
                ->whereIn('id', $parentIds)
                ->get(['id', 'organization_id', 'branch_id'])
                ->keyBy('id')
                ->all();

        $this->query->where(function (Builder $query) use ($models): void {
            $added = false;
            foreach ($models as $model) {
                $code = $this->getForeignKeyFrom($model);
                $parentId = $model->getAttribute($this->parentForeignKey);
                $context = $this->parentContexts[$parentId] ?? null;
                if ($code === null || ! $context || $context->organization_id === null) {
                    continue;
                }

                $added = true;
                $query->orWhere(function (Builder $inner) use ($code, $context): void {
                    $inner->where($this->getQualifiedOwnerKeyName(), '=', $code);
                    $this->applyContextConstraint($inner, $context);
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
            $key = $result->getAttribute('organization_id').'|'
                .$this->getDictionaryKey($this->getRelatedKeyFrom($result));
            $dictionary[$key] = $result;
        }

        foreach ($models as $model) {
            $parentId = $model->getAttribute($this->parentForeignKey);
            $context = $this->parentContexts[$parentId] ?? null;
            $code = $this->getForeignKeyFrom($model);
            if (! $context || $context->organization_id === null || $code === null) {
                continue;
            }

            $key = $context->organization_id.'|'.$this->getDictionaryKey($code);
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

        return $query->whereExists(function ($subquery) use ($parentTable): void {
            $subquery->selectRaw('1')
                ->from($this->parentTable.' as product_parent')
                ->whereColumn('product_parent.id', $parentTable.'.'.$this->parentForeignKey)
                ->whereColumn(
                    'product_parent.organization_id',
                    '=',
                    $this->related->qualifyColumn('organization_id'),
                )
                ->where(function ($branchScope): void {
                    $branchScope->whereNull($this->related->qualifyColumn('branch_id'))
                        ->orWhereColumn(
                            $this->related->qualifyColumn('branch_id'),
                            '=',
                            'product_parent.branch_id',
                        );
                });
        });
    }

    protected function applyContextConstraint(Builder $query, object $context): void
    {
        if ($context->organization_id === null) {
            $query->whereRaw('0 = 1');

            return;
        }

        $query->where($this->related->qualifyColumn('organization_id'), $context->organization_id)
            ->where(function (Builder $branchScope) use ($context): void {
                $branchScope->whereNull($this->related->qualifyColumn('branch_id'));
                if ($context->branch_id !== null) {
                    $branchScope->orWhere(
                        $this->related->qualifyColumn('branch_id'),
                        $context->branch_id,
                    );
                }
            });
    }

    protected function ensureOrganizationIdSelected(): void
    {
        $columns = $this->query->getQuery()->columns;
        if ($columns === null) {
            return;
        }

        $organizationColumn = $this->related->qualifyColumn('organization_id');
        foreach ($columns as $column) {
            if ($column === $organizationColumn || $column === 'organization_id') {
                return;
            }
        }

        $this->query->addSelect($organizationColumn);
    }
}
