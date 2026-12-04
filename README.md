# AppointBridge

AppointBridge is a standalone WordPress service booking and management plugin. The core engine provides guarded appointment booking, business-local scheduling, and idempotent requests over InnoDB. The WordPress REST API supports public booking and administrative workflows. Booking and administration screens are planned for later stages.

See [development setup](docs/development.md) and the [compatibility matrix](docs/compatibility.md) for runtime requirements and verification commands.

The [database design](docs/storage.md) describes session ownership, upgrade recovery and data retention during uninstall.

See the [core booking engine](docs/booking-engine.md) for application contracts and real-database verification.

See the [REST API reference](docs/rest-api.md) for routes, permissions, request contracts and retry behavior.
