<?php

declare(strict_types=1);

namespace Monei\SyliusPlugin\Tests\Functional\Customer;

use Monei\Internal\GuzzleHttp\Psr7\Response;
use Monei\Internal\Psr\Http\Message\RequestInterface;
use Monei\SyliusPlugin\Customer\CustomerMappingStore;
use Monei\SyliusPlugin\Tests\Functional\MoneiMockHandler;
use Monei\SyliusPlugin\Tests\Functional\MoneiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

final class PaymentCustomerLinkTest extends MoneiTestCase
{
    #[DataProvider('unlinkedOrders')]
    public function testUnlinkableOrdersDoNotCreateRemoteCustomers(bool $loggedIn, ?string $accountId, bool $removeUser): void
    {
        $user = $this->giveCustomerShopUser();
        $order = $this->order($loggedIn, $accountId);
        if ($removeUser) {
            $this->secondConnection()->delete($this->store()->shopUserTable(), ['id' => $user->getId()]);
        }
        MoneiMockHandler::appendFor('POST /payments', self::moneiPayment('pay_1', 'PENDING'));

        $this->pay($order);

        self::assertSame(['POST /payments'], $this->requestKeys());
        self::assertArrayNotHasKey('customerId', self::lastRequestBody());
        self::assertRedirectsTo('https://secure.monei.com/payments/pay_1', HttpResponse::HTTP_SEE_OTHER);
    }

    public static function unlinkedOrders(): iterable
    {
        yield 'manual method with no account' => [true, null, false];
        yield 'guest order for a registered customer' => [false, self::ACCOUNT_ID, false];
        yield 'registered buyer deleted before pay' => [true, self::ACCOUNT_ID, true];
    }

    #[DataProvider('customerProfiles')]
    public function testCustomerCreateUsesBuyerProfileAndOnlyFallsBackToBillingPhone(bool $hasProfile): void
    {
        $this->giveCustomerShopUser();
        $this->customer->setFirstName($hasProfile ? 'Registered' : null);
        $this->customer->setLastName($hasProfile ? 'Buyer' : null);
        $this->customer->setPhoneNumber($hasProfile ? '+34600123456' : null);
        $order = $this->order();
        $billing = $order->getBillingAddress();
        self::assertNotNull($billing);
        $billing->setFirstName('Billing');
        $billing->setLastName('Recipient');
        $billing->setPhoneNumber('600555555');
        $this->entityManager()->flush();
        MoneiMockHandler::appendFor('POST /customers', new Response(200, ['Content-Type' => 'application/json'], '{"id":"cus_1"}'));
        MoneiMockHandler::appendFor('POST /payments', self::moneiPayment('pay_1', 'PENDING'));

        $this->pay($order);

        self::assertSame(['POST /customers', 'POST /payments'], $this->requestKeys());
        $body = self::body(MoneiMockHandler::history()[0]);
        self::assertSame($this->customer->getEmail(), $body['email']);
        self::assertSame($hasProfile ? '+34600123456' : '600555555', $body['phone']);
        if ($hasProfile) {
            self::assertSame('Registered Buyer', $body['name']);
        } else {
            self::assertArrayNotHasKey('name', $body);
        }
        self::assertSame(['platform' => 'sylius', 'platformCustomerId' => (string) $this->customer->getId()], $body['metadata']);
        $payment = self::lastRequestBody();
        self::assertSame('cus_1', $payment['customerId']);
        self::assertSame('Billing Recipient', $payment['customer']['name']);
    }

    public static function customerProfiles(): iterable
    {
        yield 'buyer profile preferred' => [true];
        yield 'billing phone only when buyer has no phone' => [false];
    }

    #[DataProvider('staleScenarios')]
    public function testStaleCustomerRetriesOnceWithoutIdAndPreservesAReplacementMapping(bool $replaced, bool $retryFails): void
    {
        $this->giveCustomerShopUser();
        $order = $this->order();
        $store = $this->store();
        $id = (int) $this->customer->getId();
        $store->insert($id, self::ACCOUNT_ID, 'test', 'cus_stale');
        MoneiMockHandler::appendFor('POST /payments', static function () use ($store, $id, $replaced): Response {
            if ($replaced) {
                $store->deleteIfHolds($id, self::ACCOUNT_ID, 'test', 'cus_stale');
                $store->insert($id, self::ACCOUNT_ID, 'test', 'cus_replacement');
            }

            return self::error(404, 'Customer not found');
        }, $retryFails ? self::error(404, 'Customer not found') : self::moneiPayment('pay_1', 'PENDING'));

        $this->pay($order);

        self::assertSame(['POST /payments', 'POST /payments'], $this->requestKeys());
        self::assertSame('cus_stale', self::body(MoneiMockHandler::history()[0])['customerId']);
        self::assertArrayNotHasKey('customerId', self::lastRequestBody());
        self::assertSame($replaced ? 'cus_replacement' : null, $store->find($id, self::ACCOUNT_ID, 'test'));
        if ($retryFails) {
            self::assertSame(PaymentInterface::STATE_FAILED, $this->paymentState($order));
        } else {
            self::assertRedirectsTo('https://secure.monei.com/payments/pay_1', HttpResponse::HTTP_SEE_OTHER);
        }
    }

    public static function staleScenarios(): iterable
    {
        yield 'clear stale mapping' => [false, false];
        yield 'keep a newer mapping' => [true, false];
        yield 'second stale error fails the payment' => [false, true];
    }

    #[DataProvider('nonRetryableErrors')]
    public function testOtherPaymentErrorsAreNeverRetried(bool $linked, string $message): void
    {
        $this->giveCustomerShopUser();
        $order = $this->order(true, $linked ? self::ACCOUNT_ID : null);
        $id = (int) $this->customer->getId();
        if ($linked) {
            $this->store()->insert($id, self::ACCOUNT_ID, 'test', 'cus_existing');
        }
        MoneiMockHandler::appendFor('POST /payments', self::error(404, $message));

        $this->pay($order);

        self::assertSame(['POST /payments'], $this->requestKeys());
        self::assertSame(PaymentInterface::STATE_FAILED, $this->paymentState($order));
        self::assertSame($linked ? 'cus_existing' : null, $this->store()->find($id, self::ACCOUNT_ID, 'test'));
    }

    public static function nonRetryableErrors(): iterable
    {
        yield 'unrelated 404 with a link' => [true, 'Payment method not found'];
        yield 'customer 404 without a link' => [false, 'Customer not found'];
    }

    public function testCustomerApiOutageDoesNotBlockPayment(): void
    {
        $this->giveCustomerShopUser();
        $order = $this->order();
        MoneiMockHandler::appendFor('POST /customers', self::error(500, 'Unavailable'));
        MoneiMockHandler::appendFor('POST /payments', self::moneiPayment('pay_1', 'PENDING'));

        $this->pay($order);

        self::assertSame(['POST /customers', 'POST /payments'], $this->requestKeys());
        self::assertArrayNotHasKey('customerId', self::lastRequestBody());
        self::assertRedirectsTo('https://secure.monei.com/payments/pay_1', HttpResponse::HTTP_SEE_OTHER);
    }

    private function order(bool $loggedIn = true, ?string $accountId = self::ACCOUNT_ID): OrderInterface
    {
        return $this->placeOrder($this->createMoneiPaymentMethod('MONEI_CARD', ['account_id' => $accountId]), loggedIn: $loggedIn);
    }

    private function store(): CustomerMappingStore
    {
        return self::getContainer()->get('monei.test.customer_mapping_store');
    }

    /** @return array<string, mixed> */
    private static function body(RequestInterface $request): array
    {
        return json_decode((string) $request->getBody(), true, flags: \JSON_THROW_ON_ERROR);
    }
}
