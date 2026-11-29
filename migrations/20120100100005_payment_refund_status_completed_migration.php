<?php

declare(strict_types=1);

use Pantono\Database\Migration\Base\BasePantonoMigration;

final class PaymentRefundStatusCompletedMigration extends BasePantonoMigration
{
    public function up(): void
    {
        $table = $this->getAdapter()->quoteTableName($this->addTablePrefix('payment_status'));
        $this->execute('UPDATE ' . $table . ' SET completed = TRUE WHERE id IN (5, 6)');
    }
}