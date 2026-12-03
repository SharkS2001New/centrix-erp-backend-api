<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Organization;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Hospitality\HospitalityRecipeService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\RefreshesErpDatabase;
use Tests\TestCase;

class HospitalityRecipeTenantIsolationTest extends TestCase
{
    use RefreshesErpDatabase;

    public function test_recipes_and_ingredients_are_scoped_to_their_branch(): void
    {
        $admin = User::query()->where('username', 'admin')->firstOrFail();
        $organization = Organization::query()->findOrFail($admin->organization_id);
        $branchA = Branch::query()->findOrFail($admin->branch_id);
        $branchB = Branch::query()->create([
            'organization_id' => $organization->id,
            'branch_code' => 'RECIPE-'.substr(uniqid(), -6),
            'branch_name' => 'Recipe Other Branch',
            'branch_type' => 'retail',
            'is_active' => true,
        ]);
        $userA = $admin->forceFill([
            'is_admin' => false,
            'access_scope' => 'branch',
            'branch_id' => $branchA->id,
        ]);
        $userA->save();
        $userB = User::query()->create([
            'organization_id' => $organization->id,
            'branch_id' => $branchB->id,
            'role_id' => Role::query()->firstOrFail()->id,
            'username' => 'recipe_branch_'.uniqid(),
            'password' => bcrypt('password'),
            'full_name' => 'Recipe Branch User',
            'is_active' => true,
            'is_admin' => false,
            'access_scope' => 'branch',
        ]);
        $menu = $this->product($organization, $branchA, 'Branch A menu');
        $ingredient = $this->product($organization, $branchA, 'Branch A ingredient');
        $foreignIngredient = $this->product($organization, $branchB, 'Branch B ingredient');
        $request = Request::create('/api/v1/hospitality/recipes', 'POST');
        $service = app(HospitalityRecipeService::class);

        $recipe = $service->upsert($organization, [
            'menu_product_code' => $menu->product_code,
            'ingredients' => [
                ['ingredient_product_code' => $ingredient->product_code, 'quantity' => 1],
            ],
        ], user: $userA, request: $request);

        $this->assertSame((int) $branchA->id, (int) $recipe->branch_id);
        $this->assertSame('Branch A menu', $recipe->menuProduct()->first()?->product_name);
        $this->assertSame(
            'Branch A ingredient',
            $recipe->ingredients()->first()?->ingredientProduct()->first()?->product_name,
        );
        $this->assertCount(1, $service->list($organization, $userA, $request));
        $this->assertCount(0, $service->list($organization, $userB, $request));

        try {
            $service->upsert($organization, [
                'menu_product_code' => $menu->product_code,
                'ingredients' => [
                    ['ingredient_product_code' => $foreignIngredient->product_code, 'quantity' => 1],
                ],
            ], user: $userA, request: $request);
            $this->fail('A branch recipe accepted an ingredient from another branch.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('ingredients', $exception->errors());
        }
    }

    public function test_branch_user_cannot_modify_or_delete_an_organization_wide_recipe(): void
    {
        $admin = User::query()->where('username', 'admin')->firstOrFail();
        $organization = Organization::query()->findOrFail($admin->organization_id);
        $branch = Branch::query()->findOrFail($admin->branch_id);
        $branchUser = User::query()->create([
            'organization_id' => $organization->id,
            'branch_id' => $branch->id,
            'role_id' => Role::query()->firstOrFail()->id,
            'username' => 'recipe_branch_shared_'.uniqid(),
            'password' => bcrypt('password'),
            'full_name' => 'Recipe Branch User',
            'is_active' => true,
            'is_admin' => false,
            'access_scope' => 'branch',
        ]);
        $menu = $this->product($organization, null, 'Shared menu');
        $ingredient = $this->product($organization, null, 'Shared ingredient');
        $request = Request::create('/api/v1/hospitality/recipes', 'POST');
        $service = app(HospitalityRecipeService::class);
        $recipe = $service->upsert($organization, [
            'menu_product_code' => $menu->product_code,
            'ingredients' => [
                ['ingredient_product_code' => $ingredient->product_code, 'quantity' => 1],
            ],
        ], user: $admin, request: $request);

        try {
            $service->upsert($organization, [
                'menu_product_code' => $menu->product_code,
                'ingredients' => [
                    ['ingredient_product_code' => $ingredient->product_code, 'quantity' => 2],
                ],
            ], user: $branchUser, request: $request);
            $this->fail('A branch user modified an organization-wide recipe.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('menu_product_code', $exception->errors());
        }

        try {
            $service->delete($organization, (int) $recipe->id, $branchUser, $request);
            $this->fail('A branch user deleted an organization-wide recipe.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('recipe', $exception->errors());
        }

        $this->assertDatabaseHas('hospitality_recipes', [
            'id' => $recipe->id,
            'branch_id' => null,
        ]);
        $this->assertDatabaseHas('hospitality_recipe_ingredients', [
            'recipe_id' => $recipe->id,
            'quantity' => 1,
        ]);
    }

    private function product(Organization $organization, ?Branch $branch, string $name): Product
    {
        return Product::query()->create([
            'product_code' => 'RECIPE-'.uniqid(),
            'product_name' => $name,
            'subcategory_id' => 1,
            'unit_id' => 1,
            'unit_price' => 10,
            'discount_percentage' => 0,
            'vat_id' => 1,
            'organization_id' => $organization->id,
            'branch_id' => $branch?->id,
        ]);
    }
}
