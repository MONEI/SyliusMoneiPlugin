<?php

declare(strict_types=1);

namespace Monei\SyliusPlugin\Tests\Functional\Customer;

use Monei\Internal\GuzzleHttp\Psr7\Response;
use Monei\SyliusPlugin\Customer\CustomerMappingStore;
use Monei\SyliusPlugin\Customer\CustomerService;
use Monei\SyliusPlugin\Gateway\GatewayConfiguration;
use Monei\SyliusPlugin\Tests\Functional\MoneiMockHandler;
use Monei\SyliusPlugin\Tests\Functional\MoneiTestCase;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use Sylius\Component\Core\Model\ShopUserInterface;

final class CustomerServiceTest extends MoneiTestCase
{
    private int $customerId;
    private int $shopUserId;
    private CustomerMappingStore $store;
    private CustomerService $customers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->restoreHiddenShopUserTable();
        $this->customerId = (int) $this->customer->getId();
        $this->shopUserId = (int) $this->giveCustomerShopUser()->getId();
        $this->store = self::getContainer()->get('monei.test.customer_mapping_store');
        $this->customers = self::getContainer()->get('monei.test.customer_service');
    }

    public function testRepeatedPaymentsDoNotCreateAnotherCustomer(): void
    {
        $this->seed('test', 'cus_existing');
        self::assertSame('cus_existing', $this->link());
        self::assertSame([], MoneiMockHandler::history());
    }

    #[DataProvider('failedCreates')]
    public function testCreateFailureDoesNotStoreAnIdOrLogTheBuyersEmail(string $failure): void
    {
        MoneiMockHandler::appendFor('POST /customers', match ($failure) {
            'error' => static fn () => throw new \Error('buyer@example.com'),
            'http' => self::error(400, 'Invalid email buyer@example.com'),
            'missing_id' => self::answer([]),
        });

        self::assertNull($this->link());
        self::assertSame([], $this->store->findAll($this->customerId));
        $this->assertLogged(Level::Error);
        self::assertStringNotContainsString('buyer@example.com', json_encode($this->moneiLogs(), \JSON_THROW_ON_ERROR));
    }

    public static function failedCreates(): iterable
    {
        yield 'PHP error' => ['error'];
        yield 'API error' => ['http'];
        yield 'missing ID' => ['missing_id'];
    }

    public function testLivePaymentDoesNotReuseTheTestCustomerAndEmptyPhoneIsOmitted(): void
    {
        $this->seed('test', 'cus_test');
        MoneiMockHandler::appendFor('POST /customers', self::answer(['id' => 'cus_live']));

        self::assertSame('cus_live', $this->link(['api_key' => 'pk_live_fixture', 'account_id' => strtoupper(self::ACCOUNT_ID)]));
        $body = json_decode((string) MoneiMockHandler::history()[0]->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('phone', $body);
        $rows = $this->store->findAll($this->customerId);
        self::assertSame(self::ACCOUNT_ID, $rows[0]['account_id']);
        self::assertSame('cus_live', $rows[0]['monei_customer_id']);
    }

    public function testModeSpecificKeysEraseRowsEvenWhenOneMethodHasInvalidCheckoutSettings(): void
    {
        $this->createMoneiPaymentMethod('TEST', ['account_id' => strtoupper(self::ACCOUNT_ID)]);
        $this->createMoneiPaymentMethod('LIVE', ['account_id' => self::ACCOUNT_ID, 'api_key' => 'pk_live_fixture', 'order_id_prefix' => 'invalid prefix']);
        $this->seed('live', 'cus_live');
        $this->seed('test', 'cus_test');
        MoneiMockHandler::appendFor('DELETE /customers/cus_live', self::deleted('cus_live'));
        MoneiMockHandler::appendFor('DELETE /customers/cus_test', self::error(404, 'Customer not found'));

        $this->customers->deleteCustomer($this->customerId);

        self::assertSame(['pk_live_fixture', self::API_KEY], array_map(static fn ($request) => $request->getHeaderLine('Authorization'), MoneiMockHandler::history()));
        self::assertSame([], $this->store->findAll($this->customerId));
        $this->assertLogged(Level::Debug, 'cus_test');
    }

    #[DataProvider('deleteFailures')]
    public function testFailedErasureKeepsItsMappingAndDoesNotStopTheNextMode(string $failure): void
    {
        $this->createMoneiPaymentMethod('TEST', ['account_id' => self::ACCOUNT_ID]);
        $live = $this->createMoneiPaymentMethod('LIVE', ['account_id' => self::ACCOUNT_ID, 'api_key' => 'pk_live_fixture']);
        $live->setEnabled(false);
        $this->entityManager()->flush();
        $this->seed('live', 'cus_live');
        $this->seed('test', 'cus_test');
        $this->store->insert($this->customerId, 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'test', 'cus_unmatched');
        MoneiMockHandler::appendFor('DELETE /customers/cus_live', match ($failure) {
            'error' => static fn () => throw new \Error('pk_live_fixture'),
            'http' => self::error(500, 'Bad key pk_live_fixture'),
        });
        MoneiMockHandler::appendFor('DELETE /customers/cus_test', self::deleted('cus_test'));

        $this->customers->deleteCustomer($this->customerId);

        self::assertSame('cus_live', $this->store->find($this->customerId, self::ACCOUNT_ID, 'live'));
        self::assertNull($this->store->find($this->customerId, self::ACCOUNT_ID, 'test'));
        self::assertSame('cus_unmatched', $this->store->find($this->customerId, 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'test'));
        $this->assertLogged(Level::Error, 'cus_live', self::ACCOUNT_ID, 'live');
        $this->assertLogged(Level::Error, 'cus_unmatched', 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'test');
        self::assertStringNotContainsString('pk_live_fixture', json_encode($this->moneiLogs(), \JSON_THROW_ON_ERROR));
    }

    public static function deleteFailures(): iterable
    {
        yield 'PHP error' => ['error'];
        yield 'API error' => ['http'];
    }

    public function testConnectLiveCanEraseEvenWithoutAConnectedLiveMethod(): void
    {
        $this->createConnectedTestMethod();
        self::getContainer()->get('monei.test.connection_store')->writeMode(true, self::ACCOUNT_ID, 'mk_live_fixture', 'mksec_live_fixture');
        $this->seed('live', 'cus_live');
        MoneiMockHandler::appendFor('DELETE /customers/cus_live', self::deleted('cus_live'));

        $this->customers->deleteCustomer($this->customerId);

        self::assertSame('mk_live_fixture', MoneiMockHandler::history()[0]->getHeaderLine('Authorization'));
        self::assertSame([], $this->store->findAll($this->customerId));
    }

    #[DataProvider('cleanupResults')]
    public function testConcurrentCreateKeepsTheWinningRowEvenIfDuplicateCleanupFails(bool $cleanupFails): void
    {
        MoneiMockHandler::appendFor('POST /customers', function (): Response {
            $this->secondConnection()->insert('monei_customer', [
                'customer_id' => $this->customerId,
                'account_id' => self::ACCOUNT_ID,
                'mode' => 'test',
                'monei_customer_id' => 'cus_winner',
            ]);

            return self::answer(['id' => 'cus_duplicate']);
        });
        MoneiMockHandler::appendFor('DELETE /customers/cus_duplicate', $cleanupFails ? self::error(500, 'Unavailable') : self::deleted('cus_duplicate'));

        self::assertSame('cus_winner', $this->link());
        self::assertSame('cus_winner', $this->store->find($this->customerId, self::ACCOUNT_ID, 'test'));
        if ($cleanupFails) {
            $this->assertLogged(Level::Error, 'cus_duplicate', self::ACCOUNT_ID, 'test');
        }
    }

    public static function cleanupResults(): iterable
    {
        yield 'cleanup succeeds' => [false];
        yield 'cleanup fails' => [true];
    }

    public function testRejectedMappingDoesNotLeaveTheNewCustomerUnmapped(): void
    {
        $id = str_repeat('a', 65);
        MoneiMockHandler::appendFor('POST /customers', self::answer(['id' => $id]));
        MoneiMockHandler::appendFor('DELETE /customers/'.$id, self::deleted($id));

        self::assertNull($this->link());
        self::assertSame([], $this->store->findAll($this->customerId));
        $this->assertLogged(Level::Error, $id, self::ACCOUNT_ID, 'test');
    }

    public function testMissingAccountIdDoesNotCreateAnUnerasableCustomer(): void
    {
        self::assertNull($this->link(['account_id' => null]));
        self::assertSame([], MoneiMockHandler::history());
        self::assertSame([], $this->store->findAll($this->customerId));
        $this->assertLogged(Level::Debug);
    }

    #[DataProvider('shopUserChanges')]
    public function testShopUserErasureDuringCreateDoesNotLeaveCustomerPiiBehind(bool $registerAgain): void
    {
        MoneiMockHandler::appendFor('POST /customers', function () use ($registerAgain): Response {
            $db = $this->secondConnection();
            $table = $this->store->shopUserTable();
            $oldUser = $db->fetchAssociative('SELECT * FROM '.$db->quoteIdentifier($table).' WHERE id = ?', [$this->shopUserId]);
            $db->delete($table, ['id' => $this->shopUserId]);
            if ($registerAgain) {
                self::assertIsArray($oldUser);
                unset($oldUser['id']);
                $db->insert($table, $oldUser);
            }

            return self::answer(['id' => 'cus_late']);
        });
        MoneiMockHandler::appendFor('DELETE /customers/cus_late', self::deleted('cus_late'));

        self::assertNull($this->link());
        self::assertSame([], $this->store->findAll($this->customerId));
    }

    public static function shopUserChanges(): iterable
    {
        yield 'removed' => [false];
        yield 'removed then registered again' => [true];
    }

    public function testFailingShopUserRecheckDoesNotKeepMappingToErasedCustomer(): void
    {
        $db = $this->secondConnection();
        $table = $db->quoteIdentifier($this->store->shopUserTable());
        $db->executeStatement('SET SESSION lock_wait_timeout = 5');
        $db->executeStatement('RENAME TABLE '.$table.' TO monei_test_hidden_shop_user');
        try {
            MoneiMockHandler::appendFor('POST /customers', self::answer(['id' => 'cus_recheck']));
            MoneiMockHandler::appendFor('DELETE /customers/cus_recheck', self::deleted('cus_recheck'));

            self::assertNull($this->link());
            self::assertSame([], $this->store->findAll($this->customerId));
            $this->assertLogged(Level::Error, 'cus_recheck', self::ACCOUNT_ID, 'test');
        } finally {
            $db->executeStatement('RENAME TABLE monei_test_hidden_shop_user TO '.$table);
        }
    }

    /** A run killed inside the re-check test leaves the shop user table renamed for every later run. */
    private function restoreHiddenShopUserTable(): void
    {
        $db = $this->secondConnection();
        if (false !== $db->fetchOne("SHOW TABLES LIKE 'monei_test_hidden_shop_user'")) {
            $table = $this->entityManager()->getClassMetadata(ShopUserInterface::class)->getTableName();
            $db->executeStatement('RENAME TABLE monei_test_hidden_shop_user TO '.$db->quoteIdentifier($table));
        }
    }

    private function seed(string $mode, string $id): void
    {
        self::assertTrue($this->store->insert($this->customerId, self::ACCOUNT_ID, $mode, $id));
    }

    /** @param array<string, mixed> $config */
    private function link(array $config = []): ?string
    {
        $scope = GatewayConfiguration::fromArray($config + ['api_key' => self::API_KEY, 'account_id' => self::ACCOUNT_ID, 'payment_method' => 'card']);

        return $this->customers->getOrCreateCustomerId($scope, $this->customerId, $this->shopUserId, 'buyer@example.com', 'Buyer', '');
    }

    private function assertLogged(Level $level, string ...$details): void
    {
        $records = array_filter($this->moneiLogs(), static fn (array $record): bool => $level === $record['level'] && str_starts_with($record['message'], '[MONEI Customers]'));
        foreach ($records as $record) {
            if ([] === array_filter($details, static fn (string $value): bool => !str_contains($record['text'], $value))) {
                $this->addToAssertionCount(1);

                return;
            }
        }

        self::fail('Expected MONEI customers log at level '.$level->name.' with '.implode(', ', $details));
    }

    private static function deleted(string $id): Response
    {
        return self::answer(['id' => $id, 'deleted' => true]);
    }

    /** @param array<string, mixed> $body */
    private static function answer(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode((object) $body, \JSON_THROW_ON_ERROR));
    }
}
