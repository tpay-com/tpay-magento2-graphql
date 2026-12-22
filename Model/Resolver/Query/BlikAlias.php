<?php

namespace Tpay\Magento2GraphQl\Model\Resolver\Query;

use Magento\CustomerGraphQl\Model\Customer\GetCustomer;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Framework\Model\AbstractModel;
use Tpay\Magento2\Api\AliasRepositoryInterface;
use Tpay\Magento2\Service\TpayAliasService;
use Tpay\Magento2GraphQl\Model\PaymentAuthorization;

class BlikAlias implements ResolverInterface
{
    protected AliasRepositoryInterface $aliasRepository;
    protected GetCustomer $getCustomer;
    private TpayAliasService $aliasService;
    private PaymentAuthorization $paymentAuthorization;

    public function __construct(
        AliasRepositoryInterface $aliasRepository,
        GetCustomer $getCustomer,
        TpayAliasService $aliasService,
        PaymentAuthorization $paymentAuthorization
    ) {
        $this->aliasRepository = $aliasRepository;
        $this->getCustomer = $getCustomer;
        $this->aliasService = $aliasService;
        $this->paymentAuthorization = $paymentAuthorization;
    }

    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null)
    {
        if (false === $context->getExtensionAttributes()->getIsCustomer()) {
            throw new GraphQlAuthorizationException(__('The current customer isn\'t authorized. Try again with authorization token'));
        }

        $customer = $this->getCustomer->execute($context);
        $customerId = (int) $customer->getId();
        $storeId = $this->paymentAuthorization->resolveCurrentStoreId($context);

        // the same alias that tpayBlikAliasPayment pays with in this store (aliases belong to the Tpay merchant)
        $alias = $this->aliasService->getCustomerAliasEntity($customerId, $storeId);
        if (!$alias instanceof AbstractModel || !$alias->getId() || '' === (string) $alias->getData('alias')) {
            return [];
        }

        $createdAt = $alias->getData('created_at');

        return [[
            'id' => (int) $alias->getId(),
            'createdAt' => is_scalar($createdAt) && '' !== (string) $createdAt ? (string) $createdAt : null,
        ]];
    }
}
