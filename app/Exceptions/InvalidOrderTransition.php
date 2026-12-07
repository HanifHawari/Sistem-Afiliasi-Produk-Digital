<?php

namespace App\Exceptions;

use App\Enums\OrderStatus;
use App\Models\Order;
use DomainException;

class InvalidOrderTransition extends DomainException
{
    public static function between(Order $order, OrderStatus $from, OrderStatus $to): self
    {
        return new self("Status pesanan {$order->invoice_number} tidak bisa diubah dari \"{$from->label()}\" ke \"{$to->label()}\".");
    }
}
