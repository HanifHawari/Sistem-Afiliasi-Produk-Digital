<?php

namespace Tests\Unit;

use App\Models\Commission;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CommissionAmountTest extends TestCase
{
    /**
     * Nilai harapan dihitung manual: amount x rate / 100, dibulatkan setengah ke atas.
     *
     * @return array<string, array{int, string|int|float, int}>
     */
    public static function cases(): array
    {
        return [
            '100.000 x 10% = 10.000' => [100000, '10.00', 10000],
            '150.000 x 10% = 15.000' => [150000, 10, 15000],
            '99.999 x 10% = 9.999,9 -> 10.000' => [99999, '10.00', 10000],
            '15 x 10% = 1,5 -> 2' => [15, '10.00', 2],
            '14 x 10% = 1,4 -> 1' => [14, '10.00', 1],
            '100.001 x 12,5% = 12.500,125 -> 12.500' => [100001, '12.50', 12500],
            '100.005 x 12,5% = 12.500,625 -> 12.501' => [100005, '12.50', 12501],
            '33.333 x 33,33% = 11.109,8889 -> 11.110' => [33333, '33.33', 11110],
            'rate 0% = 0' => [100000, '0.00', 0],
            'rate 100% = amount' => [100000, '100.00', 100000],
            'amount 0 = 0' => [0, '40.00', 0],
        ];
    }

    #[DataProvider('cases')]
    public function test_commission_amount_is_rounded_integer_rupiah(int $amount, string|int|float $rate, int $expected): void
    {
        $this->assertSame($expected, Commission::calculateAmount($amount, $rate));
    }
}
