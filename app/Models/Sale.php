<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganizationCustomer;
use App\Services\Sales\CentrixSalesScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Sale extends Model
{
    use BelongsToOrganizationCustomer;
    use HasFactory;

    protected $table = 'sales';

    const UPDATED_AT = null;

    public function items()
    {
        return $this->hasMany(SaleItem::class, 'sale_id');
    }

    public function payments()
    {
        return $this->hasMany(SalePayment::class, 'sale_id');
    }

    public function kraResponse(): HasOne
    {
        // Multiple kra_responses rows can exist per sale (soft-fail then success,
        // credit notes, retries). Prefer the newest successful fiscal row so thermal
        // print can read invoice + eTIMS link (link may live on the column or in
        // response_payload — do not require signature_link here or checkout/reprint
        // silently drop the row and print without QR).
        return $this->hasOne(KraResponse::class, 'sale_id')->ofMany(
            ['id' => 'max'],
            function ($query) {
                $query->whereRaw("LOWER(COALESCE(status, '')) = 'success'");
            },
        );
    }

    /** All fiscal rows for a sale (admin / retry UI). */
    public function kraResponses()
    {
        return $this->hasMany(KraResponse::class, 'sale_id');
    }

    public function cashier()
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function dispatchTrips()
    {
        return $this->belongsToMany(DispatchTrip::class, 'dispatch_trip_sales', 'sale_id', 'trip_id')
            ->withPivot('stop_seq')
            ->orderBy('dispatch_trip_sales.stop_seq');
    }

    public function organization()
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    protected $fillable = [
        'order_num', 'pos_order_num', 'pos_order_date', 'branch_id', 'organization_id', 'channel', 'order_source', 'till_id',
        'float_session_id', 'cashier_id', 'customer_num', 'customer_name_override',
        'route_id', 'required_date', 'delivery_date', 'status', 'total_vat', 'order_total', 'order_discount',
        'voucher_payment_amount', 'points_payment_amount', 'loyalty_card_id',
        'cash', 'mpesa_amount', 'equity_amount', 'kcb_amount', 'order_change',
        'payment_status', 'amount_paid', 'fulfillment_meta',
        'payment_method_code', 'is_credit_sale', 'stock_balanced', 'receipt_printed',
        'comments', 'archived', 'deleted_by', 'deleted_at', 'completed_at',
        'cancelled_at', 'cancelled_by', 'expired_at', 'expired_by',
    ];

    protected $casts = [
        'fulfillment_meta' => 'array',
        'amount_paid' => 'decimal:2',
        'required_date' => 'date',
        'pos_order_date' => 'date',
        'delivery_date' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'expired_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    /** @return 'online'|'offline'|null */
    public function mobileOrderConnectivity(): ?string
    {
        if ($this->channel !== 'mobile') {
            return null;
        }

        $offline = data_get($this->fulfillment_meta, 'location_check.offline_order');
        if ($offline === null) {
            return null;
        }

        return filter_var($offline, FILTER_VALIDATE_BOOLEAN) ? 'offline' : 'online';
    }

    public function isOfflineMobileOrder(): bool
    {
        return $this->mobileOrderConnectivity() === 'offline';
    }

    /**
     * Display name for this order. Registered customers use the org-scoped
     * customer relation (customer_num is only unique within an organization).
     * Walk-in / free-text names use customer_name_override.
     */
    public function customerDisplayName(): string
    {
        if ($this->customer_num) {
            if ($this->relationLoaded('customer')) {
                $related = trim((string) ($this->customer?->customer_name ?? ''));
                if ($related !== '') {
                    return $related;
                }
            } else {
                $related = trim((string) ($this->customer()?->first()?->customer_name ?? ''));
                if ($related !== '') {
                    return $related;
                }
            }
        }

        $override = trim((string) ($this->customer_name_override ?? ''));
        if ($override !== '') {
            return $override;
        }

        if ($this->customer_num) {
            return 'Customer #'.$this->customer_num;
        }

        return 'Walk-in';
    }

    public function customerDisplayPhone(): string
    {
        $meta = is_array($this->fulfillment_meta) ? $this->fulfillment_meta : [];
        $override = trim((string) ($meta['customer_phone_override'] ?? ''));
        if ($override !== '') {
            return $override;
        }

        if ($this->relationLoaded('customer')) {
            $related = trim((string) ($this->customer?->phone_number ?? ''));
            if ($related !== '') {
                return $related;
            }
        }

        return trim((string) ($this->customer()?->first()?->phone_number ?? ''));
    }

    public function scopeCentrixMetrics($query)
    {
        return CentrixSalesScope::excludeLegacyMaterialized($query);
    }

    public function scopeLegacyMaterialized($query)
    {
        // Column added in 2026_06_19_000001; composite index
        // idx_sales_legacy_pipeline added in 2026_11_07_000006 (split from the
        // column migration because the index references effective_sale_date,
        // which was added later). The VIRTUAL INVISIBLE `legacy_materialized`
        // column encodes the same truthiness as
        // CentrixSalesScope::isLegacyImportFlag(), so this query is the exact
        // inverse of excludeLegacyMaterialized.
        return $query->where('legacy_materialized', 1);
    }
}
