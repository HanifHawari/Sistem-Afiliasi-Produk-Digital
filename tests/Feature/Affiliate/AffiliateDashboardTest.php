<?php

namespace Tests\Feature\Affiliate;

use App\Models\User;
use Database\Seeders\FlowSampleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * T11: dashboard afiliator (PRD 6.7) — hanya data milik afiliator yang login.
 */
class AffiliateDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $ayu;

    private User $bima;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(FlowSampleSeeder::class);
        $this->ayu = User::firstWhere('email', 'ayu@flow.test');
        $this->bima = User::firstWhere('email', 'bima@flow.test');
    }

    public function test_affiliate_sees_own_numbers_links_and_sales(): void
    {
        $this->actingAs($this->ayu)->get(route('affiliate.dashboard'))
            ->assertOk()
            ->assertViewHas('totals', fn (array $t) => [$t['clicks'], $t['purchases'], $t['conversion'], $t['commission'], $t['commission_void']] === [6, 2, 33.33, 25000, 10000])
            ->assertViewHas('links', fn ($rows) => $rows->pluck('link.code')->all() === ['FLOWAYU1', 'FLOWAYU0'])
            ->assertViewHas('balance', 25000)
            ->assertViewHas('recentSales', fn ($orders) => $orders->pluck('invoice_number')->sort()->values()->all() === ['INV-FLOW-0001', 'INV-FLOW-0005'])
            ->assertSee('33,33%')
            ->assertSee('Tautan umum (semua produk)')
            ->assertSee('Saldo siap cair');
    }

    public function test_affiliate_cannot_read_another_affiliates_data_by_manipulating_parameters(): void
    {
        // Parameter yang mencoba menunjuk Bima diabaikan: angka tetap milik Ayu.
        $response = $this->actingAs($this->ayu)->get(route('affiliate.dashboard', [
            'affiliate_id' => $this->bima->id,
            'affiliate' => $this->bima->id,
            'user_id' => $this->bima->id,
            'id' => $this->bima->id,
        ]));

        $response->assertOk()
            ->assertViewHas('totals', fn (array $t) => $t['clicks'] === 6 && $t['commission'] === 25000)
            ->assertDontSee('FLOWBIM2')
            ->assertDontSee('INV-FLOW-0004')
            ->assertDontSee('bima@flow.test');

        // Bima juga hanya melihat datanya sendiri.
        $this->actingAs($this->bima)->get(route('affiliate.dashboard'))
            ->assertOk()
            ->assertViewHas('totals', fn (array $t) => [$t['clicks'], $t['purchases'], $t['commission']] === [3, 1, 12500])
            ->assertSee('FLOWBIM2')
            ->assertDontSee('FLOWAYU1')
            ->assertDontSee('INV-FLOW-0001');

        // Halaman data admin (rekap semua afiliator & detail afiliator lain) tertutup bagi afiliator.
        $this->actingAs($this->ayu)->get(route('admin.performance.index'))->assertForbidden();
        $this->actingAs($this->ayu)->get(route('admin.affiliates.show', $this->bima))->assertForbidden();
    }

    public function test_period_filter_changes_stats_but_not_the_all_time_balance(): void
    {
        $this->actingAs($this->ayu)->get(route('affiliate.dashboard', ['start' => '2020-01-01', 'end' => '2020-01-31']))
            ->assertOk()
            ->assertViewHas('totals', fn (array $t) => [$t['clicks'], $t['purchases'], $t['conversion'], $t['commission']] === [0, 0, 0.0, 0])
            ->assertViewHas('balance', 25000)
            ->assertSee('Tanggal bebas');

        $this->actingAs($this->ayu)->get(route('affiliate.dashboard', ['preset' => '7d']))
            ->assertOk()
            ->assertViewHas('period', fn ($period) => $period->preset === '7d')
            ->assertViewHas('totals', fn (array $t) => $t['clicks'] === 6);
    }

    public function test_new_affiliate_without_links_sees_zeros_and_empty_state(): void
    {
        $fresh = User::factory()->affiliate()->create();

        $this->actingAs($fresh)->get(route('affiliate.dashboard'))
            ->assertOk()
            ->assertViewHas('totals', fn (array $t) => [$t['clicks'], $t['purchases'], $t['conversion'], $t['commission'], $t['commission_void']] === [0, 0, 0.0, 0, 0])
            ->assertViewHas('links', fn ($rows) => $rows->isEmpty())
            ->assertViewHas('balance', 0)
            ->assertSee('Belum ada tautan referral')
            ->assertSee('0,00%')
            ->assertDontSee('FLOWAYU1');
    }

    public function test_non_affiliates_cannot_open_the_affiliate_dashboard(): void
    {
        $this->get(route('affiliate.dashboard'))->assertRedirect(route('login'));
        $this->actingAs(User::firstWhere('email', 'kirana@flow.test'))->get(route('affiliate.dashboard'))->assertForbidden();
        $this->actingAs(User::firstWhere('email', 'admin@flow.test'))->get(route('affiliate.dashboard'))->assertForbidden();
    }
}
