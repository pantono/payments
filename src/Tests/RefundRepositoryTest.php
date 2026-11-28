<?php

namespace Pantono\Payments\Tests;

use Pantono\Database\Adapter\MysqlDb;
use Pantono\Payments\Repository\PaymentsRepository;
use PHPUnit\Framework\TestCase;

class RefundRepositoryTest extends TestCase
{
    public function testCountsPendingAndCompletedRefundsButNotFailedOrOtherPayments(): void
    {
        $db = new MysqlDb('pdo-sqlite:///:memory:');
        $connection = $db->getDoctrineConnection();
        $connection->executeStatement('CREATE TABLE payment_status (id INTEGER PRIMARY KEY, failed INTEGER NOT NULL)');
        $connection->executeStatement('CREATE TABLE payment (id INTEGER PRIMARY KEY, parent_payment_id INTEGER, status_id INTEGER, amount INTEGER)');
        $connection->executeStatement('INSERT INTO payment_status VALUES (1, 0), (2, 0), (3, 1)');
        $connection->executeStatement('INSERT INTO payment VALUES (1, NULL, 2, 1000), (2, 1, 2, -200), (3, 1, 1, -150), (4, 1, 3, -300), (5, 9, 2, -400), (6, 1, 2, 100)');

        $repository = new PaymentsRepository($db);
        self::assertSame(350, $repository->getRefundedAmountPence(1));
        self::assertSame(0, $repository->getRefundedAmountPence(42));
    }
}