<?php

namespace Tpay\Magento2GraphQl\Test\Unit\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Sales\Model\Order;
use PHPUnit\Framework\TestCase;
use Tpay\Magento2\Notification\Validator\PaymentMethod;
use Tpay\Magento2\Service\TpayService;
use Tpay\Magento2\Validator\OrderPaymentState;
use Tpay\Magento2GraphQl\Model\OrderPaymentLock;
use Tpay\Magento2GraphQl\Test\Unit\Fixtures\OrderFixtureTrait;

class OrderPaymentLockTest extends TestCase
{
    use OrderFixtureTrait;

    /** @var list<string> */
    private array $calls = [];

    private bool $lockAcquired = true;

    public function testCallbackGetsTheFreshOrderUnderTheLock(): void
    {
        $info = [];
        $fresh = $this->createOrder($this->createPayment($info));

        $result = $this->createLock($fresh)->run('000000100', function (Order $order) use ($fresh) {
            $this->calls[] = 'callback';
            self::assertSame($fresh, $order);

            return 'paid';
        });

        self::assertSame('paid', $result);
        self::assertSame(['lock 000000100', 'callback', 'unlock'], $this->calls);
    }

    /** @dataProvider provideOrdersNotPayable */
    public function testOrderPaidOrCancelledMeanwhileIsNotPaid(?array $orderData, string $message, string $method = 'Tpay_Magento2'): void
    {
        $info = [];
        $fresh = null === $orderData ? null : $this->createOrder($this->createPayment($info, $method), $orderData);

        try {
            $this->createLock($fresh)->run('000000100', function () {
                $this->calls[] = 'callback';
            });
            self::fail('Paid');
        } catch (GraphQlInputException $e) {
            self::assertSame($message, $e->getMessage());
            self::assertSame(['lock 000000100', 'unlock'], $this->calls);
        }
    }

    public static function provideOrdersNotPayable(): iterable
    {
        yield 'paid by a notification' => [['state' => Order::STATE_PROCESSING, 'total_paid' => 60.0, 'can_invoice' => false], 'This order has already been paid.'];
        yield 'paid, state not changed yet' => [['state' => Order::STATE_PENDING_PAYMENT, 'total_paid' => 60.0], 'This order has already been paid.'];
        yield 'cancelled' => [['state' => Order::STATE_CANCELED, 'can_invoice' => false], 'This order cannot be paid.'];
        yield 'on hold' => [['state' => Order::STATE_HOLDED, 'can_invoice' => false], 'This order cannot be paid.'];
        yield 'not a Tpay order any more' => [[], 'This order cannot be paid.', 'checkmo'];
        yield 'deleted' => [null, 'This order cannot be paid.'];
    }

    public function testBusyOrder(): void
    {
        $this->lockAcquired = false;

        $this->expectException(GraphQlInputException::class);
        $this->expectExceptionMessage('A payment for this order is being processed, please try again later.');

        $this->createLock(null)->run('000000100', function () {
            self::fail('Run without the lock');
        });
    }

    public function testErrorsUnderTheLockAreNotReplaced(): void
    {
        $info = [];
        $fresh = $this->createOrder($this->createPayment($info));

        $this->expectException(GraphQlAuthorizationException::class);
        $this->expectExceptionMessage('The limit of payment attempts for this order has been reached.');

        $this->createLock($fresh)->run('000000100', function () {
            throw new GraphQlAuthorizationException(__('The limit of payment attempts for this order has been reached.'));
        });
    }

    public function testSavePaymentSavesTheFreshPaymentAndUpdatesTheRequestPayments(): void
    {
        $freshInfo = ['transaction_id' => 'ta_fresh', 'card_id' => 7];
        $serviceInfo = ['card_id' => false];
        $requestInfo = ['card_id' => false];
        $freshPayment = $this->createPayment($freshInfo);
        $fresh = $this->createOrder($freshPayment);
        $servicePayment = $this->createPayment($serviceInfo);
        $request = $this->createOrder($this->createPayment($requestInfo));
        $saved = [];

        $service = $this->createService($fresh, $servicePayment, $saved);
        (new OrderPaymentLock($service, new OrderPaymentState(new PaymentMethod())))->savePayment($fresh, $request);

        self::assertSame([$freshPayment], $saved);
        self::assertSame($freshInfo, $serviceInfo);
        self::assertSame($freshInfo, $requestInfo);
    }

    private function createLock(?Order $fresh): OrderPaymentLock
    {
        $saved = [];

        return new OrderPaymentLock($this->createService($fresh, null, $saved), new OrderPaymentState(new PaymentMethod()));
    }

    private function createService(?Order $fresh, $requestPayment, array &$saved): TpayService
    {
        $service = $this->createMock(TpayService::class);
        $service->method('withOrderLock')->willReturnCallback(function (string $orderId, callable $callback) use ($fresh) {
            $this->calls[] = 'lock '.$orderId;

            if (!$this->lockAcquired) {
                throw new LocalizedException(__('Order %1 is being processed, please try again later.', 100));
            }

            try {
                return $callback($fresh);
            } finally {
                $this->calls[] = 'unlock';
            }
        });
        if (null !== $requestPayment) {
            $service->method('getPayment')->willReturn($requestPayment);
        }
        $service->method('saveOrderPayment')->willReturnCallback(function ($payment) use (&$saved) {
            $saved[] = $payment;

            return $payment;
        });

        return $service;
    }
}
