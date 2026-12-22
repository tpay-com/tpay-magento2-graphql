<?php

namespace Tpay\Magento2GraphQl\Model\Resolver\Mutation;

use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Sales\Model\Order;
use Throwable;
use Tpay\Magento2\Api\TpayInterface;
use Tpay\Magento2\Model\ApiFacade\CardTransaction\CardApiFacade;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2GraphQl\Model\OrderPaymentLock;
use Tpay\Magento2GraphQl\Model\PaymentAttempts;
use Tpay\Magento2GraphQl\Model\PaymentAuthorization;

class StoredCardPayment implements ResolverInterface
{
    private CardApiFacade $cardApiFacade;
    private TpayService $tpayService;
    private PaymentAuthorization $paymentAuthorization;
    private PaymentAttempts $paymentAttempts;
    private OrderPaymentLock $orderPaymentLock;

    public function __construct(
        CardApiFacade $cardApiFacade,
        TpayService $tpayService,
        PaymentAuthorization $paymentAuthorization,
        PaymentAttempts $paymentAttempts,
        OrderPaymentLock $orderPaymentLock
    ) {
        $this->cardApiFacade = $cardApiFacade;
        $this->tpayService = $tpayService;
        $this->paymentAuthorization = $paymentAuthorization;
        $this->paymentAttempts = $paymentAttempts;
        $this->orderPaymentLock = $orderPaymentLock;
    }

    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null)
    {
        $args = $args['input'] ?? [];
        $transactionId = $this->paymentAuthorization->stringOrNull($args['transactionId'] ?? null);
        $customerId = $this->paymentAuthorization->getCustomerId($context);

        if (null === $customerId) {
            throw new GraphQlAuthorizationException(__('The current customer isn\'t authorized. Try again with authorization token'));
        }

        $order = $this->paymentAuthorization->getAuthorizedOrderFromInput($args, $customerId);
        $orderId = (string) $order->getIncrementId();

        if ($customerId !== $this->paymentAuthorization->getOrderCustomerId($order)) {
            throw new GraphQlAuthorizationException(__('The current customer isn\'t authorized to pay for this order.'));
        }

        $this->paymentAuthorization->assertTransactionBelongsToOrder($order, $transactionId);
        $this->paymentAuthorization->assertTermsAccepted($order);

        if ($this->cardApiFacade->isOpenApiUse()) {
            $this->paymentAuthorization->assertPlnOrder($order);
        }

        $token = $this->paymentAuthorization->getOwnedToken($customerId, (string) ($args['tokenId'] ?? ''), $this->cardApiFacade->isOpenApiUse());

        if (null === $token) {
            return ['transaction' => $transactionId, 'result' => 'error', 'redirectUrl' => 'error'];
        }

        return $this->orderPaymentLock->run($orderId, function (Order $freshOrder) use ($order, $orderId, $transactionId, $token): array {
            $this->paymentAuthorization->assertTransactionBelongsToOrder($freshOrder, $transactionId);

            if (null === $transactionId && $this->cardApiFacade->isOpenApiUse()) {
                $transactionId = $this->paymentAttempts->getReusableTransactionId($freshOrder);
            }

            $freshOrder->getPayment()->setAdditionalInformation(TpayInterface::CARD_ID, (int) $token['tokenId']);
            $this->orderPaymentLock->savePayment($freshOrder, $order);

            $this->paymentAttempts->register($order);

            if ($transactionId) {
                $paymentData = $this->tpayService->getPayment($orderId)->getData();

                return $this->buildPayOutput($orderId, $transactionId, $this->cardApiFacade->payTransaction($orderId, $paymentData['additional_information'], $transactionId, $token));
            }

            return $this->buildPayOutput($orderId, null, $this->cardApiFacade->makeCardTransaction($orderId, $token));
        });
    }

    private function buildPayOutput(string $orderId, ?string $transactionId, string $redirectUrl): array
    {
        if (null === $transactionId || '' === $transactionId) {
            $transactionId = $this->getStoredTransactionId($orderId);
        }

        return [
            'transaction' => $transactionId,
            'result' => $this->resolveCardOutcome($redirectUrl),
            'redirectUrl' => $redirectUrl,
        ];
    }

    private function getStoredTransactionId(string $orderId): ?string
    {
        try {
            $payment = $this->tpayService->getPayment($orderId);
        } catch (Throwable $e) {
            return null;
        }

        $info = (array) $payment->getAdditionalInformation();
        $storedTx = $info['transaction_id'] ?? $info['transaction_title'] ?? null;

        if (!is_string($storedTx) || '' === $storedTx) {
            $storedTx = $payment->getLastTransId();
        }

        return is_string($storedTx) && '' !== $storedTx ? $storedTx : null;
    }

    private function resolveCardOutcome(string $redirectUrl): string
    {
        if ('magento2basic/tpay/success' === $redirectUrl || 'success' === $redirectUrl) {
            return 'success';
        }

        if ('' === $redirectUrl || 'magento2basic/tpay/error' === $redirectUrl || 'error' === $redirectUrl) {
            return 'error';
        }

        return 'redirect';
    }
}
