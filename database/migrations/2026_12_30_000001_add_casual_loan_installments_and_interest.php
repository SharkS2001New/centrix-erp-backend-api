<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('service_laborer_loans')) {
            Schema::table('service_laborer_loans', function (Blueprint $table): void {
                if (! Schema::hasColumn('service_laborer_loans', 'installment_amount')) {
                    $table->decimal('installment_amount', 15, 2)->nullable()->after('balance');
                }
                if (! Schema::hasColumn('service_laborer_loans', 'interest_enabled')) {
                    $table->boolean('interest_enabled')->default(false)->after('installment_amount');
                }
                if (! Schema::hasColumn('service_laborer_loans', 'interest_rate')) {
                    $table->decimal('interest_rate', 8, 4)->nullable()->after('interest_enabled');
                }
                if (! Schema::hasColumn('service_laborer_loans', 'interest_period')) {
                    $table->string('interest_period', 16)->nullable()->after('interest_rate');
                }
                if (! Schema::hasColumn('service_laborer_loans', 'interest_amount')) {
                    $table->decimal('interest_amount', 15, 2)->default(0)->after('interest_period');
                }
                if (! Schema::hasColumn('service_laborer_loans', 'expected_total')) {
                    $table->decimal('expected_total', 15, 2)->nullable()->after('interest_amount');
                }
                if (! Schema::hasColumn('service_laborer_loans', 'estimated_payments')) {
                    $table->unsignedInteger('estimated_payments')->nullable()->after('expected_total');
                }
            });
        }

        if (Schema::hasTable('service_laborer_loan_repayments')
            && ! Schema::hasColumn('service_laborer_loan_repayments', 'payout_id')) {
            Schema::table('service_laborer_loan_repayments', function (Blueprint $table): void {
                $table->unsignedBigInteger('payout_id')->nullable()->after('loan_id');
                $table->index('payout_id', 'service_laborer_loan_repayments_payout_idx');
            });
        }

        if (Schema::hasTable('service_laborer_payouts')
            && ! Schema::hasColumn('service_laborer_payouts', 'loan_deduction')) {
            Schema::table('service_laborer_payouts', function (Blueprint $table): void {
                $table->decimal('loan_deduction', 15, 2)->default(0)->after('amount');
            });
        }

        if (Schema::hasTable('service_laborer_weekly_payout_groups')
            && ! Schema::hasColumn('service_laborer_weekly_payout_groups', 'loan_deduction')) {
            Schema::table('service_laborer_weekly_payout_groups', function (Blueprint $table): void {
                $table->decimal('loan_deduction', 15, 2)->default(0)->after('amount');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('service_laborer_weekly_payout_groups')
            && Schema::hasColumn('service_laborer_weekly_payout_groups', 'loan_deduction')) {
            Schema::table('service_laborer_weekly_payout_groups', function (Blueprint $table): void {
                $table->dropColumn('loan_deduction');
            });
        }

        if (Schema::hasTable('service_laborer_payouts')
            && Schema::hasColumn('service_laborer_payouts', 'loan_deduction')) {
            Schema::table('service_laborer_payouts', function (Blueprint $table): void {
                $table->dropColumn('loan_deduction');
            });
        }

        if (Schema::hasTable('service_laborer_loan_repayments')
            && Schema::hasColumn('service_laborer_loan_repayments', 'payout_id')) {
            Schema::table('service_laborer_loan_repayments', function (Blueprint $table): void {
                $table->dropIndex('service_laborer_loan_repayments_payout_idx');
                $table->dropColumn('payout_id');
            });
        }

        if (! Schema::hasTable('service_laborer_loans')) {
            return;
        }

        Schema::table('service_laborer_loans', function (Blueprint $table): void {
            foreach ([
                'estimated_payments',
                'expected_total',
                'interest_amount',
                'interest_period',
                'interest_rate',
                'interest_enabled',
                'installment_amount',
            ] as $column) {
                if (Schema::hasColumn('service_laborer_loans', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
