<?php

namespace Tpay\Magento2GraphQl\Test\Unit\Resolver\Mutation;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\TestCase;
use Tpay\Magento2\Model\ApiFacade\CardTransaction\CardApiFacade;
use Tpay\Magento2\Notification\Validator\PaymentMethod;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Validator\OrderPaymentState;
use Tpay\Magento2GraphQl\Model\OrderPaymentLock;
use Tpay\Magento2GraphQl\Model\PaymentAttempts;
use Tpay\Magento2GraphQl\Model\PaymentAuthorization;
use Tpay\Magento2GraphQl\Model\Resolver\Mutation\StoredCardPayment;
use Tpay\Magento2GraphQl\Test\Unit\Fixtures\OrderFixtureTrait;

class StoredCardPaymentTest extends TestCase
{
    use OrderFixtureTrait;

    /** @var list<string> */
    private array $calls = [];

    private array $staleInfo = ['accept_tos' => true, 'card_id' => false];
    private array $freshInfo = ['accept_tos' => true, 'card_id' => false];
    private bool $lockAcquired = true;

    /** @var null|array{transactionId: ?string, additionalInformation: array, requestPayment: array} */
    private ?array $paidWith = null;

    /** @var list<Payment> */
    private array $savedPayments = [];

    /** @var list<Order> orders passed to getReusableTransactionId() */
    private array $reuseCheckedOn = [];

    private Payment $freshPayment;

    public function testTransactionStoredMeanwhileIsChargedNotReplaced(): void
    {
        $this->freshInfo['transaction_id'] = 'ta_fresh';

        self::assertSame(['transaction' => 'ta_fresh', 'result' => 'success', 'redirectUrl' => 'magento2basic/tpay/success'], $this->resolve());

        self::assertSame(['lock', 'getReusableTransactionId', 'saveOrderPayment', 'register', 'payTransaction', 'unlock'], $this->calls);
        self::assertCount(1, $this->reuseCheckedOn);
        self::assertSame('ta_fresh', $this->reuseCheckedOn[0]->getPayment()->getAdditionalInformation('transaction_id'), 'reuse checked on the stale order');
        self::assertSame('ta_fresh', $this->paidWith['transactionId']);
        self::assertSame('ta_fresh', $this->paidWith['additionalInformation']['transaction_id']);
    }

    public function testCardIdIsSavedOnTheFreshPaymentAndTheRequestPaymentIsBroughtUpToDate(): void
    {
        $this->freshInfo['transaction_id'] = 'ta_fresh';
        $this->freshInfo['tpay_graphql_payment_attempts'] = '1';

        $this->resolve();

        self::assertSame([$this->freshPayment], $this->savedPayments, 'the stale payment instance was saved');
        self::assertSame(7, $this->freshInfo['card_id']);
        self::assertSame('ta_fresh', $this->freshInfo['transaction_id']);
        self::assertSame($this->freshInfo, $this->paidWith['requestPayment']);
        self::assertSame($this->freshInfo, $this->staleInfo);
    }

    public function testClientTransactionIdIsComparedWithTheFreshTransactionId(): void
    {
        $this->staleInfo['transaction_id'] = 'ta_old';
        $this->freshInfo['transaction_id'] = 'ta_new';

        try {
            $this->resolve('ta_old');
            self::fail('Transaction replaced meanwhile accepted');
        } catch (GraphQlAuthorizationException $e) {
            self::assertSame(['lock', 'unlock'], $this->calls, 'payment attempted or attempt counted');
            self::assertSame([], $this->savedPayments);
        }
    }

    public function testStoredTransactionIdIsCharged(): void
    {
        $this->staleInfo['transaction_id'] = 'ta_abc';
        $this->freshInfo['transaction_id'] = 'ta_abc';

        $this->resolve('ta_abc');

        self::assertSame(['lock', 'saveOrderPayment', 'register', 'payTransaction', 'unlock'], $this->calls);
        self::assertSame('ta_abc', $this->paidWith['transactionId']);
    }

    public function testNewTransactionOnlyWhenNoneIsStored(): void
    {
        self::assertSame(['transaction' => null, 'result' => 'success', 'redirectUrl' => 'magento2basic/tpay/success'], $this->resolve());

        self::assertSame(['lock', 'getReusableTransactionId', 'saveOrderPayment', 'register', 'makeCardTransaction', 'unlock'], $this->calls);
    }

    /** @dataProvider provideOrdersPaidMeanwhile */
    public function testOrderPaidMeanwhileIsNotCharged(array $freshOrderData, string $message): void
    {
        try {
            $this->resolve(null, $freshOrderData);
            self::fail('Order charged again');
        } catch (GraphQlInputException $e) {
            self::assertSame($message, $e->getMessage());
            self::assertSame(['lock', 'unlock'], $this->calls);
            self::assertSame([], $this->savedPayments);
        }
    }

    public static function provideOrdersPaidMeanwhile(): iterable
    {
        yield 'paid (payment notification)' => [['state' => Order::STATE_PROCESSING, 'total_paid' => 60.0, 'can_invoice' => false], 'This order has already been paid.'];
        yield 'paid, still pending payment' => [['state' => Order::STATE_PENDING_PAYMENT, 'total_paid' => 60.0], 'This order has already been paid.'];
        yield 'cancelled' => [['state' => Order::STATE_CANCELED, 'can_invoice' => false], 'This order cannot be paid.'];
    }

    public function testBusyOrderIsNotPaid(): void
    {
        $this->lockAcquired = false;

        try {
            $this->resolve();
            self::fail('Paid without the order lock');
        } catch (GraphQlInputException $e) {
            self::assertSame('A payment for this order is being processed, please try again later.', $e->getMessage());
            self::assertSame(['lock'], $this->calls);
        }
    }

    public function testErrorsUnderTheLockAreNotReplaced(): void
    {
        $this->expectException(GraphQlAuthorizationException::class);
        $this->expectExceptionMessage('The limit of payment attempts for this order has been reached.');

        $this->resolve(null, [], true);
    }

    private function resolve(?string $transactionId = null, array $freshOrderData = [], bool $limitReached = false)
    {
        $staleOrder = $this->createOrder($this->createPayment($this->staleInfo), ['customer_id' => 5]);
        $this->freshPayment = $this->createPayment($this->freshInfo);
        $freshOrder = $this->createOrder($this->freshPayment, $freshOrderData + ['customer_id' => 5]);

        $service = $this->createTpayService($staleOrder, $freshOrder);
        $resolver = new StoredCardPayment(
            $this->createCardApi(),
            $service,
            $this->createAuthorization($staleOrder),
            $this->createAttempts($limitReached),
            new OrderPaymentLock($service, new OrderPaymentState(new PaymentMethod()))
        );

        $input = ['incrementId' => '000000100', 'tokenId' => '7'];
        if (null !== $transactionId) {
            $input['transactionId'] = $transactionId;
        }

        return $resolver->resolve($this->createMock(Field::class), null, $this->createMock(ResolveInfo::class), null, ['input' => $input]);
    }

    private function createCardApi(): CardApiFacade
    {
        $api = $this->createMock(CardApiFacade::class);
        $api->method('isOpenApiUse')->willReturn(true);
        $api->method('payTransaction')->willReturnCallback(function (string $orderId, array $additionalInformation, ?string $transactionId) {
            $this->calls[] = 'payTransaction';
            $this->paidWith = ['transactionId' => $transactionId, 'additionalInformation' => $additionalInformation, 'requestPayment' => $this->staleInfo];

            return 'magento2basic/tpay/success';
        });
        $api->method('makeCardTransaction')->willReturnCallback(function () {
            $this->calls[] = 'makeCardTransaction';

            return 'magento2basic/tpay/success';
        });

        return $api;
    }

    private function createTpayService(Order $staleOrder, Order $freshOrder): TpayService
    {
        $service = $this->createMock(TpayService::class);
        $service->method('getPayment')->willReturn($staleOrder->getPayment());
        $service->method('saveOrderPayment')->willReturnCallback(function ($payment) {
            $this->calls[] = 'saveOrderPayment';
            $this->savedPayments[] = $payment;

            return $payment;
        });
        $service->method('withOrderLock')->willReturnCallback(function (string $orderId, callable $callback) use ($freshOrder) {
            $this->calls[] = 'lock';

            if (!$this->lockAcquired) {
                throw new LocalizedException(__('Order %1 is being processed, please try again later.', 100));
            }

            try {
                return $callback($freshOrder);
            } finally {
                $this->calls[] = 'unlock';
            }
        });

        return $service;
    }

    private function createAuthorization(Order $order): PaymentAuthorization
    {
        $authorization = $this->getMockBuilder(PaymentAuthorization::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCustomerId', 'getAuthorizedOrderFromInput', 'getOwnedToken'])
            ->getMock();
        $authorization->method('getCustomerId')->willReturn(5);
        $authorization->method('getAuthorizedOrderFromInput')->willReturn($order);
        $authorization->method('getOwnedToken')->willReturn(['tokenId' => 7, 'token' => 'cli_auth', 'cli_auth' => 'cli_auth']);

        return $authorization;
    }

    private function createAttempts(bool $limitReached): PaymentAttempts
    {
        $attempts = $this->createMock(PaymentAttempts::class);
        $attempts->method('register')->willReturnCallback(function () use ($limitReached) {
            $this->calls[] = 'register';

            if ($limitReached) {
                throw new GraphQlAuthorizationException(__('The limit of payment attempts for this order has been reached.'));
            }
        });
        $attempts->method('getReusableTransactionId')->willReturnCallback(function (Order $order) {
            $this->calls[] = 'getReusableTransactionId';
            $this->reuseCheckedOn[] = $order;

            return $order->getPayment()->getAdditionalInformation('transaction_id');
        });

        return $attempts;
    }
}
