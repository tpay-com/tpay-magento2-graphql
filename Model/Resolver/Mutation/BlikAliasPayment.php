<?php

namespace Tpay\Magento2GraphQl\Model\Resolver\Mutation;

use Exception;
use Magento\Checkout\Model\Session;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;
use Tpay\Magento2\Model\ApiFacade\Transaction\TransactionApiFacade;
use Tpay\Magento2\Service\TpayAliasService;
use Tpay\Magento2GraphQl\Model\BlikPaymentResult;
use Tpay\Magento2GraphQl\Model\OrderPaymentLock;
use Tpay\Magento2GraphQl\Model\PaymentAttempts;
use Tpay\Magento2GraphQl\Model\PaymentAuthorization;

class BlikAliasPayment implements ResolverInterface
{
    private TransactionApiFacade $transactionApiFacade;
    private Session $checkoutSession;
    private TpayAliasService $aliasService;
    private PaymentAuthorization $paymentAuthorization;
    private PaymentAttempts $paymentAttempts;
    private OrderPaymentLock $orderPaymentLock;

    public function __construct(
        TransactionApiFacade $transactionApiFacade,
        Session $checkoutSession,
        TpayAliasService $aliasService,
        PaymentAuthorization $paymentAuthorization,
        PaymentAttempts $paymentAttempts,
        OrderPaymentLock $orderPaymentLock
    ) {
        $this->transactionApiFacade = $transactionApiFacade;
        $this->checkoutSession = $checkoutSession;
        $this->aliasService = $aliasService;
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

        if ($customerId !== $this->paymentAuthorization->getOrderCustomerId($order)) {
            throw new GraphQlAuthorizationException(__('The current customer isn\'t authorized to pay for this order.'));
        }

        $this->paymentAuthorization->assertTransactionBelongsToOrder($order, $transactionId, true);

        $alias = $this->aliasService->getCustomerAlias($customerId);

        if (!is_string($alias) || '' === $alias) {
            return $this->payOutput((string) $transactionId, false);
        }

        return $this->orderPaymentLock->run((string) $order->getIncrementId(), function (Order $freshOrder) use ($order, $transactionId, $alias): array {
            return $this->payUnderOrderLock($freshOrder, $order, (string) $transactionId, $alias);
        });
    }

    private function payUnderOrderLock(Order $freshOrder, OrderInterface $order, string $transactionId, string $alias): array
    {
        $this->paymentAuthorization->assertTransactionBelongsToOrder($freshOrder, $transactionId, true);

        $this->paymentAttempts->register($order);

        try {
            $transaction = $this->transactionApiFacade->blikAlias($transactionId, ['type' => 'UID', 'value' => $alias, 'label' => 'tpay-magento2']);
        } catch (Exception $e) {
            return $this->payOutput($transactionId, false);
        }

        if (true === $this->transactionApiFacade->isOpenApiUse()) {
            return $this->payOutput($transactionId, BlikPaymentResult::isAcceptedOpenApi($transaction));
        }

        $this->checkoutSession->unsQuoteId();

        return $this->payOutput($transactionId, BlikPaymentResult::isAcceptedOriginApi($transaction));
    }

    private function payOutput(string $transactionId, bool $accepted): array
    {
        return [
            'transaction' => $transactionId,
            'result' => $accepted ? 'success' : 'error',
            'redirectUrl' => $accepted ? 'success' : 'error',
        ];
    }
}
