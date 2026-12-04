# Compatibility

## Runtime targets

AppointBridge targets 64-bit PHP 8.3 or later, single-site WordPress 6.9 or later, and either MariaDB 10.11 LTS or MySQL 8.4 LTS using InnoDB. PHP 8.5 is recommended for current development. Deploy a maintained WordPress release. Version 6.9.12 is a minimum compatibility fixture. [WordPress server requirements](https://wordpress.org/about/requirements/) · [PHP support dates](https://www.php.net/supported-versions.php)

| Lane | WordPress | PHP | Database | Foundation evidence |
| --- | --- | --- | --- | --- |
| Minimum | 6.9.12 | 8.3.37 | MariaDB 10.11.20 | Activation, guarded storage and repeat/resume fixture passed. |
| Development | 7.1.5 | 8.5.13 | MariaDB 10.11.20 | Lifecycle fixture, verified TLS, public/admin access and synthetic local mail passed. |
| Alternate engine | 7.1.5 | 8.5.13 | MySQL 8.4.13 (vendor package update 8.4.13.1) | Lifecycle, default uninstall retention, opt-in purge and verified TLS passed. |
| Alternate PHP | 7.1.5 | 8.4 | MariaDB 10.11 | Pending. |

Both Linux WordPress lanes run lifecycle checks and the standalone booking regression against their disposable InnoDB container over verified TLS. The booking regression covers independent-session intake races, competing catalog and booking writes, and scheduling boundaries. Hosted execution of this addition is pending. [Foundation workflow](../.github/workflows/foundation.yml)

The core booking suite passed on native Windows with PHP 8.3.37 and 8.5.13 against MariaDB 10.11.20 and MySQL 8.4.13. The separate real-engine fault suite verifies write rejection and rollback, lock handling, and recovery after a lost commit acknowledgment. It uses the native Windows fixtures and passed on both engines. [Booking verification guide](booking-engine.md)

## Database connections

Use PHP mysqli with mysqlnd, one writable primary and InnoDB. Direct TCP requires TLS 1.2 or later and a certificate that matches the configured endpoint. The Windows fixtures verified IP SAN authentication and rejection of unrelated CAs. Explicit local Unix socket syntax and IPv6 endpoints have unit coverage. Live socket and IPv6 checks are pending. WordPress multisite, routed database drop-ins and read-only endpoints are outside the initial scope.

## Development tooling

The native fixtures use Composer 2.11.3, Node 24.23.0 with npm 11.21.3, WP-CLI 2.12.0, Mailpit 1.24.1 and Plugin Check 2.2.0. Development dependencies in `composer.lock` include PHPUnit 12.5.45, PHPCS 3.13.6, WPCS 3.4.1 and PHPCompatibilityWP 2.1.3. See [development setup](development.md) for contributor checks and the fixture sources.
