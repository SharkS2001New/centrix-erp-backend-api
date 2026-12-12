<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('DROP VIEW IF EXISTS v_hr_dashboard_kpi');

        DB::unprepared(<<<'SQL'
CREATE VIEW v_hr_dashboard_kpi AS
SELECT
    o.id AS organization_id,
    (SELECT COUNT(*) FROM employees emp WHERE emp.organization_id = o.id) AS total_employees,
    (SELECT COUNT(*) FROM employees emp WHERE emp.organization_id = o.id AND emp.is_active = 1 AND emp.employment_status = 'active') AS active_employees,
    (SELECT COUNT(*) FROM departments dep WHERE dep.organization_id = o.id AND dep.is_active = 1) AS department_count,
    (SELECT COALESCE(SUM(emp.base_salary), 0) FROM employees emp WHERE emp.organization_id = o.id AND emp.is_active = 1 AND emp.employment_status = 'active') AS monthly_base_payroll,
    (SELECT COUNT(*) FROM employees emp WHERE emp.organization_id = o.id AND emp.contract_end_date IS NOT NULL AND emp.contract_end_date >= CURDATE() AND emp.contract_end_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY) AND emp.employment_status = 'active') AS contracts_expiring_90d,
    (SELECT COUNT(*) FROM employees emp WHERE emp.organization_id = o.id AND emp.employment_status IN ('terminated', 'retired')) AS separated_employees,
    (SELECT COUNT(*) FROM payroll_runs pr JOIN pay_periods pp ON pr.pay_period_id = pp.id WHERE pp.organization_id = o.id AND pr.status IN ('processed', 'paid')) AS processed_payroll_runs
FROM organizations o
SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP VIEW IF EXISTS v_hr_dashboard_kpi');

        DB::unprepared(<<<'SQL'
CREATE VIEW v_hr_dashboard_kpi AS
SELECT
    o.id AS organization_id,
    (SELECT COUNT(*) FROM employees emp WHERE emp.organization_id = o.id) AS total_employees,
    (SELECT COUNT(*) FROM employees emp WHERE emp.organization_id = o.id AND emp.is_active = 1 AND emp.employment_status = 'active') AS active_employees,
    (SELECT COUNT(*) FROM departments dep WHERE dep.organization_id = o.id AND dep.is_active = 1) AS department_count,
    (SELECT COALESCE(SUM(emp.base_salary), 0) FROM employees emp WHERE emp.organization_id = o.id AND emp.is_active = 1 AND emp.employment_status = 'active') AS monthly_base_payroll,
    (SELECT COUNT(*) FROM employees emp WHERE emp.organization_id = o.id AND emp.contract_end_date IS NOT NULL AND emp.contract_end_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY) AND emp.employment_status = 'active') AS contracts_expiring_90d,
    (SELECT COUNT(*) FROM employees emp WHERE emp.organization_id = o.id AND emp.employment_status IN ('terminated', 'retired')) AS separated_employees,
    (SELECT COUNT(*) FROM payroll_runs pr JOIN pay_periods pp ON pr.pay_period_id = pp.id WHERE pp.organization_id = o.id AND pr.status IN ('processed', 'paid')) AS processed_payroll_runs
FROM organizations o
SQL);
    }
};
