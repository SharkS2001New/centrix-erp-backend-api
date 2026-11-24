<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('journal_entries')) {
            return;
        }

        Schema::table('journal_entries', function (Blueprint $table) {
            if (! $this->indexExists('journal_entries', 'idx_journal_entries_reference')) {
                // Matches reference-reversal lookups filtering
                // organization_id = ? AND reference_type = ? AND reference_id = ? AND status = ?
                // which previously fell back to uq_entry_number and scanned ~25k rows.
                $table->index(
                    ['organization_id', 'reference_type', 'reference_id', 'status'],
                    'idx_journal_entries_reference',
                );
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('journal_entries')) {
            return;
        }

        Schema::table('journal_entries', function (Blueprint $table) {
            if ($this->indexExists('journal_entries', 'idx_journal_entries_reference')) {
                $table->dropIndex('idx_journal_entries_reference');
            }
        });
    }

    protected function indexExists(string $table, string $index): bool
    {
        foreach (Schema::getIndexes($table) as $meta) {
            if (($meta['name'] ?? '') === $index) {
                return true;
            }
        }

        return false;
    }
};
