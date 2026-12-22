<?php

namespace Tpay\Magento2GraphQl\Model\Resolver\Query;

use Magento\CustomerGraphQl\Model\Customer\GetCustomer;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Tpay\Magento2\Model\ApiFacade\CardTransaction\CardApiFacade;
use Tpay\Magento2\Service\TpayTokensService;

class StoredTokens implements ResolverInterface
{
    private TpayTokensService $tokensService;
    private GetCustomer $getCustomer;
    private CardApiFacade $cardApiFacade;

    public function __construct(TpayTokensService $tokensService, GetCustomer $getCustomer, CardApiFacade $transactionApiFacade)
    {
        $this->tokensService = $tokensService;
        $this->getCustomer = $getCustomer;
        $this->cardApiFacade = $transactionApiFacade;
    }

    public function resolve(Field $field, $context, ResolveInfo $info, ?array $value = null, ?array $args = null)
    {
        if (false === $context->getExtensionAttributes()->getIsCustomer()) {
            throw new GraphQlAuthorizationException(__('The current customer isn\'t authorized. Try again with authorization token'));
        }
        $customer = $this->getCustomer->execute($context);
        $tokens = $this->tokensService->getCustomerTokens((string) $customer->getId(), $this->cardApiFacade->isOpenApiUse());

        $tokens = array_filter($tokens, static function (array $token): bool {
            return is_string($token['token'] ?? null) && '' !== $token['token'];
        });

        return array_values(array_map(static function (array $token): array {
            return [
                'tokenId' => (int) $token['tokenId'],
                'cardShortCode' => (string) ($token['cardShortCode'] ?? ''),
                'vendor' => (string) ($token['vendor'] ?? ''),
            ];
        }, $tokens));
    }
}
