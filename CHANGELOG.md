# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.28.1] - 2026-12-22

### Added
- More PEST test
- Playwright tests

### Fixed
- Typos in ad-edit and event-types views
- Serious security issue in class.User.php and settings.php

## [0.27.3] - 2026-12-21

### Added
- CSRF protection for device activation form
- DeviceMonitoring: device session tracking (activated_by_user_id column added to alarm_device_authorized table)
- Security: revocable "remember me" tokens (user_login_token table added, replaces sha1 permanent_login cookie)
- Email notification in case Device is out of sync with Alarm (device session tracking)
- Brevo API integration for sending emails (replaces PHPMailer)

### Changed
- Shared libs update (moved into separate library)
- Libs update

## [0.26.0] - 2026-12-19

### Changed
- Libs update

## [0.25.2] - 2026-12-06

### Changed
- Libs update
- Legacy API, search, mail-schedule routes removed

### Fixed
- PHP 8.6 deprecation in User constructor
- APP_EMAIL typo

## [0.24.0] - 2026-11-26

### Changed
- Libs update

## [0.23.0] - 2026-11-12

### Changed
- Libs update

## [0.22.0] - 2026-11-03

### Changed
- Libs update

## [0.21.0] - 2026-10-24

### Added
- Manual code entry on device activation page
- Activating user tracking for authorized devices

### Changed
- SQL update required!
- Libs update

## [0.20.2] - 2026-10-11

### Changed
- Libs update

## [0.20.1] - 2026-10-04

### Added
- Device activation from Alarm using login credentials

### Changed
- SQL update required!
- Libs update

## [0.19.1] - 2026-09-27

### Changed
- password hash format
- docs cleanup
- SQL update required!

## [0.18.4] - 2026-09-26

### Changed
- Major libs update: `casbin/casbin` (^4.5), `chillerlan/php-qrcode` (^6.0)
- Synced `class.Ad.php` QR code options and method signature with Alarm project
- Removed unused dependencies: `getbrevo/brevo-php`, `php-imap/php-imap`
- Enforced PHP version limit `~8.2.0` and `platform.php` `8.2.33` for production compatibility

## [0.18.3] - 2026-09-22

### Changed
- Libs update
- settings for Intelephense added to .vscode/settings.json
- more unit test

## [0.18.2] - 2026-09-17

### Changed
- Libs update
- classes merged with Alarm
- classes refactored

## [0.17.0] - 2026-09-06
### Changed
- Libs update

## [0.16.0] - 2026-08-27
### Changed
- Libs update

## [0.15.6] - 2026-07-11
### Added
+ Import log added
- Dashboard data loads refactored

### Changed
- Dashboard view
- CSS for table :hover
- LINT fixes

## [0.14.0] - 2026-07-10
### Added
+ Test Dashboard

## [0.13.3] - 2026-07-10
### Changed
- Libs update
- Security fix
- More UNIT tests
- JmLib bug fixed
- Mobile view fixed

### Added
+ Unit's calendar selection per Terminal

## [0.12.1] - 2026-07-01
### Changed
- Security fix
- More UNIT tests

## [0.12.0] - 2026-06-23
### Changed
- Libs update
- Security fix

## [0.11.0] - 2026-06-12
### Changed
- Libs update
- Unit tests

## [0.10.0] - 2026-06-07
### Added
+ iCal calendar link to Unit
+ new column calendar_url in SQL table unit

## [0.9.0] - 2026-06-03
### Added
+ Dispatch view

### Changed
- class.Dispatch updated

### Fixed
* Pagination load for Dispatches and Units

## [0.8.2] - 2026-05-30
### Added
+ Unit edit
+ PHP Unit tests added
+ Unit vehicles list and edit

### Changed
- Modal improvements

### Fixed
* Error Messages fixed

## [0.7.1] - 2026-05-28
### Changed
- Refactor to JmLib v1.6.1

## [0.7.0] - 2026-05-27
### Changed
- Libs update

## [0.6.0] - 2026-05-15
### Added
+ Ads view
+ Delete of Authorized device

## [0.5.0] - 2026-05-15
### Added
+ Advertisers view and edit
+ Authorized devices view and edit

## [0.4.0] - 2026-05-15
### Changed
- Forms tuning
### Added
+ Event types view and edit
+ Vehicle types view and edit

## [0.3.0] - 2026-05-15
### Changed
- Design change
### Fixed
* Login issues

## [0.2.1] - 2025-12-08
### Changed
- All libs updated to PHP 8.5

## [0.2.0] - 2025-10-03
### Added
+ Alarm page working

## [0.1.0] - 2025-10-01
### Added
+ Email parser into DB
### Changed
- Lib update> Symfony v7.3.4, PHP QRCode v5.0.4

## [0.0.0] - 2025-08-22
### Changed
- 1. build running
### Fixed
* Bug fixed
### Added
+ All libs added
