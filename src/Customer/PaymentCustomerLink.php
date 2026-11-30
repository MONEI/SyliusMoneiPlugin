<?php

declare(strict_types=1);

namespace Monei\SyliusPlugin\Customer;

use Monei\ApiException;
use Monei\Model\CreatePaymentRequest;
use Monei\Model\Payment as MoneiPayment;
use Monei\SyliusPlugin\Api\MoneiApi;
use Monei\SyliusPlugin\Gateway\GatewayConfiguration;
use Psr\Log\LoggerInterface;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\PaymentInterface;

final readonly class PaymentCustomerLink
{
    public function __construct(
        private CustomerService $customers,
        private LoggerInterface $logger,
    ) {
    }

    public function createPayment(MoneiApi $api, CreatePaymentRequest $request, PaymentInterface $payment, GatewayConfiguration $scope): MoneiPayment
    {
        $customerId = 0;
        $linkedId = null;
        try {
            $order = $payment->getOrder();
            $customer = $order?->getCustomer();
            if (null !== $order && !$order->isCreatedByGuest()
                && $customer instanceof CustomerInterface && null !== ($user = $customer->getUser())) {
                $customerId = (int) $customer->getId();
                $id = $this->customers->getOrCreateCustomerId(
                    $scope,
                    $customerId,
                    (int) $user->getId(),
                    (string) $customer->getEmail(),
                    $customer->getFullName(),
                    (string) ($customer->getPhoneNumber() ?: $order->getBillingAddress()?->getPhoneNumber()),
                );
                if (null !== $id) {
                    $request->setCustomerId($id);
                    $linkedId = $id;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('[MONEI Customers] Could not link customer to payment.', ['customer_id' => $customerId, 'code' => $e->getCode()]);
        }

        try {
            return $api->createPayment($request);
        } catch (ApiException $e) {
            if (null === $linkedId || 404 !== $e->getCode() || 'Customer not found' !== MoneiApi::errorMessage($e)) {
                throw $e;
            }

            $this->customers->forgetCustomerId($scope, $customerId, $linkedId);
            $request->offsetSet('customer_id', null); // @phpstan-ignore argument.type (The SDK documents an integer but uses string keys.)

            return $api->createPayment($request);
        }
    }
}
