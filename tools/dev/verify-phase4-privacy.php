<?php
/**
 * Real database verification of bounded privacy workflows and sender fencing.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

use SabbirTechLabs\AppointBridge\Application\Booking\BookingEngine;
use SabbirTechLabs\AppointBridge\Application\Booking\BookingFailure;
use SabbirTechLabs\AppointBridge\Application\Catalog\Catalog;
use SabbirTechLabs\AppointBridge\Application\Notifications\Outbox;
use SabbirTechLabs\AppointBridge\Application\Notifications\OutboxState;
use SabbirTechLabs\AppointBridge\Application\Notifications\TransportResult;
use SabbirTechLabs\AppointBridge\Application\Privacy\Privacy;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Endpoint;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Schema;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;

if (PHP_SAPI !== 'cli' || getenv('APPOINTBRIDGE_ALLOW_FIXTURES') !== '1') {
	exit(2);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';

function privacyConnect(): Connection {
	$host = getenv('AB_BOOKING_DB_HOST');
	$ca = getenv('AB_BOOKING_DB_CA');
	if (!is_string($host) || !preg_match('/\A127\.0\.0\.1:[1-9][0-9]{0,4}\z/D', $host) || !$ca) {
		throw new RuntimeException('A verified TLS loopback fixture is required.');
	}
	return Connection::open(Endpoint::parse($host, $ca), 'appointbridge_dev', 'appointbridge_dev', getenv('AB_BOOKING_DB_PASSWORD') ?: '');
}

function privacyCheck(bool $result, string $label): void {
	if (!$result) {
		throw new RuntimeException($label);
	}
}

function privacyKey(DateTimeImmutable $now): string {
	$hex = str_pad(dechex($now->getTimestamp() * 1000), 12, '0', STR_PAD_LEFT);
	return substr($hex, 0, 8) . '-' . substr($hex, 8) . '-7' . substr(bin2hex(random_bytes(2)), 0, 3) .
		'-8' . substr(bin2hex(random_bytes(2)), 0, 3) . '-' . bin2hex(random_bytes(6));
}

function privacyLastId(Connection $db): string {
	return $db->select('SELECT CAST(LAST_INSERT_ID() AS CHAR) AS id')[0]['id'];
}

function privacyProfile(Connection $db, TableNames $tables, string $email): string {
	$db->execute(
		'INSERT INTO ' . $tables->sql('customers') . ' (name,email,email_key,phone,version,created_utc,updated_utc)' .
		" VALUES ('Synthetic Profile',?,?,NULL,1,'2030-01-01','2030-01-01')",
		[$email, strtolower($email)]
	);
	return privacyLastId($db);
}

function privacySnapshot(Connection $db, TableNames $tables, string $customer, string $email, int $status, ?string $terminal, string $name): string {
	$db->execute(
		'INSERT INTO ' . $tables->sql('bookings') .
		' (public_ref,customer_id,service_id,staff_id,start_utc,end_utc,zone,offset_seconds,service_name,staff_name,duration_minutes,status,version,contact_revision,' .
		' contact_name,contact_email,contact_email_key,contact_phone,privacy_notice_version,acknowledged_utc,created_utc,updated_utc,terminal_utc)' .
		" VALUES (?,?,1,1,'2030-01-31 09:00:00','2030-01-31 09:30:00','UTC',0,'Synthetic Service','Synthetic Staff',30,?,4,1,?,?,?,NULL,1,'2030-01-01','2030-01-01','2030-01-01',?)",
		[random_bytes(16), $customer, $status, $name, $email, strtolower($email), $terminal]
	);
	return privacyLastId($db);
}

function privacyBooking(Connection $db, TableNames $tables, string $id): array {
	return $db->select(
		'SELECT public_ref,customer_id,contact_name,contact_email,contact_email_key,contact_phone,erased_utc,terminal_utc,status,version,contact_revision FROM ' .
		$tables->sql('bookings') . ' WHERE id = CAST(? AS UNSIGNED)',
		[$id]
	)[0];
}

if (($argv[1] ?? '') === 'worker') {
	if (!preg_match('/\Aab4p_[a-f0-9]{12}_\z/D', $argv[2] ?? '')) {
		exit(2);
	}
	$workerDb = privacyConnect();
	try {
		$tableNames = new TableNames($argv[2]);
		$workerClock = new DateTimeImmutable($argv[3]);
		$workerOutbox = new Outbox(new Transactions($workerDb, $tableNames), $tableNames, static fn () => $workerClock);
		$claim = $workerOutbox->claim();
		privacyCheck($claim !== null, 'Independent worker did not claim a fixture job.');
		echo $claim['id'], PHP_EOL;
		flush();
		privacyCheck(trim((string) fgets(STDIN)) === 'arm', 'Missing arm barrier.');
		$armed = $workerOutbox->arm($claim['id'], $claim['token']) !== null;
		echo $armed ? "armed\n" : "fenced\n";
		flush();
		if ($armed) {
			privacyCheck(trim((string) fgets(STDIN)) === 'finish', 'Missing finish barrier.');
			echo $workerOutbox->finish($claim['id'], $claim['token'], TransportResult::Accepted) ? "finished\n" : "fenced\n";
		}
	} finally {
		$workerDb->close();
	}
	exit(0);
}

function privacyRace(string $prefix, DateTimeImmutable $now, callable $verify): void {
	$worker = proc_open(
		[PHP_BINARY, __FILE__, 'worker', $prefix, $now->format('c')],
		[['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
		$pipes,
		null,
		null,
		['bypass_shell' => true]
	);
	privacyCheck(is_resource($worker), 'Could not start the independent privacy worker.');
	try {
		$id = trim((string) fgets($pipes[1]));
		privacyCheck(ctype_digit($id), 'Worker did not reach the committed lease barrier.');
		$verify(
			$id,
			static function (string $action) use ($pipes): string {
				fwrite($pipes[0], $action . PHP_EOL);
				fflush($pipes[0]);
				return trim((string) fgets($pipes[1]));
			}
		);
	} finally {
		foreach ($pipes as $pipe) {
			fclose($pipe);
		}
		$exit = proc_close($worker);
	}
	privacyCheck($exit === 0, 'Independent privacy worker did not exit cleanly.');
}

$db = privacyConnect();
$observer = privacyConnect();
$prefix = 'ab4p_' . bin2hex(random_bytes(6)) . '_';
$tables = new TableNames($prefix);
$schema = new Schema($db, $tables);
$now = new DateTimeImmutable('2030-02-01T08:00:00Z');
$clock = static function () use (&$now): DateTimeImmutable { return $now; };
$installed = false;

try {
	$schema->install();
	$installed = true;
	$tx = new Transactions($db, $tables);
	$observerTx = new Transactions($observer, $tables);
	$privacy = new Privacy($observerTx, $tables, $clock);
	$outbox = new Outbox($tx, $tables, $clock);
	$subject = 'privacy@example.test';
	$other = 'different@example.test';
	$token = random_bytes(16);
	[$protectedBooking, $past, $unrelated, $priorJob] = $tx->write(static function (Connection $db) use ($tables, $subject, $other, $token): array {
		$group = privacyProfile($db, $tables, $subject);
		$otherGroup = privacyProfile($db, $tables, $other);
		$protected = privacySnapshot($db, $tables, $group, $subject, 3, '2030-01-20 08:00:00', 'Synthetic Prior Recipient');
		$db->execute(
			'INSERT INTO ' . $tables->sql('notification_outbox') .
			" (booking_id,booking_version,event_code,contact_revision,revision,state,attempts,lease_token,created_utc,updated_utc) VALUES (?,1,3,1,5,7,1,?,'2030-01-20','2030-01-20')",
			[$protected, $token]
		);
		$job = privacyLastId($db);
		for ($i = 0; $i < 51; $i++) {
			privacySnapshot($db, $tables, $i % 2 === 0 ? $group : $otherGroup, $subject, 3, '2030-01-20 08:00:00', 'Synthetic Snapshot ' . $i);
		}
		return [
			$protected,
			privacySnapshot($db, $tables, $group, $subject, 1, null, 'Synthetic Past Pending'),
			privacySnapshot($db, $tables, $group, $other, 2, null, 'Synthetic Other Snapshot'),
			$job,
		];
	});

	$pageOne = $privacy->exportPage(strtoupper($subject));
	$pageTwo = $privacy->exportPage($subject, 2);
	$pageThree = $privacy->exportPage($subject, 3);
	$ids = array_column(array_merge($pageOne['bookings'], $pageTwo['bookings']), 'id');
	privacyCheck(!$pageOne['done'] && count($pageOne['bookings']) === 50 && $pageOne['customer']['email'] === $subject, 'First export page is incomplete.');
	privacyCheck($pageTwo['done'] && count($pageTwo['bookings']) === 3 && $pageTwo['customer'] === null, 'Second export page is incomplete.');
	privacyCheck($pageThree['done'] && $pageThree['bookings'] === [] && $pageThree['customer'] === null, 'Past-final export repeated data.');
	privacyCheck(count(array_unique($ids)) === 53 && !in_array($unrelated, $ids, true) && $ids === array_map('strval', range(1, 53)), 'Export crossed contact identities or did not use stable primary-key order.');
	privacyCheck(array_column($privacy->exportPage($other)['bookings'], 'id') === [$unrelated], 'Group matching exposed another person’s snapshot.');

	$first = $privacy->erasePage($subject);
	$second = $privacy->erasePage($subject);
	privacyCheck($first['bookings_removed'] === 50 && !$first['done'] && $second['bookings_removed'] === 1 && $second['done'], 'Shrinking erasure did not traverse both bounded pages.');
	privacyCheck($second['retained_bookings'] && $second['retained_notifications'] && $second['retained_customer'] && $second['customers_removed'] === 0, 'Protected records were not reported.');
	privacyCheck(privacyBooking($observer, $tables, $past)['contact_email'] === $subject && privacyBooking($observer, $tables, $unrelated)['contact_email'] === $other, 'Active or unrelated data changed.');
	privacyCheck(privacyBooking($observer, $tables, $protectedBooking)['contact_email'] === $subject, 'An older-version ambiguous sender failed to protect the current snapshot.');
	$outbox->reconcile($priorJob, 5, 'retired', '1', true);
	privacyCheck($privacy->erasePage($subject)['bookings_removed'] === 1, 'Safe reconciliation did not unblock erasure.');
	privacyCheck($privacy->erasePage($subject)['bookings_removed'] === 0, 'Repeated erasure modified already anonymized rows.');
	privacyCheck(!$outbox->finish($priorJob, $token, TransportResult::Accepted), 'A stale sender finalized after erasure.');
	privacyCheck((int) $db->select('SELECT COUNT(*) AS count FROM ' . $tables->sql('outbox_resolutions'))[0]['count'] === 0, 'Outbox reconciliation audit survived eligible erasure.');
	echo "B06 multi-page export, independent grouping, first-eligible erasure and old-revision notifier protection passed.\n";

	$catalog = new Catalog($tx, $tables, $clock);
	$catalog->updatePolicy(['mail_template_mask' => 4, 'retention_days' => 10]);
	$service = $catalog->createService(['name' => 'Synthetic Service', 'duration_minutes' => 30]);
	$staff = $catalog->createStaff(['name' => 'Synthetic Staff', 'service_ids' => [$service]]);
	$catalog->replaceWeekly($staff, array_fill(1, 7, [['start_minute' => 540, 'end_minute' => 720]]));
	$engine = new BookingEngine($tx, $tables, $clock);
	$cancel = static function (string $email) use ($db, $tables, $engine, $service, $staff, $clock): array {
		$key = privacyKey($clock());
		$request = ['service_id' => $service, 'staff_id' => $staff, 'start_utc' => '2030-02-02T09:00:00Z',
			'name' => 'Synthetic Visitor', 'email' => $email, 'privacy_acknowledged' => true, 'privacy_notice_version' => 1];
		$receipt = $engine->create($request, $key, null, '1');
		$id = $db->select('SELECT CAST(id AS CHAR) AS id FROM ' . $tables->sql('bookings') . ' WHERE public_ref = ?', [hex2bin($receipt['reference'])])[0]['id'];
		$engine->transition($id, 1, 'cancelled', '1');
		return [$id, $request, $key, $receipt];
	};

	$armedEmail = 'armed@example.test';
	[$armedId, $request, $key, $receipt] = $cancel($armedEmail);
	privacyCheck($engine->create($request, $key, null, '1')['reference'] === $receipt['reference'], 'Fixture did not replay the original receipt.');
	privacyRace($prefix, $now, static function (string $job, callable $barrier) use ($privacy, $outbox, $armedEmail, &$now): void {
		privacyCheck($barrier('arm') === 'armed', 'Worker did not win the arm order.');
		$armed = $privacy->erasePage($armedEmail);
		privacyCheck($armed['retained_notifications'] && $armed['bookings_removed'] === 0, 'Erasure raced through an armed send.');
		$now = $now->modify('+6 minutes');
		$outbox->recoverExpired();
		$ambiguous = $outbox->page('0', 50, 'ambiguous')['items'];
		privacyCheck(array_column($ambiguous, 'id') === [$job] && $privacy->erasePage($armedEmail)['retained_notifications'], 'Expiry rearmed or erased an ambiguous send.');
		privacyCheck($barrier('finish') === 'finished', 'The current token could not resolve the ambiguous attempt.');
	});
	privacyCheck($privacy->erasePage($armedEmail)['bookings_removed'] === 1, 'Resolved sender did not allow erasure.');
	$anonymized = privacyBooking($observer, $tables, $armedId);
	privacyCheck($anonymized['public_ref'] === null && $anonymized['contact_email'] === null && $anonymized['customer_id'] === null &&
		$anonymized['terminal_utc'] !== null && (int) $anonymized['status'] === 3, 'Erasure failed to remove identifying data or preserve terminal status.');
	$tombstone = $db->select('SELECT tombstone,booking_id,fingerprint,receipt_ref,receipt_created_utc,expires_utc FROM ' . $tables->sql('booking_requests'))[0];
	privacyCheck((int) $tombstone['tombstone'] === 1 && $tombstone['booking_id'] === null && $tombstone['fingerprint'] === null &&
		$tombstone['receipt_ref'] === null && $tombstone['receipt_created_utc'] === null && $tombstone['expires_utc'] !== null, 'Replay tombstone retained identifying or receipt data.');
	try {
		$engine->create($request, $key, null, '1');
		throw new RuntimeException('An erased replay created or disclosed a booking.');
	} catch (BookingFailure $failure) {
		privacyCheck($failure->reason === 'replay_unavailable', 'An erased replay returned the wrong result.');
	}

	$firstErase = 'erase-first@example.test';
	$cancel($firstErase);
	privacyRace($prefix, $now, static function (string $job, callable $barrier) use ($privacy, $firstErase): void {
		privacyCheck($job !== '' && $privacy->erasePage($firstErase)['bookings_removed'] === 1, 'Leased but unarmed sender blocked erasure.');
		privacyCheck($barrier('arm') === 'fenced', 'An obsolete lease obtained erased recipient data.');
	});
	echo "B06 independent arm-first and erasure-first workers, expiry ambiguity, resolved send and replay tombstones passed.\n";

	[$old, $young, $held, $oldProfile] = $tx->write(static function (Connection $db) use ($tables): array {
		$oldProfile = privacyProfile($db, $tables, 'old@example.test');
		$youngProfile = privacyProfile($db, $tables, 'young@example.test');
		$heldProfile = privacyProfile($db, $tables, 'held@example.test');
		$old = privacySnapshot($db, $tables, $oldProfile, 'old@example.test', 3, '2030-01-22 08:06:00', 'Synthetic Retention Boundary');
		$young = privacySnapshot($db, $tables, $youngProfile, 'young@example.test', 3, '2030-01-22 08:06:01', 'Synthetic Not Due');
		$held = privacySnapshot($db, $tables, $heldProfile, 'held@example.test', 3, '2030-01-20 08:00:00', 'Synthetic Armed');
		$db->execute(
			'INSERT INTO ' . $tables->sql('notification_outbox') .
			" (booking_id,booking_version,event_code,contact_revision,revision,state,attempts,created_utc,updated_utc) VALUES (?,1,3,1,1,3,1,'2030-01-20','2030-01-20')",
			[$held]
		);
		return [$old, $young, $held, $oldProfile];
	});
	$retention = $privacy->retentionPage();
	privacyCheck($retention === ['bookings_removed' => 1, 'customers_removed' => 1, 'done' => true], 'Retention did not use its configured terminal cutoff.');
	privacyCheck(privacyBooking($observer, $tables, $old)['contact_email'] === null &&
		privacyBooking($observer, $tables, $young)['contact_email'] !== null &&
		privacyBooking($observer, $tables, $held)['contact_email'] !== null &&
		privacyBooking($observer, $tables, $past)['contact_email'] !== null, 'Retention erased protected or too-young data.');
	privacyCheck($db->select('SELECT 1 FROM ' . $tables->sql('customers') . ' WHERE id = CAST(? AS UNSIGNED)', [$oldProfile]) === [], 'Retention left a now-orphaned profile.');
	privacyCheck($privacy->retentionPage() === ['bookings_removed' => 0, 'customers_removed' => 0, 'done' => true], 'Repeated retention was not a no-op.');
	echo "B06 configured terminal cutoff, preserved younger/active/armed rows, and orphan cleanup passed.\n";
	echo 'Privacy verification passed on ' . $db->select('SELECT VERSION() AS version')[0]['version'], PHP_EOL;
} finally {
	try {
		if ($installed) {
			// Every worker has been joined and this isolated fixture never calls transport.
			$tx->write(static fn (Connection $db): int => $db->execute(
				'UPDATE ' . $tables->sql('notification_outbox') .
				' SET state = ?, lease_token = NULL, lease_expires_utc = NULL WHERE state IN (?, ?)',
				[OutboxState::Retired->value, OutboxState::Armed->value, OutboxState::Ambiguous->value]
			));
		}
		$schema->purge();
	} finally {
		$observer->close();
		$db->close();
	}
}
