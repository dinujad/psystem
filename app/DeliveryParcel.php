<?php

namespace App;

use App\Services\DeliverySettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class DeliveryParcel extends Model
{
    protected $guarded = ['id'];

    public const COURIER_NAME = 'Fardar Express Domestic';

    protected $casts = [
        'amount' => 'float',
        'exchange' => 'integer',
        'api_status_code' => 'integer',
        'api_response' => 'array',
        'status_history' => 'array',
        'last_update_time' => 'datetime',
    ];

    protected static function booted()
    {
        static::saving(function (DeliveryParcel $parcel) {
            $parcel->state = static::stateOf($parcel->current_status);
        });

        static::creating(function (DeliveryParcel $parcel) {
            if (! static::hasTrackingTokenColumn()) {
                return;
            }
            if (empty($parcel->tracking_token)) {
                $parcel->tracking_token = Str::random(40);
            }
        });
    }

    public static function hasTrackingTokenColumn(): bool
    {
        static $cache = null;
        if ($cache === null) {
            try {
                $cache = Schema::hasColumn((new static)->getTable(), 'tracking_token');
            } catch (\Throwable $e) {
                $cache = false;
            }
        }

        return $cache;
    }

    public static function hasStatusHistoryColumn(): bool
    {
        static $cache = null;
        if ($cache === null) {
            try {
                $cache = Schema::hasColumn((new static)->getTable(), 'status_history');
            } catch (\Throwable $e) {
                $cache = false;
            }
        }

        return $cache;
    }

    public function business()
    {
        return $this->belongsTo(Business::class);
    }

    public function transaction()
    {
        return $this->belongsTo(Transaction::class);
    }

    public function productionJob()
    {
        return $this->belongsTo(ProductionJob::class, 'production_job_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isSynced(): bool
    {
        return ! empty($this->waybill_no) && (int) $this->api_status_code === 200;
    }

    public function trackingUrl(): string
    {
        $base = rtrim((string) (config('services.tracking.portal_url') ?: config('app.url')), '/');

        if (static::hasTrackingTokenColumn()) {
            if (empty($this->tracking_token)) {
                $this->tracking_token = Str::random(40);
                if ($this->exists) {
                    try {
                        $this->save();
                    } catch (\Throwable $e) {
                        // still return a portal link; lookup by waybill as fallback below if needed
                    }
                }
            }

            if (! empty($this->tracking_token)) {
                return $base.'/tracking-portal/'.$this->tracking_token;
            }
        }

        if (! empty($this->waybill_no)) {
            return $base.'/tracking-portal?waybill='.rawurlencode((string) $this->waybill_no);
        }

        return $base.'/tracking-portal';
    }

    public function pushStatusHistory(string $status, $at = null): void
    {
        if (! static::hasStatusHistoryColumn()) {
            return;
        }

        $history = is_array($this->status_history) ? $this->status_history : [];
        $atStr = $at
            ? (is_string($at) ? $at : $at->format('Y-m-d H:i:s'))
            : now()->format('Y-m-d H:i:s');

        $last = end($history);
        if ($last && strcasecmp((string) ($last['status'] ?? ''), $status) === 0) {
            return;
        }

        $history[] = [
            'status' => $status,
            'at' => $atStr,
        ];
        $this->status_history = $history;
    }

    /**
     * Fardar sends free text. Sort it into pending, transit, delivered or failed.
     * "Out for delivery" is not delivered, and "undelivered" is a failure.
     */
    public static function stateOf(?string $status): string
    {
        $s = strtolower(trim((string) $status));

        if ($s === '' || $s === 'pending') {
            return 'pending';
        }
        if (preg_match('/undeliver|not (yet )?deliver|not sent|fail|cancel|return|reject|refus|removed|lost/', $s)) {
            return 'failed';
        }
        if (preg_match('/\bdelivered\b|complet/', $s) && ! preg_match('/to be delivered|partial/', $s)) {
            return 'delivered';
        }

        return 'transit';
    }

    public static function statusBadgeClass(?string $status): string
    {
        return static::stateOf($status);
    }

    /** Shipping status of the sale for this courier status. */
    public function shippingStatus(): string
    {
        if ($this->state === 'failed') {
            return preg_match('/cancel|return|reject|refus|removed|lost/i', (string) $this->current_status) ? 'cancelled' : 'shipped';
        }

        return $this->state === 'delivered' ? 'delivered' : 'shipped';
    }

    public function brandKey(): string
    {
        return DeliverySettings::brand($this->brand ?: optional($this->transaction)->document_brand);
    }

    /** Estimated Fardar bill for this parcel. Null for parcels sent before costs were recorded. */
    public function fardarCost(): ?float
    {
        return $this->courier_fee === null ? null : (float) $this->courier_fee + (float) $this->cod_commission;
    }
}
