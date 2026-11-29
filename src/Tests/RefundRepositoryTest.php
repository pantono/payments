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
        $this->assertRefundTotals($db);
    }

    public function testRefundTotalsOnPostgresql(): void
    {
        $dsn = getenv('PANTONO_TEST_PGSQL_DSN');
        if (!$dsn) {
            self::markTestSkipped('PANTONO_TEST_PGSQL_DSN is not configured');
        }

        $this->assertRefundTotals(new MysqlDb($dsn));
    }

    private function assertRefundTotals(MysqlDb $db): void
    {
        $connection = $db->getDoctrineConnection();
        $connection->executeStatement('CREATE TEMPORARY TABLE payment_status (id INTEGER PRIMARY KEY, failed BOOLEAN NOT NULL, completed BOOLEAN NOT NULL)');
        $connection->executeStatement('CREATE TEMPORARY TABLE payment (id INTEGER PRIMARY KEY, parent_payment_id INTEGER, status_id INTEGER, amount INTEGER)');
        $connection->executeStatement('INSERT INTO payment_status VALUES (1, FALSE, FALSE), (2, FALSE, TRUE), (3, TRUE, FALSE)');
        $connection->executeStatement('INSERT INTO payment VALUES (1, NULL, 2, 1000), (2, 1, 2, -200), (3, 1, 1, -150), (4, 1, 3, -300), (5, 9, 2, -400), (6, 1, 2, 100)');

        $repository = new PaymentsRepository($db);
        self::assertSame(350, $repository->getRefundedAmountPence(1));
        self::assertSame(0, $repository->getRefundedAmountPence(42));
        self::assertSame(200, $repository->getCompletedRefundedAmountPence(1));
        self::assertSame(0, $repository->getCompletedRefundedAmountPence(42));
    }
}