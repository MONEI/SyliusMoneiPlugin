<?php

declare(strict_types=1);

namespace Monei\SyliusPlugin\Tests\Unit\Api;

use Doctrine\DBAL\Connection;
use Monei\Internal\GuzzleHttp\Client;
use Monei\Internal\GuzzleHttp\Handler\MockHandler;
use Monei\Internal\GuzzleHttp\HandlerStack;
use Monei\Internal\GuzzleHttp\Middleware;
use Monei\Internal\GuzzleHttp\Psr7\Response;
use Monei\Internal\Psr\Http\Message\RequestInterface;
use Monei\SyliusPlugin\Api\MoneiApiFactory;
use Monei\SyliusPlugin\Connect\ConnectionStore;
use Monei\SyliusPlugin\Gateway\GatewayConfigurationProvider;
use PHPUnit\Framework\TestCase;

final class MoneiApiFactoryTest extends TestCase
{
    /** The SDK's default Configuration is a process-wide singleton: a second key must not replace the first. */
    public function testCustomerDeleteKeepsItsOwnKeyAndUsesTheLongTimeoutClient(): void
    {
        /** @var list<array{request: RequestInterface}> $history */
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], '{"id":"pay_a","status":"PENDING"}'),
            new Response(200, ['Content-Type' => 'application/json'], '{"id":"cus_b","deleted":true}'),
            new Response(200, ['Content-Type' => 'application/json'], '{"id":"pay_a","status":"PENDING"}'),
        ]));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);
        $renderHistory = [];
        $renderStack = HandlerStack::create(new MockHandler());
        $renderStack->push(Middleware::history($renderHistory));
        $renderClient = new Client(['handler' => $renderStack]);
        $provider = new GatewayConfigurationProvider(new ConnectionStore($this->createStub(Connection::class), null));
        $factory = new MoneiApiFactory($client, 'MONEI/Sylius/2.0.1 (Sylius v2.3.2; PHP v8.3.36)', $renderClient, $provider);

        $apiA = $factory->forApiKey('pk_test_aaaa');
        $apiA->getPayment('pay_a');
        $factory->forApiKey('pk_live_bbbb')->deleteCustomer('cus_b');
        $apiA->getPayment('pay_a');

        self::assertSame('pk_test_aaaa', $history[0]['request']->getHeaderLine('Authorization'));
        self::assertSame('pk_live_bbbb', $history[1]['request']->getHeaderLine('Authorization'));
        self::assertSame('pk_test_aaaa', $history[2]['request']->getHeaderLine('Authorization'));
        self::assertSame([], $renderHistory);
        self::assertSame('MONEI/Sylius/2.0.1 (Sylius v2.3.2; PHP v8.3.36)', $history[0]['request']->getHeaderLine('User-Agent'));
        self::assertSame('MONEI/Sylius/2.0.1 (Sylius v2.3.2; PHP v8.3.36)', $history[1]['request']->getHeaderLine('User-Agent'));
    }
}
