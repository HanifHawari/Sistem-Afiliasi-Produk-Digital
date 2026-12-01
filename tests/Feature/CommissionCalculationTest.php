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
use App\Services\Commission\CommissionService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommissionCalculationTest extends TestCase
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
            'name' => 'Produk Komisi', 'slug' => 'produk-komisi', 'price' => 99999, 'commission_rate' => null,
        ]);
        $this->link = $this->affiliate->referralLinks()->create([
            'product_id' => $this->product->id, 'code' => 'KOMISI01',
        ]);
    }

    private function paidOrder(array $attributes = []): Order
    {
        return Order::create(array_merge([
            'invoice_number' => 'INV-K-'.Order::count(),
            'customer_id' => $this->customer->id,
            'product_id' => $this->product->id,
            'referral_link_id' => $this->link->id,
            'amount' => 99999,
            'payment_method' => PaymentMethod::Qris,
            'status' => OrderStatus::Paid,
        ], $attributes));
    }

    public function test_product_without_rate_uses_global_default_and_stores_it(): void
    {
        $this->freezeTime();

        $commission = app(CommissionService::class)->createForOrder($this->paidOrder());

        // 99.999 x 10% = 9.999,9 -> 10.000
        $this->assertSame(10000, $commission->amount);
        $this->assertSame('10.00', $commission->rate);
        $this->assertSame(CommissionStatus::Approved, $commission->status);
        $this->assertSame($this->affiliate->id, $commission->affiliate_id);
        $this->assertSame(now()->toDateTimeString(), $commission->calculated_at->toDateTimeString());
    }

    public function test_default_rate_comes_from_config_and_product_rate_overrides_it(): void
    {
        config(['affiliate.default_commission_rate' => 7.5]);
        $service = app(CommissionService::class);

        // 99.999 x 7,5% = 7.499,925 -> 7.500
        $byDefault = $service->createForOrder($this->paidOrder());
        $this->assertSame('7.50', $byDefault->rate);
        $this->assertSame(7500, $byDefault->amount);

        $this->product->update(['commission_rate' => 40]);

        // 99.999 x 40% = 39.999,6 -> 40.000
        $byProduct = $service->createForOrder($this->paidOrder());
        $this->assertSame('40.00', $byProduct->rate);
        $this->assertSame(40000, $byProduct->amount);

        // Komisi lama tidak berubah walau rate berubah.
        $this->assertSame(7500, $byDefault->fresh()->amount);
    }

    public function test_calculating_twice_never_creates_duplicate_commission(): void
    {
        $service = app(CommissionService::class);
        $order = $this->paidOrder();

        $first = $service->createForOrder($order);
        $second = $service->createForOrder($order);

        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('commissions', 1);

        // Lapis kedua: constraint unik di database.
        $this->expectException(UniqueConstraintViolationException::class);
        Commission::create([
            'order_id' => $order->id, 'affiliate_id' => $this->affiliate->id,
            'rate' => '10.00', 'amount' => 10000, 'status' => CommissionStatus::Approved,
        ]);
    }

    public function test_order_without_affiliate_or_not_paid_gets_no_commission(): void
    {
        $service = app(CommissionService::class);

        $this->assertNull($service->createForOrder($this->paidOrder(['referral_link_id' => null])));

        foreach ([OrderStatus::Pending, OrderStatus::WaitingVerification, OrderStatus::Rejected] as $status) {
            $this->assertNull($service->createForOrder($this->paidOrder(['status' => $status])));
        }

        $this->assertDatabaseCount('commissions', 0);
    }

    public function test_order_affiliate_inconsistent_with_link_gets_no_commission(): void
    {
        $other = User::factory()->affiliate()->create();
        $order = $this->paidOrder();
        Order::whereKey($order->id)->update(['affiliate_id' => $other->id]);

        $this->assertNull(app(CommissionService::class)->createForOrder($order));
        $this->assertDatabaseCount('commissions', 0);
    }

    public function test_general_referral_link_earns_commission_for_any_product(): void
    {
        $general = $this->affiliate->referralLinks()->create(['product_id' => null, 'code' => 'UMUM0001']);

        $commission = app(CommissionService::class)->createForOrder($this->paidOrder(['referral_link_id' => $general->id]));

        $this->assertNotNull($commission);
        $this->assertSame(10000, $commission->amount);
    }

    public function test_product_commission_estimate_matches_recorded_commission(): void
    {
        $this->product->update(['commission_rate' => '12.50', 'price' => 100005]);

        $commission = app(CommissionService::class)->createForOrder($this->paidOrder(['amount' => 100005]));

        $this->assertSame(12501, $this->product->fresh()->commissionAmount());
        $this->assertSame(12501, $commission->amount);
    }
}
