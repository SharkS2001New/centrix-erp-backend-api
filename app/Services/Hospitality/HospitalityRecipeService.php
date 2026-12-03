<?php

namespace App\Services\Hospitality;

use App\Models\HospitalityRecipe;
use App\Models\HospitalityRecipeIngredient;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use App\Services\Auth\UserAccessService;
use App\Services\Catalog\ProductCatalogScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HospitalityRecipeService
{
    /**
     * @return list<array<string, mixed>>
     */
    public function list(Organization $org, ?User $user = null, ?Request $request = null): array
    {
        $recipes = $this->visibleRecipeQuery($org, $user, $request)
            ->with('ingredients')
            ->orderBy('menu_product_code')
            ->get();

        $codes = $recipes->pluck('menu_product_code')
            ->merge($recipes->flatMap(fn (HospitalityRecipe $r) => $r->ingredients->pluck('ingredient_product_code')))
            ->unique()
            ->filter()
            ->values()
            ->all();

        $names = $this->visibleProducts($org, $user, $request)
            ->whereIn('product_code', $codes)
            ->pluck('product_name', 'product_code');

        return $recipes->map(fn (HospitalityRecipe $recipe) => $this->toArray($recipe, $names))->all();
    }

    public function find(
        Organization $org,
        int $recipeId,
        ?User $user = null,
        ?Request $request = null,
    ): HospitalityRecipe
    {
        return $this->visibleRecipeQuery($org, $user, $request)
            ->with('ingredients')
            ->where('id', $recipeId)
            ->firstOrFail();
    }

    /**
     * @param  array{
     *   menu_product_code: string,
     *   deduct_mode?: string,
     *   is_active?: bool,
     *   notes?: ?string,
     *   ingredients?: list<array{ingredient_product_code: string, quantity: float|int|string, waste_percent?: float|int|string}>
     * }  $data
     */
    public function upsert(
        Organization $org,
        array $data,
        ?int $recipeId = null,
        ?User $user = null,
        ?Request $request = null,
    ): HospitalityRecipe
    {
        $menuCode = trim((string) ($data['menu_product_code'] ?? ''));
        if ($menuCode === '') {
            throw ValidationException::withMessages(['menu_product_code' => ['Select a menu item product.']]);
        }

        $menu = $this->visibleProducts($org, $user, $request)
            ->where('product_code', $menuCode)
            ->first();
        if (! $menu) {
            throw ValidationException::withMessages([
                'menu_product_code' => ['Menu product is not available in your organization or branch.'],
            ]);
        }
        $this->assertBranchOwnership(
            $menu->branch_id,
            $user,
            'menu_product_code',
            'Branch users can only manage recipes for products assigned to their branch.',
        );

        $mode = strtolower(trim((string) ($data['deduct_mode'] ?? 'recipe')));
        if (! in_array($mode, ['recipe', 'direct', 'none'], true)) {
            throw ValidationException::withMessages(['deduct_mode' => ['Use recipe, direct, or none.']]);
        }

        $ingredients = is_array($data['ingredients'] ?? null) ? $data['ingredients'] : [];
        if ($mode === 'recipe' && count($ingredients) < 1) {
            throw ValidationException::withMessages([
                'ingredients' => ['Add at least one ingredient for recipe mode (e.g. unga in kg).'],
            ]);
        }

        return DB::transaction(function () use (
            $org,
            $data,
            $recipeId,
            $menuCode,
            $mode,
            $ingredients,
            $menu,
            $user,
            $request,
        ) {
            if ($recipeId) {
                $recipe = $this->find($org, $recipeId, $user, $request);
                $this->assertBranchOwnership(
                    $recipe->branch_id,
                    $user,
                    'menu_product_code',
                    'Branch users cannot modify organization-wide recipes.',
                );
                if ($recipe->menu_product_code !== $menuCode) {
                    if (
                        $user
                        && ! app(UserAccessService::class)->isOrgWide($user)
                        && $recipe->branch_id !== null
                        && (int) $recipe->branch_id !== (int) ($menu->branch_id ?? 0)
                    ) {
                        throw ValidationException::withMessages([
                            'menu_product_code' => ['A branch recipe cannot be moved outside its assigned branch.'],
                        ]);
                    }
                    $exists = HospitalityRecipe::query()
                        ->where('organization_id', $org->id)
                        ->where('menu_product_code', $menuCode)
                        ->where('id', '!=', $recipe->id)
                        ->exists();
                    if ($exists) {
                        throw ValidationException::withMessages([
                            'menu_product_code' => ['A recipe already exists for this menu item.'],
                        ]);
                    }
                }
            } else {
                $recipe = $this->visibleRecipeQuery($org, $user, $request)
                    ->where('organization_id', $org->id)
                    ->where('menu_product_code', $menuCode)
                    ->first();
                if (! $recipe) {
                    $recipe = new HospitalityRecipe([
                        'organization_id' => $org->id,
                        'branch_id' => $menu->branch_id,
                        'menu_product_code' => $menuCode,
                    ]);
                }
            }

            $this->assertBranchOwnership(
                $recipe->branch_id,
                $user,
                'menu_product_code',
                'Branch users cannot modify organization-wide recipes.',
            );
            $recipe->fill([
                'menu_product_code' => $menuCode,
                'branch_id' => $menu->branch_id,
                'deduct_mode' => $mode,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                'notes' => isset($data['notes']) ? (trim((string) $data['notes']) ?: null) : $recipe->notes,
            ]);
            $recipe->save();

            HospitalityRecipeIngredient::query()->where('recipe_id', $recipe->id)->delete();

            if ($mode === 'recipe') {
                $sort = 0;
                foreach ($ingredients as $row) {
                    $ingCode = trim((string) ($row['ingredient_product_code'] ?? ''));
                    $qty = round((float) ($row['quantity'] ?? 0), 4);
                    if ($ingCode === '' || $qty <= 0) {
                        continue;
                    }
                    if ($ingCode === $menuCode) {
                        throw ValidationException::withMessages([
                            'ingredients' => ['An ingredient cannot be the same as the menu item.'],
                        ]);
                    }
                    $ing = $this->visibleProducts($org, $user, $request)
                        ->where('product_code', $ingCode)
                        ->first();
                    if (! $ing) {
                        throw ValidationException::withMessages([
                            'ingredients' => ["Ingredient product is not available in your organization or branch: {$ingCode}"],
                        ]);
                    }
                    $this->assertIngredientBranchCompatible($ing, $recipe->branch_id);

                    HospitalityRecipeIngredient::create([
                        'recipe_id' => $recipe->id,
                        'organization_id' => $org->id,
                        'ingredient_product_code' => $ingCode,
                        'quantity' => $qty,
                        'waste_percent' => max(0, min(100, (float) ($row['waste_percent'] ?? 0))),
                        'sort_order' => $sort++,
                    ]);
                }
                if ($recipe->ingredients()->count() < 1) {
                    throw ValidationException::withMessages([
                        'ingredients' => ['Add at least one valid ingredient quantity.'],
                    ]);
                }
            }

            return $recipe->fresh('ingredients');
        });
    }

    public function delete(
        Organization $org,
        int $recipeId,
        ?User $user = null,
        ?Request $request = null,
    ): void
    {
        $recipe = $this->find($org, $recipeId, $user, $request);
        $this->assertBranchOwnership(
            $recipe->branch_id,
            $user,
            'recipe',
            'Branch users cannot delete organization-wide recipes.',
        );
        $recipe->delete();
    }

    private function visibleRecipeQuery(
        Organization $org,
        ?User $user,
        ?Request $request,
    ): Builder {
        $query = HospitalityRecipe::query()
            ->where('organization_id', $org->id)
            ->whereIn(
                'menu_product_code',
                $this->visibleProducts($org, $user, $request)->select('product_code'),
            )
            ->whereDoesntHave('ingredients', function (Builder $ingredients) use ($org, $user, $request): void {
                $ingredients->whereNotIn(
                    'ingredient_product_code',
                    $this->visibleProducts($org, $user, $request)->select('product_code'),
                );
            });

        if (! $user) {
            return $query->whereNull('branch_id');
        }

        $access = app(UserAccessService::class);
        if ($access->isOrgWide($user)) {
            return $query;
        }

        $branchId = $access->branchId($user);
        if ($branchId === null) {
            return $query->whereRaw('0 = 1');
        }

        return $query->where(function (Builder $scope) use ($branchId): void {
            $scope->whereNull('branch_id')->orWhere('branch_id', $branchId);
        });
    }

    private function visibleProducts(
        Organization $org,
        ?User $user,
        ?Request $request,
    ): Builder {
        $query = Product::query()
            ->where('organization_id', $org->id)
            ->whereNull('deleted_at');

        if (! $user) {
            return $query->whereNull('branch_id');
        }

        $access = app(UserAccessService::class);
        if (! $access->isOrgWide($user) && $access->branchId($user) === null) {
            return $query->whereRaw('0 = 1');
        }

        return app(ProductCatalogScopeService::class)->scopeForUser($query, $user, $request);
    }

    private function assertIngredientBranchCompatible(Product $ingredient, ?int $recipeBranchId): void
    {
        if (
            $ingredient->branch_id !== null
            && ($recipeBranchId === null || (int) $ingredient->branch_id !== $recipeBranchId)
        ) {
            throw ValidationException::withMessages([
                'ingredients' => ['Ingredients must be shared or assigned to the menu item branch.'],
            ]);
        }
    }

    private function assertBranchOwnership(
        ?int $resourceBranchId,
        ?User $user,
        string $field,
        string $message,
    ): void {
        if (! $user) {
            return;
        }

        $access = app(UserAccessService::class);
        if ($access->isOrgWide($user)) {
            return;
        }

        $branchId = $access->branchId($user);
        if (
            $branchId === null
            || $resourceBranchId === null
            || (int) $resourceBranchId !== $branchId
        ) {
            throw ValidationException::withMessages([$field => [$message]]);
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<string, string>|array<string, string>  $names
     * @return array<string, mixed>
     */
    public function toArray(HospitalityRecipe $recipe, $names = []): array
    {
        $names = collect($names);

        return [
            'id' => $recipe->id,
            'menu_product_code' => $recipe->menu_product_code,
            'menu_product_name' => $names->get($recipe->menu_product_code)
                ?? $recipe->menuProduct?->product_name
                ?? $recipe->menu_product_code,
            'deduct_mode' => $recipe->deduct_mode,
            'is_active' => (bool) $recipe->is_active,
            'notes' => $recipe->notes,
            'ingredients' => $recipe->ingredients->map(fn (HospitalityRecipeIngredient $ing) => [
                'id' => $ing->id,
                'ingredient_product_code' => $ing->ingredient_product_code,
                'ingredient_product_name' => $names->get($ing->ingredient_product_code)
                    ?? $ing->ingredientProduct?->product_name
                    ?? $ing->ingredient_product_code,
                'quantity' => (float) $ing->quantity,
                'waste_percent' => (float) $ing->waste_percent,
                'effective_quantity' => $ing->effectiveQuantity(),
                'sort_order' => (int) $ing->sort_order,
            ])->values()->all(),
        ];
    }
}
