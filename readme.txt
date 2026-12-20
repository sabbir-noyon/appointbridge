=== AppointBridge ===
Tags: appointments, booking, services
Requires at least: 6.9
Requires PHP: 8.3
Tested up to: 7.2
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Manage services, schedules and appointment requests in WordPress.

== Description ==

AppointBridge provides an administration workspace for bookings, services, staff schedules, customers and business settings. Visitors can request an appointment through the AppointBridge Booking block or the [appointbridge_booking] shortcode. A booking receipt acknowledges the request. The business confirms appointments separately.

The installed plugin requires single-site WordPress, 64-bit PHP with mysqli, and a supported MySQL or MariaDB database using InnoDB. For direct TCP database access, configure a trusted database CA through APPOINTBRIDGE_DB_CA_FILE before activation.

== Installation ==

1. Install and activate the compiled AppointBridge package.
2. Open AppointBridge in WordPress administration to configure your business time zone, services, staff assignments and working hours.
3. Publish a WordPress privacy policy page, select it in Settings → Privacy and review the AppointBridge privacy notice version before taking bookings.
4. Add the AppointBridge Booking block or use [appointbridge_booking] on a page.

== Frequently Asked Questions ==

= How do customers request appointments? =

Visitors choose a service, an eligible staff member and an available time. They provide contact details, acknowledge the privacy notice and submit a request. The reference on the receipt identifies the pending request. Confirm or manage requests under AppointBridge → Bookings.

= How do notifications run? =

Use the Notifications screen to configure preparation and review activity. A functioning WP-Cron scheduler and WordPress mail transport are required. Transport acceptance means the mail service accepted the message. Review an unknown outcome before attempting to send again.

= Where do I manage contact data? =

Correct a customer's current profile under Customers, or correct an eligible booking's separate contact snapshot from its detail view. Use the native WordPress personal data export and erasure tools. Active bookings and unresolved sends can retain records until they are eligible for erasure. Review retention in Business Settings.

= What happens when the plugin is removed? =

Deactivation and standard uninstall preserve plugin data. An administrator with permission to delete plugins can opt into removing AppointBridge data during uninstall. Booking notifications use WordPress mail and WP-Cron. The workspace reports mail transport acceptance, failures and unknown outcomes.

== Changelog ==

= 0.1.0 =
* Appointment management workspace and public booking through a native block and shortcode.
* Guarded booking, repeatable migrations, capability-based access and idempotent receipts.
* Durable notification activity, booking contact correction and native personal-data tools.
