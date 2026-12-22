<?php

namespace Magento\GraphQl\Model\Query;

if (!interface_exists(ContextExtensionInterface::class)) {
    interface ContextExtensionInterface extends \Magento\Framework\Api\ExtensionAttributesInterface
    {
        /** @return null|bool */
        public function getIsCustomer();

        /** @return null|\Magento\Store\Api\Data\StoreInterface */
        public function getStore();
    }
}
