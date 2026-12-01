<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'referral_link_id', 'affiliate_id', 'product_id', 'visitor_id',
    'ip_address', 'ip_hash', 'user_agent', 'referrer', 'channel',
    'clicked_at', 'occurred_at',
])]
class ReferralClick extends Model
{
    public $timestamps = false;

    protected static function booted(): void
    {
        static::creating(function (ReferralClick $click): void {
            $now = now();
            $click->occurred_at ??= $click->clicked_at ?? $now;
            $click->clicked_at ??= $click->occurred_at;

            if ($click->referral_link_id && ($click->affiliate_id === null || $click->product_id === null)) {
                $link = ReferralLink::query()
                    ->select(['id', 'affiliate_id', 'product_id'])
                    ->find($click->referral_link_id);

                if ($link) {
                    $click->affiliate_id ??= $link->affiliate_id;
                    $click->product_id ??= $link->product_id;
                }
            }
        });
    }

    protected function casts(): array
    {
        return [
            'clicked_at' => 'datetime',
            'occurred_at' => 'datetime',
        ];
    }

    public function referralLink(): BelongsTo
    {
        return $this->belongsTo(ReferralLink::class);
    }

    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'affiliate_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
