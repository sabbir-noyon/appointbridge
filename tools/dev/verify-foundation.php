<?php
/**
 * Run with WP-CLI eval-file on a disposable WordPress fixture.
 *
 * @package AppointBridge
 */

use SabbirTechLabs\AppointBridge\Capabilities;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\DatabaseException;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Lifecycle;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Schema;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\SchemaDefinition;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\ServiceRepository;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\SettingsRepository;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;

if (!class_exists('WP_CLI') || 'local' !== wp_get_environment_type() || '1' !== getenv('APPOINTBRIDGE_ALLOW_FIXTURES')) {
	exit(2);
}

$verify = static function (bool $condition, string $label): void {
	if (!$condition) {
		throw new RuntimeException($label);
	}
};

$verify(class_exists(Lifecycle::class), 'Activate AppointBridge before executing its fixture checks.');
$verify(
	get_role('administrator')->has_cap(Capabilities::MANAGE_BOOKINGS)
	&& get_role('administrator')->has_cap(Capabilities::VIEW_CUSTOMERS)
	&& !get_role('subscriber')->has_cap(Capabilities::MANAGE_BOOKINGS),
	'Unexpected AppointBridge capability grants.'
);

$connection = Connection::fromWordPress();
$observer = Connection::fromWordPress();
$fixture = new TableNames('abtest_' . bin2hex(random_bytes(5)) . '_');
$schema = new Schema($connection, $fixture);
$gate = $fixture->sql('schema_gate');
try {
	$collision = $fixture->sql('services');
	$connection->execute('CREATE TABLE ' . $collision . ' (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB');
	try {
		foreach (['install', 'purge'] as $operation) {
			try {
				$schema->$operation();
				throw new LogicException('Operation accepted an occupied namespace without a gate.');
			} catch (RuntimeException $exception) {
				$verify('AppointBridge table namespace is occupied without a schema gate.' === $exception->getMessage(), 'Unexpected ownership failure.');
			}
		}
		$verify([] === $connection->select('SELECT id FROM ' . $collision), 'The occupied fixture table was removed.');
	} finally {
		$connection->execute('DROP TABLE ' . $collision);
	}
	$schema->install();
	$authority = new Transactions($connection, $fixture);
	$settings = new SettingsRepository($authority, $fixture);
	$services = new ServiceRepository($authority, $fixture);
	$verify('UTC' === $settings->bookingPolicy()['zone'], 'Fixture policy incorrect.');

	try {
		$authority->write(
			static function (Connection $session) use ($fixture): void {
				$session->execute(
					'INSERT INTO ' . $fixture->sql('services') .
					' (name, description, duration_minutes, active, created_utc, updated_utc)' .
					' VALUES (?, ?, 45, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
					['Fictional Consultation', 'Fixture']
				);
				throw new LogicException('Fixture rollback');
			}
		);
		throw new RuntimeException('Fixture transaction succeeded unexpectedly.');
	} catch (LogicException $exception) {
		$verify('Fixture rollback' === $exception->getMessage(), 'Unexpected rollback path.');
	}
	$verify([] === $services->activePage(), 'Fixture SQL was not rolled back.');

	$sessionId = $connection->select('SELECT CONNECTION_ID() AS id')[0]['id'];
	$verify($sessionId !== $observer->select('SELECT CONNECTION_ID() AS id')[0]['id'], 'Fixture sessions are not independent.');
	$serviceTable = $fixture->sql('services');
	$authority->write(
		static function (Connection $session) use ($observer, $verify, $sessionId, $serviceTable): void {
			$verify($sessionId === $session->select('SELECT CONNECTION_ID() AS id')[0]['id'], 'Writer session changed.');
			$session->execute('SAVEPOINT fixture_service');
			$session->execute(
				'INSERT INTO ' . $serviceTable .
				' (name, description, duration_minutes, active, created_utc, updated_utc) VALUES (?, ?, 45, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
				['Fictional Consultation', 'Savepoint fixture']
			);
			$verify([] === $observer->select('SELECT id FROM ' . $serviceTable), 'Observer saw uncommitted data.');
			$session->execute('ROLLBACK TO SAVEPOINT fixture_service');
			$session->execute('RELEASE SAVEPOINT fixture_service');
		}
	);
	$verify([] === $services->activePage(), 'Savepoint rollback failed.');

	$authority->read(
		static function () use ($observer, $fixture, $verify): void {
			try {
				(new Schema($observer, $fixture))->install();
				throw new LogicException('Migration drained an active reader incorrectly.');
			} catch (DatabaseException $exception) {
				$verify(1205 === $exception->getCode(), 'Unexpected reader/migration lock result.');
			}
		}
	);
	$verify('UTC' === $settings->bookingPolicy()['zone'], 'Failed migration affected the existing schema.');

	foreach ([['maintenance', 1], ['schema_version', 0]] as [$field, $value]) {
		$connection->execute('UPDATE ' . $gate . ' SET ' . $field . ' = ? WHERE id = 1', [$value]);
		foreach (['read', 'write'] as $operation) {
			try {
				$authority->$operation(static function (): void {
					throw new LogicException('Operation reached business SQL.');
				});
				throw new LogicException('Operation admitted unexpectedly.');
			} catch (RuntimeException $exception) {
				$verify('The AppointBridge schema is not ready.' === $exception->getMessage(), 'Unexpected admission failure.');
			}
		}
		$schema->install();
		$verify('UTC' === $settings->bookingPolicy()['zone'], 'Interrupted migration did not become ready.');
	}

	$connection->execute('UPDATE ' . $gate . ' SET maintenance = 1, migration_step = 3 WHERE id = 1');
	$schema->install();
	$state = $connection->select('SELECT schema_version, maintenance, migration_step FROM ' . $gate . ' WHERE id = 1')[0];
	$verify((int) $state['schema_version'] === SchemaDefinition::VERSION && (int) $state['maintenance'] === 0, 'Repeat migration did not recover.');
	$verify((int) $state['migration_step'] === count(TableNames::SUFFIXES), 'Migration did not verify all tables.');

	$connection->execute('ALTER TABLE ' . $serviceTable . ' ENGINE=MyISAM');
	try {
		try {
			$schema->install();
			throw new LogicException('A non-InnoDB fixture table was accepted.');
		} catch (RuntimeException $failure) {
			$verify(str_contains($failure->getMessage(), 'unexpected owner, engine or collation'), 'Unexpected engine rejection.');
		}
		$verify(1 === (int) $connection->select('SELECT maintenance FROM ' . $gate . ' WHERE id=1')[0]['maintenance'], 'Rejected storage engine left admission open.');
	} finally {
		$connection->execute('ALTER TABLE ' . $serviceTable . ' ENGINE=InnoDB');
		$schema->install();
	}
} finally {
	$schema->purge();
	try {
		$verify([] === $connection->select(
			'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
			[$fixture->raw('schema_gate')]
		), 'Fixture purge left the gate behind.');
	} finally {
		$observer->close();
		$connection->close();
	}
}

WP_CLI::success('Capabilities, install, repeat/resume, rollback, read/write admission, unsupported-engine rejection, projections and fixture purge passed.');
