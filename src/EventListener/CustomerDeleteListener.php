<?php

declare(strict_types=1);

namespace Monei\SyliusPlugin\EventListener;

use Doctrine\ORM\Event\OnFlushEventArgs;
use Monei\SyliusPlugin\Customer\CustomerMappingStore;
use Monei\SyliusPlugin\Customer\CustomerService;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\ShopUserInterface;
use Sylius\Component\Customer\Model\CustomerInterface;

final class CustomerDeleteListener
{
    /** @var array<int, array{customer?: true, shop_users?: array<int, true>}> */
    private array $pending = [];

    public function __construct(
        private readonly CustomerMappingStore $store,
        private readonly CustomerService $customers,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        $unitOfWork = $event->getObjectManager()->getUnitOfWork();
        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            $customerId = null;
            try {
                if ($entity instanceof ShopUserInterface) {
                    // The API detaches the customer before removing its shop user.
                    /** @var CustomerInterface|null $customer */
                    $customer = $unitOfWork->getOriginalEntityData($entity)['customer'] ?? $entity->getCustomer();
                    $customerId = (int) $customer?->getId();
                    $shopUserId = (int) $entity->getId();
                    if ($customerId > 0 && $shopUserId > 0) {
                        $this->pending[$customerId]['shop_users'][$shopUserId] = true;
                    }
                } elseif ($entity instanceof CustomerInterface) {
                    $customerId = (int) $entity->getId();
                    if ($customerId > 0) {
                        $this->pending[$customerId]['customer'] = true;
                    }
                }
            } catch (\Throwable $e) {
                $this->logger->error('[MONEI Customers] Could not record removed customer or shop user.', ['customer_id' => $customerId, 'code' => $e->getCode()]);
            }
        }
    }

    public function runPending(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as $customerId => $removed) {
            try {
                if ($this->wasDeleted($customerId, $removed)) {
                    $this->customers->deleteCustomer($customerId);
                }
            } catch (\Throwable $e) {
                $this->logger->error('[MONEI Customers] Could not verify committed customer erasure.', ['customer_id' => $customerId, 'code' => $e->getCode()]);
            }
        }
    }

    /** @param array{customer?: true, shop_users?: array<int, true>} $removed */
    private function wasDeleted(int $customerId, array $removed): bool
    {
        // Flush runs inside the delete transaction. Only erase after the removed row is gone.
        if (isset($removed['customer']) && !$this->store->rowExists($this->store->customerTable(), $customerId)) {
            return true;
        }

        foreach (array_keys($removed['shop_users'] ?? []) as $shopUserId) {
            if (!$this->store->rowExists($this->store->shopUserTable(), $shopUserId)) {
                return true;
            }
        }

        return false;
    }
}
