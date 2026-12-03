<?php
/**
 * Real database write rejections in disposable booking tables.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

use SabbirTechLabs\AppointBridge\Application\Catalog\Catalog;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\DatabaseException;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;

function rejectFixtureWrite(Connection $db, string $table, string $rule, callable $operation, string $drop): void
{
    $db->execute('ALTER TABLE ' . $table . ' ADD CONSTRAINT ab_fixture_reject CHECK (' . $rule . ')');
    try {
        try {
            $operation();
            throw new RuntimeException('The constrained fixture unexpectedly committed.');
        } catch (DatabaseException $failure) {
            verify(in_array($failure->getCode(), [3819, 4025], true), 'Expected an InnoDB CHECK rejection at the selected write.');
        }
    } finally {
        $db->execute('ALTER TABLE ' . $table . ' ' . $drop . ' ab_fixture_reject');
    }
}

function writeProof(Connection $db, TableNames $tables): void
{
    $input = bookingInput($db, $tables);
    $key = bookingKey();
    $engine = bookingEngine($db, $tables);
    $drop = str_contains($db->select('SELECT VERSION() AS version')[0]['version'], 'MariaDB') ? 'DROP CONSTRAINT' : 'DROP CHECK';
    $rules = [
        ['customers', 'version <> 1'],
        ['bookings', 'version <> 1'],
        ['booking_slots', "slot_start_utc <> '2030-01-01 10:00:00'"],
        ['booking_slots', "slot_start_utc <> '2030-01-01 10:15:00'"],
        ['booking_slots', "slot_start_utc <> '2030-01-01 10:30:00'"],
        ['booking_events', 'event_code <> 1'],
        ['notification_outbox', 'event_code <> 1'],
        ['booking_requests', 'tombstone <> 0'],
    ];
    foreach ($rules as [$table, $rule]) {
        rejectFixtureWrite($db, $tables->sql($table), $rule, static fn () => $engine->create($input, $key, null, '1'), $drop);
        verifyBookingCounts($db, $tables, false);
    }
    $receipt = $engine->create($input, $key, null, '1');
    verify(!$receipt['replayed'], 'A rejected transaction left a request claim.');
    verifyBookingCounts($db, $tables, true);

    $clock = static fn (): DateTimeImmutable => new DateTimeImmutable('2030-01-01T08:00:00Z');
    $catalog = new Catalog(new Transactions($db, $tables), $tables, $clock);
    $staff = $catalog->createStaff(['name' => 'Fault fixture staff two', 'service_ids' => ['1']]);
    $catalog->replaceWeekly($staff, [2 => [['start_minute' => 480, 'end_minute' => 1020]]]);
    $original = $db->select('SELECT CAST(id AS CHAR) AS id FROM ' . $tables->sql('bookings') . ' WHERE public_ref = ?', [hex2bin($receipt['reference'])])[0]['id'];
    $slots = $tables->sql('booking_slots');
    $before = $db->select('SELECT staff_id,slot_start_utc,booking_id FROM ' . $slots . ' ORDER BY slot_start_utc');
    rejectFixtureWrite($db, $slots, "slot_start_utc <> '2030-01-01 11:15:00'", static fn () => $engine->reschedule($original, 1, $staff, '2030-01-01T11:00:00Z', '1'), $drop);
    $after = $db->select('SELECT staff_id,slot_start_utc,booking_id FROM ' . $slots . ' ORDER BY slot_start_utc');
    verify($after === $before, 'A mid-reschedule database rejection changed original capacity.');
    $booking = $db->select('SELECT version,start_utc FROM ' . $tables->sql('bookings') . ' WHERE id = CAST(? AS UNSIGNED)', [$original])[0];
    verify((int) $booking['version'] === 1 && $booking['start_utc'] === '2030-01-01 10:00:00', 'A rejected reschedule changed the booked interval.');
    verifyBookingCounts($db, $tables, true);
}
