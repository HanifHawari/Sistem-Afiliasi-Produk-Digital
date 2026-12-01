<?php

namespace Tests\Feature\Shop;

use App\Enums\OrderStatus;
use App\Enums\PaymentAccountType;
use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\Product;
use App\Models\ReferralClick;
use App\Models\ReferralLink;
use App\Models\User;
use App\Services\Referral\ReferralTracker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class StorefrontCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private User $otherCustomer;

    private User $affiliate;

    private Product $product;

    private Product $otherProduct;

    private PaymentAccount $qrisAccount;

    private PaymentAccount $bankAccount;

    private ReferralLink $validReferral;

    private ReferralLink $otherProductReferral;

    protected function setUp(): void
    {
        parent::setUp();

        $this->customer = User::factory()->customer()->create();
        $this->otherCustomer = User::factory()->customer()->create();
        $this->affiliate = User::factory()->affiliate()->create();

        $this->product = Product::create([
            'name' => 'Mastering TikTok Affiliate',
            'slug' => 'mastering-tiktok-affiliate',
            'category' => 'E-Course',
            'description' => 'Panduan lengkap TikTok Affiliate.',
            'price' => 150000,
            'commission_rate' => 40,
            'file_path' => 'products/files/mastering-tiktok.pdf',
            'is_active' => true,
        ]);

        $this->otherProduct = Product::create([
            'name' => 'Template Notion Freelancer',
            'slug' => 'template-notion-freelancer',
            'category' => 'Template',
            'price' => 99000,
            'commission_rate' => 50,
            'is_active' => true,
        ]);

        $this->qrisAccount = PaymentAccount::create([
            'type' => PaymentAccountType::Qris,
            'account_holder' => 'Afiliasi Produk Digital',
            'is_active' => true,
        ]);

        $this->bankAccount = PaymentAccount::create([
            'type' => PaymentAccountType::Bank,
            'bank_name' => 'BCA',
            'account_number' => '8091129900',
            'account_holder' => 'PT Afiliasi Produk Digital',
            'is_active' => true,
        ]);

        $this->validReferral = $this->affiliate->referralLinks()->create([
            'product_id' => $this->product->id,
            'code' => 'BUDI1',
        ]);

        $this->otherProductReferral = $this->affiliate->referralLinks()->create([
            'product_id' => $this->otherProduct->id,
            'code' => 'BUDI2',
        ]);
    }

    public function test_checkout_creates_pending_order_with_product_price_snapshot(): void
    {
        $response = $this->actingAs($this->customer)
            ->post(route('shop.checkout.store', $this->product), [
                'payment_method' => PaymentMethod::Qris->value,
            ]);

        $order = Order::first();

        $this->assertNotNull($order);
        $response->assertRedirect(route('shop.orders.pay', $order));
        $this->assertSame($this->customer->id, $order->customer_id);
        $this->assertSame($this->product->id, $order->product_id);
        $this->assertSame(150000, $order->amount);
        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertSame(PaymentMethod::Qris, $order->payment_method);
        $this->assertSame($this->qrisAccount->id, $order->payment_account_id);
        $this->assertMatchesRegularExpression('/^INV-\d{8}-[A-Z0-9]{4}$/', $order->invoice_number);
    }

    public function test_valid_referral_is_attached_while_other_product_or_self_referral_is_ignored(): void
    {
        // 1. Referral valid untuk produk yang sama -> terisi
        $this->actingAs($this->customer)
            ->post(route('shop.checkout.store', $this->product), [
                'payment_method' => PaymentMethod::Qris->value,
                'referral_code' => $this->validReferral->code,
            ])
            ->assertSessionHasNoErrors();

        $orderWithValidRef = Order::sole();
        $this->assertSame($this->validReferral->id, $orderWithValidRef->referral_link_id);

        Order::query()->delete();

        // 2. Referral milik produk lain -> diabaikan diam-diam tanpa error
        $this->actingAs($this->customer)
            ->post(route('shop.checkout.store', $this->product), [
                'payment_method' => PaymentMethod::Qris->value,
                'referral_code' => $this->otherProductReferral->code,
            ])
            ->assertSessionHasNoErrors();

        $orderWithOtherProductRef = Order::sole();
        $this->assertNull($orderWithOtherProductRef->referral_link_id);

        Order::query()->delete();

        // 3. Referral milik diri sendiri (self-referral) -> diabaikan diam-diam tanpa error
        $selfReferral = $this->customer->referralLinks()->create([
            'product_id' => $this->product->id,
            'code' => 'SELF123',
        ]);

        $this->actingAs($this->customer)
            ->post(route('shop.checkout.store', $this->product), [
                'payment_method' => PaymentMethod::Qris->value,
                'referral_code' => $selfReferral->code,
            ])
            ->assertSessionHasNoErrors();

        // 4. Referral milik afiliator nonaktif -> diabaikan diam-diam tanpa error
        Order::query()->delete();
        $this->affiliate->forceFill(['is_active' => false])->save();

        $this->actingAs($this->customer)
            ->post(route('shop.checkout.store', $this->product), [
                'payment_method' => PaymentMethod::Qris->value,
                'referral_code' => $this->validReferral->code,
            ])
            ->assertSessionHasNoErrors();

        $orderWithInactiveAffiliateRef = Order::sole();
        $this->assertNull($orderWithInactiveAffiliateRef->referral_link_id);
    }

    /**
     * Kunjungi tautan referral dan kirim cookie atribusinya pada request berikutnya, seperti browser.
     */
    private function visitReferral(string $code): void
    {
        $response = $this->get('/r/'.$code)->assertRedirect();

        $cookies = collect($response->headers->getCookies())
            ->filter(fn ($cookie) => in_array($cookie->getName(), [
                ReferralTracker::COOKIE_NAME,
                ReferralTracker::ATTRIBUTION_COOKIE_NAME,
                ReferralTracker::VISITOR_COOKIE_NAME,
            ], true))
            ->mapWithKeys(fn ($cookie) => [$cookie->getName() => $cookie->getValue()])
            ->all();

        $this->withUnencryptedCookies($cookies);
    }

    private function checkoutAsCustomer(array $input = []): void
    {
        $this->actingAs($this->customer)
            ->post(route('shop.checkout.store', $this->product), array_merge([
                'payment_method' => PaymentMethod::Qris->value,
            ], $input))
            ->assertSessionHasNoErrors()
            ->assertRedirect();
    }

    public function test_order_from_referral_click_stores_affiliate_link_and_click(): void
    {
        $this->visitReferral($this->validReferral->code);
        $click = ReferralClick::sole();

        $this->checkoutAsCustomer();

        $order = Order::sole();
        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertSame($this->affiliate->id, $order->affiliate_id);
        $this->assertSame($this->validReferral->id, $order->referral_link_id);
        $this->assertSame($click->id, $order->click_event_id);

        // Jejak order -> klik -> tautan -> afiliator harus utuh.
        $this->assertSame($this->affiliate->id, $order->clickEvent->referralLink->affiliate->id);
        $this->assertSame($this->affiliate->id, $order->affiliate->id);
    }

    public function test_prefilled_referral_code_on_checkout_form_keeps_origin_click(): void
    {
        $this->visitReferral($this->validReferral->code);

        $this->actingAs($this->customer)
            ->get(route('shop.checkout', $this->product))
            ->assertOk()
            ->assertSee('value="'.$this->validReferral->code.'"', false);

        $this->checkoutAsCustomer(['referral_code' => $this->validReferral->code]);

        $order = Order::sole();
        $this->assertSame($this->affiliate->id, $order->affiliate_id);
        $this->assertSame(ReferralClick::sole()->id, $order->click_event_id);
    }

    public function test_expired_attribution_creates_organic_order_and_is_not_prefilled(): void
    {
        $this->visitReferral($this->validReferral->code);
        $this->travel(31)->days();

        $this->actingAs($this->customer)
            ->get(route('shop.checkout', $this->product))
            ->assertOk()
            ->assertDontSee('value="'.$this->validReferral->code.'"', false);

        $this->checkoutAsCustomer();

        $order = Order::sole();
        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertNull($order->affiliate_id);
        $this->assertNull($order->referral_link_id);
        $this->assertNull($order->click_event_id);
    }

    public function test_attribution_still_valid_just_before_expiry(): void
    {
        $this->visitReferral($this->validReferral->code);
        $this->travel(29)->days();

        $this->checkoutAsCustomer();

        $this->assertSame($this->affiliate->id, Order::sole()->affiliate_id);
    }

    public function test_order_without_attribution_is_organic_and_pending(): void
    {
        $this->checkoutAsCustomer();

        $order = Order::sole();
        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertNull($order->affiliate_id);
        $this->assertNull($order->referral_link_id);
        $this->assertNull($order->click_event_id);
    }

    public function test_last_click_wins_and_updates_reused_pending_order(): void
    {
        $this->visitReferral($this->validReferral->code);
        $this->checkoutAsCustomer();
        $this->assertSame($this->affiliate->id, Order::sole()->affiliate_id);

        $secondAffiliate = User::factory()->affiliate()->create();
        $secondLink = $secondAffiliate->referralLinks()->create([
            'product_id' => $this->product->id,
            'code' => 'LATEST01',
        ]);

        $this->visitReferral($secondLink->code);
        $secondClick = ReferralClick::where('referral_link_id', $secondLink->id)->sole();
        $this->checkoutAsCustomer();

        $order = Order::sole();
        $this->assertSame($secondAffiliate->id, $order->affiliate_id);
        $this->assertSame($secondLink->id, $order->referral_link_id);
        $this->assertSame($secondClick->id, $order->click_event_id);
    }

    public function test_affiliate_or_link_deactivated_after_click_is_not_attributed(): void
    {
        $this->visitReferral($this->validReferral->code);
        $this->affiliate->forceFill(['is_active' => false])->save();

        $this->checkoutAsCustomer();
        $this->assertNull(Order::sole()->affiliate_id);

        Order::query()->delete();
        $this->affiliate->forceFill(['is_active' => true])->save();
        $this->validReferral->update(['is_active' => false]);

        $this->checkoutAsCustomer();
        $order = Order::sole();
        $this->assertNull($order->affiliate_id);
        $this->assertNull($order->click_event_id);
    }

    public function test_general_referral_link_attributes_order_for_any_product(): void
    {
        $generalLink = $this->affiliate->referralLinks()->create([
            'product_id' => null,
            'code' => 'GENERAL01',
        ]);

        $this->visitReferral($generalLink->code);
        $this->checkoutAsCustomer();

        $order = Order::sole();
        $this->assertSame($this->affiliate->id, $order->affiliate_id);
        $this->assertSame($generalLink->id, $order->referral_link_id);
        $this->assertSame(ReferralClick::sole()->id, $order->click_event_id);
    }

    public function test_order_affiliate_follows_referral_link_on_every_save(): void
    {
        $order = Order::create([
            'invoice_number' => 'INV-SYNC-1',
            'customer_id' => $this->customer->id,
            'product_id' => $this->product->id,
            'referral_link_id' => $this->validReferral->id,
            'amount' => 150000,
            'payment_method' => PaymentMethod::Qris,
            'status' => OrderStatus::Pending,
        ]);
        $this->assertSame($this->affiliate->id, $order->affiliate_id);

        $order->update(['referral_link_id' => null]);
        $this->assertNull($order->fresh()->affiliate_id);
    }

    public function test_array_query_and_input_parameters_do_not_cause_500_error(): void
    {
        $this->get('/?q[]=x')->assertOk();
        $this->get('/products?q[]=x&category[]=x')->assertOk();

        $this->actingAs($this->customer)
            ->post(route('shop.checkout.store', $this->product), [
                'payment_method' => PaymentMethod::Qris->value,
                'referral_code' => ['x'],
            ])
            ->assertSessionHasNoErrors();

        $order = Order::sole();
        $this->assertNull($order->referral_link_id);
    }

    public function test_reused_pending_order_updates_amount_when_product_price_changes(): void
    {
        $this->actingAs($this->customer)
            ->post(route('shop.checkout.store', $this->product), [
                'payment_method' => PaymentMethod::Qris->value,
            ]);

        $order = Order::sole();
        $this->assertSame(150000, $order->amount);

        // Admin menaikkan harga produk menjadi Rp 200.000
        $this->product->update(['price' => 200000]);

        $this->actingAs($this->customer)
            ->post(route('shop.checkout.store', $this->product), [
                'payment_method' => PaymentMethod::BankTransfer->value,
                'payment_account_id' => $this->bankAccount->id,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Order::count());
        $order->refresh();
        $this->assertSame(200000, $order->amount);
        $this->assertSame(PaymentMethod::BankTransfer, $order->payment_method);
    }

    public function test_other_customer_cannot_access_someone_elses_order(): void
    {
        Storage::fake('local');

        $order = Order::create([
            'invoice_number' => 'INV-20261105-ABCD',
            'customer_id' => $this->customer->id,
            'product_id' => $this->product->id,
            'amount' => $this->product->price,
            'payment_method' => PaymentMethod::Qris,
            'payment_account_id' => $this->qrisAccount->id,
            'status' => OrderStatus::Pending,
        ]);

        $showResponse = $this->actingAs($this->otherCustomer)
            ->get(route('shop.orders.show', $order));
        $this->assertContains($showResponse->getStatusCode(), [403, 404]);

        $payResponse = $this->actingAs($this->otherCustomer)
            ->get(route('shop.orders.pay', $order));
        $this->assertContains($payResponse->getStatusCode(), [403, 404]);

        $proofResponse = $this->actingAs($this->otherCustomer)
            ->post(route('shop.orders.proof', $order), [
                'payment_proof' => UploadedFile::fake()->image('bukti.jpg'),
            ]);
        $this->assertContains($proofResponse->getStatusCode(), [403, 404]);

        $signedDownloadUrl = URL::temporarySignedRoute('shop.orders.download', now()->addMinutes(10), ['order' => $order]);
        $downloadResponse = $this->actingAs($this->otherCustomer)->get($signedDownloadUrl);
        $this->assertContains($downloadResponse->getStatusCode(), [403, 404]);
    }

    public function test_upload_proof_rejects_exe_and_files_larger_than_2mb(): void
    {
        Storage::fake('local');

        $order = Order::create([
            'invoice_number' => 'INV-20261105-EFGH',
            'customer_id' => $this->customer->id,
            'product_id' => $this->product->id,
            'amount' => $this->product->price,
            'payment_method' => PaymentMethod::BankTransfer,
            'payment_account_id' => $this->bankAccount->id,
            'status' => OrderStatus::Pending,
        ]);

        // 1. Menolak file .exe
        $exeFile = UploadedFile::fake()->create('malware.exe', 200, 'application/x-msdownload');

        $this->actingAs($this->customer)
            ->from(route('shop.orders.pay', $order))
            ->post(route('shop.orders.proof', $order), [
                'payment_proof' => $exeFile,
            ])
            ->assertSessionHasErrors('payment_proof');

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
        $this->assertNull($order->fresh()->payment_proof);

        // 2. Menolak file > 2MB (misal 2500 KB)
        $largeFile = UploadedFile::fake()->image('bukti-besar.png')->size(2500);

        $this->actingAs($this->customer)
            ->from(route('shop.orders.pay', $order))
            ->post(route('shop.orders.proof', $order), [
                'payment_proof' => $largeFile,
            ])
            ->assertSessionHasErrors('payment_proof');

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
        $this->assertNull($order->fresh()->payment_proof);

        // 3. Menerima file valid (<= 2MB, jpg/png/pdf) dan mengubah status ke waiting_verification
        $validFile = UploadedFile::fake()->image('bukti-valid.jpg')->size(500);

        $this->actingAs($this->customer)
            ->post(route('shop.orders.proof', $order), [
                'payment_proof' => $validFile,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('shop.orders.show', $order));

        $order->refresh();
        $this->assertSame(OrderStatus::WaitingVerification, $order->status);
        $this->assertNotNull($order->payment_proof);
        Storage::disk('local')->assertExists($order->payment_proof);
    }

    public function test_download_is_rejected_when_not_paid_and_succeeds_when_paid(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put($this->product->file_path, 'Isi file produk digital rahasia');

        $order = Order::create([
            'invoice_number' => 'INV-20261105-IJKL',
            'customer_id' => $this->customer->id,
            'product_id' => $this->product->id,
            'amount' => $this->product->price,
            'payment_method' => PaymentMethod::Qris,
            'payment_account_id' => $this->qrisAccount->id,
            'status' => OrderStatus::WaitingVerification,
        ]);

        $signedUrl = URL::temporarySignedRoute('shop.orders.download', now()->addMinutes(10), ['order' => $order]);

        // 1. Ditolak saat status belum paid (waiting_verification / pending / rejected)
        $this->actingAs($this->customer)
            ->get($signedUrl)
            ->assertForbidden();

        // 2. Berhasil diunduh saat status paid
        $order->update(['status' => OrderStatus::Paid]);

        $this->actingAs($this->customer)
            ->get($signedUrl)
            ->assertOk()
            ->assertDownload('mastering-tiktok.pdf');
    }
}
