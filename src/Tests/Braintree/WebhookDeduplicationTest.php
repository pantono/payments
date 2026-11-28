<?php

namespace Pantono\Payments\Tests\Braintree;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Pantono\Config\Config;
use Pantono\Contracts\Locator\LocatorInterface;
use Pantono\Customers\Customers;
use Pantono\Hydrator\Hydrator;
use Pantono\Logger\Logger;
use Pantono\Payments\Event\PaymentWebhookEvent;
use Pantono\Payments\Model\PaymentGateway;
use Pantono\Payments\Model\PaymentProvider;
use Pantono\Payments\Model\PaymentWebhook;
use Pantono\Payments\Payments;
use Pantono\Payments\Provider\Braintree;
use Pantono\Payments\Repository\PaymentsRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;

class WebhookDeduplicationTest extends TestCase
{
    public function testThreeSignedDeliveriesDispatchOnce(): void
    {
        $repository = $this->createMock(PaymentsRepository::class);
        $conflict = $this->createStub(UniqueConstraintViolationException::class);
        $stored = null;
        $repository->method('saveWebhook')->willReturnCallback(function (PaymentWebhook $webhook) use (&$stored, $conflict): void {
            if ($webhook->getId() !== null) {
                return;
            }
            if ($stored !== null && $webhook->getEventId() === $stored->getEventId()) {
                throw $conflict;
            }
            $webhook->setId(42);
            $stored = $webhook;
        });
        $repository->method('getWebhookByEventId')->willReturn(['id' => 42]);
        $hydrator = $this->createStub(Hydrator::class);
        $hydrator->method('hydrate')->willReturnCallback(function () use (&$stored) { return $stored; });
        $dispatcher = new EventDispatcher();
        $queued = 0;
        $dispatcher->addListener(PaymentWebhookEvent::class, function () use (&$queued) { $queued++; });
        $payments = $this->payments($repository, $hydrator, $dispatcher);
        $gateway = $this->gateway();
        $request = $this->request();
        $first = $payments->ingestWebhook($gateway, $request);
        self::assertTrue($first->isVerified());
        self::assertNotNull($first->getEventId());
        self::assertSame($first, $payments->ingestWebhook($gateway, $request));
        self::assertSame($first, $payments->ingestWebhook($gateway, $request));
        self::assertSame(1, $queued);
        self::assertTrue($first->isVerified());
        self::assertStringStartsWith('braintree:', $first->getEventId());
    }

    public function testInvalidSignatureDoesNotClaimEventId(): void
    {
        $provider = $this->braintree();
        $provider->setGateway($this->gateway());
        $webhook = new PaymentWebhook();
        $webhook->setData($this->request('bad')->request->all());
        self::assertNull($provider->getVerifiedWebhookEventId($webhook));
        self::assertFalse($webhook->isVerified());
    }

    private function payments(PaymentsRepository $repository, Hydrator $hydrator, EventDispatcher $dispatcher): Payments
    {
        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('getClassAutoWire')->willReturn($this->braintree());
        return new Payments($repository, $hydrator, $dispatcher, $this->createStub(Config::class), $locator);
    }

    private function braintree(): Braintree
    {
        $logger = $this->createStub(Logger::class);
        $logger->method('createDatabaseLogger')->willReturn($this->createStub(\Pantono\Logger\Logger\DatabaseLoggerInstance::class));
        return new Braintree($this->createStub(Session::class), $this->createStub(Customers::class), $logger);
    }

    private function gateway(): PaymentGateway
    {
        $provider = new PaymentProvider();
        $provider->setController(Braintree::class);
        $gateway = new PaymentGateway();
        $gateway->setId(1);
        $gateway->setProvider($provider);
        $gateway->setSettings(['environment' => 'sandbox', 'merchantId' => 'merchant', 'publicKey' => 'public', 'privateKey' => 'private']);
        return $gateway;
    }

    private function request(?string $signature = null): Request
    {
        $payload = base64_encode('<notification><kind>subscription_went_active</kind><timestamp type="datetime">2025-01-01T00:00:00Z</timestamp><subject><subscription><id>sub_1</id></subscription></subject></notification>');
        return Request::create('/', 'POST', ['bt_payload' => $payload, 'bt_signature' => $signature ?? 'public|' . \Braintree\Digest::hexDigestSha1('private', $payload)]);
    }
}