<?php

namespace App\Services\Commission;

use App\Enums\CommissionStatus;
use App\Enums\WithdrawalStatus;
use App\Models\Commission;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * PIC: Muhammad Fadhil AL Fikry (feature/referral-tracking)
 *
 * Dipakai oleh:
 * - Verifikasi pembayaran admin (Hanif) -> createForOrder() setelah order jadi paid
 * - Dashboard afiliator (Gibran)        -> balanceFor()
 */
class CommissionService
{
    /**
     * Buat komisi untuk order berstatus paid (= success di PRD) yang punya afiliator.
     * Idempoten: satu order maksimal satu komisi (dijaga juga oleh unique commissions.order_id).
     * Return null jika order tidak memenuhi syarat.
     */
    public function createForOrder(Order $order): ?Commission
    {
        return DB::transaction(function () use ($order) {
            // Baca ulang agar status/relasi lama pada instance pemanggil tidak dipakai.
            $order = Order::whereKey($order->id)->lockForUpdate()->first();

            if (! $order || ! $order->isPaid() || ! $order->referral_link_id) {
                return null;
            }

            // Pemanggilan ulang mempertahankan nominal komisi yang sudah tercatat.
            if ($existing = $order->commission()->first()) {
                return $existing;
            }

            $order->load('product', 'referralLink.affiliate');
            $link = $order->referralLink;
            $affiliate = $link?->affiliate;

            // Afiliator diambil dari tautan; affiliate_id order (bila terisi) harus konsisten dengannya.
            // ID dibandingkan sebagai int karena driver database bisa mengembalikan string.
            if (! $affiliate || ! $affiliate->isAffiliate() || ! $affiliate->is_active
                || (int) $affiliate->id === (int) $order->customer_id
                || ($order->affiliate_id !== null && (int) $order->affiliate_id !== (int) $affiliate->id)
                || ($link->product_id !== null && (int) $link->product_id !== (int) $order->product_id)
                || ! $order->product) {
                return null;
            }

            $rate = $order->product->effectiveCommissionRate();

            if ((float) $rate < 0 || (float) $rate > 100 || $order->amount < 0) {
                return null;
            }

            // firstOrCreate memakai createOrFirst, sehingga tabrakan unique order_id dianggap "sudah ada".
            return Commission::firstOrCreate(
                ['order_id' => $order->id],
                [
                    'affiliate_id' => $affiliate->id,
                    'rate' => $rate,
                    'amount' => Commission::calculateAmount($order->amount, $rate),
                    'status' => CommissionStatus::Approved,
                    'calculated_at' => now(),
                ],
            );
        });
    }

    /**
     * Saldo yang bisa dicairkan = komisi approved - pencairan yang tidak ditolak.
     */
    public function balanceFor(User $affiliate): int
    {
        $earned = $affiliate->commissions()
            ->where('status', CommissionStatus::Approved)
            ->sum('amount');

        $withdrawn = $affiliate->withdrawals()
            ->where('status', '!=', WithdrawalStatus::Rejected)
            ->sum('amount');

        return (int) ($earned - $withdrawn);
    }
}
