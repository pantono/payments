<?php

namespace Pantono\Payments\Tests;

use Pantono\Payments\Exception\ChargeFailedException;
use Pantono\Payments\Exception\ChargeFailureReason;
use Pantono\Payments\Exception\UnableToChargeMandate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ChargeFailureReasonTest extends TestCase
{
    public static function stripeCodes(): array
    {
        return [
            ['card_declined', 'generic_decline', ChargeFailureReason::DECLINED],
            ['card_declined', 'insufficient_funds', ChargeFailureReason::INSUFFICIENT_FUNDS],
            ['expired_card', null, ChargeFailureReason::EXPIRED_CARD],
            ['authentication_required', null, ChargeFailureReason::AUTHENTICATION_REQUIRED],
            ['resource_missing', null, ChargeFailureReason::INVALID_MANDATE],
        ];
    }

    #[DataProvider('stripeCodes')]
    public function testStripeCodes(string $code, ?string $declineCode, ChargeFailureReason $reason): void
    {
        $this->assertSame($reason, ChargeFailureReason::fromStripe($code, $declineCode));
    }

    public static function braintreeCodes(): array
    {
        return [
            ['2038', ChargeFailureReason::DECLINED],
            ['2001', ChargeFailureReason::INSUFFICIENT_FUNDS],
            ['2004', ChargeFailureReason::EXPIRED_CARD],
            ['2099', ChargeFailureReason::AUTHENTICATION_REQUIRED],
            ['91518', ChargeFailureReason::INVALID_MANDATE],
            ['3000', ChargeFailureReason::GATEWAY_ERROR],
            [null, ChargeFailureReason::GATEWAY_ERROR],
        ];
    }

    #[DataProvider('braintreeCodes')]
    public function testBraintreeCodes(?string $code, ChargeFailureReason $reason): void
    {
        $this->assertSame($reason, ChargeFailureReason::fromBraintree($code));
    }

    public function testExceptionRemainsCompatible(): void
    {
        $exception = new ChargeFailedException('Declined', ChargeFailureReason::DECLINED);
        $this->assertInstanceOf(UnableToChargeMandate::class, $exception);
        $this->assertSame(ChargeFailureReason::DECLINED, $exception->getReason());
    }
}