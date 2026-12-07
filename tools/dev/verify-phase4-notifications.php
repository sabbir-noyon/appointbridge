<?php
/**
 * Local-only notification integration and race verification.
 *
 * @package AppointBridge
 */

declare(strict_types=1);

use SabbirTechLabs\AppointBridge\Application\Booking\BookingEngine;
use SabbirTechLabs\AppointBridge\Application\Catalog\Catalog;
use SabbirTechLabs\AppointBridge\Application\Notifications\MailMessage;
use SabbirTechLabs\AppointBridge\Application\Notifications\NotificationFailure;
use SabbirTechLabs\AppointBridge\Application\Notifications\Outbox;
use SabbirTechLabs\AppointBridge\Application\Notifications\Transport;
use SabbirTechLabs\AppointBridge\Application\Notifications\TransportResult;
use SabbirTechLabs\AppointBridge\Application\Notifications\Worker;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Endpoint;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Schema;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;
use SabbirTechLabs\AppointBridge\Infrastructure\Mail\WordPressTransport;

const MAIL_FIXTURE_ROOT = __DIR__ . '/../..';

if (PHP_SAPI !== 'cli' || getenv('APPOINTBRIDGE_ALLOW_FIXTURES') !== '1'
    || !in_array(getenv('AB_PHASE4_MAIL_DB_HOST'), ['127.0.0.1:18431', '127.0.0.1:18435'], true)) {
    exit(2);
}
require MAIL_FIXTURE_ROOT . '/vendor/autoload.php';

function mailFixtureConnection(): Connection
{
    return Connection::open(
        Endpoint::parse((string) getenv('AB_PHASE4_MAIL_DB_HOST'), getenv('AB_PHASE4_MAIL_DB_CA') ?: null),
        'appointbridge_dev', 'appointbridge_dev', getenv('AB_PHASE4_MAIL_DB_PASSWORD') ?: ''
    );
}

function mailVerify(bool $passed, string $message): void
{
    if (!$passed) {
        throw new RuntimeException($message);
    }
}

function mailRejected(callable $operation, string $reason): void
{
    try {
        $operation();
    } catch (NotificationFailure $error) {
        mailVerify($error->reason === $reason, 'Unexpected notification rejection code.');
        return;
    }
    throw new RuntimeException('Expected the notification operation to reject.');
}

function bootMailFixture(string $recipient): void
{
    $site = realpath(MAIL_FIXTURE_ROOT . '/.appointbridge-dev/site/wordpress');
    mailVerify(is_string($site) && is_file($site . '/wp-load.php'), 'The local WordPress fixture is required.');
    define('WP_INSTALLING', true);
    require $site . '/wp-load.php';
    add_filter('pre_wp_mail', static function ($pre, array $args) use ($recipient) {
        return $args['to'] === [$recipient] && $args['attachments'] === [] ? $pre : false;
    }, PHP_INT_MAX, 2);
    add_filter('wp_mail_from', static fn () => 'appointments@example.test', PHP_INT_MAX);
    add_action('phpmailer_init', static function ($mailer) use ($recipient): void {
        $to = $mailer->getToAddresses();
        mailVerify(count($to) === 1 && $to[0][0] === $recipient && !$mailer->getCcAddresses() && !$mailer->getBccAddresses(), 'Blocked a non-fixture mail recipient.');
        $mailer->isSMTP();
        $mailer->Host = '127.0.0.1';
        $mailer->Port = 18433;
        $mailer->SMTPAuth = false;
        $mailer->SMTPSecure = '';
        $mailer->SMTPAutoTLS = false;
        $mailer->SMTPKeepAlive = false;
        $mailer->Timeout = 5;
    }, PHP_INT_MAX);
}

function mailpit(string $path): array
{
    $context = stream_context_create(['http' => ['timeout' => 4, 'follow_location' => 0, 'max_redirects' => 0]]);
    $response = @file_get_contents('http://127.0.0.1:18434/api/v1/' . $path, false, $context);
    mailVerify(is_string($response), 'The project-local Mailpit API did not respond.');
    return json_decode($response, true, 32, JSON_THROW_ON_ERROR);
}

function mailFixtureKey(DateTimeImmutable $now): string
{
    $time = str_pad(dechex($now->getTimestamp() * 1000), 12, '0', STR_PAD_LEFT);
    $random = bin2hex(random_bytes(9));
    return substr($time, 0, 8) . '-' . substr($time, 8) . '-7' . substr($random, 0, 3) . '-8' . substr($random, 3, 3) . '-' . substr($random, 6);
}

final class FixtureTransport implements Transport
{
    public array $subjects = [];
    public string $lastBody = '';

    public function __construct(private readonly TransportResult $result) {}

    public function send(#[SensitiveParameter] MailMessage $message): TransportResult
    {
        $this->subjects[] = $message->subject;
        $this->lastBody = $message->body;
        return $this->result;
    }
}

if (($argv[1] ?? '') === 'claim') {
    if (!preg_match('/\Aab4mail_[a-f0-9]{12}_\z/D', $argv[2] ?? '')) {
        exit(2);
    }
    $session = mailFixtureConnection();
    try {
        echo (string) $session->select('SELECT CONNECTION_ID() AS id')[0]['id'], PHP_EOL;
        flush();
        $fixed = new DateTimeImmutable(trim(fgets(STDIN) ?: ''));
        $tables = new TableNames($argv[2]);
        $claimed = (new Outbox(new Transactions($session, $tables), $tables, static fn () => $fixed))->claim();
        echo $claimed === null ? "0\n" : "1\n";
    } finally {
        $session->close();
    }
    exit(0);
}

function raceMailClaims(Connection $gate, Connection $observer, TableNames $tables, string $prefix, DateTimeImmutable $now): void
{
    $workers = [];
    try {
        for ($index = 0; $index < 2; ++$index) {
            $process = proc_open([PHP_BINARY, __FILE__, 'claim', $prefix], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
            mailVerify(is_resource($process), 'Could not start an independent mail worker.');
            $workers[] = ['process' => $process, 'pipes' => $pipes, 'id' => trim(fgets($pipes[1]) ?: '')];
        }
        $ids = array_column($workers, 'id');
        mailVerify(count(array_unique($ids)) === 2 && min($ids) !== '', 'Workers did not report distinct database sessions.');
        $gate->begin();
        try {
            $guard = $tables->sql('mutation_guard');
            $gate->select('SELECT id FROM ' . $guard . ' WHERE id = 1 FOR UPDATE');
            foreach ($workers as $worker) {
                fwrite($worker['pipes'][0], $now->format('c') . PHP_EOL);
                fflush($worker['pipes'][0]);
            }
            $queued = [];
            $deadline = hrtime(true) + 4000000000;
            do {
                foreach ($observer->select('SHOW FULL PROCESSLIST') as $row) {
                    $id = (string) $row['Id'];
                    if (in_array($id, $ids, true) && str_contains($row['Info'] ?? '', $guard) && str_contains($row['Info'] ?? '', 'FOR UPDATE')) {
                        $queued[$id] = true;
                    }
                }
                if (count($queued) === 2) {
                    break;
                }
                usleep(10000);
            } while (hrtime(true) < $deadline);
            mailVerify(count($queued) === 2, 'Both mail workers must be visible at the guard barrier.');
            $gate->commit();
        } catch (Throwable $failure) {
            $gate->rollback();
            throw $failure;
        }
        $results = array_map(static fn (array $worker): string => trim(fgets($worker['pipes'][1]) ?: ''), $workers);
        sort($results);
        mailVerify($results === ['0', '1'], 'Exactly one independent worker must claim the due row.');
    } finally {
        foreach ($workers as $worker) {
            foreach ($worker['pipes'] as $pipe) {
                fclose($pipe);
            }
            proc_close($worker['process']);
        }
    }
}

$prefix = 'ab4mail_' . bin2hex(random_bytes(6)) . '_';
$recipient = str_replace('_', '-', trim($prefix, '_')) . '@example.test';
bootMailFixture($recipient);
$gate = mailFixtureConnection();
$observer = mailFixtureConnection();
$tables = new TableNames($prefix);
$schema = new Schema($gate, $tables);
$installed = false;
$now = new DateTimeImmutable('2030-01-02T08:00:00Z');
$clock = static function () use (&$now): DateTimeImmutable { return $now; };

try {
    $schema->install();
    $installed = true;
    $tx = new Transactions($gate, $tables);
    $outbox = new Outbox($tx, $tables, $clock);
    $other = new Outbox(new Transactions($observer, $tables), $tables, $clock);
    $engine = new BookingEngine($tx, $tables, $clock);
    $catalog = new Catalog($tx, $tables, $clock);
    $name = $tables->sql('notification_outbox');
    $stamp = $now->format('Y-m-d H:i:s');
    $tx->write(static function (Connection $db) use ($name, $stamp): void {
        foreach ([2, 10] as $id) {
            $db->execute('INSERT INTO ' . $name . ' (id,booking_id,booking_version,event_code,contact_revision,revision,state,attempts,next_attempt_utc,created_utc,updated_utc) VALUES (?, ?, 1, 1, 1, 1, 1, 0, ?, ?, ?)', [$id, $id, $stamp, $stamp, $stamp]);
        }
    });
    $sorted = $outbox->page('0', 1, 'queued');
    mailVerify($sorted['items'][0]['id'] === '2' && $sorted['next_cursor'] === '2' && $outbox->page('2', 1)['items'][0]['id'] === '10', 'Outbox cursor is not numerically ordered.');
    mailVerify($outbox->claim()['id'] === '2', 'Equal due timestamps must claim the lower numeric ID first.');
    $tx->write(static fn (Connection $db) => $db->execute('DELETE FROM ' . $name . ' WHERE id IN (2, 10)'));

    $service = $catalog->createService(['name' => 'Synthetic Appointment', 'duration_minutes' => 30]);
    $staff = $catalog->createStaff(['name' => 'Synthetic Staff', 'service_ids' => [$service]]);
    $catalog->replaceWeekly($staff, array_fill(1, 7, [['start_minute' => 540, 'end_minute' => 1020]]));
    $catalog->updatePolicy(['zone' => 'Asia/Kathmandu', 'notice_minutes' => 0, 'mail_template_mask' => 15]);
    $create = static function (string $start) use ($engine, $observer, $tables, $service, $staff, $recipient, $clock): array {
        $receipt = $engine->create(['service_id' => $service, 'staff_id' => $staff, 'start_utc' => '2030-01-02T' . $start . ':00Z',
            'name' => 'Synthetic Visitor', 'email' => $recipient, 'privacy_acknowledged' => true, 'privacy_notice_version' => 1], mailFixtureKey($clock()), null, '1');
        $id = $observer->select('SELECT CAST(id AS CHAR) AS id FROM ' . $tables->sql('bookings') . ' WHERE public_ref=UNHEX(?)', [$receipt['reference']])[0]['id'];
        return [$id, $receipt['reference']];
    };
    $job = static function (string $booking) use ($observer, $name): array {
        return $observer->select('SELECT CAST(id AS CHAR) AS id,state,revision,attempts,next_attempt_utc,lease_token,booking_version FROM ' . $name . ' WHERE booking_id=CAST(? AS UNSIGNED) ORDER BY booking_version DESC, event_code DESC LIMIT 1', [$booking])[0];
    };

    [$id, $reference] = $create('08:15');
    $mail = new Worker($outbox, new WordPressTransport(), 'Synthetic Business');
    mailVerify($mail->run(1)['accepted'] === 1, 'WordPress receipt was not accepted by the local transport.');
    $engine->transition($id, 1, 'confirmed', '1');
    mailVerify($mail->run(1)['accepted'] === 1, 'WordPress confirmation was not accepted by the local transport.');
    $engine->reschedule($id, 2, $staff, '2030-01-02T08:45:00Z', '1');
    mailVerify($mail->run(1)['accepted'] === 1, 'WordPress reschedule was not accepted by the local transport.');
    $engine->transition($id, 3, 'cancelled', '1');
    mailVerify($mail->run(1)['accepted'] === 1, 'WordPress cancellation was not accepted by the local transport.');
    $messages = mailpit('search?query=' . rawurlencode('to:' . $recipient))['messages'];
    mailVerify(count($messages) === 4, 'Mailpit did not capture four synthetic messages.');
    $subjects = [];
    foreach ($messages as $item) {
        $message = mailpit('message/' . rawurlencode($item['ID']));
        $subjects[] = $message['Subject'];
        $body = $message['Text'];
        mailVerify(str_contains($body, $reference) && str_contains($body, 'Synthetic Staff') && str_contains($body, 'Synthetic Appointment')
            && str_contains($body, 'Asia/Kathmandu, UTC+05:45') && str_contains($body, 'Synthetic Business')
            && !str_contains($body, 'Synthetic Visitor'), 'Outbox mail content does not match the approved minimal booking snapshot.');
        if ($message['Subject'] === 'Booking request received') {
            mailVerify(str_contains($body, 'pending confirmation'), 'Receipt did not explain the pending status.');
        }
        $expectedHour = in_array($message['Subject'], ['Appointment cancelled', 'Appointment rescheduled'], true) ? '14:30' : '14:00';
        $localizedTime = wp_date((string) get_option('time_format'), strtotime('2030-01-02T' . $expectedHour . ':00Z'), new DateTimeZone('UTC'));
        mailVerify(str_contains($body, $localizedTime), 'Notification did not use the recorded business-local start.');
    }
    sort($subjects);
    mailVerify($subjects === ['Appointment cancelled', 'Appointment confirmed', 'Appointment rescheduled', 'Booking request received'], 'Mailpit captured an incorrect event set.');
    echo "PASS four real wp_mail messages captured on loopback with honest event, offset, reference and contact guidance.\n";

    $transport = new WordPressTransport();
    mailVerify($transport->send(new MailMessage('"a,b"@example.test', 'Synthetic attempt', 'Blocked recipient.')) === TransportResult::Rejected, 'WordPress recipient delimiters were not rejected before transport.');
    $rejectNative = static fn () => false;
    add_filter('pre_wp_mail', $rejectNative, PHP_INT_MAX);
    try {
        mailVerify($transport->send(new MailMessage($recipient, 'Synthetic attempt', 'Blocked transport.')) === TransportResult::Ambiguous, 'Opaque WordPress false was assumed to prove rejection.');
    } finally {
        remove_filter('pre_wp_mail', $rejectNative, PHP_INT_MAX);
    }

    $accept = new FixtureTransport(TransportResult::Accepted);
    $simulate = new Worker($outbox, $accept);
    [$id] = $create('08:15');
    $engine->transition($id, 1, 'confirmed', '1');
    $engine->transition($id, 2, 'cancelled', '1');
    $simulate->run();
    mailVerify($accept->subjects === ['Appointment cancelled'], 'Previous queued receipt or confirmation was not suppressed.');
    $catalog->updatePolicy(['mail_template_mask' => 0]);
    [$id] = $create('08:15');
    mailVerify($outbox->page('0', 50, 'queued')['items'] === [], 'Disabled notification preference enqueued delivery.');
    $engine->transition($id, 1, 'cancelled', '1');
    $catalog->updatePolicy(['mail_template_mask' => 13]);
    [$id] = $create('08:15');
    $engine->transition($id, 1, 'confirmed', '1');
    $simulate->run();
    mailVerify($accept->subjects === ['Appointment cancelled', 'Booking request received'] && !str_contains($accept->lastBody, 'pending confirmation'), 'Disabled confirmation did not preserve the truthful unsent receipt.');
    $catalog->updatePolicy(['mail_template_mask' => 15]);

    [$racing] = $create('09:15');
    raceMailClaims($gate, $observer, $tables, $prefix, $now);
    $old = $job($racing);
    $now = $now->modify('+121 seconds');
    $other->recoverExpired();
    $claim = $other->claim();
    mailVerify($claim !== null && $claim['id'] === $old['id'] && $claim['token'] !== $old['lease_token'], 'Expired unarmed claim did not acquire a fresh fence.');
    mailVerify($outbox->arm($old['id'], $old['lease_token']) === null && !$outbox->finish($old['id'], $old['lease_token'], TransportResult::Accepted), 'Old lease acted on a replacement claim.');
    mailVerify($other->arm($claim['id'], $claim['token']) !== null, 'Current worker could not arm its claim.');
    $now = $now->modify('+301 seconds');
    $outbox->recoverExpired();
    $ambiguous = $job($racing);
    mailVerify((int) $ambiguous['state'] === 7 && $ambiguous['lease_token'] === $claim['token'] && $outbox->claim() === null, 'Expired armed send must remain fenced and unavailable for automatic retry.');
    mailVerify($other->finish($claim['id'], $claim['token'], TransportResult::Accepted) && (int) $job($racing)['state'] === 5, 'Original sender could not resolve its still-unreconciled lease.');

    [$uncertain] = $create('10:15');
    $unknown = new Worker($outbox, new FixtureTransport(TransportResult::Ambiguous));
    $unknown->run(1);
    $row = $job($uncertain);
    mailVerify((int) $row['state'] === 7 && (int) $row['attempts'] === 1, 'Injected ambiguity was retried or suppressed.');
    mailRejected(static fn () => $other->reconcile($row['id'], (int) $row['revision'], 'not_sent', '1', false), 'invalid_input');
    mailRejected(static fn () => $other->reconcile($row['id'], (int) $row['revision'] - 1, 'not_sent', '1', true), 'stale_version');
    $resolution = $other->reconcile($row['id'], (int) $row['revision'], 'not_sent', '1', true);
    mailVerify($resolution['state'] === 'queued' && !$outbox->finish($row['id'], $row['lease_token'], TransportResult::Accepted), 'Reconciliation did not fence the previous sender.');
    $audit = $observer->select('SELECT outcome, actor_id, revision FROM ' . $tables->sql('outbox_resolutions') . ' WHERE outbox_id=CAST(? AS UNSIGNED)', [$row['id']]);
    mailVerify(count($audit) === 1 && (int) $audit[0]['outcome'] === 2 && (int) $audit[0]['actor_id'] === 1 && (int) $audit[0]['revision'] === $resolution['revision'], 'Reconciliation did not persist its redacted CAS audit.');
    mailVerify($simulate->run(1)['accepted'] === 1, 'Verified non-send did not requeue an eligible row.');

    [$rejected] = $create('10:45');
    $reject = new Worker($outbox, new FixtureTransport(TransportResult::Rejected));
    foreach ([5, 15, 60] as $minutes) {
        mailVerify($reject->run(1)['rejected'] === 1, 'The fixture did not receive a definite rejection.');
        $next = $now->modify('+' . $minutes . ' minutes');
        mailVerify($job($rejected)['next_attempt_utc'] === $next->format('Y-m-d H:i:s') && $outbox->claim() === null, 'Retry did not respect its due boundary.');
        $now = $next;
    }
    $reject->run(1);
    $failed = $job($rejected);
    mailVerify((int) $failed['state'] === 6 && (int) $failed['attempts'] === 4 && $failed['next_attempt_utc'] === null, 'Automatic retry did not terminate on the fourth attempt.');
    mailVerify($other->retry($failed['id'], (int) $failed['revision'])['state'] === 'queued' && $simulate->run(1)['accepted'] === 1, 'Authorized manual retry failed.');
    $page = json_encode($outbox->page('0', 50), JSON_THROW_ON_ERROR);
    mailVerify(!str_contains($page, $recipient) && !str_contains($page, 'lease_token') && !str_contains($page, 'Synthetic Visitor'), 'Notification projection leaked private transport information.');
    mailVerify(count(mailpit('search?query=' . rawurlencode('to:' . $recipient))['messages']) === 4, 'Injected transport cases escaped to the SMTP fixture.');
    echo "PASS guarded claim race, numeric ordering, lease recovery, stale fencing, suppression, reconciliation and injected definite 5/15/60 retry schedule.\n";
} finally {
    try {
        if ($installed) {
            $schema->purge();
            $remaining = $observer->select('SELECT COUNT(*) AS total FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME, ?) = ?', [strlen($prefix), $prefix])[0]['total'];
            mailVerify((int) $remaining === 0, 'The owned notification fixture namespace was not removed.');
        }
    } finally {
        $gate->close();
        $observer->close();
    }
}
