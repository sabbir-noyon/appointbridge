<?php
/**
 * Exercise the Phase 4 schema upgrade on an isolated real database.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Endpoint;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\MaintenanceException;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Schema;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\SchemaDefinition;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;

if (PHP_SAPI !== 'cli' || getenv('APPOINTBRIDGE_ALLOW_FIXTURES') !== '1') {
	exit(2);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';

function migrationConnect(): Connection {
	$host = getenv('AB_BOOKING_DB_HOST');
	$ca = getenv('AB_BOOKING_DB_CA');
	if (!is_string($host) || !preg_match('/\A127\.0\.0\.1:[1-9][0-9]{0,4}\z/D', $host) || !$ca) {
		throw new RuntimeException('A verified TLS loopback fixture is required.');
	}
	return Connection::open(Endpoint::parse($host, $ca), 'appointbridge_dev', 'appointbridge_dev', getenv('AB_BOOKING_DB_PASSWORD') ?: '');
}

function migrationCheck(bool $result, string $label): void {
	if (!$result) {
		throw new RuntimeException($label);
	}
}

function migrationHasTable(Connection $db, TableNames $tables, string $suffix): bool {
	return (bool) $db->select(
		'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
		[$tables->raw($suffix)]
	);
}

function migrationIndexes(Connection $db, TableNames $tables): array {
	$rows = $db->select(
		'SELECT INDEX_NAME AS name, COLUMN_NAME AS column_name FROM information_schema.STATISTICS' .
		' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX',
		[$tables->raw('bookings')]
	);
	$indexes = [];
	foreach ($rows as $row) {
		$indexes[$row['name']][] = $row['column_name'];
	}
	return $indexes;
}

function migrationGate(Connection $db, TableNames $tables): array {
	$row = $db->select(
		'SELECT owner,schema_version,target_version,maintenance,migration_step FROM ' . $tables->sql('schema_gate') . ' WHERE id = 1'
	)[0];
	migrationCheck($row['owner'] === SchemaDefinition::OWNER, 'Disposable schema ownership marker changed.');
	return array_map('intval', array_slice($row, 1));
}

function migrationBlocked(Transactions $transactions): void {
	foreach (['read', 'write'] as $operation) {
		try {
			$transactions->$operation(static function (): never {
				throw new LogicException('Business callback entered under a stale schema gate.');
			});
			throw new LogicException('Stale schema operation did not fail.');
		} catch (MaintenanceException) {
			// An independent application session observed the durable gate.
		}
	}
}

function migrationStates(Connection $db, TableNames $tables): array {
	$states = $db->select('SELECT state,COUNT(*) AS total FROM ' . $tables->sql('notification_outbox') . ' GROUP BY state ORDER BY state');
	return array_combine(array_column($states, 'state'), array_map('intval', array_column($states, 'total')));
}

function migrationSeedLegacy(Connection $db, TableNames $tables): void {
	$db->execute(
		'INSERT INTO ' . $tables->sql('customers') . ' (name,email,email_key,version,created_utc,updated_utc)' .
		" VALUES ('Synthetic Migration Profile','migration@example.test','migration@example.test',1,'2030-01-01','2030-01-01')"
	);
	$digits = '(SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4' .
		' UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
	$numbers = '(SELECT a.n + b.n * 10 + c.n * 100 AS n FROM ' . $digits . ' a' .
		' CROSS JOIN ' . $digits . ' b CROSS JOIN ' . $digits . ' c) seed';
	for ($start = 1; $start <= 5001; $start += 250) {
		$size = min(250, 5002 - $start);
		$count = $db->execute(
			'INSERT INTO ' . $tables->sql('bookings') .
			' (public_ref,customer_id,service_id,staff_id,start_utc,end_utc,zone,offset_seconds,service_name,staff_name,duration_minutes,' .
			' status,version,contact_revision,contact_name,contact_email,contact_email_key,privacy_notice_version,acknowledged_utc,created_utc,updated_utc,terminal_utc)' .
			" SELECT UNHEX(LPAD(HEX(? + n),32,'0')),1,1,1,'2030-01-05 09:00:00','2030-01-05 09:30:00','UTC',0,'Synthetic Service','Synthetic Staff',30," .
			" 3,1,1,'Synthetic Migration Contact','migration@example.test','migration@example.test',1,'2030-01-01','2030-01-01','2030-01-02','2030-01-02' FROM " .
			$numbers . ' WHERE n < ? ORDER BY n',
			[$start, $size]
		);
		migrationCheck($count === $size, 'Could not create the legacy booking batch.');
	}
	$after = '0';
	do {
		// INSERT SELECT may reserve ranges of auto-increment values on either engine.
		$ids = $db->select('SELECT CAST(b.id AS CHAR) AS id FROM ' . $tables->sql('bookings') .
			' b WHERE b.id > CAST(? AS UNSIGNED) ORDER BY b.id LIMIT 250', [$after]);
		if (!$ids) {
			break;
		}
		$last = $ids[array_key_last($ids)]['id'];
		$count = $db->execute(
			'INSERT INTO ' . $tables->sql('notification_outbox') .
			' (booking_id,booking_version,event_code,contact_revision,revision,state,attempts,next_attempt_utc,lease_token,lease_expires_utc,created_utc,updated_utc)' .
			" SELECT id,1,3,1,1,IF(id=1,2,1),0,'2030-01-02',IF(id=1,UNHEX(REPEAT('aa',16)),NULL),IF(id=1,'2030-01-02',NULL)," .
			" '2030-01-02','2030-01-02' FROM " . $tables->sql('bookings') . ' WHERE id > CAST(? AS UNSIGNED) AND id <= CAST(? AS UNSIGNED) ORDER BY id',
			[$after, $last]
		);
		migrationCheck($count === count($ids), 'Could not create the legacy outbox batch.');
		$after = $last;
	} while (count($ids) === 250);
	$db->execute('UPDATE ' . $tables->sql('mutation_guard') . ' SET retention_days = 73 WHERE id = 1');
}

$db = migrationConnect();
$observer = migrationConnect();
$prefix = 'ab4m_' . bin2hex(random_bytes(6)) . '_';
$tables = new TableNames($prefix);
$schema = new Schema($db, $tables);
$gate = $tables->sql('schema_gate');
$outbox = $tables->sql('notification_outbox');
$transactions = new Transactions($observer, $tables);

try {
	$schema->install();
	$v2Indexes = migrationIndexes($observer, $tables);
	migrationCheck($v2Indexes['retention_due'] === ['erased_utc', 'terminal_utc', 'id'], 'Clean install lacks the retention index.');

	// Accepted 87829f7 v1 has the identical columns and existing indexes
	// except for the v2 retention index and reconciliation table.
	$db->execute('ALTER TABLE ' . $tables->sql('bookings') . ' DROP INDEX retention_due');
	$db->execute('DROP TABLE ' . $tables->sql('outbox_resolutions'));
	$db->execute('UPDATE ' . $gate . ' SET schema_version=1,target_version=1,migration_step=15 WHERE id=1');
	$v1Indexes = $v2Indexes;
	unset($v1Indexes['retention_due']);
	migrationCheck(migrationIndexes($observer, $tables) === $v1Indexes && !migrationHasTable($observer, $tables, 'outbox_resolutions'), 'The disposable fixture does not have the legacy indexes and tables.');
	migrationCheck(migrationGate($observer, $tables) === ['schema_version'=>1, 'target_version'=>1, 'maintenance'=>0, 'migration_step'=>15], 'The legacy gate was reconstructed incorrectly.');
	migrationBlocked($transactions);
	migrationSeedLegacy($db, $tables);
	migrationCheck(migrationStates($observer, $tables) === [1 => 5000, 2 => 1], 'Legacy delivery states were not seeded.');
	$booking = $observer->select('SELECT * FROM ' . $tables->sql('bookings') . ' WHERE id = 1')[0];
	$policy = $observer->select('SELECT * FROM ' . $tables->sql('mutation_guard') . ' WHERE id = 1')[0];

	try {
		$schema->install();
		throw new LogicException('Expected migration to stop at the historical queue batch ceiling.');
	} catch (RuntimeException $failure) {
		migrationCheck($failure->getMessage() === 'AppointBridge has more historical notification rows to migrate.', 'Migration did not stop at the controlled batch interruption.');
	}
	$interrupted = migrationGate($observer, $tables);
	migrationCheck($interrupted === ['schema_version'=>1, 'target_version'=>2, 'maintenance'=>1, 'migration_step'=>16], 'Interrupted migration did not preserve the expected durable gate.');
	migrationCheck(migrationHasTable($observer, $tables, 'outbox_resolutions') && migrationIndexes($observer, $tables) === $v2Indexes, 'Completed DDL was not durable across the interruption.');
	migrationCheck(migrationStates($observer, $tables) === [1 => 1, 4 => 5000], 'Interrupted migration did not preserve exactly ten committed batches.');
	migrationBlocked($transactions);

	$schema->install();
	$ready = ['schema_version'=>2, 'target_version'=>2, 'maintenance'=>0, 'migration_step'=>16];
	migrationCheck(migrationGate($observer, $tables) === $ready && migrationStates($observer, $tables) === [4 => 5001], 'Migration could not resume into a fully suppressed, admitted state.');
	migrationCheck((int) $transactions->read(static fn (Connection $conn): array => $conn->select('SELECT COUNT(*) AS total FROM ' . $tables->sql('bookings')))[0]['total'] === 5001, 'The resumed schema did not admit the original bookings.');
	migrationCheck($observer->select('SELECT * FROM ' . $tables->sql('bookings') . ' WHERE id = 1')[0] === $booking &&
		$observer->select('SELECT * FROM ' . $tables->sql('mutation_guard') . ' WHERE id = 1')[0] === $policy, 'Migration changed booking data, guarded settings or the replay key.');
	$count = (int) $observer->select('SELECT COUNT(*) AS total FROM ' . $outbox .
		' WHERE state=4 AND revision=2 AND next_attempt_utc IS NULL AND lease_token IS NULL AND lease_expires_utc IS NULL AND resolved_utc IS NOT NULL')[0]['total'];
	migrationCheck($count === 5001, 'Historical jobs were not suppressed once with their fences cleared.');
	echo "v1 shape, durable DDL and batch interruption, fail-closed admissions and v2 resumption passed.\n";

	$transactions->write(static fn (Connection $conn): int => $conn->execute(
		'INSERT INTO ' . $outbox . ' (booking_id,booking_version,event_code,contact_revision,revision,state,attempts,next_attempt_utc,created_utc,updated_utc)' .
		" VALUES (1,2,3,1,1,1,0,'2030-01-10','2030-01-10','2030-01-10')"
	));
	$schema->install();
	$schema->install();
	migrationCheck(migrationGate($observer, $tables) === $ready && migrationStates($observer, $tables) === [1 => 1, 4 => 5001], 'Repeated installation suppressed a new-generation queued job.');
	foreach ([3, 7] as $state) {
		$transactions->write(static fn (Connection $conn): int => $conn->execute(
			'UPDATE ' . $outbox . ' SET state=? WHERE booking_id=1 AND booking_version=2',
			[$state]
		));
		try {
			$schema->purge();
			throw new LogicException('Purge proceeded with a protected synthetic transport.');
		} catch (RuntimeException $failure) {
			migrationCheck($failure->getMessage() === 'Resolve in-flight or ambiguous notifications before purging AppointBridge data.', 'Protected purge failed unexpectedly.');
		}
		migrationCheck(migrationGate($observer, $tables) === $ready && migrationHasTable($observer, $tables, 'outbox_resolutions'), 'Refused purge closed admission or dropped owned data.');
		migrationCheck($transactions->write(static fn (): bool => true), 'The gate blocked normal writers after purge refusal.');
	}
	echo 'Repeat v2 installation and purge fences for armed and ambiguous states passed on ' .
		$db->select('SELECT VERSION() AS version')[0]['version'], PHP_EOL;
} finally {
	$cleanup = migrationConnect();
	try {
		if (migrationHasTable($observer, $tables, 'notification_outbox')) {
			// Only this disposable prefix contains the synthetic transport states set above. No sender was launched.
			migrationGate($cleanup, $tables);
			$cleanup->execute('UPDATE ' . $outbox . ' SET state=8 WHERE state IN (3,7)');
		}
		(new Schema($cleanup, $tables))->purge();
		foreach (TableNames::SUFFIXES as $suffix) {
			migrationCheck(!migrationHasTable($observer, $tables, $suffix), 'A disposable migration fixture table survived teardown.');
		}
		echo "Disposable migration schema removed.\n";
	} finally {
		$cleanup->close();
		$observer->close();
		$db->close();
	}
}
