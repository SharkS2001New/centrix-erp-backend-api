<?php

namespace App\Http\Controllers\Api\V1\Driving;

use App\Http\Controllers\Controller;
use App\Models\Driving\DrivingStaffPayItem;
use App\Services\Driving\DrivingPayrollService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DrivingStaffController extends Controller
{
    public function __construct(protected DrivingPayrollService $payroll) {}

    public function index(Request $request)
    {
        return response()->json($this->payroll->listStaff($request->user(), $request));
    }

    public function summary(Request $request)
    {
        return response()->json($this->payroll->payrollSummary($request->user(), $request));
    }

    public function runs(Request $request)
    {
        return response()->json($this->payroll->payrollRuns($request->user(), $request));
    }

    public function run(Request $request, int $run)
    {
        return response()->json($this->payroll->payrollRun($request->user(), $run, $request));
    }

    public function generatePayroll(Request $request)
    {
        return response()->json($this->payroll->generatePayroll($request->user(), $request), 201);
    }

    public function approvePayroll(Request $request, int $run)
    {
        $payrollRun = $this->payroll->approvePayroll($request->user(), $run, $request);

        return response()->json([
            'data' => $payrollRun,
            'message' => 'Driving School payroll approved.',
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'full_name' => ['required', 'string', 'max:200'],
            'phone' => ['nullable', 'string', 'max:45'],
            'email' => ['nullable', 'email', 'max:255'],
            'job_title' => ['nullable', 'string', 'max:100'],
            'employment_type' => ['nullable', 'in:permanent,contract,casual,intern'],
            'employment_status' => ['nullable', 'in:active,suspended,terminated,retired'],
            'hire_date' => ['nullable', 'date'],
            'base_salary' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'monthly_allowance' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'pays_sha' => ['nullable', 'boolean'],
            'pays_nssf' => ['nullable', 'boolean'],
            'pays_housing_levy' => ['nullable', 'boolean'],
            'pays_paye' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $staff = $this->payroll->createStaff($request->user(), $data, $request);

        return response()->json(['data' => $staff, 'message' => 'Staff member saved.'], 201);
    }

    public function update(Request $request, int $employee)
    {
        $staff = $this->payroll->staffFor($request->user(), $employee, $request);
        $data = $request->validate([
            'full_name' => ['sometimes', 'string', 'max:200'],
            'phone' => ['nullable', 'string', 'max:45'],
            'email' => ['nullable', 'email', 'max:255'],
            'job_title' => ['nullable', 'string', 'max:100'],
            'employment_type' => ['nullable', 'in:permanent,contract,casual,intern'],
            'employment_status' => ['nullable', 'in:active,suspended,terminated,retired'],
            'hire_date' => ['nullable', 'date'],
            'base_salary' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'monthly_allowance' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'pays_sha' => ['nullable', 'boolean'],
            'pays_nssf' => ['nullable', 'boolean'],
            'pays_housing_levy' => ['nullable', 'boolean'],
            'pays_paye' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $staff = $this->payroll->updateStaff($request->user(), $staff, $data, $request);

        return response()->json(['data' => $staff, 'message' => 'Staff member updated.']);
    }

    public function destroy(Request $request, int $employee)
    {
        $staff = $this->payroll->staffFor($request->user(), $employee, $request);
        $this->payroll->deleteStaff($staff, $request->user(), $request);

        return response()->json(null, 204);
    }

    public function payments(Request $request, int $employee)
    {
        $staff = $this->payroll->staffFor($request->user(), $employee, $request);

        return response()->json($this->payroll->salaryPayments($staff, $request));
    }

    public function storePayment(Request $request, int $employee)
    {
        $staff = $this->payroll->staffFor($request->user(), $employee, $request);
        $data = $this->payroll->validatePaymentPayload($request);
        $payment = $this->payroll->recordSalaryPayment($request->user(), $staff, $data, $request);

        return response()->json([
            'data' => $payment,
            'message' => 'Salary payment recorded.',
        ], 201);
    }

    public function destroyPayment(Request $request, int $payment)
    {
        $this->payroll->deleteSalaryPayment($request->user(), $payment, $request);

        return response()->json(null, 204);
    }

    public function attendance(Request $request)
    {
        return response()->json($this->payroll->attendanceRegister($request->user(), $request));
    }

    public function storeAttendance(Request $request)
    {
        $data = $request->validate([
            'staff_id' => ['required', 'integer'],
            'date' => ['required', 'date'],
            'status' => ['required', Rule::in(DrivingPayrollService::ATTENDANCE_STATUSES)],
            'check_in' => ['nullable', 'date_format:H:i'],
            'check_out' => ['nullable', 'date_format:H:i'],
            'hours_worked' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'overtime_hours' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'notes' => ['nullable', 'string', 'max:500'],
            'source' => ['nullable', Rule::in(DrivingPayrollService::ATTENDANCE_SOURCES)],
            'device_identifier' => ['nullable', 'string', 'max:100'],
        ]);
        $record = $this->payroll->saveAttendance($request->user(), $data, $request);

        return response()->json(['data' => $record, 'message' => 'Attendance saved.'], 201);
    }

    public function storeAttendanceDay(Request $request)
    {
        $data = $request->validate([
            'date' => ['required', 'date'],
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.staff_id' => ['required', 'integer'],
            'entries.*.status' => ['nullable', Rule::in(DrivingPayrollService::ATTENDANCE_STATUSES)],
            'entries.*.check_in' => ['nullable', 'date_format:H:i'],
            'entries.*.check_out' => ['nullable', 'date_format:H:i'],
            'entries.*.hours_worked' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'entries.*.overtime_hours' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'entries.*.notes' => ['nullable', 'string', 'max:500'],
            'entries.*.source' => ['nullable', Rule::in(DrivingPayrollService::ATTENDANCE_SOURCES)],
            'entries.*.device_identifier' => ['nullable', 'string', 'max:100'],
        ]);
        $saved = $this->payroll->saveAttendanceDay($request->user(), $data['date'], $data['entries'], $request);

        return response()->json([
            'saved' => $saved,
            'message' => $saved.' attendance record'.($saved === 1 ? '' : 's').' saved.',
        ]);
    }

    public function syncAttendanceDevices(Request $request)
    {
        $data = $request->validate([
            'date' => ['nullable', 'date'],
        ]);
        $result = $this->payroll->syncAttendanceFromDevices($request->user(), $request, $data['date'] ?? null);

        return response()->json($result);
    }

    public function payItems(Request $request, int $employee)
    {
        $staff = $this->payroll->staffFor($request->user(), $employee, $request);

        return response()->json($this->payroll->staffPayItems($request->user(), $staff, $request));
    }

    public function storePayItem(Request $request, int $employee)
    {
        $staff = $this->payroll->staffFor($request->user(), $employee, $request);
        $data = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'type' => ['required', Rule::in(DrivingStaffPayItem::TYPES)],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999'],
            'hours' => ['nullable', 'numeric', 'min:0', 'max:744'],
            'description' => ['nullable', 'string', 'max:200'],
        ]);
        $item = $this->payroll->createPayItem($request->user(), $staff, $data, $request);

        return response()->json(['data' => $item, 'message' => 'Pay item added.'], 201);
    }

    public function destroyPayItem(Request $request, int $item)
    {
        $this->payroll->deletePayItem($request->user(), $item, $request);

        return response()->json(null, 204);
    }
}
