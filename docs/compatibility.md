# Compatibility

## Runtime targets

AppointBridge targets single-site WordPress 6.9 or later, 64-bit PHP with mysqli, and either MariaDB 10.11 LTS or MySQL 8.4 LTS using InnoDB. PHP 8.3 is the installation minimum. PHP 8.5 is the current verified development line. Deploy a maintained WordPress release. Version 6.9.12 is a minimum compatibility fixture. [WordPress server requirements](https://wordpress.org/about/requirements/) · [PHP support dates](https://www.php.net/supported-versions.php) · [MariaDB maintenance](https://mariadb.org/about/) · [MySQL 8.4 release notes](https://dev.mysql.com/doc/relnotes/mysql/8.4/en/)

| Lane | WordPress | PHP | Database | Verification evidence |
| --- | --- | --- | --- | --- |
| Minimum | 6.9.12 | 8.3.37 | MariaDB 10.11.20 | Exact ZIP installation, Foundation, real REST, two theme types, browser operations and pagination, local notification receipt and uninstall variants passed. |
| Maintained WordPress | 7.2 | 8.5.13 | MySQL 8.4.13 (vendor package update 8.4.13.1) | Same exact-package coverage as the minimum lane. |
| LocalWP | 7.2 | 8.3.37 | MySQL 8.4.0 | Exact RC 2 ZIP, administration and guest booking, confirmation, local mail, TLS 1.3 and unrelated-CA rejection, and persistence after restart. |
| Foundation reference | 7.1.5 | 8.5.13 | MariaDB 10.11.20 and MySQL 8.4.13 | Lifecycle, guarded storage and verified TLS. |
| Alternate PHP | 7.2 | 8.4.28 | MySQL 8.4.13 | ZIP install, activation, real REST, guest booking, both theme types, scheduled notification callback, retain/delete/reinstall and opt-in purge passed. |

Both hosted Linux WordPress lanes run lifecycle checks and the standalone booking regression against disposable InnoDB containers over verified TLS. The booking regression covers independent-session intake races, competing catalog and booking writes, and scheduling boundaries. The hosted baseline qualified RC 1 on WordPress 6.9.12 with MariaDB and 7.1.5 with MySQL. RC 2 qualification in the table above uses local fixtures. [Verified hosted RC 1 baseline](https://github.com/sabbir-noyon/appointbridge/actions/runs/48322108332) · [Foundation workflow](../.github/workflows/foundation.yml)

The core booking suite passed on native Windows with PHP 8.3.37 and 8.5.13 against MariaDB 10.11.20 and MySQL 8.4.13. The separate real-engine fault suite verifies write rejection and rollback, lock handling, and recovery after a lost commit acknowledgment. It uses the native Windows fixtures and passed on both engines. [Booking verification guide](booking-engine.md)

## Database connections

Use PHP mysqli with mysqlnd, one writable primary and InnoDB. Direct TCP requires TLS 1.2 or later and a certificate that matches the configured endpoint. The Windows fixtures verified IP SAN authentication and rejection of unrelated CAs. Explicit local Unix socket syntax and IPv6 endpoints have unit coverage. Live socket and IPv6 checks are pending. WordPress multisite, routed database drop-ins and read-only endpoints are outside the initial scope.

See the [WordPress release archive](https://wordpress.org/download/releases/) for the currently maintained line. PHP 8.6 has no runtime qualification in this matrix. Its official Windows 8.6.0 binary requires a newer Visual C++ runtime than the verification host has. See the [official PHP Windows downloads](https://www.php.net/downloads.php?os=windows&version=8.6).

## Development tooling

The native fixtures use Composer 2.11.3, Node 24.23.0 with npm 11.21.3, WP-CLI 2.12.0, Mailpit 1.24.1 and Plugin Check 2.2.0. Development dependencies in `composer.lock` include PHPUnit 12.5.45, PHPCS 3.13.6, WPCS 3.4.1 and PHPCompatibilityWP 2.1.3. See [development setup](development.md) for contributor checks and the fixture sources.
