<?php

namespace Pantono\Payments\Tests;

use Pantono\Customers\Model\Customer;
use Pantono\Payments\Model\PaymentGateway;
use Pantono\Payments\Model\PaymentMandate;
use Pantono\Payments\Payments;
use Pantono\Payments\Provider\AbstractProvider;
use Pantono\Payments\Repository\PaymentsRepository;
use PHPUnit\Framework\TestCase;

class MandateManagementTest extends TestCase
{
    public function testDefaultIsPersistedAndCanBeReadFromModel(): void
    {
        $mandate = new PaymentMandate();
        $mandate->setCurrency('GBP');
        $mandate->setIsDefault(true);
        self::assertTrue($mandate->isDefault());
        self::assertSame(1, $mandate->getAllData()['is_default']);
    }

    public function testSettingDefaultValidatesOwnershipAndUpdatesCustomer(): void
    {
        $customer = new Customer();
        $customer->setId(7);
        $mandate = new PaymentMandate();
        $mandate->setId(9);
        $mandate->setCustomer($customer);
        $repository = $this->createMock(PaymentsRepository::class);
        $repository->expects($this->once())->method('setDefaultMandate')->with(7, 9);
        $payments = $this->getMockBuilder(Payments::class)->disableOriginalConstructor()
            ->onlyMethods(['getMandateById'])->getMock();
        $payments->method('getMandateById')->with(9)->willReturn($mandate);
        (new \ReflectionProperty(Payments::class, 'repository'))->setValue($payments, $repository);

        $payments->setDefaultMandate($mandate);
        self::assertTrue($mandate->isDefault());
    }

    public function testDetachMustSucceedBeforeSoftDelete(): void
    {
        $gateway = new PaymentGateway();
        $mandate = new PaymentMandate();
        $mandate->setId(9);
        $mandate->setPaymentGateway($gateway);
        $provider = $this->createMock(AbstractProvider::class);
        $provider->expects($this->once())->method('detachMandate')->with($mandate)->willThrowException(new \RuntimeException('failed'));
        $payments = $this->getMockBuilder(Payments::class)->disableOriginalConstructor()
            ->onlyMethods(['getProviderController', 'saveMandate'])->getMock();
        $payments->method('getProviderController')->willReturn($provider);
        $payments->expects($this->never())->method('saveMandate');
        try {
            $payments->deleteMandate($mandate);
            self::fail('Expected failure');
        } catch (\RuntimeException $exception) {
            self::assertSame('failed', $exception->getMessage());
            self::assertNull($mandate->getDeletedAt());
        }
    }

    public function testSuccessfulDetachSoftDeletesAndClearsDefault(): void
    {
        $mandate = new PaymentMandate();
        $mandate->setId(9);
        $mandate->setPaymentGateway(new PaymentGateway());
        $mandate->setIsDefault(true);
        $provider = $this->createMock(AbstractProvider::class);
        $provider->expects($this->once())->method('detachMandate')->with($mandate);
        $payments = $this->getMockBuilder(Payments::class)->disableOriginalConstructor()
            ->onlyMethods(['getProviderController', 'saveMandate'])->getMock();
        $payments->method('getProviderController')->willReturn($provider);
        $payments->expects($this->once())->method('saveMandate')->with($mandate);
        $payments->deleteMandate($mandate);
        $payments->deleteMandate($mandate);
        self::assertFalse($mandate->isDefault());
        self::assertNotNull($mandate->getDeletedAt());
    }
}