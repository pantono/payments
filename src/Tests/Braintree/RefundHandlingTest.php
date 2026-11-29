<?php

namespace Pantono\Payments\Tests\Braintree;

use Braintree\Gateway;
use Braintree\Transaction;
use Braintree\TransactionGateway;
use Braintree\Result\Successful;
use Pantono\Customers\Customers;
use Pantono\Logger\Logger;
use Pantono\Logger\Repository\LoggerRepository;
use Pantono\Payments\Exception\RefundFailedException;
use Pantono\Payments\Model\Payment;
use Pantono\Payments\Model\PaymentStatus;
use Pantono\Payments\Payments;
use Pantono\Payments\Provider\Braintree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;

class RefundHandlingTest extends TestCase
{
    private function provider(TransactionGateway $transactions, Payments $payments): Braintree
    {
        $gateway = $this->createStub(Gateway::class);
        $gateway->method('transaction')->willReturn($transactions);
        $provider = $this->getMockBuilder(Braintree::class)->onlyMethods(['createClient'])
            ->setConstructorArgs([$this->createStub(Session::class), $this->createStub(Customers::class), new Logger($this->createStub(LoggerRepository::class))])
            ->getMock();
        $provider->expects($this->any())->method('createClient')->willReturn($gateway);
        $provider->setPayments($payments);
        return $provider;
    }

    private function transaction(string $status, string $type = 'credit_card'): Transaction
    {
        return Transaction::factory([
            'id' => 'sale123', 'status' => $status, 'amount' => '100.00', 'currencyIsoCode' => 'GBP',
            'statusHistory' => [], 'paymentInstrumentType' => $type,
            'creditCard' => ['bin' => '411111', 'last4' => '1111', 'expirationMonth' => '12', 'expirationYear' => '2030'],
            'paypal' => ['payerEmail' => 'buyer@example.com'], 'processorAuthorizationCode' => null,
        ]);
    }

    private function refund(): Payment
    {
        $parent = new Payment();
        $parent->setProviderId('sale123');
        $parent->setAmount(10000);
        $refund = new Payment();
        $refund->setParentPayment($parent);
        return $refund;
    }

    public static function voidable(): array
    {
        return [['authorized', 10000], ['submitted_for_settlement', 0]];
    }

    #[DataProvider('voidable')]
    public function testFullUnsettledPaymentIsVoided(string $status, int $amount): void
    {
        $transaction = $this->transaction($status, 'paypal_account');
        $transactions = $this->createMock(TransactionGateway::class);
        $transactions->method('find')->willReturn($transaction);
        $transactions->expects($this->once())->method('void')->with('sale123')->willReturn(new Successful($transaction, 'transaction'));
        $transactions->expects($this->never())->method('refund');
        $payments = $this->createMock(Payments::class);
        $completed = new PaymentStatus();
        $payments->method('getPaymentStatusById')->with(Payments::STATUS_COMPLETED)->willReturn($completed);
        $payments->expects($this->once())->method('savePayment');
        $refund = $this->refund();
        $this->provider($transactions, $payments)->performRefund($refund, $amount);
        $this->assertSame($completed, $refund->getStatus());
        $this->assertSame('void', $refund->getResponseData()['method']);
        $this->assertSame('PayPal (buyer@example.com)', $refund->getPaymentMethodName());
        $this->assertSame([], $refund->getCardData());
    }

    public static function failures(): array
    {
        return [['authorized', 1000], ['settling', 10000], ['settlement_pending', 10000]];
    }

    #[DataProvider('failures')]
    public function testUnsettledFailuresAreSaved(string $status, int $amount): void
    {
        $transactions = $this->createMock(TransactionGateway::class);
        $transactions->method('find')->willReturn($this->transaction($status));
        $transactions->expects($this->never())->method('void');
        $transactions->expects($this->never())->method('refund');
        $payments = $this->createMock(Payments::class);
        $failed = new PaymentStatus();
        $payments->method('getPaymentStatusById')->with(Payments::STATUS_FAILED)->willReturn($failed);
        $payments->expects($this->once())->method('savePayment');
        $refund = $this->refund();
        try {
            $this->provider($transactions, $payments)->performRefund($refund, $amount);
            $this->fail('Expected refund failure');
        } catch (RefundFailedException $e) {
            $this->assertSame($failed, $refund->getStatus());
            $this->assertSame($e->getMessage(), $refund->getResponseData()['error']);
        }
    }

    public function testMissingReferenceFailsAndIsSaved(): void
    {
        $transactions = $this->createMock(TransactionGateway::class);
        $transactions->expects($this->never())->method('find');
        $payments = $this->createMock(Payments::class);
        $failed = new PaymentStatus();
        $payments->method('getPaymentStatusById')->willReturn($failed);
        $payments->expects($this->once())->method('savePayment');
        $refund = $this->refund();
        $refund->getParentPayment()->setProviderId(null);
        try {
            $this->provider($transactions, $payments)->performRefund($refund, 10000);
            $this->fail('Expected refund failure');
        } catch (RefundFailedException $e) {
            $this->assertStringContainsString('no provider reference', $e->getMessage());
            $this->assertSame($failed, $refund->getStatus());
        }
    }

    public function testNotFoundAndGatewayErrorsAreSaved(): void
    {
        foreach ([new \Braintree\Exception\NotFound(), new \RuntimeException('Network error')] as $error) {
            $transactions = $this->createStub(TransactionGateway::class);
            $transactions->method('find')->willThrowException($error);
            $payments = $this->createMock(Payments::class);
            $failed = new PaymentStatus();
            $payments->method('getPaymentStatusById')->willReturn($failed);
            $payments->expects($this->once())->method('savePayment');
            $refund = $this->refund();
            try {
                $this->provider($transactions, $payments)->performRefund($refund, 10000);
                $this->fail('Expected refund failure');
            } catch (\Throwable $e) {
                $this->assertSame($error instanceof \Braintree\Exception\NotFound ? 'Parent transaction does not exist' : 'Network error', $e->getMessage());
                $this->assertSame($failed, $refund->getStatus());
                $this->assertSame($e->getMessage(), $refund->getResponseData()['error']);
            }
        }
    }

    public function testPaypalRefundUsesPaypalName(): void
    {
        $transaction = $this->transaction('settled', 'paypal_account');
        $transactions = $this->createMock(TransactionGateway::class);
        $transactions->method('find')->willReturn($transaction);
        $transactions->expects($this->once())->method('refund')->with('sale123', '12.34')->willReturn(new Successful($transaction, 'transaction'));
        $payments = $this->createMock(Payments::class);
        $payments->method('getPaymentStatusById')->willReturn(new PaymentStatus());
        $payments->expects($this->once())->method('savePayment');
        $refund = $this->refund();
        $this->provider($transactions, $payments)->performRefund($refund, 1234);
        $this->assertSame('PayPal (buyer@example.com)', $refund->getPaymentMethodName());
        $this->assertSame([], $refund->getCardData());
    }

    public function testGatewayErrorIsSaved(): void
    {
        $transactions = $this->createStub(TransactionGateway::class);
        $transactions->method('find')->willReturn($this->transaction('settled'));
        $transactions->method('refund')->willReturn(new \Braintree\Result\Error(['errors' => [], 'message' => 'Declined']));
        $payments = $this->createMock(Payments::class);
        $failed = new PaymentStatus();
        $payments->method('getPaymentStatusById')->willReturn($failed);
        $payments->expects($this->once())->method('savePayment');
        $refund = $this->refund();
        try {
            $this->provider($transactions, $payments)->performRefund($refund, 10000);
            $this->fail('Expected refund failure');
        } catch (RefundFailedException $e) {
            $this->assertSame('Declined', $e->getMessage());
            $this->assertSame($failed, $refund->getStatus());
            $this->assertSame(['error' => 'Declined'], $refund->getResponseData());
        }
    }

    public function testWalletDescriptionAndUnknownTypeFallback(): void
    {
        foreach (['apple_pay_card' => 'Apple Pay Visa', 'other_instrument' => 'other_instrument'] as $type => $name) {
            $transaction = Transaction::factory([
                'id' => 'sale123', 'status' => 'settled', 'currencyIsoCode' => 'GBP', 'statusHistory' => [],
                'paymentInstrumentType' => $type, 'applePay' => ['description' => 'Apple Pay Visa'],
                'processorAuthorizationCode' => null,
            ]);
            $transactions = $this->createStub(TransactionGateway::class);
            $transactions->method('find')->willReturn($transaction);
            $payments = $this->createMock(Payments::class);
            $payments->method('getPaymentStatusById')->willReturn(new PaymentStatus());
            $payments->expects($this->once())->method('savePayment');
            $payment = new Payment();
            $payment->setProviderId('sale123');
            $this->provider($transactions, $payments)->updatePaymentDetails($payment);
            $this->assertSame($name, $payment->getPaymentMethodName());
            $this->assertSame([], $payment->getCardData());
        }
    }
}
