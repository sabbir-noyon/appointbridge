=== AppointBridge ===
Tags: appointments, booking, services
Requires at least: 6.9
Requires PHP: 8.3
Tested up to: 7.1
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Foundation for managing services, staff schedules and appointment bookings in WordPress.

== Description ==

This development version installs the database foundation and grants AppointBridge capabilities to administrators. It requires a single-site installation, 64-bit PHP with mysqli and a supported InnoDB database. For direct TCP, configure a trusted database CA through APPOINTBRIDGE_DB_CA_FILE before activation. An explicitly configured local Unix socket is also supported subject to the host's database configuration.

Deactivation preserves data. Uninstall also preserves data unless the appointbridge_purge_on_uninstall option was explicitly enabled.

== Changelog ==

= 0.1.0 =
* Foundation for activation, repeatable migrations, capability ownership and guarded storage.
