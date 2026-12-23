<?php

namespace App\Services\Organization;

use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Services\Sales\OrgPaymentMethodFilter;
use Illuminate\Support\Facades\DB;

class OrganizationReferenceDataService
{
    /** @return list<array{method_name: string, method_code: string, requires_reference: bool}> */
    public function paymentMethodTemplates(): array
    {
        return [
            ['method_name' => 'Cash', 'method_code' => 'CASH', 'requires_reference' => false],
            ['method_name' => 'M-Pesa', 'method_code' => 'MPESA', 'requires_reference' => false],
            ['method_name' => 'Equity Bank', 'method_code' => 'EQUITY', 'requires_reference' => false],
            ['method_name' => 'KCB', 'method_code' => 'KCB', 'requires_reference' => false],
            ['method_name' => 'Bank Transfer', 'method_code' => 'BANK', 'requires_reference' => false],
            ['method_name' => 'Cheque', 'method_code' => 'CHEQUE', 'requires_reference' => false],
            ['method_name' => 'Card', 'method_code' => 'CARD', 'requires_reference' => false],
            ['method_name' => 'Credit / Invoice', 'method_code' => 'CREDIT', 'requires_reference' => false],
            ['method_name' => 'Voucher', 'method_code' => 'VOUCHER', 'requires_reference' => false],
            ['method_name' => 'Loyalty Points', 'method_code' => 'POINTS', 'requires_reference' => false],
        ];
    }

    /** Seed org-owned payment methods and expense groups for a new tenant. */
    public function seedForOrganization(int $organizationId): void
    {
        if ($organizationId <= 0) {
            return;
        }

        $this->ensurePaymentMethods($organizationId);
        $this->seedExpenseGroups($organizationId);
    }

    /**
     * Insert any missing catalog codes for the org. Never changes is_active on
     * rows that already exist (admins control enable/disable per method).
     */
    public function ensurePaymentMethods(int $organizationId): void
    {
        if ($organizationId <= 0 || ! $this->tableHasOrganizationColumn('payment_methods')) {
            return;
        }

        $existing = DB::table('payment_methods')
            ->where('organization_id', $organizationId)
            ->pluck('method_code')
            ->map(fn ($code) => strtoupper((string) $code))
            ->all();
        $existingSet = array_fill_keys($existing, true);

        foreach ($this->paymentMethodTemplates() as $template) {
            $code = strtoupper($template['method_code']);
            if (isset($existingSet[$code])) {
                continue;
            }
            DB::table('payment_methods')->insert([
                'method_name' => $template['method_name'],
                'method_code' => $code,
                'requires_reference' => $template['requires_reference'],
                'organization_id' => $organizationId,
                'is_active' => $code === 'CASH' ? $this->cashRecordingEnabled($organizationId) : true,
            ]);
            $existingSet[$code] = true;
        }
    }

    /**
     * Core tenders for Record expense / till payouts. Seeds missing rows and
     * re-activates CASH → MPESA → EQUITY → KCB so the picker always offers them.
     */
    public function ensureExpensePaymentMethods(int $organizationId): void
    {
        if ($organizationId <= 0 || ! $this->tableHasOrganizationColumn('payment_methods')) {
            return;
        }

        $this->ensurePaymentMethods($organizationId);

        foreach (['CASH', 'MPESA', 'EQUITY', 'KCB'] as $code) {
            if ($code === 'CASH' && ! $this->cashRecordingEnabled($organizationId)) {
                continue;
            }
            DB::table('payment_methods')
                ->where('organization_id', $organizationId)
                ->whereRaw('UPPER(TRIM(method_code)) = ?', [$code])
                ->update(['is_active' => true]);
        }
    }

    public function cashRecordingEnabled(int $organizationId): bool
    {
        if ($organizationId <= 0) {
            return true;
        }

        $org = Organization::query()->find($organizationId);
        $sales = is_array($org?->module_settings['sales'] ?? null)
            ? $org->module_settings['sales']
            : [];

        return OrgPaymentMethodFilter::settingEnabled($sales['enable_cash_amount'] ?? true);
    }

    public function setCashRecordingEnabled(int $organizationId, bool $enabled): void
    {
        $org = Organization::query()->find($organizationId);
        if (! $org) {
            return;
        }

        $settings = is_array($org->module_settings) ? $org->module_settings : [];
        $sales = is_array($settings['sales'] ?? null) ? $settings['sales'] : [];
        $sales['enable_cash_amount'] = $enabled;
        $settings['sales'] = $sales;
        $org->forceFill(['module_settings' => $settings])->save();
    }

    public function syncCashMethodActive(int $organizationId, bool $enabled): void
    {
        if ($organizationId <= 0) {
            return;
        }

        $this->ensurePaymentMethods($organizationId);

        DB::table('payment_methods')
            ->where('organization_id', $organizationId)
            ->whereRaw('UPPER(TRIM(method_code)) = ?', ['CASH'])
            ->update(['is_active' => $enabled]);
    }

    /** @return list<string> */
    public function systemMethodCodes(): array
    {
        return array_map(
            fn (array $template) => strtoupper($template['method_code']),
            $this->paymentMethodTemplates(),
        );
    }

    public function isSystemMethodCode(string $methodCode): bool
    {
        return in_array($this->normalizeMethodCode($methodCode), $this->systemMethodCodes(), true);
    }

    /**
     * Resolve a POS/checkout tender, seeding catalog defaults when CASH (etc.) was deleted.
     * Lookup is case-insensitive so Admin → Payment methods cannot strand offline cash sales.
     */
    public function resolvePaymentMethod(
        int $organizationId,
        string $methodCode,
        ?int $branchId = null,
    ): ?PaymentMethod
    {
        $normalized = $this->normalizeMethodCode($methodCode);
        if ($organizationId <= 0 || $normalized === '') {
            return null;
        }

        $this->ensurePaymentMethods($organizationId);

        $found = $this->findPaymentMethod($organizationId, $normalized, $branchId);
        if ($found) {
            if ($normalized === 'CASH' && (! $this->cashRecordingEnabled($organizationId) || ! $this->methodIsActive($found))) {
                return null;
            }

            return $found;
        }

        if ($normalized === 'CASH' && ! $this->cashRecordingEnabled($organizationId)) {
            return null;
        }

        foreach ($this->paymentMethodTemplates() as $template) {
            if (strtoupper($template['method_code']) !== $normalized) {
                continue;
            }
            DB::table('payment_methods')->insert([
                'method_name' => $template['method_name'],
                'method_code' => $normalized,
                'requires_reference' => $template['requires_reference'],
                'organization_id' => $organizationId,
                'is_active' => true,
            ]);

            return $this->findPaymentMethod($organizationId, $normalized, $branchId);
        }

        return $this->findPaymentMethod($organizationId, $normalized, $branchId);
    }

    protected function methodIsActive(PaymentMethod $method): bool
    {
        $active = $method->is_active;

        return $active === true || $active === 1 || $active === '1';
    }

    public function normalizeMethodCode(string $methodCode): string
    {
        $normalized = strtoupper(str_replace([' ', '-'], '_', trim($methodCode)));

        return match ($normalized) {
            'M_PESA' => 'MPESA',
            'BANK_TRANSFER', 'TRANSFER', 'OTHER' => 'BANK',
            default => $normalized,
        };
    }

    protected function findPaymentMethod(
        int $organizationId,
        string $normalized,
        ?int $branchId = null,
    ): ?PaymentMethod
    {
        $candidates = [$normalized];
        if (in_array($normalized, ['EQUITY', 'KCB'], true)) {
            $candidates[] = 'BANK';
            $candidates[] = 'BANK_TRANSFER';
        }

        $candidates = array_values(array_unique($candidates));

        return PaymentMethod::query()
            ->where('organization_id', $organizationId)
            ->forBranch($branchId)
            ->where(function ($query) use ($candidates) {
                foreach ($candidates as $index => $code) {
                    if ($index === 0) {
                        $query->whereRaw('UPPER(method_code) = ?', [$code]);
                    } else {
                        $query->orWhereRaw('UPPER(method_code) = ?', [$code]);
                    }
                }
            })
            ->orderByRaw('CASE WHEN UPPER(method_code) = ? THEN 0 ELSE 1 END', [$normalized])
            ->first();
    }

    protected function seedExpenseGroups(int $organizationId): void
    {
        if (! $this->tableHasOrganizationColumn('expense_groups')) {
            return;
        }

        if (DB::table('expense_groups')->where('organization_id', $organizationId)->exists()) {
            return;
        }

        foreach (['Fuel', 'Utilities', 'Rent', 'Salaries', 'Office Supplies', 'Maintenance', 'Other', 'Casual payments'] as $groupName) {
            DB::table('expense_groups')->insert([
                'group_name' => $groupName,
                'organization_id' => $organizationId,
            ]);
        }
    }

    protected function tableHasOrganizationColumn(string $table): bool
    {
        return DB::getSchemaBuilder()->hasTable($table)
            && DB::getSchemaBuilder()->hasColumn($table, 'organization_id');
    }
}
