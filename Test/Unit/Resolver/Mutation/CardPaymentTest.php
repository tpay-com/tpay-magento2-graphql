<?php

namespace Tpay\Magento2GraphQl\Test\Unit\Resolver\Mutation;

use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\TestCase;
use Tpay\Magento2\Model\ApiFacade\CardTransaction\CardApiFacade;
use Tpay\Magento2\Notification\Validator\PaymentMethod;
use Tpay\Magento2\Service\CardDataStore;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Validator\OrderPaymentState;
use Tpay\Magento2GraphQl\Model\OrderPaymentLock;
use Tpay\Magento2GraphQl\Model\PaymentAttempts;
use Tpay\Magento2GraphQl\Model\PaymentAuthorization;
use Tpay\Magento2GraphQl\Model\Resolver\Mutation\CardPayment;
use Tpay\Magento2GraphQl\Model\Resolver\Mutation\StoredCardPayment;
use Tpay\Magento2GraphQl\Test\Unit\Fixtures\OrderFixtureTrait;

class CardPaymentTest extends TestCase
{
    use OrderFixtureTrait;

    private const CARD_DATA = 'UlNBKFBBTnxFWFB8Q1ZDfG9yaWdpbik=';

    /** @var list<string> */
    private array $calls = [];

    private array $info = ['accept_tos' => true];

    public function testNonPlnOrderIsNotChargedThroughOpenApi(): void
    {
        $order = $this->createOrder($this->createPayment($this->info), ['base_currency_code' => 'EUR', 'order_currency_code' => 'EUR']);

        $this->expectException(GraphQlInputException::class);

        try {
            $this->resolveCard($order, true);
        } finally {
            self::assertSame([], $this->calls);
        }
    }

    public function testNonPlnOrderIsPaidThroughOriginApi(): void
    {
        $order = $this->createOrder($this->createPayment($this->info), ['base_currency_code' => 'EUR', 'order_currency_code' => 'EUR']);

        self::assertSame(['transaction' => null, 'result' => 'success', 'redirectUrl' => 'magento2basic/tpay/success'], $this->resolveCard($order, false));
    }

    public function testStoredCardNonPlnOrderIsNotChargedThroughOpenApi(): void
    {
        $order = $this->createOrder($this->createPayment($this->info), ['customer_id' => 5, 'base_currency_code' => 'EUR']);

        $this->expectException(GraphQlInputException::class);

        try {
            $this->resolveStoredCard($order);
        } finally {
            self::assertSame([], $this->calls);
        }
    }

    public function testInvalidCardDataDoesNotUseAnAttempt(): void
    {
        foreach (['', 'not base64!', '===='] as $cardData) {
            try {
                $this->resolveCard($this->createOrder($this->createPayment($this->info)), true, $cardData);
                self::fail('Card data accepted: '.$cardData);
            } catch (GraphQlInputException $e) {
                self::assertSame([], $this->calls);
            }
        }
    }

    public function testTermsMustBeAccepted(): void
    {
        $this->info = ['accept_tos' => false];

        $this->expectException(GraphQlInputException::class);

        $this->resolveCard($this->createOrder($this->createPayment($this->info)), true);
    }

    public function testAttemptIsCountedRightBeforeTheTpayCall(): void
    {
        self::assertSame(['transaction' => null, 'result' => 'success', 'redirectUrl' => 'magento2basic/tpay/success'], $this->resolveCard($this->createOrder($this->createPayment($this->info)), true));
        self::assertSame(['lock', 'getReusableTransactionId', 'saveOrderPayment', 'register', 'makeCardTransaction', 'unlock'], $this->calls);
    }

    public function testStoredCardAttemptIsCountedRightBeforeTheTpayCall(): void
    {
        self::assertSame(['transaction' => null, 'result' => 'success', 'redirectUrl' => 'magento2basic/tpay/success'], $this->resolveStoredCard($this->createOrder($this->createPayment($this->info), ['customer_id' => 5])));
        self::assertSame(['lock', 'getReusableTransactionId', 'saveOrderPayment', 'register', 'makeCardTransaction', 'unlock'], $this->calls);
    }

    public function testCardDataIsWrittenOnThePaymentReadUnderTheLock(): void
    {
        $stale = ['accept_tos' => true];
        $fresh = ['accept_tos' => true, 'transaction_id' => 'ta_fresh', 'card_id' => 14, 'short_code' => '****1111', 'card_vendor' => 'visa'];
        $staleOrder = $this->createOrder($this->createPayment($stale));
        $freshPayment = $this->createPayment($fresh);
        $freshOrder = $this->createOrder($freshPayment);
        $saved = [];
        $paidWith = null;

        $service = $this->createMock(TpayService::class);
        $service->method('getPayment')->willReturn($staleOrder->getPayment());
        $service->method('withOrderLock')->willReturnCallback(fn (string $orderId, callable $callback) => $callback($freshOrder));
        $service->method('saveOrderPayment')->willReturnCallback(function ($payment) use (&$saved) {
            $saved[] = $payment;

            return $payment;
        });

        $api = $this->createMock(CardApiFacade::class);
        $api->method('isOpenApiUse')->willReturn(true);
        $api->expects(self::never())->method('makeCardTransaction');
        $api->method('payTransaction')->willReturnCallback(function (string $orderId, array $info, ?string $transactionId) use (&$paidWith) {
            $paidWith = $transactionId;

            return 'magento2basic/tpay/success';
        });

        $attempts = $this->createMock(PaymentAttempts::class);
        $attempts->method('getReusableTransactionId')->willReturnCallback(fn ($order) => $order->getPayment()->getAdditionalInformation('transaction_id'));

        $resolver = new CardPayment(
            $api,
            $service,
            $this->createAuthorization($staleOrder, null),
            $attempts,
            $this->createMock(CardDataStore::class),
            new OrderPaymentLock($service, new OrderPaymentState(new PaymentMethod()))
        );
        $resolver->resolve(
            $this->createMock(Field::class),
            null,
            $this->createMock(ResolveInfo::class),
            null,
            ['input' => ['cart_id' => 'masked', 'cardData' => self::CARD_DATA, 'storeCard' => false]]
        );

        self::assertSame('ta_fresh', $paidWith);
        self::assertSame([$freshPayment], $saved);
        self::assertSame(['accept_tos' => true, 'transaction_id' => 'ta_fresh', 'card_save' => false], $fresh);
        self::assertSame($fresh, $stale, 'request payment not brought up to date');
    }

    private function resolveCard(Order $order, bool $openApi, string $cardData = self::CARD_DATA)
    {
        $service = $this->createTpayService($order);
        $resolver = new CardPayment(
            $this->createCardApi($openApi),
            $service,
            $this->createAuthorization($order, null),
            $this->createAttempts(),
            $this->createMock(CardDataStore::class),
            new OrderPaymentLock($service, new OrderPaymentState(new PaymentMethod()))
        );

        return $resolver->resolve(
            $this->createMock(Field::class),
            null,
            $this->createMock(ResolveInfo::class),
            null,
            ['input' => ['cart_id' => 'masked', 'cardData' => $cardData, 'storeCard' => false]]
        );
    }

    private function resolveStoredCard(Order $order)
    {
        $service = $this->createTpayService($order);
        $resolver = new StoredCardPayment(
            $this->createCardApi(true),
            $service,
            $this->createAuthorization($order, 5),
            $this->createAttempts(),
            new OrderPaymentLock($service, new OrderPaymentState(new PaymentMethod()))
        );

        return $resolver->resolve(
            $this->createMock(Field::class),
            null,
            $this->createMock(ResolveInfo::class),
            null,
            ['input' => ['incrementId' => '000000100', 'tokenId' => '7']]
        );
    }

    private function createCardApi(bool $openApi): CardApiFacade
    {
        $api = $this->createMock(CardApiFacade::class);
        $api->method('isOpenApiUse')->willReturn($openApi);
        $api->method('makeCardTransaction')->willReturnCallback(function () {
            $this->calls[] = 'makeCardTransaction';

            return 'magento2basic/tpay/success';
        });

        return $api;
    }

    private function createTpayService(Order $order): TpayService
    {
        $service = $this->createMock(TpayService::class);
        $service->method('getPayment')->willReturn($order->getPayment());
        $service->method('withOrderLock')->willReturnCallback(function (string $orderId, callable $callback) use ($order) {
            $this->calls[] = 'lock';

            try {
                return $callback($order);
            } finally {
                $this->calls[] = 'unlock';
            }
        });
        $service->method('saveOrderPayment')->willReturnCallback(function ($payment) {
            $this->calls[] = 'saveOrderPayment';

            return $payment;
        });

        return $service;
    }

    private function createAuthorization(Order $order, ?int $customerId): PaymentAuthorization
    {
        $authorization = $this->getMockBuilder(PaymentAuthorization::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCustomerId', 'getAuthorizedOrderFromInput', 'getOwnedToken'])
            ->getMock();
        $authorization->method('getCustomerId')->willReturn($customerId);
        $authorization->method('getAuthorizedOrderFromInput')->willReturn($order);
        $authorization->method('getOwnedToken')->willReturn(['tokenId' => 7, 'token' => 'cli_auth']);

        return $authorization;
    }

    private function createAttempts(): PaymentAttempts
    {
        $attempts = $this->createMock(PaymentAttempts::class);
        $attempts->method('register')->willReturnCallback(function () {
            $this->calls[] = 'register';
        });
        $attempts->method('getReusableTransactionId')->willReturnCallback(function () {
            $this->calls[] = 'getReusableTransactionId';
        });

        return $attempts;
    }
}
