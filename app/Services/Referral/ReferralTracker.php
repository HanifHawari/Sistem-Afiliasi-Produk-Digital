<?php

namespace App\Services\Referral;

use App\Enums\UserRole;
use App\Models\Product;
use App\Models\ReferralClick;
use App\Models\ReferralLink;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * PIC: Muhammad Fadhil AL Fikry (feature/referral-tracking)
 *
 * Dipakai oleh:
 * - ReferralController  -> resolveVisitor(), recordClick(), makeCookie(), makeAttributionCookie(), makeVisitorCookie()
 * - Checkout (Arif)     -> resolveAttribution(), activeCode()
 */
class ReferralTracker
{
    public const COOKIE_NAME = 'ref';

    public const ATTRIBUTION_COOKIE_NAME = 'ref_attribution';

    public const VISITOR_COOKIE_NAME = 'visitor_id';

    public const COOKIE_DAYS = 30;

    public const CLICK_WINDOW_MINUTES = 10;

    public function attributionDays(): int
    {
        return max(1, (int) config('affiliate.attribution_days', self::COOKIE_DAYS));
    }

    public function clickWindowMinutes(): int
    {
        return max(1, (int) config('affiliate.click_window_minutes', self::CLICK_WINDOW_MINUTES));
    }

    /** Link yang boleh dipakai untuk kunjungan dan checkout baru. */
    public function eligibleLinks(): Builder
    {
        return ReferralLink::query()
            ->where('is_active', true)
            ->whereHas('affiliate', fn (Builder $affiliate) => $affiliate
                ->where('role', UserRole::Affiliate)->where('is_active', true))
            ->where(fn (Builder $q) => $q
                ->whereNull('product_id')
                ->orWhereHas('product', fn (Builder $product) => $product->active()));
    }

    public function hashIp(?string $ip): ?string
    {
        if (! is_string($ip) || trim($ip) === '') {
            return null;
        }

        $salt = (string) (config('affiliate.ip_hash_salt') ?: config('app.key') ?: 'affiliate-ip-salt-fallback');

        return hash_hmac('sha256', trim($ip), $salt);
    }

    /**
     * @return array{id: string, from_cookie: bool}
     */
    public function resolveVisitor(Request $request): array
    {
        $raw = $request->cookie(self::VISITOR_COOKIE_NAME);

        if (is_string($raw) && preg_match('/^[A-Za-z0-9\-_]{8,64}$/', $raw)) {
            return ['id' => $raw, 'from_cookie' => true];
        }

        return ['id' => (string) Str::uuid(), 'from_cookie' => false];
    }

    /**
     * Catat satu klik ke tabel referral_clicks (deduplikasi dalam jendela anti-spam).
     */
    public function recordClick(
        ReferralLink $link,
        Request $request,
        ?string $visitorId = null,
        bool $fromCookie = false,
    ): ?ReferralClick {
        if ($visitorId === null) {
            $visitor = $this->resolveVisitor($request);
            $visitorId = $visitor['id'];
            $fromCookie = $visitor['from_cookie'];
        }

        $channel = $request->query('ch') ?: $request->query('utm_source');
        $channel = is_string($channel) ? mb_substr(trim($channel), 0, 30) : null;

        $referrer = $request->headers->get('referer');
        $referrer = is_string($referrer) && trim($referrer) !== ''
            ? mb_substr(trim($referrer), 0, 2048)
            : null;

        $userAgent = $request->userAgent();
        $userAgent = is_string($userAgent) && $userAgent !== ''
            ? mb_substr($userAgent, 0, 1000)
            : null;

        $ipHash = $this->hashIp($request->ip());

        return DB::transaction(function () use ($link, $visitorId, $fromCookie, $ipHash, $userAgent, $referrer, $channel) {
            // Serialisasi klik pada link yang sama agar refresh bersamaan tidak dihitung dua kali.
            ReferralLink::whereKey($link->id)->lockForUpdate()->firstOrFail();

            $windowStart = now()->subMinutes($this->clickWindowMinutes());

            $existing = $fromCookie
                ? $link->clicks()
                    ->where('visitor_id', $visitorId)
                    ->where('occurred_at', '>=', $windowStart)
                    ->latest('id')
                    ->first()
                : ($ipHash !== null
                    ? $link->clicks()
                        ->where('ip_hash', $ipHash)
                        ->where('user_agent', $userAgent)
                        ->where('occurred_at', '>=', $windowStart)
                        ->latest('id')
                        ->first()
                    : null);

            if ($existing) {
                return $existing;
            }

            $now = now();

            return $link->clicks()->create([
                'affiliate_id' => $link->affiliate_id,
                'product_id' => $link->product_id,
                'visitor_id' => $visitorId,
                'ip_hash' => $ipHash,
                'user_agent' => $userAgent,
                'referrer' => $referrer,
                'channel' => $channel ?: null,
                'clicked_at' => $now,
                'occurred_at' => $now,
            ]);
        });
    }

    /**
     * Cookie berisi kode referral, berlaku sesuai attribution_days.
     */
    public function makeCookie(ReferralLink $link): Cookie
    {
        return cookie(self::COOKIE_NAME, $link->code, $this->attributionDays() * 24 * 60);
    }

    /**
     * Cookie atribusi terstruktur {referral_code, click_event_id, expires_at}.
     */
    public function makeAttributionCookie(ReferralLink $link, ?ReferralClick $click = null): Cookie
    {
        $days = $this->attributionDays();
        $payload = json_encode([
            'referral_code' => $link->code,
            'click_event_id' => $click?->id,
            'expires_at' => now()->addDays($days)->timestamp,
        ], JSON_THROW_ON_ERROR);

        return cookie(self::ATTRIBUTION_COOKIE_NAME, $payload, $days * 24 * 60);
    }

    public function makeVisitorCookie(string $visitorId): Cookie
    {
        return cookie(self::VISITOR_COOKIE_NAME, $visitorId, 365 * 24 * 60);
    }

    /**
     * Cari referral link yang berlaku untuk order ini.
     * Return null jika tidak ada / tidak valid / kedaluwarsa.
     */
    public function resolveForCheckout(Request $request, Product $product): ?ReferralLink
    {
        return $this->resolveAttribution($request, $product)['link'];
    }

    /**
     * Atribusi lengkap untuk order baru.
     * Urutan sumber: kode yang diketik customer, cookie atribusi, lalu cookie `ref` lama.
     *
     * @return array{link: ?ReferralLink, click_event_id: ?int}
     */
    public function resolveAttribution(Request $request, Product $product): array
    {
        $none = ['link' => null, 'click_event_id' => null];
        $manual = $request->input('referral_code');

        if ($manual !== null && ! is_string($manual)) {
            return $none;
        }

        $manual = is_string($manual) ? trim($manual) : '';
        $attribution = $this->readAttribution($request);

        if ($manual !== '') {
            $link = $this->findCheckoutLink($manual, $product, $request);

            // Klik asal hanya ditautkan bila kode yang diketik sama dengan atribusi yang masih berlaku.
            $clickId = $link && $attribution && ! $attribution['expired'] && $attribution['code'] === $link->code
                ? $this->clickIdForLink($attribution['click_event_id'], $link)
                : null;

            return ['link' => $link, 'click_event_id' => $clickId];
        }

        if ($attribution !== null) {
            if ($attribution['expired']) {
                return $none;
            }

            $link = $this->findCheckoutLink($attribution['code'], $product, $request);

            return [
                'link' => $link,
                'click_event_id' => $link ? $this->clickIdForLink($attribution['click_event_id'], $link) : null,
            ];
        }

        // Pengunjung sebelum cookie atribusi ada hanya punya cookie `ref`; masa berlakunya dijaga browser.
        $legacy = $request->cookie(self::COOKIE_NAME);

        return [
            'link' => is_string($legacy) ? $this->findCheckoutLink(trim($legacy), $product, $request) : null,
            'click_event_id' => null,
        ];
    }

    /**
     * Kode referral yang masih berlaku untuk mengisi form checkout ('' bila tidak ada atau kedaluwarsa).
     */
    public function activeCode(Request $request): string
    {
        $attribution = $this->readAttribution($request);

        if ($attribution !== null) {
            return $attribution['expired'] ? '' : $attribution['code'];
        }

        $legacy = $request->cookie(self::COOKIE_NAME);

        return is_string($legacy) ? trim($legacy) : '';
    }

    private function findCheckoutLink(string $code, Product $product, Request $request): ?ReferralLink
    {
        if ($code === '' || mb_strlen($code) > 32) {
            return null;
        }

        return $this->eligibleLinks()->where('code', $code)
            ->where(fn (Builder $q) => $q->where('product_id', $product->id)->orWhereNull('product_id'))
            ->when($request->user(), fn (Builder $query, $user) => $query->where('affiliate_id', '!=', $user->id))
            ->first();
    }

    /**
     * @return array{code: string, click_event_id: ?int, expired: bool}|null
     */
    private function readAttribution(Request $request): ?array
    {
        $raw = $request->cookie(self::ATTRIBUTION_COOKIE_NAME);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $payload = json_decode($raw, true);
        $code = is_array($payload) ? ($payload['referral_code'] ?? null) : null;
        $expiresAt = is_array($payload) ? ($payload['expires_at'] ?? null) : null;

        if (! is_string($code) || trim($code) === '' || ! is_int($expiresAt)) {
            return null;
        }

        $clickId = $payload['click_event_id'] ?? null;

        return [
            'code' => trim($code),
            'click_event_id' => is_int($clickId) ? $clickId : null,
            'expired' => now()->timestamp > $expiresAt,
        ];
    }

    private function clickIdForLink(?int $clickId, ReferralLink $link): ?int
    {
        if ($clickId === null) {
            return null;
        }

        return $link->clicks()->whereKey($clickId)->exists() ? $clickId : null;
    }
}
