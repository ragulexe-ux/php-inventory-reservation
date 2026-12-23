<?php
declare(strict_types=1);

require __DIR__ . '/../src/ReservationService.php';

$db = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec((string)file_get_contents(__DIR__ . '/../schema/sqlite.sql'));
$db->exec("INSERT INTO inventory VALUES ('DEMO-01', 10), ('DEMO-02', 7)");
$service = new ReservationService($db);
$passed = 0;

function check(bool $value, string $description): void
{
    global $passed;
    if (!$value) {
        throw new RuntimeException("FAIL: " . $description);
    }
    ++$passed;
    echo "PASS: " . $description . PHP_EOL;
}

function expect(string $class, callable $action): bool
{
    try {
        $action();
    } catch (Throwable $error) {
        if ($error instanceof $class) {
            return true;
        }
        throw $error;
    }
    return false;
}

function stock(PDO $db, string $sku): int
{
    $query = $db->prepare('SELECT available FROM inventory WHERE sku = :sku');
    $query->execute(['sku' => $sku]);
    return (int)$query->fetchColumn();
}

function events(PDO $db): int
{
    return (int)$db->query('SELECT COUNT(*) FROM inventory_outbox')->fetchColumn();
}

function reservations(PDO $db): int
{
    return (int)$db->query('SELECT COUNT(*) FROM reservations')->fetchColumn();
}

$first = $service->reserve('request-00000001', 'DEMO-01', 4);
check(stock($db,'DEMO-01') === 6 && reservations($db) === 1, 'Successful reservation changes stock and records it once');
check($service->reserve('request-00000001', 'DEMO-01', 4) === $first, 'Same request returns original result');
check(stock($db,'DEMO-01') === 6 && reservations($db) === 1, 'Replay never decrements stock again');
check(expect(RequestConflict::class, fn() => $service->reserve('request-00000001', 'DEMO-01', 3)), 'Changed quantity using same key rejected');
check(expect(RequestConflict::class, fn() => $service->reserve('request-00000001', 'DEMO-02', 4)), 'Changed SKU using same key rejected');
check(expect(OutOfStock::class, fn() => $service->reserve('request-00000002', 'DEMO-01', 7)), 'Insufficient stock rejected');
check(stock($db,'DEMO-01') === 6 && reservations($db) === 1, 'Failed claim rolls back without stock change');
check(expect(OutOfStock::class, fn() => $service->reserve('request-00000003','MISSING',1)), 'Unknown SKU rejected');
check(expect(InvalidArgumentException::class, fn() => $service->reserve('request-00000003', 'DEMO-01', 0)), 'Zero quantity rejected');
check(expect(InvalidArgumentException::class, fn() => $service->reserve('request-00000003', "X' OR 1=1 --", 1)), 'Malformed SKU rejected');
$db->exec("CREATE TRIGGER force_failure BEFORE UPDATE ON inventory BEGIN SELECT RAISE(ABORT, 'simulated write failure'); END");
check(expect(PDOException::class, fn() => $service->reserve('request-00000004','DEMO-01',1)), 'Unexpected database constraint failure propagated');
check(stock($db,'DEMO-01') === 6 && reservations($db) === 1, 'Unexpected failure rolls back claim');
$db->exec('DROP TRIGGER force_failure');
$service->reserve('request-00000002','DEMO-01',6);
check(stock($db,'DEMO-01') === 0 && reservations($db) === 2, 'Exact remaining stock reserved; failed key may be retried');
check(stock($db,'DEMO-02') === 7, 'Unrelated SKU unaffected');
check(events($db) === 2, 'Exactly one outbox event per successful reservation');
$db->exec("CREATE TRIGGER outbox_failure BEFORE INSERT ON inventory_outbox BEGIN SELECT RAISE(ABORT, 'simulated event failure'); END");
check(expect(PDOException::class, fn() => $service->reserve('request-00000005','DEMO-02',2)), 'Event write failure is propagated');
check(stock($db,'DEMO-02') === 7 && reservations($db) === 2 && events($db) === 2, 'Event failure rolls back inventory and reservation');
echo "$passed checks passed." . PHP_EOL;
