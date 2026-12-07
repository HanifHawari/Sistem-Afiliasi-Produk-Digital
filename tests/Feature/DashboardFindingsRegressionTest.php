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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * T14: test regresi untuk temuan pengecekan T12 (kode T12-x ada di docs/VALIDASI.md bagian 1.5)
 * dan temuan T14-1 (docs/DECISIONS.md bagian 20).
 */
class DashboardFindingsRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function paidOrder(ReferralLink $link, User $customer, int $amount, string $paidAt, string $commissionCreatedAt, CommissionStatus $status = CommissionStatus::Approved): Order
    {
        $order = Order::create([
            'invoice_number' => 'INV-T14-'.(Order::count() + 1),
            'customer_id' => $customer->id,
            'product_id' => $link->product_id,
            'referral_link_id' => $link->id,
            'amount' => $amount,
            'payment_method' => PaymentMethod::BankTransfer,
            'status' => $status === CommissionStatus::Cancelled ? OrderStatus::Cancelled : OrderStatus::Paid,
            'paid_at' => $paidAt,
        ]);

        // created_at diisi sendiri: di afiliasi_db komisi bisa tercatat beberapa detik setelah paid_at.
        Commission::forceCreate([
            'order_id' => $order->id,
            'affiliate_id' => $link->affiliate_id,
            'rate' => 10,
            'amount' => Commission::calculateAmount($amount, 10),
            'status' => $status,
            'calculated_at' => $commissionCreatedAt,
            'created_at' => $commissionCreatedAt,
            'updated_at' => $commissionCreatedAt,
        ]);

        return $order;
    }

    public function test_t12_1_monthly_commission_card_uses_the_order_payment_date(): void
    {
        $this->travelTo('2026-12-10 10:00:00');
        $admin = User::factory()->admin()->create();
        $customer = User::factory()->customer()->create();
        $product = Product::create(['name' => 'Produk Bulanan', 'slug' => 'produk-bulanan', 'price' => 100000, 'commission_rate' => 10]);
        $link = User::factory()->affiliate()->create()->referralLinks()->create(['product_id' => $product->id, 'code' => 'BULAN01']);

        // Dibayar 30 Nov 23:59:59, komisinya tercatat 1 Des: milik November, bukan bulan ini.
        $this->paidOrder($link, $customer, 100000, '2026-11-30 23:59:59', '2026-12-01 00:00:01');
        // Dibayar tepat awal bulan: masuk.
        $this->paidOrder($link, $customer, 50000, '2026-12-01 00:00:00', '2026-12-01 00:00:00');
        // Dibayar bulan ini lalu dibatalkan: tidak masuk komisi aktif.
        $this->paidOrder($link, $customer, 20000, '2026-12-05 09:00:00', '2026-12-05 09:00:00', CommissionStatus::Cancelled);

        $performa = $this->actingAs($admin)->get(route('admin.performance.index', ['start' => '2026-12-01', 'end' => '2026-12-10']))
            ->assertOk()->viewData('totals');
        $this->assertSame(5000, $performa['commission']);

        foreach (['admin.dashboard', 'admin.orders.index'] as $route) {
            $this->actingAs($admin)->get(route($route))
                ->assertOk()
                ->assertViewHas('stats', fn (array $stats) => $stats['commission_month'] === $performa['commission']);
        }
    }

    public function test_t12_2_affiliate_admin_pages_show_conversion_with_two_decimals(): void
    {
        $admin = User::factory()->admin()->create();
        $customer = User::factory()->customer()->create();
        $affiliate = User::factory()->affiliate()->create(['name' => 'Afiliator Desimal']);
        $product = Product::create(['name' => 'Produk Desimal', 'slug' => 'produk-desimal', 'price' => 30000, 'commission_rate' => 10]);
        $link = $affiliate->referralLinks()->create(['product_id' => $product->id, 'code' => 'DESIMAL1']);

        // 1 pembelian dari 3 klik = 33,33% (rumus K6), sama dengan Performa dan dashboard afiliator.
        foreach (range(1, 3) as $i) {
            $link->clicks()->create(['affiliate_id' => $affiliate->id, 'product_id' => $product->id, 'visitor_hash' => "v{$i}", 'occurred_at' => now()->subHours($i)]);
        }
        $this->paidOrder($link, $customer, 30000, now()->toDateTimeString(), now()->toDateTimeString());

        $this->actingAs($admin)->get(route('admin.affiliates.index'))
            ->assertOk()->assertSee('konversi 33,33%')->assertDontSee('33,3%<', false);

        $this->actingAs($admin)->get(route('admin.affiliates.show', $affiliate))
            ->assertOk()->assertSee('Konversi 33,33%')->assertDontSee('33,3%<', false)
            ->assertSeeInOrder(['DESIMAL1', '3', '1', '33,33%']);

        $this->actingAs($admin)->get(route('admin.performance.index'))
            ->assertOk()->assertSeeInOrder(['Afiliator Desimal', '3', '1', '33,33%']);
    }

    public function test_t14_1_seeding_inside_tests_never_deletes_real_uploads(): void
    {
        // Penanda ditaruh langsung di folder storage asli (bukan lewat disk palsu), seperti foto profil
        // yang diunggah di lingkungan pengembangan dan tidak ada di database test.
        $sentinels = [
            storage_path('app/public/avatars/t14-penanda-'.uniqid().'.txt'),
            storage_path('app/private/payment-proofs/t14-penanda-'.uniqid().'.txt'),
        ];

        try {
            foreach ($sentinels as $file) {
                @mkdir(dirname($file), 0777, true);
                file_put_contents($file, 'jangan dihapus');
            }

            $this->seed();

            foreach ($sentinels as $file) {
                $this->assertFileExists($file, 'Seeder di dalam test menghapus file unggahan asli');
            }
        } finally {
            array_map(fn ($file) => @unlink($file), $sentinels);
        }
    }

    public function test_t12_3_link_count_labels_match_what_is_counted(): void
    {
        $admin = User::factory()->admin()->create();
        $affiliate = User::factory()->affiliate()->create();
        $product = Product::create(['name' => 'Produk Label', 'slug' => 'produk-label', 'price' => 10000]);
        $other = Product::create(['name' => 'Produk Label 2', 'slug' => 'produk-label-2', 'price' => 20000]);
        $affiliate->referralLinks()->create(['product_id' => $product->id, 'code' => 'LABEL01']);
        $affiliate->referralLinks()->create(['product_id' => null, 'code' => 'LABEL02']);
        $affiliate->referralLinks()->create(['product_id' => $other->id, 'code' => 'LABEL03', 'is_active' => false]);

        // Yang dihitung: semua tautan (produk + umum, aktif maupun tidak) = 3.
        $this->actingAs($affiliate)->get(route('affiliate.links.index'))
            ->assertOk()
            ->assertViewHas('summary', fn (array $summary) => $summary['total_links'] === 3)
            ->assertDontSee('Referral link aktif')
            ->assertSee('Semua link Anda, termasuk tautan umum');

        $this->actingAs($admin)->get(route('admin.affiliates.index'))
            ->assertOk()->assertSee('3 link referral')->assertDontSee('link produk');

        $this->actingAs($admin)->get(route('admin.affiliates.show', $affiliate))
            ->assertOk()->assertSee('3 link referral dibuat')->assertDontSee('link produk');
    }
}
