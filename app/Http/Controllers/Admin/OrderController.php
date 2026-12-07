<?php

namespace App\Http\Controllers\Admin;

use App\Enums\CommissionStatus;
use App\Enums\OrderStatus;
use App\Exceptions\InvalidOrderTransition;
use App\Http\Controllers\Admin\Concerns\ServesProofFiles;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Order\OrderStatusService;
use App\Services\Report\AffiliatePerformance;
use App\Services\Report\ReportPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Verifikasi pembayaran customer (desain: design/stitch/hanif_admin-dashboard_verifikasi-pembayaran)
 */
class OrderController extends Controller
{
    use ServesProofFiles;

    private const RELATIONS = ['customer', 'product', 'referralLink.affiliate', 'paymentAccount', 'commission', 'verifier'];

    public function index(Request $request, AffiliatePerformance $performance): View
    {
        // Nilai filter yang tidak valid diabaikan (tidak redirect, supaya tidak berputar-putar)
        $status = $request->query('status');
        if (! in_array($status, ['all', ...array_column(OrderStatus::cases(), 'value')], true)) {
            $status = OrderStatus::WaitingVerification->value;
        }
        $search = mb_substr(trim(is_string($q = $request->query('q')) ? $q : ''), 0, 100);
        $selectedId = filter_var($request->query('order'), FILTER_VALIDATE_INT) ?: null;

        $orders = Order::with(self::RELATIONS)
            ->when($status !== 'all', fn (Builder $q) => $q->where('status', $status))
            ->when($search !== '', fn (Builder $q) => $q->where(function (Builder $q) use ($search) {
                $q->where('invoice_number', 'like', "%{$search}%")
                    ->orWhereHas('customer', fn (Builder $c) => $c
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%"))
                    ->orWhereHas('referralLink', fn (Builder $r) => $r->where('code', 'like', "%{$search}%"));
            }))
            // id sebagai urutan kedua: order yang dibuat pada detik yang sama tetap terbaru dulu.
            ->latest()
            ->latest('id')
            ->paginate(5)
            ->withQueryString();

        $selected = $selectedId
            ? Order::with(self::RELATIONS)->find($selectedId)
            : $orders->first();
        $selected?->load('statusLogs.actor');

        $counts = Order::query()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $stats = [
            'volume_today' => (int) Order::where('status', OrderStatus::Paid)->whereDate('paid_at', today())->sum('amount'),
            'waiting_count' => $counts[OrderStatus::WaitingVerification->value] ?? 0,
            'waiting_oldest' => Order::where('status', OrderStatus::WaitingVerification)->oldest()->value('created_at'),
            'commission_month' => $performance->activeCommission(ReportPeriod::monthToDate()),
            'paid_count' => $counts[OrderStatus::Paid->value] ?? 0,
        ];

        return view('admin.orders.index', compact('orders', 'selected', 'counts', 'stats', 'status', 'search'));
    }

    public function approve(Request $request, Order $order, OrderStatusService $statuses): RedirectResponse
    {
        try {
            $order = $statuses->transition($order, OrderStatus::Paid, $request->user());
        } catch (InvalidOrderTransition $e) {
            return back()->with('error', $e->getMessage());
        }

        $detail = 'Akses produk sudah terbuka untuk customer.';
        if ($commission = $order->commission) {
            $detail .= ' Komisi '.rupiah($commission->amount).' dicatat untuk '.$commission->affiliate->name.'.';
        }

        return back()
            ->with('status', "Pembayaran {$order->invoice_number} terverifikasi")
            ->with('status_detail', $detail);
    }

    public function reject(Request $request, Order $order, OrderStatusService $statuses): RedirectResponse
    {
        $data = $request->validate([
            'rejection_note' => ['required', 'string', 'max:500'],
        ], [], ['rejection_note' => 'alasan penolakan']);

        try {
            $statuses->transition($order, OrderStatus::Rejected, $request->user(), $data, $data['rejection_note']);
        } catch (InvalidOrderTransition $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()
            ->with('status', "Pembayaran {$order->invoice_number} ditolak")
            ->with('status_detail', 'Alasan penolakan akan terlihat oleh customer.');
    }

    public function cancel(Request $request, Order $order, OrderStatusService $statuses): RedirectResponse
    {
        $data = $request->validate([
            'cancellation_note' => ['required', 'string', 'max:500'],
        ], [], ['cancellation_note' => 'alasan pembatalan']);

        $hadCommission = $order->commission()->where('status', CommissionStatus::Approved)->exists();

        try {
            $statuses->transition($order, OrderStatus::Cancelled, $request->user(), note: $data['cancellation_note']);
        } catch (InvalidOrderTransition $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()
            ->with('status', "Pesanan {$order->invoice_number} dibatalkan")
            ->with('status_detail', $hadCommission
                ? 'Akses produk ditutup dan komisi afiliator ditandai batal.'
                : 'Akses produk untuk pesanan ini ditutup.');
    }

    /**
     * Tampilkan bukti bayar (file privat, hanya admin).
     */
    public function proof(Order $order): StreamedResponse
    {
        return $this->proofResponse($order->payment_proof);
    }
}
