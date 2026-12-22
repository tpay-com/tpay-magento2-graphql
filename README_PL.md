# Moduł Płatności Tpay obsługujący GraphQL dla Magento 2

### [English version of README](README.md) · [Instrukcja aktualizacji (`1.1.6` → `2.0.0`)](UPGRADE.md)

### Podstawowe informacje

Oficjalny moduł szybkich płatności online za pośrednictwem Tpay na platformie Magento 2 obsługujący GraphQL (sklepy Headless / PWA / aplikacje mobilne).
Moduł jest rozszerzeniem głównego modułu [Tpay dla Magento 2 (`tpay/magento2`)](https://github.com/tpay-com/tpay-magento2-basic). Aby korzystać z płatności Tpay przez Magento 2 GraphQL, należy zainstalować oba moduły: `tpay/magento2` oraz `tpay-com/magento2-graphql`.

### Wymagania

- [Bazowy moduł Tpay dla Magento 2 (`tpay/magento2`) od wersji `3.0.0` (`^3.0`)](https://github.com/tpay-com/tpay-magento2-basic)
- Program Composer na serwerze

### Instalacja modułu przez Composer

1. Pobierz pliki modułu. W głównym folderze Magento wpisz komendę:

   ```bash
   composer require tpay-com/magento2-graphql:^2.0
   ```

2. Włącz moduł i skompiluj wstrzykiwanie zależności:

   ```bash
   php bin/magento module:enable Tpay_Magento2GraphQl
   php bin/magento setup:upgrade
   php bin/magento setup:di:compile
   ```

#### Konfiguracja własnych adresów URL

W konfiguracji modułu (`Sklepy > Konfiguracja > Sprzedaż > Metody płatności > Tpay > GraphQL Settings`) można podać własne adresy `https://` używane wyłącznie dla transakcji inicjowanych w obszarze `graphql` (bez nadpisywania adresów powrotu klasycznego sklepu WWW). W przypadku pozostawienia pustego pola używany jest domyślny adres URL sklepu Magento.

![Konfiguracja adresów w GraphQL](docs/graphql-settings-pl.svg)

- **Success URL** — adres `https://`, na który przekierowywany jest kupujący po poprawnie dokonanej płatności.
- **Error URL** — adres `https://`, na który przekierowywany jest kupujący w przypadku zaniechania transakcji lub błędu płatności.
- **Notification URL** — adres `https://`, na który system Tpay wysyła powiadomienia o statusie transakcji po jej opłaceniu.

### Wsparcie techniczne

W przypadku dodatkowych pytań zapraszamy do kontaktu z Działem Obsługi Klienta Tpay: https://tpay.com/kontakt

### [Changelog](CHANGELOG.MD) · [Instrukcja aktualizacji](UPGRADE.md) · [Schemat GraphQL](etc/schema.graphqls)
