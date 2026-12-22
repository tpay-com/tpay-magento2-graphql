<?php

namespace Tpay\Magento2GraphQl\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

class HttpsUrl extends Value
{
    /** @throws LocalizedException */
    public function beforeSave()
    {
        $rawValue = $this->getValue();

        if (null === $rawValue || '' === trim((string) $rawValue)) {
            $this->setValue('');

            return parent::beforeSave();
        }

        $url = trim((string) $rawValue);

        if (
            1 === preg_match('/[\x00-\x1F\x7F]/', $url)
            || false === filter_var($url, FILTER_VALIDATE_URL)
            || 'https' !== strtolower((string) parse_url($url, PHP_URL_SCHEME))
            || '' === (string) parse_url($url, PHP_URL_HOST)
            || null !== parse_url($url, PHP_URL_USER)
            || null !== parse_url($url, PHP_URL_PASS)
        ) {
            $fieldConfig = $this->getFieldConfig();
            $label = is_array($fieldConfig) && !empty($fieldConfig['label'])
                ? (string) $fieldConfig['label']
                : 'GraphQL URL';

            throw new LocalizedException(__('Invalid URL in "%1". Only valid https:// URLs are allowed.', $label));
        }

        $this->setValue($url);

        return parent::beforeSave();
    }
}
