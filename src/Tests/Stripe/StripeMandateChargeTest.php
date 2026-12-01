<?php

namespace Pantono\Payments\Tests\Stripe;

use Pantono\Customers\Model\Customer;
use Pantono\Customers\Model\CustomerExternalId;
use Pantono\Payments\Exception\ChargeFailedException;
use Pantono\Payments\Exception\InvalidMandateException;
use Pantono\Payments\Exception\UnableToChargeMandate;
use Pantono\Payments\Model\Payment;
use Pantono\Payments\Model\PaymentGateway;
use Pantono\Payments\Model\PaymentMandate;
use Pantono\Payments\Model\PaymentMandateStatus;
use Pantono\Payments\Model\PaymentStatus;
use Pantono\Payments\Payments;
use Pantono\Payments\Provider\Stripe;
use PHPUnit\Framework\TestCase;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\CardException;
use Stripe\PaymentIntent;
use Stripe\Service\PaymentIntentService;
use Stripe\Service\PaymentMethodService;
use Stripe\StripeClient;

class StripeMandateChargeTest extends TestCase
{
    public function testSucceededChargePassesIdempotencyKeyAndPersistsCompletedPayment(): void
    {
        [$stripe, $mandate, $intents, $payments] = $this->setupCharge();
        $intents->expects($this->once())->method('create')->with($this->callback(fn ($params) => $params['amount'] === 1234), ['idempotency_key' => 'attempt-1'])
            ->willReturn(PaymentIntent::constructFrom(['id' => 'pi_1', 'status' => 'succeeded']));
        $payments->expects($this->once())->method('savePayment');

        $payment = $stripe->chargeMandate($mandate, 1234, 'Test', 'attempt-1');
        $this->assertSame(Payments::STATUS_COMPLETED, $payment->getStatus()->getId());
        $this->assertSame('pi_1', $payment->getProviderId());
        $this->assertSame('succeeded', $payment->getResponseData()['status']);
    }

    public function testProcessingReturnsPendingPayment(): void
    {
        [$stripe, $mandate, $intents, $payments] = $this->setupCharge();
        $intents->expects($this->once())->method('create')->willReturn(PaymentIntent::constructFrom(['id' => 'pi_2', 'status' => 'processing']));
        $payments->expects($this->once())->method('savePayment')->with($this->callback(fn (Payment $payment) => $payment->getStatus()->getId() === Payments::STATUS_PENDING));
        $payment = $stripe->chargeMandate($mandate, 100);
        $this->assertSame(Payments::STATUS_PENDING, $payment->getStatus()->getId());
    }

    public function testRetryableIntentStatusesReturnPending(): void
    {
        foreach (['requires_action', 'requires_payment_method', 'requires_confirmation', 'requires_capture'] as $intentStatus) {
            [$stripe, $mandate, $intents, $payments] = $this->setupCharge();
            $intents->expects($this->once())->method('create')->willReturn(PaymentIntent::constructFrom(['id' => 'pi_pending', 'status' => $intentStatus]));
            $payments->expects($this->once())->method('savePayment');
            $this->assertSame(Payments::STATUS_PENDING, $stripe->chargeMandate($mandate, 100)->getStatus()->getId());
        }
    }

    public function testUnknownIntentStatusesAreUncertain(): void
    {
        foreach ([['id' => 'pi_unknown'], ['id' => 'pi_unknown', 'status' => 'future_status']] as $intent) {
            [$stripe, $mandate, $intents, $payments] = $this->setupCharge();
            $intents->expects($this->once())->method('create')->willReturn(PaymentIntent::constructFrom($intent));
            $payments->expects($this->never())->method('savePayment');
            try {
                $stripe->chargeMandate($mandate, 100);
                $this->fail('Expected uncertain outcome');
            } catch (UnableToChargeMandate $e) {
                $this->assertStringContainsString('pi_unknown', $e->getMessage());
            }
        }
    }

    public function testRefreshPersistsCanceledIntentWithoutDowngradingCompleted(): void
    {
        foreach ([Payments::STATUS_PENDING, Payments::STATUS_COMPLETED] as $initialStatus) {
            $payments = $this->createMock(Payments::class);
            $failed = new PaymentStatus();
            $failed->setId(Payments::STATUS_FAILED);
            $payments->method('getPaymentStatusById')->willReturn($failed);
            $payments->expects($this->once())->method('savePayment');
            $intents = $this->createMock(PaymentIntentService::class);
            $data = ['id' => 'pi_refresh', 'status' => 'canceled', 'cancellation_reason' => 'abandoned'];
            $intents->expects($this->once())->method('retrieve')->willReturn(PaymentIntent::constructFrom($data));
            $client = $this->createStub(StripeClient::class);
            $client->method('__get')->willReturn($intents);
            $stripe = (new \ReflectionClass(Stripe::class))->newInstanceWithoutConstructor();
            (new \ReflectionProperty(Stripe::class, 'client'))->setValue($stripe, $client);
            $stripe->setPayments($payments);
            $payment = new Payment();
            $payment->setProviderId('pi_refresh');
            $status = new PaymentStatus();
            $status->setId($initialStatus);
            $payment->setStatus($status);
            $payment->setResponseData(['status' => 'previous']);

            $stripe->updatePaymentDetails($payment);

            $this->assertSame($initialStatus === Payments::STATUS_COMPLETED ? $initialStatus : Payments::STATUS_FAILED, $payment->getStatus()->getId());
            $this->assertSame($initialStatus === Payments::STATUS_COMPLETED ? ['status' => 'previous'] : $data, $payment->getResponseData());
        }
    }

    public function testRefreshProcessingKeepsPendingAndPersists(): void
    {
        $payments = $this->createMock(Payments::class);
        $payments->expects($this->once())->method('savePayment');
        $intents = $this->createMock(PaymentIntentService::class);
        $intents->expects($this->once())->method('retrieve')->willReturn(PaymentIntent::constructFrom(['id' => 'pi_pending', 'status' => 'processing']));
        $client = $this->createStub(StripeClient::class);
        $client->method('__get')->willReturn($intents);
        $stripe = (new \ReflectionClass(Stripe::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Stripe::class, 'client'))->setValue($stripe, $client);
        $stripe->setPayments($payments);
        $payment = new Payment();
        $payment->setProviderId('pi_pending');
        $status = new PaymentStatus();
        $status->setId(Payments::STATUS_PENDING);
        $payment->setStatus($status);

        $stripe->updatePaymentDetails($payment);

        $this->assertSame($status, $payment->getStatus());
    }

    public function testIdempotentReplayReusesExistingPayment(): void
    {
        [$stripe, $mandate, $intents, $payments] = $this->setupCharge();
        $existing = new Payment();
        $status = new PaymentStatus();
        $status->setId(Payments::STATUS_COMPLETED);
        $existing->setStatus($status);
        $created = new \DateTimeImmutable('2020-01-01');
        $existing->setDateCreated($created);
        $payments->method('getPaymentByProviderId')->with('pi_1')->willReturn($existing);
        $payments->expects($this->once())->method('savePayment')->with($existing);
        $intents->expects($this->once())->method('create')->willReturn(PaymentIntent::constructFrom(['id' => 'pi_1', 'status' => 'succeeded']));

        $this->assertSame($existing, $stripe->chargeMandate($mandate, 100, 'Test', 'attempt-1'));
        $this->assertSame($created, $existing->getDateCreated());
    }

    public function testRetryableDeclineReturnsPendingPaymentWithDiagnostics(): void
    {
        [$stripe, $mandate, $intents, $payments] = $this->setupCharge();
        $body = ['error' => ['code' => 'card_declined', 'decline_code' => 'insufficient_funds', 'payment_intent' => ['id' => 'pi_failed', 'status' => 'requires_payment_method']]];
        $error = CardException::factory('Declined', 402, null, $body, null, 'card_declined');
        $error->setDeclineCode('insufficient_funds');
        $intents->expects($this->once())->method('create')->willThrowException($error);
        $payments->expects($this->once())->method('savePayment');
        $payment = $stripe->chargeMandate($mandate, 100);
        $this->assertSame(Payments::STATUS_PENDING, $payment->getStatus()->getId());
        $this->assertSame($body, $payment->getResponseData());
    }

    public function testCanceledIntentIsTerminal(): void
    {
        [$stripe, $mandate, $intents, $payments] = $this->setupCharge();
        $intents->expects($this->once())->method('create')->willReturn(PaymentIntent::constructFrom(['id' => 'pi_canceled', 'status' => 'canceled']));
        $payments->expects($this->once())->method('savePayment');
        try {
            $stripe->chargeMandate($mandate, 100);
            $this->fail('Expected terminal failure');
        } catch (ChargeFailedException $e) {
            $this->assertSame(Payments::STATUS_FAILED, $e->getPayment()->getStatus()->getId());
        }
    }

    public function testInactiveMandateIsInvalid(): void
    {
        [$stripe, $mandate, $intents, $payments] = $this->setupCharge(false);
        $intents->expects($this->never())->method('create');
        $payments->expects($this->never())->method('savePayment');
        $mandate->getStatus()->setActive(false);
        $this->expectException(InvalidMandateException::class);
        $stripe->chargeMandate($mandate, 100);
    }

    public function testConnectionFailureIsNotAConfirmedDecline(): void
    {
        [$stripe, $mandate, $intents, $payments] = $this->setupCharge();
        $payments->expects($this->never())->method('savePayment');
        $error = new ApiConnectionException('timeout');
        $intents->expects($this->once())->method('create')->willThrowException($error);
        try {
            $stripe->chargeMandate($mandate, 100);
            $this->fail('Expected uncertain outcome');
        } catch (UnableToChargeMandate $e) {
            $this->assertNotInstanceOf(ChargeFailedException::class, $e);
            $this->assertSame($error, $e->getPrevious());
        }
    }

    public function testCardErrorWithoutIntentIsUncertain(): void
    {
        [$stripe, $mandate, $intents, $payments] = $this->setupCharge();
        $error = CardException::factory('Declined', 402, null, ['error' => ['code' => 'card_declined']], null, 'card_declined');
        $intents->expects($this->once())->method('create')->willThrowException($error);
        $payments->expects($this->never())->method('savePayment');
        try {
            $stripe->chargeMandate($mandate, 100);
            $this->fail('Expected uncertain outcome');
        } catch (UnableToChargeMandate $e) {
            $this->assertSame($error, $e->getPrevious());
        }
    }

    private function setupCharge(bool $retrieveMethod = true): array
    {
        $payments = $this->createMock(Payments::class);
        $payments->method('getPaymentStatusById')->willReturnCallback(function (int $id) {
            $status = new PaymentStatus();
            $status->setId($id);
            return $status;
        });
        $methods = $this->createMock(PaymentMethodService::class);
        $methods->expects($retrieveMethod ? $this->once() : $this->never())->method('retrieve');
        $intents = $this->createMock(PaymentIntentService::class);
        $client = $this->createStub(StripeClient::class);
        $client->method('__get')->willReturnCallback(fn ($name) => $name === 'paymentMethods' ? $methods : $intents);
        $stripe = (new \ReflectionClass(Stripe::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(Stripe::class, 'client'))->setValue($stripe, $client);
        $stripe->setPayments($payments);
        $gateway = new PaymentGateway();
        $gateway->setSettings([]);
        $stripe->setGateway($gateway);
        $external = $this->createStub(CustomerExternalId::class);
        $external->method('getIdentifier')->willReturn('cus_1');
        $customer = $this->createStub(Customer::class);
        $customer->method('getExternalIdByType')->willReturn($external);
        $active = new PaymentMandateStatus();
        $active->setActive(true);
        $mandate = new PaymentMandate();
        $mandate->setStatus($active);
        $mandate->setCustomer($customer);
        $mandate->setReference('pm_1');
        return [$stripe, $mandate, $intents, $payments];
    }
}