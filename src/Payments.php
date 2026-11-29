<?php

namespace Pantono\Payments;

use Pantono\Payments\Repository\PaymentsRepository;
use Pantono\Hydrator\Hydrator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Pantono\Payments\Model\PaymentGateway;
use Pantono\Payments\Model\PaymentProvider;
use Pantono\Payments\Model\Payment;
use Pantono\Payments\Model\PaymentStatus;
use Pantono\Payments\Event\PrePaymentSaveEvent;
use Pantono\Payments\Event\PostPaymentSaveEvent;
use Pantono\Payments\Provider\AbstractProvider;
use Pantono\Payments\Model\PaymentMandate;
use Pantono\Payments\Event\PreMandateSaveSaveEvent;
use Pantono\Payments\Event\PostMandateSaveSaveEvent;
use Pantono\Payments\Model\PaymentMandateStatus;
use Pantono\Config\Config;
use Pantono\Payments\Event\PreGatewaySaveEvent;
use Pantono\Payments\Event\PostGatewaySaveEvent;
use Pantono\Contracts\Locator\LocatorInterface;
use Pantono\Payments\Model\PaymentWebhook;
use Pantono\Payments\Provider\ManualBankTransfer;
use Symfony\Component\HttpFoundation\Request;
use Pantono\Payments\Event\PaymentWebhookEvent;
use Pantono\Customers\Model\Customer;
use Pantono\Payments\Filter\PaymentFilter;
use Pantono\Utilities\StringUtilities;
use Pantono\Payments\Filter\PaymentMandateFilter;
use Pantono\Payments\Exception\RefundNotAllowedException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

class Payments
{
    private PaymentsRepository $repository;
    private Hydrator $hydrator;
    private EventDispatcher $dispatcher;
    public const STATUS_PENDING = 1;
    public const STATUS_COMPLETED = 2;
    public const STATUS_FAILED = 3;
    public const STATUS_CHARGEBACK = 4;
    public const STATUS_REFUNDED = 5;
    public const STATUS_PART_REFUNDED = 6;
    public const MANDATE_STATUS_PENDING = 1;
    public const MANDATE_STATUS_ACTIVE = 2;
    public const MANDATE_STATUS_CANCELLED = 3;
    public const MANDATE_STATUS_EXPIRED = 4;
    public const MANDATE_STATUS_ERROR = 5;
    public const MANDATE_STATUS_STRIPE_SETUP_COMPLETED = 6;
    private Config $config;
    private LocatorInterface $locator;

    public function __construct(PaymentsRepository $repository, Hydrator $hydrator, EventDispatcher $dispatcher, Config $config, LocatorInterface $locator)
    {
        $this->repository = $repository;
        $this->hydrator = $hydrator;
        $this->dispatcher = $dispatcher;
        $this->config = $config;
        $this->locator = $locator;
    }

    public function getPaymentById(int $id): ?Payment
    {
        return $this->hydrator->hydrate(Payment::class, $this->repository->getPaymentById($id));
    }

    public function getPaymentByProviderId(string $id): ?Payment
    {
        return $this->hydrator->hydrate(Payment::class, $this->repository->getPaymentByProviderId($id));
    }

    public function getPaymentByReference(string $reference): ?Payment
    {
        return $this->hydrator->hydrate(Payment::class, $this->repository->getPaymentByReference($reference));
    }

    public function getPaymentGatewayById(int $id): ?PaymentGateway
    {
        return $this->hydrator->hydrate(PaymentGateway::class, $this->repository->getPaymentGatewayById($id));
    }

    public function getProviderById(int $id): ?PaymentProvider
    {
        return $this->hydrator->hydrate(PaymentProvider::class, $this->repository->getProviderById($id));
    }

    public function getPaymentStatusById(int $id): ?PaymentStatus
    {
        return $this->hydrator->hydrate(PaymentStatus::class, $this->repository->getPaymentStatusById($id));
    }

    public function getMandateById(int $id): ?PaymentMandate
    {
        return $this->hydrator->hydrate(PaymentMandate::class, $this->repository->getPaymentMandateById($id));
    }

    public function getMandateStatusById(int $id): ?PaymentMandateStatus
    {
        return $this->hydrator->hydrate(PaymentMandateStatus::class, $this->repository->getMandateStatusById($id));
    }

    public function getMandateByReference(string $reference): ?PaymentMandate
    {
        return $this->hydrator->hydrate(PaymentMandate::class, $this->repository->getPaymentMandateByReference($reference));
    }

    /**
     * @return PaymentGateway[]
     */
    public function getGatewaysByProviderId(int $id): array
    {
        return $this->hydrator->hydrateSet(PaymentGateway::class, $this->repository->getGatewaysByProvider($id));
    }

    public function createPayment(PaymentGateway $gateway, int $amountInPence, array $data = [], string $currency = 'gbp'): Payment
    {
        $pendingStatus = $this->getPaymentStatusById(self::STATUS_PENDING);
        if ($pendingStatus === null) {
            throw new \RuntimeException('Pending payment status does not exist');
        }
        $payment = new Payment();
        $payment->setDateCreated(new \DateTimeImmutable);
        $payment->setDateUpdated(new \DateTimeImmutable);
        $payment->setReference($this->getAvailableToken());
        $payment->setCurrency($currency);
        $payment->setGateway($gateway);
        $payment->setAmount($amountInPence);
        $payment->setData($data);
        $payment->setStatus($pendingStatus);
        $this->savePayment($payment);
        $this->getProviderController($gateway)->initiatePayment($payment);
        $this->savePayment($payment);
        return $payment;
    }

    public function createMandate(PaymentGateway $gateway, Customer $customer, string $currency = 'GBP', array $requestData = []): PaymentMandate
    {
        $pendingStatus = $this->getMandateStatusById(self::MANDATE_STATUS_PENDING);
        if ($pendingStatus === null) {
            throw new \RuntimeException('Pending mandate status does not exist');
        }
        $mandate = new PaymentMandate();
        $mandate->setCustomer($customer);
        $mandate->setPaymentGateway($gateway);
        $mandate->setSetupData($requestData);
        $mandate->setStatus($pendingStatus);
        $mandate->setCurrency($currency);

        $this->saveMandate($mandate);
        $this->getProviderController($gateway)->initiateMandate($mandate);
        return $mandate;
    }

    public function savePayment(Payment $payment): void
    {
        $previous = $payment->getId() ? $this->getPaymentById($payment->getId()) : null;
        $event = new PrePaymentSaveEvent();
        $event->setCurrent($payment);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);

        $this->repository->savePayment($payment);

        $event = new PostPaymentSaveEvent();
        $event->setCurrent($payment);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);

        $parent = $payment->getParentPayment();
        $parentId = $parent?->getId();
        if ($payment->getAmount() < 0 && $parent !== null && $parentId !== null && $payment->getStatus()->getId() === self::STATUS_COMPLETED) {
            $completed = $this->repository->getCompletedRefundedAmountPence($parentId);
            $statusId = $completed >= $parent->getAmount() ? self::STATUS_REFUNDED : self::STATUS_PART_REFUNDED;
            $status = $this->getPaymentStatusById($statusId);
            if ($status === null) {
                throw new \RuntimeException('Refunded payment status does not exist');
            }
            if ($parent->getStatus()->getId() !== $statusId) {
                $parent->setStatus($status);
                $this->savePayment($parent);
            }
        }
    }

    public function saveMandate(PaymentMandate $mandate): void
    {
        $previous = $mandate->getId() ? $this->getMandateById($mandate->getId()) : null;
        $event = new PreMandateSaveSaveEvent();
        $event->setCurrent($mandate);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);

        $this->repository->saveMandate($mandate);

        $event = new PostMandateSaveSaveEvent();
        $event->setCurrent($mandate);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);
    }

    public function setDefaultMandate(PaymentMandate $mandate): void
    {
        $customerId = $mandate->getCustomer()?->getId();
        if ($mandate->getId() === null || $customerId === null || $mandate->getDeletedAt() !== null) {
            throw new \InvalidArgumentException('A saved, non-deleted mandate with a customer is required');
        }
        $stored = $this->getMandateById($mandate->getId());
        if ($stored === null || $stored->getDeletedAt() !== null || $stored->getCustomer()?->getId() !== $customerId) {
            throw new \InvalidArgumentException('Mandate does not belong to this customer');
        }
        $this->repository->setDefaultMandate($customerId, $mandate->getId());
        $mandate->setIsDefault(true);
    }

    public function getDefaultMandateForCustomer(int $customerId): ?PaymentMandate
    {
        return $this->hydrator->hydrate(PaymentMandate::class, $this->repository->getDefaultMandateForCustomer($customerId));
    }

    public function deleteMandate(PaymentMandate $mandate): void
    {
        if ($mandate->getDeletedAt() !== null) {
            return;
        }
        $gateway = $mandate->getPaymentGateway();
        if ($mandate->getId() === null || $gateway === null) {
            throw new \InvalidArgumentException('A saved mandate with a gateway is required');
        }
        $this->getProviderController($gateway)->detachMandate($mandate);
        $mandate->setIsDefault(false);
        $mandate->setDeletedAt(new \DateTimeImmutable());
        $this->saveMandate($mandate);
    }

    public function saveGateway(PaymentGateway $gateway): void
    {
        $previous = $gateway->getId() ? $this->getPaymentGatewayById($gateway->getId()) : null;
        $event = new PreGatewaySaveEvent();
        $event->setCurrent($gateway);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);

        $this->repository->saveGateway($gateway);

        $event = new PostGatewaySaveEvent();
        $event->setCurrent($gateway);
        $event->setPrevious($previous);
        $this->dispatcher->dispatch($event);
    }

    public function updatePaymentDetails(Payment $payment): void
    {
        $controller = $this->getProviderController($payment->getGateway());
        $controller->updatePaymentDetails($payment);
        $this->savePayment($payment);
    }

    public function getProviderController(PaymentGateway $gateway): AbstractProvider
    {
        if (!class_exists($gateway->getProvider()->getController())) {
            throw new \RuntimeException('Controller for provider does not exist');
        }
        /**
         * @var AbstractProvider $controller
         */
        $controller = $this->locator->getClassAutoWire($gateway->getProvider()->getController());
        $controller->setPayments($this);
        $controller->setConfig($this->config);
        $controller->setGateway($gateway);
        return $controller;
    }

    public function saveWebhook(PaymentWebhook $webhook): void
    {
        $this->repository->saveWebhook($webhook);
    }

    public function ingestWebhook(PaymentGateway $paymentGateway, Request $request): PaymentWebhook
    {
        $webhook = new PaymentWebhook();
        $webhook->setData($request->request->all());
        $webhook->setDate(new \DateTimeImmutable());
        $webhook->setHeaders($request->headers->all());
        $webhook->setGateway($paymentGateway);
        $webhook->setProcessed(false);
        $webhook->setRequest($request);
        $eventId = $this->getProviderController($paymentGateway)->getVerifiedWebhookEventId($webhook);
        $webhook->setEventId($eventId);
        try {
            $this->saveWebhook($webhook);
        } catch (UniqueConstraintViolationException $e) {
            $gatewayId = $paymentGateway->getId();
            $existing = $gatewayId !== null && $eventId !== null ? $this->repository->getWebhookByEventId($gatewayId, $eventId) : null;
            if ($existing === null) {
                throw $e;
            }
            return $this->hydrator->hydrate(PaymentWebhook::class, $existing);
        }
        $event = new PaymentWebhookEvent();
        $event->setWebhook($webhook);
        $this->dispatcher->dispatch($event);
        $this->saveWebhook($webhook);
        return $webhook;
    }

    public function getRefundableAmountPence(Payment $payment): int
    {
        $refunded = $payment->getId() === null ? 0 : $this->repository->getRefundedAmountPence($payment->getId());
        return max(0, $payment->getAmount() - $refunded);
    }

    public function refundPayment(Payment $payment, int $amountInPence, bool $processWithGateway = true): Payment
    {
        if ($amountInPence === PHP_INT_MIN) {
            throw new RefundNotAllowedException('Refund amount exceeds the refundable amount');
        }
        $amountInPence = abs($amountInPence);
        if (!$payment->getStatus()->isCompleted() || $amountInPence === 0 || $payment->getId() === null) {
            throw new RefundNotAllowedException('Payment cannot be refunded for the requested amount');
        }
        $this->repository->beginTransaction();
        try {
            $row = $this->repository->selectSingleRowLock('payment', 'id', $payment->getId());
            if ($row === null || $amountInPence > $this->getRefundableAmountPence($payment)) {
                throw new RefundNotAllowedException('Payment cannot be refunded for the requested amount');
            }
            $refund = new Payment();
            $refund->setDateCreated(new \DateTimeImmutable());
            $refund->setDateUpdated(new \DateTimeImmutable());
            $refund->setGateway($payment->getGateway());
            $refund->setAmount(-$amountInPence);
            $refund->setCurrency($payment->getCurrency());
            $refund->setReference($this->getAvailableToken());
            $pendingStatus = $this->getPaymentStatusById(self::STATUS_PENDING);
            if ($pendingStatus === null) {
                throw new \RuntimeException('Pending payment status does not exist');
            }
            $refund->setStatus($pendingStatus);
            $refund->setParentPayment($payment);
            $this->savePayment($refund);
            $this->repository->endTransaction();
        } catch (\Throwable $e) {
            $connection = $this->repository->getDb()->getDoctrineConnection();
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }
        if ($processWithGateway) {
            $refund->setProviderId($payment->getProviderId());
            try {
                $this->getProviderController($payment->getGateway())->performRefund($refund, $amountInPence);
            } catch (\Throwable $e) {
                $failed = $this->getPaymentStatusById(self::STATUS_FAILED);
                if ($failed === null) {
                    throw new \RuntimeException('Failed payment status does not exist', 0, $e);
                }
                $refund->setStatus($failed);
                $data = $refund->getResponseData();
                $data['error'] = $e->getMessage();
                $refund->setResponseData($data);
                $this->savePayment($refund);
                throw $e;
            }
        }
        return $refund;
    }

    public function markRefundPaid(Payment $refund, ?string $reference = null): void
    {
        if ($refund->getId() === null || $refund->getAmount() >= 0 || $refund->getParentPayment() === null ||
            !($this->getProviderController($refund->getGateway()) instanceof ManualBankTransfer) || !$refund->getStatus()->isPending()) {
            throw new RefundNotAllowedException('Only pending manual refunds can be marked paid');
        }
        $status = $this->getPaymentStatusById(self::STATUS_COMPLETED);
        if ($status === null) {
            throw new \RuntimeException('Completed payment status does not exist');
        }
        $data = $refund->getResponseData();
        $data['reference'] = $reference;
        $refund->setResponseData($data);
        $refund->setStatus($status);
        $this->savePayment($refund);
        $this->addHistoryToPayment($refund, 'Manual refund marked paid', ['reference' => $reference]);
    }

    public function addHistoryToPayment(Payment $payment, string $entry, array $data = [], ?\DateTimeInterface $date = null): void
    {
        $this->repository->addHistoryToPayment($payment, $entry, $data, $date);
    }

    public function addHistoryToMandate(PaymentMandate $mandate, string $entry, array $data = [], ?\DateTimeInterface $date = null): void
    {
        $this->repository->addHistoryToMandate($mandate, $entry, $data, $date);
    }

    /**
     * @return Payment[]
     */
    public function getPaymentsByFilter(PaymentFilter $filter): array
    {
        return $this->hydrator->hydrateSet(Payment::class, $this->repository->getPaymentsByFilter($filter));
    }

    /**
     * @return PaymentMandate[]
     */
    public function getMandatesForCustomer(Customer $customer): array
    {
        return $this->hydrator->hydrateSet(PaymentMandate::class, $this->repository->getMandatesForCustomer($customer));
    }

    /**
     * @return PaymentMandate[]
     */
    public function getMandatesByFilter(PaymentMandateFilter $filter): array
    {
        return $this->hydrator->hydrateSet(PaymentMandate::class, $this->repository->getMandatesByFilter($filter));
    }

    private function getAvailableToken(): string
    {
        $token = StringUtilities::generateUrlSafeToken(20);
        while ($this->getPaymentByReference($token)) {
            $token = StringUtilities::generateUrlSafeToken(20);
        }
        return $token;
    }
}
