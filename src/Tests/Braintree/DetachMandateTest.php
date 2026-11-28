<?php

namespace Pantono\Payments\Tests\Braintree;

use Braintree\Gateway;
use Braintree\PaymentMethodGateway;
use Braintree\Result\Error;
use Braintree\Result\Successful;
use Pantono\Customers\Customers;
use Pantono\Logger\Logger;
use Pantono\Logger\Repository\LoggerRepository;
use Pantono\Payments\Exception\GenericMandateException;
use Pantono\Payments\Exception\InvalidMandateException;
use Pantono\Payments\Model\PaymentMandate;
use Pantono\Payments\Provider\Braintree;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;

class DetachMandateTest extends TestCase
{
    private function provider(): Braintree
    {
        return $this->getMockBuilder(Braintree::class)->onlyMethods(['createClient'])
            ->setConstructorArgs([$this->createStub(Session::class), $this->createStub(Customers::class), new Logger($this->createStub(LoggerRepository::class))])
            ->getMock();
    }

    public function testDeletesPaymentMethod(): void
    {
        $methods = $this->createMock(PaymentMethodGateway::class);
        $methods->expects($this->once())->method('delete')->with('token')->willReturn(new Successful());
        $gateway = $this->createStub(Gateway::class);
        $gateway->method('paymentMethod')->willReturn($methods);
        $provider = $this->provider();
        $provider->method('createClient')->willReturn($gateway);
        $mandate = new PaymentMandate();
        $mandate->setReference('token');
        $provider->detachMandate($mandate);
    }

    public function testDeletionFailureThrows(): void
    {
        $methods = $this->createStub(PaymentMethodGateway::class);
        $methods->method('delete')->willReturn(new Error(['errors' => [], 'message' => 'Failed']));
        $gateway = $this->createStub(Gateway::class);
        $gateway->method('paymentMethod')->willReturn($methods);
        $provider = $this->provider();
        $provider->method('createClient')->willReturn($gateway);
        $mandate = new PaymentMandate();
        $mandate->setReference('token');
        $this->expectException(GenericMandateException::class);
        $provider->detachMandate($mandate);
    }

    public function testMissingReferenceThrows(): void
    {
        $this->expectException(InvalidMandateException::class);
        $this->provider()->detachMandate(new PaymentMandate());
    }
}