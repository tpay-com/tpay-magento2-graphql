<?php

namespace Tpay\Magento2GraphQl\Test\Unit\Fixtures;

use Magento\GraphQl\Model\Query\ContextExtensionInterface;
use Magento\GraphQl\Model\Query\ContextInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use PHPUnit\Framework\MockObject\MockObject;

trait OrderFixtureTrait
{
    /** @return MockObject&Payment */
    private function createPayment(array &$info, string $method = 'Tpay_Magento2', int $entityId = 50): Payment
    {
        $payment = $this->getMockBuilder(Payment::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAdditionalInformation', 'setAdditionalInformation', 'getEntityId', 'getMethod', 'getData', 'setData'])
            ->getMock();
        $payment->method('getAdditionalInformation')->willReturnCallback(static function ($key = null) use (&$info) {
            return null === $key ? $info : ($info[$key] ?? null);
        });
        $payment->method('setAdditionalInformation')->willReturnCallback(static function ($key, $value = null) use (&$info, $payment) {
            if (is_array($key) && null === $value) {
                $info = $key;
            } else {
                $info[$key] = $value;
            }

            return $payment;
        });
        $payment->method('getEntityId')->willReturn($entityId);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('getData')->willReturnCallback(static function ($key = '') use (&$info) {
            $data = ['additional_information' => $info];

            return '' === $key ? $data : ($data[$key] ?? null);
        });
        $payment->method('setData')->willReturnCallback(static function ($data) use (&$info, $payment) {
            $info = $data['additional_information'];

            return $payment;
        });

        return $payment;
    }

    /** @return MockObject&Order */
    private function createOrder(?Payment $payment, array $data = []): Order
    {
        $data += [
            'entity_id' => 100,
            'increment_id' => '000000100',
            'quote_id' => 10,
            'customer_id' => null,
            'store_id' => 1,
            'state' => Order::STATE_NEW,
            'total_paid' => 0.0,
            'base_currency_code' => 'PLN',
            'order_currency_code' => 'PLN',
            'can_invoice' => true,
        ];

        $order = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getEntityId', 'getIncrementId', 'getQuoteId', 'getCustomerId', 'getStoreId', 'getState', 'getTotalPaid',
                'hasInvoices', 'getPayment', 'getBaseCurrencyCode', 'getOrderCurrencyCode', 'canInvoice',
            ])
            ->getMock();
        $order->method('getEntityId')->willReturn($data['entity_id']);
        $order->method('getIncrementId')->willReturn($data['increment_id']);
        $order->method('getQuoteId')->willReturn($data['quote_id']);
        $order->method('getCustomerId')->willReturn($data['customer_id']);
        $order->method('getStoreId')->willReturn($data['store_id']);
        $order->method('getState')->willReturn($data['state']);
        $order->method('getTotalPaid')->willReturn($data['total_paid']);
        $order->method('hasInvoices')->willReturn(false);
        $order->method('getPayment')->willReturn($payment);
        $order->method('getBaseCurrencyCode')->willReturn($data['base_currency_code']);
        $order->method('getOrderCurrencyCode')->willReturn($data['order_currency_code']);
        $order->method('canInvoice')->willReturn($data['can_invoice']);

        return $order;
    }

    /** @return ContextInterface&MockObject */
    private function createContext(?int $customerId): ContextInterface
    {
        $extension = $this->createMock(ContextExtensionInterface::class);
        $extension->method('getIsCustomer')->willReturn(null !== $customerId);

        $context = $this->createMock(ContextInterface::class);
        $context->method('getExtensionAttributes')->willReturn($extension);
        $context->method('getUserId')->willReturn($customerId ?? 0);

        return $context;
    }
}
