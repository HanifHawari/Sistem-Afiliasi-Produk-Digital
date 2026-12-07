<?php

namespace App\Enums;

enum OrderStatus: string
{
    case Pending = 'pending';
    case WaitingVerification = 'waiting_verification';
    case Paid = 'paid';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Menunggu Pembayaran',
            self::WaitingVerification => 'Menunggu Verifikasi',
            self::Paid => 'Berhasil',
            self::Rejected => 'Ditolak',
            self::Cancelled => 'Dibatalkan',
        };
    }

    /**
     * Warna badge: success | warning | danger | info | neutral (lihat <x-badge>).
     */
    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'neutral',
            self::WaitingVerification => 'warning',
            self::Paid => 'success',
            self::Rejected, self::Cancelled => 'danger',
        };
    }

    /**
     * Transisi yang sah (PRD 6.5: success = Paid). Rejected masih bisa unggah ulang bukti bayar.
     *
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Pending => [self::WaitingVerification, self::Paid, self::Rejected, self::Cancelled],
            self::WaitingVerification => [self::Paid, self::Rejected, self::Cancelled],
            self::Rejected => [self::WaitingVerification, self::Cancelled],
            self::Paid => [self::Cancelled],
            self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->allowedTransitions(), true);
    }
}
