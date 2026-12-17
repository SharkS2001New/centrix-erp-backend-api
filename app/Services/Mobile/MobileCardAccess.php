<?php

namespace App\Services\Mobile;

use App\Models\User;
use App\Services\Auth\UserPermissionService;
use App\Services\Erp\CapabilityGate;

/**
 * One place that decides whether a Centrix AS Mobile card action is allowed.
 * The mobile card code and the matching ERP website permission both count,
 * so a role that can do the work on the website can do it in the app.
 */
class MobileCardAccess
{
    /** @var array<string, string> */
    private const CARD_CODES = [
        'intermediaries' => 'intermediary_stock.intermediaries_card.view',
        'my_intermediary_sales' => 'intermediary_stock.my_intermediary_sales_card.view',
        'expiring_products' => 'centrix_as_mobile.expiring_products_card.view',
        'deliveries' => 'centrix_as_mobile.deliveries_card.view',
    ];

    public static function allows(
        UserPermissionService $permissions,
        User $user,
        string $card,
        string $permissionAction,
        ?CapabilityGate $gate,
    ): bool {
        $code = self::cardCode($card, $permissionAction);
        if ($code !== null && $permissions->hasPermission($user, $code, $gate)) {
            return true;
        }

        foreach (self::operationalCodes($card, $permissionAction) as $operational) {
            if ($permissions->hasPermission($user, $operational, $gate)) {
                return true;
            }
        }

        return false;
    }

    public static function cardCode(string $card, string $permissionAction): ?string
    {
        if ($card === 'administration') {
            return null;
        }

        $view = self::CARD_CODES[$card] ?? "centrix_as_mobile.{$card}_card.view";

        return str_replace('.view', ".{$permissionAction}", $view);
    }

    /**
     * Website permission codes that already authorize this card action.
     *
     * @return list<string>
     */
    public static function operationalCodes(string $card, string $permissionAction): array
    {
        $codes = match ($card) {
            'products' => match ($permissionAction) {
                'view' => ['catalogue.products.view', 'catalogue.view', 'products.manage', 'spa.services.view', 'spa.services.manage'],
                'create' => ['catalogue.products.create', 'products.manage', 'spa.services.create', 'spa.services.manage'],
                'edit' => ['catalogue.products.edit', 'products.manage', 'spa.services.edit', 'spa.services.manage'],
                'delete' => ['catalogue.products.delete', 'products.manage'],
                default => [],
            },
            'suppliers' => match ($permissionAction) {
                'view' => ['purchasing.suppliers.view', 'purchasing.view'],
                'create' => ['purchasing.suppliers.create', 'purchasing.manage'],
                'edit' => ['purchasing.suppliers.edit', 'purchasing.manage'],
                'delete' => ['purchasing.suppliers.delete', 'purchasing.manage'],
                default => [],
            },
            'orders' => match ($permissionAction) {
                'view' => ['sales.orders.view', 'sales.view', 'spa.appointments.view', 'spa.appointments.manage'],
                'create' => ['sales.orders.create', 'sales.create', 'spa.appointments.create', 'spa.appointments.manage'],
                'edit' => ['sales.orders.edit', 'sales.manage', 'spa.appointments.edit', 'spa.appointments.manage'],
                'delete' => ['sales.orders.delete', 'sales.manage'],
                default => [],
            },
            'queue' => match ($permissionAction) {
                'view' => ['spa.queue.view', 'spa.queue.manage'],
                'create' => ['spa.queue.create', 'spa.queue.manage'],
                'edit' => ['spa.queue.edit', 'spa.queue.manage'],
                'delete' => ['spa.queue.manage'],
                default => [],
            },
            'staff' => match ($permissionAction) {
                'view' => ['spa.staff.view', 'spa.staff.manage', 'hr.employees.view', 'hr.view'],
                'create' => ['hr.employees.create', 'hr.manage'],
                'edit' => ['spa.staff.edit', 'spa.staff.manage', 'hr.employees.edit', 'hr.manage'],
                'delete' => ['hr.employees.delete', 'hr.manage'],
                default => [],
            },
            'staff_earnings' => $permissionAction === 'view'
                ? ['spa.reports.view', 'hr.payroll.view', 'hr.view']
                : [],
            'staff_pay' => match ($permissionAction) {
                'view' => ['hr.payroll.view', 'hr.view'],
                'create' => ['hr.payroll.create', 'hr.payroll.run', 'hr.manage'],
                'edit' => ['hr.payroll.edit', 'hr.payroll.approve', 'hr.manage'],
                'delete' => ['hr.payroll.delete', 'hr.manage'],
                default => [],
            },
            'debtors' => match ($permissionAction) {
                'view' => ['customers.customers.view', 'customers.view'],
                'create', 'edit' => ['customers.manage'],
                'delete' => ['customers.manage'],
                default => [],
            },
            'sales' => match ($permissionAction) {
                'view' => ['sales.view', 'sales.create', 'pos.terminal.view'],
                'create' => ['sales.create', 'pos.checkout.create', 'sales.orders.create'],
                'edit' => ['sales.manage', 'sales.orders.edit'],
                'delete' => ['sales.manage', 'sales.orders.delete'],
                default => [],
            },
            'end_of_day' => match ($permissionAction) {
                'view' => ['reports.eod_report.view', 'reports.view', 'pos.end_of_day.view', 'spa.reports.view'],
                'create', 'edit' => ['pos.till_management.create', 'pos.till_management.edit', 'sales.manage'],
                'delete' => ['sales.manage'],
                default => [],
            },
            'stock' => match ($permissionAction) {
                'view' => ['inventory.stock.view', 'inventory.view'],
                'create', 'edit' => ['inventory.adjustments.create', 'inventory.transfers.create', 'inventory.manage'],
                'delete' => ['inventory.manage'],
                default => [],
            },
            'purchases' => match ($permissionAction) {
                'view' => ['purchasing.lpo.view', 'purchasing.view'],
                'create' => ['purchasing.lpo.create', 'purchasing.supplier_payments.create', 'purchasing.manage'],
                'edit' => ['purchasing.lpo.edit', 'purchasing.manage'],
                'delete' => ['purchasing.lpo.delete', 'purchasing.manage'],
                default => [],
            },
            'receive_stock' => match ($permissionAction) {
                'view' => ['inventory.receipts.view', 'inventory.view'],
                'create' => ['inventory.receipts.create', 'inventory.manage'],
                'edit' => ['inventory.receipts.approve', 'inventory.manage'],
                'delete' => ['inventory.manage'],
                default => [],
            },
            'reprint' => match ($permissionAction) {
                'view' => ['sales.orders.view', 'sales.view'],
                'create', 'edit' => ['sales.manage'],
                'delete' => ['sales.manage'],
                default => [],
            },
            'returns' => match ($permissionAction) {
                'view' => ['sales.returns.view', 'sales.view'],
                'create' => ['sales.returns.create', 'sales.manage'],
                'edit', 'delete' => ['sales.manage'],
                default => [],
            },
            'expenses' => match ($permissionAction) {
                'view' => ['accounting.expenses.view'],
                'create' => ['accounting.expenses.create', 'accounting.manage'],
                'edit' => ['accounting.expenses.edit', 'accounting.manage'],
                'delete' => ['accounting.expenses.delete', 'accounting.manage'],
                default => [],
            },
            'reconciliation' => match ($permissionAction) {
                'view' => ['inventory.stock.view', 'inventory.view'],
                'create', 'edit' => ['inventory.adjustments.create', 'inventory.manage'],
                'delete' => ['inventory.manage'],
                default => [],
            },
            'stock_take' => match ($permissionAction) {
                'view' => ['inventory.stock_take.view', 'inventory.view', 'inventory.manage'],
                'create', 'edit' => ['inventory.stock_take.create', 'inventory.stock_take.approve', 'inventory.manage'],
                'delete' => ['inventory.manage'],
                default => [],
            },
            'customers' => match ($permissionAction) {
                'view' => ['customers.customers.view', 'customers.view'],
                'create' => ['customers.customers.create', 'customers.manage'],
                'edit' => ['customers.customers.edit', 'customers.manage'],
                'delete' => ['customers.customers.delete', 'customers.manage'],
                default => [],
            },
            'reports' => $permissionAction === 'view'
                ? ['reports.hub.view', 'reports.view', 'spa.reports.view']
                : [],
            'repayment' => match ($permissionAction) {
                'view' => ['payments.customer_payments.view', 'payments.view'],
                'create' => ['payments.customer_payments.create', 'payments.manage'],
                'edit' => ['payments.customer_payments.edit', 'payments.manage'],
                'delete' => ['payments.manage'],
                default => [],
            },
            'expiring_products' => $permissionAction === 'view'
                ? ['inventory.stock.view', 'inventory.view']
                : [],
            'deliveries' => match ($permissionAction) {
                'view' => ['fulfillment.trips.view', 'fulfillment.view'],
                'edit' => ['fulfillment.trips.edit', 'fulfillment.dispatch.manage', 'sales.manage'],
                default => [],
            },
            'settings' => match ($permissionAction) {
                'view' => ['admin.settings.view', 'admin.settings.edit'],
                'create' => ['admin.settings.edit', 'admin.payment_methods.create', 'admin.manage'],
                'edit' => ['admin.settings.edit', 'admin.manage'],
                'delete' => ['admin.payment_methods.delete', 'admin.manage'],
                default => [],
            },
            'intermediaries' => $permissionAction === 'delete'
                ? ['inventory.manage']
                : ['inventory.manage'],
            'administration' => match ($permissionAction) {
                'view' => ['admin.users.view', 'admin.roles.view', 'admin.branches.view', 'admin.view', 'admin.manage'],
                'create' => ['admin.users.create', 'admin.branches.create', 'admin.roles.edit', 'admin.manage'],
                'edit' => ['admin.users.edit', 'admin.roles.edit', 'admin.branches.edit', 'admin.manage'],
                'delete' => ['admin.users.delete', 'admin.branches.delete', 'admin.manage'],
                default => [],
            },
            default => [],
        };

        return $codes;
    }
}
