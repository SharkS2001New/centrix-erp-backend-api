<?php

namespace App\Http\Controllers\Api\V1\Spa;

use App\Http\Controllers\Controller;
use App\Models\PaymentMethod;
use App\Models\Spa\SpaAppointment;
use App\Models\Spa\SpaDepositTransaction;
use App\Services\Auth\UserAccessService;
use App\Services\Spa\SpaDepositService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SpaDepositController extends Controller
{
    public function __construct(
        protected UserAccessService $access,
        protected SpaDepositService $deposits,
    ) {}

    public function show(Request $request, SpaAppointment $appointment)
    {
        $this->assertAppointmentAccess($request, $appointment);

        return response()->json(['data' => [
            ...$this->deposits->appointmentSummary($appointment),
            'payment_methods' => PaymentMethod::query()
                ->where('organization_id', $appointment->organization_id)
                ->forBranch($appointment->branch_id ? (int) $appointment->branch_id : null)
                ->where('is_active', true)
                ->orderBy('method_name')
                ->get(['id', 'method_code', 'method_name', 'requires_reference'])
                ->map(fn (PaymentMethod $method) => [
                    'id' => $method->id,
                    'code' => $method->method_code,
                    'name' => $method->method_name,
                    'requires_reference' => (bool) $method->requires_reference,
                ])->values(),
        ]]);
    }

    public function receive(Request $request, SpaAppointment $appointment)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_method_id' => ['required', 'integer'],
            'reference_number' => ['nullable', 'string', 'max:120'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        $summary = DB::transaction(function () use ($request, $appointment, $data) {
            $appointment = SpaAppointment::query()
                ->whereKey($appointment->id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertAppointmentAccess($request, $appointment);

            if (! $appointment->customer_num) {
                throw ValidationException::withMessages([
                    'customer_num' => ['Link this booking to a saved client before receiving a deposit.'],
                ]);
            }
            if (in_array($appointment->status, ['completed', 'cancelled', 'no_show', 'no-show'], true)) {
                throw ValidationException::withMessages([
                    'appointment' => ['Deposits cannot be received for a closed booking.'],
                ]);
            }

            $existing = ! empty($data['idempotency_key'])
                ? SpaDepositTransaction::query()
                    ->where('organization_id', $appointment->organization_id)
                    ->where('idempotency_key', $data['idempotency_key'])
                    ->first()
                : null;
            if ($existing) {
                if (
                    (int) $existing->appointment_id !== (int) $appointment->id
                    || round((float) $existing->amount, 2) !== round((float) $data['amount'], 2)
                    || (int) $existing->payment_method_id !== (int) $data['payment_method_id']
                ) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => ['This request key was already used for a different deposit.'],
                    ]);
                }

                return $this->deposits->appointmentSummary($appointment);
            }

            $method = PaymentMethod::query()
                ->where('organization_id', $appointment->organization_id)
                ->forBranch($appointment->branch_id ? (int) $appointment->branch_id : null)
                ->where('is_active', true)
                ->find($data['payment_method_id']);
            if (! $method) {
                throw ValidationException::withMessages([
                    'payment_method_id' => ['Select an active payment method for this organization.'],
                ]);
            }
            if ($method->requires_reference && empty($data['reference_number'])) {
                throw ValidationException::withMessages([
                    'reference_number' => ['Enter the reference required by this payment method.'],
                ]);
            }

            $received = (float) SpaDepositTransaction::query()
                ->where('appointment_id', $appointment->id)
                ->where('transaction_type', 'received')
                ->sum('amount');
            $remaining = round((float) $appointment->deposit_required_amount - $received, 2);
            if ($remaining < 0.01 || (float) $data['amount'] - $remaining > 0.009) {
                throw ValidationException::withMessages([
                    'amount' => ['The payment exceeds the remaining requested deposit.'],
                ]);
            }

            $this->deposits->recordReceipt(
                $appointment,
                (int) $method->id,
                (float) $data['amount'],
                $data['reference_number'] ?? null,
                $data['idempotency_key'] ?? null,
                $request->user()?->id,
            );

            if ($appointment->status === 'scheduled') {
                $appointment->update(['status' => 'confirmed']);
            }

            return $this->deposits->appointmentSummary($appointment->fresh());
        });

        return response()->json(['data' => $summary]);
    }

    public function dispose(Request $request, SpaAppointment $appointment)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['refund', 'forfeit'])],
            'amount' => ['required', 'numeric', 'gt:0'],
            'payment_method_id' => ['nullable', 'integer'],
            'reference_number' => ['nullable', 'string', 'max:120'],
            'notes' => ['required', 'string', 'max:500'],
        ]);

        $summary = DB::transaction(function () use ($request, $appointment, $data) {
            $appointment = SpaAppointment::query()
                ->whereKey($appointment->id)
                ->lockForUpdate()
                ->firstOrFail();
            $this->assertAppointmentAccess($request, $appointment);

            if (! in_array($appointment->status, ['cancelled', 'no_show', 'no-show'], true)) {
                throw ValidationException::withMessages([
                    'appointment' => ['A deposit can only be refunded or forfeited after cancellation or no-show.'],
                ]);
            }

            $method = null;
            if ($data['action'] === 'refund') {
                $method = isset($data['payment_method_id'])
                    ? PaymentMethod::query()
                        ->where('organization_id', $appointment->organization_id)
                        ->forBranch($appointment->branch_id ? (int) $appointment->branch_id : null)
                        ->where('is_active', true)
                        ->find($data['payment_method_id'])
                    : null;
                if (! $method) {
                    throw ValidationException::withMessages([
                        'payment_method_id' => ['Select the method used to issue the refund.'],
                    ]);
                }
                if ($method->requires_reference && empty($data['reference_number'])) {
                    throw ValidationException::withMessages([
                        'reference_number' => ['Enter the reference required by this refund method.'],
                    ]);
                }
            }

            $receipts = SpaDepositTransaction::query()
                ->where('appointment_id', $appointment->id)
                ->where('transaction_type', 'received')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $remaining = round((float) $data['amount'], 2);
            foreach ($receipts as $receipt) {
                $consumed = (float) SpaDepositTransaction::query()
                    ->where('source_transaction_id', $receipt->id)
                    ->whereIn('transaction_type', ['applied', 'refunded', 'forfeited'])
                    ->sum('amount');
                $available = round(max(0, (float) $receipt->amount - $consumed), 2);
                $amount = min($remaining, $available);
                if ($amount < 0.01) {
                    continue;
                }

                $this->deposits->recordConsumption(
                    $receipt,
                    $data['action'] === 'refund' ? 'refunded' : 'forfeited',
                    $amount,
                    null,
                    null,
                    $method?->id,
                    $data['reference_number'] ?? null,
                    $data['notes'],
                    $request->user()?->id,
                );
                $remaining = round($remaining - $amount, 2);
                if ($remaining < 0.01) {
                    break;
                }
            }

            if ($remaining > 0.009) {
                throw ValidationException::withMessages([
                    'amount' => ['The disposition exceeds this booking’s available deposit credit.'],
                ]);
            }

            return $this->deposits->appointmentSummary($appointment);
        });

        return response()->json(['data' => $summary]);
    }

    protected function assertAppointmentAccess(Request $request, SpaAppointment $appointment): void
    {
        abort_unless(
            (int) $this->access->organizationId($request->user(), $request) === (int) $appointment->organization_id,
            404,
        );
        $this->access->assertBranchAccess($request->user(), (int) $appointment->branch_id);
    }
}
