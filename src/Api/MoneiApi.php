<?php

declare(strict_types=1);

namespace Monei\SyliusPlugin\Api;

use Monei\Api\ApplePayDomainApi;
use Monei\Api\CustomersApi;
use Monei\Api\PaymentMethodsApi;
use Monei\Api\PaymentsApi;
use Monei\ApiException;
use Monei\Model\CancelPaymentRequest;
use Monei\Model\CapturePaymentRequest;
use Monei\Model\CreateCustomerRequest;
use Monei\Model\CreatePaymentRequest;
use Monei\Model\Customer;
use Monei\Model\DeletedResource;
use Monei\Model\NotFoundError;
use Monei\Model\Payment;
use Monei\Model\PaymentCancellationReason;
use Monei\Model\PaymentMethods;
use Monei\Model\PaymentMethodsMetadata;
use Monei\Model\PaymentRefundReason;
use Monei\Model\PaymentStatus;
use Monei\Model\RefundPaymentRequest;
use Monei\Model\RegisterApplePayDomainRequest;

/** The MONEI API calls of one account (API key). Every call throws ApiException on an error answer. */
final readonly class MoneiApi
{
    public const PENDING = [PaymentStatus::PENDING, PaymentStatus::PENDING_PROCESSING];

    /** Paid, and not fully refunded. */
    public const REFUNDABLE = [PaymentStatus::SUCCEEDED, PaymentStatus::PARTIALLY_REFUNDED];

    /** The code of the ApiException for a payment answer the SDK cannot read. */
    private const UNREADABLE_ANSWER = 502;

    public function __construct(
        private PaymentsApi $payments,
        private ApplePayDomainApi $applePayDomain,
        private PaymentMethodsApi $paymentMethods,
        private CustomersApi $customers,
    ) {
    }

    /** @throws ApiException */
    public function createCustomer(CreateCustomerRequest $request): string
    {
        $customer = $this->customers->create($request);
        $id = $customer instanceof Customer ? (string) $customer->getId() : '';
        if ('' === $id) {
            throw new \UnexpectedValueException('MONEI answered without a customer ID.');
        }

        return $id;
    }

    /** @throws ApiException */
    public function deleteCustomer(string $id): void
    {
        $result = $this->customers->delete($id);
        // The SDK returns an error model instead of throwing only for a client without the `http_errors` middleware.
        if (!$result instanceof DeletedResource) {
            throw new UnreadableAnswerException(\sprintf('MONEI answered %s instead of a deleted customer.', get_debug_type($result)), $result instanceof NotFoundError ? 404 : self::UNREADABLE_ANSWER);
        }
    }

    /** @throws ApiException */
    public function createPayment(CreatePaymentRequest $request): Payment
    {
        return self::payment(fn () => $this->payments->create($request));
    }

    /** @throws ApiException */
    public function getPayment(string $id): Payment
    {
        $payment = self::payment(fn () => $this->payments->get($id));
        if ($id !== $payment->getId() || '' === self::status($payment)) {
            throw new UnreadableAnswerException('MONEI answered with a mismatched payment id or missing payment status.', self::UNREADABLE_ANSWER);
        }

        return $payment;
    }

    /**
     * Captures the full authorized amount.
     *
     * @throws ApiException
     */
    public function capturePayment(string $id): Payment
    {
        return self::payment(fn () => $this->payments->capture($id, new CapturePaymentRequest()));
    }

    /** @throws ApiException */
    public function cancelPayment(string $id): Payment
    {
        return self::payment(fn () => $this->payments->cancel($id, new CancelPaymentRequest([
            'cancellation_reason' => PaymentCancellationReason::REQUESTED_BY_CUSTOMER,
        ])));
    }

    /**
     * @param int $amount minor units
     *
     * @throws ApiException
     */
    public function refundPayment(string $id, int $amount): Payment
    {
        return self::payment(fn () => $this->payments->refund($id, new RefundPaymentRequest([
            'amount' => $amount,
            'refund_reason' => PaymentRefundReason::REQUESTED_BY_CUSTOMER,
        ])));
    }

    /** @throws ApiException */
    public function registerApplePayDomain(string $domain): void
    {
        $this->applePayDomain->register(new RegisterApplePayDomainRequest(['domain_name' => $domain]));
    }

    /**
     * The card brands of the account (`metadata.card.brands`), in lower case. Empty when MONEI lists none.
     *
     * @return list<string>
     *
     * @throws ApiException
     */
    public function cardBrands(): array
    {
        try {
            $result = $this->paymentMethods->getAllowed();
        } catch (\InvalidArgumentException $e) {
            throw new UnreadableAnswerException('MONEI answered payment methods the SDK cannot read: '.$e->getMessage(), self::UNREADABLE_ANSWER);
        }
        if (!$result instanceof PaymentMethods) {
            throw new \UnexpectedValueException(\sprintf('MONEI answered %s instead of payment methods.', $result::class));
        }
        // The SDK documents metadata as always set; MONEI may leave it out.
        /** @var PaymentMethodsMetadata|null $metadata */
        $metadata = $result->getMetadata();
        /** @var list<mixed> $brands */
        $brands = $metadata?->getCard()?->getBrands() ?? [];

        return array_values(array_map(strtolower(...), array_filter($brands, is_string(...))));
    }

    /** The SDK documents a PaymentStatus object but returns the enum's string value. */
    public static function status(Payment $payment): string
    {
        /** @var string|null $status */
        $status = $payment->getStatus();

        return (string) $status;
    }

    /** MONEI error bodies are `{status, statusCode, message, requestId}`. */
    public static function errorMessage(ApiException $e): string
    {
        $body = $e->getResponseBody();
        $decoded = \is_string($body) ? json_decode($body, true) : null;

        return \is_array($decoded) && \is_string($decoded['message'] ?? null) ? $decoded['message'] : '';
    }

    /** MONEI's message, else what went wrong: the SDK gives code 0 for a connect error or a timeout. */
    public static function reason(ApiException $e): string
    {
        $message = self::errorMessage($e);

        return match (true) {
            '' !== $message => $message,
            0 === $e->getCode() => 'network error',
            default => 'HTTP '.$e->getCode(),
        };
    }

    /**
     * The SDK returns an error model instead of throwing only for a client without the `http_errors` middleware.
     *
     * @param callable(): mixed $call
     *
     * @throws ApiException
     */
    private static function payment(callable $call): Payment
    {
        try {
            $result = $call();
        } catch (\InvalidArgumentException $e) {
            // The SDK throws this, not an ApiException, for a status outside its enum.
            throw new UnreadableAnswerException('MONEI answered a payment the SDK cannot read: '.$e->getMessage(), self::UNREADABLE_ANSWER);
        } catch (ApiException $e) {
            if ($e->getCode() >= 200 && $e->getCode() < 300) {
                throw new UnreadableAnswerException('MONEI answered a payment the SDK cannot decode.', self::UNREADABLE_ANSWER);
            }

            throw $e;
        }
        if (!$result instanceof Payment) {
            throw new UnreadableAnswerException(\sprintf('MONEI answered %s instead of a payment.', get_debug_type($result)), self::UNREADABLE_ANSWER);
        }

        return $result;
    }
}
