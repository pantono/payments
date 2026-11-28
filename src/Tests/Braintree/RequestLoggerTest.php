<?php

namespace Pantono\Payments\Tests\Braintree;

use Braintree\Result\Error;
use Braintree\Result\Successful;
use Braintree\Transaction;
use Pantono\Payments\Provider\Braintree\RequestLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

class RequestLoggerTest extends TestCase
{
    public function testLogsRefundRequestAndResultWithoutChangingEither(): void
    {
        $logger = $this->logger();
        $requestLogger = new RequestLogger($logger);
        $params = ['transactionId' => 'sale123', 'amount' => '12.34'];
        $result = new Successful(Transaction::factory([
            'id' => 'refund123', 'amount' => '12.34', 'status' => 'submitted_for_settlement',
        ]), 'transaction');
        $calls = 0;
        $returned = $requestLogger->request('transaction.refund', $params, function () use ($result, &$calls, $logger) {
            $this->assertCount(1, $logger->entries);
            $calls++;
            return $result;
        });

        $this->assertSame($result, $returned);
        $this->assertSame(1, $calls);
        $this->assertCount(2, $logger->entries);
        $request = $logger->entries[0]['context'];
        $response = $logger->entries[1]['context'];
        $this->assertSame($params, $request['request']);
        $this->assertSame('transaction.refund', $request['operation']);
        $this->assertSame($request['request_id'], $response['request_id']);
        $this->assertSame('refund123', $response['response']['transaction']['id']);
        $this->assertSame('12.34', $response['response']['transaction']['amount']);
        $this->assertTrue($response['response']['success']);
        $this->assertGreaterThanOrEqual(0, $response['duration_ms']);
    }

    public function testRedactsSecretsPersonalDataAndUnknownFields(): void
    {
        $logger = $this->logger();
        $params = [
            'amount' => '1.25', 'paymentMethodNonce' => 'nonce-secret',
            'paymentMethodToken' => 'token-secret', 'deviceData' => 'device-secret',
            'privateKey' => 'key-secret', 'customer' => ['email' => 'private@example.com'],
            'creditCard' => ['number' => '4111111111111111', 'cvv' => '987'],
            'options' => ['submitForSettlement' => true],
            'unknownField' => ['id' => 'unknown-secret'],
        ];
        $token = (new RequestLogger($logger))->request('clientToken.generate', $params,
            function () use ($params) {
                $this->assertSame('nonce-secret', $params['paymentMethodNonce']);
                return 'generated-secret';
            });

        $this->assertSame('generated-secret', $token);
        $logged = $logger->entries[0]['context']['request'];
        $this->assertSame('1.25', $logged['amount']);
        $this->assertTrue($logged['options']['submitForSettlement']);
        $this->assertSame('[REDACTED]', $logged['customer']['email']);
        $this->assertSame('[REDACTED]', $logged['creditCard']);
        $this->assertSame('[REDACTED]', $logged['unknownField']);
        $this->assertSame('[REDACTED]', $logger->entries[1]['context']['response']);
        $encoded = json_encode($logger->entries, JSON_THROW_ON_ERROR);
        foreach (['nonce-secret', 'token-secret', 'device-secret', 'key-secret', 'private@example.com', '4111111111111111', 'generated-secret'] as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
        }
    }

    public function testLogsValidationCodesAndRedactsEchoedData(): void
    {
        $logger = $this->logger();
        $result = new Error([
            'message' => 'secret echoed in message',
            'params' => ['paymentMethodNonce' => 'secret-nonce', 'amount' => '0.00'],
            'errors' => ['errors' => [[
                'code' => '81531', 'attribute' => 'amount', 'message' => 'secret echoed in error',
            ]]],
        ]);
        $this->assertSame($result, (new RequestLogger($logger))->request('transaction.refund', [], fn() => $result));
        $this->assertSame('error', $logger->entries[1]['level']);
        $response = $logger->entries[1]['context']['response'];
        $this->assertFalse($response['success']);
        $this->assertSame([['code' => '81531', 'attribute' => 'amount']], $response['errors']);
        $this->assertSame('0.00', $response['params']['amount']);
        $this->assertStringNotContainsString('secret', json_encode($logger->entries, JSON_THROW_ON_ERROR));
    }

    public function testLogsAndRethrowsOriginalExceptionWithoutItsMessage(): void
    {
        $logger = $this->logger();
        $exception = new \RuntimeException('secret request body', 42);
        try {
            (new RequestLogger($logger))->request('transaction.refund', [], fn() => throw $exception);
            $this->fail('Expected the original exception');
        } catch (\RuntimeException $caught) {
            $this->assertSame($exception, $caught);
        }
        $this->assertSame('error', $logger->entries[1]['level']);
        $context = $logger->entries[1]['context'];
        $this->assertSame(\RuntimeException::class, $context['exception']);
        $this->assertSame(42, $context['exception_code']);
        $this->assertStringNotContainsString('secret', json_encode($logger->entries, JSON_THROW_ON_ERROR));
    }

    public function testLoggingFailureDoesNotChangeResultOrMaskGatewayException(): void
    {
        $logger = $this->logger();
        $logger->fail = true;
        $requestLogger = new RequestLogger($logger);
        $result = new \stdClass();
        $this->assertSame($result, $requestLogger->request('transaction.sale', [], fn() => $result));

        $exception = new \RuntimeException('Gateway failed');
        $this->expectExceptionObject($exception);
        $requestLogger->request('transaction.sale', [], fn() => throw $exception);
    }

    private function logger(): RecordingLogger
    {
        return new RecordingLogger();
    }
}

class RecordingLogger extends AbstractLogger
{
    public array $entries = [];
    public bool $fail = false;

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if ($this->fail) {
            throw new \RuntimeException('Log database unavailable');
        }
        $this->entries[] = compact('level', 'message', 'context');
    }
}
