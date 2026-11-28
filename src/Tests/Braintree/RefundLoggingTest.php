<?php

namespace Pantono\Payments\Tests\Braintree;

use Braintree\Gateway;
use Braintree\Result\Successful;
use Braintree\Transaction;
use Braintree\TransactionGateway;
use Pantono\Customers\Customers;
use Pantono\Logger\Logger;
use Pantono\Logger\Repository\LoggerRepository;
use Pantono\Payments\Model\Payment;
use Pantono\Payments\Payments;
use Pantono\Payments\Provider\Braintree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;

class RefundLoggingTest extends TestCase
{
    public static function amounts(): array
    {
        return ['partial' => [1234, '12.34'], 'full' => [0, null]];
    }

    #[DataProvider('amounts')]
    public function testLogsTheAmountPassedToBraintree(int $pence, ?string $amount): void
    {
        $entries = [];
        $repository = $this->createMock(LoggerRepository::class);
        $repository->expects($this->exactly(4))->method('logMessage')
            ->willReturnCallback(function ($service, $level, $message, $context) use (&$entries) {
                $this->assertSame('braintree', $service);
                $entries[] = $context;
            });

        $transaction = Transaction::factory([
            'id' => 'refund123', 'status' => 'settled', 'amount' => $amount ?? '100.00',
            'currencyIsoCode' => 'GBP', 'statusHistory' => [],
            'creditCard' => ['bin' => '411111', 'last4' => '1111', 'expirationMonth' => '12', 'expirationYear' => '2030'],
            'processorAuthorizationCode' => null,
        ]);
        $transactions = $this->createMock(TransactionGateway::class);
        $transactions->expects($this->once())->method('find')->with('sale123')->willReturn($transaction);
        $transactions->expects($this->once())->method('refund')->with('sale123', $amount)
            ->willReturn(new Successful($transaction, 'transaction'));
        $gateway = $this->createStub(Gateway::class);
        $gateway->method('transaction')->willReturn($transactions);

        $provider = $this->getMockBuilder(Braintree::class)->onlyMethods(['createClient'])
            ->setConstructorArgs([$this->createStub(Session::class), $this->createStub(Customers::class), new Logger($repository)])
            ->getMock();
        $provider->expects($this->exactly(2))->method('createClient')->willReturn($gateway);
        $payments = $this->createMock(Payments::class);
        $payments->method('getPaymentStatusById')->willReturn(null);
        $payments->expects($this->once())->method('savePayment');
        $provider->setPayments($payments);
        $parent = new Payment();
        $parent->setProviderId('sale123');
        $refund = new Payment();
        $refund->setParentPayment($parent);

        $provider->performRefund($refund, $pence);

        $this->assertSame('transaction.refund', $entries[2]['operation']);
        $expected = ['transactionId' => 'sale123'];
        if ($amount !== null) {
            $expected['amount'] = $amount;
        }
        $this->assertSame($expected, $entries[2]['request']);
        $this->assertSame($amount ?? '100.00', $entries[3]['response']['transaction']['amount']);
        $this->assertSame('refund123', $refund->getProviderId());
    }
}
