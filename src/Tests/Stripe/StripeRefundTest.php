<?php

namespace Pantono\Payments\Tests\Stripe;

use Pantono\Payments\Exception\RefundFailedException;
use Pantono\Payments\Model\Payment;
use Pantono\Payments\Provider\Stripe;
use PHPUnit\Framework\TestCase;

class StripeRefundTest extends TestCase
{
    public function testRefundWithoutProviderReferenceFails(): void
    {
        $stripe = (new \ReflectionClass(Stripe::class))->newInstanceWithoutConstructor();
        $this->expectException(RefundFailedException::class);
        $this->expectExceptionMessage("The original payment has no provider reference, so it can't be refunded automatically");

        $stripe->performRefund(new Payment(), 100);
    }
}
