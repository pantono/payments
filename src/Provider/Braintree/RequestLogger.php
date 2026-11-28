<?php

namespace Pantono\Payments\Provider\Braintree;

use Braintree\Result\Error;
use Psr\Log\LoggerInterface;

class RequestLogger
{
    // Only diagnostic fields are retained; new SDK fields are redacted by default.
    private const array FIELDS = [
        'id', 'transactionId', 'customerId', 'merchantAccountId', 'amount',
        'currencyIsoCode', 'status', 'type', 'success', 'refundedTransactionId',
        'processorResponseCode', 'processorSettlementResponseCode',
        'gatewayRejectionReason', 'code', 'attribute', 'submitForSettlement', 'makeDefault',
    ];
    private const array CONTAINERS = [
        'transaction', 'customer', 'paymentMethod', 'options', 'params', 'errors',
        'verification', 'creditCardVerification',
    ];

    public function __construct(private LoggerInterface $logger)
    {
    }

    /**
     * @template T
     * @param callable(): T $request
     * @return T
     */
    public function request(string $operation, array $parameters, callable $request): mixed
    {
        $context = ['request_id' => uniqid('braintree_', true), 'operation' => $operation];
        $started = microtime(true);
        $this->write(false, 'Braintree request', $context + ['request' => $parameters]);

        try {
            $result = $request();
        } catch (\Throwable $exception) {
            // Exception messages can contain credentials or echoed request data.
            $this->write(true, 'Braintree request failed', $context + [
                'duration_ms' => (microtime(true) - $started) * 1000,
                'exception' => $exception::class,
                'exception_code' => $exception->getCode(),
            ]);
            throw $exception;
        }

        $this->write($result instanceof Error, 'Braintree response', $context + [
            'duration_ms' => (microtime(true) - $started) * 1000,
            'response' => $result,
        ]);

        return $result;
    }

    private function write(bool $failed, string $message, array $context): void
    {
        try {
            foreach (['request', 'response'] as $key) {
                if (array_key_exists($key, $context)) {
                    $context[$key] = $this->redact($context[$key]);
                }
            }
            if ($failed) {
                $this->logger->error($message, $context);
            } else {
                $this->logger->info($message, $context);
            }
        } catch (\Throwable) {
            // A logging failure must not turn a successful charge/refund into a retry.
        }
    }

    private function redact(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 10) {
            return '[REDACTED]';
        }
        if ($value instanceof Error) {
            $errors = [];
            foreach ($value->errors->deepAll() as $error) {
                $errors[] = ['code' => $error->code, 'attribute' => $error->attribute];
            }
            $value = array_merge($value->jsonSerialize(), ['success' => false, 'errors' => $errors]);
        } elseif ($value instanceof \JsonSerializable) {
            $value = $value->jsonSerialize();
        }
        if (!is_array($value)) {
            return $value === null || is_bool($value) ? $value : '[REDACTED]';
        }

        $redacted = [];
        foreach ($value as $key => $item) {
            if (in_array($key, self::FIELDS, true) && (is_scalar($item) || $item === null)) {
                $redacted[$key] = $item;
            } elseif (is_int($key) || in_array($key, self::CONTAINERS, true)) {
                $redacted[$key] = $this->redact($item, $depth + 1);
            } else {
                $redacted[$key] = '[REDACTED]';
            }
        }
        return $redacted;
    }
}
