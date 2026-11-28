<?php

namespace Pantono\Payments\Tests\Stripe;

use Pantono\Customers\Customers;
use Pantono\Hydrator\Hydrator;
use Pantono\Logger\Logger;
use Pantono\Payments\Model\PaymentGateway;
use Pantono\Payments\Model\PaymentWebhook;
use Pantono\Payments\Provider\Stripe;
use Pantono\Payments\Repository\StripeRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

class WebhookEventIdTest extends TestCase
{
    public function testOnlyAuthenticatedEventIdsAreTrusted(): void
    {
        $provider = new Stripe($this->createStub(StripeRepository::class), $this->createStub(Hydrator::class), $this->createStub(Customers::class), $this->createStub(Logger::class));
        $gateway = new PaymentGateway();
        $gateway->setSettings(['stripe_webhook_secret' => 'secret']);
        $provider->setGateway($gateway);
        $payload = '{"id":"evt_123","object":"event","type":"payment_intent.created","data":{"object":{"id":"pi_123"}}}';
        $time = time();
        $webhook = new PaymentWebhook();
        $webhook->setRequest(Request::create('/', 'POST', [], [], [], [], $payload));
        $webhook->setHeaders(['stripe-signature' => ['invalid']]);
        self::assertNull($provider->getVerifiedWebhookEventId($webhook));
        self::assertFalse($webhook->isVerified());
        $webhook->setHeaders(['stripe-signature' => ['t=' . $time . ',v1=' . hash_hmac('sha256', $time . '.' . $payload, 'secret')]]);
        self::assertSame('evt_123', $provider->getVerifiedWebhookEventId($webhook));
        self::assertTrue($webhook->isVerified());
    }
}