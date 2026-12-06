<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Services\Report\AffiliatePerformance;
use Database\Seeders\FlowSampleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * T10: dashboard admin "Performa Afiliasi" (PRD 6.6).
 */
class PerformanceDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(FlowSampleSeeder::class);
        $this->admin = User::firstWhere('email', 'admin@flow.test');
    }

    public function test_only_admin_can_open_the_performance_dashboard(): void
    {
        $this->get(route('admin.performance.index'))->assertRedirect(route('login'));

        foreach (['ayu@flow.test', 'kirana@flow.test'] as $email) {
            $this->actingAs(User::firstWhere('email', $email))
                ->get(route('admin.performance.index'))
                ->assertForbidden();
        }

        $this->actingAs($this->admin)->get(route('admin.performance.index'))->assertOk();
    }

    public function test_cards_and_tables_show_the_manually_computed_numbers(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.performance.index'));

        $response->assertOk()
            ->assertViewHas('totals', fn (array $t) => [$t['clicks'], $t['purchases'], $t['conversion'], $t['commission'], $t['commission_void']] === [10, 3, 30.0, 37500, 10000])
            ->assertViewHas('byAffiliate', fn ($rows) => $rows->pluck('label')->all() === ['Ayu', 'Bima', 'Citra'])
            ->assertSee('30,00%')
            ->assertSee(rupiah(37500), false)
            ->assertSee('33,33%')
            ->assertSeeInOrder(['Per Afiliator', 'Ayu', 'Bima', 'Citra', 'Nonaktif', 'Total', 'Per Produk', AffiliatePerformance::GENERAL_LINK_LABEL])
            // Menu samping menandai halaman aktif.
            ->assertSee('aria-current="page"', false)
            ->assertSee('Performa Afiliasi');
    }

    public function test_period_filter_supports_presets_and_custom_range(): void
    {
        $this->actingAs($this->admin)->get(route('admin.performance.index', ['preset' => '7d']))
            ->assertOk()
            ->assertViewHas('period', fn ($period) => $period->preset === '7d')
            ->assertViewHas('totals', fn (array $t) => $t['clicks'] === 10);

        // Rentang tanpa data: semua nol, conversion 0 tanpa error, pembanding kosong.
        $this->actingAs($this->admin)->get(route('admin.performance.index', ['start' => '2020-01-01', 'end' => '2020-01-31']))
            ->assertOk()
            ->assertViewHas('period', fn ($period) => $period->preset === 'custom')
            ->assertViewHas('totals', fn (array $t) => [$t['clicks'], $t['purchases'], $t['conversion']] === [0, 0, 0.0])
            ->assertSee('Tanggal bebas')
            ->assertSee('Belum ada data pembanding');

        // Input tidak valid tidak membuat error: kembali ke default 30 hari.
        $this->actingAs($this->admin)->get(route('admin.performance.index', ['start' => '2026-99-99', 'end' => ['x'], 'preset' => ['y']]))
            ->assertOk()
            ->assertViewHas('period', fn ($period) => $period->preset === '30d');
    }
}
