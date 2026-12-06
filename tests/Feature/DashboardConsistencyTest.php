<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\ReferralLink;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\FlowSampleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * T12 (PRD 6.8): angka yang dikirim ke dashboard admin (/admin/performance) dan dashboard tiap
 * afiliator (/affiliate) harus sama dengan query SQL langsung ke database.
 *
 * Query pembanding ditulis terpisah dari AffiliatePerformance: klik dihubungkan ke afiliator lewat
 * PEMILIK TAUTAN (bukan kolom referral_clicks.affiliate_id), dikelompokkan per (afiliator, tautan,
 * produk) lalu dijumlah di PHP, dan batas rentang ditulis manual dari tanggal tetap 10 Des 2026 WIB.
 */
class DashboardConsistencyTest extends TestCase
{
    use RefreshDatabase;

    /** Batas dihitung manual (inklusif, WIB) untuk "hari ini" = 10 Des 2026. */
    private const PERIODS = [
        '7 hari' => [['preset' => '7d'], '2026-12-04 00:00:00', '2026-12-10 23:59:59'],
        '30 hari' => [['preset' => '30d'], '2026-11-11 00:00:00', '2026-12-10 23:59:59'],
        '90 hari' => [['preset' => '90d'], '2026-09-12 00:00:00', '2026-12-10 23:59:59'],
        'tanggal bebas' => [['start' => '2026-11-20', 'end' => '2026-12-02'], '2026-11-20 00:00:00', '2026-12-02 23:59:59'],
    ];

    private const METRICS = ['clicks', 'purchases', 'conversion', 'revenue', 'commission', 'commission_void'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-10 10:00:00');
        mt_srand(20261210); // data demo memakai mt_rand; dikunci agar hasil bisa diulang
        $this->seed(DatabaseSeeder::class);
        $this->seed(FlowSampleSeeder::class);
        mt_srand();
        $this->addBoundaryData();
    }

    /** Klik dan pembayaran tepat di batas rentang 30 hari, serta 1 detik di luarnya. */
    private function addBoundaryData(): void
    {
        $link = ReferralLink::firstWhere('code', 'FLOWAYU1');
        foreach (['2026-11-11 00:00:00', '2026-11-10 23:59:59', '2026-12-10 23:59:59'] as $at) {
            $link->clicks()->create(['visitor_id' => 'batas-'.$at, 'occurred_at' => $at, 'clicked_at' => $at]);
        }

        $orders = DB::table('orders')->where('status', 'paid')->whereNotNull('affiliate_id')->orderBy('id')->limit(3)->pluck('id');
        foreach (['2026-11-11 00:00:00', '2026-11-10 23:59:59', '2026-12-10 23:59:59'] as $i => $at) {
            DB::table('orders')->where('id', $orders[$i])->update(['paid_at' => $at, 'verified_at' => $at]);
        }
    }

    /**
     * Hasil query langsung, dikelompokkan: total, per afiliator, per tautan, per produk tautan.
     *
     * @return array{total: array, affiliate: array, link: array, product: array}
     */
    private function expected(string $from, string $to): array
    {
        $buckets = ['total' => [], 'affiliate' => [], 'link' => [], 'product' => []];
        $add = function (array $keys, string $metric, int $value) use (&$buckets): void {
            foreach ($keys as $bucket => $key) {
                $buckets[$bucket][$key][$metric] = ($buckets[$bucket][$key][$metric] ?? 0) + $value;
            }
        };
        $keys = fn (object $r) => ['total' => 'total', 'affiliate' => $r->a, 'link' => $r->l ?? 'tanpa-tautan', 'product' => $r->p ?? 'general'];

        $clicks = DB::select(
            'SELECT rl.affiliate_id AS a, rl.id AS l, rl.product_id AS p, COUNT(*) AS n
             FROM referral_clicks rc JOIN referral_links rl ON rl.id = rc.referral_link_id
             WHERE rc.occurred_at >= ? AND rc.occurred_at <= ?
             GROUP BY rl.affiliate_id, rl.id, rl.product_id', [$from, $to]);
        foreach ($clicks as $r) {
            $add($keys($r), 'clicks', (int) $r->n);
        }

        $sales = DB::select(
            "SELECT o.affiliate_id AS a, o.referral_link_id AS l, rl.product_id AS p, COUNT(*) AS n, SUM(o.amount) AS revenue
             FROM orders o LEFT JOIN referral_links rl ON rl.id = o.referral_link_id
             WHERE o.status = 'paid' AND o.affiliate_id IS NOT NULL AND o.paid_at >= ? AND o.paid_at <= ?
             GROUP BY o.affiliate_id, o.referral_link_id, rl.product_id", [$from, $to]);
        foreach ($sales as $r) {
            $add($keys($r), 'purchases', (int) $r->n);
            $add($keys($r), 'revenue', (int) $r->revenue);
        }

        $commissions = DB::select(
            "SELECT c.affiliate_id AS a, o.referral_link_id AS l, rl.product_id AS p,
                    SUM(CASE WHEN c.status = 'approved' AND o.status = 'paid' THEN c.amount ELSE 0 END) AS active,
                    SUM(CASE WHEN c.status = 'cancelled' THEN c.amount ELSE 0 END) AS void
             FROM commissions c JOIN orders o ON o.id = c.order_id LEFT JOIN referral_links rl ON rl.id = o.referral_link_id
             WHERE o.paid_at >= ? AND o.paid_at <= ?
             GROUP BY c.affiliate_id, o.referral_link_id, rl.product_id", [$from, $to]);
        foreach ($commissions as $r) {
            $add($keys($r), 'commission', (int) $r->active);
            $add($keys($r), 'commission_void', (int) $r->void);
        }

        return $buckets;
    }

    /** Angka harapan satu kelompok; kelompok tanpa aktivitas = semua 0. Conversion dihitung ulang di sini. */
    private function numbers(array $bucket): array
    {
        $n = array_fill_keys(self::METRICS, 0);
        foreach ($bucket as $metric => $value) {
            $n[$metric] = $value;
        }
        $n['conversion'] = $n['clicks'] === 0 ? 0.0 : round($n['purchases'] * 100 / $n['clicks'], 2);

        return $n;
    }

    private function shown(array $row): array
    {
        return array_intersect_key($row, array_flip(self::METRICS)) + array_fill_keys(self::METRICS, 0);
    }

    private function assertNumbers(array $expected, array $row, string $where): void
    {
        $actual = $this->shown($row);
        ksort($actual);
        ksort($expected);
        $this->assertSame($expected, $actual, "Angka dashboard berbeda dengan query langsung: {$where}");
    }

    public function test_admin_performance_dashboard_matches_direct_queries(): void
    {
        $admin = User::firstWhere('role', UserRole::Admin);
        $affiliateCount = User::where('role', UserRole::Affiliate)->count();

        foreach (self::PERIODS as $name => [$query, $from, $to]) {
            $expected = $this->expected($from, $to);
            $view = $this->actingAs($admin)->get(route('admin.performance.index', $query))->assertOk()->viewData(...);

            $this->assertSame([$from, $to], $view('period')->bounds(), "Batas periode {$name}");
            $this->assertNumbers($this->numbers($expected['total']['total'] ?? []), $view('totals'), "{$name} / total");

            $this->assertCount($affiliateCount, $view('byAffiliate'), "{$name}: semua afiliator tampil");
            foreach ($view('byAffiliate') as $row) {
                $this->assertNumbers($this->numbers($expected['affiliate'][$row['key']] ?? []), $row, "{$name} / afiliator {$row['label']}");
            }

            $productKeys = $view('byProduct')->pluck('key')->map(fn ($k) => (string) $k)->all();
            foreach (array_keys($expected['product']) as $key) {
                $this->assertContains((string) $key, $productKeys, "{$name}: produk {$key} yang punya aktivitas tampil");
            }
            foreach ($view('byProduct') as $row) {
                $this->assertNumbers($this->numbers($expected['product'][$row['key']] ?? []), $row, "{$name} / produk {$row['label']}");
            }

            // Tidak ada aktivitas yang "hilang": jumlah baris = total, dan tidak ada order tanpa tautan.
            foreach (['byAffiliate', 'byProduct'] as $table) {
                foreach (['clicks', 'purchases', 'revenue', 'commission', 'commission_void'] as $metric) {
                    $this->assertSame($view('totals')[$metric], $view($table)->sum($metric), "{$name}: jumlah {$metric} di {$table} = total");
                }
            }
            $this->assertArrayNotHasKey('tanpa-tautan', $expected['link'], "{$name}: order beratribusi tanpa tautan");
        }
    }

    public function test_each_affiliate_dashboard_matches_direct_queries(): void
    {
        $affiliates = User::where('role', UserRole::Affiliate)->where('is_active', true)->orderBy('id')->get();
        // Dataset: 2 afiliator demo + Ayu & Bima (data alur); Citra nonaktif tidak bisa membuka dashboard.
        $this->assertCount(4, $affiliates);

        foreach (self::PERIODS as $name => [$query, $from, $to]) {
            $expected = $this->expected($from, $to);

            foreach ($affiliates as $affiliate) {
                $view = $this->actingAs($affiliate)->get(route('affiliate.dashboard', $query))->assertOk()->viewData(...);
                $where = "{$name} / {$affiliate->name}";

                $this->assertNumbers($this->numbers($expected['affiliate'][$affiliate->id] ?? []), $view('totals'), "{$where} / total");

                $ownLinks = DB::table('referral_links')->where('affiliate_id', $affiliate->id)->orderBy('id')->pluck('id')->all();
                $this->assertSame($ownLinks, $view('links')->pluck('key')->all(), "{$where}: hanya & semua tautan miliknya");
                foreach ($view('links') as $row) {
                    $this->assertNumbers($this->numbers($expected['link'][$row['key']] ?? []), $row, "{$where} / tautan {$row['link']->code}");
                }
                foreach (['clicks', 'purchases', 'commission'] as $metric) {
                    $this->assertSame($view('totals')[$metric], $view('links')->sum($metric), "{$where}: jumlah {$metric} per tautan = total");
                }
            }
        }
    }

    public function test_boundary_rows_are_counted_exactly_once(): void
    {
        // Sanity check dataset: 2 klik & 2 pembayaran tepat di batas masuk 30 hari, 1 detik di luar tidak.
        [, $from, $to] = self::PERIODS['30 hari'];
        $inside = DB::table('referral_clicks')->where('visitor_id', 'like', 'batas-%')->whereBetween('occurred_at', [$from, $to])->count();
        $this->assertSame(2, $inside);

        $ayu = User::firstWhere('email', 'ayu@flow.test');
        $expected = $this->numbers($this->expected($from, $to)['affiliate'][$ayu->id]);
        $view = $this->actingAs($ayu)->get(route('affiliate.dashboard', ['preset' => '30d']))->viewData('totals');

        $this->assertSame($expected['clicks'], $view['clicks']);
        $this->assertSame(8, $view['clicks'], '6 klik data alur + 2 klik tepat di batas');
    }
}
