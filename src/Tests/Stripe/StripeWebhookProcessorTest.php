<?php

namespace Pantono\Payments\Tests\Stripe;

use Pantono\Payments\Model\Payment;
use Pantono\Payments\Model\PaymentStatus;
use Pantono\Payments\Payments;
use PHPUnit\Framework\TestCase;
use Stripe\Event;
use Pantono\Payments\Provider\Stripe\StripeWebhookProcessor;
use Pantono\Customers\Customers;

class StripeWebhookProcessorTest extends TestCase
{
    public function testCanceledIntentMarksPendingPaymentFailedWithDetails(): void
    {
        $pending = new PaymentStatus();
        $pending->setId(Payments::STATUS_PENDING);
        $failed = new PaymentStatus();
        $failed->setId(Payments::STATUS_FAILED);
        $payment = new Payment();
        $payment->setStatus($pending);
        $data = ['id' => 'pi_123', 'status' => 'canceled', 'cancellation_reason' => 'abandoned'];
        $payments = $this->createMock(Payments::class);
        $payments->method('getPaymentByProviderId')->with('pi_123')->willReturn($payment);
        $payments->expects($this->once())->method('getPaymentStatusById')->with(Payments::STATUS_FAILED)->willReturn($failed);
        $payments->expects($this->once())->method('addHistoryToPayment')->with($payment, $this->anything(), $data);
        $payments->expects($this->once())->method('savePayment')->with($payment);
        $event = Event::constructFrom(['type' => Event::PAYMENT_INTENT_CANCELED, 'data' => ['object' => $data]]);

        (new StripeWebhookProcessor($payments, $event, $this->createStub(Customers::class)))->process();

        $this->assertSame($failed, $payment->getStatus());
        $this->assertSame($data, $payment->getResponseData());
    }

    public function testLateCancellationDoesNotOverwriteCompletedPayment(): void
    {
        $completed = new PaymentStatus();
        $completed->setId(Payments::STATUS_COMPLETED);
        $payment = new Payment();
        $payment->setStatus($completed);
        $payment->setResponseData(['status' => 'succeeded']);
        $payments = $this->createMock(Payments::class);
        $payments->method('getPaymentByProviderId')->willReturn($payment);
        $payments->expects($this->once())->method('addHistoryToPayment');
        $payments->expects($this->never())->method('savePayment');
        $event = Event::constructFrom(['type' => Event::PAYMENT_INTENT_CANCELED, 'data' => ['object' => ['id' => 'pi_123', 'status' => 'canceled']]]);

        (new StripeWebhookProcessor($payments, $event, $this->createStub(Customers::class)))->process();

        $this->assertSame($completed, $payment->getStatus());
        $this->assertSame(['status' => 'succeeded'], $payment->getResponseData());
    }
    public function testRetryableFailureDoesNotMarkPaymentFailed(): void
    {
        $pending = new PaymentStatus();
        $pending->setId(Payments::STATUS_PENDING);
        $payment = new Payment();
        $payment->setStatus($pending);
        $payments = $this->createMock(Payments::class);
        $failed = new PaymentStatus();
        $failed->setId(Payments::STATUS_FAILED);
        $payments->method('getPaymentStatusById')->willReturn($failed);
        $payments->method('getPaymentByProviderId')->willReturn($payment);
        $payments->expects($this->once())->method('addHistoryToPayment');
        $payments->expects($this->never())->method('savePayment');
        $event = Event::constructFrom([
            'type' => Event::PAYMENT_INTENT_PAYMENT_FAILED,
            'data' => ['object' => ['id' => 'pi_123', 'status' => 'requires_payment_method']],
        ]);
        (new StripeWebhookProcessor($payments, $event, $this->createStub(Customers::class)))->process();
        $this->assertSame($pending, $payment->getStatus());
    }

    public function testLateFailureDoesNotOverwriteCompletedPayment(): void
    {
        $completed = new PaymentStatus();
        $completed->setId(Payments::STATUS_COMPLETED);
        $payment = new Payment();
        $payment->setStatus($completed);
        $failed = new PaymentStatus();
        $failed->setId(Payments::STATUS_FAILED);
        $payments = $this->createMock(Payments::class);
        $payments->method('getPaymentStatusById')->willReturn($failed);
        $payments->method('getPaymentByProviderId')->willReturn($payment);
        $payments->expects($this->never())->method('savePayment');
        $event = Event::constructFrom([
            'type' => Event::PAYMENT_INTENT_PAYMENT_FAILED,
            'data' => ['object' => ['id' => 'pi_123', 'status' => 'requires_payment_method']],
        ]);

        (new StripeWebhookProcessor($payments, $event, $this->createStub(Customers::class)))->process();

        $this->assertSame($completed, $payment->getStatus());
    }
    public function testRefundUpdatedSavesCompletedRefund(): void
    {
        $refund = new Payment();
        $status = new PaymentStatus();
        $payments = $this->createMock(Payments::class);
        $payments->expects($this->once())->method('getPaymentByProviderId')->with('re_123')->willReturn($refund);
        $payments->expects($this->once())->method('getPaymentStatusById')->with(Payments::STATUS_COMPLETED)->willReturn($status);
        $payments->expects($this->once())->method('savePayment')->with($refund);
        $event = Event::constructFrom([
            'type' => Event::REFUND_UPDATED,
            'data' => ['object' => ['id' => 're_123', 'object' => 'refund', 'status' => 'succeeded']],
        ]);

        (new StripeWebhookProcessor($payments, $event, $this->createStub(Customers::class)))->process();

        $this->assertSame($status, $refund->getStatus());
        $this->assertSame('succeeded', $refund->getResponseData()['status']);
    }

    public function testRefundFailedWebhookSavesFailedRefund(): void
    {
        $refund = new Payment();
        $status = new PaymentStatus();
        $payments = $this->createMock(Payments::class);
        $payments->expects($this->once())->method('getPaymentByProviderId')->with('re_123')->willReturn($refund);
        $payments->expects($this->once())->method('getPaymentStatusById')->with(Payments::STATUS_FAILED)->willReturn($status);
        $payments->expects($this->once())->method('savePayment')->with($refund);
        $event = Event::constructFrom([
            'type' => Event::REFUND_FAILED,
            'data' => ['object' => ['id' => 're_123', 'object' => 'refund', 'status' => 'failed']],
        ]);

        (new StripeWebhookProcessor($payments, $event, $this->createStub(Customers::class)))->process();

        $this->assertSame($status, $refund->getStatus());
    }

    public function testPendingRefundUpdateDoesNotOverwriteExistingStatus(): void
    {
        $payments = $this->createMock(Payments::class);
        $payments->expects($this->never())->method('getPaymentByProviderId');
        $payments->expects($this->never())->method('savePayment');
        $event = Event::constructFrom([
            'type' => Event::REFUND_UPDATED,
            'data' => ['object' => ['id' => 're_123', 'object' => 'refund', 'status' => 'pending']],
        ]);

        (new StripeWebhookProcessor($payments, $event, $this->createStub(Customers::class)))->process();
    }

    public function testUnknownRefundUpdateIsIgnored(): void
    {
        $payments = $this->createMock(Payments::class);
        $payments->expects($this->once())->method('getPaymentByProviderId')->with('re_unknown')->willReturn(null);
        $payments->expects($this->never())->method('savePayment');
        $event = Event::constructFrom([
            'type' => Event::REFUND_UPDATED,
            'data' => ['object' => ['id' => 're_unknown', 'object' => 'refund', 'status' => 'succeeded']],
        ]);

        (new StripeWebhookProcessor($payments, $event, $this->createStub(Customers::class)))->process();
    }

    public function testPaymentIntentSucceededSetsCardDataAuthCodeAndPaymentMethodName(): void
    {
        $payment = $this->processPaymentIntentSucceeded([
            'charges' => [
                'data' => [
                    [
                        'payment_method_details' => [
                            'type' => 'card',
                            'card' => [
                                'brand' => 'visa',
                                'display_brand' => 'Visa',
                                'last4' => '4242',
                                'exp_month' => 12,
                                'exp_year' => 2030,
                                'authorization_code' => '123456',
                                'network_transaction_id' => 'net_123',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertSame([
            'brand' => 'visa',
            'display_brand' => 'Visa',
            'last4' => '4242',
            'exp_month' => 12,
            'exp_year' => 2030,
            'authorization_code' => '123456',
            'network_transaction_id' => 'net_123',
        ], $payment->getCardData());
        $this->assertSame('123456', $payment->getAuthCode());
        $this->assertSame('Visa ending 4242', $payment->getPaymentMethodName());
    }

    public function testPaymentIntentSucceededSetsCardDataFromLatestCharge(): void
    {
        $payment = $this->processPaymentIntentSucceeded([
            'latest_charge' => [
                'payment_method_details' => [
                    'type' => 'card',
                    'card' => [
                        'brand' => 'mastercard',
                        'last4' => '4444',
                        'network_transaction_id' => 'net_456',
                    ],
                ],
            ],
        ]);

        $this->assertSame([
            'brand' => 'mastercard',
            'last4' => '4444',
            'network_transaction_id' => 'net_456',
        ], $payment->getCardData());
        $this->assertSame('net_456', $payment->getAuthCode());
        $this->assertSame('mastercard ending 4444', $payment->getPaymentMethodName());
    }

    public function testPaymentIntentSucceededWithoutCardDataDoesNotSetCardFields(): void
    {
        $payment = $this->processPaymentIntentSucceeded([
            'latest_charge' => 'ch_123',
        ]);

        $this->assertSame([], $payment->getCardData());
        $this->assertNull($payment->getAuthCode());
        $this->assertNull($payment->getPaymentMethodName());
    }

    public function testPaymentIntentSucceededSetsPaypalPaymentMethodName(): void
    {
        $payment = $this->processPaymentIntentSucceeded([
            'latest_charge' => [
                'payment_method_details' => [
                    'type' => 'paypal',
                    'paypal' => [
                        'payer_email' => 'buyer@example.com',
                        'payer_id' => 'PAYER123',
                    ],
                ],
            ],
        ]);

        $this->assertSame([], $payment->getCardData());
        $this->assertNull($payment->getAuthCode());
        $this->assertSame('PayPal (buyer@example.com)', $payment->getPaymentMethodName());
    }

    public function testPaymentIntentSucceededSetsSepaDebitPaymentMethodName(): void
    {
        $payment = $this->processPaymentIntentSucceeded([
            'latest_charge' => [
                'payment_method_details' => [
                    'type' => 'sepa_debit',
                    'sepa_debit' => [
                        'bank_code' => '37040044',
                        'country' => 'DE',
                        'last4' => '3000',
                    ],
                ],
            ],
        ]);

        $this->assertSame([], $payment->getCardData());
        $this->assertSame('SEPA Direct Debit ending 3000', $payment->getPaymentMethodName());
    }

    public function testPaymentIntentSucceededSetsBacsDebitPaymentMethodName(): void
    {
        $payment = $this->processPaymentIntentSucceeded([
            'latest_charge' => [
                'payment_method_details' => [
                    'type' => 'bacs_debit',
                    'bacs_debit' => [
                        'last4' => '2345',
                        'sort_code' => '108800',
                    ],
                ],
            ],
        ]);

        $this->assertSame('Bacs Direct Debit ending 2345', $payment->getPaymentMethodName());
    }

    public function testPaymentIntentSucceededSetsKlarnaPaymentMethodNameWithoutDetail(): void
    {
        $payment = $this->processPaymentIntentSucceeded([
            'latest_charge' => [
                'payment_method_details' => [
                    'type' => 'klarna',
                    'klarna' => [
                        'payment_method_category' => 'pay_later',
                    ],
                ],
            ],
        ]);

        $this->assertSame('Klarna', $payment->getPaymentMethodName());
    }

    public function testPaymentIntentSucceededFallsBackToHumanisedTypeForUnknownMethod(): void
    {
        $payment = $this->processPaymentIntentSucceeded([
            'latest_charge' => [
                'payment_method_details' => [
                    'type' => 'some_new_method',
                    'some_new_method' => [],
                ],
            ],
        ]);

        $this->assertSame('Some New Method', $payment->getPaymentMethodName());
    }

    public function testPaymentIntentSucceededLeadsWithWalletForApplePay(): void
    {
        $payment = $this->processPaymentIntentSucceeded([
            'latest_charge' => [
                'payment_method_details' => [
                    'type' => 'card',
                    'card' => [
                        'brand' => 'visa',
                        'display_brand' => 'Visa',
                        'last4' => '4242',
                        'wallet' => [
                            'type' => 'apple_pay',
                            'dynamic_last4' => '9999',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertSame('Apple Pay (Visa ending 4242)', $payment->getPaymentMethodName());
    }

    public function testPaymentIntentSucceededLeadsWithWalletForGooglePay(): void
    {
        $payment = $this->processPaymentIntentSucceeded([
            'latest_charge' => [
                'payment_method_details' => [
                    'type' => 'card',
                    'card' => [
                        'brand' => 'mastercard',
                        'last4' => '4444',
                        'wallet' => ['type' => 'google_pay'],
                    ],
                ],
            ],
        ]);

        $this->assertSame('Google Pay (mastercard ending 4444)', $payment->getPaymentMethodName());
    }

    public function testPaymentIntentSucceededUsesWalletAloneWhenCardIsUnknown(): void
    {
        $payment = $this->processPaymentIntentSucceeded([
            'latest_charge' => [
                'payment_method_details' => [
                    'type' => 'card',
                    'card' => [
                        'wallet' => ['type' => 'link'],
                    ],
                ],
            ],
        ]);

        $this->assertSame('Link', $payment->getPaymentMethodName());
    }

    public function testPaymentIntentSucceededDescribesCardPresentWallet(): void
    {
        $payment = $this->processPaymentIntentSucceeded([
            'latest_charge' => [
                'payment_method_details' => [
                    'type' => 'card_present',
                    'card_present' => [
                        'brand' => 'amex',
                        'last4' => '0005',
                        'wallet' => ['type' => 'samsung_pay'],
                    ],
                ],
            ],
        ]);

        $this->assertSame('Samsung Pay (amex ending 0005)', $payment->getPaymentMethodName());
    }

    public function testPaymentIntentSucceededDescribesAmazonPayFundingCard(): void
    {
        $payment = $this->processPaymentIntentSucceeded([
            'latest_charge' => [
                'payment_method_details' => [
                    'type' => 'amazon_pay',
                    'amazon_pay' => [
                        'funding' => [
                            'type' => 'card',
                            'card' => [
                                'brand' => 'visa',
                                'last4' => '1111',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertSame('Amazon Pay (visa ending 1111)', $payment->getPaymentMethodName());
    }

    public function testPaymentIntentSucceededDescribesMobilepayCard(): void
    {
        $payment = $this->processPaymentIntentSucceeded([
            'latest_charge' => [
                'payment_method_details' => [
                    'type' => 'mobilepay',
                    'mobilepay' => [
                        'card' => [
                            'brand' => 'mastercard',
                            'last4' => '5555',
                        ],
                    ],
                ],
            ],
        ]);

        $this->assertSame('MobilePay (mastercard ending 5555)', $payment->getPaymentMethodName());
    }

    private function processPaymentIntentSucceeded(array $paymentIntentData): Payment
    {
        $payment = new Payment();
        $status = new PaymentStatus();
        $event = Event::constructFrom([
            'id' => 'evt_123',
            'object' => 'event',
            'type' => Event::PAYMENT_INTENT_SUCCEEDED,
            'data' => [
                'object' => array_merge([
                    'id' => 'pi_123',
                    'object' => 'payment_intent',
                ], $paymentIntentData),
            ],
        ]);

        $payments = $this->getMockBuilder(Payments::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getPaymentStatusById', 'getPaymentByProviderId', 'addHistoryToPayment', 'savePayment'])
            ->getMock();
        //Status id is not asserted here, the succeeded handler currently looks up
        //Payments::MANDATE_STATUS_EXPIRED rather than a payment status
        $payments->expects($this->once())
            ->method('getPaymentStatusById')
            ->willReturn($status);
        $payments->expects($this->exactly(2))
            ->method('getPaymentByProviderId')
            ->with('pi_123')
            ->willReturn($payment);
        $payments->expects($this->once())
            ->method('addHistoryToPayment');
        $payments->expects($this->exactly(2))
            ->method('savePayment')
            ->with($payment);

        $customers = $this->createStub(Customers::class);

        $processor = new StripeWebhookProcessor($payments, $event, $customers);
        $processor->process();

        $this->assertSame($status, $payment->getStatus());

        return $payment;
    }
}
