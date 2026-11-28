<?php

namespace Pantono\Payments\Tests;

use Pantono\Config\Config;
use Pantono\Contracts\Locator\LocatorInterface;
use Pantono\Hydrator\Hydrator;
use Pantono\Payments\Exception\RefundNotAllowedException;
use Pantono\Payments\Model\Payment;
use Pantono\Payments\Model\PaymentGateway;
use Pantono\Payments\Model\PaymentStatus;
use Pantono\Payments\Payments;
use Pantono\Payments\Repository\PaymentsRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

class RefundGuardrailsTest extends TestCase
{
    public function testRemainingAmountUsesPersistedRefunds(): void
    {
        $repository = $this->createMock(PaymentsRepository::class);
        $repository->expects($this->once())->method('getRefundedAmountPence')->with(42)->willReturn(3000);
        $payments = $this->payments($repository);
        $payment = $this->payment(true);
        $payment->setId(42);
        self::assertSame(7000, $payments->getRefundableAmountPence($payment));
    }

    public function testRejectsRefundAboveRemainingAmount(): void
    {
        $repository = $this->createMock(PaymentsRepository::class);
        $repository->method('getRefundedAmountPence')->willReturn(3000);
        $repository->expects($this->never())->method('savePayment');
        $payment = $this->payment(true);
        $payment->setId(42);
        $this->expectException(RefundNotAllowedException::class);
        $this->payments($repository)->refundPayment($payment, 7001, false);
    }

    public function testRejectsUncompletedPayment(): void
    {
        $repository = $this->createMock(PaymentsRepository::class);
        $repository->expects($this->never())->method('savePayment');
        $this->expectException(RefundNotAllowedException::class);
        $this->payments($repository)->refundPayment($this->payment(false), 100, false);
    }

    public function testRejectsZeroAmount(): void
    {
        $repository = $this->createMock(PaymentsRepository::class);
        $repository->expects($this->never())->method('savePayment');
        $this->expectException(RefundNotAllowedException::class);
        $this->payments($repository)->refundPayment($this->payment(true), 0, false);
    }

    public function testSavesRefundWithoutGatewayProcessing(): void
    {
        $repository = $this->createMock(PaymentsRepository::class);
        $repository->method('getRefundedAmountPence')->willReturn(3000);
        $repository->expects($this->once())->method('savePayment')->with(self::callback(
            fn(Payment $refund) => $refund->getAmount() === -7000 && $refund->getParentPayment()?->getId() === 42
        ));
        $payment = $this->payment(true);
        $payment->setId(42);
        $refund = $this->payments($repository)->refundPayment($payment, 7000, false);
        self::assertSame(-7000, $refund->getAmount());
    }

    private function payments(PaymentsRepository $repository): Payments
    {
        return new Payments($repository, $this->createStub(Hydrator::class), new EventDispatcher(), $this->createStub(Config::class), $this->createStub(LocatorInterface::class));
    }

    private function payment(bool $completed): Payment
    {
        $status = new PaymentStatus();
        $status->setCompleted($completed);
        $payment = new Payment();
        $payment->setAmount(10000);
        $payment->setStatus($status);
        $payment->setGateway(new PaymentGateway());
        return $payment;
    }
}
