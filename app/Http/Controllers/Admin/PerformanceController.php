<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Report\AffiliatePerformance;
use App\Services\Report\ReportPeriod;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Dashboard admin "Performa Afiliasi" (PRD 6.6, T10): klik, pembelian, conversion, dan komisi
 * seluruh afiliator per rentang tanggal. Akses dibatasi role:admin lewat grup route admin.
 */
class PerformanceController extends Controller
{
    public function __invoke(Request $request, AffiliatePerformance $performance): View
    {
        $period = ReportPeriod::fromRequest($request);

        return view('admin.performance.index', [
            'period' => $period,
            'totals' => $performance->totals($period),
            'previous' => $performance->totals($period->previous()),
            'byAffiliate' => $performance->byAffiliate($period),
            'byProduct' => $performance->byProduct($period),
        ]);
    }
}
