<?php

namespace App\Http\Controllers\Shop;

use App\Enums\OrderStatus;
use App\Exceptions\InvalidOrderTransition;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Order\OrderStatusService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrderController extends Controller
{
    /**
     * Daftar pesanan milik customer yang sedang login (terbaru dulu).
     */
    public function index(Request $request): View
    {
        $orders = $request->user()
            ->orders()
            ->with(['product', 'paymentAccount'])
            // id sebagai urutan kedua: order yang dibuat pada detik yang sama tetap terbaru dulu.
            ->latest()
            ->latest('id')
            ->paginate(10)
            ->withQueryString();

        return view('shop.orders.index', compact('orders'));
    }

    /**
     * Detail pesanan customer.
     */
    public function show(Request $request, Order $order): View
    {
        abort_unless((int) $order->customer_id === (int) $request->user()->id, 403);

        $order->load(['product', 'paymentAccount']);

        return view('shop.orders.show', compact('order'));
    }

    /**
     * Halaman pembayaran: instruksi QRIS / transfer bank & upload bukti bayar.
     */
    public function pay(Request $request, Order $order): View|RedirectResponse
    {
        abort_unless((int) $order->customer_id === (int) $request->user()->id, 403);

        if ($order->isPaid() || $order->status === OrderStatus::Cancelled) {
            return redirect()->route('shop.orders.show', $order);
        }

        $order->load(['product', 'paymentAccount']);

        return view('shop.orders.payment', compact('order'));
    }

    /**
     * Unggah bukti pembayaran oleh customer.
     */
    public function uploadProof(Request $request, Order $order, OrderStatusService $statuses): RedirectResponse
    {
        abort_unless((int) $order->customer_id === (int) $request->user()->id, 403);
        abort_unless(in_array($order->status, [OrderStatus::Pending, OrderStatus::Rejected], true), 403);

        $request->validate([
            'payment_proof' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:2048'],
        ], [
            'payment_proof.required' => 'File bukti pembayaran wajib diunggah.',
            'payment_proof.file' => 'Bukti pembayaran harus berupa file yang valid.',
            'payment_proof.mimes' => 'Format bukti pembayaran harus berupa JPG, JPEG, PNG, atau PDF.',
            'payment_proof.max' => 'Ukuran file bukti pembayaran maksimal 2 MB (2048 KB).',
            'payment_proof.uploaded' => 'Bukti pembayaran gagal diunggah. Pastikan ukuran file tidak melebihi 2 MB.',
        ], [
            'payment_proof' => 'bukti pembayaran',
        ]);

        $newPath = $request->file('payment_proof')->store('payment-proofs', 'local');
        $oldPath = $order->payment_proof;

        try {
            $statuses->transition($order, OrderStatus::WaitingVerification, $request->user(), ['payment_proof' => $newPath]);
        } catch (InvalidOrderTransition) {
            // Status berubah di antara pengecekan dan penyimpanan (mis. admin membatalkan).
            Storage::disk('local')->delete($newPath);
            abort(403);
        }

        // Bukti lama baru dihapus setelah status tersimpan, supaya tidak hilang bila transisi gagal.
        if ($oldPath && Storage::disk('local')->exists($oldPath)) {
            Storage::disk('local')->delete($oldPath);
        }

        return redirect()
            ->route('shop.orders.show', $order)
            ->with('status', 'Bukti pembayaran berhasil diunggah')
            ->with('status_detail', "Pesanan {$order->invoice_number} sedang menunggu verifikasi admin.");
    }

    /**
     * Unduh file produk digital (hanya pemilik order dengan status paid).
     */
    public function download(Request $request, Order $order): StreamedResponse|RedirectResponse
    {
        abort_unless((int) $order->customer_id === (int) $request->user()->id, 403);
        abort_unless($order->isPaid(), 403);

        $product = $order->product;

        if (! $product || ! $product->file_path || ! Storage::disk('local')->exists($product->file_path)) {
            return redirect()
                ->route('shop.orders.show', $order)
                ->with('error', 'Maaf, file produk digital belum tersedia atau sedang disiapkan oleh admin. Silakan hubungi admin untuk bantuan.');
        }

        return Storage::disk('local')->download($product->file_path);
    }
}
