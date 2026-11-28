<?php

namespace Pantono\Payments\Exception;

enum ChargeFailureReason: string
{
    case DECLINED = 'declined';
    case INSUFFICIENT_FUNDS = 'insufficient_funds';
    case EXPIRED_CARD = 'expired_card';
    case AUTHENTICATION_REQUIRED = 'authentication_required';
    case INVALID_MANDATE = 'invalid_mandate';
    case GATEWAY_ERROR = 'gateway_error';

    public static function fromStripe(?string $code, ?string $declineCode = null): self
    {
        if (in_array($code, ['expired_card', 'authentication_required', 'resource_missing', 'payment_method_unactivated'], true)) {
            $declineCode = null;
        }
        return match ($declineCode ?? $code) {
            'insufficient_funds' => self::INSUFFICIENT_FUNDS,
            'expired_card' => self::EXPIRED_CARD,
            'authentication_required' => self::AUTHENTICATION_REQUIRED,
            'resource_missing', 'payment_method_unactivated' => self::INVALID_MANDATE,
            default => self::DECLINED,
        };
    }

    public static function fromBraintree(?string $code): self
    {
        return match ($code) {
            '2001' => self::INSUFFICIENT_FUNDS,
            '2004' => self::EXPIRED_CARD,
            '2099', '81571' => self::AUTHENTICATION_REQUIRED,
            '91518' => self::INVALID_MANDATE,
            '2000', '2002', '2003', '2005', '2006', '2007', '2010', '2011', '2012', '2013', '2014', '2015', '2016', '2017', '2018', '2019', '2020', '2021', '2022', '2023', '2024', '2025', '2026', '2027', '2028', '2029', '2030', '2031', '2032', '2033', '2034', '2035', '2036', '2037', '2038', '2046' => self::DECLINED,
            default => self::GATEWAY_ERROR,
        };
    }
}