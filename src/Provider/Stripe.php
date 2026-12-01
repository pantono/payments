<?php

namespace Pantono\Payments\Provider;

use Pantono\Payments\Model\Payment;
use Pantono\Payments\Model\PaymentMandate;
use Stripe\StripeClient;
use Pantono\Payments\Repository\StripeRepository;
use Pantono\Payments\Payments;
use Pantono\Payments\Model\PaymentWebhook;
use Pantono\Hydrator\Hydrator;
use Stripe\PaymentIntent;
use Stripe\Webhook;
use Stripe\Exception\SignatureVerificationException;
use Pantono\Customers\Customers;
use Stripe\Exception\ApiErrorException;
use Stripe\Event;
use Pantono\Payments\Provider\Stripe\StripeWebhookProcessor;
use Pantono\Payments\Provider\Stripe\StripePaymentMethodDescriber;
use Pantono\Logger\Logger;
use Stripe\ApiRequestor;
use Pantono\Payments\Provider\Stripe\LoggedStripeClient;
use Pantono\Payments\Exception\InvalidMandateException;
use Pantono\Payments\Exception\InvalidMandateCustomerData;
use Pantono\Payments\Exception\RefundFailedException;
use Pantono\Payments\Exception\InvalidPaymentGatewayConfiguration;
use Pantono\Payments\Exception\ChargeFailedException;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Pantono\Payments\Exception\ChargeFailureReason;
use Pantono\Payments\Exception\UnableToChargeMandate;

class Stripe extends AbstractProvider
{
    public const PROVIDER_ID = 1;
    private StripeRepository $repository;
    private Hydrator $hydrator;
    private Customers $customers;
    private Logger $logger;

    public function __construct(StripeRepository $repository, Hydrator $hydrator, Customers $customers, Logger $logger)
    {
        $this->repository = $repository;
        $this->hydrator = $hydrator;
        $this->customers = $customers;
        $this->logger = $logger;
    }

    private ?StripeClient $client = null;

    public function supportsRecurring(): bool
    {
        return true;
    }

    public function initiatePayment(Payment $payment): void
    {
        $currency = $payment->getCurrency();
        if (!$currency) {
            $currency = 'GBP';
        }
        $params = [
            'currency' => $currency,
            'amount' => $payment->getAmount()
        ];
        if ($payment->getDataField('description')) {
            $params['statement_descriptor'] = $payment->getDataField('description');
        }
        if ($payment->getDataField('metadata')) {
            $meta = json_decode($payment->getDataField('metadata'), true, 512, JSON_THROW_ON_ERROR);
            $params['metadata'] = $meta;
        }
        $intent = $this->getClient()->paymentIntents->create($params);
        $payment->setProviderId($intent->id);
        $payment->setRequestData($params);
        $payment->setResponseData($intent->toArray());;
        $payment->setDataValue('payment_intent_id', $intent->id);
        $payment->setDataValue('client_secret', $intent->client_secret);
        $this->payments->savePayment($payment);
    }

    public function lookupPaymentData(Payment $payment): ?PaymentIntent
    {
        $id = $payment->getDataField('payment_intent_id');
        if ($id) {
            return $this->getClient()->paymentIntents->retrieve($id);
        }
        return null;
    }

    public function handleResponseData(array $data): ?Payment
    {
        return null;
    }

    public function updatePaymentDetails(Payment $payment): void
    {
        if (!$payment->getProviderId()) {
            return;
        }
        try {
            $intent = $this->getClient()->paymentIntents->retrieve($payment->getProviderId());
            $payment->setDateUpdated(new \DateTimeImmutable());
            if ($intent->status === 'succeeded') {
                $status = $this->payments->getPaymentStatusById(Payments::STATUS_COMPLETED);
                if ($status) {
                    $payment->setStatus($status);
                }
                if ($intent->latest_charge) {
                    $charge = $this->getClient()->charges->retrieve($intent->latest_charge);
                    $card = $charge->payment_method_details->card ?? null;
                    if ($card) {
                        $cardData = $card->toArray();
                        $payment->setCardData($cardData);
                        $code = $cardData['authorization_code'] ?? null;
                        if ($code) {
                            $payment->setAuthCode($code);
                        }
                    }
                    $methodName = StripePaymentMethodDescriber::describe($charge->payment_method_details?->toArray() ?? []);
                    if ($methodName !== null) {
                        $payment->setPaymentMethodName($methodName);
                    }
                }
            }
            if ($intent->status === 'canceled' && $payment->getStatus()->getId() !== Payments::STATUS_COMPLETED) {
                $status = $this->payments->getPaymentStatusById(Payments::STATUS_FAILED);
                if (!$status) {
                    throw new \RuntimeException('Payment status not found');
                }
                $payment->setResponseData($intent->toArray());
                $payment->setStatus($status);
            }
        } catch (ApiErrorException $e) {
            return;
        }
        $this->payments->savePayment($payment);
    }

    public function initiateMandate(PaymentMandate $mandate): void
    {
        $baseUrl = $this->getConfig()->getApplicationConfig()->getValue('base_url');
        $mandateReturnUrl = $this->getGateway()->getSetting('mandate_return_url');
        if (!$baseUrl && !$mandateReturnUrl) {
            throw new \RuntimeException('Base url in config not set, or mandate_return_url not set in gateway config');
        }
        $returnUrl = $baseUrl . '/payments/stripe/setup-callback';
        if ($mandateReturnUrl) {
            $returnUrl = $mandateReturnUrl;
        }
        $stripeId = null;
        $customer = $mandate->getCustomer();
        if ($customer) {
            $customerId = $customer->getExternalIdByType('stripe');
            if (!$customerId) {
                $details = $customer->getDetails();
                if ($details && $customer->getId()) {
                    $params = [];
                    if ($details->getForename() && $details->getSurname()) {
                        $params['name'] = $details->getForename() . ' ' . $details->getSurname();
                    } elseif ($details->getForename()) {
                        $params['name'] = $details->getForename();
                    } elseif ($details->getSurname()) {
                        $params['name'] = $details->getSurname();
                    }
                    if ($details->getEmail()) {
                        $params['email'] = $details->getEmail();
                    }
                    if (!empty($params)) {
                        $stripeCustomer = $this->getClient()->customers->create($params);
                        $customer->updateExternalId('stripe', $stripeCustomer->id);
                        $this->customers->saveCustomer($customer);
                    }
                }
            }
            $stripeId = $customer->getExternalIdByType('stripe');
        }
        if (!$stripeId) {
            throw new InvalidMandateCustomerData('Customer cannot be created on stripe');
        }

        $setupIntent = $this->getClient()->setupIntents->create([
            'customer' => $stripeId->getIdentifier(),
            'payment_method_types' => ['card'],
            'usage' => 'off_session'
        ]);

        $mandate->setReference($setupIntent->id);
        $mandate->setDataValue('setup_intent_id', $setupIntent->id);
        $mandate->setDataValue('client_secret', $setupIntent->client_secret);
        $mandate->setDataValue('return_url', $returnUrl);
        $mandate->setResponseData($setupIntent->toArray());
        $mandate->setDataValue('session_response', $setupIntent->toArray());
        $this->getPayments()->saveMandate($mandate);
    }

    public function chargeMandate(PaymentMandate $mandate, int $amountInPence, string $description = 'Recurring charge', ?string $idempotencyKey = null): Payment
    {
        $status = $this->payments->getPaymentStatusById(Payments::STATUS_PENDING);
        if ($status === null) {
            throw new \RuntimeException('Payment status not set');
        }
        if ($mandate->getDeletedAt() !== null || !$mandate->getStatus() || $mandate->getStatus()->isActive() === false) {
            throw new InvalidMandateException('Mandate is not available to charge');
        }
        $customerId = $mandate->getCustomer()?->getExternalIdByType('stripe')?->getIdentifier();
        if (!$customerId) {
            throw new InvalidMandateException('Stripe customer id not found');
        }
        if (!$mandate->getReference()) {
            throw new InvalidMandateException('Invalid mandate reference');
        }
        try {
            $this->getClient()->paymentMethods->retrieve($mandate->getReference());
        } catch (InvalidRequestException $e) {
            if ($e->getStripeCode() === 'resource_missing') {
                throw new InvalidMandateException($e->getMessage(), 0, $e);
            }
            throw new UnableToChargeMandate($e->getMessage(), 0, $e);
        } catch (ApiErrorException $e) {
            throw new UnableToChargeMandate($e->getMessage(), 0, $e);
        }
        $currency = strtolower($this->getGateway()->getSetting('currency', 'gbp'));
        $params = [
            'amount' => $amountInPence,
            'currency' => $currency,
            'customer' => $customerId,
            'payment_method' => $mandate->getReference(),
            'off_session' => true,
            'confirm' => true,
            'description' => $description
        ];
        $error = null;
        try {
            $response = $this->getClient()->paymentIntents->create($params, $idempotencyKey !== null ? ['idempotency_key' => $idempotencyKey] : null);
        } catch (CardException $e) {
            $intent = $e->getJsonBody()['error']['payment_intent'] ?? null;
            if (!is_array($intent) || empty($intent['id'])) {
                throw new UnableToChargeMandate($e->getMessage(), 0, $e);
            }
            $response = PaymentIntent::constructFrom($intent);
            $error = $e;
        } catch (InvalidRequestException $e) {
            throw new UnableToChargeMandate($e->getMessage(), 0, $e);
        } catch (ApiErrorException $e) {
            throw new UnableToChargeMandate($e->getMessage(), 0, $e);
        }
        if (!is_string($response->id) || $response->id === '') {
            throw new UnableToChargeMandate('Stripe returned a payment intent without an id');
        }
        $intentStatus = $response->toArray()['status'] ?? null;
        if (!in_array($intentStatus, ['succeeded', 'canceled', 'processing', 'requires_action', 'requires_payment_method', 'requires_confirmation', 'requires_capture'], true)) {
            throw new UnableToChargeMandate('Stripe returned an unknown status for payment intent ' . $response->id, 0, $error);
        }
        $failed = $intentStatus === 'canceled';
        $statusId = $failed ? Payments::STATUS_FAILED : ($intentStatus === 'succeeded' ? Payments::STATUS_COMPLETED : Payments::STATUS_PENDING);
        $status = $this->payments->getPaymentStatusById($statusId);
        if ($status === null) {
            throw new UnableToChargeMandate('Payment status not set for Stripe intent ' . $response->id);
        }
        $payment = $this->payments->getPaymentByProviderId($response->id);
        if ($payment && $payment->getStatus()->getId() === Payments::STATUS_COMPLETED && $intentStatus !== 'succeeded') {
            throw new UnableToChargeMandate('Stripe returned an outdated outcome for completed payment intent ' . $response->id);
        }
        if ($payment === null) {
            $payment = new Payment();
            $payment->setDateCreated(new \DateTimeImmutable());
        }
        $payment->setAmount($amountInPence);
        $payment->setCurrency($currency);
        $payment->setGateway($this->getGateway());
        $payment->setPaymentMethodName($mandate->getDescription());
        $payment->setMandate($mandate);
        $payment->setReference($description);
        $payment->setDateUpdated(new \DateTimeImmutable());
        $payment->setStatus($status);
        $payment->setProviderId($response->id);
        $payment->setRequestData($params);
        $payment->setResponseData($error?->getJsonBody() ?? $response->toArray());
        $this->payments->savePayment($payment);
        if ($failed) {
            $lastError = $response->toArray()['last_payment_error'] ?? [];
            $reason = $error ? ChargeFailureReason::fromStripe($error->getStripeCode(), $error->getDeclineCode()) : ChargeFailureReason::fromStripe($lastError['code'] ?? null, $lastError['decline_code'] ?? null);
            throw new ChargeFailedException($error?->getMessage() ?? 'Stripe payment intent failed: ' . $intentStatus, $reason, $payment, $error);
        }
        return $payment;
    }

    public function detachMandate(PaymentMandate $mandate): void
    {
        if (!$mandate->getReference()) {
            throw new InvalidMandateException('Invalid mandate reference');
        }
        $this->getClient()->paymentMethods->detach($mandate->getReference());
    }

    public function getMandateBySetupIntentId(string $setupIntentId): ?PaymentMandate
    {
        return $this->hydrator->hydrate(PaymentMandate::class, $this->repository->getMandateBySetupIntentId($setupIntentId));
    }

    public function completeMandate(PaymentMandate $mandate, array $data): void
    {
        $mandate->setDataValue('complete_response', $data);
        $status = $this->payments->getMandateStatusById(Payments::MANDATE_STATUS_ACTIVE);
        if ($status === null) {
            throw new \RuntimeException('Mandate active status not set');
        }
        $mandate->setStatus($status);
        $this->payments->saveMandate($mandate);
    }

    public function verifyWebhook(PaymentWebhook $webhook): ?Event
    {
        if ($webhook->getRequest()) {
            $secret = $this->getGateway()->getSetting('webhook_secret');
            if ($secret) {
                if ($sig = $webhook->getRequest()->headers->get('stripe-signature')) {
                    try {
                        return Webhook::constructEvent($webhook->getRequest()->getContent(), $sig, $secret);
                    } catch (SignatureVerificationException $e) {
                        return null;
                    }
                }
            }
        }
        return null;
    }

    public function getVerifiedWebhookEventId(PaymentWebhook $webhook): ?string
    {
        $secret = $this->getGateway()->getSetting('stripe_webhook_secret');
        $signature = $webhook->getSingleHeader('stripe-signature');
        if (!$webhook->getRequest() || !is_string($secret) || $secret === '' || !is_string($signature)) {
            return null;
        }
        try {
            $event = Webhook::constructEvent($webhook->getRequest()->getContent(), $signature, $secret);
        } catch (SignatureVerificationException|\UnexpectedValueException $e) {
            return null;
        }
        if (!is_string($event->id) || $event->id === '') {
            return null;
        }
        $webhook->setVerified(true);
        $webhook->setDecodedData($event->toArray());
        return $event->id;
    }

    public function ingestWebhook(PaymentWebhook $webhook): void
    {
        if ($webhook->getRequest()) {
            $secret = $this->getGateway()->getSetting('stripe_webhook_secret');
            if ($secret) {
                if ($sig = $webhook->getSingleHeader('stripe-signature')) {
                    try {
                        $event = Webhook::constructEvent($webhook->getRequest()->getContent(), $sig, $secret);
                        $webhook->setVerified(true);
                        $webhook->setDecodedData($event->toArray());
                        $this->payments->saveWebhook($webhook);
                        $processor = new StripeWebhookProcessor($this->payments, $event, $this->customers);
                        $processor->process();
                    } catch (SignatureVerificationException $e) {
                        $webhook->setVerified(false);
                        $webhook->setProcessed(true);
                        $webhook->setError($e->getMessage());
                        $this->payments->saveWebhook($webhook);
                    }
                } else {
                    $webhook->setVerified(false);
                    $webhook->setError('No signature header present');
                    $this->payments->saveWebhook($webhook);
                }
            }
        }
    }

    public function performRefund(Payment $payment, int $amountInPence): void
    {
        if (!$payment->getProviderId()) {
            throw new RefundFailedException('The original payment has no provider reference, so it can\'t be refunded automatically');
        }
        $output = $this->getClient()->refunds->create([
            'payment_intent' => $payment->getProviderId(),
            'amount' => $amountInPence,
        ]);
        $statusId = Payments::STATUS_PENDING;
        if ($output->status === 'succeeded') {
            $statusId = Payments::STATUS_COMPLETED;
        }
        if ($output->status === 'failed' || $output->status === 'cancelled') {
            $statusId = Payments::STATUS_FAILED;
        }
        $status = $this->payments->getPaymentStatusById($statusId);
        if (!$status) {
            throw new \RuntimeException('Payment status not found');
        }
        $payment->setProviderId($output->id);
        $payment->setStatus($status);
        $payment->setResponseData($output->toArray());
        $this->payments->savePayment($payment);
    }


    private function getClient(): StripeClient
    {
        if (!$this->client) {
            $logger = $this->logger->createDatabaseLogger('stripe');
            \Stripe\Stripe::setLogger($logger);
            ApiRequestor::setHttpClient(new LoggedStripeClient($this->logger->createLoggedHttpClient('stripe')));
            foreach (['stripe_version', 'client_id', 'api_key', 'stripe_account'] as $variable) {
                $setting = $this->getGateway()->getSetting($variable);
                if ($setting !== null) {
                    $params[$variable] = $setting;
                }
            }
            if (!isset($params['api_key'])) {
                throw new InvalidPaymentGatewayConfiguration('Stripe API key not set');
            }
            $this->client = new StripeClient($params);
        }
        return $this->client;
    }
}
