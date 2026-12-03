<?php

declare(strict_types=1);

use SabbirTechLabs\AppointBridge\Infrastructure\Database\Connection;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\DatabaseException;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\TableNames;
use SabbirTechLabs\AppointBridge\Infrastructure\Database\Transactions;

function updateDescription(Connection $db, string $table, int $row, string $value): void
{
    $db->execute('UPDATE ' . $table . ' SET description = ? WHERE id = ?', [$value, $row]);
}

function verifyNoLockChanges(Connection $observer, string $table): void
{
    verify($observer->select('SELECT description FROM ' . $table . ' ORDER BY id') === array_fill(0, 8, ['description' => 'original']),
        'A failed lock fixture left partial data.');
}

function lockTimeoutProof(Connection $observer, Connection $writer, TableNames $tables): void
{
    $table = $tables->sql('services');
    $attempts = 0;
    $observer->begin();
    try {
        updateDescription($observer, $table, 2, 'blocker');
        try {
            (new Transactions($writer, $tables))->write(static function (Connection $db) use ($table, &$attempts): void {
                ++$attempts;
                updateDescription($db, $table, 1, 'uncommitted');
                try {
                    updateDescription($db, $table, 2, 'wait');
                } catch (DatabaseException $failure) {
                    $state = $db->select('SELECT description FROM ' . $table . ' WHERE id = 1');
                    verify($state === [['description' => 'uncommitted']], 'The timeout did not exercise statement-only rollback.');
                    throw $failure;
                }
            });
            throw new RuntimeException('The lock timeout operation unexpectedly committed.');
        } catch (DatabaseException $failure) {
            verify($failure->getCode() === 1205, 'Expected a real InnoDB lock wait timeout.');
        }
    } finally {
        $observer->rollback();
    }
    verify($attempts === 3, 'Expected a first row-lock wait and exactly two bounded retries.');
    verifyNoLockChanges($observer, $table);
}

function deadlockWorker(int $port, string $prefix): void
{
    verify(in_array($port, ENGINES, true), 'Unsupported fault worker port.');
    verify(preg_match('/^abfault_[0-9a-f]{16}_$/D', $prefix) === 1, 'Unsupported fault worker namespace.');
    $table = (new TableNames($prefix))->sql('services');
    $db = database($port);
    try {
        $db->begin();
        // Give the blocker more modified rows so InnoDB selects the lighter authoritative writer.
        $db->execute('UPDATE ' . $table . ' SET description = ? WHERE id BETWEEN 2 AND 8', ['worker before conflict']);
        fwrite(STDOUT, "LOCKED\n");
        fflush(STDOUT);
        verify(trim((string) fgets(STDIN)) === 'LOCK_ROW_1', 'Invalid fixture barrier.');
        try {
            updateDescription($db, $table, 1, 'worker after conflict');
            fwrite(STDOUT, "SURVIVOR\n");
        } catch (DatabaseException $failure) {
            verify($failure->getCode() === 1213, 'The worker did not see a real InnoDB deadlock.');
            fwrite(STDOUT, "DEADLOCK\n");
        }
        fflush(STDOUT);
    } finally {
        $db->rollback();
        $db->close();
    }
}

function deadlockProof(Connection $observer, Connection $writer, TableNames $tables, string $prefix, int $port): void
{
    $table = $tables->sql('services');
    $worker = proc_open(
        [PHP_BINARY, __DIR__ . '/run.php', '--deadlock-worker', (string) $port, $prefix],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    verify(is_resource($worker), 'Could not start independent InnoDB deadlock fixture worker.');
    try {
        $attempts = 0;
        try {
            (new Transactions($writer, $tables))->write(static function (Connection $db) use ($table, $pipes, &$attempts): void {
                ++$attempts;
                updateDescription($db, $table, 1, 'parent before conflict');
                if ($attempts === 1) {
                    verify(trim((string) fgets($pipes[1])) === 'LOCKED', 'The deadlock worker did not acquire its fixture row.');
                    fwrite($pipes[0], "LOCK_ROW_1\n");
                    fflush($pipes[0]);
                }
                updateDescription($db, $table, 2, 'parent after conflict');
                throw new LogicException('Rollback surviving parent transaction.');
            });
        } catch (LogicException $failure) {
            verify($failure->getMessage() === 'Rollback surviving parent transaction.', 'Unexpected surviving transaction result.');
        }
        $workerResult = trim((string) fgets($pipes[1]));
        verify($workerResult === 'SURVIVOR' && $attempts === 2, 'The bounded writer retry did not recover from the real InnoDB deadlock.');
        fclose($pipes[0]);
        fclose($pipes[1]);
        $error = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[2]);
        verify(proc_close($worker) === 0, 'The deadlock worker did not finish normally. ' . $error);
        verifyNoLockChanges($observer, $table);
    } finally {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        if (is_resource($worker)) {
            proc_terminate($worker);
            proc_close($worker);
        }
    }
}

function lockProof(Connection $observer, TableNames $tables, string $prefix, int $port): void
{
    for ($id = 1; $id <= 8; ++$id) {
        $observer->execute('INSERT INTO ' . $tables->sql('services')
            . ' (id,name,description,duration_minutes,active,created_utc,updated_utc)'
            . " VALUES (?, 'Fault fixture', 'original', 45, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())", [$id]);
    }
    $writer = database($port);
    try {
        lockTimeoutProof($observer, $writer, $tables);
        deadlockProof($observer, $writer, $tables, $prefix, $port);
    } finally {
        $writer->close();
    }
}
