<?php

namespace App\Services\Referral;

use App\Models\Product;
use App\Models\ReferralLink;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class ReferralLinkService
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * Ambil tautan referral yang sudah ada atau buat baru dengan kode acak kriptografis.
     *
     * @param  (callable(): string)|null  $codeGenerator
     */
    public function createOrGetForAffiliate(User $affiliate, ?Product $product = null, ?callable $codeGenerator = null): ReferralLink
    {
        if (! $affiliate->isAffiliate() || ! $affiliate->is_active) {
            throw new \InvalidArgumentException('Hanya afiliator aktif yang dapat memiliki tautan referral.');
        }

        if ($product !== null && ! $product->is_active) {
            throw new \InvalidArgumentException('Produk ini sedang tidak aktif dan belum dapat dipromosikan.');
        }

        return DB::transaction(function () use ($affiliate, $product, $codeGenerator) {
            $existing = $this->findExisting($affiliate, $product, lock: true);
            if ($existing) {
                return $existing;
            }

            $maxAttempts = max(1, (int) config('affiliate.code_max_attempts', 5));

            for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
                $code = $codeGenerator ? (string) $codeGenerator() : $this->generateRandomCode();

                if (ReferralLink::where('code', $code)->exists()) {
                    continue;
                }

                try {
                    return ReferralLink::create([
                        'affiliate_id' => $affiliate->id,
                        'product_id' => $product?->id,
                        'code' => $code,
                        'is_active' => true,
                    ]);
                } catch (UniqueConstraintViolationException $e) {
                    $concurrent = $this->findExisting($affiliate, $product);
                    if ($concurrent) {
                        return $concurrent;
                    }
                }
            }

            throw new \RuntimeException('Gagal membuat kode referral unik setelah beberapa percobaan.');
        });
    }

    public function generateRandomCode(?int $length = null): string
    {
        $length ??= max(8, (int) config('affiliate.code_length', 10));
        $maxIndex = strlen(self::ALPHABET) - 1;
        $code = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= self::ALPHABET[random_int(0, $maxIndex)];
        }

        return $code;
    }

    private function findExisting(User $affiliate, ?Product $product, bool $lock = false): ?ReferralLink
    {
        $query = ReferralLink::query()
            ->where('affiliate_id', $affiliate->id)
            ->when(
                $product !== null,
                fn ($q) => $q->where('product_id', $product->id),
                fn ($q) => $q->whereNull('product_id'),
            );

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }
}
