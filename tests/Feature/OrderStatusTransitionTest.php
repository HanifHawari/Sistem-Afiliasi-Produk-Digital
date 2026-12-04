<?php

namespace Tests\Feature;

use App\Enums\CommissionStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\InvalidOrderTransition;
use App\Models\Commission;
use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Models\Product;
use App\Models\User;
use App\Services\Commission\CommissionService;
use App\Services\Order\OrderStatusService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class OrderStatusTransitionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $affiliate;

    private User $customer;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->admin = User::factory()->admin()->create();
        $this->affiliate = User::factory()->affiliate()->create();
        $this->customer = User::factory()->customer()->create();
        $this->product = Product::create([
            'name' => 'Ebook Status', 'slug' => 'ebook-status', 'price' => 100000, 'commission_rate' => 40,
            'file_path' => 'products/files/ebook-status.pdf',
        ]);
        Storage::disk('local')->put('products/files/ebook-status.pdf', 'isi');
    }

    private function order(OrderStatus $status, bool $withReferral = true): Order
    {
        $link = $withReferral
            ? $this->affiliate->referralLinks()->firstOrCreate(['product_id' => $this->product->id], ['code' => 'STATUS01'])
            : null;

        return Order::create([
            'invoice_number' => 'INV-S-'.Order::count(),
            'customer_id' => $this->customer->id,
            'product_id' => $this->product->id,
            'referral_link_id' => $link?->id,
            'amount' => 100000,
            'payment_method' => PaymentMethod::BankTransfer,
            'status' => $status,
        ]);
    }

    private function service(): OrderStatusService
    {
        return app(OrderStatusService::class);
    }

    public function test_approval_marks_paid_creates_commission_and_logs_change(): void
    {
        $this->freezeTime();
        $order = $this->order(OrderStatus::WaitingVerification);

        $this->actingAs($this->admin)->post(route('admin.orders.approve', $order))->assertSessionHas('status');

        $order->refresh();
        $this->assertSame(OrderStatus::Paid, $order->status);
        $this->assertSame(now()->toDateTimeString(), $order->paid_at->toDateTimeString());
        $this->assertSame($this->admin->id, $order->verified_by);

        // 100.000 x 40% = 40.000
        $commission = Commission::sole();
        $this->assertSame(40000, $commission->amount);
        $this->assertSame(CommissionStatus::Approved, $commission->status);

        $log = OrderStatusLog::sole();
        $this->assertSame($order->id, $log->order_id);
        $this->assertSame(OrderStatus::WaitingVerification, $log->from_status);
        $this->assertSame(OrderStatus::Paid, $log->to_status);
        $this->assertSame($this->admin->id, $log->changed_by);
        $this->assertSame(now()->toDateTimeString(), $log->created_at->toDateTimeString());
    }

    public function test_every_valid_transition_is_applied_and_logged_once(): void
    {
        $paths = [
            [OrderStatus::Pending, OrderStatus::WaitingVerification, $this->customer],
            [OrderStatus::Pending, OrderStatus::Paid, $this->admin],
            [OrderStatus::Pending, OrderStatus::Rejected, $this->admin],
            [OrderStatus::Pending, OrderStatus::Cancelled, $this->admin],
            [OrderStatus::WaitingVerification, OrderStatus::Paid, $this->admin],
            [OrderStatus::WaitingVerification, OrderStatus::Rejected, $this->admin],
            [OrderStatus::WaitingVerification, OrderStatus::Cancelled, $this->admin],
            [OrderStatus::Rejected, OrderStatus::WaitingVerification, $this->customer],
            [OrderStatus::Rejected, OrderStatus::Cancelled, $this->admin],
            [OrderStatus::Paid, OrderStatus::Cancelled, $this->admin],
        ];

        foreach ($paths as [$from, $to, $actor]) {
            $order = $this->order($from);
            $updated = $this->service()->transition($order, $to, $actor);

            $this->assertSame($to, $updated->status, "{$from->value} -> {$to->value}");
            $this->assertSame(1, $order->statusLogs()->count(), "{$from->value} -> {$to->value}");
        }
    }

    public function test_invalid_transitions_are_rejected_with_clear_message_and_change_nothing(): void
    {
        $invalid = [
            [OrderStatus::Paid, OrderStatus::Rejected],
            [OrderStatus::Paid, OrderStatus::Pending],
            [OrderStatus::Paid, OrderStatus::Paid],
            [OrderStatus::Cancelled, OrderStatus::Paid],
            [OrderStatus::Cancelled, OrderStatus::Cancelled],
            [OrderStatus::Rejected, OrderStatus::Paid],
            [OrderStatus::WaitingVerification, OrderStatus::Pending],
        ];

        foreach ($invalid as [$from, $to]) {
            $order = $this->order($from);

            try {
                $this->service()->transition($order, $to, $this->admin);
                $this->fail("{$from->value} -> {$to->value} seharusnya ditolak");
            } catch (InvalidOrderTransition $e) {
                $this->assertSame(
                    "Status pesanan {$order->invoice_number} tidak bisa diubah dari \"{$from->label()}\" ke \"{$to->label()}\".",
                    $e->getMessage(),
                );
            }

            $this->assertSame($from, $order->fresh()->status);
        }

        $this->assertDatabaseCount('order_status_logs', 0);
        $this->assertDatabaseCount('commissions', 0);
    }

    public function test_admin_endpoints_show_error_for_invalid_transition(): void
    {
        $cancelled = $this->order(OrderStatus::Cancelled);

        $this->actingAs($this->admin)
            ->post(route('admin.orders.approve', $cancelled))
            ->assertSessionHas('error', "Status pesanan {$cancelled->invoice_number} tidak bisa diubah dari \"Dibatalkan\" ke \"Berhasil\".");

        $this->actingAs($this->admin)
            ->post(route('admin.orders.cancel', $cancelled), ['cancellation_note' => 'Dobel'])
            ->assertSessionHas('error');

        $this->assertSame(OrderStatus::Cancelled, $cancelled->fresh()->status);
        $this->assertDatabaseCount('commissions', 0);
    }

    public function test_cancelling_paid_order_voids_commission_without_deleting_it(): void
    {
        $this->freezeTime();
        $order = $this->order(OrderStatus::WaitingVerification);
        $this->service()->transition($order, OrderStatus::Paid, $this->admin);
        $commission = Commission::sole();
        $this->assertSame(40000, app(CommissionService::class)->balanceFor($this->affiliate));

        $this->actingAs($this->admin)
            ->post(route('admin.orders.cancel', $order), ['cancellation_note' => 'Dana dikembalikan'])
            ->assertSessionHas('status');

        $order->refresh();
        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertSame(now()->toDateTimeString(), $order->cancelled_at->toDateTimeString());

        $this->assertDatabaseCount('commissions', 1);
        $this->assertSame(CommissionStatus::Cancelled, $commission->fresh()->status);
        $this->assertSame(40000, $commission->fresh()->amount);
        $this->assertSame(0, app(CommissionService::class)->balanceFor($this->affiliate));

        $log = $order->statusLogs()->first();
        $this->assertSame(OrderStatus::Paid, $log->from_status);
        $this->assertSame(OrderStatus::Cancelled, $log->to_status);
        $this->assertSame('Dana dikembalikan', $log->note);
        $this->assertSame($this->admin->id, $log->changed_by);

        // Akses unduh tertutup setelah dibatalkan.
        $this->actingAs($this->customer)
            ->get(URL::temporarySignedRoute('shop.orders.download', now()->addMinutes(10), ['order' => $order]))
            ->assertForbidden();
    }

    public function test_cancelling_requires_reason_and_order_without_commission_is_fine(): void
    {
        $order = $this->order(OrderStatus::Pending, withReferral: false);

        $this->actingAs($this->admin)
            ->post(route('admin.orders.cancel', $order), ['cancellation_note' => ''])
            ->assertSessionHasErrors('cancellation_note');
        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);

        $this->actingAs($this->admin)
            ->post(route('admin.orders.cancel', $order), ['cancellation_note' => 'Customer minta batal'])
            ->assertSessionHas('status');
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
        $this->assertDatabaseCount('commissions', 0);
    }

    public function test_approving_twice_keeps_single_commission_and_single_log(): void
    {
        $order = $this->order(OrderStatus::WaitingVerification);

        $this->actingAs($this->admin)->post(route('admin.orders.approve', $order))->assertSessionHas('status');
        $this->actingAs($this->admin)->post(route('admin.orders.approve', $order))->assertSessionHas('error');

        $this->assertDatabaseCount('commissions', 1);
        $this->assertDatabaseCount('order_status_logs', 1);
    }

    public function test_only_admin_can_change_status_through_admin_endpoints(): void
    {
        $order = $this->order(OrderStatus::WaitingVerification);

        foreach ([$this->customer, $this->affiliate] as $user) {
            $this->actingAs($user)->post(route('admin.orders.approve', $order))->assertForbidden();
            $this->actingAs($user)->post(route('admin.orders.reject', $order), ['rejection_note' => 'x'])->assertForbidden();
            $this->actingAs($user)->post(route('admin.orders.cancel', $order), ['cancellation_note' => 'x'])->assertForbidden();
        }

        $this->assertSame(OrderStatus::WaitingVerification, $order->fresh()->status);
        $this->assertDatabaseCount('order_status_logs', 0);
    }

    public function test_service_rejects_non_admin_decisions_and_foreign_customer_upload(): void
    {
        $order = $this->order(OrderStatus::Pending);
        $otherCustomer = User::factory()->customer()->create();

        foreach ([[$this->customer, OrderStatus::Paid], [$this->affiliate, OrderStatus::Cancelled], [$otherCustomer, OrderStatus::WaitingVerification]] as [$actor, $to]) {
            try {
                $this->service()->transition($order, $to, $actor);
                $this->fail("{$actor->email} -> {$to->value} seharusnya ditolak");
            } catch (AuthorizationException) {
                $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
            }
        }

        $this->assertDatabaseCount('order_status_logs', 0);
    }

    public function test_customer_proof_upload_is_logged_and_blocked_for_cancelled_order(): void
    {
        $order = $this->order(OrderStatus::Pending);

        $this->actingAs($this->customer)
            ->post(route('shop.orders.proof', $order), ['payment_proof' => UploadedFile::fake()->image('bukti.png')])
            ->assertRedirect(route('shop.orders.show', $order));

        $order->refresh();
        $this->assertSame(OrderStatus::WaitingVerification, $order->status);
        Storage::disk('local')->assertExists($order->payment_proof);

        $log = $order->statusLogs()->first();
        $this->assertSame(OrderStatus::Pending, $log->from_status);
        $this->assertSame(OrderStatus::WaitingVerification, $log->to_status);
        $this->assertSame($this->customer->id, $log->changed_by);

        $cancelled = $this->order(OrderStatus::Cancelled);
        $this->actingAs($this->customer)
            ->post(route('shop.orders.proof', $cancelled), ['payment_proof' => UploadedFile::fake()->image('bukti.png')])
            ->assertForbidden();
        $this->actingAs($this->customer)
            ->get(route('shop.orders.pay', $cancelled))
            ->assertRedirect(route('shop.orders.show', $cancelled));
        $cancelled->update(['cancelled_at' => now()]);
        $this->actingAs($this->customer)
            ->get(route('shop.orders.show', $cancelled))
            ->assertOk()
            ->assertSee('Pesanan Dibatalkan')
            ->assertSee('Waktu Pembatalan')
            // Badge status batal berwarna merah seperti di panel admin, bukan abu-abu default.
            ->assertSee('bg-[#FEF2F2] text-[#DC2626] border border-[#FECACA]', false);
    }

    public function test_every_status_renders_on_customer_and_admin_pages(): void
    {
        // [teks panel customer, teks panel admin, halaman bayar boleh dibuka?]
        $expected = [
            'pending' => ['Menunggu Pembayaran', 'Verifikasi &amp; Buka Akses Produk', true],
            'waiting_verification' => ['Menunggu Verifikasi Admin', 'Verifikasi &amp; Buka Akses Produk', true],
            'paid' => ['Pembayaran Berhasil Diverifikasi', 'Diverifikasi oleh', false],
            'rejected' => ['Pembayaran Ditolak', 'Ditolak oleh', true],
            'cancelled' => ['Pesanan Dibatalkan', 'Dibatalkan oleh', false],
        ];

        foreach ($expected as $value => [$customerText, $adminText, $payable]) {
            $order = $this->order(OrderStatus::from($value));

            $this->actingAs($this->customer)->get(route('shop.orders.show', $order))
                ->assertOk()->assertSee($customerText, false)->assertSee(OrderStatus::from($value)->label());
            $pay = $this->actingAs($this->customer)->get(route('shop.orders.pay', $order));
            $payable ? $pay->assertOk() : $pay->assertRedirect(route('shop.orders.show', $order));
            $this->actingAs($this->admin)->get(route('admin.orders.index', ['status' => 'all', 'order' => $order->id]))
                ->assertOk()->assertSee($adminText, false);
        }

        $this->actingAs($this->customer)->get(route('shop.orders.index'))->assertOk();
    }

    public function test_admin_page_lists_cancelled_tab_and_status_history(): void
    {
        $order = $this->order(OrderStatus::WaitingVerification);
        $this->service()->transition($order, OrderStatus::Paid, $this->admin);
        $this->service()->transition($order, OrderStatus::Cancelled, $this->admin, note: 'Refund');

        $this->actingAs($this->admin)
            ->get(route('admin.orders.index', ['status' => 'cancelled', 'order' => $order->id]))
            ->assertOk()
            ->assertSee('Dibatalkan')
            ->assertSee('Riwayat Status')
            ->assertSee('Alasan: Refund')
            ->assertDontSee('Batalkan Pesanan')
            // Komisi yang sudah batal tidak lagi mengurangi bagian owner.
            ->assertSeeInOrder(['Bagian owner', rupiah(100000)], false);
    }
}
