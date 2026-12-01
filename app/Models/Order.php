<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'invoice_number', 'customer_id', 'affiliate_id', 'product_id', 'referral_link_id',
    'click_event_id', 'amount', 'payment_method', 'payment_account_id', 'payment_proof',
    'status', 'verified_by', 'verified_at', 'paid_at', 'cancelled_at', 'rejection_note',
])]
class Order extends Model
{
    protected static function booted(): void
    {
        // affiliate_id diturunkan dari tautan referral agar order tetap bisa ditelusuri ke afiliator asalnya.
        // Catatan: seeder memakai WithoutModelEvents, jadi di sana affiliate_id diisi eksplisit.
        static::saving(function (Order $order): void {
            if ($order->isDirty('referral_link_id') || ($order->referral_link_id && $order->affiliate_id === null)) {
                $order->affiliate_id = $order->referral_link_id
                    ? ReferralLink::whereKey($order->referral_link_id)->value('affiliate_id')
                    : null;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'payment_method' => PaymentMethod::class,
            'status' => OrderStatus::class,
            'verified_at' => 'datetime',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function isPaid(): bool
    {
        return $this->status === OrderStatus::Paid;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'affiliate_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function referralLink(): BelongsTo
    {
        return $this->belongsTo(ReferralLink::class);
    }

    public function clickEvent(): BelongsTo
    {
        return $this->belongsTo(ReferralClick::class, 'click_event_id');
    }

    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(PaymentAccount::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function commission(): HasOne
    {
        return $this->hasOne(Commission::class);
    }

    public function statusLogs(): HasMany
    {
        return $this->hasMany(OrderStatusLog::class)->latest('id');
    }
}
