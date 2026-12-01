<?php

namespace App\Models;

use App\Enums\CommissionStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['order_id', 'affiliate_id', 'rate', 'amount', 'status', 'calculated_at'])]
class Commission extends Model
{
    /**
     * round(amount x rate / 100) dalam Rupiah utuh, dibulatkan setengah ke atas.
     * Rate (maks. 2 desimal) diubah ke basis poin supaya perhitungan uang tidak memakai float.
     */
    public static function calculateAmount(int $amount, string|int|float $rate): int
    {
        $basisPoints = (int) round((float) $rate * 100);

        return intdiv($amount * $basisPoints + 5000, 10000);
    }

    protected function casts(): array
    {
        return [
            'rate' => 'decimal:2',
            'amount' => 'integer',
            'status' => CommissionStatus::class,
            'calculated_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'affiliate_id');
    }
}
