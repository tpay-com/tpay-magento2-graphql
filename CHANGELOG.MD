# Changelog
All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.0.0]

This is a major release with backward-incompatible changes. Read [UPGRADE.md](UPGRADE.md) before updating.

## [1.1.6]

### Added

- Bump magento2basic version require

## [1.1.5]

### Added

- Blik alias payment

## [1.1.4]
### Fixed
- Fix storeId passthru for UrlOverride plugin
 
## [1.1.2]
### Added
- Configurable URLs for customer success and failure URL
- Configurable URL for notification custom path

## [1.1.1]
### Fixed
- Fixed group and channel selecting to create transaction in Tpay API

## [1.1.0]
### Added
- Support for channel id and group id in PaymentMethodInput in field tpay
### Fixed
- Problems with accept_tos field, it was moved to tpay.accept_tos so it breaks compability

## [1.0.0]
### Added
- Initial release
