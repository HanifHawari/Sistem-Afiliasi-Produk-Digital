<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Rekap (T9) memfilter pembelian berdasarkan paid_at.
     */
    public function up(): void
    {
        // Kolom berasal dari migrasi skema T1; tanpa kolom itu tidak ada yang diindeks.
        if (! Schema::hasColumn('orders', 'paid_at') || Schema::hasIndex('orders', 'orders_paid_at_index')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->index('paid_at');
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('orders', 'orders_paid_at_index')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['paid_at']);
        });
    }
};
