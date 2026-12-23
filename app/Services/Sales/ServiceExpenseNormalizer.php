<?php

namespace App\Services\Sales;

use App\Models\Product;
use App\Models\Supplier;
use Illuminate\Validation\ValidationException;

class ServiceExpenseNormalizer
{
    /**
     * @return list<array<string, mixed>>|null
     */
    public function normalize(Product $service, array $line): ?array
    {
        if (! array_key_exists('service_expenses', $line) || $line['service_expenses'] === null) {
            return null;
        }
        if (! $service->is_service) {
            throw ValidationException::withMessages([
                'service_expenses' => ['Only service products can record service expenses.'],
            ]);
        }

        $expenses = $line['service_expenses'];
        if (is_string($expenses)) {
            $decoded = json_decode($expenses, true);
            $expenses = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($expenses)) {
            throw ValidationException::withMessages([
                'service_expenses' => ['Service expenses must be a list of items.'],
            ]);
        }

        $hasCasuals = $this->lineHasCasuals($line);
        $normalized = [];
        $total = 0.0;
        foreach ($expenses as $expense) {
            if (! is_array($expense)) {
                throw ValidationException::withMessages([
                    'service_expenses' => ['Each service expense needs a description and a valid positive amount.'],
                ]);
            }
            $description = trim((string) ($expense['description'] ?? ''));
            $amount = (float) ($expense['amount'] ?? 0);
            if ($description === '' || strlen($description) > 200
                || ! is_finite($amount) || $amount <= 0 || $amount > 1000000000) {
                throw ValidationException::withMessages([
                    'service_expenses' => ['Each service expense needs a description and a valid positive amount.'],
                ]);
            }
            $amount = round($amount, 2);
            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'service_expenses' => ['Enter an amount of at least 0.01 for each service expense.'],
                ]);
            }

            $quantity = array_key_exists('quantity', $expense) && $expense['quantity'] !== null && $expense['quantity'] !== ''
                ? (float) $expense['quantity']
                : 1.0;
            if (! is_finite($quantity) || $quantity <= 0 || $quantity > 1000000000) {
                throw ValidationException::withMessages([
                    'service_expenses' => ['Enter how many of each expense item were taken.'],
                ]);
            }
            $quantity = round($quantity, 4);

            $isPaid = array_key_exists('is_paid', $expense)
                ? filter_var($expense['is_paid'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
                : true;
            if ($isPaid === null) {
                $isPaid = true;
            }

            $supplierId = isset($expense['supplier_id']) && (int) $expense['supplier_id'] > 0
                ? (int) $expense['supplier_id']
                : null;
            if (! $isPaid && $supplierId === null) {
                throw ValidationException::withMessages([
                    'service_expenses' => ['Unpaid items must be tied to the supplier they were taken from.'],
                ]);
            }
            if ($supplierId !== null) {
                $supplier = Supplier::query()
                    ->whereKey($supplierId)
                    ->where('organization_id', $service->organization_id)
                    ->whereNull('deleted_at')
                    ->first();
                if (! $supplier) {
                    throw ValidationException::withMessages([
                        'service_expenses' => ['Choose a supplier from this organization for each unpaid item.'],
                    ]);
                }
            }

            $takenByCasuals = filter_var($expense['taken_by_casuals'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $takenByName = trim((string) ($expense['taken_by_name'] ?? ''));
            $takerProvided = array_key_exists('taken_by_casuals', $expense)
                || array_key_exists('taken_by_name', $expense);
            if ($takenByCasuals) {
                if (! $hasCasuals) {
                    throw ValidationException::withMessages([
                        'service_expenses' => ['Select the casuals doing the job before marking an item as taken by casuals.'],
                    ]);
                }
                $takenByName = 'Taken by casuals';
            } elseif ($takerProvided && $takenByName === '') {
                throw ValidationException::withMessages([
                    'service_expenses' => ['Record who took each item when it was not taken by the casuals doing the job.'],
                ]);
            }
            if (strlen($takenByName) > 120) {
                throw ValidationException::withMessages([
                    'service_expenses' => ['The name of who took an item cannot exceed 120 characters.'],
                ]);
            }

            $total += $amount;
            if ($total > 1000000000) {
                throw ValidationException::withMessages([
                    'service_expenses' => ['The total service expense cannot exceed 1,000,000,000.'],
                ]);
            }

            $row = [
                'description' => $description,
                'amount' => $amount,
                'quantity' => $quantity,
                'is_paid' => $isPaid,
            ];
            if ($supplierId !== null) {
                $row['supplier_id'] = $supplierId;
            }
            if ($takerProvided || $takenByCasuals) {
                $row['taken_by_casuals'] = $takenByCasuals;
                $row['taken_by_name'] = $takenByName !== '' ? $takenByName : null;
            }
            $normalized[] = $row;
        }

        return $normalized;
    }

    private function lineHasCasuals(array $line): bool
    {
        if ((int) ($line['service_laborer_id'] ?? 0) > 0) {
            return true;
        }
        $casuals = $line['service_casuals'] ?? $line['service_casual_assignments'] ?? null;
        if (is_string($casuals)) {
            $decoded = json_decode($casuals, true);
            $casuals = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($casuals)) {
            return false;
        }
        foreach ($casuals as $casual) {
            if (is_array($casual) && (int) ($casual['service_laborer_id'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }
}
