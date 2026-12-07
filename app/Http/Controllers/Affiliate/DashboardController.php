<?php

namespace App\Http\Controllers\Affiliate;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Services\Commission\CommissionService;
use App\Services\Report\AffiliatePerformance;
use App\Services\Report\ReportPeriod;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Dashboard afiliator (PRD 6.7, T11). Semua angka diambil dari afiliator yang login; tidak ada
 * parameter URL yang dapat menunjuk afiliator lain.
 */
class DashboardController extends Controller
{
    public function __construct(
        private readonly CommissionService $commissionService,
        private readonly AffiliatePerformance $performance,
    ) {}

    public function __invoke(Request $request): View
    {
        $user = $request->user();
        $period = ReportPeriod::fromRequest($request);

        return view('affiliate.dashboard', [
            'period' => $period,
            'totals' => $this->performance->totals($period, $user->id),
            'links' => $this->performance->byLink($period, $user->id),
            // Saldo tidak ikut filter: rumusnya hanya di CommissionService.
            'balance' => $this->commissionService->balanceFor($user),
            // 5 penjualan berhasil terbaru (sepanjang waktu); eager load mencegah N+1.
            'recentSales' => $user->referralOrders()
                ->with(['customer', 'product', 'commission'])
                ->where('status', OrderStatus::Paid)
                ->latest('paid_at')
                ->limit(5)
                ->get(),
        ]);
    }
}
