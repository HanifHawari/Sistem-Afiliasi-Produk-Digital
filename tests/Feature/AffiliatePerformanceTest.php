<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Models\Product;
use App\Models\ReferralLink;
use App\Models\User;
use App\Services\Report\AffiliatePerformance;
use App\Services\Report\ReportPeriod;
use Database\Seeders\FlowSampleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * T9: rekap klik, pembelian, conversion rate (PRD 6.5b). Angka harapan dihitung manual
 * (docs/USULAN-DASHBOARD.md bagian 3–4, docblock FlowSampleSeeder).
 */
class AffiliatePerformanceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): AffiliatePerformance
    {
        return app(AffiliatePerformance::class);
    }

    /** @return array<string, list<int|float>> label => [klik, pembelian, conversion, omzet, komisi aktif, komisi batal] */
    private function numbers($rows): array
    {
        return collect($rows)->mapWithKeys(fn (array $r) => [$r['label'] => [
            $r['clicks'], $r['purchases'], $r['conversion'], $r['revenue'], $r['commission'], $r['commission_void'],
        ]])->all();
    }

    private function link(User $affiliate, ?Product $product, string $code): ReferralLink
    {
        return $affiliate->referralLinks()->create(['product_id' => $product?->id, 'code' => $code]);
    }

    private function click(ReferralLink $link, string $at): void
    {
        $link->clicks()->create(['visitor_id' => 'v-'.uniqid(), 'occurred_at' => $at, 'clicked_at' => $at]);
    }

    private function paidOrder(User $customer, Product $product, ?ReferralLink $link, string $paidAt): Order
    {
        return Order::create([
            'invoice_number' => 'INV-PERF-'.(Order::count() + 1),
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'referral_link_id' => $link?->id,
            'amount' => $product->price,
            'payment_method' => PaymentMethod::Qris,
            'status' => OrderStatus::Paid,
            'verified_at' => $paidAt,
            'paid_at' => $paidAt,
        ]);
    }

    public function test_flow_sample_numbers_per_affiliate_link_product_and_total(): void
    {
        Storage::fake('local');
        $this->seed(FlowSampleSeeder::class);
        $period = ReportPeriod::preset('30d');

        $this->assertSame([
            'Ayu' => [6, 2, 33.33, 250000, 25000, 10000],
            'Bima' => [3, 1, 33.33, 99999, 12500, 0],
            'Citra' => [1, 0, 0.0, 0, 0, 0],
        ], $this->numbers($this->service()->byAffiliate($period)));

        $this->assertSame([10, 3, 30.0, 349999, 37500, 10000], array_values(array_intersect_key(
            $this->service()->totals($period),
            array_flip(['clicks', 'purchases', 'conversion', 'revenue', 'commission', 'commission_void']),
        )));

        $ayu = User::firstWhere('email', 'ayu@flow.test');
        $this->assertSame([
            'Flow Ebook Strategi Konten' => [4, 1, 25.0, 100000, 10000, 10000],
            AffiliatePerformance::GENERAL_LINK_LABEL => [2, 1, 50.0, 150000, 15000, 0],
        ], $this->numbers($this->service()->byLink($period, $ayu->id)));
        $this->assertSame([6, 2, 33.33, 250000, 25000, 10000], array_values(array_intersect_key(
            $this->service()->totals($period, $ayu->id),
            array_flip(['clicks', 'purchases', 'conversion', 'revenue', 'commission', 'commission_void']),
        )));

        // K2: per produk TAUTAN; pembelian lewat tautan umum tidak masuk ke produk yang dibeli.
        $this->assertSame([
            AffiliatePerformance::GENERAL_LINK_LABEL => [2, 1, 50.0, 150000, 15000, 0],
            'Flow Template Kalender Konten' => [3, 1, 33.33, 99999, 12500, 0],
            'Flow Ebook Strategi Konten' => [4, 1, 25.0, 100000, 10000, 10000],
            'Flow Kelas Iklan Digital' => [1, 0, 0.0, 0, 0, 0],
        ], $this->numbers($this->service()->byProduct($period)));
    }

    public function test_period_bounds_are_inclusive_from_start_of_first_day_to_end_of_last_day(): void
    {
        $affiliate = User::factory()->affiliate()->create(['name' => 'Batas']);
        $customer = User::factory()->customer()->create();
        $product = Product::create(['name' => 'Produk Batas', 'slug' => 'produk-batas', 'price' => 100000, 'commission_rate' => 10]);
        $link = $this->link($affiliate, $product, 'BATAS001');

        $this->click($link, '2026-10-31 23:59:59'); // di luar
        $this->click($link, '2026-11-01 00:00:00'); // tepat awal
        $this->click($link, '2026-11-30 23:59:59'); // tepat akhir
        $this->click($link, '2026-12-01 00:00:00'); // di luar
        $this->paidOrder($customer, $product, $link, '2026-11-01 00:00:00');
        $this->paidOrder($customer, $product, $link, '2026-12-01 00:00:00'); // di luar

        $row = $this->service()->totals(ReportPeriod::between('2026-11-01', '2026-11-30'), $affiliate->id);

        $this->assertSame([2, 1, 50.0, 100000], [$row['clicks'], $row['purchases'], $row['conversion'], $row['revenue']]);
    }

    public function test_zero_clicks_gives_zero_conversion_and_over_100_percent_is_shown_as_is(): void
    {
        $affiliate = User::factory()->affiliate()->create();
        $customer = User::factory()->customer()->create();
        $product = Product::create(['name' => 'Produk K3', 'slug' => 'produk-k3', 'price' => 50000, 'commission_rate' => 10]);
        $link = $this->link($affiliate, $product, 'KTIGA001');

        // Klik terjadi bulan sebelumnya, pembelian di bulan November: klik 0 -> conversion 0 (bukan error).
        $this->click($link, '2026-10-20 10:00:00');
        $this->paidOrder($customer, $product, $link, '2026-11-05 10:00:00');
        $november = ReportPeriod::between('2026-11-01', '2026-11-30');
        $this->assertSame([0, 1, 0.0], array_values(array_intersect_key($this->service()->totals($november, $affiliate->id), array_flip(['clicks', 'purchases', 'conversion']))));

        // K3: 1 klik dan 2 pembelian dalam rentang -> 200% ditampilkan apa adanya.
        $this->click($link, '2026-11-06 10:00:00');
        $this->paidOrder($customer, $product, $link, '2026-11-07 10:00:00');
        $this->assertSame(200.0, $this->service()->totals($november, $affiliate->id)['conversion']);

        $this->assertSame(0.0, AffiliatePerformance::conversionRate(0, 0));
        $this->assertSame(33.33, AffiliatePerformance::conversionRate(1, 3));
        $this->assertSame(66.67, AffiliatePerformance::conversionRate(2, 3));
    }

    public function test_aggregation_runs_in_database_with_constant_number_of_queries(): void
    {
        Storage::fake('local');
        $this->seed(FlowSampleSeeder::class);
        $period = ReportPeriod::preset('30d');

        $count = function (callable $call): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $call();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $before = [
            $count(fn () => $this->service()->byAffiliate($period)),
            $count(fn () => $this->service()->byLink($period)),
            $count(fn () => $this->service()->byProduct($period)),
        ];

        // Data bertambah banyak: jumlah kueri tidak boleh ikut bertambah (tidak memuat baris satu per satu).
        $link = ReferralLink::firstWhere('code', 'FLOWBIM2');
        foreach (range(1, 40) as $n) {
            $this->click($link, now()->subMinutes($n)->toDateTimeString());
        }

        $after = [
            $count(fn () => $this->service()->byAffiliate($period)),
            $count(fn () => $this->service()->byLink($period)),
            $count(fn () => $this->service()->byProduct($period)),
        ];

        $this->assertSame($before, $after);
        // Paling banyak: 3 agregasi + 1 daftar + 2 eager load (byLink: produk & afiliator).
        $this->assertLessThanOrEqual(6, max($after));
        $this->assertSame(43, $this->service()->byAffiliate($period)->firstWhere('label', 'Bima')['clicks']);
    }

    public function test_report_period_presets_custom_range_and_previous_period(): void
    {
        $this->travelTo('2026-12-07 15:30:00');

        $seven = ReportPeriod::fromRequest(Request::create('/', 'GET', ['preset' => '7d']));
        $this->assertSame(['2026-12-01 00:00:00', '2026-12-07 23:59:59'], $seven->bounds());
        $this->assertSame(['2026-11-24 00:00:00', '2026-11-30 23:59:59'], $seven->previous()->bounds());

        $default = ReportPeriod::fromRequest(Request::create('/', 'GET', ['preset' => 'salah', 'start' => '2026-13-45']));
        $this->assertSame(['30d', '2026-11-08 00:00:00'], [$default->preset, $default->bounds()[0]]);

        $custom = ReportPeriod::fromRequest(Request::create('/', 'GET', ['start' => '2026-11-30', 'end' => '2026-11-01']));
        $this->assertSame(['custom', '2026-11-01 00:00:00', '2026-11-30 23:59:59'], [$custom->preset, ...$custom->bounds()]);
        $this->assertSame(['start' => '2026-11-01', 'end' => '2026-11-30'], $custom->query());
    }
}
