<?php

namespace App\Services\Accounting;

use App\Models\ExpenseGroup;

class CasualPaymentExpenseCategoryService
{
    public const NAME = 'Casual payments';

    public function ensure(int $organizationId): ExpenseGroup
    {
        $existing = ExpenseGroup::withTrashed()
            ->where('organization_id', $organizationId)
            ->whereRaw('LOWER(group_name) = ?', [mb_strtolower(self::NAME)])
            ->orderByRaw('CASE WHEN deleted_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('id')
            ->first();

        if ($existing !== null) {
            if ($existing->trashed()) {
                $existing->restore();
            }
            if ($existing->group_name !== self::NAME) {
                $existing->group_name = self::NAME;
                $existing->save();
            }

            return $existing;
        }

        return ExpenseGroup::query()->create([
            'organization_id' => $organizationId,
            'group_name' => self::NAME,
        ]);
    }

    public function isLocked(mixed $group): bool
    {
        return $group instanceof ExpenseGroup
            && mb_strtolower(trim((string) $group->group_name)) === mb_strtolower(self::NAME);
    }
}
