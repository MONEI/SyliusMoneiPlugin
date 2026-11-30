<?php

declare(strict_types=1);

namespace Monei\SyliusPlugin\Tests\Functional\Customer;

use Monei\SyliusPlugin\Customer\CustomerMappingStore;
use Monei\SyliusPlugin\Tests\Functional\MoneiTestCase;

final class CustomerMappingStoreTest extends MoneiTestCase
{
    public function testPaymentRollbackDoesNotLoseTheMappingForACreatedMoneiCustomer(): void
    {
        $store = $this->store();
        $connection = $this->entityManager()->getConnection();
        $customerId = (int) $this->customer->getId();
        $accountId = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';

        $connection->beginTransaction();
        try {
            self::assertTrue($store->rowExists($store->customerTable(), $customerId));
            self::assertTrue($store->insert($customerId, $accountId, 'test', 'cus_1'));
        } finally {
            $connection->rollBack();
        }

        self::assertSame('cus_1', $store->find($customerId, $accountId, 'test'));
    }

    public function testShopUserRecheckDoesNotReadThePaymentTransactionsOldSnapshot(): void
    {
        $user = $this->giveCustomerShopUser();
        $id = (int) $user->getId();
        $store = $this->store();
        $table = $store->shopUserTable();
        $connection = $this->entityManager()->getConnection();

        $connection->beginTransaction();
        try {
            self::assertNotFalse($connection->fetchOne('SELECT 1 FROM '.$connection->quoteIdentifier($table).' WHERE id = ?', [$id]));
            $this->secondConnection()->delete($table, ['id' => $id]);
            self::assertFalse($store->rowExists($table, $id));
        } finally {
            $connection->rollBack();
        }
    }

    private function store(): CustomerMappingStore
    {
        $store = self::getContainer()->get('monei.test.customer_mapping_store');
        self::assertInstanceOf(CustomerMappingStore::class, $store);

        return $store;
    }
}
