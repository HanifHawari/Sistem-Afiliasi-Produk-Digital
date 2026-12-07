<?php

namespace App\Services\Report;

use App\Enums\UserRole;
use App\Models\Product;
use App\Models\ReferralLink;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rekap klik, pembelian, conversion rate, dan komisi (PRD 6.5b; definisi di docs/USULAN-DASHBOARD.md).
 *
 * - Klik      : baris referral_clicks, difilter occurred_at.
 * - Pembelian : order paid beratribusi (affiliate_id terisi), difilter paid_at.
 * - Komisi    : komisi approved (aktif) / cancelled (batal) dari order yang paid_at-nya di rentang.
 * - Conversion: pembelian / klik x 100, 2 desimal; klik 0 -> 0.
 *
 * Semua angka dihitung dengan COUNT/SUM ... GROUP BY di database (PRD 7), jumlah kueri tetap.
 *
 * @phpstan-type Row array{key: int|string, label: string, clicks: int, purchases: int, conversion: float, revenue: int, commission: int, commission_void: int}
 */
class AffiliatePerformance
{
    public const GENERAL_LINK_LABEL = 'Tautan umum (semua produk)';

    public static function conversionRate(int $purchases, int $clicks): float
    {
        return $clicks > 0 ? round($purchases / $clicks * 100, 2) : 0.0;
    }

    /**
     * @return Row
     */
    public function totals(ReportPeriod $period, ?int $affiliateId = null): array
    {
        $clicks = $this->clicks($period, $affiliateId)->count();
        $sales = $this->sales($period, $affiliateId)
            ->selectRaw('COUNT(*) as purchases, COALESCE(SUM(orders.amount), 0) as revenue')->first();
        $commission = $this->commissions($period, $affiliateId)->selectRaw($this->commissionColumns())->first();

        return $this->row('total', 'Total', $clicks, $sales, $commission);
    }

    /**
     * Komisi aktif seluruh afiliator pada rentang, dengan acuan yang sama seperti kolom Komisi Aktif
     * rekap (tanggal bayar order), agar kartu ringkasan di halaman lain tidak berbeda (temuan T12-1).
     */
    public function activeCommission(ReportPeriod $period): int
    {
        return (int) $this->commissions($period)->selectRaw($this->commissionColumns())->first()->active;
    }

    /**
     * Semua afiliator (termasuk yang tidak aktif dan yang belum ada aktivitas), urut komisi aktif terbesar.
     *
     * @return Collection<int, Row&array{affiliate: User}>
     */
    public function byAffiliate(ReportPeriod $period): Collection
    {
        $clicks = $this->clicks($period)->groupBy('referral_clicks.affiliate_id')
            ->selectRaw('referral_clicks.affiliate_id as k, COUNT(*) as total')->pluck('total', 'k');
        $sales = $this->sales($period)->groupBy('orders.affiliate_id')
            ->selectRaw('orders.affiliate_id as k, COUNT(*) as purchases, SUM(orders.amount) as revenue')->get()->keyBy('k');
        $commissions = $this->commissions($period)->groupBy('commissions.affiliate_id')
            ->selectRaw('commissions.affiliate_id as k, '.$this->commissionColumns())->get()->keyBy('k');

        return User::query()->where('role', UserRole::Affiliate)->orderBy('name')->get()
            ->map(fn (User $affiliate) => $this->row(
                $affiliate->id, $affiliate->name,
                (int) ($clicks[$affiliate->id] ?? 0), $sales[$affiliate->id] ?? null, $commissions[$affiliate->id] ?? null,
            ) + ['affiliate' => $affiliate])
            ->sortBy([['commission', 'desc'], ['clicks', 'desc'], ['label', 'asc']])
            ->values();
    }

    /**
     * Per tautan referral; $affiliateId membatasi ke tautan milik satu afiliator.
     *
     * @return Collection<int, Row&array{link: ReferralLink}>
     */
    public function byLink(ReportPeriod $period, ?int $affiliateId = null): Collection
    {
        $clicks = $this->clicks($period, $affiliateId)->groupBy('referral_clicks.referral_link_id')
            ->selectRaw('referral_clicks.referral_link_id as k, COUNT(*) as total')->pluck('total', 'k');
        $sales = $this->sales($period, $affiliateId)->whereNotNull('orders.referral_link_id')->groupBy('orders.referral_link_id')
            ->selectRaw('orders.referral_link_id as k, COUNT(*) as purchases, SUM(orders.amount) as revenue')->get()->keyBy('k');
        $commissions = $this->commissions($period, $affiliateId)->groupBy('orders.referral_link_id')
            ->selectRaw('orders.referral_link_id as k, '.$this->commissionColumns())->get()->keyBy('k');

        return ReferralLink::query()->with(['product', 'affiliate'])
            ->when($affiliateId, fn ($q) => $q->where('affiliate_id', $affiliateId))
            ->orderBy('id')->get()
            ->map(fn (ReferralLink $link) => $this->row(
                $link->id, $link->product?->name ?? self::GENERAL_LINK_LABEL,
                (int) ($clicks[$link->id] ?? 0), $sales[$link->id] ?? null, $commissions[$link->id] ?? null,
            ) + ['link' => $link])
            ->values();
    }

    /**
     * Per produk TAUTAN (keputusan K2): klik dan pembelian berasal dari tautan yang sama, sehingga
     * conversion konsisten. Tautan umum (tanpa produk) menjadi satu baris tersendiri.
     *
     * @return Collection<int, Row&array{product: ?Product}>
     */
    public function byProduct(ReportPeriod $period): Collection
    {
        $key = fn ($row) => $row->k ?? 'general';

        $clicks = $this->clicks($period)->join('referral_links', 'referral_links.id', '=', 'referral_clicks.referral_link_id')
            ->groupBy('referral_links.product_id')->selectRaw('referral_links.product_id as k, COUNT(*) as total')
            ->get()->mapWithKeys(fn ($row) => [$key($row) => (int) $row->total]);
        $sales = $this->sales($period)->join('referral_links', 'referral_links.id', '=', 'orders.referral_link_id')
            ->groupBy('referral_links.product_id')
            ->selectRaw('referral_links.product_id as k, COUNT(*) as purchases, SUM(orders.amount) as revenue')->get()->keyBy($key);
        $commissions = $this->commissions($period)->join('referral_links', 'referral_links.id', '=', 'orders.referral_link_id')
            ->groupBy('referral_links.product_id')->selectRaw('referral_links.product_id as k, '.$this->commissionColumns())->get()->keyBy($key);

        $rows = Product::query()->whereHas('referralLinks')->orderBy('name')->get()
            ->map(fn (Product $product) => $this->row(
                $product->id, $product->name,
                (int) ($clicks[$product->id] ?? 0), $sales[$product->id] ?? null, $commissions[$product->id] ?? null,
            ) + ['product' => $product]);

        if (ReferralLink::query()->whereNull('product_id')->exists()) {
            $rows->push($this->row(
                'general', self::GENERAL_LINK_LABEL,
                (int) ($clicks['general'] ?? 0), $sales['general'] ?? null, $commissions['general'] ?? null,
            ) + ['product' => null]);
        }

        return $rows->sortBy([['commission', 'desc'], ['clicks', 'desc'], ['label', 'asc']])->values();
    }

    private function clicks(ReportPeriod $period, ?int $affiliateId = null): Builder
    {
        return DB::table('referral_clicks')
            ->whereNotNull('referral_clicks.affiliate_id')
            ->whereBetween('referral_clicks.occurred_at', $period->bounds())
            ->when($affiliateId, fn (Builder $q) => $q->where('referral_clicks.affiliate_id', $affiliateId));
    }

    private function sales(ReportPeriod $period, ?int $affiliateId = null): Builder
    {
        return DB::table('orders')
            ->where('orders.status', 'paid')
            ->whereNotNull('orders.affiliate_id')
            ->whereBetween('orders.paid_at', $period->bounds())
            ->when($affiliateId, fn (Builder $q) => $q->where('orders.affiliate_id', $affiliateId));
    }

    private function commissions(ReportPeriod $period, ?int $affiliateId = null): Builder
    {
        return DB::table('commissions')
            ->join('orders', 'orders.id', '=', 'commissions.order_id')
            ->whereBetween('orders.paid_at', $period->bounds())
            ->when($affiliateId, fn (Builder $q) => $q->where('commissions.affiliate_id', $affiliateId));
    }

    private function commissionColumns(): string
    {
        return "COALESCE(SUM(CASE WHEN commissions.status = 'approved' AND orders.status = 'paid' THEN commissions.amount ELSE 0 END), 0) as active,"
            ." COALESCE(SUM(CASE WHEN commissions.status = 'cancelled' THEN commissions.amount ELSE 0 END), 0) as void";
    }

    /**
     * @return Row
     */
    private function row(int|string $key, string $label, int $clicks, ?object $sales, ?object $commission): array
    {
        $purchases = (int) ($sales->purchases ?? 0);

        return [
            'key' => $key,
            'label' => $label,
            'clicks' => $clicks,
            'purchases' => $purchases,
            'conversion' => self::conversionRate($purchases, $clicks),
            'revenue' => (int) ($sales->revenue ?? 0),
            'commission' => (int) ($commission->active ?? 0),
            'commission_void' => (int) ($commission->void ?? 0),
        ];
    }
}
