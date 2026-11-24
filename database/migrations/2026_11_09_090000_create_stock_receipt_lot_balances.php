<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_receipt_lot_balances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('stock_receipt_id');
            $table->integer('organization_id');
            $table->string('product_code', 100);
            $table->integer('branch_id');
            $table->string('stock_location', 16);
            $table->decimal('quantity_on_hand', 18, 4)->default(0);
            $table->timestamp('cleared_at')->nullable();
            $table->unsignedBigInteger('cleared_by')->nullable();
            $table->decimal('cleared_qty', 18, 4)->nullable();
            $table->text('clear_reason')->nullable();
            $table->unsignedBigInteger('pending_action_request_id')->nullable();
            $table->timestamps();

            $table->unique(
                ['stock_receipt_id', 'branch_id', 'stock_location'],
                'stock_receipt_lot_balance_unique',
            );
            $table->index(
                ['organization_id', 'branch_id', 'product_code', 'quantity_on_hand'],
                'stock_receipt_lot_balance_stock_idx',
            );
        });

        Schema::create('inventory_transaction_lot_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('inventory_transaction_id');
            $table->unsignedBigInteger('stock_receipt_id');
            $table->integer('organization_id');
            $table->string('product_code', 100);
            $table->integer('branch_id');
            $table->string('stock_location', 16);
            $table->decimal('quantity_change', 18, 4);
            $table->unsignedBigInteger('source_transaction_id')->nullable();
            $table->unsignedBigInteger('source_sale_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('inventory_transaction_id', 'inventory_transaction_lot_txn_idx');
            $table->index(
                ['organization_id', 'product_code', 'branch_id', 'stock_location'],
                'inventory_transaction_lot_scope_idx',
            );
            $table->index('source_sale_id', 'inventory_transaction_lot_sale_idx');
        });

        $this->backfillCurrentReceiptLots();
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_transaction_lot_allocations');
        Schema::dropIfExists('stock_receipt_lot_balances');
    }

    private function backfillCurrentReceiptLots(): void
    {
        if (! Schema::hasTable('stock_receipts') || ! Schema::hasTable('current_stock')) {
            return;
        }

        $groups = DB::table('stock_receipts')
            ->select(['organization_id', 'product_code', 'branch_id', 'stock_location'])
            ->where(function ($query) {
                $query->whereNotNull('batch_no')->orWhereNotNull('expiry_date');
            })
            ->distinct()
            ->get();

        foreach ($groups as $group) {
            $location = in_array($group->stock_location, ['shop', 'store'], true)
                ? $group->stock_location
                : 'store';
            $quantityColumn = $location === 'store' ? 'store_quantity' : 'shop_quantity';
            $current = DB::table('current_stock')
                ->where('product_code', $group->product_code)
                ->where('branch_id', $group->branch_id)
                ->value($quantityColumn);
            $remaining = max(0, (float) ($current ?? 0));
            if ($remaining <= 0) {
                continue;
            }

            $receipts = DB::table('stock_receipts')
                ->where('organization_id', $group->organization_id)
                ->where('product_code', $group->product_code)
                ->where('branch_id', $group->branch_id)
                ->where('stock_location', $group->stock_location)
                ->whereNull('expiry_cleared_at')
                ->where(function ($query) {
                    $query->whereNotNull('batch_no')->orWhereNotNull('expiry_date');
                })
                ->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END')
                ->orderBy('expiry_date')
                ->orderBy('id')
                ->get();

            foreach ($receipts as $receipt) {
                $received = max(
                    0,
                    (float) $receipt->units_received - (float) ($receipt->expiry_cleared_qty ?? 0),
                );
                $balance = min($remaining, $received);
                if ($balance <= 0) {
                    continue;
                }

                DB::table('stock_receipt_lot_balances')->insert([
                    'stock_receipt_id' => $receipt->id,
                    'organization_id' => $group->organization_id,
                    'product_code' => $group->product_code,
                    'branch_id' => $group->branch_id,
                    'stock_location' => $location,
                    'quantity_on_hand' => $balance,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $remaining -= $balance;
                if ($remaining <= 0.0001) {
                    break;
                }
            }
        }
    }
};
