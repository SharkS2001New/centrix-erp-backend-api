<?php

namespace App\Http\Controllers\Api\V1\Operations;

use App\Http\Controllers\Controller;
use App\Services\Attendance\CompanyMobileAttendanceService;
use Illuminate\Http\Request;
use InvalidArgumentException;

class CompanyMobileAttendanceController extends Controller
{
    public function __construct(protected CompanyMobileAttendanceService $attendance) {}

    /** GET /company-mobile-attendance/device-status */
    public function deviceStatus(Request $request)
    {
        $data = $request->validate([
            'company_code' => 'required|string|max:45',
            'device_identifier' => 'nullable|string|max:120',
            'branch_id' => 'nullable|integer',
        ]);

        try {
            $organization = $this->attendance->resolveOrganization($data['company_code']);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 404);
        }

        return response()->json(
            $this->attendance->deviceStatus(
                $organization,
                $data['device_identifier'] ?? null,
                isset($data['branch_id']) ? (int) $data['branch_id'] : null,
            ),
        );
    }

    /** GET /company-mobile-attendance/branches */
    public function branches(Request $request)
    {
        $data = $request->validate([
            'company_code' => 'required|string|max:45',
        ]);

        try {
            $organization = $this->attendance->resolveOrganization($data['company_code']);
            $branches = $this->attendance->listBranches($organization);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => $branches]);
    }

    /** POST /company-mobile-attendance/claim */
    public function claim(Request $request)
    {
        $data = $request->validate([
            'company_code' => 'required|string|max:45',
            'device_identifier' => 'required|string|min:12|max:120',
            'pairing_code' => 'required|string|min:4|max:12',
        ]);

        try {
            $organization = $this->attendance->resolveOrganization($data['company_code']);
            $result = $this->attendance->claimDevice(
                $organization,
                $data['device_identifier'],
                $data['pairing_code'],
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json($result);
    }

    /** GET /company-mobile-attendance/config */
    public function config(Request $request)
    {
        $data = $request->validate([
            'company_code' => 'required|string|max:45',
            'device_identifier' => 'required|string|min:12|max:120',
        ]);

        try {
            $organization = $this->attendance->resolveOrganization($data['company_code']);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 404);
        }

        try {
            return response()->json(
                $this->attendance->publicConfig(
                    $organization,
                    $data['device_identifier'],
                    $this->resolveDeviceSecret($request),
                ),
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    /** GET /company-mobile-attendance/employees */
    public function employees(Request $request)
    {
        $data = $request->validate([
            'company_code' => 'required|string|max:45',
            'device_identifier' => 'required|string|min:12|max:120',
            'q' => 'nullable|string|max:120',
            'limit' => 'nullable|integer|min:1|max:50',
        ]);

        try {
            $organization = $this->attendance->resolveOrganization($data['company_code']);
            $employees = $this->attendance->searchEmployees(
                $organization,
                $data['q'] ?? null,
                (int) ($data['limit'] ?? 25),
                $data['device_identifier'],
                $this->resolveDeviceSecret($request),
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => $employees]);
    }

    /** GET /company-mobile-attendance/employees/{employeeId}/session */
    public function employeeSession(Request $request, string $employeeId)
    {
        $data = $request->validate([
            'company_code' => 'required|string|max:45',
            'device_identifier' => 'required|string|min:12|max:120',
        ]);

        try {
            $organization = $this->attendance->resolveOrganization($data['company_code']);
            $state = $this->attendance->employeeSessionState(
                $organization,
                (int) $employeeId,
                $data['device_identifier'],
                $this->resolveDeviceSecret($request),
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json($state);
    }

    /** POST /company-mobile-attendance/clock-in */
    public function clockIn(Request $request)
    {
        $data = $request->validate([
            'company_code' => 'required|string|max:45',
            'device_identifier' => 'required|string|min:12|max:120',
            'employee_id' => 'required|integer',
            'verification_method' => 'required|in:face,fingerprint',
            'photo' => 'nullable|required_if:verification_method,face|image|max:10240',
            'face_embedding' => 'nullable|required_if:verification_method,face|string',
            'fingerprint_template' => 'nullable|required_if:verification_method,fingerprint|string|max:20000',
            'scanner_model' => 'nullable|string|max:120',
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'address' => 'nullable|string|max:500',
            'device_secret' => 'nullable|string|max:128',
        ]);

        $data['device_secret'] = $this->resolveDeviceSecret($request, $data['device_secret'] ?? null);

        try {
            $organization = $this->attendance->resolveOrganization($data['company_code']);
            $result = $this->attendance->clockIn($organization, $data);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $message = match (true) {
            ($result['face_enrolled'] ?? false) => 'Face enrolled and shift started successfully.',
            ($result['fingerprint_enrolled'] ?? false) => 'Fingerprint enrolled and shift started successfully.',
            ($data['verification_method'] ?? '') === 'fingerprint' => 'Shift started successfully.',
            default => 'Shift started successfully.',
        };

        $payload = [
            'message' => $message,
            'face_enrolled' => (bool) ($result['face_enrolled'] ?? false),
            'fingerprint_enrolled' => (bool) ($result['fingerprint_enrolled'] ?? false),
            'session' => $this->attendance->serializeSession($result['session']),
        ];
        if (! empty($result['device_secret'])) {
            $payload['device_secret'] = $result['device_secret'];
        }

        return response()->json($payload, 201);
    }

    /** POST /company-mobile-attendance/clock-out */
    public function clockOut(Request $request)
    {
        $data = $request->validate([
            'company_code' => 'required|string|max:45',
            'device_identifier' => 'required|string|min:12|max:120',
            'employee_id' => 'required|integer',
            'verification_method' => 'required|in:face,fingerprint',
            'photo' => 'nullable|required_if:verification_method,face|image|max:10240',
            'face_embedding' => 'nullable|required_if:verification_method,face|string',
            'fingerprint_template' => 'nullable|required_if:verification_method,fingerprint|string|max:20000',
            'scanner_model' => 'nullable|string|max:120',
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'address' => 'nullable|string|max:500',
            'device_secret' => 'nullable|string|max:128',
        ]);

        $data['device_secret'] = $this->resolveDeviceSecret($request, $data['device_secret'] ?? null);

        try {
            $organization = $this->attendance->resolveOrganization($data['company_code']);
            $result = $this->attendance->clockOut($organization, $data);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $payload = [
            'message' => 'Shift ended successfully.',
            'face_enrolled' => (bool) ($result['face_enrolled'] ?? false),
            'fingerprint_enrolled' => (bool) ($result['fingerprint_enrolled'] ?? false),
            'session' => $result['session'],
            'attendance' => $result['attendance'],
        ];
        if (! empty($result['device_secret'])) {
            $payload['device_secret'] = $result['device_secret'];
        }

        return response()->json($payload);
    }

    protected function resolveDeviceSecret(Request $request, ?string $bodySecret = null): ?string
    {
        $header = $request->header('X-Device-Secret');
        if (is_string($header) && trim($header) !== '') {
            return trim($header);
        }

        if (is_string($bodySecret) && trim($bodySecret) !== '') {
            return trim($bodySecret);
        }

        $input = $request->input('device_secret');
        if (is_string($input) && trim($input) !== '') {
            return trim($input);
        }

        return null;
    }
}
