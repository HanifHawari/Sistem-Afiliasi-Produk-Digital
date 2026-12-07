<?php

namespace Database\Seeders;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Models\Product;
use App\Models\ReferralClick;
use App\Models\ReferralLink;
use App\Models\User;
use App\Services\Order\OrderStatusService;
use App\Services\Referral\ReferralTracker;
use Illuminate\Database\Seeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Data contoh alur klik -> atribusi -> transaksi -> status -> komisi (T6).
 *
 * Berbeda dengan DatabaseSeeder, semua data dibuat lewat service aplikasi yang sebenarnya
 * (ReferralTracker, OrderStatusService, CommissionService), sehingga klik, atribusi,
 * riwayat status, dan komisi terbentuk persis seperti pemakaian nyata.
 *
 * Jalankan: php artisan db:seed --class=FlowSampleSeeder (aman diulang; dilewati bila sudah ada).
 *
 * Hasil yang diharapkan (dihitung manual, dipakai AffiliateFlowTest):
 *   Klik: FLOWAYU1 4 (5 kunjungan, 1 duplikat), FLOWAYU0 2, FLOWBIM2 3, FLOWCIT3 1 = 10 klik.
 *   Order:
 *     O1 Kirana  P1 via FLOWAYU1 -> waiting -> paid               komisi 10.000 (10% x 100.000)
 *     O2 Laras   P1 via FLOWAYU1 -> waiting -> paid -> cancelled  komisi 10.000 void
 *     O3 Mahesa  P2 via FLOWBIM2 -> waiting -> rejected           tanpa komisi
 *     O4 Kirana  P2 via FLOWBIM2 -> paid (langsung oleh admin)    komisi 12.500 (12,5% x 99.999 = 12.499,875)
 *     O5 Laras   P3 via FLOWAYU0 (umum) -> waiting -> paid        komisi 15.000 (default 10% x 150.000)
 *     O6 Mahesa  P1 organik -> waiting -> paid                    tanpa komisi
 *     O7 Kirana  P3 via FLOWCIT3, Citra dinonaktifkan sebelum checkout -> organik, pending
 *     O8 Laras   P2 via FLOWBIM2 dengan atribusi kedaluwarsa -> organik, pending
 *   Komisi aktif: Ayu 25.000, Bima 12.500; void: Ayu 10.000. Riwayat status: 12 baris.
 */
class FlowSampleSeeder extends Seeder
{
    public const PASSWORD = 'password';

    public function run(ReferralTracker $tracker, OrderStatusService $statuses): void
    {
        if (User::where('email', 'ayu@flow.test')->exists()) {
            // Data lama (sebelum produk contoh diberi file) dilengkapi tanpa membuat data baru.
            $filled = $this->ensureProductFiles();
            $this->command?->warn('Data contoh alur sudah ada, dilewati'.($filled ? "; {$filled} file produk contoh dilengkapi." : '.'));

            return;
        }

        DB::transaction(function () use ($tracker, $statuses) {
            $admin = User::factory()->admin()->create(['name' => 'Admin Flow', 'email' => 'admin@flow.test']);
            $ayu = User::factory()->affiliate()->create(['name' => 'Ayu', 'email' => 'ayu@flow.test']);
            $bima = User::factory()->affiliate()->create(['name' => 'Bima', 'email' => 'bima@flow.test']);
            $citra = User::factory()->affiliate()->create(['name' => 'Citra', 'email' => 'citra@flow.test']);
            $kirana = User::factory()->customer()->create(['name' => 'Kirana', 'email' => 'kirana@flow.test']);
            $laras = User::factory()->customer()->create(['name' => 'Laras', 'email' => 'laras@flow.test']);
            $mahesa = User::factory()->customer()->create(['name' => 'Mahesa', 'email' => 'mahesa@flow.test']);

            $p1 = Product::create(['name' => 'Flow Ebook Strategi Konten', 'slug' => 'flow-ebook-strategi-konten', 'category' => 'Ebook', 'price' => 100000, 'commission_rate' => 10]);
            $p2 = Product::create(['name' => 'Flow Template Kalender Konten', 'slug' => 'flow-template-kalender-konten', 'category' => 'Template', 'price' => 99999, 'commission_rate' => 12.5]);
            // Tanpa rate produk: komisi memakai rate default global (config affiliate.default_commission_rate).
            $p3 = Product::create(['name' => 'Flow Kelas Iklan Digital', 'slug' => 'flow-kelas-iklan-digital', 'category' => 'E-Course', 'price' => 150000, 'commission_rate' => null]);

            $ayu1 = $ayu->referralLinks()->create(['product_id' => $p1->id, 'code' => 'FLOWAYU1']);
            $ayu0 = $ayu->referralLinks()->create(['product_id' => null, 'code' => 'FLOWAYU0']);
            $bim2 = $bima->referralLinks()->create(['product_id' => $p2->id, 'code' => 'FLOWBIM2']);
            $cit3 = $citra->referralLinks()->create(['product_id' => $p3->id, 'code' => 'FLOWCIT3']);

            $click = fn (ReferralLink $link, string $visitor) => $tracker->recordClick(
                $link, $this->visit($link, $visitor), 'flow-visitor-'.$visitor, true,
            );

            $v1 = $click($ayu1, '01');
            $click($ayu1, '01'); // klik ulang dalam jendela anti-spam: tidak menambah baris
            $v2 = $click($ayu1, '02');
            $click($ayu1, '03');
            $click($ayu1, '04');
            $v5 = $click($bim2, '05');
            $v6 = $click($bim2, '06');
            $v7 = $click($bim2, '07');
            $v8 = $click($ayu0, '08');
            $click($ayu0, '09');
            $v10 = $click($cit3, '10');

            $checkout = function (User $customer, Product $product, string $invoice, ?ReferralClick $origin, bool $expired = false) use ($tracker) {
                $attribution = $tracker->resolveAttribution($this->checkoutRequest($customer, $origin, $expired), $product);

                return Order::create([
                    'invoice_number' => $invoice,
                    'customer_id' => $customer->id,
                    'product_id' => $product->id,
                    'referral_link_id' => $attribution['link']?->id,
                    'click_event_id' => $attribution['click_event_id'],
                    'amount' => $product->price,
                    'payment_method' => PaymentMethod::BankTransfer,
                    'status' => OrderStatus::Pending,
                ]);
            };

            $o1 = $checkout($kirana, $p1, 'INV-FLOW-0001', $v1);
            $o2 = $checkout($laras, $p1, 'INV-FLOW-0002', $v2);
            $o3 = $checkout($mahesa, $p2, 'INV-FLOW-0003', $v5);
            $o4 = $checkout($kirana, $p2, 'INV-FLOW-0004', $v6);
            $o5 = $checkout($laras, $p3, 'INV-FLOW-0005', $v8);
            $o6 = $checkout($mahesa, $p1, 'INV-FLOW-0006', null);

            $citra->forceFill(['is_active' => false])->save();
            $checkout($kirana, $p3, 'INV-FLOW-0007', $v10);
            $checkout($laras, $p2, 'INV-FLOW-0008', $v7, expired: true);

            foreach ([[$o1, $kirana], [$o2, $laras], [$o3, $mahesa], [$o5, $laras], [$o6, $mahesa]] as [$order, $customer]) {
                $statuses->transition($order, OrderStatus::WaitingVerification, $customer, ['payment_proof' => null]);
            }

            foreach ([$o1, $o2, $o4, $o5, $o6] as $order) {
                $statuses->transition($order, OrderStatus::Paid, $admin);
            }

            $statuses->transition($o3, OrderStatus::Rejected, $admin, ['rejection_note' => 'Nominal transfer tidak sesuai.'], 'Nominal transfer tidak sesuai.');
            $statuses->transition($o2, OrderStatus::Cancelled, $admin, note: 'Customer meminta pengembalian dana.');
        });

        // File unduhan contoh agar order paid bisa dicoba sampai tahap unduh.
        $this->ensureProductFiles();

        $this->command?->info('Data contoh alur dibuat. Login: admin@flow.test / ayu@flow.test / kirana@flow.test, password "'.self::PASSWORD.'".');
    }

    /**
     * Beri file PDF contoh pada produk contoh alur yang belum punya file (atau filenya hilang).
     */
    private function ensureProductFiles(): int
    {
        $filled = 0;
        foreach (Product::where('slug', 'like', 'flow-%')->get() as $product) {
            if ($product->file_path && Storage::disk('local')->exists($product->file_path)) {
                continue;
            }
            $product->update(['file_path' => (new DatabaseSeeder)->fakeProductFile($product->slug, $product->name)]);
            $filled++;
        }

        return $filled;
    }

    private function visit(ReferralLink $link, string $visitor): Request
    {
        return Request::create('/r/'.$link->code, 'GET', ['ch' => 'wa'], [], [], [
            'REMOTE_ADDR' => '203.0.113.'.(int) $visitor,
            'HTTP_USER_AGENT' => 'FlowSample/'.$visitor,
        ]);
    }

    /**
     * Request checkout yang membawa cookie atribusi seperti browser setelah membuka /r/{code}.
     */
    private function checkoutRequest(User $customer, ?ReferralClick $origin, bool $expired): Request
    {
        $cookies = [];
        if ($origin) {
            $cookies[ReferralTracker::ATTRIBUTION_COOKIE_NAME] = json_encode([
                'referral_code' => $origin->referralLink->code,
                'click_event_id' => $origin->id,
                'expires_at' => $expired ? now()->subDay()->timestamp : now()->addDays(30)->timestamp,
            ]);
        }

        $request = Request::create('/checkout', 'POST', [], $cookies);
        $request->setUserResolver(fn () => $customer);

        return $request;
    }
}
