<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasColumn('referral_clicks', 'ip_address')) {
            $salt = (string) (config('affiliate.ip_hash_salt') ?: config('app.key') ?: 'affiliate-ip-salt-fallback');

            DB::table('referral_clicks')
                ->whereNotNull('ip_address')
                ->whereNull('ip_hash')
                ->orderBy('id')
                ->chunkById(200, function ($rows) use ($salt) {
                    foreach ($rows as $row) {
                        DB::table('referral_clicks')
                            ->where('id', $row->id)
                            ->update(['ip_hash' => hash_hmac('sha256', (string) $row->ip_address, $salt)]);
                    }
                });

            Schema::table('referral_clicks', function (Blueprint $table) {
                $table->dropColumn('ip_address');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('referral_clicks', 'ip_address')) {
            Schema::table('referral_clicks', function (Blueprint $table) {
                $table->string('ip_address', 45)->nullable()->after('visitor_id');
            });
        }
    }
};
