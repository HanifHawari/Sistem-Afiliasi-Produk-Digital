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
        Schema::disableForeignKeyConstraints();
        try {
            Schema::table('products', function (Blueprint $table) {
                $table->decimal('commission_rate', 5, 2)->nullable()->change();
            });

            Schema::table('referral_links', function (Blueprint $table) {
                $table->dropForeign(['product_id']);
            });

            Schema::table('referral_links', function (Blueprint $table) {
                $table->unsignedBigInteger('product_id')->nullable()->change();
                $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
                $table->boolean('is_active')->default(true)->after('code')->index();
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        Schema::table('referral_clicks', function (Blueprint $table) {
            $table->foreignId('affiliate_id')->nullable()->after('referral_link_id')->constrained('users')->nullOnDelete();
            $table->foreignId('product_id')->nullable()->after('affiliate_id')->constrained()->nullOnDelete();
            $table->string('visitor_id', 64)->nullable()->after('product_id')->index();
            $table->string('ip_hash', 64)->nullable()->after('visitor_id');
            $table->text('referrer')->nullable()->after('user_agent');
            $table->timestamp('occurred_at')->nullable()->after('clicked_at')->index();

            $table->index('referral_link_id');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('affiliate_id')->nullable()->after('customer_id')->constrained('users')->nullOnDelete();
            $table->foreignId('click_event_id')->nullable()->after('referral_link_id')->constrained('referral_clicks')->nullOnDelete();
            $table->timestamp('paid_at')->nullable()->after('verified_at');
            $table->timestamp('cancelled_at')->nullable()->after('paid_at');

            $table->index('affiliate_id');
        });

        Schema::table('commissions', function (Blueprint $table) {
            $table->timestamp('calculated_at')->nullable()->after('status');

            $table->index('affiliate_id');
        });

        $this->backfillExistingRows();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('commissions', function (Blueprint $table) {
            $table->dropIndex(['affiliate_id']);
            $table->dropColumn('calculated_at');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['affiliate_id']);
            $table->dropForeign(['affiliate_id']);
            $table->dropForeign(['click_event_id']);
            $table->dropColumn(['affiliate_id', 'click_event_id', 'paid_at', 'cancelled_at']);
        });

        Schema::table('referral_clicks', function (Blueprint $table) {
            $table->dropIndex(['referral_link_id']);
            $table->dropIndex(['visitor_id']);
            $table->dropIndex(['occurred_at']);
            $table->dropForeign(['affiliate_id']);
            $table->dropForeign(['product_id']);
            $table->dropColumn(['affiliate_id', 'product_id', 'visitor_id', 'ip_hash', 'referrer', 'occurred_at']);
        });

        Schema::disableForeignKeyConstraints();
        try {
            Schema::table('referral_links', function (Blueprint $table) {
                $table->dropForeign(['product_id']);
                $table->dropIndex(['is_active']);
                $table->dropColumn('is_active');
            });

            Schema::table('referral_links', function (Blueprint $table) {
                $table->unsignedBigInteger('product_id')->nullable(false)->change();
                $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            });

            Schema::table('products', function (Blueprint $table) {
                $table->decimal('commission_rate', 5, 2)->nullable(false)->change();
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    private function backfillExistingRows(): void
    {
        $links = DB::table('referral_links')->select('id', 'affiliate_id', 'product_id')->get();
        foreach ($links as $link) {
            DB::table('referral_clicks')
                ->where('referral_link_id', $link->id)
                ->whereNull('affiliate_id')
                ->update([
                    'affiliate_id' => $link->affiliate_id,
                    'product_id' => $link->product_id,
                ]);

            DB::table('orders')
                ->where('referral_link_id', $link->id)
                ->whereNull('affiliate_id')
                ->update(['affiliate_id' => $link->affiliate_id]);
        }

        DB::table('referral_clicks')
            ->whereNull('occurred_at')
            ->update(['occurred_at' => DB::raw('clicked_at')]);

        DB::table('orders')
            ->where('status', 'paid')
            ->whereNull('paid_at')
            ->update(['paid_at' => DB::raw('COALESCE(verified_at, updated_at)')]);

        DB::table('commissions')
            ->whereNull('calculated_at')
            ->update(['calculated_at' => DB::raw('created_at')]);
    }
};
