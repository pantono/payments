<?php

namespace Pantono\Payments\Tests;

use Pantono\Config\Config;
use Pantono\Contracts\Locator\LocatorInterface;
use Pantono\Database\Adapter\Db;
use Doctrine\DBAL\Connection;
use Pantono\Hydrator\Hydrator;
use Pantono\Payments\Exception\RefundNotAllowedException;
use Pantono\Payments\Model\Payment;
use Pantono\Payments\Model\PaymentGateway;
use Pantono\Payments\Model\PaymentStatus;
use Pantono\Payments\Payments;
use Pantono\Payments\Provider\AbstractProvider;
use Pantono\Payments\Provider\ManualBankTransfer;
use Pantono\Payments\Repository\PaymentsRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[AllowMockObjectsWithoutExpectations]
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
        $repository->expects($this->once())->method('selectSingleRowLock')->with('payment', 'id', 42)->willReturn(['id' => 42]);
        $repository->expects($this->once())->method('getRefundedAmountPence')->with(42)->willReturn(3000);
        $repository->expects($this->once())->method('beginTransaction');
        $repository->expects($this->never())->method('endTransaction');
        $this->expectRollback($repository);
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
        $payment = $this->payment(false);
        $payment->setId(42);
        $this->expectException(RefundNotAllowedException::class);
        $this->payments($repository)->refundPayment($payment, 100, false);
    }

    public function testRejectsZeroAmount(): void
    {
        $repository = $this->createMock(PaymentsRepository::class);
        $repository->expects($this->never())->method('savePayment');
        $payment = $this->payment(true);
        $payment->setId(42);
        $this->expectException(RefundNotAllowedException::class);
        $this->payments($repository)->refundPayment($payment, 0, false);
    }

    public function testSavesRefundWithoutGatewayProcessing(): void
    {
        $repository = $this->createMock(PaymentsRepository::class);
        $steps = [];
        $repository->expects($this->once())->method('beginTransaction')->willReturnCallback(function () use (&$steps) { $steps[] = 'begin'; });
        $repository->expects($this->once())->method('selectSingleRowLock')->with('payment', 'id', 42)->willReturnCallback(function () use (&$steps) { $steps[] = 'lock'; return ['id' => 42]; });
        $repository->expects($this->once())->method('getRefundedAmountPence')->with(42)->willReturnCallback(function () use (&$steps) { $steps[] = 'total'; return 3000; });
        $repository->expects($this->once())->method('savePayment')->with(self::callback(
            function (Payment $refund) use (&$steps) {
                $steps[] = 'save';
                return $refund->getAmount() === -7000 && $refund->getParentPayment()?->getId() === 42 && $refund->getStatus()->getId() === Payments::STATUS_PENDING;
            }
        ));
        $repository->expects($this->once())->method('endTransaction')->willReturnCallback(function () use (&$steps) { $steps[] = 'commit'; });
        $payment = $this->payment(true);
        $payment->setId(42);
        $refund = $this->payments($repository)->refundPayment($payment, 7000, false);
        self::assertSame(-7000, $refund->getAmount());
        self::assertSame(['begin', 'lock', 'total', 'save', 'commit'], $steps);
    }

    public function testMissingLockedPaymentRollsBackWithoutCheckingBalance(): void
    {
        $repository = $this->createMock(PaymentsRepository::class);
        $repository->expects($this->once())->method('selectSingleRowLock')->with('payment', 'id', 42)->willReturn(null);
        $repository->expects($this->never())->method('getRefundedAmountPence');
        $repository->expects($this->never())->method('savePayment');
        $this->expectRollback($repository);
        $payment = $this->payment(true);
        $payment->setId(42);
        $this->expectException(RefundNotAllowedException::class);
        $this->payments($repository)->refundPayment($payment, 100, false);
    }

    public function testGatewayExceptionMarksReservedRefundFailedAfterCommit(): void
    {
        $repository = $this->createMock(PaymentsRepository::class);
        $repository->method('selectSingleRowLock')->willReturn(['id' => 42]);
        $repository->method('getRefundedAmountPence')->willReturn(0);
        $committed = false;
        $repository->expects($this->once())->method('endTransaction')->willReturnCallback(function () use (&$committed) { $committed = true; });
        $saved = [];
        $repository->expects($this->exactly(2))->method('savePayment')->willReturnCallback(function (Payment $refund) use (&$saved) {
            $saved[] = [$refund->getStatus()->getId(), $refund->getResponseData()];
            $refund->setId(99);
        });
        $failure = new \RuntimeException('gateway unavailable');
        $provider = $this->createMock(AbstractProvider::class);
        $provider->expects($this->once())->method('performRefund')->willReturnCallback(function (Payment $refund, int $amount) use (&$committed, $failure) {
            self::assertTrue($committed);
            self::assertSame(99, $refund->getId());
            self::assertSame('original', $refund->getProviderId());
            self::assertSame(500, $amount);
            throw $failure;
        });
        $payment = $this->payment(true);
        $payment->setId(42);
        $payment->setProviderId('original');
        try {
            $this->payments($repository, $provider)->refundPayment($payment, 500);
            self::fail('Expected gateway exception');
        } catch (\RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }
        self::assertSame([[Payments::STATUS_PENDING, []], [Payments::STATUS_FAILED, ['error' => 'gateway unavailable']]], $saved);
    }

    public function testManualRefundCanBeMarkedPaid(): void
    {
        $repository = $this->createMock(PaymentsRepository::class);
        $repository->method('getCompletedRefundedAmountPence')->with(42)->willReturn(500);
        $repository->expects($this->exactly(2))->method('savePayment');
        $refund = $this->refund();
        $repository->expects($this->once())->method('addHistoryToPayment')->with($refund, 'Manual refund marked paid', ['reference' => 'bank-1']);
        $this->payments($repository, $this->createStub(ManualBankTransfer::class))->markRefundPaid($refund, 'bank-1');
        self::assertSame(Payments::STATUS_COMPLETED, $refund->getStatus()->getId());
        self::assertSame(['reference' => 'bank-1'], $refund->getResponseData());
        self::assertSame(Payments::STATUS_PART_REFUNDED, $refund->getParentPayment()->getStatus()->getId());
    }

    public function testNonManualRefundCannotBeMarkedPaid(): void
    {
        $repository = $this->createMock(PaymentsRepository::class);
        $repository->expects($this->never())->method('savePayment');
        $repository->expects($this->never())->method('addHistoryToPayment');
        $this->expectException(RefundNotAllowedException::class);
        $this->payments($repository, $this->createStub(AbstractProvider::class))->markRefundPaid($this->refund());
    }

    public function testCompletedRefundUpdatesParentAccordingToCompletedTotal(): void
    {
        foreach ([500 => Payments::STATUS_PART_REFUNDED, 10000 => Payments::STATUS_REFUNDED] as $total => $expected) {
            $repository = $this->createMock(PaymentsRepository::class);
            $repository->expects($this->once())->method('getCompletedRefundedAmountPence')->with(42)->willReturn($total);
            $repository->expects($this->exactly(2))->method('savePayment');
            $refund = $this->refund();
            $refund->setStatus($this->paymentStatus(Payments::STATUS_COMPLETED));
            $this->payments($repository)->savePayment($refund);
            self::assertSame($expected, $refund->getParentPayment()->getStatus()->getId());
        }
    }

    private function payments(PaymentsRepository $repository, ?AbstractProvider $provider = null): Payments
    {
        $payments = $this->getMockBuilder(Payments::class)
            ->setConstructorArgs([$repository, $this->createStub(Hydrator::class), new EventDispatcher(), $this->createStub(Config::class), $this->createStub(LocatorInterface::class)])
            ->onlyMethods(['getPaymentStatusById', 'getPaymentByReference', 'getPaymentById', 'getProviderController'])->getMock();
        $payments->method('getPaymentStatusById')->willReturnCallback(fn(int $id) => $this->paymentStatus($id));
        $payments->method('getPaymentByReference')->willReturn(null);
        $payments->method('getPaymentById')->willReturn(null);
        if ($provider !== null) {
            $payments->method('getProviderController')->willReturn($provider);
        }
        return $payments;
    }

    private function expectRollback(PaymentsRepository $repository): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $connection->expects($this->once())->method('rollBack');
        $db = $this->createStub(Db::class);
        $db->method('getDoctrineConnection')->willReturn($connection);
        $repository->method('getDb')->willReturn($db);
    }

    private function paymentStatus(int $id): PaymentStatus
    {
        $status = new PaymentStatus();
        $status->setId($id);
        $status->setPending($id === Payments::STATUS_PENDING);
        $status->setCompleted($id === Payments::STATUS_COMPLETED);
        $status->setFailed($id === Payments::STATUS_FAILED);
        return $status;
    }

    private function refund(): Payment
    {
        $parent = $this->payment(true);
        $parent->setId(42);
        $refund = new Payment();
        $refund->setId(99);
        $refund->setAmount(-500);
        $refund->setParentPayment($parent);
        $refund->setGateway($parent->getGateway());
        $refund->setStatus($this->paymentStatus(Payments::STATUS_PENDING));
        return $refund;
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
