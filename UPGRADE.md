# Upgrade guide: Tpay Magento 2 GraphQL module (`tpay-com/magento2-graphql`) 1.1.6 → 2.0.0

[English](#english) · [Polski](#polski)

## English

> `2.0.0` is a new major release with breaking changes. It requires the new major release `3.0.0` of the base Tpay module (`tpay/magento2`). Composer constraints from the old lines (for example `^1.1` or `~1.1.6` for this module, `~2.1.7` or `^2.9` for the base module) do not install these versions. You must change the constraints explicitly.

### Summary

- The base Tpay module must be upgraded together with this module, to the new major release `3.0.0`. The requirement changes from `tpaycom/magento2basic` `~2.1.7` to `tpay/magento2` `^3.0` (the package `tpay/magento2` replaces `tpaycom/magento2basic`). The card payment mutation needs the class `Tpay\Magento2\Service\CardDataStore`, which the base module provides from `3.0.0`.
- **Breaking:** a guest order can no longer be paid with the order number alone. The storefront must send `cart_id` (the masked cart ID used in `placeOrder`). An order placed by a customer account can be paid only with that customer's token.
- **Breaking:** `tpayStoredCards` no longer returns `token` and `crc`, and `tpayBlikStoredAlias` no longer returns `alias`. Queries that still select these fields are rejected.
- **Breaking:** the four payment mutations share a limit of 3 payment attempts per order, `transactionId` must be the transaction stored on the order, `blikCode` must be exactly 6 digits, and `shortCode` must be exactly 4 digits when `storeCard` is `true`.
- `Order.tpay` returns a generic error message instead of internal error details, and creates a transaction only for orders in `PLN`.
- The module has no new configuration fields and no database schema change. The work is in Composer and in the storefront (PWA / headless client) code.

### Requirements

| Requirement | 1.1.6 | 2.0.0 |
| :--- | :--- | :--- |
| PHP | `>=7.4` | `>=7.4` (unchanged) |
| `magento/framework` | `^102.0 \|\| ^103.0` | `^102.0 \|\| ^103.0` (unchanged) |
| Base Tpay module `tpaycom/magento2basic` | `~2.1.7` | `^3.0` (provided by `tpay/magento2`, which replaces it) |
| Base Tpay module package `tpay/magento2` | not required by name | `^3.0` (`3.0.0` or newer) |

The base module must contain the class `Tpay\Magento2\Service\CardDataStore`. With an older base module, `php bin/magento setup:di:compile` fails.

### Before you start

1. Make a full backup of the database and of the Magento code directory (including `composer.json` and `composer.lock`).
2. Write down the currently installed versions. Run `composer show tpay-com/magento2-graphql` and `composer show | grep -i tpay`.
3. Read the upgrade guide of the base Tpay module. Upgrading this module forces a base module upgrade from the `2.x` line to the new major release `3.0.0`, and the base module has its own breaking changes.
   Check the constraints in your root `composer.json`. Both upgrades are major releases, so a constraint such as `^1.1` or `~1.1.6` for `tpay-com/magento2-graphql`, or `~2.1.7` or `^2.9` for `tpaycom/magento2basic` / `tpay/magento2`, never installs them. Change these constraints explicitly to `^2.0` and `^3.0` (see [Upgrade steps for shop owners and administrators](#upgrade-steps-for-shop-owners-and-administrators)).
4. Agree a release time with the team that maintains the storefront (PWA / headless client). The storefront changes described in [Upgrade steps for developers and integrators](#upgrade-steps-for-developers-and-integrators) must go live at the same time as the module. An unchanged storefront cannot take guest payments after the upgrade.
5. Test the upgrade on a staging copy of the shop before you touch production.

You do not need any new credentials for this module. The settings in the `GraphQL Settings` group (`Success URL`, `Error URL`, `Notification URL`) keep their values. They are now applied only to transactions created through GraphQL (the `graphql` area, not the standard web checkout), read from the store view of the order, and a new or changed value must be a valid `https://` URL (`Invalid URL in "%1". Only valid https:// URLs are allowed.`).

### Upgrade steps for shop owners and administrators

1. Turn on maintenance mode:

   ```
   php bin/magento maintenance:enable
   ```

2. Update the module and its dependencies:

   ```
   composer require tpay-com/magento2-graphql:^2.0 --with-all-dependencies
   ```

3. Check that the base module was updated. The version shown must be `3.0.0` or newer:

   ```
   composer show tpay/magento2
   ```

4. If Composer refuses to update because your root `composer.json` requires the base module (`tpaycom/magento2basic` or `tpay/magento2`) with a `2.x` constraint (for example `~2.1.7` or `^2.9`), change that constraint to `^3.0` and repeat step 2. Composer does not move to a new major release on its own.
5. Apply the module updates:

   ```
   php bin/magento setup:upgrade
   ```

6. Recompile dependency injection. This step is required, because constructor signatures changed:

   ```
   php bin/magento setup:di:compile
   ```

7. In production mode, deploy static content:

   ```
   php bin/magento setup:static-content:deploy
   ```

8. Flush the cache:

   ```
   php bin/magento cache:flush
   ```

9. Deploy the updated storefront (PWA / headless client).
10. Turn off maintenance mode:

    ```
    php bin/magento maintenance:disable
    ```

11. Run the checks from [Verify the upgrade](#verify-the-upgrade).

There is no post-upgrade configuration for this module. Complete the post-upgrade configuration described in the base module's upgrade guide.

The Tpay API requests and responses sent by the GraphQL payment mutations are now written to the Magento log, the same log the base module uses for the standard checkout (with the default Magento logger: `var/log/system.log`, and `var/log/exception.log` for errors). The entries start with `Tpay API request`, `Tpay API response` and `Tpay API request failed:`.

What your customers will notice:

- A customer can try to pay for one order at most 3 times through the storefront (card, saved card, BLIK code and BLIK alias are counted together). After that the customer has to place a new order or pay on the Tpay paywall.
- A card payment that failed cannot be repeated automatically. The customer enters the card data again.
- Only orders in state `new` or `pending_payment`, with nothing paid and no invoice, can be paid. Orders on hold or in payment review are rejected.

### Upgrade steps for developers and integrators

All payment mutations return `TpayPayOutput` (`transaction`, `result`, `redirectUrl`), with `transaction` populated with the Tpay transaction identifier and `result` normalized to `"success"`, `"error"` or `"redirect"`. Authorisation failures are GraphQL authorisation errors; input failures are GraphQL input errors. The exact messages are quoted below.

1. **Send `cart_id` when a guest pays (`tpayCardPayment`, `tpayBlikPayment`).**

   What changed: `incrementId` is now optional and a new optional field `cart_id` was added to `CardPaymentInput`, `StoredCardPaymentInput`, `BlikPaymentInput` and `BlikAliasPaymentInput`. A guest order is accepted only with the masked cart ID the order was placed from. When both `cart_id` and `incrementId` are sent, they must point to the same order. Otherwise the mutation fails with `The current customer isn't authorized to pay for this order.`

   Who is affected: every storefront with guest checkout.

   Before:

   ```graphql
   mutation {
     tpayBlikPayment(input: {
       incrementId: "000000123"
       transactionId: "ta_xxxx"
       blikCode: "123456"
     }) {
       redirectUrl
     }
   }
   ```

   After:

   ```graphql
   mutation {
     tpayBlikPayment(input: {
       cart_id: "MASKED_CART_ID_USED_IN_PLACE_ORDER"
       transactionId: "ta_xxxx"
       blikCode: "123456"
     }) {
       redirectUrl
     }
   }
   ```

   What to do: keep the masked cart ID after `placeOrder` and send it as `cart_id` in the payment mutation. You may send `incrementId` as well.

2. **Send the customer token for orders placed by a customer account.**

   What changed: an order placed by a customer account can be paid only by that customer. The customer is read from the GraphQL token, not from the PHP session. A logged-in customer cannot pay a guest order without its `cart_id`.

   Who is affected: storefronts that called the payment mutations without the `Authorization` header, or relied on the PHP session.

   What to do: send the header `Authorization: Bearer <customer token>` with `tpayCardPayment`, `tpayStoredCardPayment`, `tpayBlikPayment` and `tpayBlikAliasPayment`. The request body is unchanged:

   ```graphql
   mutation {
     tpayStoredCardPayment(input: {
       incrementId: "000000123"
       tokenId: "15"
     }) {
       redirectUrl
     }
   }
   ```

   `tpayStoredCardPayment` and `tpayBlikAliasPayment` work only for a logged-in customer on that customer's own order. They cannot pay guest orders. Without a token they fail with `The current customer isn't authorized. Try again with authorization token`.

3. **Send only the transaction that belongs to the order as `transactionId`.**

   What changed: `transactionId` is compared with the transaction stored on the order by `Order.tpay`. It is never written to the order from the request. `tpayBlikPayment` and `tpayBlikAliasPayment` require it; for the card mutations it stays optional. A different value fails with `The transaction does not belong to this order.`

   Who is affected: storefronts that send a transaction ID from another source than `Order.tpay`.

   What to do: read the transaction from the `placeOrder` response and pass it on unchanged:

   ```graphql
   mutation {
     placeOrder(input: {cart_id: "MASKED_CART_ID"}) {
       order {
         order_number
         tpay {
           transaction
           redirectUrl
         }
       }
     }
   }
   ```

4. **Remove `token` and `crc` from `tpayStoredCards`.**

   What changed: `TpayStoredCard` now has only `tokenId`, `cardShortCode` and `vendor`.

   Who is affected: every storefront that lists saved cards.

   Before:

   ```graphql
   query {
     tpayStoredCards {
       tokenId
       token
       cardShortCode
       vendor
       crc
     }
   }
   ```

   After:

   ```graphql
   query {
     tpayStoredCards {
       tokenId
       cardShortCode
       vendor
     }
   }
   ```

   What to do: remove the two fields from the query and from your client-side types. Pay with `tpayStoredCardPayment(input: {tokenId: ...})` as before. A `tokenId` that does not exist or belongs to another customer returns `redirectUrl: "error"`.

5. **Change how you read `tpayBlikStoredAlias`.**

   What changed: the field `alias` was removed from `TpayStoredBlikAlias`. The type now has `id` and `createdAt`. The query returns a list, which is empty when the customer has no stored alias (version `1.1.6` returned an object).

   Who is affected: storefronts that offer payment with a stored BLIK alias.

   Before:

   ```graphql
   query {
     tpayBlikStoredAlias {
       alias
     }
   }
   ```

   After:

   ```graphql
   query {
     tpayBlikStoredAlias {
       id
       createdAt
     }
   }
   ```

   What to do: treat a non-empty list as "the customer has a stored alias" and pay with `tpayBlikAliasPayment`. The mutation uses the alias stored for the logged-in customer; the legacy input field `blikAlias` is now optional (`String @deprecated`) and ignored. When the customer has no stored alias, the mutation returns `result: "error"` and `redirectUrl: "error"`.

   ```graphql
   mutation {
     tpayBlikAliasPayment(input: {
       incrementId: "000000123"
       transactionId: "ta_xxxx"
     }) {
       transaction
       result
       redirectUrl
     }
   }
   ```

6. **Send `shortCode` as exactly 4 digits when `storeCard` is `true`.**

   What changed: `shortCode` must match the last 4 digits of the card. The module stores it as `****1234`. Any other value fails with `Invalid card short code, expected last 4 digits of the card number.` A `cardVendor` outside `visa`, `jcb`, `dinersclub`, `maestro`, `amex`, `mastercard` is stored as `undefined`. Saving a card requires a customer token and an order placed by that customer.

   Who is affected: storefronts that let customers save a card.

   Before:

   ```graphql
   mutation {
     tpayCardPayment(input: {
       incrementId: "000000123"
       cardData: "ENCRYPTED_CARD_DATA"
       storeCard: true
       shortCode: "****1234"
       cardVendor: "visa"
     }) {
       redirectUrl
     }
   }
   ```

   After:

   ```graphql
   mutation {
     tpayCardPayment(input: {
       incrementId: "000000123"
       cardData: "ENCRYPTED_CARD_DATA"
       storeCard: true
       shortCode: "1234"
       cardVendor: "visa"
     }) {
       redirectUrl
     }
   }
   ```

   What to do: send the 4 digits without the `****` prefix and one of the listed vendor names in lower case.

7. **Send `cardData` with every `tpayCardPayment` call.**

   What changed: `cardData` is used for one payment attempt and is no longer kept on the order. A copy left on the order by an older version is removed on the next card payment, and the base module removes the remaining ones during `setup:upgrade`.

   Who is affected: storefronts that repeat `tpayCardPayment` (for example after a failed 3-D Secure step) and code that read `cardData` from the order payment `additional_information`.

   What to do: ask the customer for the card again, encrypt it again and send a new `cardData` value.

8. **Validate the BLIK code before you call `tpayBlikPayment`.**

   What changed: `blikCode` must be exactly 6 digits. Any other value fails with `Invalid BLIK code, expected 6 digits.` and nothing is sent to Tpay.

   What to do: validate the code in the form (6 digits, no spaces).

9. **Handle the limit of 3 payment attempts per order.**

   What changed: `tpayCardPayment`, `tpayStoredCardPayment`, `tpayBlikPayment` and `tpayBlikAliasPayment` share one counter per order (`PaymentAttempts::MAX_ATTEMPTS = 3`, stored under `tpay_graphql_payment_attempts` in the order payment additional information). The counter is shared with the BLIK retry of the base module (`payment_attempts_count` used by `Controller\Tpay\Retry`). An attempt is counted just before the request is sent to Tpay, so failed attempts count as well. Calls rejected earlier (authorisation, invalid `blikCode`, invalid `shortCode`) are not counted. The fourth attempt fails with `The limit of payment attempts for this order has been reached.`

   Who is affected: storefronts that let the customer retry a payment on the same order without limit.

   What to do: when you receive this error, stop retrying and offer the customer a new order or the Tpay paywall link from `Order.tpay.redirectUrl`.

10. **Expect the existing transaction to be reused by the card mutations.**

    What changed: when `tpayCardPayment` or `tpayStoredCardPayment` is called without `transactionId` and the base module uses the Open API, the unpaid transaction stored on the order is paid. A new transaction is created only when the order has none or Tpay reports that it can no longer be paid. When Tpay reports the stored transaction as paid, the mutation fails with `This order has already been paid.`

    What to do: do not rely on each call creating a new Tpay transaction. Treat `This order has already been paid.` as a finished payment and show the order confirmation.

11. **Update the handling of `Order.tpay` errors and empty results.**

    What changed:
    - Internal errors are written to the Magento log. The client receives `Unable to create Tpay transaction. Please try again later.` The message `Tpay terms of service not accepted` is still returned as before.
    - The transaction is created only when the order base currency, the order currency and the current store currency are all `PLN`. Otherwise the field returns `transaction: null` and `redirectUrl: null`.
    - The field returns `null` when `order_number` is not the order just placed in the current session.

    What to do: do not parse error text from `Order.tpay`. Handle `null` values of `transaction` and `redirectUrl` in the `placeOrder` response.

12. **Recompile and review custom PHP code that extends this module.**

    What changed: the constructor signatures of `PaymentAuthorization`, `CardPayment`, `StoredCardPayment`, `BlikPayment`, `BlikAliasPayment`, `CreateTransaction` and `Query\BlikAlias` changed. Three classes are new: `Tpay\Magento2GraphQl\Model\PaymentAuthorization`, `Tpay\Magento2GraphQl\Model\PaymentAttempts` and `Tpay\Magento2GraphQl\Plugin\InjectTpayLoggers`. The last one is registered in `etc/graphql/di.xml` as the plugin `tpay_inject_sdk_loggers` on `Magento\GraphQl\Controller\GraphQl::dispatch()` and passes the Magento `Psr\Log\LoggerInterface` to the Tpay SDKs before each GraphQL request. `Query\BlikAlias` now takes `Tpay\Magento2\Api\AliasRepositoryInterface` instead of `Tpay\Magento2\Service\TpayAliasServiceInterface`. `CreateTransaction` takes an additional `Psr\Log\LoggerInterface`. `CardPayment` takes `Tpay\Magento2\Service\CardDataStore`. `Plugin\UrlOverride` takes `Tpay\Magento2\Service\TpayService` and is registered only in `etc/graphql/di.xml` (`etc/di.xml` was removed).

    Who is affected: projects with a `preference`, a subclass or constructor arguments in `di.xml` for these classes, and projects that set their own logger in the Tpay SDKs during GraphQL requests (the plugin replaces it on every request).

    What to do: align your constructors with the new signatures and run `php bin/magento setup:di:compile`.

### Verify the upgrade

- [ ] `composer show tpay-com/magento2-graphql` shows `2.0.0` or newer, and `composer show tpay/magento2` shows `3.0.0` or newer.
- [ ] `php bin/magento setup:di:compile` finishes without errors.
- [ ] `php bin/magento module:status Tpay_Magento2GraphQl` reports the module as enabled.
- [ ] The query `tpayPaymentMethods` returns the list of payment channels.
- [ ] `placeOrder` with the Tpay method returns `order { tpay { transaction redirectUrl } }` with non-empty values for an order in `PLN`.
- [ ] A guest pays an order with `tpayBlikPayment` and `cart_id`; the result is `redirectUrl: "success"`.
- [ ] The same guest mutation with `incrementId` only is rejected with `The current customer isn't authorized to pay for this order.`
- [ ] A logged-in customer pays an own order with `tpayCardPayment` and the customer token.
- [ ] A logged-in customer saves a card (`storeCard: true`, `shortCode: "1234"`), and `tpayStoredCards` then lists it with `cardShortCode` `****1234`.
- [ ] A logged-in customer pays with `tpayStoredCardPayment` and a `tokenId` from `tpayStoredCards`.
- [ ] The fourth payment attempt on one order is rejected with `The limit of payment attempts for this order has been reached.`
- [ ] After a test payment mutation, the Magento log contains new `Tpay API request` and `Tpay API response` entries.
- [ ] After a paid test order, the Tpay notification arrives and the order is marked as paid in the Magento admin panel.
- [ ] A refund of the paid test order from the Magento admin panel succeeds.

### Rollback

1. Turn on maintenance mode with `php bin/magento maintenance:enable`.
2. Restore `composer.json` and `composer.lock` from the backup and run `composer install`. Alternatively, run `composer require tpay-com/magento2-graphql:1.1.6 --with-all-dependencies` and set the base module back to the version you wrote down before the upgrade.
3. Restore the database backup. This module does not change the database schema, but the base module is upgraded together with it and changes stored data during `setup:upgrade`.
4. Run `php bin/magento setup:upgrade`, `php bin/magento setup:di:compile` and `php bin/magento cache:flush`.
5. Deploy the previous version of the storefront.
6. Turn off maintenance mode with `php bin/magento maintenance:disable`.

### Troubleshooting

| Symptom | Cause | Fix |
| :--- | :--- | :--- |
| `setup:di:compile` fails and names `Tpay\Magento2\Service\CardDataStore` | The base module is older than the release that provides this class. | Update the base module to `3.0.0` or newer and compile again. |
| Composer cannot resolve `tpay/magento2 ^3.0` (or `tpaycom/magento2basic ^3.0`) | The root `composer.json` requires the base module with a `2.x` constraint (for example `~2.1.7` or `^2.9`), which does not allow the major release `3.0.0`. | Change the root constraint to `^3.0` and run the update with `--with-all-dependencies`. |
| Guest payment fails with `The current customer isn't authorized to pay for this order.` | The storefront sends only `incrementId`, or `cart_id` and `incrementId` point to different orders. | Send the masked cart ID used in `placeOrder` as `cart_id`. |
| Customer payment fails with `The current customer isn't authorized to pay for this order.` | The customer token is missing, belongs to another customer, the order was not placed with Tpay, or the order is no longer in state `new` / `pending_payment` without payments and invoices. | Send `Authorization: Bearer <customer token>` of the order owner. For an order in another state, place a new order. |
| `The current customer isn't authorized. Try again with authorization token` | `tpayStoredCardPayment`, `tpayBlikAliasPayment` or `tpayCardPayment` with `storeCard: true` was called without a customer token or for a guest order. | Log the customer in and send the token. Send `storeCard: false` for guests. |
| `The transaction does not belong to this order.` | `transactionId` differs from the transaction stored on the order, or is missing in a BLIK mutation. | Send the value of `Order.tpay.transaction` from the `placeOrder` response. |
| `The limit of payment attempts for this order has been reached.` | The order already has 3 payment attempts. | Place a new order or pay on the Tpay paywall. |
| `Invalid card short code, expected last 4 digits of the card number.` | `shortCode` is sent as `****1234` or is not 4 digits. | Send `shortCode: "1234"`. |
| `Invalid BLIK code, expected 6 digits.` | `blikCode` contains spaces, letters or a different number of digits. | Send exactly 6 digits. |
| `This order has already been paid.` | The transaction stored on the order is already paid at Tpay. | Do not retry. Show the order confirmation. |
| The storefront receives a GraphQL validation error for `token`, `crc` or `alias` | The query selects fields removed from `TpayStoredCard` or `TpayStoredBlikAlias`. | Remove the fields from the query (steps 4 and 5 for developers). |
| `Order.tpay` returns `transaction: null` and `redirectUrl: null` | The order base currency, the order currency or the current store currency is not `PLN`. | Tpay transactions are created by this field only for orders in `PLN`. |
| `Unable to create Tpay transaction. Please try again later.` | An internal error occurred while the transaction was created. | Read the details in the Magento log (the entry starts with `Tpay GraphQL: unable to create transaction for order entity`). |
| A payment mutation returns `redirectUrl: "error"` | Tpay rejected the payment (for example a wrong BLIK code), or the saved card or BLIK alias was not found. | Read the `Tpay API response` and `Tpay API request failed:` entries in the Magento log. |
| A saved card shows vendor `undefined` | `cardVendor` was not one of `visa`, `jcb`, `dinersclub`, `maestro`, `amex`, `mastercard`. | Send one of these values in lower case. |

## Polski

> `2.0.0` to nowe wydanie główne (major) ze zmianami łamiącymi zgodność. Wymaga nowego wydania głównego `3.0.0` bazowego modułu Tpay (`tpay/magento2`). Ograniczenia Composera ze starych linii (na przykład `^1.1` lub `~1.1.6` dla tego modułu, `~2.1.7` lub `^2.9` dla modułu bazowego) nie zainstalują tych wersji. Ograniczenia trzeba zmienić jawnie.

### Podsumowanie

- Razem z tym modułem trzeba zaktualizować bazowy moduł Tpay do nowego wydania głównego `3.0.0`. Wymaganie zmienia się z `tpaycom/magento2basic` `~2.1.7` na `tpay/magento2` `^3.0` (pakiet `tpay/magento2` zastępuje `tpaycom/magento2basic`). Mutacja płatności kartą potrzebuje klasy `Tpay\Magento2\Service\CardDataStore`, którą moduł bazowy zawiera od wersji `3.0.0`.
- **Zmiana łamiąca zgodność:** zamówienia gościa nie da się już opłacić na podstawie samego numeru zamówienia. Sklep (frontend) musi wysłać `cart_id`, czyli zamaskowany identyfikator koszyka użyty w `placeOrder`. Zamówienie złożone z konta klienta można opłacić wyłącznie z tokenem tego klienta.
- **Zmiana łamiąca zgodność:** `tpayStoredCards` nie zwraca już pól `token` i `crc`, a `tpayBlikStoredAlias` nie zwraca pola `alias`. Zapytania, które nadal wybierają te pola, są odrzucane.
- **Zmiana łamiąca zgodność:** cztery mutacje płatności mają wspólny limit 3 prób płatności na zamówienie, `transactionId` musi być transakcją zapisaną przy zamówieniu, `blikCode` musi mieć dokładnie 6 cyfr, a `shortCode` dokładnie 4 cyfry, gdy `storeCard` ma wartość `true`.
- `Order.tpay` zwraca ogólny komunikat błędu zamiast szczegółów wewnętrznych i tworzy transakcję tylko dla zamówień w `PLN`.
- Moduł nie ma nowych pól konfiguracji ani zmian w schemacie bazy danych. Praca dotyczy Composera oraz kodu frontendu (PWA / klient headless).

### Wymagania

| Wymaganie | 1.1.6 | 2.0.0 |
| :--- | :--- | :--- |
| PHP | `>=7.4` | `>=7.4` (bez zmian) |
| `magento/framework` | `^102.0 \|\| ^103.0` | `^102.0 \|\| ^103.0` (bez zmian) |
| Bazowy moduł Tpay `tpaycom/magento2basic` | `~2.1.7` | `^3.0` (dostarczany przez zastępujący go pakiet `tpay/magento2`) |
| Pakiet bazowego modułu Tpay `tpay/magento2` | niewymagany z nazwy | `^3.0` (`3.0.0` lub nowsza) |

Moduł bazowy musi zawierać klasę `Tpay\Magento2\Service\CardDataStore`. Ze starszym modułem bazowym polecenie `php bin/magento setup:di:compile` kończy się błędem.

### Zanim zaczniesz

1. Wykonaj pełną kopię zapasową bazy danych i katalogu z kodem Magento (razem z `composer.json` i `composer.lock`).
2. Zapisz aktualnie zainstalowane wersje. Uruchom `composer show tpay-com/magento2-graphql` oraz `composer show | grep -i tpay`.
3. Przeczytaj instrukcję aktualizacji bazowego modułu Tpay. Aktualizacja tego modułu wymusza przejście modułu bazowego z linii `2.x` na nowe wydanie główne `3.0.0`, a moduł bazowy ma własne zmiany łamiące zgodność.
   Sprawdź ograniczenia w głównym pliku `composer.json`. Obie aktualizacje to wydania główne, więc ograniczenie takie jak `^1.1` lub `~1.1.6` dla `tpay-com/magento2-graphql` albo `~2.1.7` lub `^2.9` dla `tpaycom/magento2basic` / `tpay/magento2` nigdy ich nie zainstaluje. Zmień te ograniczenia jawnie na `^2.0` i `^3.0` (zobacz [Kroki dla właścicieli sklepów i administratorów](#kroki-dla-właścicieli-sklepów-i-administratorów)).
4. Uzgodnij termin wdrożenia z zespołem, który utrzymuje frontend sklepu (PWA / klient headless). Zmiany opisane w sekcji [Kroki dla programistów i integratorów](#kroki-dla-programistów-i-integratorów) muszą trafić na produkcję w tym samym momencie co moduł. Niezmieniony frontend po aktualizacji nie przyjmie płatności od gości.
5. Zanim ruszysz produkcję, przetestuj aktualizację na kopii testowej sklepu.

Ten moduł nie wymaga żadnych nowych danych dostępowych. Ustawienia w grupie `GraphQL Settings` (`Success URL`, `Error URL`, `Notification URL`) zachowują swoje wartości. Są teraz stosowane tylko do transakcji tworzonych przez GraphQL (obszar `graphql`, nie zwykły sklep WWW), odczytywane dla widoku sklepu zamówienia, a nowa lub zmieniona wartość musi być poprawnym adresem `https://` (`Invalid URL in "%1". Only valid https:// URLs are allowed.`).

### Kroki dla właścicieli sklepów i administratorów

1. Włącz tryb konserwacji:

   ```
   php bin/magento maintenance:enable
   ```

2. Zaktualizuj moduł i jego zależności:

   ```
   composer require tpay-com/magento2-graphql:^2.0 --with-all-dependencies
   ```

3. Sprawdź, czy moduł bazowy został zaktualizowany. Wyświetlona wersja musi być równa `3.0.0` lub nowsza:

   ```
   composer show tpay/magento2
   ```

4. Jeśli Composer odmawia aktualizacji, ponieważ główny plik `composer.json` wymaga modułu bazowego (`tpaycom/magento2basic` lub `tpay/magento2`) z ograniczeniem z linii `2.x` (na przykład `~2.1.7` lub `^2.9`), zmień to ograniczenie na `^3.0` i powtórz krok 2. Composer sam nie przechodzi na nowe wydanie główne.
5. Zastosuj aktualizacje modułów:

   ```
   php bin/magento setup:upgrade
   ```

6. Skompiluj ponownie wstrzykiwanie zależności. Ten krok jest obowiązkowy, bo zmieniły się sygnatury konstruktorów:

   ```
   php bin/magento setup:di:compile
   ```

7. W trybie produkcyjnym wdróż pliki statyczne:

   ```
   php bin/magento setup:static-content:deploy
   ```

8. Wyczyść pamięć podręczną:

   ```
   php bin/magento cache:flush
   ```

9. Wdróż zaktualizowany frontend (PWA / klient headless).
10. Wyłącz tryb konserwacji:

    ```
    php bin/magento maintenance:disable
    ```

11. Wykonaj kontrole z sekcji [Sprawdzenie aktualizacji](#sprawdzenie-aktualizacji).

Ten moduł nie wymaga konfiguracji po aktualizacji. Wykonaj konfigurację opisaną w instrukcji aktualizacji modułu bazowego.

Żądania do API Tpay i odpowiedzi API wysyłane przez mutacje płatności GraphQL trafiają teraz do logu Magento, tego samego, którego moduł bazowy używa dla standardowego koszyka (przy domyślnym loggerze Magento: `var/log/system.log`, a błędy także `var/log/exception.log`). Wpisy zaczynają się od `Tpay API request`, `Tpay API response` i `Tpay API request failed:`.

Co zauważą klienci sklepu:

- Klient może podjąć najwyżej 3 próby opłacenia jednego zamówienia przez frontend (karta, zapisana karta, kod BLIK i alias BLIK liczą się łącznie). Potem musi złożyć nowe zamówienie albo zapłacić w panelu transakcyjnym Tpay.
- Nieudanej płatności kartą nie da się powtórzyć automatycznie. Klient podaje dane karty ponownie.
- Opłacić można tylko zamówienia w stanie `new` lub `pending_payment`, bez żadnej wpłaty i bez faktury. Zamówienia wstrzymane lub w trakcie weryfikacji płatności są odrzucane.

### Kroki dla programistów i integratorów

Wszystkie mutacje płatności zwracają typ `TpayPayOutput` (`transaction`, `result`, `redirectUrl`), w którym `transaction` zawiera identyfikator transakcji Tpay, a `result` znormalizowany wynik `"success"`, `"error"` lub `"redirect"`. Odmowy autoryzacji są błędami autoryzacji GraphQL, a błędne dane wejściowe błędami danych wejściowych GraphQL. Dokładne komunikaty są przytoczone poniżej.

1. **Wysyłaj `cart_id`, gdy płaci gość (`tpayCardPayment`, `tpayBlikPayment`).**

   Co się zmieniło: pole `incrementId` jest teraz opcjonalne, a do typów `CardPaymentInput`, `StoredCardPaymentInput`, `BlikPaymentInput` i `BlikAliasPaymentInput` doszło opcjonalne pole `cart_id`. Zamówienie gościa jest przyjmowane tylko z zamaskowanym identyfikatorem koszyka, z którego je złożono. Jeśli wysyłasz jednocześnie `cart_id` i `incrementId`, muszą wskazywać to samo zamówienie. W przeciwnym razie mutacja kończy się błędem `The current customer isn't authorized to pay for this order.`

   Kogo dotyczy: każdego sklepu z zakupami bez logowania.

   Przed:

   ```graphql
   mutation {
     tpayBlikPayment(input: {
       incrementId: "000000123"
       transactionId: "ta_xxxx"
       blikCode: "123456"
     }) {
       redirectUrl
     }
   }
   ```

   Po:

   ```graphql
   mutation {
     tpayBlikPayment(input: {
       cart_id: "MASKED_CART_ID_USED_IN_PLACE_ORDER"
       transactionId: "ta_xxxx"
       blikCode: "123456"
     }) {
       redirectUrl
     }
   }
   ```

   Co zrobić: zachowaj zamaskowany identyfikator koszyka po wywołaniu `placeOrder` i wyślij go jako `cart_id` w mutacji płatności. Możesz dodatkowo wysłać `incrementId`.

2. **Wysyłaj token klienta dla zamówień złożonych z konta klienta.**

   Co się zmieniło: zamówienie złożone z konta klienta może opłacić tylko ten klient. Klient jest odczytywany z tokenu GraphQL, a nie z sesji PHP. Zalogowany klient nie opłaci zamówienia gościa bez jego `cart_id`.

   Kogo dotyczy: sklepów, które wywoływały mutacje płatności bez nagłówka `Authorization` albo polegały na sesji PHP.

   Co zrobić: do mutacji `tpayCardPayment`, `tpayStoredCardPayment`, `tpayBlikPayment` i `tpayBlikAliasPayment` dołączaj nagłówek `Authorization: Bearer <token klienta>`. Treść żądania się nie zmienia:

   ```graphql
   mutation {
     tpayStoredCardPayment(input: {
       incrementId: "000000123"
       tokenId: "15"
     }) {
       redirectUrl
     }
   }
   ```

   Mutacje `tpayStoredCardPayment` i `tpayBlikAliasPayment` działają tylko dla zalogowanego klienta i tylko na jego własnym zamówieniu. Nie opłacą zamówienia gościa. Bez tokenu kończą się błędem `The current customer isn't authorized. Try again with authorization token`.

3. **Jako `transactionId` wysyłaj wyłącznie transakcję należącą do zamówienia.**

   Co się zmieniło: `transactionId` jest porównywany z transakcją zapisaną przy zamówieniu przez `Order.tpay`. Wartość z żądania nigdy nie jest zapisywana w zamówieniu. Mutacje `tpayBlikPayment` i `tpayBlikAliasPayment` wymagają tego pola, a w mutacjach kartowych pozostaje ono opcjonalne. Inna wartość kończy się błędem `The transaction does not belong to this order.`

   Kogo dotyczy: sklepów, które biorą identyfikator transakcji z innego źródła niż `Order.tpay`.

   Co zrobić: odczytaj transakcję z odpowiedzi `placeOrder` i przekaż ją dalej bez zmian:

   ```graphql
   mutation {
     placeOrder(input: {cart_id: "MASKED_CART_ID"}) {
       order {
         order_number
         tpay {
           transaction
           redirectUrl
         }
       }
     }
   }
   ```

4. **Usuń pola `token` i `crc` z zapytania `tpayStoredCards`.**

   Co się zmieniło: typ `TpayStoredCard` ma teraz tylko pola `tokenId`, `cardShortCode` i `vendor`.

   Kogo dotyczy: każdego sklepu, który wyświetla listę zapisanych kart.

   Przed:

   ```graphql
   query {
     tpayStoredCards {
       tokenId
       token
       cardShortCode
       vendor
       crc
     }
   }
   ```

   Po:

   ```graphql
   query {
     tpayStoredCards {
       tokenId
       cardShortCode
       vendor
     }
   }
   ```

   Co zrobić: usuń oba pola z zapytania i z typów po stronie klienta. Płać tak jak dotąd, przez `tpayStoredCardPayment(input: {tokenId: ...})`. Dla `tokenId`, który nie istnieje albo należy do innego klienta, mutacja zwraca `redirectUrl: "error"`.

5. **Zmień sposób odczytu `tpayBlikStoredAlias`.**

   Co się zmieniło: z typu `TpayStoredBlikAlias` usunięto pole `alias`. Typ ma teraz pola `id` i `createdAt`. Zapytanie zwraca listę, pustą wtedy, gdy klient nie ma zapisanego aliasu (wersja `1.1.6` zwracała obiekt).

   Kogo dotyczy: sklepów, które oferują płatność zapisanym aliasem BLIK.

   Przed:

   ```graphql
   query {
     tpayBlikStoredAlias {
       alias
     }
   }
   ```

   Po:

   ```graphql
   query {
     tpayBlikStoredAlias {
       id
       createdAt
     }
   }
   ```

   Co zrobić: niepustą listę traktuj jako informację „klient ma zapisany alias” i płać mutacją `tpayBlikAliasPayment`. Mutacja używa aliasu zapisanego dla zalogowanego klienta; dawne pole `blikAlias` jest teraz opcjonalne (`String @deprecated`) i ignorowane. Gdy klient nie ma zapisanego aliasu, mutacja zwraca `result: "error"` oraz `redirectUrl: "error"`.

   ```graphql
   mutation {
     tpayBlikAliasPayment(input: {
       incrementId: "000000123"
       transactionId: "ta_xxxx"
     }) {
       transaction
       result
       redirectUrl
     }
   }
   ```

6. **Gdy `storeCard` ma wartość `true`, wysyłaj `shortCode` jako dokładnie 4 cyfry.**

   Co się zmieniło: `shortCode` musi być 4 ostatnimi cyframi numeru karty. Moduł zapisuje go w postaci `****1234`. Każda inna wartość kończy się błędem `Invalid card short code, expected last 4 digits of the card number.` Wartość `cardVendor` spoza listy `visa`, `jcb`, `dinersclub`, `maestro`, `amex`, `mastercard` jest zapisywana jako `undefined`. Zapisanie karty wymaga tokenu klienta i zamówienia złożonego przez tego klienta.

   Kogo dotyczy: sklepów, które pozwalają klientom zapisać kartę.

   Przed:

   ```graphql
   mutation {
     tpayCardPayment(input: {
       incrementId: "000000123"
       cardData: "ENCRYPTED_CARD_DATA"
       storeCard: true
       shortCode: "****1234"
       cardVendor: "visa"
     }) {
       redirectUrl
     }
   }
   ```

   Po:

   ```graphql
   mutation {
     tpayCardPayment(input: {
       incrementId: "000000123"
       cardData: "ENCRYPTED_CARD_DATA"
       storeCard: true
       shortCode: "1234"
       cardVendor: "visa"
     }) {
       redirectUrl
     }
   }
   ```

   Co zrobić: wysyłaj 4 cyfry bez przedrostka `****` oraz jedną z wymienionych nazw wystawcy, małymi literami.

7. **Wysyłaj `cardData` przy każdym wywołaniu `tpayCardPayment`.**

   Co się zmieniło: `cardData` służy do jednej próby płatności i nie jest już przechowywane przy zamówieniu. Kopia pozostawiona przy zamówieniu przez starszą wersję jest usuwana przy następnej płatności kartą, a pozostałe usuwa moduł bazowy podczas `setup:upgrade`.

   Kogo dotyczy: sklepów, które powtarzają `tpayCardPayment` (na przykład po nieudanym kroku 3-D Secure), oraz kodu, który odczytywał `cardData` z `additional_information` płatności zamówienia.

   Co zrobić: poproś klienta o ponowne podanie karty, zaszyfruj ją ponownie i wyślij nową wartość `cardData`.

8. **Sprawdzaj kod BLIK przed wywołaniem `tpayBlikPayment`.**

   Co się zmieniło: `blikCode` musi mieć dokładnie 6 cyfr. Każda inna wartość kończy się błędem `Invalid BLIK code, expected 6 digits.` i nic nie jest wysyłane do Tpay.

   Co zrobić: waliduj kod w formularzu (6 cyfr, bez spacji).

9. **Obsłuż limit 3 prób płatności na zamówienie.**

   Co się zmieniło: mutacje `tpayCardPayment`, `tpayStoredCardPayment`, `tpayBlikPayment` i `tpayBlikAliasPayment` mają wspólny licznik dla zamówienia (`PaymentAttempts::MAX_ATTEMPTS = 3`, zapisywany pod kluczem `tpay_graphql_payment_attempts` w dodatkowych informacjach płatności zamówienia). Licznik jest wspólny z ponawianiem BLIK w module bazowym (`payment_attempts_count` używany przez `Controller\Tpay\Retry`). Próba jest liczona tuż przed wysłaniem żądania do Tpay, więc nieudane próby też się liczą. Wywołania odrzucone wcześniej (autoryzacja, błędny `blikCode`, błędny `shortCode`) nie są liczone. Czwarta próba kończy się błędem `The limit of payment attempts for this order has been reached.`

   Kogo dotyczy: sklepów, które pozwalają bez ograniczeń ponawiać płatność za to samo zamówienie.

   Co zrobić: po otrzymaniu tego błędu przestań ponawiać i zaproponuj klientowi nowe zamówienie albo link do panelu transakcyjnego Tpay z `Order.tpay.redirectUrl`.

10. **Uwzględnij, że mutacje kartowe korzystają z istniejącej transakcji.**

    Co się zmieniło: gdy `tpayCardPayment` lub `tpayStoredCardPayment` jest wywołane bez `transactionId`, a moduł bazowy korzysta z Open API, opłacana jest nieopłacona transakcja zapisana przy zamówieniu. Nowa transakcja powstaje tylko wtedy, gdy zamówienie nie ma żadnej albo Tpay zgłasza, że nie da się jej już opłacić. Gdy Tpay zgłasza, że zapisana transakcja jest opłacona, mutacja kończy się błędem `This order has already been paid.`

    Co zrobić: nie zakładaj, że każde wywołanie tworzy nową transakcję Tpay. Błąd `This order has already been paid.` traktuj jako zakończoną płatność i pokaż potwierdzenie zamówienia.

11. **Zaktualizuj obsługę błędów i pustych wyników pola `Order.tpay`.**

    Co się zmieniło:
    - Błędy wewnętrzne trafiają do logu Magento. Klient otrzymuje komunikat `Unable to create Tpay transaction. Please try again later.` Komunikat `Tpay terms of service not accepted` jest zwracany tak jak dotąd.
    - Transakcja powstaje tylko wtedy, gdy waluta bazowa zamówienia, waluta zamówienia i bieżąca waluta sklepu to `PLN`. W przeciwnym razie pole zwraca `transaction: null` i `redirectUrl: null`.
    - Pole zwraca `null`, gdy `order_number` nie jest zamówieniem właśnie złożonym w bieżącej sesji.

    Co zrobić: nie analizuj treści błędów z `Order.tpay`. Obsłuż wartości `null` w polach `transaction` i `redirectUrl` w odpowiedzi `placeOrder`.

12. **Skompiluj ponownie i przejrzyj własny kod PHP rozszerzający ten moduł.**

    Co się zmieniło: zmieniły się sygnatury konstruktorów klas `PaymentAuthorization`, `CardPayment`, `StoredCardPayment`, `BlikPayment`, `BlikAliasPayment`, `CreateTransaction` i `Query\BlikAlias`. Doszły trzy klasy: `Tpay\Magento2GraphQl\Model\PaymentAuthorization`, `Tpay\Magento2GraphQl\Model\PaymentAttempts` i `Tpay\Magento2GraphQl\Plugin\InjectTpayLoggers`. Ostatnia jest zarejestrowana w `etc/graphql/di.xml` jako plugin `tpay_inject_sdk_loggers` do `Magento\GraphQl\Controller\GraphQl::dispatch()` i przed każdym żądaniem GraphQL przekazuje do SDK Tpay logger Magento (`Psr\Log\LoggerInterface`). `Query\BlikAlias` przyjmuje teraz `Tpay\Magento2\Api\AliasRepositoryInterface` zamiast `Tpay\Magento2\Service\TpayAliasServiceInterface`. `CreateTransaction` przyjmuje dodatkowo `Psr\Log\LoggerInterface`. `CardPayment` przyjmuje `Tpay\Magento2\Service\CardDataStore`. `Plugin\UrlOverride` przyjmuje `Tpay\Magento2\Service\TpayService` i jest zarejestrowany tylko w `etc/graphql/di.xml` (usunięto `etc/di.xml`).

    Kogo dotyczy: projektów, które mają dla tych klas wpis `preference`, klasę pochodną albo argumenty konstruktora w `di.xml`, oraz projektów, które podczas żądań GraphQL ustawiają w SDK Tpay własny logger (plugin zastępuje go przy każdym żądaniu).

    Co zrobić: dopasuj swoje konstruktory do nowych sygnatur i uruchom `php bin/magento setup:di:compile`.

### Sprawdzenie aktualizacji

- [ ] `composer show tpay-com/magento2-graphql` pokazuje wersję `2.0.0` lub nowszą, a `composer show tpay/magento2` wersję `3.0.0` lub nowszą.
- [ ] `php bin/magento setup:di:compile` kończy się bez błędów.
- [ ] `php bin/magento module:status Tpay_Magento2GraphQl` pokazuje, że moduł jest włączony.
- [ ] Zapytanie `tpayPaymentMethods` zwraca listę kanałów płatności.
- [ ] `placeOrder` z metodą Tpay zwraca `order { tpay { transaction redirectUrl } }` z niepustymi wartościami dla zamówienia w `PLN`.
- [ ] Gość opłaca zamówienie mutacją `tpayBlikPayment` z `cart_id`; wynik to `redirectUrl: "success"`.
- [ ] Ta sama mutacja gościa z samym `incrementId` jest odrzucana z komunikatem `The current customer isn't authorized to pay for this order.`
- [ ] Zalogowany klient opłaca własne zamówienie mutacją `tpayCardPayment` z tokenem klienta.
- [ ] Zalogowany klient zapisuje kartę (`storeCard: true`, `shortCode: "1234"`), a `tpayStoredCards` pokazuje ją potem z `cardShortCode` równym `****1234`.
- [ ] Zalogowany klient płaci mutacją `tpayStoredCardPayment` z `tokenId` pobranym z `tpayStoredCards`.
- [ ] Czwarta próba płatności za jedno zamówienie jest odrzucana z komunikatem `The limit of payment attempts for this order has been reached.`
- [ ] Po testowej mutacji płatności w logu Magento pojawiają się nowe wpisy `Tpay API request` i `Tpay API response`.
- [ ] Po opłaceniu zamówienia testowego przychodzi powiadomienie z Tpay, a zamówienie jest oznaczone jako opłacone w panelu administracyjnym Magento.
- [ ] Zwrot opłaconego zamówienia testowego z panelu administracyjnego Magento kończy się powodzeniem.

### Wycofanie zmian

1. Włącz tryb konserwacji poleceniem `php bin/magento maintenance:enable`.
2. Przywróć `composer.json` i `composer.lock` z kopii zapasowej i uruchom `composer install`. Możesz też uruchomić `composer require tpay-com/magento2-graphql:1.1.6 --with-all-dependencies` i przywrócić moduł bazowy do wersji zapisanej przed aktualizacją.
3. Przywróć kopię zapasową bazy danych. Ten moduł nie zmienia schematu bazy, ale razem z nim aktualizowany jest moduł bazowy, który podczas `setup:upgrade` zmienia zapisane dane.
4. Uruchom `php bin/magento setup:upgrade`, `php bin/magento setup:di:compile` i `php bin/magento cache:flush`.
5. Wdróż poprzednią wersję frontendu.
6. Wyłącz tryb konserwacji poleceniem `php bin/magento maintenance:disable`.

### Rozwiązywanie problemów

| Objaw | Przyczyna | Rozwiązanie |
| :--- | :--- | :--- |
| `setup:di:compile` kończy się błędem, w którym pojawia się `Tpay\Magento2\Service\CardDataStore` | Moduł bazowy jest starszy niż wydanie zawierające tę klasę. | Zaktualizuj moduł bazowy do `3.0.0` lub nowszej wersji i skompiluj ponownie. |
| Composer nie potrafi spełnić wymagania `tpay/magento2 ^3.0` (lub `tpaycom/magento2basic ^3.0`) | Główny plik `composer.json` wymaga modułu bazowego z ograniczeniem z linii `2.x` (na przykład `~2.1.7` lub `^2.9`), które nie dopuszcza wydania głównego `3.0.0`. | Zmień ograniczenie w głównym pliku na `^3.0` i uruchom aktualizację z `--with-all-dependencies`. |
| Płatność gościa kończy się błędem `The current customer isn't authorized to pay for this order.` | Frontend wysyła tylko `incrementId` albo `cart_id` i `incrementId` wskazują różne zamówienia. | Wyślij jako `cart_id` zamaskowany identyfikator koszyka użyty w `placeOrder`. |
| Płatność klienta kończy się błędem `The current customer isn't authorized to pay for this order.` | Brakuje tokenu klienta, token należy do innego klienta, zamówienie nie zostało złożone z metodą Tpay albo nie jest już w stanie `new` / `pending_payment` bez wpłat i faktur. | Wyślij `Authorization: Bearer <token klienta>` właściciela zamówienia. Dla zamówienia w innym stanie złóż nowe zamówienie. |
| `The current customer isn't authorized. Try again with authorization token` | `tpayStoredCardPayment`, `tpayBlikAliasPayment` albo `tpayCardPayment` z `storeCard: true` wywołano bez tokenu klienta lub dla zamówienia gościa. | Zaloguj klienta i wyślij token. Dla gości wysyłaj `storeCard: false`. |
| `The transaction does not belong to this order.` | `transactionId` różni się od transakcji zapisanej przy zamówieniu albo brakuje go w mutacji BLIK. | Wyślij wartość `Order.tpay.transaction` z odpowiedzi `placeOrder`. |
| `The limit of payment attempts for this order has been reached.` | Zamówienie ma już 3 próby płatności. | Złóż nowe zamówienie albo zapłać w panelu transakcyjnym Tpay. |
| `Invalid card short code, expected last 4 digits of the card number.` | `shortCode` jest wysyłany jako `****1234` albo nie składa się z 4 cyfr. | Wyślij `shortCode: "1234"`. |
| `Invalid BLIK code, expected 6 digits.` | `blikCode` zawiera spacje, litery albo inną liczbę cyfr. | Wyślij dokładnie 6 cyfr. |
| `This order has already been paid.` | Transakcja zapisana przy zamówieniu jest już opłacona w Tpay. | Nie ponawiaj płatności. Pokaż potwierdzenie zamówienia. |
| Frontend dostaje błąd walidacji GraphQL dla pól `token`, `crc` lub `alias` | Zapytanie wybiera pola usunięte z typów `TpayStoredCard` lub `TpayStoredBlikAlias`. | Usuń te pola z zapytania (kroki 4 i 5 dla programistów). |
| `Order.tpay` zwraca `transaction: null` i `redirectUrl: null` | Waluta bazowa zamówienia, waluta zamówienia albo bieżąca waluta sklepu jest inna niż `PLN`. | To pole tworzy transakcje Tpay tylko dla zamówień w `PLN`. |
| `Unable to create Tpay transaction. Please try again later.` | Podczas tworzenia transakcji wystąpił błąd wewnętrzny. | Szczegóły znajdziesz w logu Magento (wpis zaczyna się od `Tpay GraphQL: unable to create transaction for order entity`). |
| Mutacja płatności zwraca `redirectUrl: "error"` | Tpay odrzucił płatność (na przykład błędny kod BLIK) albo nie znaleziono zapisanej karty lub aliasu BLIK. | Odczytaj wpisy `Tpay API response` i `Tpay API request failed:` w logu Magento. |
| Zapisana karta ma wystawcę `undefined` | `cardVendor` nie był jedną z wartości `visa`, `jcb`, `dinersclub`, `maestro`, `amex`, `mastercard`. | Wyślij jedną z tych wartości małymi literami. |
