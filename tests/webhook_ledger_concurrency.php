<?php
/**
 * Isolated SQLite contract test for the EDPay event-ledger constraints.
 * This verifies duplicate and concurrent claims, but cannot prove Magento/MySQL
 * transaction or invoice lifecycle behavior; run framework integration tests on a
 * disposable Magento installation before enabling live payments.
 */

function connectLedger(string $path): PDO
{
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA busy_timeout = 10000');
    return $pdo;
}

function applySettlement(string $path, string $eventId, string $paymentId, string $reference, int $orderId, int $holdMicros = 0): string
{
    $pdo = connectLedger($path);
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $query = $pdo->prepare('SELECT * FROM edpay_webhook_events WHERE event_id = ? OR payment_id = ? LIMIT 1');
        $query->execute([$eventId, $paymentId]);
        $existing = $query->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            $same = (int) $existing['order_id'] === $orderId
                && hash_equals($existing['reference'], $reference)
                && hash_equals($existing['payment_id'], $paymentId);
            $pdo->exec('ROLLBACK');
            return $same ? 'duplicate' : 'conflict';
        }

        $insert = $pdo->prepare('INSERT INTO edpay_webhook_events (event_id,payment_id,reference,order_id,amount_minor,currency) VALUES (?,?,?,?,1000,"MZN")');
        $insert->execute([$eventId, $paymentId, $reference, $orderId]);
        $update = $pdo->prepare('UPDATE orders SET settlement_count = settlement_count + 1 WHERE entity_id = ?');
        $update->execute([$orderId]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('Test order row is missing');
        }
        if ($holdMicros > 0) {
            usleep($holdMicros);
        }
        $pdo->exec('COMMIT');
        return 'processed';
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->exec('ROLLBACK');
        }
        throw $exception;
    }
}

if (($argv[1] ?? '') === 'worker') {
    [$script, $mode, $path, $ready, $start, $eventId, $paymentId, $reference, $orderId] = $argv;
    touch($ready);
    $until = microtime(true) + 10;
    while (!is_file($start) && microtime(true) < $until) {
        usleep(1000);
    }
    if (!is_file($start)) {
        fwrite(STDERR, "Concurrent test start barrier timed out\n");
        exit(2);
    }
    echo applySettlement($path, $eventId, $paymentId, $reference, (int) $orderId, 250000);
    exit(0);
}

$path = tempnam(sys_get_temp_dir(), 'edpay-magento-ledger-');
$readyA = $path . '.ready-a';
$readyB = $path . '.ready-b';
$start = $path . '.start';
$pdo = connectLedger($path);
$pdo->exec('CREATE TABLE edpay_webhook_events (event_id TEXT PRIMARY KEY, payment_id TEXT NOT NULL UNIQUE, reference TEXT NOT NULL, order_id INTEGER NOT NULL, amount_minor INTEGER NOT NULL, currency TEXT NOT NULL)');
$pdo->exec('CREATE TABLE orders (entity_id INTEGER PRIMARY KEY, settlement_count INTEGER NOT NULL DEFAULT 0)');
$pdo->exec('INSERT INTO orders (entity_id) VALUES (7)');
$pdo = null;

$pipesA = [];
$pipesB = [];
$processA = proc_open([PHP_BINARY, __FILE__, 'worker', $path, $readyA, $start, 'evt_1', 'pay_1', 'order-7', '7'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesA);
$processB = proc_open([PHP_BINARY, __FILE__, 'worker', $path, $readyB, $start, 'evt_1', 'pay_1', 'order-7', '7'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesB);
if (!is_resource($processA) || !is_resource($processB)) {
    throw new RuntimeException('Unable to start concurrent worker processes');
}
fclose($pipesA[0]);
fclose($pipesB[0]);
$deadline = microtime(true) + 10;
while ((!is_file($readyA) || !is_file($readyB)) && microtime(true) < $deadline) {
    usleep(1000);
}
if (!is_file($readyA) || !is_file($readyB)) {
    throw new RuntimeException('Concurrent workers did not reach the start barrier');
}
touch($start);
$resultA = trim(stream_get_contents($pipesA[1]));
$errorA = stream_get_contents($pipesA[2]);
$resultB = trim(stream_get_contents($pipesB[1]));
$errorB = stream_get_contents($pipesB[2]);
fclose($pipesA[1]);
fclose($pipesA[2]);
fclose($pipesB[1]);
fclose($pipesB[2]);
$exitA = proc_close($processA);
$exitB = proc_close($processB);
if ($exitA !== 0 || $exitB !== 0) {
    throw new RuntimeException('Concurrent workers failed: ' . $errorA . $errorB);
}
$results = [$resultA, $resultB];
sort($results);
if ($results !== ['duplicate', 'processed']) {
    throw new RuntimeException('Expected exactly one processed event and one duplicate; got ' . implode(',', $results));
}

if (applySettlement($path, 'evt_2', 'pay_1', 'order-7', 7) !== 'duplicate') {
    throw new RuntimeException('A second event for the same payment must not settle the order twice');
}
if (applySettlement($path, 'evt_1', 'pay_other', 'order-7', 7) !== 'conflict') {
    throw new RuntimeException('An event ID reused for another payment must be rejected');
}
$pdo = connectLedger($path);
$count = (int) $pdo->query('SELECT settlement_count FROM orders WHERE entity_id = 7')->fetchColumn();
if ($count !== 1) {
    throw new RuntimeException('Expected one order transition; observed ' . $count);
}
$pdo = null;
foreach ([$path, $readyA, $readyB, $start] as $file) {
    if (is_file($file)) {
        unlink($file);
    }
}
echo "Magento webhook ledger contract passed (concurrent duplicate, payment duplicate, event collision).\n";
