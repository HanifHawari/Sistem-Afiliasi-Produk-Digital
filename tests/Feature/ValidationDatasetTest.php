<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\ReferralClick;
use App\Models\User;
use Database\Seeders\ValidationDatasetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * T13 (PRD 6.8): keluaran sistem untuk dataset uji (database/seeders/data/validation-dataset.json)
 * dibandingkan dengan jawaban yang dihitung manual (tests/Fixtures/validation-expected.json).
 *
 * Laporan perbandingan untuk docs/VALIDASI.md dapat ditulis dengan:
 *   VALIDATION_REPORT=path/laporan.jsonl php vendor/bin/phpunit --filter ValidationDatasetTest
 */
class ValidationDatasetTest extends TestCase
{
    use RefreshDatabase;

    private const METRICS = ['clicks', 'purchases', 'conversion', 'revenue', 'commission', 'commission_void'];

    private array $expected;

    protected function setUp(): void
    {
        parent::setUp();
        $this->expected = json_decode((string) file_get_contents(base_path('tests/Fixtures/validation-expected.json')), true, flags: JSON_THROW_ON_ERROR);

        // Jawaban manual mengandaikan rate default 10% dan "hari ini" 11 Des 2026.
        config(['affiliate.default_commission_rate' => $this->expected['default_commission_rate']]);
        $this->travelTo($this->expected['today']);
        $this->seed(ValidationDatasetSeeder::class);
    }

    private function user(string $key): User
    {
        return User::firstWhere('email', "{$key}@validasi.test");
    }

    /** Catat baris perbandingan (hanya bila VALIDATION_REPORT diisi) untuk tabel di docs/VALIDASI.md. */
    private function report(string $section, string $period, string $row, array $manual, array $system): void
    {
        if ($file = getenv('VALIDATION_REPORT')) {
            file_put_contents($file, json_encode(compact('section', 'period', 'row', 'manual', 'system'), JSON_PRESERVE_ZERO_FRACTION)."\n", FILE_APPEND);
        }
    }

    private function assertRow(array $manual, array $row, string $section, string $period, string $name): void
    {
        $system = array_map(fn ($metric) => $row[$metric], self::METRICS);
        $this->report($section, $period, $name, $manual, $system);
        $this->assertSame($manual, $system, "{$period} / {$section} / {$name}: [klik, pembelian, conversion, omzet, komisi aktif, komisi batal]");
    }

    public function test_dataset_is_built_through_the_real_flow(): void
    {
        $counts = $this->expected['counts'];

        $this->assertSame($counts['clicks'], ReferralClick::count(), '15 kunjungan, 1 duplikat < 10 menit');
        $this->assertSame($counts['orders'], Order::count());
        $this->assertSame($counts['commissions'], Order::has('commission')->count());
    }

    public function test_commission_per_order_matches_manual_calculation(): void
    {
        foreach ($this->expected['orders'] as $key => $manual) {
            $order = Order::with(['commission', 'referralLink'])
                ->firstWhere('invoice_number', 'INV-VAL-'.str_pad(substr($key, 1), 4, '0', STR_PAD_LEFT));

            $system = [
                'status' => $order->status->value,
                'link' => $order->referralLink?->code,
                'commission' => $order->commission?->amount,
                'rate' => $order->commission?->rate,
                'commission_status' => $order->commission?->status->value,
            ];
            $wanted = array_intersect_key($manual, $system) + ['rate' => null, 'commission_status' => null];
            ksort($system);
            ksort($wanted);

            if ($file = getenv('VALIDATION_REPORT')) {
                file_put_contents($file, json_encode(['section' => 'order', 'row' => $key, 'manual' => $wanted, 'system' => $system], JSON_PRESERVE_ZERO_FRACTION)."\n", FILE_APPEND);
            }
            $this->assertSame($wanted, $system, "Order {$key}");
        }
    }

    public function test_recap_per_period_matches_manual_calculation(): void
    {
        $admin = $this->user('admin');
        $products = Product::pluck('id', 'slug');
        $productKey = fn ($key) => $key === 'general' ? 'general' : $products['validasi-'.[
            'P1' => 'ebook-a', 'P2' => 'template-b', 'P3' => 'kelas-c', 'P4' => 'preset-d', 'P5' => 'audio-e',
        ][$key]];

        foreach ($this->expected['periods'] as $period => $manual) {
            $view = $this->actingAs($admin)->get(route('admin.performance.index', $manual['query']))->assertOk()->viewData(...);

            $this->assertRow($manual['total'], $view('totals'), 'admin: total', $period, 'Total');

            $byAffiliate = $view('byAffiliate')->keyBy(fn ($row) => strtok($row['affiliate']->email, '@'));
            $this->assertEqualsCanonicalizing(array_keys($manual['affiliates']), $byAffiliate->keys()->all());
            foreach ($manual['affiliates'] as $key => $numbers) {
                $this->assertRow($numbers, $byAffiliate[$key], 'admin: per afiliator', $period, $key);
            }

            $byProduct = $view('byProduct')->keyBy('key');
            $this->assertCount(count($manual['products']), $byProduct, "{$period}: P3 tanpa tautan tidak punya baris (K2)");
            foreach ($manual['products'] as $key => $numbers) {
                $this->assertRow($numbers, $byProduct[$productKey($key)], 'admin: per produk', $period, $key);
            }

            foreach ($manual['affiliates'] as $key => $numbers) {
                $dashboard = $this->actingAs($this->user($key))->get(route('affiliate.dashboard', $manual['query']))->assertOk()->viewData(...);
                $this->assertRow($numbers, $dashboard('totals'), 'afiliator: total', $period, $key);

                foreach ($dashboard('links') as $row) {
                    $this->assertRow($manual['links'][$row['link']->code], $row, 'afiliator: per tautan', $period, $row['link']->code);
                }
            }
        }
    }

    public function test_balance_matches_manual_calculation(): void
    {
        foreach ($this->expected['balances'] as $key => $balance) {
            $system = $this->actingAs($this->user($key))->get(route('affiliate.dashboard'))->assertOk()->viewData('balance');
            $this->report('saldo', 'sepanjang waktu', $key, [$balance], [$system]);
            $this->assertSame($balance, $system, "Saldo {$key}");
        }
    }

    public function test_pages_show_the_manual_numbers_formatted(): void
    {
        // 1-11 Des: conversion > 100% (Bela 2 pembelian / 1 klik), klik 0 dengan pembelian (Dewi) = 0,00%.
        $this->actingAs($this->user('admin'))->get(route('admin.performance.index', ['start' => '2026-12-01', 'end' => '2026-12-11']))
            ->assertOk()
            ->assertSeeInOrder(['Bela Validasi', '200,00%', 'Rp'."\u{00A0}".'14.001'])
            ->assertSee('Rp'."\u{00A0}".'35.501')
            ->assertSee('62,50%');

        $this->actingAs($this->user('dewi'))->get(route('affiliate.dashboard', ['start' => '2026-12-01', 'end' => '2026-12-11']))
            ->assertOk()
            ->assertSeeInOrder(['VALDEW1', '0', '1', '0,00%', 'Rp'."\u{00A0}".'10.000']);
    }
}
