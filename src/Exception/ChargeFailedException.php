<?php

namespace Pantono\Payments\Exception;

use Pantono\Payments\Model\Payment;

class ChargeFailedException extends UnableToChargeMandate
{
    public function __construct(string $message, private ChargeFailureReason $reason, private ?Payment $payment = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function getReason(): ChargeFailureReason
    {
        return $this->reason;
    }

    public function getPayment(): ?Payment
    {
        return $this->payment;
    }
}