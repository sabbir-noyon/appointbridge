<?php
/**
 * HTTP assertions against an isolated WordPress REST fixture.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Endpoint;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;

if (PHP_SAPI !== 'cli' || getenv('APPOINTBRIDGE_ALLOW_FIXTURES') !== '1') {
	exit(2);
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';
$base = getenv('AB_REST_URL');
$prefix = getenv('AB_REST_PREFIX');
$endpoint = getenv('AB_REST_DB_HOST');
if (!preg_match('~\Ahttp://127\.0\.0\.1:[1-9][0-9]{0,4}\z~D', (string)$base)
	|| !preg_match('/\Aabrest_[a-f0-9]{12}_\z/D', (string)$prefix)
	|| !in_array($endpoint, ['127.0.0.1:18431', '127.0.0.1:18435'], true)) {
	throw new RuntimeException('Invalid isolated HTTP fixture configuration.');
}

function restVerify(bool $condition, string $label): void {
	if (!$condition) {
		throw new RuntimeException($label);
	}
}

function restKey(): string {
	$timestamp = str_pad(dechex(time() * 1000), 12, '0', STR_PAD_LEFT);
	$random = bin2hex(random_bytes(9));
	return substr($timestamp, 0, 8) . '-' . substr($timestamp, 8) . '-7' . substr($random, 0, 3)
		. '-8' . substr($random, 3, 3) . '-' . substr($random, 6);
}

final class FixtureHttp {
	private array $identities;

	public function __construct(private readonly string $base) {
		$this->identities = json_decode((string)getenv('AB_REST_SESSION'), true, 16, JSON_THROW_ON_ERROR);
	}

	public function request(
		int $expected, string $method, string $route, array|string|null $body = null,
		?string $identity = null, array $query = [], array $extraHeaders = [],
		bool $pretty = false, ?string $code = null, ?string $target = null, string $namespace = '/appointbridge/v1'
	): array {
		$base = $target ?? $this->base;
		$path = $namespace . $route;
		$url = $pretty ? $base . '/wp-json' . $path . '?' . http_build_query($query)
			: $base . '/?' . http_build_query(['rest_route' => $path] + $query);
		$ch = curl_init($url);
		$headers = ['Accept: application/json'];
		if ($identity !== null) {
			$handle = explode('-', $identity)[0];
			$auth = $this->identities[$handle];
			$headers[] = 'Cookie: ' . $auth['cookie'];
			if (!str_ends_with($identity, '-missing')) {
				$headers[] = 'X-WP-Nonce: ' . (str_ends_with($identity, '-invalid') ? 'invalid-fixture-nonce' : $auth['nonce']);
			}
		}
		if ($body !== null && !array_filter($extraHeaders, static fn ($value) => str_starts_with(strtolower($value), 'content-type:'))) {
			$headers[] = 'Content-Type: application/json';
		}
		$responseHeaders = [];
		curl_setopt_array($ch, [
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_HTTPHEADER => array_merge($headers, $extraHeaders),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => 20,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_NOPROXY => '127.0.0.1',
			CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
				if (str_contains($line, ':')) {
					[$header, $value] = explode(':', $line, 2);
					$responseHeaders[strtolower(trim($header))] = trim($value);
				}
				return strlen($line);
			},
		]);
		if ($body !== null) {
			curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR));
		}
		$response = curl_exec($ch);
		$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		unset($ch);
		$data = is_string($response) ? json_decode($response, true) : null;
		$actualCode = is_array($data) && is_string($data['code'] ?? null) && preg_match('/\A[a-z0-9_]{1,80}\z/D', $data['code']) ? $data['code'] : '';
		$label = "$method $route expected $expected, got $status $actualCode";
		restVerify($expected === $status && is_array($data), $label);
		restVerify(str_contains($responseHeaders['cache-control'] ?? '', 'no-store'), "$method $route missing no-store");
		restVerify($code === null || $actualCode === $code, "$label instead of $code");
		if ($status === 429 || ($status === 503 && str_starts_with($actualCode, 'appointbridge_'))) {
			restVerify(ctype_digit($responseHeaders['retry-after'] ?? ''), "$label missing Retry-After");
		}
		if ($status >= 400) {
			restVerify(!preg_match('/SQLSTATE|SELECT |password|mysqli|Stack trace|fixture-visitor@example.test/i', (string)$response), 'Unsafe error details in ' . $label);
		}
		return $data;
	}
}

function restProcessEnvironment(array $values = []): array {
	foreach (['SystemRoot', 'TEMP', 'TMP', 'PATH'] as $name) {
		$value = getenv($name);
		if (is_string($value)) {
			$values[$name] = $value;
		}
	}
	return $values;
}

function restStartProcess(array $command, array $environment): array {
	$process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $environment, ['bypass_shell' => true]);
	restVerify(is_resource($process), 'Could not start an isolated fixture process.');
	fclose($pipes[0]);
	return [$process, $pipes[1], $pipes[2]];
}

function restStopProcess(array $child): void {
	[$process, $output, $error] = $child;
	if (proc_get_status($process)['running']) {
		proc_terminate($process);
	}
	fclose($output);
	fclose($error);
	proc_close($process);
}

function restStartServer(string $relayHost, string $prefix): array {
	$socket = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
	restVerify(is_resource($socket), 'Could not reserve a loopback HTTP fixture port.');
	try {
		$host = stream_socket_get_name($socket, false);
		restVerify(is_string($host), 'Could not determine the loopback HTTP fixture address.');
	} finally {
		fclose($socket);
	}
	$environment = restProcessEnvironment(['AB_REST_PLUGIN_DB_HOST' => $relayHost]);
	foreach (['APPOINTBRIDGE_ALLOW_FIXTURES', 'AB_REST_URL', 'AB_REST_SITE_PATH', 'AB_REST_ROUTER', 'AB_REST_PREFIX', 'AB_REST_OWNER',
		'AB_REST_DB_HOST', 'AB_REST_DB_CA', 'AB_REST_DB_PASSWORD'] as $name) {
		$environment[$name] = (string) getenv($name);
	}
	$server = restStartProcess([PHP_BINARY, '-d', 'zend.exception_ignore_args=1', '-S', $host, '-t',
		$environment['AB_REST_SITE_PATH'], $environment['AB_REST_ROUTER']], $environment);
	$url = 'http://' . $host;
	try {
		$probe = curl_init($url . '/__appointbridge_fixture_' . $prefix);
		curl_setopt_array($probe, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 300, CURLOPT_NOPROXY => '127.0.0.1']);
		$deadline = hrtime(true) + 5000000000;
		do {
			if (curl_exec($probe) === $prefix) {
				return [$server, $url];
			}
			usleep(50000);
		} while (proc_get_status($server[0])['running'] && hrtime(true) < $deadline);
		throw new RuntimeException('The second isolated HTTP fixture worker did not become ready.');
	} catch (Throwable $failure) {
		restStopProcess($server);
		throw $failure;
	}
}

function restBookingCounts(Connection $db, TableNames $tables): array {
	$counts = [];
	foreach (['bookings', 'booking_requests', 'booking_slots', 'booking_events', 'notification_outbox'] as $table) {
		$counts[] = (int) $db->select('SELECT COUNT(*) AS total FROM ' . $tables->sql($table))[0]['total'];
	}
	return $counts;
}

function restVerifyLostCommit(FixtureHttp $http, Connection $db, TableNames $tables, string $endpoint, string $prefix, array $payload): void {
	$root = dirname(__DIR__, 2);
	$node = $root . '/.appointbridge-dev/node/node-v24.23.0-win-x64/node.exe';
	$script = $root . '/tests/integration/Fault/commit-relay.mjs';
	$port = substr($endpoint, strlen('127.0.0.1:'));
	$relay = restStartProcess([$node, $script, $port, 'lose-commit-ack'], restProcessEnvironment());
	$server = null;
	$intent = ['Idempotency-Key: ' . restKey()];
	$before = restBookingCounts($db, $tables);
	try {
		$ready = fgets($relay[1]);
		restVerify(is_string($ready) && preg_match('/\AREADY ([1-9][0-9]{0,4})\s*\z/D', $ready, $match) === 1, 'The existing commit relay did not announce a loopback endpoint.');
		[$server, $faultUrl] = restStartServer('127.0.0.1:' . $match[1], $prefix);
		$failure = $http->request(503, 'POST', '/bookings', $payload, extraHeaders: $intent, code: 'appointbridge_outcome_unknown', target: $faultUrl);
		restVerify(array_keys($failure) === ['code', 'message', 'data'], 'The unknown-outcome response exposed unexpected fields.');
		restVerify(trim((string) fgets($relay[1])) === 'COMMIT_OK_SUPPRESSED', 'The relay did not observe the upstream commit acknowledgment.');
	} finally {
		if (null !== $server) {
			restStopProcess($server);
		}
		restStopProcess($relay);
	}

	$durable = restBookingCounts($db, $tables);
	restVerify($durable === array_map(static fn (int $count, int $increase): int => $count + $increase, $before, [1, 1, 2, 1, 1]),
		'The independent database observer saw the wrong durable booking row set after the lost acknowledgment.');
	$receipt = $http->request(200, 'POST', '/bookings', $payload, extraHeaders: $intent);
	$booking = $db->select(
		'SELECT b.public_ref, r.receipt_ref, r.receipt_created_utc FROM ' . $tables->sql('bookings') . ' b INNER JOIN ' . $tables->sql('booking_requests') .
		' r ON r.booking_id = b.id WHERE b.public_ref = ?',
		[hex2bin($receipt['reference'])]
	);
	restVerify(count($booking) === 1 && $booking[0]['receipt_ref'] === $booking[0]['public_ref']
		&& str_replace(' ', 'T', $booking[0]['receipt_created_utc']) . 'Z' === $receipt['received_at']
		&& $durable === restBookingCounts($db, $tables), 'Same-key HTTP recovery did not return the original durable receipt.');
	echo "PASS real HTTP lost commit acknowledgment, safe outcome_unknown, and exact same-key recovery.\n";
}

function restVerifyBookingRace(Connection $db, TableNames $tables, string $base, string $prefix, string $endpoint, array $payload): void {
	[$server, $workerUrl] = restStartServer('', $prefix);
	$multi = curl_multi_init();
	$requests = [];
	$observer = null;
	try {
		$observer = Connection::open(
			Endpoint::parse($endpoint, (string) getenv('AB_REST_DB_CA')),
			'appointbridge_dev',
			'appointbridge_dev',
			(string) getenv('AB_REST_DB_PASSWORD')
		);
		$before = restBookingCounts($observer, $tables);
		foreach ([$base, $workerUrl] as $url) {
			$request = curl_init($url . '/?rest_route=%2Fappointbridge%2Fv1%2Fbookings');
			$requests[] = $request;
			curl_setopt_array($request, [
				CURLOPT_POST => true,
				CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
				CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Idempotency-Key: ' . restKey()],
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT => 8,
				CURLOPT_NOPROXY => '127.0.0.1',
			]);
			restVerify(curl_multi_add_handle($multi, $request) === CURLM_OK, 'Could not queue a competing HTTP request.');
		}

		$db->begin();
		try {
			$guard = $tables->sql('mutation_guard');
			$db->select('SELECT id FROM ' . $guard . ' WHERE id = 1 FOR UPDATE');
			$deadline = hrtime(true) + 2000000000;
			do {
				restVerify(curl_multi_exec($multi, $running) === CURLM_OK, 'Concurrent HTTP requests failed.');
				$queued = array_filter($observer->select('SHOW FULL PROCESSLIST'), static function (array $session) use ($guard): bool {
					$sql = $session['Info'] ?? '';
					return str_contains($sql, $guard) && str_contains($sql, 'FOR UPDATE');
				});
				// The active holder is idle after acquiring its lock.
				if (count($queued) === 2) {
					break;
				}
				usleep(10000);
			} while (2 === $running && hrtime(true) < $deadline);
			restVerify(count($queued) === 2, 'Did not observe two independent HTTP workers queued at the mutation guard.');
			$db->commit();
		} catch (Throwable $failure) {
			$db->rollback();
			throw $failure;
		}
		do {
			restVerify(curl_multi_exec($multi, $running) === CURLM_OK, 'Could not finish competing HTTP requests.');
			if ($running > 0) {
				curl_multi_select($multi, 0.1);
			}
		} while ($running > 0);

		$statuses = [];
		foreach ($requests as $request) {
			$status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
			$statuses[] = $status;
			$body = json_decode((string) curl_multi_getcontent($request), true, 8, JSON_THROW_ON_ERROR);
			restVerify(is_array($body) && (
				(201 === $status && array_keys($body) === ['reference', 'received_at', 'status'])
				|| (409 === $status && ($body['code'] ?? '') === 'appointbridge_slot_unavailable')
			), 'A competing HTTP request returned an unexpected response.');
		}
		sort($statuses);
		restVerify($statuses === [201, 409] && restBookingCounts($observer, $tables) ===
			array_map(static fn (int $count, int $increase): int => $count + $increase, $before, [1, 1, 2, 1, 1]),
			'The competing HTTP workers did not leave exactly one durable booking row set.');
	} finally {
		foreach ($requests as $request) {
			curl_multi_remove_handle($multi, $request);
		}
		unset($multi);
		$observer?->close();
		restStopProcess($server);
	}
	echo "PASS two independent HTTP workers queued at the same guard, one booking committed, and one slot conflict.\n";
}

$http = new FixtureHttp($base);
$admin = 'admin';
$day = gmdate('Y-m-d', time() + 3 * 86400);
$api = static fn (int $status, string $method, string $path, array|string|null $body = null, ?string $identity = 'admin', array $query = []): array =>
	$http->request($status, $method, $path, $body, $identity, $query);

$api(401, 'GET', '/admin/services', null, null);
$api(401, 'GET', '/admin/services', null, 'admin-missing');
$api(403, 'GET', '/admin/services', null, 'admin-invalid');
$api(403, 'GET', '/admin/services', null, 'none');
$api(403, 'GET', '/admin/customers/1', null, 'bookings');
$api(403, 'GET', '/admin/bookings/1', null, 'customers');
$api(401, 'GET', '/admin/notifications', null, null);
$api(403, 'GET', '/admin/notifications', null, 'customers');
$api(403, 'POST', '/admin/notifications/1/reconcile', ['expected_revision' => 1, 'outcome' => 'retired', 'sender_ended' => true], 'bookings');
$http->request(403, 'GET', '/admin/settings', null, 'admin', extraHeaders: ['Origin: https://fixture.example.test'], code: 'appointbridge_forbidden_origin');
$api(200, 'PATCH', '/admin/settings', ['create_ip_limit' => 30, 'create_site_limit' => 60, 'create_email_limit' => 20, 'read_ip_limit' => 120, 'notice_minutes' => 0]);
$api(200, 'PATCH', '/admin/settings', ['business_name' => 'Synthetic Appointment Office']);
$api(400, 'PATCH', '/admin/settings', ['business_name' => 'Other Fixture Name', 'notice_minutes' => 30]);
$settings = $api(200, 'GET', '/admin/settings');
restVerify($settings['business_name'] === 'Synthetic Appointment Office' && !array_key_exists('hmac_key', $settings), 'Invalid settings projection.');

$service = $api(201, 'POST', '/admin/services', ['name' => 'Synthetic Consultation', 'duration_minutes' => 30])['id'];
$hidden = $api(201, 'POST', '/admin/services', ['name' => 'Hidden Service', 'duration_minutes' => 30, 'active' => false])['id'];
$staff = $api(201, 'POST', '/admin/staff', ['name' => 'Synthetic Staff', 'service_ids' => [$service]])['id'];
$secondStaff = $api(201, 'POST', '/admin/staff', ['name' => 'Other Staff', 'service_ids' => [$service]])['id'];
$windows = [['start_minute' => 540, 'end_minute' => 1020]];
$week = (object)array_fill(1, 7, $windows);
foreach ([$staff, $secondStaff] as $id) {
	$api(200, 'PATCH', "/admin/staff/$id/schedule", ['weekly' => $week]);
}
$api(200, 'PATCH', "/admin/staff/$staff/schedule", ['date' => $day, 'windows' => []]);
$closed = $api(200, 'GET', "/admin/staff/$staff/schedule", null, $admin, ['from' => $day, 'to' => $day]);
restVerify($closed['overrides'][0]['mode'] === 'closed', 'Dated closure not projected.');
$api(200, 'DELETE', "/admin/staff/$staff/schedule/$day");

$context = $api(200, 'GET', '/booking-context', null, null);
restVerify($context['zone'] === 'UTC' && $context['today'] === gmdate('Y-m-d') && $context['last_date'] >= $day && $context['notice_minutes'] === 0, 'Invalid authoritative booking context.');
restVerify($context['privacy_notice_version'] === 1 && str_starts_with($context['privacy_url'], $base . '/'), 'Published privacy notice is missing.');
$api(200, 'GET', '/admin/bookings/context', null, 'bookings');
$api(403, 'GET', '/admin/bookings/context', null, 'customers');
$public = $api(200, 'GET', '/services', null, null);
$pretty = $http->request(200, 'GET', '/services', pretty: true);
restVerify($public === $pretty && array_column($public['items'], 'id') === [$service], 'Public service visibility or pretty routing failed.');
$mixedCase = $http->request(200, 'GET', '/services', namespace: '/AppointBridge/V1');
restVerify($mixedCase === $public, 'Mixed-case REST namespace returned a different public projection.');
$http->request(403, 'GET', '/admin/services', identity: 'none', pretty: true, namespace: '/AppointBridge/V1');
$staffPage = $api(200, 'GET', '/staff', null, null, ['service_id' => $service, 'per_page' => '1']);
restVerify($staffPage['next_cursor'] === $staff, 'Staff pagination failed.');
$dayQuery = ['service_id' => $service, 'staff_id' => $staff, 'date' => $day];
$availability = $api(200, 'GET', '/availability', null, null, $dayQuery);
restVerify($availability['slots'][0]['start_utc'] === $day . 'T09:00:00Z' && $availability['privacy_notice_version'] === 1, 'Initial availability failed.');
$api(400, 'GET', '/availability', null, null, ['service_id' => '0', 'staff_id' => $staff, 'date' => $day]);
$api(400, 'GET', '/availability', null, null, array_replace($dayQuery, ['date' => '2030-02-30']));
$api(400, 'GET', '/staff', null, null, ['service_id' => '0' . $service]);
$api(400, 'GET', '/services', null, null, ['per_page' => '51']);
$api(400, 'GET', '/services', null, null, ['unknown' => 'x']);

$expectedCatalog = [$service];
for ($index = 0; $index < 11; ++$index) {
	$expectedCatalog[] = $api(201, 'POST', '/admin/services', ['name' => "Synthetic Catalog $index", 'duration_minutes' => 30])['id'];
}
foreach (['/services' => null, '/admin/services' => 'admin'] as $path => $identity) {
	$actual = [];
	$query = ['per_page' => '4'] + (null === $identity ? [] : ['active' => '1']);
	for ($page = 0; $page < 4; ++$page) {
		$catalog = $api(200, 'GET', $path, null, $identity, $query);
		$actual = array_merge($actual, array_column($catalog['items'], 'id'));
		if (null === $catalog['next_cursor']) {
			break;
		}
		$query['cursor'] = $catalog['next_cursor'];
	}
	restVerify($actual === $expectedCatalog, 'Catalog cursor skipped or reordered numeric IDs across a digit boundary.');
}

$assignmentIds = [$expectedCatalog[1], $expectedCatalog[array_key_last($expectedCatalog)]];
restVerify(strcmp($assignmentIds[0], $assignmentIds[1]) > 0, 'Staff assignment fixture must cross a numeric digit boundary.');
$assignmentStaff = $api(201, 'POST', '/admin/staff', [
	'name' => 'Synthetic Assignment Ordering',
	'service_ids' => array_reverse($assignmentIds),
])['id'];
$assignmentPage = $api(200, 'GET', '/admin/staff', null, $admin, ['cursor' => $secondStaff, 'per_page' => '1']);
restVerify(
	array_column($assignmentPage['items'], 'id') === [$assignmentStaff] &&
	$assignmentPage['items'][0]['service_ids'] === $assignmentIds,
	'Admin staff page did not return that staff member’s assignments in numeric service ID order.'
);

$payload = [
	'service_id' => $service, 'staff_id' => $staff, 'start_utc' => $day . 'T09:00:00Z',
	'name' => 'Synthetic Visitor', 'email' => 'fixture-visitor@example.test',
	'phone' => '000-1234', 'privacy_acknowledged' => true, 'privacy_notice_version' => 1,
];
$key = restKey();
$intent = ['Idempotency-Key: ' . $key];
$http->request(400, 'POST', '/bookings', '{"name":', extraHeaders: $intent, code: 'appointbridge_invalid_input');
$http->request(413, 'POST', '/bookings', str_repeat('x', 16385), extraHeaders: $intent, code: 'appointbridge_request_too_large');
$http->request(415, 'POST', '/bookings', 'hello', extraHeaders: ['Content-Type: text/plain'], code: 'appointbridge_unsupported_media_type');
$http->request(400, 'POST', '/bookings', array_merge($payload, ['unknown' => true]), extraHeaders: $intent);
$http->request(400, 'POST', '/bookings', substr(json_encode($payload, JSON_THROW_ON_ERROR), 0, -1) . ',"name":"Duplicate"}', extraHeaders: $intent);
$http->request(400, 'POST', '/bookings', $payload, query: ['staff_id' => $secondStaff], extraHeaders: $intent);
$http->request(400, 'POST', '/bookings', array_replace($payload, ['start_utc' => $day . 'T09:05:00Z']), extraHeaders: $intent);
$receipt = $http->request(201, 'POST', '/bookings', $payload, extraHeaders: $intent, pretty: true);
restVerify(array_keys($receipt) === ['reference','received_at','status'] && $receipt['status'] === 'pending', 'Unsafe or invalid receipt.');
restVerify($receipt === $http->request(200, 'POST', '/bookings', $payload, extraHeaders: $intent), 'Same-key HTTP receipt changed.');
$http->request(409, 'POST', '/bookings', array_replace($payload, ['name' => 'Different Fixture Name']), extraHeaders: $intent, code: 'appointbridge_idempotency_mismatch');
$http->request(409, 'POST', '/bookings', array_replace($payload, ['start_utc' => $day . 'T09:15:00Z']), extraHeaders: ['Idempotency-Key: ' . restKey()], code: 'appointbridge_slot_unavailable');
$http->request(409, 'POST', '/bookings', array_replace($payload, ['start_utc' => $day . 'T09:15:00Z', 'email' => 'not-in-fixture@example.test']), extraHeaders: ['Idempotency-Key: ' . restKey()], code: 'appointbridge_slot_unavailable');
$available = $api(200, 'GET', '/availability', null, null, $dayQuery);
restVerify($available['slots'][0]['start_utc'] === $day . 'T09:30:00Z', 'Occupied time remained available.');

$list = $api(200, 'GET', '/admin/bookings', null, 'bookings', ['reference' => $receipt['reference']]);
restVerify(count($list['items']) === 1 && !array_key_exists('contact', $list['items'][0]), 'Booking list disclosed contacts.');
$id = $list['items'][0]['id'];
$move = ['staff_id' => $staff, 'date' => $day, 'expected_version' => '1'];
$ownSlots = $api(200, 'GET', "/admin/bookings/$id/availability", null, 'bookings', $move);
restVerify($ownSlots['slots'][0]['start_utc'] === $payload['start_utc'], 'Move options did not preserve the booking’s own capacity.');
$api(403, 'GET', "/admin/bookings/$id/availability", null, 'customers', $move);
$api(409, 'GET', "/admin/bookings/$id/availability", null, 'bookings', array_replace($move, ['expected_version' => '2']));
restVerify([] === $api(200, 'GET', '/admin/bookings', null, 'bookings', ['pending' => 'stale'])['items'], 'Fresh reservation is marked stale.');
$api(400, 'GET', '/admin/bookings', null, 'bookings', ['pending' => 'invalid']);
$redacted = $api(200, 'GET', "/admin/bookings/$id", null, 'bookings');
restVerify(!array_key_exists('contact', $redacted) && !str_contains(json_encode($redacted), $payload['email']), 'Scoped booking reader received a contact.');
$details = $api(200, 'GET', "/admin/bookings/$id");
$customerId = $details['contact']['customer_id'];
restVerify($details['contact']['email'] === $payload['email'], 'Authorized contact projection failed.');
$api(400, 'GET', "/admin/bookings/$id", null, 'bookings', ['id' => '1']);
$api(404, 'GET', '/admin/bookings/9999999999', null, 'bookings');
$api(403, 'GET', "/admin/customers/$customerId", null, 'bookings');
$api(403, 'PATCH', "/admin/customers/$customerId", ['expected_version' => 1, 'name' => 'Unauthorized'], 'customers');
$customer = $api(200, 'GET', "/admin/customers/$customerId", null, 'customers');
restVerify($customer['email'] === $payload['email'], 'Customer-reader capability failed.');
$search = $api(200, 'POST', '/admin/customers/search', ['email' => $payload['email']], 'customers');
restVerify($search['items'][0]['id'] === $customerId, 'Protected customer search failed.');
$api(200, 'PATCH', "/admin/customers/$customerId", ['expected_version' => 1, 'name' => 'Corrected Customer']);
$api(409, 'PATCH', "/admin/customers/$customerId", ['expected_version' => 1, 'name' => 'Stale Customer']);
restVerify($api(200, 'GET', "/admin/bookings/$id")['contact']['name'] === $payload['name'], 'Customer update rewrote a booking snapshot.');

$correction = ['expected_version' => 1, 'name' => 'Corrected Booking Contact', 'email' => 'corrected-booking@example.test', 'phone' => null];
$api(403, 'PATCH', "/admin/bookings/$id/contact", $correction, 'bookings');
$api(403, 'PATCH', "/admin/bookings/$id/contact", $correction, 'customers');
$api(403, 'PATCH', "/admin/bookings/$id/contact", $correction, 'admin-invalid');
$api(400, 'PATCH', "/admin/bookings/$id/contact", $correction + ['customer_id' => $customerId]);
$api(400, 'PATCH', "/admin/bookings/$id/contact", array_replace($correction, ['email' => "header@example.test\r\nBcc: other@example.test"]));
$api(404, 'PATCH', '/admin/bookings/9999999999/contact', $correction);
$corrected = $api(200, 'PATCH', "/admin/bookings/$id/contact", $correction);
restVerify($corrected === ['id' => $id, 'version' => 2], 'Contact correction exposed contact data or failed versioning.');
$api(409, 'PATCH', "/admin/bookings/$id/contact", $correction);
$changed = $api(200, 'GET', "/admin/bookings/$id");
restVerify($changed['contact']['email'] === $correction['email'] && $changed['contact']['customer_id'] === $customerId
	&& $changed['events'][0]['event'] === 'contact_changed', 'Booking snapshot, group link or audit event is incorrect.');
restVerify($api(200, 'GET', "/admin/customers/$customerId")['email'] === $payload['email'], 'Snapshot correction rewrote the customer profile.');
restVerify($receipt === $http->request(200, 'POST', '/bookings', $payload, extraHeaders: $intent), 'Snapshot correction changed the immutable receipt.');
$jobs = $api(200, 'GET', '/admin/notifications', null, 'bookings', ['state' => 'suppressed']);
restVerify(count($jobs['items']) === 1 && $jobs['items'][0]['booking_id'] === $id && $jobs['items'][0]['event'] === 'receipt'
	&& !str_contains(json_encode($jobs), $payload['email']) && !array_key_exists('lease_token', $jobs['items'][0]), 'Correction failed to suppress the original receipt or redaction failed.');
restVerify([] === $api(200, 'GET', '/admin/notifications', null, 'bookings', ['state' => 'queued'])['items'], 'Snapshot correction queued unintended mail.');

$api(200, 'POST', "/admin/bookings/$id/transition", ['expected_version' => 2, 'status' => 'confirmed'], 'bookings');
$api(409, 'POST', "/admin/bookings/$id/transition", ['expected_version' => 1, 'status' => 'cancelled'], 'bookings');
$api(200, 'POST', "/admin/bookings/$id/reschedule", ['expected_version' => 3, 'staff_id' => $secondStaff, 'start_utc' => $day . 'T10:30:00Z'], 'bookings');
$api(409, 'POST', "/admin/bookings/$id/transition", ['expected_version' => 4, 'status' => 'completed'], 'bookings');
$api(200, 'POST', "/admin/bookings/$id/transition", ['expected_version' => 4, 'status' => 'cancelled'], 'bookings');
$dashboard = $api(200, 'GET', '/admin/dashboard', null, 'bookings', ['from' => $day, 'to' => $day]);
restVerify(isset($dashboard['counts'], $dashboard['upcoming']) && !str_contains(json_encode($dashboard), $payload['email']), 'Dashboard projection exposed contacts.');

$db = Connection::open(Endpoint::parse($endpoint, (string)getenv('AB_REST_DB_CA')), 'appointbridge_dev', 'appointbridge_dev', (string)getenv('AB_REST_DB_PASSWORD'));
$tables = new TableNames($prefix);
$tx = new Transactions($db, $tables);
try {
	foreach (['completed', 'no_show'] as $index => $final) {
		$onBehalf = array_replace($payload, ['start_utc' => $day . 'T1' . ($index + 2) . ':00:00Z']);
		$new = $http->request(201, 'POST', '/admin/bookings', $onBehalf, 'bookings', extraHeaders: ['Idempotency-Key: ' . restKey()]);
		$newId = $api(200, 'GET', '/admin/bookings', null, 'bookings', ['reference' => $new['reference']])['items'][0]['id'];
		$api(200, 'POST', "/admin/bookings/$newId/transition", ['expected_version' => 1, 'status' => 'confirmed'], 'bookings');
		$tx->write(static function (Connection $session) use ($tables, $newId): void {
			$session->execute('UPDATE ' . $tables->sql('bookings') . ' SET start_utc=DATE_SUB(start_utc, INTERVAL 10 DAY), end_utc=DATE_SUB(end_utc, INTERVAL 10 DAY) WHERE id=CAST(? AS UNSIGNED)', [$newId]);
			$session->execute('UPDATE ' . $tables->sql('booking_slots') . ' SET slot_start_utc=DATE_SUB(slot_start_utc, INTERVAL 10 DAY) WHERE booking_id=CAST(? AS UNSIGNED)', [$newId]);
		});
		$api(409, 'PATCH', "/admin/bookings/$newId/contact", array_replace($correction, ['expected_version' => 2]));
		$result = $api(200, 'POST', "/admin/bookings/$newId/transition", ['expected_version' => 2, 'status' => $final], 'bookings');
		restVerify($result['status'] === $final, 'Historical fixture transition returned the wrong status.');
	}

	$api(200, 'PATCH', '/admin/settings', ['create_ip_limit' => 1]);
	$http->request(429, 'POST', '/bookings', array_replace($payload, ['start_utc' => $day . 'T14:00:00Z']), extraHeaders: ['Idempotency-Key: ' . restKey()], code: 'appointbridge_rate_limited');
	$http->request(429, 'POST', '/bookings', array_replace($payload, ['start_utc' => $day . 'T14:00:00Z', 'email' => 'unrelated-guest@example.test']), extraHeaders: [
		'Idempotency-Key: ' . restKey(),
		'X-Forwarded-For: 192.0.2.11',
		'X-Real-IP: 198.51.100.13',
		'Forwarded: for=203.0.113.17',
	], code: 'appointbridge_rate_limited');
	restVerify($receipt === $http->request(200, 'POST', '/bookings', $payload, extraHeaders: $intent), 'New-intent quota blocked an existing replay.');
	$api(200, 'PATCH', '/admin/settings', ['create_ip_limit' => 30]);

	$gate = $tables->sql('schema_gate');
	$db->execute('UPDATE ' . $gate . ' SET maintenance=1 WHERE id=1');
	try {
		$http->request(503, 'GET', '/services', code: 'appointbridge_maintenance');
		$http->request(503, 'POST', '/bookings', $payload, extraHeaders: $intent, code: 'appointbridge_maintenance');
	} finally {
		$db->execute('UPDATE ' . $gate . ' SET maintenance=0 WHERE id=1');
	}
	$api(200, 'GET', '/services', null, null);
	$wpOptions = '`' . $prefix . 'options`';
	$notice = $db->select("SELECT option_value FROM $wpOptions WHERE option_name = 'wp_page_for_privacy_policy'")[0]['option_value'];
	$db->execute("UPDATE $wpOptions SET option_value = '0' WHERE option_name = 'wp_page_for_privacy_policy'");
	try {
		restVerify(null === $api(200, 'GET', '/booking-context', null, null)['privacy_url'], 'Missing privacy notice was not reported.');
		$http->request(503, 'POST', '/bookings', array_replace($payload, ['start_utc' => $day . 'T14:00:00Z']), extraHeaders: ['Idempotency-Key: ' . restKey()], code: 'appointbridge_notice_unavailable');
		restVerify($receipt === $http->request(200, 'POST', '/bookings', $payload, extraHeaders: $intent), 'Removing the notice prevented committed replay.');
	} finally {
		$db->execute("UPDATE $wpOptions SET option_value = ? WHERE option_name = 'wp_page_for_privacy_policy'", [$notice]);
	}
	restVerifyLostCommit($http, $db, $tables, $endpoint, $prefix, array_replace($payload, ['start_utc' => $day . 'T15:00:00Z']));
	restVerifyBookingRace($db, $tables, $base, $prefix, $endpoint, array_replace($payload, ['start_utc' => $day . 'T16:00:00Z']));
	$api(409, 'PATCH', '/admin/settings', ['zone' => 'America/New_York']);
	restVerify($api(200, 'GET', '/admin/settings')['zone'] === 'UTC', 'Protected zone changed while future bookings existed.');
	$api(200, 'PATCH', '/admin/settings', ['privacy_notice_version' => 2]);
	restVerify($api(200, 'GET', '/booking-context', null, null)['privacy_notice_version'] === 2, 'Current notice version was not published.');
	$beforeRejection = restBookingCounts($db, $tables);
	$http->request(409, 'POST', '/bookings', array_replace($payload, ['start_utc' => $day . 'T14:00:00Z']), extraHeaders: ['Idempotency-Key: ' . restKey()], code: 'appointbridge_policy_conflict');
	restVerify($receipt === $http->request(200, 'POST', '/bookings', $payload, extraHeaders: $intent), 'A notice update changed the committed receipt.');
	restVerify($beforeRejection === restBookingCounts($db, $tables), 'Stale intake or replay changed the reservation row set.');
	echo "PASS protected time zone, stale privacy version rejection, and receipt replay across a notice update.\n";
	if ('1' === getenv('AB_PHASE4_BROWSER')) {
		$tx->write(static function (Connection $session) use ($tables, $id): void {
			$changed = $session->execute(
				'UPDATE ' . $tables->sql('notification_outbox') . ' SET state = 7, next_attempt_utc = NULL, revision = revision + 1, last_error_code = 2'
				. ' WHERE booking_id = CAST(? AS UNSIGNED) AND event_code = 3 AND state = 1',
				[$id]
			);
			restVerify(1 === $changed, 'Expected one synthetic, unsent cancellation for browser reconciliation.');
		});
	}
} finally {
	$db->close();
}

echo "PASS real WordPress HTTP public/admin catalog and lifecycle, replay, validation, auth, redaction, quota, maintenance, and routing.\n";
