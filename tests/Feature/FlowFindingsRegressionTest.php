<?php

namespace Tests\Feature;

use App\Enums\CommissionStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Models\Product;
use App\Models\ReferralClick;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\ChecksAffiliateDataIntegrity;
use Tests\TestCase;

/**
 * T7: test regresi untuk temuan pengujian alur T6 (kode T6-x ada di docs/DECISIONS.md bagian 11).
 */
class FlowFindingsRegressionTest extends TestCase
{
    use ChecksAffiliateDataIntegrity;
    use RefreshDatabase;

    private function order(User $customer, Product $product, array $attributes = []): Order
    {
        return Order::create(array_merge([
            'invoice_number' => 'INV-REG-'.(Order::count() + 1),
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'amount' => $product->price,
            'payment_method' => PaymentMethod::Qris,
            'status' => OrderStatus::Pending,
        ], $attributes));
    }

    public function test_t6_1_to_t6_5_sample_seeder_data_follows_the_real_flow(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $this->seed();

        // T6-1, T6-2 + aturan konsistensi lain (paid_at, riwayat status bersambung, komisi sesuai rumus).
        $this->assertSame([], $this->affiliateDataViolations());

        // T6-3: setiap order beratribusi punya klik asal, dan kliknya terjadi sebelum order dibuat.
        $attributed = Order::with('clickEvent')->whereNotNull('referral_link_id')->get();
        $this->assertNotEmpty($attributed);
        foreach ($attributed as $order) {
            $this->assertNotNull($order->clickEvent, "{$order->invoice_number} tanpa klik asal");
            $this->assertTrue($order->clickEvent->occurred_at->lessThan($order->created_at), "{$order->invoice_number}: klik setelah order");
        }

        // T6-4: klik contoh mencakup rentang riwayat penjualan, dan di jendela 30 hari mana pun
        // penjualan beratribusi tiap tautan tidak melebihi kliknya (conversion <= 100%).
        $this->assertTrue(ReferralClick::min('occurred_at') <= now()->subDays(40)->toDateTimeString());
        foreach ([[60, 30], [30, 0]] as [$from, $to]) {
            $window = [now()->subDays($from), now()->subDays($to)];
            $rows = DB::table('referral_links')->select('id')
                ->selectSub(fn ($q) => $q->from('referral_clicks')->selectRaw('count(*)')->whereColumn('referral_link_id', 'referral_links.id')->whereBetween('occurred_at', $window), 'clicks')
                ->selectSub(fn ($q) => $q->from('orders')->selectRaw('count(*)')->whereColumn('referral_link_id', 'referral_links.id')->where('status', 'paid')->whereBetween('paid_at', $window), 'sales')
                ->get();
            foreach ($rows as $row) {
                $this->assertLessThanOrEqual($row->clicks, $row->sales, "tautan #{$row->id}: penjualan melebihi klik dalam jendela {$from}-{$to} hari");
            }
        }

        // T6-5: ada contoh order dibayar lalu dibatalkan, komisinya void (tidak dihapus).
        $cancelled = Order::with('commission', 'statusLogs')->where('status', OrderStatus::Cancelled)->sole();
        $this->assertSame(CommissionStatus::Cancelled, $cancelled->commission->status);
        $this->assertSame(['waiting_verification', 'paid', 'cancelled'], $cancelled->statusLogs->sortBy('id')->pluck('to_status')->map->value->values()->all());
    }

    public function test_t6_6_paid_and_cancelled_orders_always_get_their_timestamps(): void
    {
        $this->freezeTime();
        $customer = User::factory()->customer()->create();
        $product = Product::create(['name' => 'Produk', 'slug' => 'produk', 'price' => 50000, 'commission_rate' => 10]);

        $verifiedYesterday = $this->order($customer, $product, ['status' => OrderStatus::Paid, 'verified_at' => now()->subDay()]);
        $paidNow = $this->order($customer, $product, ['status' => OrderStatus::Paid]);
        $cancelled = $this->order($customer, $product, ['status' => OrderStatus::Cancelled]);

        $this->assertSame(now()->subDay()->toDateTimeString(), $verifiedYesterday->paid_at->toDateTimeString());
        $this->assertSame(now()->toDateTimeString(), $paidNow->paid_at->toDateTimeString());
        $this->assertSame(now()->toDateTimeString(), $cancelled->cancelled_at->toDateTimeString());
    }

    public function test_t6_6_backfill_migration_restores_paid_at_for_existing_orders(): void
    {
        $customer = User::factory()->customer()->create();
        $product = Product::create(['name' => 'Produk Lama', 'slug' => 'produk-lama', 'price' => 50000, 'commission_rate' => 10]);
        $paid = $this->order($customer, $product);
        $cancelled = $this->order($customer, $product);
        // Meniru data lama: diubah langsung di database tanpa model (seeder lama / sebelum T5).
        DB::table('orders')->where('id', $paid->id)->update(['status' => 'paid', 'verified_at' => '2026-11-20 10:00:00', 'paid_at' => null]);
        DB::table('orders')->where('id', $cancelled->id)->update(['status' => 'cancelled', 'cancelled_at' => null, 'updated_at' => '2026-11-21 09:00:00']);

        (require database_path('migrations/2026_12_04_000001_backfill_missing_paid_at_on_orders.php'))->up();

        $this->assertSame('2026-11-20 10:00:00', $paid->fresh()->paid_at->toDateTimeString());
        $this->assertSame('2026-11-21 09:00:00', $cancelled->fresh()->cancelled_at->toDateTimeString());
        $this->assertSame(0, Order::where('status', 'paid')->whereNull('paid_at')->count());
    }

    public function test_t6_6_sales_numbers_use_paid_at_as_the_payment_date(): void
    {
        $admin = User::factory()->admin()->create();
        $customer = User::factory()->customer()->create();
        $product = Product::create(['name' => 'Produk Bayar', 'slug' => 'produk-bayar', 'price' => 77000, 'commission_rate' => 10]);

        // Keputusan admin tercatat 2 bulan lalu, tetapi pembayarannya baru dikonfirmasi hari ini.
        $this->order($customer, $product, ['status' => OrderStatus::Paid, 'verified_at' => now()->subMonths(2), 'paid_at' => now()]);

        $this->actingAs($admin)->get(route('admin.orders.index'))
            ->assertViewHas('stats', fn (array $stats) => $stats['volume_today'] === 77000);
        $this->actingAs($admin)->get(route('admin.reports.index'))
            ->assertViewHas('summary', fn (array $summary) => $summary['revenue'] === 77000);
        $this->actingAs($admin)->get(route('admin.dashboard'))
            ->assertOk()->assertSee(rupiah(77000), false);
    }

    public function test_t6_8_order_lists_show_newest_first_when_created_in_the_same_second(): void
    {
        $this->freezeTime();
        $admin = User::factory()->admin()->create();
        $customer = User::factory()->customer()->create();
        $product = Product::create(['name' => 'Produk Urut', 'slug' => 'produk-urut', 'price' => 10000, 'commission_rate' => 10]);
        $ids = collect(range(1, 3))->map(fn () => $this->order($customer, $product)->id);

        $this->actingAs($admin)->get(route('admin.orders.index', ['status' => 'all']))
            ->assertViewHas('orders', fn ($orders) => $orders->pluck('id')->all() === $ids->reverse()->values()->all());
        $this->actingAs($customer)->get(route('shop.orders.index'))
            ->assertViewHas('orders', fn ($orders) => $orders->pluck('id')->all() === $ids->reverse()->values()->all());
    }

    public function test_t6_10_product_without_rate_shows_the_default_rate_everywhere(): void
    {
        $admin = User::factory()->admin()->create();
        $affiliate = User::factory()->affiliate()->create();
        Product::create(['name' => 'Kelas Tanpa Rate', 'slug' => 'kelas-tanpa-rate', 'price' => 150000, 'commission_rate' => null]);

        $this->actingAs($affiliate)->get(route('affiliate.products.index'))
            ->assertOk()->assertSee('Komisi 10%')->assertDontSee('Komisi 0%');
        $this->actingAs($affiliate)->get(route('affiliate.links.index'))
            ->assertOk()->assertSee('Kelas Tanpa Rate — Komisi 10% (Rp 15.000)', false);
        $this->actingAs($admin)->get(route('admin.products.index'))
            ->assertOk()
            ->assertSee('Afiliasi 10%')
            ->assertSee('(default)')
            ->assertDontSee('Afiliasi 0%')
            // Form edit terisi rate efektif, bukan 0 yang akan tersimpan sebagai komisi 0%.
            ->assertSee('\u0022commission_rate\u0022:10,', false);
    }

    public function test_t6_11_general_link_is_labeled_as_general_on_affiliate_links_page(): void
    {
        $affiliate = User::factory()->affiliate()->create();
        $affiliate->referralLinks()->create(['product_id' => null, 'code' => 'UMUMREG1']);

        $this->actingAs($affiliate)->get(route('affiliate.links.index'))
            ->assertOk()
            ->assertSee('UMUMREG1')
            ->assertSee('Tautan umum (semua produk)')
            ->assertSee('Berlaku untuk semua produk')
            ->assertDontSee('Produk Dihapus')
            ->assertDontSee('Rp 0<', false);
    }
}
