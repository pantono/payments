<?php

namespace Pantono\Payments\Provider;

use Pantono\Payments\Model\Payment;
use Braintree\Gateway;
use Symfony\Component\HttpFoundation\Session\Session;
use Pantono\Payments\Payments;
use Braintree\Result\Successful;
use Pantono\Payments\Model\PaymentMandate;
use Braintree\CustomerSearch;
use Pantono\Customers\Customers;
use Braintree\Result\Error;
use Pantono\Payments\Model\PaymentWebhook;
use Symfony\Component\HttpFoundation\ParameterBag;
use Pantono\Payments\Exception\RefundFailedException;
use Braintree\Transaction;
use Braintree\Exception\NotFound;
use Pantono\Logger\Logger;
use Pantono\Payments\Provider\Braintree\RequestLogger;
use Pantono\Payments\Exception\GenericMandateException;
use Pantono\Payments\Exception\InvalidCallbackData;
use Pantono\Payments\Exception\InvalidMandateCustomerData;
use Pantono\Payments\Exception\InvalidPaymentGatewayConfiguration;
use Pantono\Payments\Exception\ChargeFailedException;
use Pantono\Payments\Exception\InvalidMandateException;
use Pantono\Payments\Exception\ChargeFailureReason;
use Pantono\Payments\Exception\UnableToChargeMandate;

class Braintree extends AbstractProvider
{
    public const int PROVIDER_ID = 2;
    private Session $session;
    private Customers $customers;
    private ?Gateway $gateway = null;
    private RequestLogger $requestLogger;

    public function __construct(Session $session, Customers $customers, Logger $logger)
    {
        $this->session = $session;
        $this->customers = $customers;
        $this->requestLogger = new RequestLogger($logger->createDatabaseLogger('braintree'));
    }

    public function supportsRecurring(): bool
    {
        return true;
    }

    public function updatePaymentDetails(Payment $payment): void
    {
        if (!$payment->getProviderId()) {
            return;
        }
        $transaction = $this->requestLogger->request('transaction.find', ['transactionId' => $payment->getProviderId()],
            fn() => $this->createClient()->transaction()->find($payment->getProviderId()));
        if ($transaction instanceof Transaction) {
            if ($payment->getMandate() !== null) {
                $this->updateMandatePayment($payment, $transaction);
            } else {
                $this->updatePaymentSuccess($payment, $transaction);
            }
        }
    }

    public function chargeMandate(PaymentMandate $mandate, int $amountInPence, string $description, ?string $idempotencyKey = null): Payment
    {
        if ($idempotencyKey !== null) {
            throw new UnableToChargeMandate('Braintree does not support idempotency keys for mandate charges');
        }
        $status = $this->payments->getPaymentStatusById(Payments::STATUS_PENDING);
        if ($status === null) {
            throw new \RuntimeException('Payment status not set');
        }
        if ($mandate->getDeletedAt() !== null || !$mandate->getStatus() || $mandate->getStatus()->isActive() === false) {
            throw new InvalidMandateException('Mandate is not available to charge');
        }
        if ($mandate->getPaymentGateway() === null) {
            throw new InvalidMandateException('Mandate is not available to charge');
        }
        if (!$mandate->getReference()) {
            throw new InvalidMandateException('Invalid mandate reference');
        }
        $customerId = $mandate->getCustomer()?->getExternalIdByType('braintree')?->getIdentifier();
        if (!$customerId) {
            throw new InvalidMandateException('Customer cannot be created on braintree');
        }
        $saleParams = [
            'amount' => $amountInPence / 100,
            'paymentMethodToken' => $mandate->getReference(),
            'options' => [
                'submitForSettlement' => True
            ]
        ];
        if ($this->getGateway()->getSetting('merchantAccountId')) {
            $saleParams['merchantAccountId'] = $this->getGateway()->getSetting('merchantAccountId');
        }
        try {
            $result = $this->requestLogger->request('transaction.sale', $saleParams,
                fn() => $this->createClient()->transaction()->sale($saleParams));
        } catch (\Throwable $e) {
            throw new UnableToChargeMandate($e->getMessage(), 0, $e);
        }
        $payment = new Payment();
        $payment->setMandate($mandate);
        $payment->setDateCreated(new \DateTimeImmutable());
        $payment->setDateUpdated(new \DateTimeImmutable());
        $payment->setAmount($amountInPence);
        if ($mandate->getPaymentGateway()) {
            $payment->setGateway($mandate->getPaymentGateway());
        }
        $payment->setStatus($status);
        if ($result instanceof Successful) {
            $transaction = $result->transaction ?? null;
            if (!$transaction instanceof Transaction) {
                throw new UnableToChargeMandate('Braintree returned a success without a transaction');
            }
            if ($this->isTerminalMandateFailure($transaction->status ?? null)) {
                if (!$this->payments->getPaymentStatusById(Payments::STATUS_FAILED)) {
                    throw new ChargeFailedException('Braintree transaction ' . $transaction->status . ' (' . ($transaction->id ?? 'unknown') . '); failed payment status not configured', ChargeFailureReason::fromBraintree($transaction->processorResponseCode ?? null));
                }
                $this->updateMandatePayment($payment, $transaction);
                throw new ChargeFailedException('Braintree transaction ' . $transaction->status, ChargeFailureReason::fromBraintree($transaction->processorResponseCode ?? null), $payment);
            }
            $this->updateMandatePayment($payment, $transaction);
        } elseif ($result instanceof Error) {
            $transaction = $result->transaction;
            $code = $transaction?->processorResponseCode;
            if (!$code) {
                $errors = $result->errors->deepAll();
                $code = $errors[0]->code ?? null;
            }
            $reason = ChargeFailureReason::fromBraintree($code === null ? null : (string)$code);
            $terminal = $this->isTerminalMandateFailure($transaction?->status) || ($transaction === null && $reason !== ChargeFailureReason::GATEWAY_ERROR);
            if ($transaction) {
                $payment->setProviderId($transaction->id ?? null);
                $payment->setReference($transaction->id ?? null);
            }
            if ($terminal) {
                $failed = $this->payments->getPaymentStatusById(Payments::STATUS_FAILED);
                if (!$failed) {
                    throw new ChargeFailedException(($result->message ?? 'Braintree charge failed') . ' (transaction ' . ($transaction?->id ?? 'unknown') . '); failed payment status not configured', $reason);
                }
                $payment->setStatus($failed);
            }
            $payment->setResponseData($result->toArray());
            $this->payments->savePayment($payment);
            if ($terminal) {
                throw new ChargeFailedException($result->message ?? 'Braintree charge failed', $reason, $payment);
            }
            throw new UnableToChargeMandate($result->message ?? 'Braintree charge outcome is unknown');
        } else {
            throw new UnableToChargeMandate('Unexpected Braintree charge response');
        }
        return $payment;
    }

    private function isTerminalMandateFailure(?string $status): bool
    {
        return in_array($status, ['processor_declined', 'gateway_rejected', 'failed', 'settlement_declined', 'voided'], true);
    }

    private function updateMandatePayment(Payment $payment, Transaction $transaction): void
    {
        $statusId = match (true) {
            $transaction->status === 'settled' => Payments::STATUS_COMPLETED,
            $this->isTerminalMandateFailure($transaction->status ?? null) => Payments::STATUS_FAILED,
            default => Payments::STATUS_PENDING,
        };
        $status = $this->payments->getPaymentStatusById($statusId);
        if ($statusId === Payments::STATUS_FAILED && !$status) {
            throw new \RuntimeException('Failed payment status not configured');
        }
        if ($status) {
            $payment->setStatus($status);
        }
        $payment->setProviderId($transaction->id);
        $payment->setReference($transaction->id);
        $payment->setResponseData($transaction->toArray());
        foreach ($transaction->statusHistory ?? [] as $item) {
            $this->payments->addHistoryToPayment($payment, 'Braintree: ' . $item->status, $item->toArray(), $item->timestamp);
        }
        $this->updatePaymentInstrument($payment, $transaction);
        $payment->setAuthCode($transaction->processorAuthorizationCode ?? null);
        $payment->setCurrency($transaction->currencyIsoCode ?? null);
        $this->payments->savePayment($payment);
    }

    public function detachMandate(PaymentMandate $mandate): void
    {
        $reference = $mandate->getReference();
        if (!$reference) {
            throw new InvalidMandateException('Invalid mandate reference');
        }
        /** @var Successful|Error $result */
        $result = $this->requestLogger->request('paymentMethod.delete', ['paymentMethodToken' => $reference],
            fn() => $this->createClient()->paymentMethod()->delete($reference));
        if (!$result->success) {
            throw new GenericMandateException($result->message ?? 'Unable to detach mandate');
        }
    }

    public function initiatePayment(Payment $payment): void
    {
        $params = [];
        if ($payment->getDataField('customer_id')) {
            $params['customerId'] = $payment->getDataField('customer_id');
        }
        $payment->setRequestData($params);
        $token = $this->requestLogger->request('clientToken.generate', $params,
            fn() => $this->createClient()->clientToken()->generate($params));
        $payment->setDataValue('client_token', $token);
        $this->session->set('payment_id', $payment->getId());
        $this->payments->savePayment($payment);
    }

    public function handleResponseData(array $data): ?Payment
    {
        $paymentId = $data['payment_id'] ?? null;
        $paymentMethodNonce = $data['payment_method_nonce'] ?? null;
        $paymentDeviceData = $data['payment_device_data'] ?? null;
        if (!$paymentId || !$paymentMethodNonce) {
            throw new InvalidCallbackData('Payment information not set');
        }
        $payment = $this->payments->getPaymentById($paymentId);
        if (!$payment) {
            throw new InvalidCallbackData('Payment not found');
        }
        $saleParams = [
            'amount' => $payment->getAmount() / 100,
            'paymentMethodNonce' => $paymentMethodNonce,
            'deviceData' => $paymentDeviceData,
            'options' => [
                'submitForSettlement' => True
            ]
        ];
        if ($this->getGateway()->getSetting('merchantAccountId')) {
            $saleParams['merchantAccountId'] = $this->getGateway()->getSetting('merchantAccountId');
        }
        $result = $this->requestLogger->request('transaction.sale', $saleParams,
            fn() => $this->createClient()->transaction()->sale($saleParams));
        if ($result instanceof Successful) {
            $this->updatePaymentSuccess($payment, $result->transaction);
        } else {
            $this->updatePaymentError($payment, $result);
        }
        return $payment;
    }

    public function initiateMandate(PaymentMandate $mandate): void
    {
        $customer = $mandate->getCustomer();
        if (!$customer) {
            throw new InvalidMandateCustomerData('Customer not available on mandate record');
        }
        $braintreeId = $customer->getExternalIdByType('braintree');
        if (!$braintreeId) {
            $email = (string)$customer->getDetails()?->getEmail();
            $current = $this->findCustomerRecord($email);
            if (!$current) {
                $details = $customer->getDetails();
                if (!$details) {
                    throw new InvalidMandateCustomerData('Customer details not set');
                }
                $params = [
                    'firstName' => $details->getForename(),
                    'lastName' => $details->getSurname(),
                    'email' => $details->getEmail(),
                    'phone' => $details->getMobileNumber()
                ];
                $result = $this->requestLogger->request('customer.create', $params,
                    fn() => $this->createClient()->customer()->create($params));
                if (!$result->success) {
                    throw new InvalidMandateCustomerData('Unable to create customer record');
                }
                $current = $result->customer->id;
            }
            $customer->updateExternalId('braintree', $current);
            $this->customers->saveCustomer($customer);
            $braintreeId = $customer->getExternalIdByType('braintree');
        }
        $params = [];
        if ($braintreeId && $braintreeId->getIdentifier()) {
            $params['customerId'] = $braintreeId->getIdentifier();
        }
        $token = $this->requestLogger->request('clientToken.generate', $params,
            fn() => $this->createClient()->clientToken()->generate($params));
        $mandate->setDataValue('token', $token);
        $this->payments->saveMandate($mandate);
    }

    public function processMandate(PaymentMandate $mandate, array $data): void
    {
        $nonce = $data['payment_method_nonce'] ?? null;
        $deviceData = $data['payment_device_data'] ?? null;

        $braintreeId = $mandate->getCustomer()?->getExternalIdByType('braintree')?->getIdentifier();
        if (!$braintreeId) {
            throw new InvalidMandateCustomerData('Customer cannot be created on braintree');
        }
        $params = [
            'customerId' => $braintreeId,
            'paymentMethodNonce' => $nonce,
            'deviceData' => $deviceData,
            'options' => [
                'makeDefault' => true
            ]
        ];
        $result = $this->requestLogger->request('paymentMethod.create', $params,
            fn() => $this->createClient()->paymentMethod()->create($params));
        if ($result instanceof Error) {
            $mandate->setDataValue('setup_error', $result->message);
            $status = $this->payments->getMandateStatusById(Payments::MANDATE_STATUS_ERROR);
            if ($status) {
                $mandate->setStatus($status);
            }
        }
        if ($result instanceof Successful) {
            $mandate->setDataValue('payment_method_nonce', $nonce);
            $mandate->setDataValue('payment_device_data', $deviceData);
            $status = $this->payments->getMandateStatusById(Payments::MANDATE_STATUS_ACTIVE);
            if ($status) {
                $mandate->setStatus($status);
            }
            $mandate->setReference($result->paymentMethod->token);
            $mandate->setStartDate(new \DateTimeImmutable());
            $mandate->setResponseData($result->paymentMethod->toArray());
        }
        $this->payments->saveMandate($mandate);
    }

    public function getVerifiedWebhookEventId(PaymentWebhook $webhook): ?string
    {
        $data = $webhook->getData();
        if (!isset($data['bt_signature'], $data['bt_payload']) || !is_string($data['bt_signature']) || !is_string($data['bt_payload'])) {
            return null;
        }
        try {
            $notification = $this->createClient()->webhookNotification()->parse($data['bt_signature'], $data['bt_payload']);
        } catch (\Braintree\Exception\InvalidSignature $e) {
            return null;
        }
        $webhook->setVerified(true);
        $webhook->setDecodedData($notification->toArray());
        return 'braintree:' . hash('sha256', base64_decode($data['bt_payload'], true));
    }

    public function ingestWebhook(PaymentWebhook $webhook): void
    {
        $data = new ParameterBag($webhook->getData());
        if (!$data->has('bt_signature') || !$data->has('bt_payload')) {
            $webhook->setVerified(false);
            $webhook->setProcessed(false);
            return;
        }
        $output = $this->createClient()->webhookNotification()->parse($data->get('bt_signature'), $data->get('bt_payload'));
        $webhook->setDecodedData($output->toArray());
        $this->payments->saveWebhook($webhook);
    }

    public function performRefund(Payment $payment, int $amountInPence): void
    {
        try {
            $parent = $payment->getParentPayment();
            if (!$parent || !$parent->getProviderId()) {
                throw new RefundFailedException('The original payment has no provider reference, so it can\'t be refunded automatically');
            }
            $id = $parent->getProviderId();
            try {
                $current = $this->requestLogger->request('transaction.find', ['transactionId' => $id],
                    fn() => $this->createClient()->transaction()->find($id));
            } catch (NotFound $e) {
                throw new RefundFailedException('Parent transaction does not exist');
            }
            if ($current instanceof NotFound) {
                throw new RefundFailedException('Parent transaction does not exist');
            }
            $transData = $current->toArray();
            $status = $transData['status'] ?? null;
            $method = 'refund';
            if (in_array($status, ['authorized', 'submitted_for_settlement', 'settling', 'settlement_pending'], true)) {
                if (in_array($status, ['settling', 'settlement_pending'], true) ||
                    ($amountInPence !== 0 && $amountInPence !== $parent->getAmount())) {
                    throw new RefundFailedException('This payment has not settled yet, so only the full amount can be cancelled when voidable. Try a refund after it settles (usually the next working day).');
                }
                $method = 'void';
                $result = $this->requestLogger->request('transaction.void', ['transactionId' => $id],
                    fn() => $this->createClient()->transaction()->void($id));
            } elseif ($amountInPence !== 0) {
                $amount = number_format($amountInPence / 100, 2, '.', '');
                $result = $this->requestLogger->request('transaction.refund', [
                    'transactionId' => $id, 'amount' => $amount,
                ], fn() => $this->createClient()->transaction()->refund($id, $amount));
            } else {
                $result = $this->requestLogger->request('transaction.refund', ['transactionId' => $id],
                    fn() => $this->createClient()->transaction()->refund($id));
            }
            if (!$result instanceof Successful) {
                throw new RefundFailedException($result instanceof Error ? ($result->message ?? 'Unknown Error') : 'Unknown Error');
            }
        } catch (\Throwable $e) {
            $failedStatus = $this->payments->getPaymentStatusById(Payments::STATUS_FAILED);
            if ($failedStatus) {
                $payment->setStatus($failedStatus);
            }
            $payment->setResponseData(['error' => $e->getMessage()]);
            $this->payments->savePayment($payment);
            throw $e;
        }
        $this->updatePaymentSuccess($payment, $result->transaction, $method === 'void');
    }

    private function updatePaymentSuccess(Payment $payment, Transaction $transaction, bool $void = false): void
    {
        $status = $this->payments->getPaymentStatusById(Payments::STATUS_COMPLETED);
        if ($status) {
            $payment->setStatus($status);
        }
        $payment->setProviderId($transaction->id);
        $response = $transaction->toArray();
        if ($void) {
            $response['method'] = 'void';
        }
        $payment->setResponseData($response);
        foreach ($transaction->statusHistory as $item) {
            $this->payments->addHistoryToPayment($payment, 'Braintree: ' . $item->status, $item->toArray(), $item->timestamp);
        }
        $this->updatePaymentInstrument($payment, $transaction);
        $payment->setAuthCode($transaction->processorAuthorizationCode);;
        $payment->setCurrency($transaction->currencyIsoCode);
        $this->payments->savePayment($payment);
    }

    private function updatePaymentInstrument(Payment $payment, Transaction $transaction): void
    {
        $type = $transaction->paymentInstrumentType ?? 'credit_card';
        $payment->setCardData([]);
        if ($type === 'credit_card') {
            $details = $transaction->creditCardDetails ?? null;
            $payment->setCardData($details?->toArray() ?? []);
            $payment->setPaymentMethodName($details->maskedNumber ?? $type);
        } elseif ($type === 'paypal_account') {
            $email = $transaction->paypalDetails->payerEmail ?? null;
            $payment->setPaymentMethodName($email ? 'PayPal (' . $email . ')' : 'PayPal');
        } else {
            $property = match ($type) {
                'apple_pay_card' => 'applePayCardDetails',
                'android_pay_card', 'google_pay_card' => 'googlePayCardDetails',
                default => null,
            };
            $details = $property ? ($transaction->$property ?? null) : null;
            $payment->setPaymentMethodName(($details->description ?? null) ?: $type);
        }
    }

    private function updatePaymentError(Payment $payment, Error $error): void
    {
        $status = $this->payments->getPaymentStatusById(Payments::STATUS_FAILED);
        if ($status) {
            $payment->setStatus($status);
        }
        $payment->setResponseData($error->toArray());
        $this->payments->savePayment($payment);
    }

    private function findCustomerRecord(string $email): ?string
    {
        // firstItem() fetches the result lazily, so include it in the logged operation.
        $customer = $this->requestLogger->request('customer.search', ['email' => $email],
            fn() => $this->createClient()->customer()->search([
                CustomerSearch::email()->is($email)
            ])->firstItem());
        if ($customer) {
            return $customer->id;
        }
        return null;
    }

    public function createClient(): Gateway
    {
        if (!$this->gateway) {
            if (!$this->getGateway()->getSetting('environment') ||
                !$this->getGateway()->getSetting('merchantId') ||
                !$this->getGateway()->getSetting('publicKey') ||
                !$this->getGateway()->getSetting('privateKey')
            ) {
                throw new InvalidPaymentGatewayConfiguration('Braintree API key not set');
            }
            $this->gateway = new Gateway([
                'environment' => $this->getGateway()->getSetting('environment'),
                'merchantId' => $this->getGateway()->getSetting('merchantId'),
                'publicKey' => $this->getGateway()->getSetting('publicKey'),
                'privateKey' => $this->getGateway()->getSetting('privateKey'),
            ]);
        }
        return $this->gateway;
    }
}
