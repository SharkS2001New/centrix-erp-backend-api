<?php

namespace App\Services\Attendance;

use App\Models\AttendanceMobileDevice;
use App\Models\Branch;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

class AttendanceMobileDeviceService
{
    public const SECRET_OVERLAP_SECONDS = 300;

    public const PAIRING_TTL_HOURS = 48;

    public function __construct(
        protected AttendanceBranchPremisesService $branchPremises,
    ) {}

    public function normalizeIdentifier(string $identifier, ?string $platform = null): string
    {
        $normalized = mb_strtolower(trim($identifier));
        if ($normalized === '') {
            return '';
        }

        if (preg_match('/^(android|ios):(.+)$/', $normalized, $matches) === 1) {
            return $matches[1].':'.trim($matches[2]);
        }

        $platform = $platform !== null ? mb_strtolower(trim($platform)) : '';
        if ($platform === 'android' || $platform === 'ios') {
            return $platform.':'.$normalized;
        }

        return $normalized;
    }

    public function assertValidDeviceIdentifier(string $deviceIdentifier): string
    {
        $normalized = $this->normalizeIdentifier($deviceIdentifier);
        if ($normalized === '') {
            throw new InvalidArgumentException('Device identifier is required.');
        }

        $core = preg_match('/^(android|ios):(.+)$/', $normalized, $matches) === 1
            ? $matches[2]
            : $normalized;

        if (strlen($core) < 12) {
            throw new InvalidArgumentException('Device identifier is too short to be trusted.');
        }

        if (preg_match('/^(test|demo|00000000|1234567890|device|attendance)$/i', $core) === 1) {
            throw new InvalidArgumentException('Device identifier is not allowed.');
        }

        return $normalized;
    }

    /** @return list<string> */
    public function identifierLookupKeys(string $identifier, ?string $platform = null): array
    {
        $canonical = $this->normalizeIdentifier($identifier, $platform);
        if ($canonical === '') {
            return [];
        }

        $keys = [$canonical];

        if (preg_match('/^(android|ios):(.+)$/', $canonical, $matches) === 1) {
            $keys[] = $matches[2];
        } else {
            $keys[] = 'android:'.$canonical;
            $keys[] = 'ios:'.$canonical;
        }

        return array_values(array_unique($keys));
    }

    public function findRegisteredDevice(Organization $organization, string $deviceIdentifier): ?AttendanceMobileDevice
    {
        $keys = $this->identifierLookupKeys($deviceIdentifier);
        if ($keys === []) {
            return null;
        }

        return AttendanceMobileDevice::query()
            ->with('branch:id,branch_name,branch_code')
            ->where('organization_id', $organization->id)
            ->whereIn('device_identifier', $keys)
            ->where('is_active', true)
            ->first();
    }

    public function assertRegisteredDevice(Organization $organization, string $deviceIdentifier): AttendanceMobileDevice
    {
        $normalized = $this->assertValidDeviceIdentifier($deviceIdentifier);
        $device = $this->findRegisteredDevice($organization, $normalized);
        if (! $device) {
            throw new InvalidArgumentException('This phone is not registered for company attendance.');
        }

        return $device;
    }

    public function assertAuthenticatedDevice(
        Organization $organization,
        string $deviceIdentifier,
        ?string $deviceSecret = null,
    ): AttendanceMobileDevice {
        $device = $this->assertRegisteredDevice($organization, $deviceIdentifier);

        if ($device->hasPendingPairing() && ! $device->isSecretBound()) {
            throw new InvalidArgumentException('Complete device pairing on this phone before marking attendance.');
        }

        if (! $device->isSecretBound()) {
            return $device;
        }

        $secret = is_string($deviceSecret) ? trim($deviceSecret) : '';
        if ($secret === '') {
            throw new InvalidArgumentException('Device secret is required for this attendance phone.');
        }

        if ($this->secretMatches($device->device_secret_hash, $secret)) {
            return $device;
        }

        if ($this->previousSecretStillValid($device) && $this->secretMatches($device->device_secret_previous_hash, $secret)) {
            return $device;
        }

        throw new InvalidArgumentException('Device secret is invalid for this attendance phone.');
    }

    /** @return array{pairing_code: string, pairing_code_expires_at: string} */
    public function issuePairingCode(AttendanceMobileDevice $device): array
    {
        $code = $this->generatePairingCode();
        $expiresAt = now()->addHours(self::PAIRING_TTL_HOURS);

        $device->forceFill([
            'pairing_code_hash' => Hash::make($code),
            'pairing_code_expires_at' => $expiresAt,
            'device_secret_hash' => null,
            'device_secret_previous_hash' => null,
            'device_secret_rotated_at' => null,
        ])->save();

        return [
            'pairing_code' => $code,
            'pairing_code_expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    /**
     * @return array{
     *     device: AttendanceMobileDevice,
     *     device_secret: string,
     *     status: array<string, mixed>
     * }
     */
    public function claimDevice(
        Organization $organization,
        string $deviceIdentifier,
        string $pairingCode,
    ): array {
        $device = $this->assertRegisteredDevice($organization, $deviceIdentifier);

        if (! $device->hasPendingPairing()) {
            throw new InvalidArgumentException('No active pairing code for this phone. Ask HR to re-issue pairing.');
        }

        $code = trim($pairingCode);
        if ($code === '' || ! Hash::check($code, (string) $device->pairing_code_hash)) {
            throw new InvalidArgumentException('Pairing code is invalid or expired.');
        }

        $secret = $this->generateDeviceSecret();
        $now = now();

        $device->forceFill([
            'device_secret_hash' => $this->hashSecret($secret),
            'device_secret_previous_hash' => null,
            'device_secret_rotated_at' => $now,
            'pairing_code_hash' => null,
            'pairing_code_expires_at' => null,
        ])->save();

        $device->loadMissing('branch:id,branch_name,branch_code');

        return [
            'device' => $device,
            'device_secret' => $secret,
            'status' => $this->deviceStatus($organization, $device->device_identifier),
        ];
    }

    public function rotateDeviceSecret(AttendanceMobileDevice $device): string
    {
        $secret = $this->generateDeviceSecret();
        $previous = $device->device_secret_hash;

        $device->forceFill([
            'device_secret_previous_hash' => $previous,
            'device_secret_hash' => $this->hashSecret($secret),
            'device_secret_rotated_at' => now(),
        ])->save();

        return $secret;
    }

    /** @return array<string, mixed> */
    public function deviceStatus(
        Organization $organization,
        ?string $deviceIdentifier,
        ?int $pendingBranchId = null,
    ): array {
        $settings = HrAttendanceSettingsResolver::forOrganization($organization);
        $featureEnabled = ($settings['attendance_capture_mode'] ?? '') === 'company_mobile';

        if (! $deviceIdentifier) {
            $branchId = $pendingBranchId;
            $hasPremises = $branchId
                ? $this->branchPremises->hasPremisesForBranch($organization, $branchId)
                : $this->organizationHasAnyPremises($organization);

            return [
                'feature_enabled' => $featureEnabled,
                'has_premises_location' => $hasPremises,
                'device_registered' => false,
                'attendance_phone' => false,
                'secret_bound' => false,
                'claim_required' => false,
                'pairing_pending' => false,
                'branch_id' => $branchId,
            ];
        }

        $device = $this->findRegisteredDevice($organization, $deviceIdentifier);
        $branchId = $device?->branch_id ?? $pendingBranchId;
        $hasPremises = $branchId
            ? $this->branchPremises->hasPremisesForBranch($organization, (int) $branchId)
            : false;
        $secretBound = $device?->isSecretBound() ?? false;
        $pairingPending = $device?->hasPendingPairing() ?? false;
        $claimRequired = $device !== null && (! $secretBound || $pairingPending);
        $ready = $device !== null && $featureEnabled && $hasPremises && $secretBound && ! $pairingPending;

        // Legacy unbound phones (registered before pairing) stay usable until re-paired.
        if ($device !== null && ! $secretBound && ! $pairingPending) {
            $ready = $featureEnabled && $hasPremises;
            $claimRequired = false;
        }

        return [
            'feature_enabled' => $featureEnabled,
            'has_premises_location' => $hasPremises,
            'device_registered' => $device !== null,
            'attendance_phone' => $ready,
            'secret_bound' => $secretBound,
            'claim_required' => $claimRequired,
            'pairing_pending' => $pairingPending,
            'device_label' => $device?->device_label,
            'branch_id' => $device?->branch_id,
            'branch_name' => $device?->branch?->branch_name,
            'branch_code' => $device?->branch?->branch_code,
        ];
    }

    /**
     * @return array{device: AttendanceMobileDevice, pairing_code: string, pairing_code_expires_at: string}
     */
    public function register(
        Organization $organization,
        User $user,
        string $deviceIdentifier,
        int $branchId,
        ?string $label = null,
        ?string $platform = null,
    ): array {
        $normalized = $this->normalizeIdentifier($deviceIdentifier, $platform);
        if ($normalized === '') {
            throw new InvalidArgumentException('Device identifier is required.');
        }

        $this->assertBranchInOrganization($organization, $branchId);

        $lookupKeys = $this->identifierLookupKeys($deviceIdentifier, $platform);
        $existing = AttendanceMobileDevice::query()
            ->where('organization_id', $organization->id)
            ->whereIn('device_identifier', $lookupKeys)
            ->first();

        if ($existing !== null && $existing->device_identifier !== $normalized) {
            $existing->update(['device_identifier' => $normalized]);
        }

        $device = AttendanceMobileDevice::query()->updateOrCreate(
            [
                'organization_id' => $organization->id,
                'device_identifier' => $normalized,
            ],
            [
                'branch_id' => $branchId,
                'device_label' => $label ? mb_substr(trim($label), 0, 120) : null,
                'platform' => $platform ? mb_substr(trim($platform), 0, 32) : null,
                'is_active' => true,
                'registered_by' => $user->id,
            ],
        );

        $pairing = $this->issuePairingCode($device);

        return [
            'device' => $device->fresh([
                'registeredByUser:id,full_name,username',
                'branch:id,branch_name,branch_code',
            ]),
            'pairing_code' => $pairing['pairing_code'],
            'pairing_code_expires_at' => $pairing['pairing_code_expires_at'],
        ];
    }

    public function validateBranch(Organization $organization, int $branchId): void
    {
        $this->assertBranchInOrganization($organization, $branchId);
    }

    protected function generatePairingCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    protected function generateDeviceSecret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    protected function hashSecret(string $secret): string
    {
        return hash('sha256', $secret);
    }

    protected function secretMatches(?string $hash, string $plain): bool
    {
        if (! is_string($hash) || $hash === '') {
            return false;
        }

        return hash_equals($hash, $this->hashSecret($plain));
    }

    protected function previousSecretStillValid(AttendanceMobileDevice $device): bool
    {
        if (! is_string($device->device_secret_previous_hash) || $device->device_secret_previous_hash === '') {
            return false;
        }

        if ($device->device_secret_rotated_at === null) {
            return false;
        }

        return $device->device_secret_rotated_at->gt(now()->subSeconds(self::SECRET_OVERLAP_SECONDS));
    }

    protected function organizationHasAnyPremises(Organization $organization): bool
    {
        foreach ($this->branchPremises->listForOrganization($organization) as $row) {
            if ($row['has_premises_location']) {
                return true;
            }
        }

        return false;
    }

    protected function assertBranchInOrganization(Organization $organization, int $branchId): void
    {
        $exists = Branch::query()
            ->where('organization_id', $organization->id)
            ->whereKey($branchId)
            ->exists();

        if (! $exists) {
            throw new InvalidArgumentException('Branch not found in this organization.');
        }
    }
}
