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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Dataset uji T13 (validasi akurasi komisi dan rekap) dari database/seeders/data/validation-dataset.json.
 *
 * Setiap peristiwa (klik, checkout, perubahan status) dijalankan pada waktunya sendiri lewat service
 * aplikasi yang sebenarnya, sehingga anti-duplikat klik, atribusi, riwayat status, dan perhitungan
 * komisi (termasuk pembulatan) dikerjakan oleh sistem, bukan diisi langsung. Jawaban yang diharapkan
 * dihitung manual di tests/Fixtures/validation-expected.json.
 *
 * Jalankan di database terpisah agar tidak tercampur data demo (langkah di docs/VALIDASI.md 2.7):
 * php artisan db:seed --class=ValidationDatasetSeeder (dilewati bila dataset sudah ada).
 */
class ValidationDatasetSeeder extends Seeder
{
    public const FILE = __DIR__.'/data/validation-dataset.json';

    public const PASSWORD = 'password';

    public function run(ReferralTracker $tracker, OrderStatusService $statuses): void
    {
        $data = json_decode((string) file_get_contents(self::FILE), true, flags: JSON_THROW_ON_ERROR);

        if (User::where('email', $data['users'][0]['email'])->exists()) {
            $this->command?->warn('Dataset validasi sudah ada, dilewati.');

            return;
        }

        $previousNow = Carbon::getTestNow();

        try {
            DB::transaction(fn () => $this->build($data, $tracker, $statuses));
        } finally {
            Carbon::setTestNow($previousNow);
        }

        $this->command?->info('Dataset validasi dibuat. Login: admin@validasi.test / andi@validasi.test, password "'.self::PASSWORD.'".');
    }

    private function build(array $data, ReferralTracker $tracker, OrderStatusService $statuses): void
    {
        Carbon::setTestNow($data['created_at']);

        $users = [];
        foreach ($data['users'] as $u) {
            $users[$u['key']] = User::factory()->{$u['role']}()->create(['name' => $u['name'], 'email' => $u['email']]);
        }

        $products = [];
        foreach ($data['products'] as $p) {
            $products[$p['key']] = Product::create(array_intersect_key($p, array_flip(['name', 'slug', 'category', 'price', 'commission_rate'])));
        }

        $links = [];
        foreach ($data['links'] as $l) {
            $links[$l['code']] = $users[$l['affiliate']]->referralLinks()->create([
                'product_id' => $l['product'] ? $products[$l['product']]->id : null,
                'code' => $l['code'],
            ]);
        }

        $clicks = [];
        $orders = [];
        foreach ($data['events'] as $e) {
            Carbon::setTestNow($e['at']);

            match ($e['type']) {
                'click' => $clicks[$e['id']] = $tracker->recordClick(
                    $links[$e['link']], $this->visit($links[$e['link']], $e['visitor']), 'validasi-'.$e['visitor'], true,
                ),
                'checkout' => $orders[$e['order']] = $this->checkout(
                    $tracker, $users[$e['customer']], $products[$e['product']], $e['order'], $e['click'] ? $clicks[$e['click']] : null,
                ),
                'status' => $statuses->transition(
                    $orders[$e['order']],
                    OrderStatus::from($e['to']),
                    $e['by'] === 'admin' ? $users['admin'] : $orders[$e['order']]->customer,
                    $e['to'] === OrderStatus::WaitingVerification->value ? ['payment_proof' => null] : [],
                    $e['note'] ?? null,
                ),
            };
        }
    }

    private function checkout(ReferralTracker $tracker, User $customer, Product $product, string $key, ?ReferralClick $origin): Order
    {
        $attribution = $tracker->resolveAttribution($this->checkoutRequest($tracker, $customer, $origin), $product);

        return Order::create([
            'invoice_number' => 'INV-VAL-'.str_pad(substr($key, 1), 4, '0', STR_PAD_LEFT),
            'customer_id' => $customer->id,
            'product_id' => $product->id,
            'referral_link_id' => $attribution['link']?->id,
            'click_event_id' => $attribution['click_event_id'],
            'amount' => $product->price,
            'payment_method' => PaymentMethod::BankTransfer,
            'status' => OrderStatus::Pending,
        ]);
    }

    private function visit(ReferralLink $link, string $visitor): Request
    {
        return Request::create('/r/'.$link->code, 'GET', ['ch' => 'wa'], [], [], [
            'REMOTE_ADDR' => '198.51.100.'.(int) $visitor,
            'HTTP_USER_AGENT' => 'Validasi/'.$visitor,
        ]);
    }

    /**
     * Request checkout yang membawa cookie atribusi seperti browser setelah membuka /r/{code};
     * masa berlaku dihitung dari waktu klik.
     */
    private function checkoutRequest(ReferralTracker $tracker, User $customer, ?ReferralClick $origin): Request
    {
        $cookies = [];
        if ($origin) {
            $cookies[ReferralTracker::ATTRIBUTION_COOKIE_NAME] = json_encode([
                'referral_code' => $origin->referralLink->code,
                'click_event_id' => $origin->id,
                'expires_at' => $origin->occurred_at->copy()->addDays($tracker->attributionDays())->timestamp,
            ]);
        }

        $request = Request::create('/checkout', 'POST', [], $cookies);
        $request->setUserResolver(fn () => $customer);

        return $request;
    }
}
