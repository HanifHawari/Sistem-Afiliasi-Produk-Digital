<?php

namespace App\Services\Order;

use App\Enums\CommissionStatus;
use App\Enums\OrderStatus;
use App\Exceptions\InvalidOrderTransition;
use App\Models\Order;
use App\Models\User;
use App\Services\Commission\CommissionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Satu-satunya jalur untuk mengubah status order (PRD 6.5).
 *
 * Dipakai oleh:
 * - Admin\OrderController -> setujui (paid), tolak (rejected), batalkan (cancelled)
 * - Shop\OrderController  -> unggah bukti bayar (waiting_verification) oleh customer pemilik order
 */
class OrderStatusService
{
    public function __construct(private CommissionService $commissions) {}

    /**
     * @param  array<string, mixed>  $attributes  kolom tambahan yang ikut disimpan (mis. payment_proof, rejection_note)
     *
     * @throws InvalidOrderTransition
     * @throws AuthorizationException
     */
    public function transition(Order $order, OrderStatus $to, User $actor, array $attributes = [], ?string $note = null): Order
    {
        return DB::transaction(function () use ($order, $to, $actor, $attributes, $note) {
            // Kunci dan baca ulang supaya dua permintaan bersamaan (klik dobel, setujui + batalkan)
            // tidak sama-sama lolos validasi transisi.
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $from = $locked->status;

            if (! $from->canTransitionTo($to)) {
                throw InvalidOrderTransition::between($locked, $from, $to);
            }

            $this->authorize($locked, $to, $actor);

            $now = now();
            $locked->fill($attributes);
            $locked->status = $to;

            match ($to) {
                OrderStatus::Paid => $locked->fill([
                    'verified_by' => $actor->id, 'verified_at' => $now, 'paid_at' => $now, 'rejection_note' => null,
                ]),
                OrderStatus::Rejected => $locked->fill(['verified_by' => $actor->id, 'verified_at' => $now]),
                OrderStatus::WaitingVerification => $locked->fill(['rejection_note' => null]),
                OrderStatus::Cancelled => $locked->fill(['cancelled_at' => $now]),
                OrderStatus::Pending => null,
            };

            $locked->save();

            $locked->statusLogs()->create([
                'from_status' => $from,
                'to_status' => $to,
                'changed_by' => $actor->id,
                'note' => $note,
                'created_at' => $now,
            ]);

            if ($to === OrderStatus::Paid) {
                $this->commissions->createForOrder($locked);
            }

            // Komisi dari order yang dibatalkan ditandai void (cancelled), tidak dihapus.
            if ($to === OrderStatus::Cancelled) {
                $locked->commission()
                    ->where('status', '!=', CommissionStatus::Cancelled)
                    ->update(['status' => CommissionStatus::Cancelled]);
            }

            return $locked->fresh(['commission']);
        });
    }

    /**
     * Customer hanya boleh menandai order miliknya sudah dibayar (unggah bukti); keputusan lain hanya admin.
     */
    private function authorize(Order $order, OrderStatus $to, User $actor): void
    {
        $allowed = $to === OrderStatus::WaitingVerification
            ? (int) $order->customer_id === (int) $actor->id
            : $actor->isAdmin();

        if (! $allowed) {
            throw new AuthorizationException('Anda tidak berhak mengubah status pesanan ini.');
        }
    }
}
