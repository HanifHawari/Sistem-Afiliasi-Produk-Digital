<?php

namespace Tests\Feature;

use App\Enums\CommissionStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Commission;
use App\Models\Order;
use App\Models\Product;
use App\Models\ReferralLink;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SchemaStructureTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_required_columns_exist_for_referral_clicks_orders_and_commissions(): void
    {
        $this->assertTrue(Schema::hasColumns('referral_links', [
            'id', 'affiliate_id', 'product_id', 'code', 'is_active', 'created_at', 'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('referral_clicks', [
            'id', 'referral_link_id', 'affiliate_id', 'product_id', 'visitor_id',
            'ip_hash', 'user_agent', 'referrer', 'channel', 'clicked_at', 'occurred_at',
        ]));

        $this->assertTrue(Schema::hasColumns('orders', [
            'id', 'invoice_number', 'product_id', 'customer_id', 'affiliate_id',
            'referral_link_id', 'click_event_id', 'amount', 'status',
            'created_at', 'verified_at', 'paid_at', 'cancelled_at',
        ]));

        $this->assertTrue(Schema::hasColumns('commissions', [
            'id', 'order_id', 'affiliate_id', 'rate', 'amount', 'status', 'calculated_at', 'created_at', 'updated_at',
        ]));
    }

    public function test_required_indexes_exist(): void
    {
        $this->assertHasIndexedColumn('referral_links', ['code']);
        $this->assertHasIndexedColumn('referral_clicks', ['referral_link_id']);
        $this->assertHasIndexedColumn('referral_clicks', ['occurred_at']);
        $this->assertHasIndexedColumn('orders', ['affiliate_id']);
        $this->assertHasIndexedColumn('orders', ['status']);
        $this->assertHasIndexedColumn('commissions', ['affiliate_id']);
        $this->assertHasIndexedColumn('commissions', ['order_id'], unique: true);
    }

    public function test_unique_constraints_prevent_duplicate_codes_and_commissions(): void
    {
        $affiliate = User::factory()->affiliate()->create();
        $customer = User::factory()->customer()->create();
        $product = Product::create([
            'name' => 'Produk Skema', 'slug' => 'produk-skema', 'price' => 100000, 'commission_rate' => 10,
        ]);

        $link = ReferralLink::create([
            'affiliate_id' => $affiliate->id,
            'product_id' => $product->id,
            'code' => 'UNIQCODE01',
        ]);

        $this->assertTrue($link->fresh()->is_active);

        try {
            ReferralLink::create([
                'affiliate_id' => User::factory()->affiliate()->create()->id,
                'product_id' => $product->id,
                'code' => 'UNIQCODE01',
            ]);
            $this->fail('Duplicate referral_links.code should violate unique constraint.');
        } catch (UniqueConstraintViolationException) {
            $this->addToAssertionCount(1);
        }

        $order = Order::create([
            'invoice_number' => 'INV-SCHEMA-1',
            'customer_id' => $customer->id,
            'affiliate_id' => $affiliate->id,
            'product_id' => $product->id,
            'referral_link_id' => $link->id,
            'amount' => 100000,
            'payment_method' => PaymentMethod::Qris,
            'status' => OrderStatus::Paid,
            'paid_at' => now(),
        ]);

        Commission::create([
            'order_id' => $order->id,
            'affiliate_id' => $affiliate->id,
            'rate' => 10,
            'amount' => 10000,
            'status' => CommissionStatus::Approved,
            'calculated_at' => now(),
        ]);

        $this->expectException(UniqueConstraintViolationException::class);

        Commission::create([
            'order_id' => $order->id,
            'affiliate_id' => $affiliate->id,
            'rate' => 10,
            'amount' => 10000,
            'status' => CommissionStatus::Approved,
            'calculated_at' => now(),
        ]);
    }

    public function test_general_referral_link_can_have_null_product_and_optional_product_rate(): void
    {
        $affiliate = User::factory()->affiliate()->create();
        $product = Product::create([
            'name' => 'Tanpa Rate Khusus', 'slug' => 'tanpa-rate', 'price' => 50000, 'commission_rate' => null,
        ]);

        $generalLink = ReferralLink::create([
            'affiliate_id' => $affiliate->id,
            'product_id' => null,
            'code' => 'GENERAL01',
        ]);

        $this->assertNull($generalLink->product_id);
        $this->assertTrue($generalLink->is_active);
        $this->assertNull($product->fresh()->commission_rate);
    }

    public function test_rollback_is_refused_before_any_change_when_general_links_exist(): void
    {
        $affiliate = User::factory()->affiliate()->create();
        ReferralLink::create(['affiliate_id' => $affiliate->id, 'product_id' => null, 'code' => 'UMUM0001']);
        $migration = require database_path('migrations/2026_11_25_000001_extend_affiliate_data_schema.php');

        try {
            $migration->down();
            $this->fail('Rollback seharusnya ditolak selama ada tautan umum.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('tautan referral umum', $e->getMessage());
        }

        // Tidak ada kolom yang sempat dihapus.
        $this->assertTrue(Schema::hasColumns('commissions', ['calculated_at']));
        $this->assertTrue(Schema::hasColumns('orders', ['affiliate_id', 'click_event_id', 'paid_at', 'cancelled_at']));
        $this->assertTrue(Schema::hasColumns('referral_clicks', ['affiliate_id', 'visitor_id', 'ip_hash', 'occurred_at']));
    }

    public function test_migration_from_empty_database_and_backfill_preserves_existing_data(): void
    {
        $tempDb = tempnam(sys_get_temp_dir(), 'afp_mig_');
        config([
            'database.connections.sqlite_migration_check' => [
                'driver' => 'sqlite',
                'database' => $tempDb,
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);

        $originalDefault = config('database.default');
        DB::setDefaultConnection('sqlite_migration_check');

        try {
            $migrator = app('migrator');
            $migrator->setConnection('sqlite_migration_check');
            $migrator->getRepository()->createRepository();

            $baseFiles = collect($migrator->getMigrationFiles(database_path('migrations')))
                ->reject(fn ($path, $name) => str_starts_with($name, '2026_11_25_'))
                ->all();

            $migrator->runPending($baseFiles);

            $affiliateId = DB::connection('sqlite_migration_check')->table('users')->insertGetId([
                'name' => 'Afi',
                'email' => 'afi-mig@contoh.test',
                'password' => 'secret',
                'role' => 'affiliate',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $customerId = DB::connection('sqlite_migration_check')->table('users')->insertGetId([
                'name' => 'Cust',
                'email' => 'cust-mig@contoh.test',
                'password' => 'secret',
                'role' => 'customer',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $productId = DB::connection('sqlite_migration_check')->table('products')->insertGetId([
                'name' => 'Produk Migrasi',
                'slug' => 'produk-migrasi',
                'price' => 75000,
                'commission_rate' => 20,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $linkId = DB::connection('sqlite_migration_check')->table('referral_links')->insertGetId([
                'affiliate_id' => $affiliateId,
                'product_id' => $productId,
                'code' => 'MIGRATE01',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $clickId = DB::connection('sqlite_migration_check')->table('referral_clicks')->insertGetId([
                'referral_link_id' => $linkId,
                'clicked_at' => now()->subDay(),
            ]);

            $orderId = DB::connection('sqlite_migration_check')->table('orders')->insertGetId([
                'invoice_number' => 'INV-MIG-1',
                'customer_id' => $customerId,
                'product_id' => $productId,
                'referral_link_id' => $linkId,
                'amount' => 75000,
                'payment_method' => 'bank_transfer',
                'status' => 'paid',
                'verified_at' => now()->subHour(),
                'created_at' => now()->subHours(2),
                'updated_at' => now()->subHour(),
            ]);

            $commissionId = DB::connection('sqlite_migration_check')->table('commissions')->insertGetId([
                'order_id' => $orderId,
                'affiliate_id' => $affiliateId,
                'rate' => 20,
                'amount' => 15000,
                'status' => 'approved',
                'created_at' => now()->subHour(),
                'updated_at' => now()->subHour(),
            ]);

            $newFiles = collect($migrator->getMigrationFiles(database_path('migrations')))
                ->filter(fn ($path, $name) => str_starts_with($name, '2026_11_25_'))
                ->all();

            $migrator->runPending($newFiles);

            $click = DB::connection('sqlite_migration_check')->table('referral_clicks')->where('id', $clickId)->first();
            $this->assertSame($affiliateId, (int) $click->affiliate_id);
            $this->assertSame($productId, (int) $click->product_id);
            $this->assertNotNull($click->occurred_at);

            $order = DB::connection('sqlite_migration_check')->table('orders')->where('id', $orderId)->first();
            $this->assertSame($affiliateId, (int) $order->affiliate_id);
            $this->assertNotNull($order->paid_at);

            $commission = DB::connection('sqlite_migration_check')->table('commissions')->where('id', $commissionId)->first();
            $this->assertNotNull($commission->calculated_at);

            $migrator->rollback([database_path('migrations')], ['step' => 1]);
            $migrator->runPending($newFiles);

            $this->assertSame($affiliateId, (int) DB::connection('sqlite_migration_check')->table('orders')->where('id', $orderId)->value('affiliate_id'));
        } finally {
            DB::purge('sqlite_migration_check');
            DB::setDefaultConnection($originalDefault);
            if (is_file($tempDb)) {
                @unlink($tempDb);
            }
        }
    }

    /**
     * @param  list<string>  $columns
     */
    private function assertHasIndexedColumn(string $table, array $columns, bool $unique = false): void
    {
        $indexes = Schema::getIndexes($table);
        $matched = collect($indexes)->contains(function (array $index) use ($columns, $unique): bool {
            $sameColumns = $index['columns'] === $columns;

            return $unique ? ($sameColumns && $index['unique']) : $sameColumns;
        });

        $this->assertTrue(
            $matched,
            sprintf('Expected %s index on %s(%s) was not found.', $unique ? 'unique' : 'standard', $table, implode(', ', $columns)),
        );
    }
}
