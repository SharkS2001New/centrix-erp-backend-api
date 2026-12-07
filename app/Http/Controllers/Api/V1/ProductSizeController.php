<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductSize;
use App\Services\Catalog\ProductStyleCatalogueService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductSizeController extends BaseResourceController
{
    public function __construct(
        protected ProductStyleCatalogueService $styles,
    ) {}

    protected function modelClass(): string
    {
        return ProductSize::class;
    }

    /** @return list<string> */
    protected function searchColumns(): array
    {
        return ['size_label'];
    }

    protected function defaultListOrderColumn(): ?string
    {
        return 'sort_order';
    }

    protected function defaultListOrderDirection(): string
    {
        return 'asc';
    }

    protected function applyListOrdering(
        Request $request,
        $query,
        ?string $defaultColumn = null,
        string $defaultDirection = 'desc',
    ): void {
        $sort = (string) $request->input('sort', '');
        if ($sort === '') {
            $query->orderBy('sort_order', 'asc')->orderBy('size_label', 'asc');
            $this->applyStableListTiebreaker($query, 'size_label');

            return;
        }

        parent::applyListOrdering($request, $query, $defaultColumn, $defaultDirection);
    }

    public function index(Request $request)
    {
        $this->seedDefaultsIfNeeded($request);

        return parent::index($request);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $orgId = $user ? (int) ($this->access()->organizationId($user, $request) ?? 0) : 0;
        abort_unless($orgId > 0, 403);

        $data = $request->validate([
            'size_label' => [
                'required',
                'string',
                'max:40',
                Rule::unique('product_sizes', 'size_label')
                    ->where(fn ($q) => $q->where('organization_id', $orgId))
                    ->withoutTrashed(),
            ],
            'sort_order' => ['nullable', 'integer'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $label = trim((string) $data['size_label']);
        $model = ProductSize::query()->create([
            'organization_id' => $orgId,
            'size_label' => $label,
            'sort_order' => (int) ($data['sort_order'] ?? $this->nextSortOrder($orgId)),
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'created_by' => $user?->id,
        ]);

        if ($user && $this->auditable()) {
            $this->auditLogger()->logModel($user, 'create', $model, request: $request);
        }

        return response()->json($model, 201);
    }

    public function update(Request $request, string $id)
    {
        $model = $this->findScopedModel($request, $id);
        $orgId = (int) $model->organization_id;

        $data = $request->validate([
            'size_label' => [
                'sometimes',
                'required',
                'string',
                'max:40',
                Rule::unique('product_sizes', 'size_label')
                    ->where(fn ($q) => $q->where('organization_id', $orgId))
                    ->ignore($model->id)
                    ->withoutTrashed(),
            ],
            'sort_order' => ['nullable', 'integer'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $oldValues = $model->getAttributes();
        if (array_key_exists('size_label', $data)) {
            $model->size_label = trim((string) $data['size_label']);
        }
        if (array_key_exists('sort_order', $data) && $data['sort_order'] !== null) {
            $model->sort_order = (int) $data['sort_order'];
        }
        if (array_key_exists('is_active', $data)) {
            $model->is_active = (bool) $data['is_active'];
        }
        $model->save();
        $model->refresh();

        if ($request->user() && $this->auditable()) {
            $this->auditLogger()->logModel(
                $request->user(),
                'update',
                $model,
                $oldValues,
                $model->getAttributes(),
                $request,
            );
        }

        return response()->json($model);
    }

    public function destroy(Request $request, string $id)
    {
        $model = $this->findScopedModel($request, $id);

        $productCount = Product::query()
            ->where('organization_id', $model->organization_id)
            ->where('size_label', $model->size_label)
            ->count();

        if ($productCount > 0) {
            throw ValidationException::withMessages([
                'size_label' => [
                    "Cannot delete \"{$model->size_label}\" — it is used by {$productCount} product(s). "
                    .'Reassign or remove those products first.',
                ],
            ]);
        }

        return parent::destroy($request, $id);
    }

    protected function seedDefaultsIfNeeded(Request $request): void
    {
        $user = $request->user();
        if (! $user) {
            return;
        }

        $orgId = (int) ($this->access()->organizationId($user, $request) ?? 0);
        if ($orgId <= 0) {
            return;
        }

        $org = Organization::query()->find($orgId);
        if ($org) {
            $this->styles->ensureDefaultSizes($org);
        }
    }

    protected function nextSortOrder(int $organizationId): int
    {
        $max = (int) ProductSize::query()
            ->where('organization_id', $organizationId)
            ->max('sort_order');

        return $max + 10;
    }
}
