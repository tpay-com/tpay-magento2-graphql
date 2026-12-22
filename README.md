# Tpay Payments Module supporting GraphQL for Magento 2

### [Polish version of README](README_PL.md) · [Upgrade Guide (`1.1.6` → `2.0.0`)](UPGRADE.md)

### Basic information

Official module for fast online payments via Tpay on Magento 2 storefronts supporting GraphQL (Headless / PWA / mobile).
The module extends the base [Tpay Magento 2 module (`tpay/magento2`)](https://github.com/tpay-com/tpay-magento2-basic). To accept Tpay payments via Magento 2 GraphQL, install both modules: `tpay/magento2` and `tpay-com/magento2-graphql`.

### Requirements

- [Tpay Magento 2 base module (`tpay/magento2`) from version `3.0.0` (`^3.0`)](https://github.com/tpay-com/tpay-magento2-basic)
- Composer on the server

### Module installation via Composer

1. Download the module files. In the main Magento folder, run the command:

   ```bash
   composer require tpay-com/magento2-graphql:^2.0
   ```

2. Enable the module and compile dependency injection:

   ```bash
   php bin/magento module:enable Tpay_Magento2GraphQl
   php bin/magento setup:upgrade
   php bin/magento setup:di:compile
   ```

#### Configuration of custom URL addresses

In the module configuration (`Stores > Configuration > Sales > Payment Methods > Tpay > GraphQL Settings`), you can configure custom `https://` URLs used exclusively for transactions created via the `graphql` area (leaving standard Magento web checkout URLs untouched). When a field is left empty, the default URL from the Magento store is used.

![GraphQL Settings configuration](docs/graphql-settings-en.svg)

- **Success URL** — HTTPS URL to redirect the payer after successful payment.
- **Error URL** — HTTPS URL to redirect the payer if the transaction is abandoned or fails.
- **Notification URL** — HTTPS URL to which Tpay sends transaction status notifications after payment.

### Technical assistance

If you have any questions, please contact Tpay Customer Service: https://tpay.com/kontakt

### [Changelog](CHANGELOG.MD) · [Upgrade Guide](UPGRADE.md) · [GraphQL Schema](etc/schema.graphqls)
