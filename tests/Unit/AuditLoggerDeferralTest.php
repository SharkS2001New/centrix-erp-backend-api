<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Covers the afterCommit deferral path added to AuditLogger so audit INSERTs no
 * longer extend a business transaction's lock hold. These tests need a real
 * transaction manager, so they are isolated from the pure-unit AuditLoggerTest
 * (which runs without a database) and use RefreshDatabase.
 *
 * Persistence is overridden to count/throw instead of inserting, so no
 * audit_logs foreign-key parent rows (user/organization/branch) are required.
 */
class AuditLoggerDeferralTest extends TestCase
{
    use RefreshDatabase;

    public function test_deferred_audit_write_only_runs_after_the_business_transaction_commits(): void
    {
        $logger = new CountingPersistAuditLogger;

        DB::transaction(function () use ($logger): void {
            $logger->logAutomatic($this->actor(), 'update', 'customers', 12, [], ['customer_name' => 'Amina']);
            // Still inside the business transaction: the INSERT must not have run yet.
            $this->assertSame(0, $logger->persistCount);
        });

        // Business-transaction commit flushed the afterCommit callback exactly once.
        $this->assertSame(1, $logger->persistCount);
    }

    public function test_deferred_audit_write_is_discarded_when_the_business_transaction_rolls_back(): void
    {
        $logger = new CountingPersistAuditLogger;

        try {
            DB::transaction(function () use ($logger): void {
                $logger->logAutomatic($this->actor(), 'update', 'customers', 12, [], ['customer_name' => 'Amina']);
                throw new RuntimeException('business failure');
            });
            $this->fail('Expected the business transaction to roll back.');
        } catch (RuntimeException $e) {
            $this->assertSame('business failure', $e->getMessage());
        }

        // Rollback discards the afterCommit callback, so no audit row is written.
        $this->assertSame(0, $logger->persistCount);
    }

    public function test_deferred_non_transient_audit_error_does_not_escape_after_commit(): void
    {
        // Post-commit the business data is already durable; a late audit failure
        // (even a non-transient one) must never surface as operation failure.
        $logger = new class extends AuditLogger
        {
            protected function persistAuditLog(array $attributes): void
            {
                throw new QueryException(
                    'mysql',
                    'insert into `audit_logs` values (?)',
                    [],
                    new RuntimeException('SQLSTATE[42S02]: Base table or view not found.'),
                );
            }
        };

        $committed = false;
        DB::transaction(function () use ($logger, &$committed): void {
            $logger->logAutomatic($this->actor(), 'update', 'customers', 12, [], ['customer_name' => 'Amina']);
            $committed = true;
        });

        // The commit succeeded and the deferred audit failure was swallowed.
        $this->assertTrue($committed);
    }

    public function test_deferred_non_query_throwable_is_also_swallowed_after_commit(): void
    {
        $logger = new class extends AuditLogger
        {
            protected function persistAuditLog(array $attributes): void
            {
                throw new RuntimeException('unexpected audit failure');
            }
        };

        $committed = false;
        DB::transaction(function () use ($logger, &$committed): void {
            $logger->logAutomatic($this->actor(), 'update', 'customers', 12, [], ['customer_name' => 'Amina']);
            $committed = true;
        });

        // The commit completed and the deferred non-query failure was swallowed.
        $this->assertTrue($committed);
    }

    private function actor(): User
    {
        $user = new User;
        $user->id = 4;
        $user->organization_id = 8;
        $user->branch_id = 2;

        return $user;
    }
}

/**
 * Exercises the real write()/afterCommit deferral path but counts persistence
 * instead of inserting, so commit/rollback timing can be asserted without
 * audit_logs foreign-key parent rows.
 */
class CountingPersistAuditLogger extends AuditLogger
{
    public int $persistCount = 0;

    protected function persistAuditLog(array $attributes): void
    {
        $this->persistCount++;
    }
}
