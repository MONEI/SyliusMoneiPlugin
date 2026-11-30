<?php

declare(strict_types=1);

namespace Monei\SyliusPlugin\Entity;

class MoneiCustomer
{
    public function __construct(
        public readonly int $customerId,
        public readonly string $accountId,
        public readonly string $mode,
        public readonly string $moneiCustomerId,
    ) {
    }
}
