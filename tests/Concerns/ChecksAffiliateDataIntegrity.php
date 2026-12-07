<?php

namespace Tests\Concerns;

use App\Enums\CommissionStatus;
use App\Enums\OrderStatus;
use App\Models\Commission;
use App\Models\Order;
use App\Models\ReferralClick;
use Illuminate\Support\Facades\Schema;

/**
 * Aturan konsistensi data alur klik -> transaksi -> komisi (PRD 6.1–6.5).
 * Mengembalikan daftar pelanggaran agar pesan kegagalan test langsung menunjuk baris yang salah.
 */
trait ChecksAffiliateDataIntegrity
{
    /**
     * @return list<string>
     */
    protected function affiliateDataViolations(): array
    {
        $violations = [];

        if (Schema::hasColumn('referral_clicks', 'ip_address')) {
            $violations[] = 'referral_clicks masih punya kolom ip_address (IP mentah)';
        }

        foreach (ReferralClick::with('referralLink')->get() as $click) {
            if ($click->affiliate_id !== $click->referralLink->affiliate_id || $click->product_id !== $click->referralLink->product_id) {
                $violations[] = "klik #{$click->id}: affiliate/product tidak sama dengan tautannya";
            }
            if ($click->ip_hash !== null && ! preg_match('/^[0-9a-f]{64}$/', $click->ip_hash)) {
                $violations[] = "klik #{$click->id}: ip_hash bukan hash SHA-256";
            }
        }

        foreach (Order::with(['referralLink', 'clickEvent', 'commission', 'statusLogs'])->get() as $order) {
            $label = "order {$order->invoice_number}";

            if ($order->referral_link_id === null && ($order->affiliate_id !== null || $order->click_event_id !== null)) {
                $violations[] = "{$label}: organik tetapi punya affiliate_id/click_event_id";
            }
            if ($order->referralLink && $order->affiliate_id !== $order->referralLink->affiliate_id) {
                $violations[] = "{$label}: affiliate_id tidak sama dengan pemilik tautan";
            }
            if ($order->clickEvent && $order->clickEvent->referral_link_id !== $order->referral_link_id) {
                $violations[] = "{$label}: klik asal milik tautan lain";
            }
            if ($order->affiliate_id !== null && $order->affiliate_id === $order->customer_id) {
                $violations[] = "{$label}: self-referral";
            }
            if ($order->status === OrderStatus::Paid && $order->paid_at === null) {
                $violations[] = "{$label}: paid tanpa paid_at";
            }
            if ($order->status === OrderStatus::Cancelled && $order->cancelled_at === null) {
                $violations[] = "{$label}: cancelled tanpa cancelled_at";
            }

            $commission = $order->commission;
            if ($commission) {
                if ($order->referral_link_id === null) {
                    $violations[] = "{$label}: order organik punya komisi";
                }
                if ($commission->affiliate_id !== $order->affiliate_id) {
                    $violations[] = "{$label}: komisi untuk afiliator lain";
                }
                if ($commission->amount !== Commission::calculateAmount($order->amount, $commission->rate)) {
                    $violations[] = "{$label}: nominal komisi tidak sesuai rumus";
                }
                if ($commission->status === CommissionStatus::Approved && $order->status !== OrderStatus::Paid) {
                    $violations[] = "{$label}: komisi aktif pada order {$order->status->value}";
                }
                if ($order->status === OrderStatus::Cancelled && $commission->status !== CommissionStatus::Cancelled) {
                    $violations[] = "{$label}: order batal tetapi komisi belum void";
                }
            }

            // Riwayat status harus bersambung dari pending sampai status saat ini.
            $logs = $order->statusLogs->sortBy('id')->values();
            if ($logs->isNotEmpty()) {
                $expectedFrom = OrderStatus::Pending;
                foreach ($logs as $log) {
                    if ($log->from_status !== $expectedFrom || ! $log->from_status->canTransitionTo($log->to_status)) {
                        $violations[] = "{$label}: riwayat status terputus/tidak sah di log #{$log->id}";
                    }
                    $expectedFrom = $log->to_status;
                }
                if ($expectedFrom !== $order->status) {
                    $violations[] = "{$label}: status akhir riwayat ({$expectedFrom->value}) berbeda dari status order";
                }
            } elseif ($order->status !== OrderStatus::Pending) {
                $violations[] = "{$label}: status {$order->status->value} tanpa riwayat perubahan";
            }
        }

        return $violations;
    }
}
