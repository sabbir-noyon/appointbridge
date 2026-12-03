<?php

declare(strict_types=1);

use SabbirTechLabs\AppointBridge\Application\Booking\BookingEngine;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\DatabaseException;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Endpoint;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Schema;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;

const ROOT = __DIR__ . '/../../../';
const ENGINES = [18431, 18435];
const FAULTS = ['before-commit' => 'COMMIT_NOT_FORWARDED', 'lose-commit-ack' => 'COMMIT_OK_SUPPRESSED'];
const BOOKING_COUNTS = [
    'customers' => 1,
    'bookings' => 1,
    'booking_slots' => 3,
    'booking_requests' => 1,
    'booking_events' => 1,
    'notification_outbox' => 1,
];

if (PHP_SAPI !== 'cli' || getenv('APPOINTBRIDGE_ALLOW_FIXTURES') !== '1' || !getenv('APPOINTBRIDGE_FAULT_DB_PASSWORD')) {
    fwrite(STDERR, "Use the isolated Phase 2 fault fixture launcher.\n");
    exit(2);
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require __DIR__ . '/locks.php';
require __DIR__ . '/writes.php';

function verify(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function database(int $port): Connection
{
    return Connection::open(
        Endpoint::parse('127.0.0.1:' . $port, ROOT . '.appointbridge-dev/tls/ca.pem'),
        'appointbridge_dev',
        'appointbridge_dev',
        (string) getenv('APPOINTBRIDGE_FAULT_DB_PASSWORD'),
    );
}

function withFault(int $port, string $fault, callable $operation): void
{
    // Pass only host startup settings to the test listener.
    $environment = [];
    foreach (['SystemRoot', 'TEMP', 'TMP', 'PATH'] as $name) {
        $value = getenv($name);
        if (is_string($value)) {
            $environment[$name] = $value;
        }
    }
    $command = [ROOT . '.appointbridge-dev/node/node-v24.23.0-win-x64/node.exe', __DIR__ . '/commit-relay.mjs', (string) $port, $fault];
    $relay = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $environment,
    );
    verify(is_resource($relay), 'Could not start the test-only TLS relay.');
    fclose($pipes[0]);
    try {
        $line = fgets($pipes[1]);
        verify(is_string($line) && preg_match('/^READY ([1-9][0-9]{0,4})\s*$/D', $line, $match) === 1, 'The TLS relay did not announce an endpoint.');
        $writer = database((int) $match[1]);
        try {
            try {
                $operation($writer);
                throw new RuntimeException('The writer unexpectedly reported success during a fixture fault.');
            } catch (DatabaseException $failure) {
                verify($failure->isCommitOutcomeUnknown(), 'The interrupted commit was not classified as unknown.');
            }
            try {
                $writer->select('SELECT 1');
                throw new RuntimeException('The writer unexpectedly reused the interrupted session.');
            } catch (DatabaseException $failure) {
                verify($failure->getMessage() === 'The database session is closed.', 'The interrupted session was not retired.');
            }
        } finally {
            $writer->close();
        }

        $outcome = trim((string) fgets($pipes[1]));
        $diagnostic = trim((string) stream_get_contents($pipes[2]));
        $expected = FAULTS[$fault];
        verify($outcome === $expected, 'No exact relay marker for ' . $fault . '. ' . $diagnostic);
    } finally {
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_get_status($relay)['running']) {
            proc_terminate($relay);
        }
        proc_close($relay);
    }
}

function countRows(Connection $db, string $table): int
{
    return (int) $db->select('SELECT COUNT(*) AS row_count FROM ' . $table)[0]['row_count'];
}

function transportProof(Connection $observer, TableNames $tables, int $port, string $fault): void
{
    withFault($port, $fault, static function (Connection $writer) use ($tables): void {
        (new Transactions($writer, $tables))->write(static function (Connection $db) use ($tables): void {
            $db->execute(
                'INSERT INTO ' . $tables->sql('services') . ' (name,description,duration_minutes,active,created_utc,updated_utc)'
                . ' VALUES (?, ?, 45, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
                ['Fault fixture service', 'Synthetic transport proof'],
            );
        });
    });
    $expected = $fault === 'lose-commit-ack' ? 1 : 0;
    verify(countRows($observer, $tables->sql('services')) === $expected, 'The observer saw the wrong number of committed rows.');
}

function bookingInput(Connection $observer, TableNames $tables): array
{
    (new Transactions($observer, $tables))->write(static function (Connection $db) use ($tables): void {
        $db->execute('INSERT INTO ' . $tables->sql('services') . ' (id,name,description,duration_minutes,active,created_utc,updated_utc)'
            . " VALUES (1,'Fault fixture service','Synthetic',45,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())");
        $db->execute('INSERT INTO ' . $tables->sql('staff') . ' (id,name,active,created_utc,updated_utc)'
            . " VALUES (1,'Fault fixture staff',1,UTC_TIMESTAMP(),UTC_TIMESTAMP())");
        $db->execute('INSERT INTO ' . $tables->sql('staff_services') . ' (staff_id,service_id) VALUES (1,1)');
        $db->execute('INSERT INTO ' . $tables->sql('working_hours') . ' (staff_id,weekday,start_minute,end_minute) VALUES (1,2,480,1020)');
    });
    return [
        'service_id' => '1',
        'staff_id' => '1',
        'start_utc' => '2030-01-01T10:00:00Z',
        'name' => 'Fictional Fixture',
        'email' => 'fault-fixture@example.test',
        'privacy_acknowledged' => true,
        'privacy_notice_version' => 1,
    ];
}

function bookingEngine(Connection $db, TableNames $tables): BookingEngine
{
    return new BookingEngine(
        new Transactions($db, $tables),
        $tables,
        static fn (): DateTimeImmutable => new DateTimeImmutable('2030-01-01T08:00:00Z'),
    );
}

function bookingKey(): string
{
    $timestamp = str_pad(dechex((new DateTimeImmutable('2030-01-01T08:00:00Z'))->getTimestamp() * 1000), 12, '0', STR_PAD_LEFT);
    $random = bin2hex(random_bytes(9));
    return substr($timestamp, 0, 8) . '-' . substr($timestamp, 8) . '-7' . substr($random, 0, 3)
        . '-8' . substr($random, 3, 3) . '-' . substr($random, 6);
}

function verifyBookingCounts(Connection $observer, TableNames $tables, bool $committed): void
{
    foreach (BOOKING_COUNTS as $suffix => $count) {
        verify(countRows($observer, $tables->sql($suffix)) === ($committed ? $count : 0), 'Unexpected durable row count for ' . $suffix . '.');
    }
}

function bookingProof(Connection $observer, TableNames $tables, int $port, string $fault): void
{
    $input = bookingInput($observer, $tables);
    $key = bookingKey();
    withFault($port, $fault, static function (Connection $writer) use ($tables, $input, $key): void {
        bookingEngine($writer, $tables)->create($input, $key, null, '1');
    });

    $committed = $fault === 'lose-commit-ack';
    verifyBookingCounts($observer, $tables, $committed);
    $existing = $observer->select('SELECT LOWER(HEX(receipt_ref)) AS reference FROM ' . $tables->sql('booking_requests'));
    $retry = bookingEngine($observer, $tables)->create($input, $key, null, '1');
    verify($retry['replayed'] === $committed, 'Same-key retry did not distinguish lost commit from rolled-back commit.');
    verify(!$committed || $existing[0]['reference'] === $retry['reference'], 'Replay returned a different durable reference.');
    $replay = bookingEngine($observer, $tables)->create($input, $key, null, '1');
    verify($replay['replayed'] === true && $replay['reference'] === $retry['reference'] && $replay['received_at'] === $retry['received_at'], 'Replay changed the receipt or wrote a second booking.');
    verifyBookingCounts($observer, $tables, true);
}

try {
    if (($argv[1] ?? '') === '--deadlock-worker') {
        deadlockWorker((int) ($argv[2] ?? 0), (string) ($argv[3] ?? ''));
        exit(0);
    }
    $transportOnly = in_array('--transport-only', $argv, true);
    foreach (ENGINES as $port) {
        $observer = database($port);
        try {
            $version = $observer->select('SELECT VERSION() AS version')[0]['version'];
            verify($port === 18431 ? str_contains($version, 'MariaDB') : str_starts_with($version, '8.4.'), 'Fixture engine does not match the approved loopback port.');
            foreach (FAULTS as $fault => $marker) {
                $tables = new TableNames('abfault_' . bin2hex(random_bytes(8)) . '_');
                $schema = new Schema($observer, $tables);
                $schema->install();
                try {
                    if ($transportOnly) {
                        transportProof($observer, $tables, $port, $fault);
                    } else {
                        bookingProof($observer, $tables, $port, $fault);
                    }
                    printf("PASS %s %s (%s)\n", $version, $fault, $marker);
                } finally {
                    $schema->purge();
                }
            }
            $prefix = 'abfault_' . bin2hex(random_bytes(8)) . '_';
            $tables = new TableNames($prefix);
            $schema = new Schema($observer, $tables);
            $schema->install();
            try {
                lockProof($observer, $tables, $prefix, $port);
                printf("PASS %s row lock timeout (1205), deadlock (1213), full rollback and bounded retries\n", $version);
            } finally {
                $schema->purge();
            }
            if (!$transportOnly) {
                $tables = new TableNames('abfault_' . bin2hex(random_bytes(8)) . '_');
                $schema = new Schema($observer, $tables);
                $schema->install();
                try {
                    writeProof($observer, $tables);
                    printf("PASS %s every create write and failed reschedule rollback\n", $version);
                } finally {
                    $schema->purge();
                }
            }
        } finally {
            $observer->close();
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Phase 2 fixture failed: ' . $error->getMessage() . ' (' . $error->getCode() . ")\n");
    exit(1);
}
