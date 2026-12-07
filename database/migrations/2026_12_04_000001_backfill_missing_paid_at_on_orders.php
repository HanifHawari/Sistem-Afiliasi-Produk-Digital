<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Laporan dan dashboard memakai paid_at sebagai tanggal bayar sejak T7. Order paid yang dibuat
     * sebelum OrderStatusService (atau oleh seeder lama) hanya punya verified_at, sehingga hilang
     * dari laporan. Isi ulang dengan aturan yang sama seperti backfill migrasi skema T1.
     */
    public function up(): void
    {
        // Kolom berasal dari migrasi skema T1; tanpa kolom itu tidak ada yang perlu diisi.
        if (! Schema::hasColumns('orders', ['paid_at', 'cancelled_at'])) {
            return;
        }

        DB::table('orders')
            ->where('status', 'paid')
            ->whereNull('paid_at')
            ->update(['paid_at' => DB::raw('COALESCE(verified_at, updated_at, created_at)')]);

        DB::table('orders')
            ->where('status', 'cancelled')
            ->whereNull('cancelled_at')
            ->update(['cancelled_at' => DB::raw('COALESCE(updated_at, created_at)')]);
    }

    /**
     * Data yang diisi tidak dapat dibedakan dari data asli, jadi tidak dihapus saat rollback.
     */
    public function down(): void {}
};
