<?php

namespace App\Services\Hospitality;

use App\Models\HospitalityCheck;
use App\Models\HospitalityCheckLine;
use App\Models\HospitalityFolio;
use App\Models\HospitalityRatePlan;
use App\Models\HospitalityRoom;
use App\Models\Organization;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sell vacant rooms from Hotel POS: nights × nightly rate, occupy as soon as the
 * stay is added to a check, auto-release when expected_checkout_at passes.
 */
class HospitalityPosRoomSaleService
{
    public const LINE_TYPE = 'room_stay';

    /**
     * @return list<array<string, mixed>>
     */
    public function listSellableRooms(Organization $org, ?string $q = null, ?int $branchId = null): array
    {
        if (! HospitalityServices::enabled($org, 'rooms')) {
            return [];
        }

        $query = HospitalityRoom::query()
            ->with(['roomType:id,code,name,base_rate'])
            ->where('organization_id', $org->id)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->where('is_active', true)
            ->whereIn('status', ['vacant', 'clean'])
            ->whereNull('sold_check_id')
            ->orderBy('room_number')
            ->limit(200);

        if ($q = trim((string) $q)) {
            $like = '%'.$q.'%';
            $query->where(function ($inner) use ($like) {
                $inner->where('room_number', 'like', $like)
                    ->orWhere('floor', 'like', $like)
                    ->orWhereHas('roomType', function ($t) use ($like) {
                        $t->where('name', 'like', $like)
                            ->orWhere('code', 'like', $like);
                    });
            });
        }

        $rooms = $query->get();
        $typeIds = $rooms->pluck('room_type_id')->filter()->unique()->values()->all();
        $defaultRatesByType = $typeIds === []
            ? []
            : HospitalityRatePlan::query()
                ->where('organization_id', $org->id)
                ->whereIn('room_type_id', $typeIds)
                ->where('is_default', true)
                ->where('is_active', true)
                ->get(['room_type_id', 'amount'])
                ->mapWithKeys(fn (HospitalityRatePlan $plan) => [
                    (int) $plan->room_type_id => round((float) $plan->amount, 2),
                ])
                ->all();

        return $rooms->map(function (HospitalityRoom $room) use ($org, $defaultRatesByType) {
            $typeId = $room->room_type_id ? (int) $room->room_type_id : null;
            $rate = $typeId && array_key_exists($typeId, $defaultRatesByType)
                ? $defaultRatesByType[$typeId]
                : round((float) ($room->roomType?->base_rate ?? 0), 2);

            return $this->roomToSellableArray($org, $room, $rate);
        })->all();
    }

    public function addRoomStayLine(
        HospitalityCheck $check,
        Organization $org,
        int $roomId,
        int $nights,
        Carbon $checkoutAt,
        ?string $guestName = null,
    ): HospitalityCheck {
        if (! HospitalityServices::enabled($org, 'rooms')) {
            throw ValidationException::withMessages([
                'service' => ['Rooms are not enabled for this organization.'],
            ]);
        }

        if ($nights < 1 || $nights > 90) {
            throw ValidationException::withMessages([
                'nights' => ['Nights must be between 1 and 90.'],
            ]);
        }

        if ($checkoutAt->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages([
                'checkout_at' => ['Checkout time must be in the future.'],
            ]);
        }

        return DB::transaction(function () use ($check, $org, $roomId, $nights, $checkoutAt, $guestName) {
            $room = HospitalityRoom::query()
                ->with('roomType')
                ->where('organization_id', $org->id)
                ->where('id', $roomId)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $room->is_active || ! in_array($room->status, ['vacant', 'clean'], true) || $room->sold_check_id) {
                throw ValidationException::withMessages([
                    'room_id' => ["Room {$room->room_number} is not available ({$room->status})."],
                ]);
            }

            $alreadyOnCheck = HospitalityCheckLine::query()
                ->where('check_id', $check->id)
                ->whereNotNull('modifiers')
                ->get()
                ->contains(function (HospitalityCheckLine $line) use ($roomId) {
                    $mods = is_array($line->modifiers) ? $line->modifiers : [];

                    return ($mods['type'] ?? null) === self::LINE_TYPE
                        && (int) ($mods['room_id'] ?? 0) === $roomId;
                });
            if ($alreadyOnCheck) {
                throw ValidationException::withMessages([
                    'room_id' => ["Room {$room->room_number} is already on this check."],
                ]);
            }

            $nightly = $this->nightlyRateForRoom($org, $room);
            if ($nightly <= 0) {
                throw ValidationException::withMessages([
                    'room_id' => ["Room {$room->room_number} has no nightly rate. Set a room type base rate or default rate plan."],
                ]);
            }

            $qty = (float) $nights;
            $lineTotal = round($nightly * $qty, 2);
            $sort = (int) HospitalityCheckLine::query()->where('check_id', $check->id)->max('sort_order') + 1;
            $checkoutIso = $checkoutAt->toIso8601String();
            $desc = sprintf(
                'Room %s · %d night%s · out %s',
                $room->room_number,
                $nights,
                $nights === 1 ? '' : 's',
                $checkoutAt->timezone(config('app.timezone'))->format('d M Y H:i'),
            );

            HospitalityCheckLine::create([
                'organization_id' => $check->organization_id,
                'check_id' => $check->id,
                'product_id' => null,
                'product_code' => null,
                'description' => $desc,
                'qty' => $qty,
                'unit_price' => $nightly,
                'line_total' => $lineTotal,
                'vat_amount' => 0,
                'vat_id' => null,
                'modifiers' => [
                    'type' => self::LINE_TYPE,
                    'room_id' => (int) $room->id,
                    'room_number' => (string) $room->room_number,
                    'room_type' => $room->roomType?->name,
                    'nights' => $nights,
                    'nightly_rate' => $nightly,
                    'checkout_at' => $checkoutIso,
                ],
                'sort_order' => $sort,
            ]);

            $guest = trim((string) ($guestName ?? $check->guest_name ?? ''));
            if ($guest !== '') {
                $check->update(['guest_name' => mb_substr($guest, 0, 160)]);
            }

            $meta = is_array($check->meta) ? $check->meta : [];
            $meta['room_stays'] = array_values(array_merge(
                is_array($meta['room_stays'] ?? null) ? $meta['room_stays'] : [],
                [[
                    'room_id' => (int) $room->id,
                    'room_number' => (string) $room->room_number,
                    'nights' => $nights,
                    'checkout_at' => $checkoutIso,
                    'nightly_rate' => $nightly,
                ]],
            ));
            $check->update(['meta' => $meta]);

            $this->occupyRoomForPosStay(
                $room,
                $check,
                $checkoutAt,
                trim((string) ($check->fresh()->guest_name ?? $guest ?? '')) ?: 'Guest',
            );

            return app(HospitalityCheckService::class)->recalculate($check->fresh());
        });
    }

    /**
     * After full payment, occupy rooms sold on the check until expected checkout.
     */
    public function occupyRoomsFromSettledCheck(HospitalityCheck $check, User $user): void
    {
        $lines = HospitalityCheckLine::query()
            ->where('check_id', $check->id)
            ->whereNotNull('modifiers')
            ->get()
            ->filter(function (HospitalityCheckLine $line) {
                $mods = is_array($line->modifiers) ? $line->modifiers : [];

                return ($mods['type'] ?? null) === self::LINE_TYPE;
            });

        if ($lines->isEmpty()) {
            return;
        }

        $guestName = trim((string) ($check->guest_name ?? '')) ?: 'Guest';

        foreach ($lines as $line) {
            $mods = is_array($line->modifiers) ? $line->modifiers : [];
            $roomId = (int) ($mods['room_id'] ?? 0);
            if ($roomId < 1) {
                continue;
            }
            $checkoutRaw = $mods['checkout_at'] ?? null;
            $checkoutAt = $checkoutRaw ? Carbon::parse($checkoutRaw) : now()->addDay()->setTime(10, 0);

            $room = HospitalityRoom::query()
                ->where('organization_id', $check->organization_id)
                ->where('id', $roomId)
                ->lockForUpdate()
                ->first();
            if (! $room) {
                continue;
            }
            $this->occupyRoomForPosStay($room, $check, $checkoutAt, $guestName);
        }
    }

    public function occupyRoomForPosStay(
        HospitalityRoom $room,
        HospitalityCheck $check,
        Carbon $checkoutAt,
        string $guestName,
    ): void {
        if (in_array($room->status, ['occupied', 'ooo'], true) && (int) $room->sold_check_id !== (int) $check->id) {
            throw ValidationException::withMessages([
                'room_id' => ["Room {$room->room_number} was taken before this sale completed."],
            ]);
        }
        $openFolio = HospitalityFolio::query()
            ->where('organization_id', $check->organization_id)
            ->where('room_id', $room->id)
            ->where('status', 'open')
            ->exists();
        if ($openFolio) {
            throw ValidationException::withMessages([
                'room_id' => ["Room {$room->room_number} has an open guest folio — use Front desk / folio stay, not POS room sale."],
            ]);
        }

        $room->update([
            'status' => 'occupied',
            'guest_name' => mb_substr($guestName !== '' ? $guestName : 'Guest', 0, 160),
            'guest_phone' => null,
            'checked_in_at' => $room->checked_in_at ?? now(),
            'expected_checkout_at' => $checkoutAt,
            'sold_check_id' => $check->id,
        ]);
    }

    /**
     * Free rooms whose expected checkout time has passed.
     *
     * @return array{released: int}
     */
    public function releaseExpiredStays(?Carbon $asOf = null): array
    {
        $asOf = $asOf ?? now();
        $released = 0;

        HospitalityRoom::query()
            ->where('status', 'occupied')
            ->whereNotNull('sold_check_id') // Hotel POS prepaid stays only — never auto-vacate PMS folio guests.
            ->whereNotNull('expected_checkout_at')
            ->where('expected_checkout_at', '<=', $asOf)
            ->orderBy('id')
            ->chunkById(100, function ($rooms) use (&$released) {
                foreach ($rooms as $room) {
                    /** @var HospitalityRoom $room */
                    $openFolio = HospitalityFolio::query()
                        ->where('organization_id', $room->organization_id)
                        ->where('room_id', $room->id)
                        ->where('status', 'open')
                        ->exists();
                    if ($openFolio) {
                        // PMS folio still owns the room — clear POS stamp only.
                        $room->update([
                            'sold_check_id' => null,
                            'expected_checkout_at' => null,
                        ]);
                        continue;
                    }
                    // Prepaid POS stay ended — room is sellable again on Hotel POS.
                    $room->update([
                        'status' => 'vacant',
                        'guest_name' => null,
                        'guest_phone' => null,
                        'checked_in_at' => null,
                        'expected_checkout_at' => null,
                        'sold_check_id' => null,
                    ]);
                    $released++;
                }
            });

        return ['released' => $released];
    }

    /** Vacate rooms occupied by a voided / cleared Hotel POS stay. */
    public function releaseRoomsForVoidedCheck(HospitalityCheck $check): void
    {
        $this->vacateRoomsHeldByCheck($check);
    }

    public function releaseRoomIfHeldByCheck(HospitalityCheck $check, int $roomId): void
    {
        if ($roomId < 1) {
            return;
        }
        $stillOnCheck = HospitalityCheckLine::query()
            ->where('check_id', $check->id)
            ->whereNotNull('modifiers')
            ->get()
            ->contains(function (HospitalityCheckLine $line) use ($roomId) {
                return $this->roomIdFromStayLine($line) === $roomId;
            });
        if ($stillOnCheck) {
            return;
        }
        $this->vacateRoomsHeldByCheck($check, $roomId);
    }

    public function roomIdFromStayLine(?HospitalityCheckLine $line): ?int
    {
        if (! $line) {
            return null;
        }
        $mods = is_array($line->modifiers) ? $line->modifiers : [];
        if (($mods['type'] ?? null) !== self::LINE_TYPE) {
            return null;
        }
        $id = (int) ($mods['room_id'] ?? 0);

        return $id > 0 ? $id : null;
    }

    protected function vacateRoomsHeldByCheck(HospitalityCheck $check, ?int $roomId = null): void
    {
        $query = HospitalityRoom::query()
            ->where('organization_id', $check->organization_id)
            ->where('sold_check_id', $check->id);
        if ($roomId) {
            $query->where('id', $roomId);
        }
        $query->update([
            'status' => 'vacant',
            'guest_name' => null,
            'guest_phone' => null,
            'checked_in_at' => null,
            'expected_checkout_at' => null,
            'sold_check_id' => null,
        ]);
    }

    public function nightlyRateForRoom(Organization $org, HospitalityRoom $room): float
    {
        $roomTypeId = $room->room_type_id;
        if ($roomTypeId) {
            $defaultPlan = HospitalityRatePlan::query()
                ->where('organization_id', $org->id)
                ->where('room_type_id', $roomTypeId)
                ->where('is_default', true)
                ->where('is_active', true)
                ->first();
            if ($defaultPlan) {
                return round((float) $defaultPlan->amount, 2);
            }
        }

        return round((float) ($room->roomType?->base_rate ?? 0), 2);
    }

    /**
     * @return array<string, mixed>
     */
    public function roomToSellableArray(Organization $org, HospitalityRoom $room, ?float $nightlyRate = null): array
    {
        $rate = $nightlyRate ?? $this->nightlyRateForRoom($org, $room);

        return [
            'id' => $room->id,
            'room_number' => $room->room_number,
            'floor' => $room->floor,
            'status' => $room->status,
            'nightly_rate' => $rate,
            'room_type' => $room->roomType ? [
                'id' => $room->roomType->id,
                'code' => $room->roomType->code,
                'name' => $room->roomType->name,
                'base_rate' => (float) $room->roomType->base_rate,
            ] : null,
            // Synthetic catalog-shaped fields so the POS tile UI can reuse product rendering patterns.
            'product_code' => 'ROOM-'.$room->id,
            'product_name' => 'Room '.$room->room_number
                .($room->roomType?->name ? ' · '.$room->roomType->name : ''),
            'unit_price' => $rate,
            'is_room' => true,
            'has_image' => false,
            'image_url' => null,
            'is_popular' => false,
            'menu_group' => 'rooms',
        ];
    }
}
