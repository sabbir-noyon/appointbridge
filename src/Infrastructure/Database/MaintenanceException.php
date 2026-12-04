<?php
/**
 * A request reached an unavailable or incompatible schema gate.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

namespace SabbirTechLabs\AppointBridge\Infrastructure\Database;

final class MaintenanceException extends \RuntimeException {}
