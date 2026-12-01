<?php

namespace Tests\Unit;

use App\Enums\OrderStatus;
use PHPUnit\Framework\TestCase;

class OrderStatusTransitionTest extends TestCase
{
    public function test_only_documented_transitions_are_allowed(): void
    {
        $allowed = [
            'pending' => ['waiting_verification', 'paid', 'rejected', 'cancelled'],
            'waiting_verification' => ['paid', 'rejected', 'cancelled'],
            'rejected' => ['waiting_verification', 'cancelled'],
            'paid' => ['cancelled'],
            'cancelled' => [],
        ];

        // Seluruh 25 pasangan dicek, termasuk transisi ke status yang sama.
        foreach (OrderStatus::cases() as $from) {
            foreach (OrderStatus::cases() as $to) {
                $this->assertSame(
                    in_array($to->value, $allowed[$from->value], true),
                    $from->canTransitionTo($to),
                    "{$from->value} -> {$to->value}",
                );
            }
        }
    }

    public function test_cancelled_has_label_and_tone(): void
    {
        $this->assertSame('Dibatalkan', OrderStatus::Cancelled->label());
        $this->assertSame('danger', OrderStatus::Cancelled->tone());
    }
}
