<?php

namespace Pantono\Payments\Provider;

use Pantono\Payments\Model\Payment;
use Pantono\Payments\Payments;
use Pantono\Payments\Model\PaymentGateway;
use Pantono\Payments\Model\PaymentMandate;
use Pantono\Payments\Exception\GatewayDoesNotSupportMandates;
use Pantono\Config\Config;
use Pantono\Payments\Model\PaymentWebhook;

abstract class AbstractProvider
{
    protected Payments $payments;
    private PaymentGateway $gateway;
    private Config $config;

    abstract public function supportsRecurring(): bool;

    abstract public function initiatePayment(Payment $payment): void;

    abstract public function performRefund(Payment $payment, int $amountInPence): void;

    abstract public function handleResponseData(array $data): ?Payment;

    abstract public function ingestWebhook(PaymentWebhook $webhook): void;

    public function getVerifiedWebhookEventId(PaymentWebhook $webhook): ?string
    {
        return null;
    }

    abstract public function updatePaymentDetails(Payment $payment): void;

    public function chargeMandate(PaymentMandate $mandate, int $amountInPence, string $description, ?string $idempotencyKey = null): Payment
    {
        throw new GatewayDoesNotSupportMandates('Gateway ' . $this->getGateway()->getProvider()->getName() . ' does not support mandates');
    }

    public function initiateMandate(PaymentMandate $mandate): void
    {
        throw new GatewayDoesNotSupportMandates('Gateway ' . $this->getGateway()->getProvider()->getName() . ' does not support mandates');
    }

    public function detachMandate(PaymentMandate $mandate): void
    {
        throw new GatewayDoesNotSupportMandates('Gateway ' . $this->getGateway()->getProvider()->getName() . ' does not support mandate deletion');
    }

    public function processMandate(PaymentMandate $mandate, array $data): void
    {
        throw new GatewayDoesNotSupportMandates('Gateway ' . $this->getGateway()->getProvider()->getName() . ' does not support mandates');
    }

    public function getGateway(): PaymentGateway
    {
        return $this->gateway;
    }

    public function getPayments(): Payments
    {
        return $this->payments;
    }

    public function getConfig(): Config
    {
        return $this->config;
    }

    public function setPayments(Payments $payments): void
    {
        $this->payments = $payments;
    }

    public function setGateway(PaymentGateway $gateway): void
    {
        $this->gateway = $gateway;
    }

    public function setConfig(Config $config): void
    {
        $this->config = $config;
    }
}
