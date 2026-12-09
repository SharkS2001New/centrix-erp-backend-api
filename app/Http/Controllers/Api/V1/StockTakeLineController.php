<?php
namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ScopesViaParentOrganization;
use App\Models\StockTakeLine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StockTakeLineController extends BaseResourceController
{
    use ScopesViaParentOrganization;

    protected function modelClass(): string
    {
        return StockTakeLine::class;
    }

    protected function parentOrganizationScope(): array
    {
        return ['relation' => 'session', 'column' => 'organization_id'];
    }

    public function index(Request $request)
    {
        $query = $this->baseQuery($request)
            ->leftJoin('stock_take_sessions as sts', 'sts.id', '=', 'stock_take_lines.session_id')
            ->leftJoin('branches as b', 'b.id', '=', 'sts.branch_id')
            ->leftJoin('products as p', function ($join) {
                $join->on('p.product_code', '=', 'stock_take_lines.product_code')
                    ->on('p.organization_id', '=', 'b.organization_id')
                    ->whereNull('p.deleted_at');
            })
            ->leftJoin('uoms as u', 'u.id', '=', 'p.unit_id')
            ->leftJoin('current_stock as cs', function ($join) {
                $join->on('cs.product_code', '=', 'stock_take_lines.product_code')
                    ->on('cs.branch_id', '=', 'sts.branch_id');
            })
            ->select([
                'stock_take_lines.*',
                'b.organization_id as stock_take_organization_id',
                'p.product_name',
                'p.style_code',
                'p.size_label',
                'p.unit_id',
                'p.subcategory_id',
                'p.sell_by_amount',
                'p.track_imei',
                'u.full_name as uom_name',
                'u.conversion_factor',
                'u.small_packaging_label',
                'u.middle_packaging_label',
                'u.middle_factor',
                'u.uses_small_packaging',
                'u.uom_type',
            ])
            ->selectRaw(
                'CASE WHEN stock_take_lines.stock_location = \'store\' '
                .'THEN COALESCE(cs.store_quantity, 0) ELSE COALESCE(cs.shop_quantity, 0) END as live_quantity'
            );

        foreach ((array) $request->input('filter', []) as $col => $val) {
            if ($col === 'subcategory_id' || $col === 'category_id') {
                continue;
            }
            if (in_array($col, $this->filterableColumns(), true)) {
                $query->where('stock_take_lines.'.$col, $val);
            }
        }

        $subcategoryId = (int) ($request->input('filter.subcategory_id') ?: $request->input('subcategory_id') ?: 0);
        if ($subcategoryId > 0) {
            $query->where('p.subcategory_id', $subcategoryId);
        }

        $categoryId = (int) ($request->input('filter.category_id') ?: $request->input('category_id') ?: 0);
        if ($categoryId > 0) {
            $query->whereIn('p.subcategory_id', function ($sub) use ($categoryId) {
                $sub->select('id')
                    ->from('sub_categories')
                    ->where('category_id', $categoryId);
            });
        }

        if ($q = $request->input('q')) {
            $query->where(function ($inner) use ($q) {
                $inner->where('stock_take_lines.product_code', 'like', "%{$q}%")
                    ->orWhere('p.product_name', 'like', "%{$q}%");
            });
        }

        $perPage = min((int) $request->input('per_page', 25), 200);
        $this->applyListOrdering($request, $query, 'p.product_name', 'asc');
        $query->orderBy('stock_take_lines.stock_location');

        $paginator = $query->paginate($perPage);
        $lines = collect($paginator->items());
        $countedUnitIds = $lines
            ->flatMap(fn ($line) => (array) ($line->counted_serial_unit_ids ?? []))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();
        $organizationIds = $lines
            ->pluck('stock_take_organization_id')
            ->filter()
            ->unique()
            ->values();
        $primaryImeis = $countedUnitIds->isEmpty()
            ? collect()
            : DB::table('serialized_inventory_identifiers')
                ->whereIn('organization_id', $organizationIds)
                ->whereIn('unit_id', $countedUnitIds)
                ->where('slot', 1)
                ->pluck('imei', 'unit_id');

        foreach ($lines as $line) {
            $line->counted_serial_imeis = collect((array) ($line->counted_serial_unit_ids ?? []))
                ->map(fn ($id) => $primaryImeis->get((int) $id))
                ->filter()
                ->values();
        }

        return response()->json($paginator);
    }
}
