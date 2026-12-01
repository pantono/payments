<?php

namespace Pantono\Payments\Tests\Braintree;

use Braintree\Gateway;
use Braintree\Result\Error;
use Braintree\Result\Successful;
use Braintree\Transaction;
use Braintree\TransactionGateway;
use Pantono\Customers\Customers;
use Pantono\Customers\Model\Customer;
use Pantono\Customers\Model\CustomerExternalId;
use Pantono\Logger\Logger;
use Pantono\Logger\Repository\LoggerRepository;
use Pantono\Payments\Exception\ChargeFailedException;
use Pantono\Payments\Exception\ChargeFailureReason;
use Pantono\Payments\Exception\InvalidMandateException;
use Pantono\Payments\Exception\UnableToChargeMandate;
use Pantono\Payments\Model\PaymentGateway;
use Pantono\Payments\Model\PaymentMandate;
use Pantono\Payments\Model\PaymentMandateStatus;
use Pantono\Payments\Model\PaymentStatus;
use Pantono\Payments\Payments;
use Pantono\Payments\Provider\Braintree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;

class MandateChargeTest extends TestCase
{
    private function provider(TransactionGateway $transactions, Payments $payments): Braintree
    {
        $gateway = $this->createStub(Gateway::class);
        $gateway->method('transaction')->willReturn($transactions);
        $provider = $this->getMockBuilder(Braintree::class)->onlyMethods(['createClient'])
            ->setConstructorArgs([$this->createStub(Session::class), $this->createStub(Customers::class), new Logger($this->createStub(LoggerRepository::class))])->getMock();
        $provider->expects($this->any())->method('createClient')->willReturn($gateway);
        $settings = new PaymentGateway();
        $settings->setSettings([]);
        $provider->setGateway($settings);
        $provider->setPayments($payments);
        return $provider;
    }

    private function mandate(): PaymentMandate
    {
        $id = new CustomerExternalId();
        $id->setIdType('braintree');
        $id->setIdentifier('customer');
        $customer = $this->createStub(Customer::class);
        $customer->method('getExternalIdByType')->willReturn($id);
        $status = new PaymentMandateStatus();
        $status->setActive(true);
        $mandate = new PaymentMandate();
        $mandate->setStatus($status);
        $mandate->setCustomer($customer);
        $mandate->setPaymentGateway(new PaymentGateway());
        $mandate->setReference('token');
        return $mandate;
    }

    private function payments(): Payments
    {
        $payments = $this->createStub(Payments::class);
        $payments->method('getPaymentStatusById')->willReturnCallback(function (int $id): PaymentStatus {
            $status = new PaymentStatus();
            $status->setId($id);
            return $status;
        });
        return $payments;
    }

    private function transaction(string $status): Transaction
    {
        return Transaction::factory(['id' => 'tx1', 'status' => $status, 'currencyIsoCode' => 'GBP',
            'statusHistory' => [], 'paymentInstrumentType' => 'paypal_account', 'paypal' => []]);
    }

    public static function statuses(): array
    {
        return [['submitted_for_settlement', Payments::STATUS_PENDING], ['settling', Payments::STATUS_PENDING],
            ['settled', Payments::STATUS_COMPLETED], ['unknown', Payments::STATUS_PENDING]];
    }

    #[DataProvider('statuses')]
    public function testTransactionStatusAndRefresh(string $status, int $expected): void
    {
        $transactions = $this->createStub(TransactionGateway::class);
        $transactions->method('sale')->willReturn(new Successful($this->transaction($status), 'transaction'));
        $transactions->method('find')->willReturn($this->transaction('settled'));
        $provider = $this->provider($transactions, $this->payments());
        $payment = $provider->chargeMandate($this->mandate(), 1000, 'test');
        self::assertSame($expected, $payment->getStatus()->getId());
        self::assertSame('tx1', $payment->getProviderId());
        $provider->updatePaymentDetails($payment);
        self::assertSame(Payments::STATUS_COMPLETED, $payment->getStatus()->getId());
    }

    public function testRejectsIdempotencyKeyWithoutCallingProvider(): void
    {
        $transactions = $this->createMock(TransactionGateway::class);
        $transactions->expects($this->never())->method('sale');
        $this->expectException(UnableToChargeMandate::class);
        $this->provider($transactions, $this->payments())->chargeMandate($this->mandate(), 1000, 'test', 'key');
    }

    public function testDeclinePreservesFailedPayment(): void
    {
        $transactions = $this->createStub(TransactionGateway::class);
        $transactions->method('sale')->willReturn(new Error(['errors' => [], 'message' => 'declined', 'transaction' => [
            'id' => 'tx1', 'status' => 'processor_declined', 'processorResponseCode' => '2001',
        ]]));
        try {
            $this->provider($transactions, $this->payments())->chargeMandate($this->mandate(), 1000, 'test');
            self::fail('Expected decline');
        } catch (ChargeFailedException $e) {
            self::assertSame(ChargeFailureReason::INSUFFICIENT_FUNDS, $e->getReason());
            self::assertSame(Payments::STATUS_FAILED, $e->getPayment()->getStatus()->getId());
            self::assertSame('tx1', $e->getPayment()->getProviderId());
            self::assertSame('declined', $e->getMessage());
        }
    }

    #[DataProvider('invalidMandates')]
    public function testInvalidMandateIsRejectedBeforeSale(string $field): void
    {
        $mandate = $this->mandate();
        match ($field) {
            'deleted' => $mandate->setDeletedAt(new \DateTimeImmutable()),
            'status' => $mandate->setStatus(null),
            'inactive' => $mandate->getStatus()->setActive(false),
            'gateway' => $mandate->setPaymentGateway(null),
            'reference' => $mandate->setReference(null),
            'customer' => $mandate->setCustomer(null),
        };
        $transactions = $this->createMock(TransactionGateway::class);
        $transactions->expects($this->never())->method('sale');
        $this->expectException(InvalidMandateException::class);
        $this->provider($transactions, $this->payments())->chargeMandate($mandate, 1000, 'test');
    }

    public static function invalidMandates(): array
    {
        return [['deleted'], ['status'], ['inactive'], ['gateway'], ['reference'], ['customer']];
    }

    #[DataProvider('declineResponses')]
    public function testMissingFailedStatusDoesNotExposeOrSavePendingPayment(bool $successful): void
    {
        $transactions = $this->createStub(TransactionGateway::class);
        $result = $successful
            ? new Successful($this->transaction('processor_declined'), 'transaction')
            : new Error(['errors' => [], 'message' => 'declined', 'transaction' => [
                'id' => 'tx1', 'status' => 'processor_declined', 'processorResponseCode' => '2001',
            ]]);
        $transactions->method('sale')->willReturn($result);
        $payments = $this->createMock(Payments::class);
        $payments->method('getPaymentStatusById')->willReturnCallback(function (int $id): ?PaymentStatus {
            if ($id === Payments::STATUS_FAILED) {
                return null;
            }
            $status = new PaymentStatus();
            $status->setId($id);
            return $status;
        });
        $payments->expects($this->never())->method('savePayment');
        try {
            $this->provider($transactions, $payments)->chargeMandate($this->mandate(), 1000, 'test');
            self::fail('Expected decline');
        } catch (ChargeFailedException $e) {
            self::assertNull($e->getPayment());
            self::assertNotSame('', $e->getMessage());
        }
    }

    public static function declineResponses(): array
    {
        return [[true], [false]];
    }

    public function testRefreshDoesNotSavePendingPaymentWhenFailedStatusIsMissing(): void
    {
        $transactions = $this->createStub(TransactionGateway::class);
        $transactions->method('sale')->willReturn(new Successful($this->transaction('submitted_for_settlement'), 'transaction'));
        $transactions->method('find')->willReturn($this->transaction('processor_declined'));
        $payments = $this->createMock(Payments::class);
        $payments->method('getPaymentStatusById')->willReturnCallback(function (int $id): ?PaymentStatus {
            if ($id === Payments::STATUS_FAILED) {
                return null;
            }
            $status = new PaymentStatus();
            $status->setId($id);
            return $status;
        });
        $payments->expects($this->once())->method('savePayment');
        $provider = $this->provider($transactions, $payments);
        $payment = $provider->chargeMandate($this->mandate(), 1000, 'test');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Failed payment status not configured');
        $provider->updatePaymentDetails($payment);
    }

    public function testAmbiguousErrorIsNotTerminal(): void
    {
        $transactions = $this->createStub(TransactionGateway::class);
        $transactions->method('sale')->willReturn(new Error(['errors' => [], 'message' => 'unknown']));
        try {
            $this->provider($transactions, $this->payments())->chargeMandate($this->mandate(), 1000, 'test');
            self::fail('Expected uncertainty');
        } catch (UnableToChargeMandate $e) {
            self::assertNotInstanceOf(ChargeFailedException::class, $e);
            self::assertSame('unknown', $e->getMessage());
        }
    }

    public function testTransportExceptionPreservesCause(): void
    {
        $cause = new \RuntimeException('timeout');
        $transactions = $this->createStub(TransactionGateway::class);
        $transactions->method('sale')->willThrowException($cause);
        try {
            $this->provider($transactions, $this->payments())->chargeMandate($this->mandate(), 1000, 'test');
            self::fail('Expected uncertainty');
        } catch (UnableToChargeMandate $e) {
            self::assertNotInstanceOf(ChargeFailedException::class, $e);
            self::assertSame($cause, $e->getPrevious());
        }
    }
}