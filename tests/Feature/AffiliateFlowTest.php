<?php

namespace Tests\Feature;

use App\Enums\CommissionStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentAccountType;
use App\Enums\PaymentMethod;
use App\Models\Commission;
use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\PaymentAccount;
use App\Models\Product;
use App\Models\ReferralClick;
use App\Models\User;
use App\Services\Commission\CommissionService;
use App\Services\Referral\ReferralTracker;
use Database\Seeders\FlowSampleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Concerns\ChecksAffiliateDataIntegrity;
use Tests\TestCase;

/**
 * T6: pengujian alur klik -> atribusi -> transaksi -> status -> komisi dengan data contoh.
 */
class AffiliateFlowTest extends TestCase
{
    use ChecksAffiliateDataIntegrity;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // FlowSampleSeeder menulis file produk contoh: jangan sentuh folder storage asli.
        Storage::fake('local');
    }

    public function test_sample_data_matches_manually_computed_flow(): void
    {
        $this->seed(FlowSampleSeeder::class);

        // Klik: 5 kunjungan ke FLOWAYU1 dengan 1 duplikat dalam jendela anti-spam.
        $this->assertSame(
            ['FLOWAYU0' => 2, 'FLOWAYU1' => 4, 'FLOWBIM2' => 3, 'FLOWCIT3' => 1],
            DB::table('referral_clicks')->join('referral_links', 'referral_links.id', '=', 'referral_clicks.referral_link_id')
                ->selectRaw('referral_links.code, count(*) as total')->groupBy('referral_links.code')->orderBy('referral_links.code')
                ->pluck('total', 'code')->map(fn ($n) => (int) $n)->all(),
        );

        // Atribusi tiap order: [afiliator, kode tautan, visitor klik asal].
        $attribution = Order::with(['affiliate', 'referralLink', 'clickEvent'])->orderBy('invoice_number')->get()
            ->mapWithKeys(fn (Order $o) => [$o->invoice_number => [
                $o->affiliate?->email, $o->referralLink?->code, $o->clickEvent?->visitor_id, $o->status->value,
            ]])->all();
        $this->assertSame([
            'INV-FLOW-0001' => ['ayu@flow.test', 'FLOWAYU1', 'flow-visitor-01', 'paid'],
            'INV-FLOW-0002' => ['ayu@flow.test', 'FLOWAYU1', 'flow-visitor-02', 'cancelled'],
            'INV-FLOW-0003' => ['bima@flow.test', 'FLOWBIM2', 'flow-visitor-05', 'rejected'],
            'INV-FLOW-0004' => ['bima@flow.test', 'FLOWBIM2', 'flow-visitor-06', 'paid'],
            'INV-FLOW-0005' => ['ayu@flow.test', 'FLOWAYU0', 'flow-visitor-08', 'paid'],
            'INV-FLOW-0006' => [null, null, null, 'paid'],      // organik
            'INV-FLOW-0007' => [null, null, null, 'pending'],   // afiliator Citra nonaktif
            'INV-FLOW-0008' => [null, null, null, 'pending'],   // atribusi kedaluwarsa
        ], $attribution);

        // Komisi: [nominal, rate, status]. 99.999 x 12,5% = 12.499,875 -> 12.500; P3 tanpa rate -> default 10%.
        $this->assertSame([
            'INV-FLOW-0001' => [10000, '10.00', 'approved'],
            'INV-FLOW-0002' => [10000, '10.00', 'cancelled'],
            'INV-FLOW-0004' => [12500, '12.50', 'approved'],
            'INV-FLOW-0005' => [15000, '10.00', 'approved'],
        ], Commission::with('order')->get()->sortBy('order.invoice_number')
            ->mapWithKeys(fn (Commission $c) => [$c->order->invoice_number => [$c->amount, $c->rate, $c->status->value]])->all());

        $commissions = app(CommissionService::class);
        $ayu = User::firstWhere('email', 'ayu@flow.test');
        $bima = User::firstWhere('email', 'bima@flow.test');
        $this->assertSame(25000, $commissions->balanceFor($ayu));
        $this->assertSame(12500, $commissions->balanceFor($bima));
        $this->assertSame(10000, (int) $ayu->commissions()->where('status', CommissionStatus::Cancelled)->sum('amount'));
        $this->assertSame(0, User::firstWhere('email', 'citra@flow.test')->commissions()->count());

        // Omzet order berhasil: 100.000 + 99.999 + 150.000 + 100.000.
        $this->assertSame(449999, (int) Order::where('status', OrderStatus::Paid)->sum('amount'));

        // Riwayat status: O1 2, O2 3, O3 2, O4 1, O5 2, O6 2, O7 0, O8 0.
        $this->assertSame(12, OrderStatusLog::count());
        $this->assertSame([], $this->affiliateDataViolations());
    }

    public function test_sample_seeder_can_be_run_twice_without_duplicates(): void
    {
        $this->seed(FlowSampleSeeder::class);
        $this->seed(FlowSampleSeeder::class);

        $this->assertSame(8, Order::count());
        $this->assertSame(10, ReferralClick::count());
        $this->assertSame(4, Commission::count());
    }

    public function test_sample_paid_order_can_be_downloaded_and_missing_files_are_refilled(): void
    {
        $this->seed(FlowSampleSeeder::class);

        foreach (Product::where('slug', 'like', 'flow-%')->get() as $product) {
            Storage::disk('local')->assertExists($product->file_path);
            $this->assertStringStartsWith('%PDF-', Storage::disk('local')->get($product->file_path));
        }

        $order = Order::where('invoice_number', 'INV-FLOW-0001')->sole();
        $this->actingAs($order->customer)
            ->get(URL::temporarySignedRoute('shop.orders.download', now()->addMinutes(10), ['order' => $order]))
            ->assertOk()
            ->assertDownload();

        // Data contoh lama tanpa file: menjalankan seeder lagi melengkapinya tanpa menambah order.
        Product::where('slug', 'flow-kelas-iklan-digital')->update(['file_path' => null]);
        $this->seed(FlowSampleSeeder::class);

        $this->assertNotNull(Product::firstWhere('slug', 'flow-kelas-iklan-digital')->file_path);
        $this->assertSame(8, Order::count());
    }

    public function test_complete_http_flow_from_click_to_commission_and_cancellation(): void
    {
        Storage::put('products/files/flow.pdf', '%PDF-1.4 flow');

        $admin = User::factory()->admin()->create();
        $affiliate = User::factory()->affiliate()->create();
        $customer = User::factory()->customer()->create();
        $product = Product::create([
            'name' => 'Produk Alur', 'slug' => 'produk-alur', 'price' => 120000,
            'commission_rate' => 35, 'file_path' => 'products/files/flow.pdf',
        ]);
        PaymentAccount::create(['type' => PaymentAccountType::Qris, 'account_holder' => 'Toko', 'is_active' => true]);
        $link = $affiliate->referralLinks()->create(['product_id' => $product->id, 'code' => 'ALURHTTP1']);
        $commissions = app(CommissionService::class);

        // 1. Pengunjung membuka tautan referral: klik tercatat, cookie atribusi dibawa browser.
        $visit = $this->get('/r/ALURHTTP1')->assertRedirect(route('shop.products.show', $product));
        $this->withUnencryptedCookies(collect($visit->headers->getCookies())
            ->filter(fn ($c) => in_array($c->getName(), [ReferralTracker::COOKIE_NAME, ReferralTracker::ATTRIBUTION_COOKIE_NAME, ReferralTracker::VISITOR_COOKIE_NAME], true))
            ->mapWithKeys(fn ($c) => [$c->getName() => $c->getValue()])->all());
        $click = ReferralClick::sole();
        $this->assertSame($affiliate->id, $click->affiliate_id);

        // 2. Customer checkout: kode terisi otomatis, order pending beratribusi.
        $this->actingAs($customer)->get(route('shop.checkout', $product))->assertSee('value="ALURHTTP1"', false);
        $this->actingAs($customer)->post(route('shop.checkout.store', $product), [
            'payment_method' => PaymentMethod::Qris->value, 'referral_code' => 'ALURHTTP1',
        ])->assertSessionHasNoErrors();
        $order = Order::sole();
        $this->assertSame([OrderStatus::Pending, $affiliate->id, $link->id, $click->id],
            [$order->status, $order->affiliate_id, $order->referral_link_id, $order->click_event_id]);

        // 3. Customer mengunggah bukti bayar.
        $this->actingAs($customer)->post(route('shop.orders.proof', $order), [
            'payment_proof' => UploadedFile::fake()->image('bukti.png'),
        ])->assertRedirect(route('shop.orders.show', $order));
        $this->assertSame(OrderStatus::WaitingVerification, $order->fresh()->status);

        // 4. Admin menyetujui: komisi 35% x 120.000 = 42.000 dibuat otomatis.
        $this->actingAs($admin)->post(route('admin.orders.approve', $order))->assertSessionHas('status');
        $commission = Commission::sole();
        $this->assertSame([42000, CommissionStatus::Approved, $affiliate->id], [$commission->amount, $commission->status, $commission->affiliate_id]);
        $this->assertSame(42000, $commissions->balanceFor($affiliate));
        $download = URL::temporarySignedRoute('shop.orders.download', now()->addMinutes(10), ['order' => $order]);
        $this->actingAs($customer)->get($download)->assertOk();

        // 5. Admin membatalkan: komisi void (tidak dihapus), saldo kembali, akses unduh ditutup.
        $this->actingAs($admin)->post(route('admin.orders.cancel', $order), ['cancellation_note' => 'Refund'])->assertSessionHas('status');
        $this->assertSame(CommissionStatus::Cancelled, $commission->fresh()->status);
        $this->assertSame(0, $commissions->balanceFor($affiliate));
        $this->actingAs($customer)->get($download)->assertForbidden();

        // Jejak lengkap: pending -> waiting -> paid -> cancelled, dan data tetap konsisten.
        $this->assertSame(['waiting_verification', 'paid', 'cancelled'],
            $order->statusLogs()->reorder('id')->pluck('to_status')->map->value->all());
        $this->assertSame([], $this->affiliateDataViolations());
    }

    public function test_integrity_checker_detects_broken_data(): void
    {
        $this->seed(FlowSampleSeeder::class);

        // Rusak data secara sengaja untuk membuktikan pemeriksa benar-benar mendeteksi masalah.
        Order::where('invoice_number', 'INV-FLOW-0001')->update(['paid_at' => null]);
        Commission::whereHas('order', fn ($q) => $q->where('invoice_number', 'INV-FLOW-0004'))->update(['amount' => 12499]);
        Order::where('invoice_number', 'INV-FLOW-0006')->update(['status' => OrderStatus::Rejected]);

        $violations = $this->affiliateDataViolations();

        $this->assertContains('order INV-FLOW-0001: paid tanpa paid_at', $violations);
        $this->assertContains('order INV-FLOW-0004: nominal komisi tidak sesuai rumus', $violations);
        $this->assertContains('order INV-FLOW-0006: status akhir riwayat (paid) berbeda dari status order', $violations);
    }
}
