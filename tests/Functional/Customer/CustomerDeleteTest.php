<?php

declare(strict_types=1);

namespace Monei\SyliusPlugin\Tests\Functional\Customer;

use Monei\Internal\GuzzleHttp\Psr7\Response;
use Monei\SyliusPlugin\Customer\CustomerMappingStore;
use Monei\SyliusPlugin\EventListener\CustomerDeleteListener;
use Monei\SyliusPlugin\Tests\Functional\MoneiMockHandler;
use Monei\SyliusPlugin\Tests\Functional\MoneiTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

final class CustomerDeleteTest extends MoneiTestCase
{
    private int $customerId;
    private CustomerMappingStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->customerId = (int) $this->customer->getId();
        $this->store = self::getContainer()->get('monei.test.customer_mapping_store');
        $this->createMoneiPaymentMethod('MONEI_CARD', ['account_id' => self::ACCOUNT_ID]);
        $this->store->insert($this->customerId, self::ACCOUNT_ID, 'test', 'cus_erase');
    }

    public function testApiErasesTheCustomerEvenAfterDetachingItFromTheShopUser(): void
    {
        $user = $this->giveCustomerShopUser();
        $shopUserId = (int) $user->getId();
        $this->expectRemoteDelete();

        $this->client->request('DELETE', '/api/v2/admin/customers/'.$this->customerId.'/user', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->adminApiToken(),
            'HTTP_ACCEPT' => 'application/ld+json',
        ]);

        self::assertResponseStatusCodeSame(HttpResponse::HTTP_NO_CONTENT);
        self::assertFalse($this->store->rowExists($this->store->shopUserTable(), $shopUserId));
        self::assertSame(self::API_KEY, MoneiMockHandler::history()[0]->getHeaderLine('Authorization'));
        self::assertSame([], $this->store->findAll($this->customerId));
    }

    public function testReregisteringDoesNotSuppressErasureOfTheRemovedShopUser(): void
    {
        $user = $this->giveCustomerShopUser();
        $oldUserId = $user->getId();
        $this->customer->setUser(null);
        $this->entityManager()->remove($user);
        $this->entityManager()->flush();
        $newUser = $this->giveCustomerShopUser();
        self::assertNotSame($oldUserId, $newUser->getId());
        $this->expectRemoteDelete();

        $this->listener()->runPending();

        self::assertSame([], $this->store->findAll($this->customerId));
    }

    public function testConsoleErasesACustomerWhoNoLongerHasAShopUser(): void
    {
        $this->entityManager()->remove($this->customer);
        $this->entityManager()->flush();
        $this->expectRemoteDelete();

        self::getContainer()->get('event_dispatcher')->dispatch(
            new ConsoleTerminateEvent(new Command('test:customer-delete'), new ArrayInput([]), new NullOutput(), 0),
            ConsoleEvents::TERMINATE,
        );

        self::assertSame([], $this->store->findAll($this->customerId));
    }

    public function testRolledBackShopUserDeleteDoesNotEraseMoneiCustomer(): void
    {
        $user = $this->giveCustomerShopUser();
        $entityManager = $this->entityManager();
        $connection = $entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $entityManager->remove($user);
            $entityManager->flush();
        } finally {
            $connection->rollBack();
        }

        $this->listener()->runPending();

        self::assertSame([], MoneiMockHandler::history());
        self::assertSame('cus_erase', $this->store->find($this->customerId, self::ACCOUNT_ID, 'test'));
    }

    private function expectRemoteDelete(): void
    {
        MoneiMockHandler::appendFor('DELETE /customers/cus_erase', new Response(
            200,
            ['Content-Type' => 'application/json'],
            '{"id":"cus_erase","deleted":true}',
        ));
    }

    private function listener(): CustomerDeleteListener
    {
        return self::getContainer()->get('monei.test.customer_delete_listener');
    }
}
