<?php

namespace App\Http\Controllers\Api\V1\Driving;

use App\Http\Controllers\Controller;
use App\Services\Driving\DrivingPayrollService;
use Illuminate\Http\Request;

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
            'is_active' => ['nullable', 'boolean'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $employee = $this->payroll->createStaff($request->user(), $data, $request);

        return response()->json(['data' => $employee, 'message' => 'Staff member saved.'], 201);
    }

    public function update(Request $request, int $employee)
    {
        $model = $this->payroll->employeeFor($request->user(), $employee, $request);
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
            'is_active' => ['nullable', 'boolean'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $model = $this->payroll->updateStaff($request->user(), $model, $data, $request);

        return response()->json(['data' => $model, 'message' => 'Staff member updated.']);
    }

    public function destroy(Request $request, int $employee)
    {
        $model = $this->payroll->employeeFor($request->user(), $employee, $request);
        $this->payroll->deleteStaff($model);

        return response()->json(null, 204);
    }

    public function payments(Request $request, int $employee)
    {
        $model = $this->payroll->employeeFor($request->user(), $employee, $request);

        return response()->json($this->payroll->salaryPayments($model, $request));
    }

    public function storePayment(Request $request, int $employee)
    {
        $model = $this->payroll->employeeFor($request->user(), $employee, $request);
        $data = $this->payroll->validatePaymentPayload($request);
        $payment = $this->payroll->recordSalaryPayment($request->user(), $model, $data, $request);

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
}
