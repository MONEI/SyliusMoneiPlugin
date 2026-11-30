<?php

declare(strict_types=1);

namespace Monei\SyliusPlugin\Tests\Unit\Api;

use Doctrine\DBAL\Connection;
use Monei\ApiException;
use Monei\Internal\GuzzleHttp\Client;
use Monei\Internal\GuzzleHttp\Handler\MockHandler;
use Monei\Internal\GuzzleHttp\Psr7\Response;
use Monei\SyliusPlugin\Api\MoneiApi;
use Monei\SyliusPlugin\Api\MoneiApiFactory;
use Monei\SyliusPlugin\Connect\ConnectionStore;
use Monei\SyliusPlugin\Gateway\GatewayConfigurationProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MoneiApiTest extends TestCase
{
    /** The SDK gives code 0 for a connect error or a timeout: "HTTP 0" tells the admin nothing. */
    public function testReasonOfAConnectErrorIsNetworkError(): void
    {
        self::assertSame('network error', MoneiApi::reason(new ApiException('[0] cURL error 28', 0)));
    }

    /**
     * A client without `http_errors` gets an error model, not an exception: treating it as
     * deleted would drop the mapping of a customer whose data stays at MONEI.
     */
    #[DataProvider('failedDeletes')]
    public function testCustomerDeleteErrorModelIsNotAnErasure(int $status, int $code): void
    {
        $client = new Client(['handler' => new MockHandler([new Response($status, ['Content-Type' => 'application/json'], '{"status":"Error","statusCode":'.$status.',"message":"x"}')]), 'http_errors' => false]);
        $api = (new MoneiApiFactory($client, 'test', $client, new GatewayConfigurationProvider(new ConnectionStore($this->createStub(Connection::class), null))))->forApiKey('pk_test_a');

        try {
            $api->deleteCustomer('cus_1');
            self::fail('A failed delete must throw.');
        } catch (ApiException $e) {
            self::assertSame($code, $e->getCode());
        }
    }

    /** @return iterable<string, array{int, int}> */
    public static function failedDeletes(): iterable
    {
        yield 'not found stays a 404, which counts as erased' => [404, 404];
        yield 'server error' => [500, 502];
    }
}
