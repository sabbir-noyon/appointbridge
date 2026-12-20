# AppointBridge

**Service Booking & Management System**

AppointBridge is a single-site WordPress plugin for appointment requests. A business can publish services, assign staff, set working hours and date exceptions, and manage requests from the WordPress administration workspace. Customers choose from available appointments and receive a reference for their pending request.

Built with WordPress, PHP, React, TypeScript, and MySQL or MariaDB using InnoDB.

## Getting started

1. Check the [runtime requirements](docs/compatibility.md), configure verified database TLS for TCP connections, and back up WordPress.
2. Upload the compiled ZIP under **Plugins → Add New Plugin** and activate AppointBridge. Configure the business time zone, booking limits and privacy notice.
3. Create a service and staff member, assign the service, and set weekly hours. Add a dated closure or replacement schedule when necessary.
4. Publish the **AppointBridge Booking** block or `[appointbridge_booking]` shortcode. Open the page as a visitor and verify service discovery and available times.

Use **Bookings** to confirm, reschedule, cancel or close appointments. Use **Customers** to search records and maintain current contact details. [Notifications, privacy and operations](docs/operations.md) covers scheduled mail, reconciliation, contact snapshots, personal-data tools, retention and uninstall behavior.

## Development

- [Build, package and run verification](docs/development.md)
- [REST permissions, request contracts and errors](docs/rest-api.md)
- [Scheduling, transactions and booking verification](docs/booking-engine.md)
- [Storage and data model](docs/storage.md)

Maintained by [Sabbir Noyon](https://www.sabbirnoyon.com). The project is licensed under [GPL-2.0-or-later](LICENSE.txt). See [third-party notices](THIRD-PARTY-NOTICES.txt) for packaged attribution and dependencies supplied by WordPress.
