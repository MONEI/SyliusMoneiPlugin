<?php

declare(strict_types=1);

namespace Monei\SyliusPlugin\Customer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Sylius\Component\Core\Model\ShopUserInterface;
use Sylius\Component\Customer\Model\CustomerInterface;

final readonly class CustomerMappingStore
{
    public function __construct(
        private Connection $defaultConnection,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function shopUserTable(): string
    {
        return $this->entityManager->getClassMetadata(ShopUserInterface::class)->getTableName();
    }

    public function find(int $customerId, string $accountId, string $mode): ?string
    {
        return $this->onPrimary(static function (Connection $connection) use ($customerId, $accountId, $mode): ?string {
            $id = $connection->fetchOne(
                'SELECT monei_customer_id FROM monei_customer WHERE customer_id = ? AND account_id = ? AND mode = ?',
                [$customerId, $accountId, $mode],
            );

            return false === $id ? null : (string) $id;
        });
    }

    /** @return list<array{account_id: string, mode: string, monei_customer_id: string}> */
    public function findAll(int $customerId): array
    {
        return $this->onPrimary(static function (Connection $connection) use ($customerId): array {
            /** @var list<array{account_id: string, mode: string, monei_customer_id: string}> $rows */
            $rows = $connection->fetchAllAssociative(
                'SELECT account_id, mode, monei_customer_id FROM monei_customer WHERE customer_id = ? ORDER BY mode, account_id',
                [$customerId],
            );

            return $rows;
        });
    }

    public function insert(int $customerId, string $accountId, string $mode, string $moneiCustomerId): bool
    {
        try {
            $this->onPrimary(static fn (Connection $connection) => $connection->insert('monei_customer', [
                'customer_id' => $customerId,
                'account_id' => $accountId,
                'mode' => $mode,
                'monei_customer_id' => $moneiCustomerId,
            ]));
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    public function deleteIfHolds(int $customerId, string $accountId, string $mode, string $moneiCustomerId): void
    {
        $this->onPrimary(static fn (Connection $connection) => $connection->delete('monei_customer', [
            'customer_id' => $customerId,
            'account_id' => $accountId,
            'mode' => $mode,
            'monei_customer_id' => $moneiCustomerId,
        ]));
    }

    public function shopUserExists(int $id): bool
    {
        return $this->rowExists(ShopUserInterface::class, $id);
    }

    public function customerExists(int $id): bool
    {
        return $this->rowExists(CustomerInterface::class, $id);
    }

    /** @param class-string $class */
    private function rowExists(string $class, int $id): bool
    {
        $metadata = $this->entityManager->getClassMetadata($class);
        $table = $metadata->getTableName();
        $idColumn = $metadata->getSingleIdentifierColumnName();

        return $this->onPrimary(static fn (Connection $connection): bool => false !== $connection->fetchOne(
            'SELECT 1 FROM '.$connection->quoteIdentifier($table).' WHERE '.$connection->quoteIdentifier($idColumn).' = ?',
            [$id],
        ));
    }

    /**
     * Use an independent connection so mapping writes commit outside the payment transaction
     * and reads see the latest commit, including when replicas lag.
     *
     * @template T
     *
     * @param callable(Connection): T $operation
     *
     * @return T
     */
    private function onPrimary(callable $operation): mixed
    {
        $connection = DriverManager::getConnection($this->defaultConnection->getParams());

        try {
            if ($connection instanceof PrimaryReadReplicaConnection) {
                $connection->ensureConnectedToPrimary();
            }

            return $operation($connection);
        } finally {
            $connection->close();
        }
    }
}
