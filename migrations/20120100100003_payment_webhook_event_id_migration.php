<?php

declare(strict_types=1);

use Pantono\Database\Migration\Base\BasePantonoMigration;

final class PaymentWebhookEventIdMigration extends BasePantonoMigration
{
    public function change(): void
    {
        $this->tablePrefix('payment_webhook')
            ->addColumn('event_id', 'string', ['null' => true])
            ->addIndex(['gateway_id', 'event_id'], ['unique' => true])
            ->update();
    }
}