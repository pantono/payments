<?php

declare(strict_types=1);

use Pantono\Database\Migration\Base\BasePantonoMigration;

final class PaymentMandateDefaultMigration extends BasePantonoMigration
{
    public function change(): void
    {
        $this->tablePrefix('payment_mandate')
            ->addColumn('is_default', 'boolean', ['default' => false])
            ->addColumn('deleted_at', 'datetime', ['null' => true])
            ->addIndex(['customer_id', 'is_default'])
            ->update();
    }
}