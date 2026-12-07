<?php

return [
    /*
    | Masa berlaku atribusi referral (hari) dengan aturan last click wins.
    */
    'attribution_days' => (int) env('AFFILIATE_ATTRIBUTION_DAYS', 30),

    /*
    | Jendela anti-spam klik berulang dari visitor yang sama ke tautan yang sama (menit).
    */
    'click_window_minutes' => (int) env('AFFILIATE_CLICK_WINDOW_MINUTES', 10),

    /*
    | Garam untuk hashing IP pengunjung (fallback ke APP_KEY bila kosong).
    */
    'ip_hash_salt' => env('AFFILIATE_IP_SALT'),

    /*
    | Rate komisi default global (%) bila produk tidak menetapkan rate khusus.
    | Catatan: asumsi default awal 10% sesuai PRD 6.4 (belum dikonfirmasi final oleh pemilik bisnis).
    */
    'default_commission_rate' => (float) env('AFFILIATE_DEFAULT_COMMISSION_RATE', 10),

    /*
    | Panjang dan percobaan ulang generator kode referral acak.
    */
    'code_length' => 10,
    'code_max_attempts' => 5,
];
