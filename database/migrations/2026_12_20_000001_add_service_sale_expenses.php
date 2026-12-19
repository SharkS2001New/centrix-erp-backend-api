<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['cart_lines', 'sale_items'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'service_expenses')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->json('service_expenses')->nullable();
                });
            }
        }

        if (Schema::hasTable('expenses')) {
            Schema::table('expenses', function (Blueprint $table): void {
                if (! Schema::hasColumn('expenses', 'service_sale_id')) {
                    $table->bigInteger('service_sale_id')->nullable()->index();
                }
                if (! Schema::hasColumn('expenses', 'service_line_no')) {
                    $table->unsignedInteger('service_line_no')->nullable();
                }
                if (! Schema::hasColumn('expenses', 'service_journal_version')) {
                    $table->unsignedInteger('service_journal_version')->nullable();
                }
            });

            if (! $this->indexExists('expenses', 'uq_expenses_service_sale_line')) {
                Schema::table('expenses', function (Blueprint $table): void {
                    $table->unique(
                        ['service_sale_id', 'service_line_no'],
                        'uq_expenses_service_sale_line',
                    );
                });
            }
            if (! $this->foreignKeyExists('expenses', 'expenses_service_sale_id_foreign')) {
                DB::statement('ALTER TABLE expenses MODIFY service_sale_id BIGINT NULL');
                Schema::table('expenses', function (Blueprint $table): void {
                    $table->foreign('service_sale_id')
                        ->references('id')
                        ->on('sales')
                        ->cascadeOnDelete();
                });
            }

            DB::statement('ALTER TABLE expenses MODIFY expense_amount DECIMAL(12,2) NULL');
            DB::statement('ALTER TABLE expenses MODIFY payment_method_id INT NULL');
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('expenses')) {
            if (Schema::hasColumn('expenses', 'service_sale_id')) {
                $expenseIds = DB::table('expenses')
                    ->whereNotNull('service_sale_id')
                    ->pluck('id')
                    ->all();
                if ($expenseIds !== [] && Schema::hasTable('journal_entries')) {
                    $entryIds = DB::table('journal_entries')
                        ->where('reference_type', 'like', 'service_sale_expense_v%')
                        ->whereIn('reference_id', $expenseIds)
                        ->pluck('id')
                        ->all();
                    if ($entryIds !== []) {
                        $reversalIds = DB::table('journal_entries')
                            ->where('reference_type', 'journal_reversal')
                            ->whereIn('reference_id', $entryIds)
                            ->pluck('id')
                            ->all();
                        $allEntryIds = [...$entryIds, ...$reversalIds];
                        if (Schema::hasTable('journal_entry_lines')) {
                            DB::table('journal_entry_lines')
                                ->whereIn('journal_entry_id', $allEntryIds)
                                ->delete();
                        }
                        DB::table('journal_entries')->whereIn('id', $allEntryIds)->delete();
                    }
                }
                DB::table('expenses')->whereNotNull('service_sale_id')->delete();
            }
            if ($this->foreignKeyExists('expenses', 'expenses_service_sale_id_foreign')) {
                Schema::table('expenses', function (Blueprint $table): void {
                    $table->dropForeign('expenses_service_sale_id_foreign');
                });
            }
            if ($this->indexExists('expenses', 'uq_expenses_service_sale_line')) {
                Schema::table('expenses', function (Blueprint $table): void {
                    $table->dropUnique('uq_expenses_service_sale_line');
                });
            }
            foreach (['service_sale_id', 'service_line_no', 'service_journal_version'] as $column) {
                if (Schema::hasColumn('expenses', $column)) {
                    Schema::table('expenses', function (Blueprint $table) use ($column): void {
                        $table->dropColumn($column);
                    });
                }
            }
            DB::statement('ALTER TABLE expenses MODIFY expense_amount DECIMAL(10,0) NULL');
            DB::statement('ALTER TABLE expenses MODIFY payment_method_id INT NOT NULL');
        }

        foreach (['cart_lines', 'sale_items'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'service_expenses')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropColumn('service_expenses');
                });
            }
        }
    }

    private function indexExists(string $table, string $index): bool
    {
        $database = Schema::getConnection()->getDatabaseName();

        return (int) (DB::selectOne(
            'SELECT COUNT(*) AS c FROM information_schema.statistics
             WHERE table_schema = ? AND table_name = ? AND index_name = ?',
            [$database, $table, $index],
        )->c ?? 0) > 0;
    }

    private function foreignKeyExists(string $table, string $constraint): bool
    {
        $database = Schema::getConnection()->getDatabaseName();

        return (int) (DB::selectOne(
            'SELECT COUNT(*) AS c FROM information_schema.referential_constraints
             WHERE constraint_schema = ? AND table_name = ? AND constraint_name = ?',
            [$database, $table, $constraint],
        )->c ?? 0) > 0;
    }
};
