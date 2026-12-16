<?php

namespace App\Http\Controllers\Api\V1\Spa;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\SaleItem;
use App\Models\Spa\SpaService;
use App\Models\Spa\SpaStaffPayout;
use App\Services\Auth\UserAccessService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SpaPayrollController extends Controller
{
    public function __construct(protected UserAccessService $access) {}

    public function show(Request $request)
    {
        $daily = $request->input('scope') === 'day';
        if (! $daily) {
            $this->assertReady();
        }
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        if ($daily) {
            $day = Carbon::parse((string) $request->input('day', now()->toDateString()))->startOfDay();
            $period = $day->toDateString();
            $start = $day;
            $end = $day->copy()->endOfDay();
        } else {
            $period = $this->period($request);
            [$start, $end] = $this->periodBounds($period);
        }

        $staff = Employee::query()
            ->where('organization_id', $orgId)
            ->where('is_active', true)
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'user_id', 'base_salary', 'branch_id']);

        $services = SpaService::query()
            ->where('organization_id', $orgId)
            ->get(['id', 'commission_percent', 'staff_ids'])
            ->keyBy('id');

        $byUser = [];
        foreach ($staff as $employee) {
            if ($employee->user_id) {
                $byUser[(int) $employee->user_id] = (int) $employee->id;
            }
        }

        $earned = [];
        $takings = [];
        $unassigned = 0.0;
        $unassignedTakings = 0.0;
        if (Schema::hasTable('sale_items') && Schema::hasTable('sales')) {
            $lines = SaleItem::query()
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->where('sales.organization_id', $orgId)
                ->whereBetween('sales.created_at', [$start, $end])
                ->where(function ($query) {
                    $query->where('sale_items.product_code', 'like', 'svc-%')
                        ->orWhere('sale_items.product_code', 'spa-tip');
                })
                ->where(function ($query) {
                    $query->whereNull('sales.status')
                        ->orWhereNotIn('sales.status', ['cancelled', 'void', 'voided']);
                })
                ->get(['sale_items.product_code', 'sale_items.amount', 'sales.cashier_id', 'sales.fulfillment_meta']);

            foreach ($lines as $line) {
                $code = (string) $line->product_code;
                $meta = is_string($line->fulfillment_meta)
                    ? json_decode($line->fulfillment_meta, true)
                    : (array) $line->fulfillment_meta;
                $metaStaff = (int) ($meta['spa']['staff_id'] ?? 0);
                $amount = round((float) $line->amount, 2);
                $isTip = strcasecmp($code, 'spa-tip') === 0;
                $service = null;
                $commission = 0.0;
                if (! $isTip && preg_match('/^svc-(\d+)$/i', $code, $match)) {
                    $service = $services->get((int) $match[1]);
                    $percent = $service ? (float) $service->commission_percent : 0.0;
                    $commission = round($amount * $percent / 100, 2);
                } elseif (! $isTip) {
                    continue;
                }
                $assigned = array_values(array_filter(array_map('intval', (array) ($service->staff_ids ?? []))));
                $staffId = $metaStaff > 0
                    ? $metaStaff
                    : (count($assigned) === 1
                        ? $assigned[0]
                        : ($byUser[(int) $line->cashier_id] ?? null));
                if ($staffId) {
                    $takings[$staffId] = round(($takings[$staffId] ?? 0) + $amount, 2);
                    if ($commission > 0) {
                        $earned[$staffId] = round(($earned[$staffId] ?? 0) + $commission, 2);
                    }
                } else {
                    $unassignedTakings = round($unassignedTakings + $amount, 2);
                    if ($commission > 0) {
                        $unassigned = round($unassigned + $commission, 2);
                    }
                }
            }
        }

        $paid = (! $daily && Schema::hasTable('spa_staff_payouts'))
            ? SpaStaffPayout::query()
                ->where('organization_id', $orgId)
                ->where('period', $period)
                ->get()
                ->groupBy(fn (SpaStaffPayout $row) => $row->staff_id.'|'.$row->kind)
            : collect();

        $rows = $staff->map(function (Employee $employee) use ($earned, $takings, $paid) {
            $salary = round((float) $employee->base_salary, 2);
            $commission = round((float) ($earned[$employee->id] ?? 0), 2);
            $made = round((float) ($takings[$employee->id] ?? 0), 2);
            $salaryPaid = round((float) ($paid->get($employee->id.'|salary')?->sum('amount') ?? 0), 2);
            $commissionPaid = round((float) ($paid->get($employee->id.'|commission')?->sum('amount') ?? 0), 2);

            return [
                'id' => (int) $employee->id,
                'name' => (string) $employee->full_name,
                'takings' => $made,
                'salary' => $salary,
                'salary_paid' => $salaryPaid,
                'salary_due' => round(max(0, $salary - $salaryPaid), 2),
                'commission' => $commission,
                'commission_paid' => $commissionPaid,
                'commission_due' => round(max(0, $commission - $commissionPaid), 2),
            ];
        })->values();

        return response()->json(['data' => [
            'period' => $period,
            'scope' => $daily ? 'day' : 'month',
            'unassigned_commission' => $unassigned,
            'unassigned_takings' => $unassignedTakings,
            'staff' => $rows,
        ]]);
    }

    public function pay(Request $request)
    {
        $this->assertReady();
        $orgId = (int) $this->access->organizationId($request->user(), $request);
        $data = $request->validate([
            'staff_id' => ['required', 'integer', Rule::exists('employees', 'id')->where('organization_id', $orgId)],
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'kind' => ['required', Rule::in(['salary', 'commission'])],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $payout = SpaStaffPayout::query()->create([
            'organization_id' => $orgId,
            'branch_id' => $request->filled('branch_id') ? (int) $request->input('branch_id') : null,
            'staff_id' => (int) $data['staff_id'],
            'period' => $data['period'],
            'kind' => $data['kind'],
            'amount' => round((float) $data['amount'], 2),
            'note' => $data['note'] ?? null,
            'paid_by' => $request->user()?->id,
            'paid_at' => now(),
        ]);

        return response()->json(['data' => [
            'id' => (int) $payout->id,
            'amount' => (float) $payout->amount,
            'kind' => $payout->kind,
            'period' => $payout->period,
        ]], 201);
    }

    protected function assertReady(): void
    {
        if (! Schema::hasTable('spa_staff_payouts')) {
            throw ValidationException::withMessages([
                'payroll' => 'Staff pay is not ready yet. Run the latest database migration.',
            ]);
        }
    }

    protected function period(Request $request): string
    {
        $period = (string) $request->input('period', now()->format('Y-m'));
        if (! preg_match('/^\d{4}-\d{2}$/', $period)) {
            throw ValidationException::withMessages(['period' => 'Use a month in YYYY-MM form.']);
        }

        return $period;
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function periodBounds(string $period): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $period.'-01')->startOfMonth();

        return [$start, $start->copy()->endOfMonth()];
    }
}
