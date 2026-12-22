<?php

namespace Tpay\Magento2GraphQl\Model\Resolver\Mutation;

use Exception;
use Magento\Checkout\Model\Session;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Model\Order;
use Tpay\Magento2\Model\ApiFacade\Transaction\TransactionApiFacade;
use Tpay\Magento2\Service\TpayAliasService;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2GraphQl\Model\BlikPaymentResult;
use Tpay\Magento2GraphQl\Model\OrderPaymentLock;
use Tpay\Magento2GraphQl\Model\PaymentAttempts;
use Tpay\Magento2GraphQl\Model\PaymentAuthorization;

class BlikPayment implements ResolverInterface
{
    private TransactionApiFacade $transactionApiFacade;
    private Session $checkoutSession;
    private TpayService $tpayService;
    private TpayAliasService $aliasService;
    private PaymentAuthorization $paymentAuthorization;
    private PaymentAttempts $paymentAttempts;
    private OrderPaymentLock $orderPaymentLock;

    public function __construct(
        TransactionApiFacade $transactionApiFacade,
        Session $checkoutSession,
        TpayService $tpayService,
        TpayAliasService $aliasService,
        PaymentAuthorization $paymentAuthorization,
        PaymentAttempts $paymentAttempts,
        OrderPaymentLock $orderPaymentLock
    ) {
        $this->transactionApiFacade = $transactionApiFacade;
        $this->checkoutSession = $checkoutSession;
        $this->tpayService = $tpayService;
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

        $order = $this->paymentAuthorization->getAuthorizedOrderFromInput($args, $customerId);
        $orderId = (string) $order->getIncrementId();

        $this->paymentAuthorization->assertTransactionBelongsToOrder($order, $transactionId, true);

        $blikCode = $args['blikCode'] ?? null;

        if (!is_string($blikCode) || 1 !== preg_match('/^\d{6}$/D', $blikCode)) {
            throw new GraphQlInputException(__('Invalid BLIK code, expected 6 digits.'));
        }

        $alias = null;

        if (true === ($args['registerAlias'] ?? false) && true === $this->transactionApiFacade->isOpenApiUse()) {
            if (null === $customerId || $customerId !== $this->paymentAuthorization->getOrderCustomerId($order)) {
                throw new GraphQlAuthorizationException(__('The current customer isn\'t authorized. Try again with authorization token'));
            }

            $alias = $this->getAliasToRegister($customerId);
        }

        return $this->orderPaymentLock->run($orderId, function (Order $freshOrder) use ($order, $orderId, $transactionId, $blikCode, $alias): array {
            return $this->payUnderOrderLock($freshOrder, $order, $orderId, (string) $transactionId, $blikCode, $alias);
        });
    }

    private function payUnderOrderLock(Order $freshOrder, OrderInterface $order, string $orderId, string $transactionId, string $blikCode, ?string $alias): array
    {
        $this->paymentAuthorization->assertTransactionBelongsToOrder($freshOrder, $transactionId, true);

        $this->paymentAttempts->register($order);

        try {
            $transaction = $this->transactionApiFacade->blik($transactionId, $blikCode, $alias);
        } catch (Exception $e) {
            return $this->payOutput($transactionId, false);
        }

        if (true === $this->transactionApiFacade->isOpenApiUse()) {
            return $this->payOutput($transactionId, BlikPaymentResult::isAcceptedOpenApi($transaction));
        }
        $this->checkoutSession->unsQuoteId();

        if (!BlikPaymentResult::isAcceptedOriginApi($transaction)) {
            $this->tpayService->addCommentToHistory(
                $orderId,
                'User has typed wrong blik code and has been redirected to transaction panel in order to finish payment'
            );

            return $this->payOutput($transactionId, false);
        }

        return $this->payOutput($transactionId, true);
    }

    private function payOutput(string $transactionId, bool $accepted): array
    {
        return [
            'transaction' => $transactionId,
            'result' => $accepted ? 'success' : 'error',
            'redirectUrl' => $accepted ? 'success' : 'error',
        ];
    }

    private function getAliasToRegister(int $customerId): string
    {
        $storedAlias = $this->aliasService->getCustomerAlias($customerId);

        if (is_string($storedAlias) && '' !== $storedAlias) {
            return $storedAlias;
        }

        return sprintf('%s-%d', bin2hex(random_bytes(5)), $customerId);
    }
}
