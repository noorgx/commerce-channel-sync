<?php

namespace App\Domain\Orders;

final readonly class OrderLineData
{
    public function __construct(public string $sku, public int $quantity) {}
}
