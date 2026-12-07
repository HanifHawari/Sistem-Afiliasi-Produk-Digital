<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Models\Product;
use App\Models\ReferralClick;
use App\Models\ReferralLink;
use App\Models\User;
use App\Services\Commission\CommissionService;
use App\Services\Referral\ReferralLinkService;
use App\Services\Referral\ReferralStatistics;
use App\Services\Referral\ReferralTracker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReferralTrackingTest extends TestCase
{
    use RefreshDatabase;

    private User $affiliate;

    private User $customer;

    private Product $product;

    private ReferralLink $link;

    protected function setUp(): void
    {
        parent::setUp();
        $this->affiliate = User::factory()->affiliate()->create();
        $this->customer = User::factory()->customer()->create();
        $this->product = Product::create([
            'name' => 'Produk Referral', 'slug' => 'produk-referral',
            'price' => 100001, 'commission_rate' => 12.5,
        ]);
        $this->link = $this->affiliate->referralLinks()->create([
            'product_id' => $this->product->id, 'code' => 'TESTREF',
        ]);
    }

    private function checkout(array $input = [], mixed $cookie = null, ?User $user = null): ?ReferralLink
    {
        $request = Request::create('/checkout', 'POST', $input, ['ref' => $cookie]);
        $request->setUserResolver(fn () => $user ?? $this->customer);

        return app(ReferralTracker::class)->resolveForCheckout($request, $this->product);
    }

    private function order(OrderStatus $status = OrderStatus::Paid, array $attributes = []): Order
    {
        return Order::create(array_merge([
            'invoice_number' => 'INV-'.Order::count(), 'customer_id' => $this->customer->id,
            'product_id' => $this->product->id, 'referral_link_id' => $this->link->id,
            'amount' => 100001, 'payment_method' => PaymentMethod::BankTransfer, 'status' => $status,
        ], $attributes));
    }

    public function test_redirect_records_metadata_and_sets_thirty_day_cookie(): void
    {
        $this->freezeTime();
        $tracker = app(ReferralTracker::class);

        $response = $this->withServerVariables([
            'REMOTE_ADDR' => '192.0.2.1',
            'HTTP_USER_AGENT' => 'Referral Browser',
            'HTTP_REFERER' => 'https://tiktok.com/@creator/video/1',
        ])->get('/r/TESTREF?utm_source=instagram');

        $response->assertRedirect(route('shop.products.show', $this->product))
            ->assertCookie('ref', 'TESTREF')
            ->assertCookie(ReferralTracker::ATTRIBUTION_COOKIE_NAME)
            ->assertCookie(ReferralTracker::VISITOR_COOKIE_NAME);

        $this->assertFalse(Schema::hasColumn('referral_clicks', 'ip_address'));

        $click = ReferralClick::sole();
        $this->assertSame($this->link->id, $click->referral_link_id);
        $this->assertSame($this->affiliate->id, $click->affiliate_id);
        $this->assertSame($this->product->id, $click->product_id);
        $this->assertNotEmpty($click->visitor_id);
        $this->assertSame($tracker->hashIp('192.0.2.1'), $click->ip_hash);
        $this->assertNotSame('192.0.2.1', $click->ip_hash);
        $this->assertSame('Referral Browser', $click->user_agent);
        $this->assertSame('https://tiktok.com/@creator/video/1', $click->referrer);
        $this->assertSame('instagram', $click->channel);
        $this->assertNotNull($click->occurred_at);

        $cookie = $tracker->makeCookie($this->link);
        $this->assertSame(now()->addDays(30)->timestamp, $cookie->getExpiresTime());
        $this->assertTrue($cookie->isHttpOnly());

        $attributionCookie = collect($response->headers->getCookies())
            ->first(fn ($c) => $c->getName() === ReferralTracker::ATTRIBUTION_COOKIE_NAME);
        $this->assertNotNull($attributionCookie);
        $this->assertTrue($attributionCookie->isHttpOnly());
        $this->assertSame(now()->addDays(30)->timestamp, $attributionCookie->getExpiresTime());
    }

    public function test_repeated_clicks_are_deduplicated_only_within_ten_minutes(): void
    {
        $this->get('/r/TESTREF?ch=tiktok');
        $this->travel(9)->minutes();
        $this->get('/r/TESTREF?ch=instagram');
        $this->assertDatabaseCount('referral_clicks', 1);

        $this->travel(2)->minutes();
        $this->get('/r/TESTREF');
        $this->assertDatabaseCount('referral_clicks', 2);
    }

    public function test_repeated_clicks_with_same_visitor_cookie_are_deduplicated_within_window(): void
    {
        $first = $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10', 'HTTP_USER_AGENT' => 'Browser A'])
            ->get('/r/TESTREF')
            ->assertRedirect();

        $visitorCookie = collect($first->headers->getCookies())
            ->first(fn ($c) => $c->getName() === ReferralTracker::VISITOR_COOKIE_NAME);
        $this->assertNotNull($visitorCookie);

        $this->travel(5)->minutes();

        $this->withUnencryptedCookie(ReferralTracker::VISITOR_COOKIE_NAME, $visitorCookie->getValue())
            ->withServerVariables(['REMOTE_ADDR' => '198.51.100.20', 'HTTP_USER_AGENT' => 'Browser B'])
            ->get('/r/TESTREF')
            ->assertRedirect();

        $this->assertDatabaseCount('referral_clicks', 1);

        $this->travel(6)->minutes();

        $this->withUnencryptedCookie(ReferralTracker::VISITOR_COOKIE_NAME, $visitorCookie->getValue())
            ->get('/r/TESTREF')
            ->assertRedirect();

        $this->assertDatabaseCount('referral_clicks', 2);
    }

    public function test_general_referral_link_redirects_to_home_and_records_click(): void
    {
        $generalLink = $this->affiliate->referralLinks()->create([
            'product_id' => null,
            'code' => 'GENAFF01',
        ]);

        $this->get('/r/GENAFF01')
            ->assertRedirect(route('shop.home'))
            ->assertCookie('ref', 'GENAFF01');

        $this->assertDatabaseHas('referral_clicks', [
            'referral_link_id' => $generalLink->id,
            'affiliate_id' => $this->affiliate->id,
            'product_id' => null,
        ]);
    }

    public function test_referral_code_generation_avoids_personal_data_and_handles_collisions(): void
    {
        $affiliate = User::factory()->affiliate()->create(['name' => 'Gibran Ardan']);
        $service = app(ReferralLinkService::class);

        $this->actingAs($affiliate)
            ->post(route('affiliate.products.generate-link', $this->product))
            ->assertRedirect();

        $generated = ReferralLink::where('affiliate_id', $affiliate->id)
            ->where('product_id', $this->product->id)
            ->firstOrFail();

        $this->assertMatchesRegularExpression('/^[A-Z0-9]{10}$/', $generated->code);
        $this->assertStringNotContainsString('GIBRAN', $generated->code);

        // Collision retry succeeds when colliding codes appear first
        $product2 = Product::create(['name' => 'Produk 2', 'slug' => 'produk-2', 'price' => 50000, 'commission_rate' => 10]);
        $sequence = ['TESTREF', $generated->code, 'UNIQCODE99'];
        $index = 0;

        $retried = $service->createOrGetForAffiliate($affiliate, $product2, function () use (&$sequence, &$index) {
            return $sequence[$index++];
        });
        $this->assertSame('UNIQCODE99', $retried->code);

        // Exhausting max attempts throws clear error
        $product3 = Product::create(['name' => 'Produk 3', 'slug' => 'produk-3', 'price' => 50000, 'commission_rate' => 10]);
        $this->expectException(\RuntimeException::class);
        $service->createOrGetForAffiliate($affiliate, $product3, fn () => 'TESTREF');
    }

    public function test_attribution_days_and_click_window_come_from_config(): void
    {
        $this->freezeTime();
        config([
            'affiliate.attribution_days' => 14,
            'affiliate.click_window_minutes' => 20,
        ]);

        $tracker = app(ReferralTracker::class);
        $this->assertSame(now()->addDays(14)->timestamp, $tracker->makeCookie($this->link)->getExpiresTime());

        $this->get('/r/TESTREF')->assertRedirect();
        $this->travel(15)->minutes();
        $this->get('/r/TESTREF')->assertRedirect();
        $this->assertDatabaseCount('referral_clicks', 1);

        $this->travel(6)->minutes();
        $this->get('/r/TESTREF')->assertRedirect();
        $this->assertDatabaseCount('referral_clicks', 2);
    }

    public function test_encrypted_cookie_is_resolved_at_checkout_and_latest_link_wins(): void
    {
        // Route khusus test untuk menyimulasikan checkout yang belum dibangun Arif.
        Route::middleware('web')->post('/test-referral-checkout', function (Request $request, ReferralTracker $tracker) {
            return response()->json(['link_id' => $tracker->resolveForCheckout($request, $this->product)?->id]);
        });
        $other = User::factory()->affiliate()->create()->referralLinks()->create([
            'product_id' => $this->product->id, 'code' => 'LATEST',
        ]);
        $this->get('/r/TESTREF')->assertCookie('ref', 'TESTREF');
        $response = $this->get('/r/LATEST');
        $response->assertCookie('ref', 'LATEST');
        $encrypted = collect($response->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === 'ref');
        $this->actingAs($this->customer)->withUnencryptedCookie('ref', $encrypted->getValue())
            ->post('/test-referral-checkout')->assertOk()->assertJson(['link_id' => $other->id]);
    }

    public function test_other_visitors_and_links_are_counted_separately(): void
    {
        $this->get('/r/TESTREF');
        $this->withServerVariables(['HTTP_USER_AGENT' => 'Other browser'])->get('/r/TESTREF');
        $other = User::factory()->affiliate()->create()->referralLinks()->create([
            'product_id' => $this->product->id, 'code' => 'OTHER',
        ]);
        $this->get('/r/'.$other->code);
        $this->assertDatabaseCount('referral_clicks', 3);
    }

    public function test_channel_is_bounded_and_malformed_query_is_safe(): void
    {
        $this->get('/r/TESTREF?ch='.str_repeat('a', 50).'&utm_source=ignored')->assertRedirect();
        $this->assertSame(str_repeat('a', 30), $this->link->clicks()->first()->channel);
        $this->travel(11)->minutes();
        $this->get('/r/TESTREF?ch[]=invalid')->assertRedirect();
        $this->assertNull($this->link->clicks()->latest('id')->first()->channel);
    }

    public function test_unknown_inactive_or_non_affiliate_links_do_not_track_or_set_cookie(): void
    {
        $this->get('/r/MISSING')->assertNotFound()->assertCookieMissing('ref');
        $this->link->update(['is_active' => false]);
        $this->get('/r/TESTREF')->assertNotFound()->assertCookieMissing('ref')->assertCookieMissing(ReferralTracker::ATTRIBUTION_COOKIE_NAME);
        $this->link->update(['is_active' => true]);
        $this->affiliate->forceFill(['is_active' => false])->save();
        $this->get('/r/TESTREF')->assertNotFound()->assertCookieMissing('ref');
        $this->affiliate->forceFill(['is_active' => true, 'role' => 'customer'])->save();
        $this->get('/r/TESTREF')->assertNotFound()->assertCookieMissing('ref');
        $this->affiliate->forceFill(['role' => 'affiliate'])->save();
        $this->product->update(['is_active' => false]);
        $this->get('/r/TESTREF')->assertNotFound()->assertCookieMissing('ref');
        $this->assertDatabaseCount('referral_clicks', 0);
    }

    public function test_checkout_uses_manual_code_then_cookie_and_rejects_invalid_manual_code(): void
    {
        $this->assertSame($this->link->id, $this->checkout(['referral_code' => ' TESTREF '], 'UNKNOWN')?->id);
        $this->assertSame($this->link->id, $this->checkout([], 'TESTREF')?->id);
        $this->assertSame($this->link->id, $this->checkout(['referral_code' => ' '], 'TESTREF')?->id);
        $this->assertNull($this->checkout(['referral_code' => 'UNKNOWN'], 'TESTREF'));
        $this->assertNull($this->checkout());
        $this->assertNull($this->checkout(['referral_code' => ['TESTREF']], 'TESTREF'));
        $this->assertNull($this->checkout([], ['TESTREF']));
        $this->assertNull($this->checkout(['referral_code' => str_repeat('a', 33)]));
    }

    public function test_checkout_rejects_self_referrals_inactive_affiliates_and_wrong_products(): void
    {
        $this->assertNull($this->checkout([], 'TESTREF', $this->affiliate));
        $this->affiliate->forceFill(['is_active' => false])->save();
        $this->assertNull($this->checkout([], 'TESTREF'));
        $this->affiliate->forceFill(['is_active' => true, 'role' => 'customer'])->save();
        $this->assertNull($this->checkout([], 'TESTREF'));
        $this->affiliate->forceFill(['role' => 'affiliate'])->save();
        $otherProduct = Product::create(['name' => 'Other', 'slug' => 'other', 'price' => 100, 'commission_rate' => 10]);
        $this->link->update(['product_id' => $otherProduct->id]);
        $this->assertNull($this->checkout([], 'TESTREF'));
        $this->link->update(['product_id' => $this->product->id]);
        $this->product->update(['is_active' => false]);
        $this->assertNull($this->checkout([], 'TESTREF'));
    }

    /**
     * @return array{link: ?ReferralLink, click_event_id: ?int}
     */
    private function attribution(array $payload, array $input = [], ?User $user = null): array
    {
        $request = Request::create('/checkout', 'POST', $input, [
            ReferralTracker::ATTRIBUTION_COOKIE_NAME => json_encode($payload),
        ]);
        $request->setUserResolver(fn () => $user ?? $this->customer);

        return app(ReferralTracker::class)->resolveAttribution($request, $this->product);
    }

    public function test_attribution_cookie_links_click_and_rejects_self_referral(): void
    {
        $click = $this->link->clicks()->create(['visitor_id' => 'visitor-12345']);
        $payload = ['referral_code' => 'TESTREF', 'click_event_id' => $click->id, 'expires_at' => now()->addDay()->timestamp];

        $this->assertSame(['link' => $this->link->id, 'click_event_id' => $click->id], [
            'link' => $this->attribution($payload)['link']?->id,
            'click_event_id' => $this->attribution($payload)['click_event_id'],
        ]);

        $this->assertSame(['link' => null, 'click_event_id' => null], $this->attribution($payload, user: $this->affiliate));
    }

    public function test_attribution_ignores_expired_foreign_click_and_mismatched_manual_code(): void
    {
        $otherLink = User::factory()->affiliate()->create()->referralLinks()->create([
            'product_id' => $this->product->id, 'code' => 'OTHERREF',
        ]);
        $foreignClick = $otherLink->clicks()->create(['visitor_id' => 'visitor-12345']);
        $ownClick = $this->link->clicks()->create(['visitor_id' => 'visitor-12345']);

        // Klik milik tautan lain tidak boleh ditautkan walau kodenya valid.
        $result = $this->attribution(['referral_code' => 'TESTREF', 'click_event_id' => $foreignClick->id, 'expires_at' => now()->addDay()->timestamp]);
        $this->assertSame($this->link->id, $result['link']?->id);
        $this->assertNull($result['click_event_id']);

        // Atribusi kedaluwarsa tidak menghasilkan apa pun.
        $this->assertSame(['link' => null, 'click_event_id' => null], $this->attribution(
            ['referral_code' => 'TESTREF', 'click_event_id' => $ownClick->id, 'expires_at' => now()->subSecond()->timestamp],
        ));

        // Kode manual berbeda dari atribusi: tautan manual dipakai, klik atribusi tidak ikut.
        $result = $this->attribution(
            ['referral_code' => 'TESTREF', 'click_event_id' => $ownClick->id, 'expires_at' => now()->addDay()->timestamp],
            ['referral_code' => 'OTHERREF'],
        );
        $this->assertSame($otherLink->id, $result['link']?->id);
        $this->assertNull($result['click_event_id']);
    }

    public function test_malformed_attribution_cookie_is_ignored_without_error(): void
    {
        $request = Request::create('/checkout', 'POST', [], [ReferralTracker::ATTRIBUTION_COOKIE_NAME => '{not-json']);
        $request->setUserResolver(fn () => $this->customer);

        $this->assertSame(['link' => null, 'click_event_id' => null], app(ReferralTracker::class)->resolveAttribution($request, $this->product));
        $this->assertSame(['link' => null, 'click_event_id' => null], $this->attribution(['referral_code' => ['TESTREF'], 'expires_at' => 'soon']));
    }

    public function test_commission_requires_persisted_paid_status_and_referral(): void
    {
        $service = app(CommissionService::class);
        foreach ([OrderStatus::Pending, OrderStatus::WaitingVerification, OrderStatus::Rejected] as $status) {
            $order = $this->order($status);
            $order->status = OrderStatus::Paid;
            $this->assertNull($service->createForOrder($order));
        }
        $this->assertNull($service->createForOrder($this->order(attributes: ['referral_link_id' => null])));
        $this->assertNull($service->createForOrder(new Order));
        $this->assertDatabaseCount('commissions', 0);
    }

    public function test_commission_rounds_and_is_idempotent_after_rate_or_affiliate_changes(): void
    {
        $service = app(CommissionService::class);
        $order = $this->order();
        $commission = $service->createForOrder($order);
        $this->assertSame(12500, $commission->amount);
        $this->assertSame('12.50', $commission->rate);
        $this->product->update(['commission_rate' => 50]);
        $this->affiliate->forceFill(['is_active' => false])->save();
        $again = $service->createForOrder($order);
        $this->assertSame($commission->id, $again->id);
        $this->assertSame(12500, $again->amount);
        $this->assertDatabaseCount('commissions', 1);
    }

    public function test_commission_uses_fresh_status_and_survives_product_deactivation_after_purchase(): void
    {
        $order = $this->order(OrderStatus::Pending);
        Order::whereKey($order->id)->update(['status' => OrderStatus::Paid]);
        $this->product->update(['is_active' => false]);
        $commission = app(CommissionService::class)->createForOrder($order);
        $this->assertNotNull($commission);
        $this->assertSame(12500, $commission->amount);
    }

    public function test_commission_rechecks_affiliate_and_prevents_self_referral(): void
    {
        $service = app(CommissionService::class);
        $order = $this->order();
        $order->load('referralLink.affiliate');
        $this->affiliate->forceFill(['is_active' => false])->save();
        $this->assertNull($service->createForOrder($order));
        $this->affiliate->forceFill(['is_active' => true, 'role' => 'customer'])->save();
        $this->assertNull($service->createForOrder($order));
        $this->affiliate->forceFill(['role' => 'affiliate'])->save();
        $order->update(['customer_id' => $this->affiliate->id]);
        $this->assertNull($service->createForOrder($order));
        $this->assertDatabaseCount('commissions', 0);
    }

    public function test_commission_rejects_product_mismatch_and_invalid_percentage(): void
    {
        $service = app(CommissionService::class);
        $other = Product::create(['name' => 'Other', 'slug' => 'other', 'price' => 100, 'commission_rate' => 10]);
        $this->assertNull($service->createForOrder($this->order(attributes: ['product_id' => $other->id])));
        $this->product->update(['commission_rate' => 101]);
        $this->assertNull($service->createForOrder($this->order()));
        $this->assertDatabaseCount('commissions', 0);
    }

    public function test_statistics_only_include_owned_links_and_paid_conversions(): void
    {
        $this->link->clicks()->createMany([
            ['clicked_at' => now()], ['clicked_at' => now()],
        ]);
        $paid = $this->order();
        $this->order(OrderStatus::Pending);
        $this->order(OrderStatus::Rejected);
        app(CommissionService::class)->createForOrder($paid);
        $otherAffiliate = User::factory()->affiliate()->create();
        $otherLink = $otherAffiliate->referralLinks()->create(['product_id' => $this->product->id, 'code' => 'OTHER']);
        $otherLink->clicks()->create(['clicked_at' => now()]);
        $this->order(attributes: ['referral_link_id' => $otherLink->id]);
        $bank = ['bank_name' => 'BCA', 'account_number' => '123', 'account_holder' => 'Affiliate'];
        $this->affiliate->withdrawals()->create($bank + ['amount' => 2000, 'status' => 'pending']);
        $this->affiliate->withdrawals()->create($bank + ['amount' => 5000, 'status' => 'rejected']);

        $stats = app(ReferralStatistics::class)->summaryFor($this->affiliate);
        $this->assertSame([
            'clicks' => 2, 'orders' => 3, 'paid_orders' => 1, 'conversion_rate' => 50.0,
            'revenue' => 100001, 'commission' => 12500, 'balance' => 10500,
        ], $stats);
        $links = app(ReferralStatistics::class)->linksFor($this->affiliate);
        $this->assertCount(1, $links);
        $this->assertSame(2, $links->first()->clicks_count);
        $this->assertSame(1, $links->first()->paid_orders_count);
        $this->assertSame(50.0, $links->first()->conversion_rate);
    }

    public function test_statistics_with_no_activity_return_zero(): void
    {
        $summary = app(ReferralStatistics::class)->summaryFor($this->affiliate);
        $this->assertSame(0.0, $summary['conversion_rate']);
        $this->assertSame(0, $summary['balance']);
        $this->assertSame(0, $summary['paid_orders']);
    }
}
