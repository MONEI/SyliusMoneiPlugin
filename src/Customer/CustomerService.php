<?php

declare(strict_types=1);

namespace Monei\SyliusPlugin\Customer;

use Monei\ApiException;
use Monei\Model\CreateCustomerRequest;
use Monei\SyliusPlugin\Api\MoneiApi;
use Monei\SyliusPlugin\Api\MoneiApiFactory;
use Monei\SyliusPlugin\Connect\ConnectionStore;
use Monei\SyliusPlugin\Gateway\GatewayConfiguration;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\PaymentMethodInterface;
use Sylius\Component\Payment\Repository\PaymentMethodRepositoryInterface;

final class CustomerService
{
    /** @param PaymentMethodRepositoryInterface<PaymentMethodInterface> $paymentMethods */
    public function __construct(
        private readonly CustomerMappingStore $store,
        private readonly MoneiApiFactory $apiFactory,
        private readonly PaymentMethodRepositoryInterface $paymentMethods,
        private readonly ConnectionStore $connectionStore,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function getOrCreateCustomerId(GatewayConfiguration $scope, int $customerId, int $shopUserId, string $email, string $name, string $phone): ?string
    {
        $accountId = strtolower($scope->accountId ?? '');
        $mode = $scope->testMode() ? 'test' : 'live';
        $context = ['customer_id' => $customerId, 'account_id' => $accountId, 'mode' => $mode];

        try {
            if ($customerId < 1 || '' === $accountId) {
                $this->logger->debug('[MONEI Customers] No customer or account ID for linking.', $context);

                return null;
            }

            $storedId = $this->store->find($customerId, $accountId, $mode);
            if (null !== $storedId) {
                return $storedId;
            }

            $request = new CreateCustomerRequest();
            if ('' !== $email = trim($email)) {
                $request->setEmail($email);
            }
            if ('' !== $name = trim($name)) {
                $request->setName($name);
            }
            if ('' !== $phone = trim($phone)) {
                $request->setPhone($phone);
            }
            $request->setMetadata((object) ['platform' => 'sylius', 'platformCustomerId' => (string) $customerId]);
            $api = $this->apiFactory->forApiKey($scope->apiKey);
            $newId = $api->createCustomer($request);
        } catch (\Throwable $e) {
            $this->logger->error('[MONEI Customers] Could not resolve or create customer.', $context + ['code' => $e->getCode()]);

            return null;
        }

        $context['monei_customer_id'] = $newId;
        $holdsNewId = false;
        try {
            $holdsNewId = $this->store->insert($customerId, $accountId, $mode, $newId);
            $storedId = $holdsNewId ? $newId : $this->store->find($customerId, $accountId, $mode);
            if ($storedId !== $newId) {
                $this->deleteUnmappedCustomer($api, $newId, $context);
                if (null === $storedId) {
                    $this->logger->error('[MONEI Customers] Customer mapping was not saved.', $context);
                }

                return $storedId;
            }

            $holdsNewId = true;
            if ($this->store->rowExists($this->store->shopUserTable(), $shopUserId)) {
                return $newId;
            }
        } catch (\Throwable $e) {
            $this->logger->error('[MONEI Customers] Could not save or verify customer mapping.', $context + ['code' => $e->getCode()]);
        }

        $this->deleteUnmappedCustomer($api, $newId, $context);
        if ($holdsNewId) {
            $this->removeMapping($customerId, $accountId, $mode, $newId, $context);
        }

        return null;
    }

    public function forgetCustomerId(GatewayConfiguration $scope, int $customerId, string $staleCustomerId): void
    {
        if (null === $scope->accountId) {
            return;
        }

        $accountId = strtolower($scope->accountId);
        $mode = $scope->testMode() ? 'test' : 'live';
        $this->removeMapping($customerId, $accountId, $mode, $staleCustomerId, [
            'customer_id' => $customerId,
            'account_id' => $accountId,
            'mode' => $mode,
            'monei_customer_id' => $staleCustomerId,
        ]);
    }

    public function deleteCustomer(int $customerId): void
    {
        try {
            $rows = $this->store->findAll($customerId);
        } catch (\Throwable $e) {
            $this->logger->error('[MONEI Customers] Could not read customer mappings.', ['customer_id' => $customerId, 'code' => $e->getCode()]);

            return;
        }

        $keys = null;
        foreach ($rows as ['account_id' => $accountId, 'mode' => $mode, 'monei_customer_id' => $id]) {
            $context = ['customer_id' => $customerId, 'account_id' => $accountId, 'mode' => $mode, 'monei_customer_id' => $id];
            try {
                $keys ??= $this->configuredKeys();
                $key = $keys[strtolower($accountId)][$mode] ?? null;
                if (null === $key) {
                    $this->logger->error('[MONEI Customers] No key for the customer account and mode.', $context);

                    continue;
                }

                $this->deleteRemoteCustomer($this->apiFactory->forApiKey($key), $id, $context);
                $this->store->deleteIfHolds($customerId, $accountId, $mode, $id);
            } catch (\Throwable $e) {
                $this->logger->error('[MONEI Customers] Could not erase customer.', $context + ['code' => $e->getCode()]);
            }
        }
    }

    /** @return array<string, array<string, string>> */
    private function configuredKeys(): array
    {
        $connection = $this->connectionStore->read();
        $keys = [];
        foreach (['live' => [$connection->liveAccountId, $connection->liveApiKey], 'test' => [$connection->testAccountId, $connection->testApiKey]] as $mode => [$accountId, $key]) {
            if (null !== $accountId && '' !== $accountId && null !== $key && '' !== $key) {
                $keys[strtolower($accountId)][$mode] ??= $key;
            }
        }

        foreach ($this->paymentMethods->findBy([], ['enabled' => 'DESC', 'code' => 'ASC']) as $method) {
            if (!GatewayConfiguration::isMonei($method)) {
                continue;
            }

            $config = $method->getGatewayConfig()?->getConfig() ?? [];
            if (GatewayConfiguration::MANUAL !== ($config[GatewayConfiguration::CREDENTIALS] ?? GatewayConfiguration::MANUAL)) {
                continue;
            }

            $accountId = $config[GatewayConfiguration::ACCOUNT_ID] ?? null;
            $key = $config[GatewayConfiguration::API_KEY] ?? null;
            if (\is_string($accountId) && \is_string($key)
                && 1 === preg_match(GatewayConfiguration::ACCOUNT_ID_PATTERN, $accountId = trim($accountId))
                && 1 === preg_match('/^pk_(test|live)_\S+$/D', $key = trim($key), $matches)) {
                $keys[strtolower($accountId)][$matches[1]] ??= $key;
            }
        }

        return $keys;
    }

    /** @param array<string, int|string> $context */
    private function deleteUnmappedCustomer(MoneiApi $api, string $id, array $context): void
    {
        try {
            $this->deleteRemoteCustomer($api, $id, $context);
        } catch (\Throwable $e) {
            $this->logger->error('[MONEI Customers] Could not erase unmapped customer.', $context + ['code' => $e->getCode()]);
        }
    }

    /** @param array<string, int|string> $context */
    private function deleteRemoteCustomer(MoneiApi $api, string $id, array $context): void
    {
        try {
            $api->deleteCustomer($id);
        } catch (ApiException $e) {
            if (404 !== $e->getCode()) {
                throw $e;
            }

            $this->logger->debug('[MONEI Customers] Customer already erased.', $context + ['code' => 404]);
        }
    }

    /** @param array<string, int|string> $context */
    private function removeMapping(int $customerId, string $accountId, string $mode, string $id, array $context): void
    {
        try {
            $this->store->deleteIfHolds($customerId, $accountId, $mode, $id);
        } catch (\Throwable $e) {
            $this->logger->error('[MONEI Customers] Could not remove customer mapping.', $context + ['code' => $e->getCode()]);
        }
    }
}
