<?php

namespace Pantono\Payments\Repository;

use Pantono\Payments\Model\Payment;
use Pantono\Payments\Model\PaymentMandate;
use Pantono\Payments\Model\PaymentGateway;
use Pantono\Payments\Model\PaymentWebhook;
use Pantono\Payments\Filter\PaymentFilter;
use Pantono\Customers\Model\Customer;
use Pantono\Database\Repository\DefaultRepository;
use Pantono\Payments\Filter\PaymentMandateFilter;
use Doctrine\DBAL\ArrayParameterType;

class PaymentsRepository extends DefaultRepository
{
    public function getPaymentById(int $id): ?array
    {
        return $this->selectSingleRowLock('payment', 'id', $id);
    }

    public function getRefundedAmountPence(int $paymentId): int
    {
        $select = $this->getDb()->select('COALESCE(SUM(-p.amount), 0) AS refunded')->from($this->pt('payment'), 'p')
            ->innerJoin('p', $this->pt('payment_status'), 's', 'p.status_id=s.id')
            ->andWhere('p.parent_payment_id=:payment_id')
            ->andWhere('p.amount < 0')
            ->andWhere('s.failed=FALSE')
            ->setParameter('payment_id', $paymentId);
        return (int)($this->getDb()->fetchAll($select)[0]['refunded'] ?? 0);
    }

    public function getCompletedRefundedAmountPence(int $paymentId): int
    {
        $select = $this->getDb()->select('COALESCE(SUM(-p.amount), 0) AS refunded')->from($this->pt('payment'), 'p')
            ->innerJoin('p', $this->pt('payment_status'), 's', 'p.status_id=s.id')
            ->andWhere('p.parent_payment_id=:payment_id')
            ->andWhere('p.amount < 0')
            ->andWhere('s.completed=TRUE')
            ->setParameter('payment_id', $paymentId);
        return (int)($this->getDb()->fetchAll($select)[0]['refunded'] ?? 0);
    }


    public function getPaymentByProviderId(string $id): ?array
    {
        return $this->selectSingleRowLock('payment', 'provider_id', $id);
    }

    public function getPaymentByReference(mixed $reference): ?array
    {
        return $this->selectSingleRowLock('payment', 'reference', $reference);
    }

    public function getPaymentGatewayById(int $id): ?array
    {
        return $this->selectSingleRow('payment_gateway', 'id', $id);
    }

    public function getProviderById(int $id): ?array
    {
        return $this->selectSingleRow('payment_provider', 'id', $id);
    }

    public function getPaymentStatusById(int $id): ?array
    {
        return $this->selectSingleRow('payment_status', 'id', $id);
    }

    public function savePayment(Payment $payment): void
    {
        $id = $this->insertOrUpdateCheck('payment', 'id', $payment->getId(), $payment->getAllData());
        if ($id) {
            $payment->setId($id);
        }
    }

    public function getPaymentMandateById(int $id): ?array
    {
        return $this->selectSingleRowLock('payment_mandate', 'id', $id);
    }

    public function saveMandate(PaymentMandate $mandate): void
    {
        $id = $this->insertOrUpdateCheck('payment_mandate', 'id', $mandate->getId(), $mandate->getAllData());
        if ($id) {
            $mandate->setId($id);
        }
    }

    public function setDefaultMandate(int $customerId, int $mandateId): void
    {
        $query = $this->getDb()->createQueryBuilder()
            ->update($this->pt('payment_mandate'))
            ->set('is_default', 'CASE WHEN id = :mandate_id THEN TRUE ELSE FALSE END')
            ->where('customer_id = :customer_id')
            ->andWhere('deleted_at IS NULL')
            ->setParameter('mandate_id', $mandateId)
            ->setParameter('customer_id', $customerId);
        $this->getDb()->query($query);
    }

    public function getDefaultMandateForCustomer(int $customerId): ?array
    {
        $select = $this->getDb()->select('m.*')->from($this->pt('payment_mandate'), 'm')
            ->andWhere('m.customer_id=:customer_id')
            ->andWhere('m.is_default IS TRUE')
            ->andWhere('m.deleted_at IS NULL')
            ->setParameter('customer_id', $customerId);
        return $this->getDb()->fetchAll($select)[0] ?? null;
    }

    public function getMandateStatusById(int $id): ?array
    {
        return $this->selectSingleRow('payment_mandate_status', 'id', $id);
    }

    public function saveGateway(PaymentGateway $gateway): void
    {
        $id = $this->insertOrUpdateCheck('payment_gateway', 'id', $gateway->getId(), $gateway->getAllData());
        if ($id) {
            $gateway->setId($id);
        }
    }

    public function getGatewaysByProvider(int $id): array
    {
        return $this->selectRowsByValues('payment_gateway', ['provider_id' => $id]);
    }

    public function getPaymentMandateByReference(string $reference): ?array
    {
        return $this->selectSingleRowLock('payment_mandate', 'reference', $reference);
    }

    public function saveWebhook(PaymentWebhook $webhook): void
    {
        $id = $this->insertOrUpdate('payment_webhook', 'id', $webhook->getId(), $webhook->getAllData());
        if ($id) {
            $webhook->setId($id);
        }
    }

    public function getWebhookByEventId(int $gatewayId, string $eventId): ?array
    {
        return $this->selectRowByValues('payment_webhook', ['gateway_id' => $gatewayId, 'event_id' => $eventId]);
    }

    public function addHistoryToPayment(Payment $payment, string $entry, array $data = [], ?\DateTimeInterface $date = null): void
    {
        $this->getDb()->insert('payment_history', [
            'payment_id' => $payment->getId(),
            'date' => ($date ?: new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            'entry' => $entry,
            'data' => json_encode($data)
        ]);
    }

    public function getPaymentsByFilter(PaymentFilter $filter): array
    {
        $select = $this->getDb()->select()->from('payment');

        if ($filter->getAuthCode() !== null) {
            $select->whereParam('payment.auth_code=?', $filter->getAuthCode());
        }

        if ($filter->getProviderId() !== null) {
            $select->whereParam('payment.provider_id=?', $filter->getProviderId());
        }

        if ($filter->getMinAmountInPence() !== null) {
            $select->whereParam('payment.amount >= ?', $filter->getMinAmountInPence());
        }
        if ($filter->getMaxAmountInPence() !== null) {
            $select->whereParam('payment.amount <= ?', $filter->getMaxAmountInPence());
        }

        if ($filter->getMandate()?->getId() !== null) {
            $select->whereParam('payment.mandate_id=?', $filter->getMandate()->getId());
        }

        $filter->setTotalResults($this->getCount($select));

        $this->applyCountAndLimit($select, $filter);

        return $this->getDb()->fetchAll($select);
    }

    public function getMandatesForCustomer(Customer $customer): array
    {
        if (!$customer->getId()) {
            return [];
        }
        $select = $this->getDb()->select('m.*')->from('payment_mandate', 'm')
            ->andWhere('m.customer_id=:customer_id')
            ->andWhere('m.deleted_at IS NULL')
            ->setParameter('customer_id', $customer->getId());

        return $this->getDb()->fetchAll($select);
    }

    public function addHistoryToMandate(PaymentMandate $mandate, string $entry, array $data, ?\DateTimeInterface $date = null): void
    {
        $this->getDb()->insert('payment_mandate_history', [
            'mandate_id' => $mandate->getId(),
            'entry' => $entry,
            'date' => ($date ?: new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            'data' => json_encode($data)
        ]);
    }

    public function getMandatesByFilter(PaymentMandateFilter $filter): array
    {
        $select = $this->getDb()->select('m.*')->from('payment_mandate', 'm')
            ->innerJoin('m', 'payment_mandate_status', 's', 'm.status_id=s.id')
            ->andWhere('m.deleted_at IS NULL');

        if ($filter->getCustomer() !== null) {
            $select->andWhere('m.customer_id=:customer_id')
                ->setParameter('customer_id', $filter->getCustomer()->getId());
        }
        if ($filter->getStatus() !== null) {
            $select->andWhere('m.status_id=:status_id')
                ->setParameter('status_id', $filter->getStatus()->getId());
        }
        if ($filter->getDateCreatedStart() !== null) {
            $select->andWhere('m.date_created>=:date_created_start')
                ->setParameter('date_created_start', $filter->getDateCreatedStart()->format('Y-m-d H:i:s'));
        }

        if ($filter->getDateCreatedEnd() !== null) {
            $select->andWhere('m.date_created<=:date_created_end')
                ->setParameter('date_created_end', $filter->getDateCreatedEnd()->format('Y-m-d H:i:s'));
        }

        if ($filter->getStatusIds() !== null) {
            $select->andWhere('m.status_id in (:status_ids)')
                ->setParameter('status_ids', $filter->getStatusIds(), ArrayParameterType::INTEGER);
        }

        if ($filter->getStatusActive() !== null) {
            $select->andWhere('s.active=:status_active')
                ->setParameter('status_active', $filter->getStatusActive());
        }
        if ($filter->getStatusCancelled() !== null) {
            $select->andWhere('s.active=:status_cancelled')
                ->setParameter('status_cancelled', $filter->getStatusCancelled());
        }

        if ($filter->getStatusExpired() !== null) {
            $select->andWhere('s.expired=:status_expired')
                ->setParameter('status_expired', $filter->getStatusExpired());
        }

        $this->applyCountAndLimit($select, $filter);
        return $this->getDb()->fetchAll($select);
    }
}
