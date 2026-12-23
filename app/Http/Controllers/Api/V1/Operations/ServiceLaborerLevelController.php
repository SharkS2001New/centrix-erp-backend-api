<?php

namespace App\Http\Controllers\Api\V1\Operations;

use App\Http\Controllers\Controller;
use App\Models\ServiceLaborerLevel;
use App\Services\Auth\UserAccessService;
use App\Services\Erp\ErpContext;
use App\Services\Sales\ServiceCasualPayService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ServiceLaborerLevelController extends Controller
{
    public function __construct(
        private readonly ErpContext $erp,
        private readonly UserAccessService $access,
        private readonly ServiceCasualPayService $casualPay,
    ) {}

    public function index(Request $request)
    {
        $this->ensureEnabled($request);
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $this->casualPay->ensureDefaultLevels($organizationId);

        $levels = ServiceLaborerLevel::query()
            ->where('organization_id', $organizationId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (ServiceLaborerLevel $level): array => $this->present($level))
            ->values();

        return response()->json(['data' => $levels]);
    }

    public function store(Request $request)
    {
        $this->ensureEnabled($request);
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $this->casualPay->ensureDefaultLevels($organizationId);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $name = trim($data['name']);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['Enter the casual level name.']]);
        }
        $duplicate = ServiceLaborerLevel::query()
            ->where('organization_id', $organizationId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['name' => ['That casual level already exists.']]);
        }

        $level = ServiceLaborerLevel::query()->create([
            'organization_id' => $organizationId,
            'name' => $name,
            'sort_order' => (int) ($data['sort_order'] ?? 10),
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
        ]);

        return response()->json(['data' => $this->present($level)], 201);
    }

    public function update(Request $request, int $levelId)
    {
        $this->ensureEnabled($request);
        $organizationId = (int) $this->access->organizationId($request->user(), $request);
        $level = ServiceLaborerLevel::query()
            ->where('organization_id', $organizationId)
            ->whereKey($levelId)
            ->firstOrFail();
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:80'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('name', $data)) {
            $name = trim($data['name']);
            if ($name === '') {
                throw ValidationException::withMessages(['name' => ['Enter the casual level name.']]);
            }
            $duplicate = ServiceLaborerLevel::query()
                ->where('organization_id', $organizationId)
                ->whereKeyNot($level->id)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['name' => ['That casual level already exists.']]);
            }
            $level->name = $name;
        }
        if (array_key_exists('sort_order', $data)) {
            $level->sort_order = (int) $data['sort_order'];
        }
        if (array_key_exists('is_active', $data)) {
            $level->is_active = (bool) $data['is_active'];
        }
        $level->save();

        return response()->json(['data' => $this->present($level->refresh())]);
    }

    private function ensureEnabled(Request $request): void
    {
        abort_unless(
            $this->erp->gateForUser($request->user())->serviceSalesEnabled(),
            403,
            'Services and Labour is not enabled for this organization.',
        );
    }

    /** @return array<string, mixed> */
    private function present(ServiceLaborerLevel $level): array
    {
        return [
            'id' => (int) $level->id,
            'name' => (string) $level->name,
            'sort_order' => (int) $level->sort_order,
            'is_active' => (bool) $level->is_active,
        ];
    }
}
