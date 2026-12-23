<?php
declare(strict_types=1);
require __DIR__ . '/../src/ReservationService.php';

// Deliberately restricted to the isolated database and loopback connection
// created by the accompanying CI service. No credentials from application config.
$dsn = 'mysql:host=127.0.0.1;port=3306;dbname=portfolio_inventory_test;charset=utf8mb4';
if (getenv('INVENTORY_DISPOSABLE_DB') !== '1') {
    throw new RuntimeException('Use a fresh disposable test database only.');
}
function connectFixture(): PDO {
    global $dsn;
    return new PDO($dsn, 'portfolio_test', (string)getenv('INVENTORY_DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}
function requireCheck(bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo 'PASS: ' . $label . PHP_EOL;
}
if (($argv[1] ?? '') === 'worker') {
    // Parent starts both workers and releases their barrier together.
    $db = connectFixture();
    echo "READY\n";
    fflush(STDOUT);
    if (trim((string)fgets(STDIN)) !== 'GO') {
        exit(2);
    }
    try {
        (new ReservationService($db))->reserve($argv[2], 'DEMO-01', (int)$argv[3]);
        echo "RESERVED\n";
    } catch (OutOfStock) {
        echo "OUT_OF_STOCK\n";
    } catch (RequestConflict) {
        echo "CONFLICT\n";
    }
    exit(0);
}

$db = connectFixture();
requireCheck($db->query("SELECT DATABASE()")->fetchColumn() === 'portfolio_inventory_test', 'Dedicated database selected');
requireCheck(stripos((string)$db->query('SELECT VERSION()')->fetchColumn(), 'MariaDB') !== false, 'Real MariaDB server');
requireCheck((int)$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchColumn() === 0, 'Database is fresh and empty');
foreach (explode(';', (string)file_get_contents(__DIR__ . '/../schema/mariadb.sql')) as $statement) {
    if (trim($statement) !== '') {
        $db->exec($statement);
    }
}
$db->exec("INSERT INTO inventory (sku, available) VALUES ('DEMO-01', 10)");
function runPair(string $keyA, int $qtyA, string $keyB, int $qtyB): array {
    $workers = [];
    foreach ([[$keyA,$qtyA],[$keyB,$qtyB]] as [$key,$qty]) {
        $proc = proc_open([PHP_BINARY, __FILE__, 'worker', $key, (string)$qty],
            [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException('Failed to launch worker.');
        }
        stream_set_timeout($pipes[1], 15);
        $workers[] = [$proc,$pipes];
    }
    try {
        foreach ($workers as [,$pipes]) {
            if (trim((string)fgets($pipes[1])) !== 'READY') {
                throw new RuntimeException('Worker did not reach the barrier.');
            }
        }
        foreach ($workers as [,$pipes]) {
            fwrite($pipes[0], "GO\n");
            fflush($pipes[0]);
        }
        $outcomes = [];
        foreach ($workers as [,$pipes]) {
            $outcomes[] = trim((string)fgets($pipes[1]));
        }
        sort($outcomes);
        return $outcomes;
    } finally {
        foreach ($workers as [$proc,$pipes]) {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            if (proc_get_status($proc)['running']) {
                proc_terminate($proc);
            }
            proc_close($proc);
        }
    }
}
function totals(PDO $db): array {
    return [
        (int)$db->query("SELECT available FROM inventory WHERE sku='DEMO-01'")->fetchColumn(),
        (int)$db->query('SELECT COUNT(*) FROM reservations')->fetchColumn(),
        (int)$db->query('SELECT COUNT(*) FROM inventory_outbox')->fetchColumn(),
    ];
}
requireCheck(runPair('request-race-0001', 7, 'request-race-0002', 7) === ['OUT_OF_STOCK','RESERVED'], 'Two competing requests cannot oversell');
requireCheck(totals($db) === [3,1,1], 'One reservation and one event committed');
requireCheck(runPair('request-race-0003', 2, 'request-race-0003', 2) === ['RESERVED','RESERVED'], 'Concurrent duplicate returns same success');
requireCheck(totals($db) === [1,2,2], 'Duplicate caused one stock decrement and one event');
requireCheck(runPair('request-race-0004', 1, 'request-race-0004', 2) !== ['RESERVED','RESERVED'], 'Different quantities with same key do not both succeed');
// Reset stock only within the new isolated fixture to force two valid quantities.
$db->exec("UPDATE inventory SET available=10 WHERE sku='DEMO-01'");
requireCheck(runPair('request-race-0005', 1, 'request-race-0005', 2) === ['CONFLICT','RESERVED'], 'Same key with conflicting payload is rejected');
$db->exec("CREATE TRIGGER deny_event BEFORE INSERT ON inventory_outbox FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='simulated event failure'");
$before = totals($db);
try {
    (new ReservationService($db))->reserve('request-fail-0006','DEMO-01',1);
    throw new RuntimeException('Expected database error');
} catch (PDOException $error) {
    requireCheck($error->getCode() === '45000', 'Outbox error reaches caller');
}
requireCheck(totals($db) === $before, 'Event error atomically reverses stock and idempotency claim');
echo "MariaDB integration checks completed.\n";
