<?php

namespace Pantono\Payments\Model;

use Pantono\Contracts\Attributes\FieldName;
use Pantono\Contracts\Attributes\Filter;
use Pantono\Database\Traits\SavableModel;
use Pantono\Customers\Model\Customer;
use Pantono\Contracts\Attributes\DatabaseTable;
use Pantono\Contracts\Attributes\Database\OneToOne;
use Pantono\Core\Application\Traits\DiffableTrait;

#[DatabaseTable('payment_mandate')]
class PaymentMandate
{
    use SavableModel, DiffableTrait;

    private ?int $id = null;
    #[OneToOne(targetModel: PaymentGateway::class), FieldName('gateway_id')]
    private ?PaymentGateway $paymentGateway = null;
    #[FieldName('status_id'), OneToOne(targetModel: PaymentMandateStatus::class)]
    private ?PaymentMandateStatus $status = null;
    #[FieldName('customer_id'), OneToOne(targetModel: Customer::class)]
    private ?Customer $customer = null;
    private ?string $reference = null;
    private ?\DateTimeImmutable $startDate = null;
    private ?\DateTimeImmutable $endDate = null;
    private string $currency;
    #[Filter('json_decode')]
    private array $setupData = [];
    #[Filter('json_decode')]
    private array $responseData = [];
    private ?string $description = null;
    #[Filter('json_decode')]
    private array $metadata = [];
    private bool $isDefault = false;
    private ?\DateTimeImmutable $deletedAt = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function getPaymentGateway(): ?PaymentGateway
    {
        return $this->paymentGateway;
    }

    public function setPaymentGateway(?PaymentGateway $paymentGateway): void
    {
        $this->paymentGateway = $paymentGateway;
    }

    public function getReference(): ?string
    {
        return $this->reference;
    }

    public function setReference(?string $reference): void
    {
        $this->reference = $reference;
    }

    public function getStartDate(): ?\DateTimeImmutable
    {
        return $this->startDate;
    }

    public function setStartDate(?\DateTimeImmutable $startDate): void
    {
        $this->startDate = $startDate;
    }

    public function getEndDate(): ?\DateTimeImmutable
    {
        return $this->endDate;
    }

    public function setEndDate(?\DateTimeImmutable $endDate): void
    {
        $this->endDate = $endDate;
    }

    public function getSetupData(): array
    {
        return $this->setupData;
    }

    public function setSetupData(array $setupData): void
    {
        $this->setupData = $setupData;
    }

    public function getDataValue(string $name): mixed
    {
        $data = $this->getSetupData();
        return $data[$name] ?? null;
    }

    public function setDataValue(string $name, mixed $dataValue): void
    {
        $data = $this->getSetupData();
        if (!$data) {
            $data = [];
        }
        $data[$name] = $dataValue;
        $this->setupData = $data;
    }

    public function getStatus(): ?PaymentMandateStatus
    {
        return $this->status;
    }

    public function setStatus(?PaymentMandateStatus $status): void
    {
        $this->status = $status;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function setCurrency(string $currency): void
    {
        $this->currency = $currency;
    }

    public function getResponseData(): array
    {
        return $this->responseData;
    }

    public function setResponseData(array $responseData): void
    {
        $this->responseData = $responseData;
    }

    public function getCustomer(): ?Customer
    {
        return $this->customer;
    }

    public function setCustomer(?Customer $customer): void
    {
        $this->customer = $customer;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): void
    {
        $this->description = $description;
    }

    public function getMetadata(): array
    {
        return $this->metadata;
    }

    public function setMetadata(array $metadata): void
    {
        $this->metadata = $metadata;
    }

    public function isDefault(): bool
    {
        return $this->isDefault;
    }

    public function getIsDefault(): bool
    {
        return $this->isDefault;
    }

    public function setIsDefault(bool $isDefault): void
    {
        $this->isDefault = $isDefault;
    }

    public function getDeletedAt(): ?\DateTimeImmutable
    {
        return $this->deletedAt;
    }

    public function setDeletedAt(?\DateTimeImmutable $deletedAt): void
    {
        $this->deletedAt = $deletedAt;
    }

    public function toArray(): array
    {
        return [
            'gateway_name' => $this->getPaymentGateway()?->getName() ?? 'N/A',
            'customer_id' => $this->getCustomer()?->getId() ?? '',
            'reference' => $this->getReference(),
            'status' => $this->getStatus()?->getName() ?? 'N/A',
            'start_date' => $this->getStartDate()?->format('Y-m-d') ?? '',
            'end_date' => $this->getEndDate()?->format('Y-m-d') ?? '',
            'currency' => $this->getCurrency(),
            'setup_data' => $this->getSetupData(),
            'response_data' => $this->getResponseData(),
            'description' => $this->getDescription(),
            'metadata' => $this->getMetadata(),
            'is_default' => $this->isDefault(),
            'deleted_at' => $this->getDeletedAt()?->format('Y-m-d H:i:s')
        ];
    }
}
