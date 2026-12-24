<?php

namespace App\Services\Spa;

use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Uom;
use App\Models\Vat;

/**
 * Supplies catalog defaults for Spa-generated products.
 */
class SpaCatalogDefaults
{
    /**
     * @return array{unit_id: int, vat_id: int, subcategory_id: int}
     */
    public function ids(int $orgId, int $userId = 0): array
    {
        $createdBy = $userId > 0 ? $userId : null;

        return [
            'unit_id' => $this->unitId($orgId, $createdBy),
            ...$this->serviceIds($orgId, $userId),
        ];
    }

    /**
     * @return array{vat_id: int, subcategory_id: int}
     */
    public function serviceIds(int $orgId, int $userId = 0): array
    {
        $createdBy = $userId > 0 ? $userId : null;

        return [
            'vat_id' => $this->vatId($orgId, $createdBy),
            'subcategory_id' => $this->subcategoryId($orgId, $createdBy),
        ];
    }

    protected function unitId(int $orgId, ?int $createdBy): int
    {
        $existing = Uom::query()
            ->where('organization_id', $orgId)
            ->where('is_active', true)
            ->orderByDesc('is_base_unit')
            ->orderBy('id')
            ->first();
        if ($existing) {
            return (int) $existing->id;
        }

        $created = Uom::query()->create([
            'organization_id' => $orgId,
            'conversion_factor' => 1,
            'full_name' => 'Each',
            'measure_name' => 'each',
            'small_packaging_label' => 'each',
            'uom_type' => 'piece',
            'is_base_unit' => true,
            'is_active' => true,
            'created_by' => $createdBy,
        ]);

        return (int) $created->id;
    }

    protected function vatId(int $orgId, ?int $createdBy): int
    {
        $existing = Vat::query()
            ->where('organization_id', $orgId)
            ->where('is_active', true)
            ->orderBy('vat_percentage')
            ->orderBy('id')
            ->first();
        if ($existing) {
            return (int) $existing->id;
        }

        $created = Vat::query()->create([
            'organization_id' => $orgId,
            'vat_code' => 'ZERO',
            'vat_name' => 'No VAT',
            'vat_percentage' => 0,
            'is_active' => true,
            'created_by' => $createdBy,
        ]);

        return (int) $created->id;
    }

    protected function subcategoryId(int $orgId, ?int $createdBy): int
    {
        $existing = SubCategory::query()
            ->where('organization_id', $orgId)
            ->orderBy('id')
            ->first();
        if ($existing) {
            return (int) $existing->id;
        }

        $category = Category::query()->firstOrCreate(
            ['organization_id' => $orgId, 'category_name' => 'Services'],
            ['created_by' => $createdBy],
        );
        $created = SubCategory::query()->create([
            'organization_id' => $orgId,
            'category_id' => $category->id,
            'subcategory_name' => 'Services',
            'created_by' => $createdBy,
        ]);

        return (int) $created->id;
    }
}
