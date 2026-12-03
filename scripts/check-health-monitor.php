<?php
declare(strict_types=1);

require_once __DIR__ . '/../services/HealthMonitor.php';

/** Fail even if PHP assertions are disabled. */
function same(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test . ': ' . var_export($actual, true) . ' != ' . var_export($expected, true));
    }
}

$base = '2026-12-03 08:51:55';
$next = '2026-12-03 08:52:42';
$later = '2026-12-03 08:53:00';
$confirmed = '2026-12-03 08:54:01';

[$state, $event] = HealthMonitor::advanceAlert([], 'healthy', $base);
same(null, $event, 'Kein Alarm beim Start mit erfolgreicher Messung');
[$state, $event] = HealthMonitor::advanceAlert($state, 'timeout', $base);
same(null, $event, 'Kein Alarm beim einzelnen Timeout');
[$cleared, $event] = HealthMonitor::advanceAlert($state, 'healthy', $next);
same(null, $event, 'Keine Entwarnung, wenn kein Vorfall gemeldet wurde');
same(null, $cleared['pending_since'], 'Einzelner Timeout wurde verworfen');

[$expired, $event] = HealthMonitor::advanceAlert($state, 'timeout', '2026-12-03 09:15:00');
same(null, $event, 'Kein Alarm aus einem veralteten Einzelmesswert');
same('2026-12-03 09:15:00', $expired['pending_since'], 'Neue Messreihe nach langer Prüfpause');

[$state, $event] = HealthMonitor::advanceAlert($state, 'timeout', $next);
same(['kind' => 'problem', 'start' => $base, 'end' => null], $event, 'Zweiter Timeout öffnet einen Vorfall');
[$state, $event] = HealthMonitor::advanceAlert($state, 'down', $later);
same(null, $event, 'Kein zweiter Alarm im gleichen Vorfall');

[$state, $event] = HealthMonitor::advanceAlert($state, 'healthy', $later);
same(null, $event, 'Eine einzelne erfolgreiche Messung beendet den Vorfall nicht');
[$flap, $event] = HealthMonitor::advanceAlert($state, 'down', $confirmed);
same(null, $event, 'Rückfall während Erholung bleibt derselbe Vorfall');
same(null, $flap['pending_since'], 'Rückfall setzt Erholung zurück');

[$state, $event] = HealthMonitor::advanceAlert($state, 'healthy', $confirmed);
same(['kind' => 'recovery', 'start' => $base, 'end' => $later], $event, 'Dauer endet am ersten bestätigten guten Messwert');
same(null, $state['incident_started_at'], 'Vorfall ist geschlossen');

[$state, $event] = HealthMonitor::advanceAlert([], 'down', $base);
same('problem', $event['kind'] ?? null, 'Klarer Fehler meldet sofort');

$dsn = getenv('HEALTH_TEST_DSN');
if ($dsn === false || $dsn === '') {
    echo "Alarmzustände: OK (Datenbanktest nicht angefordert)\n";
    exit(0);
}

$pdo = new PDO($dsn, getenv('HEALTH_TEST_USER') ?: 'healthtest', getenv('HEALTH_TEST_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
same('digiwtal_health_test', $pdo->query('SELECT DATABASE()')->fetchColumn(), 'Nur Testdatenbank erlaubt');
same([], $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), 'Testdatenbank muss leer sein');

foreach (['004_create_customers.sql', '009_create_health_checks.sql', '032_health_alert_states.sql'] as $file) {
    $sql = file_get_contents(__DIR__ . '/../migrations/' . $file);
    if ($sql === false) {
        throw new RuntimeException('Migration fehlt: ' . $file);
    }
    foreach (explode(';', $sql) as $statement) {
        if (trim($statement) !== '') {
            $pdo->exec($statement);
        }
    }
}

$pdo->exec("INSERT INTO customers (id, name) VALUES (1, 'Sport Voice')");
$monitor = new HealthMonitor($pdo);
$cms = ['url' => 'https://cms.example.com/api.php/api/health', 'http_code' => 200,
    'response_ms' => 200, 'error' => null, 'body' => ['status' => 'healthy', 'cms_version' => '2.5.1']];
$site = ['checked' => true, 'url' => 'https://example.com/', 'http_code' => 0, 'response_ms' => 10999, 'error' => 'timeout'];

function recordProbe(HealthMonitor $monitor, array $cms, array $site, string $source, string $overall, string $cmsStatus): void
{
    $result = $monitor->evaluate($cms, $site, $source);
    same($overall, $result['status'], 'Gesamter Status');
    same($cmsStatus, $result['raw_response']['cms_health']['status'], 'Unabhängiger CMS-Status');
    $monitor->record(1, 'Sport Voice', $result, $source);
}

function state(PDO $pdo, string $component): array
{
    $stmt = $pdo->prepare("SELECT confirmed, pending_since, incident_started_at FROM health_alert_states WHERE customer_id = 1 AND component = ?");
    $stmt->execute([$component]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

recordProbe($monitor, $cms, $site, 'cron', 'degraded', 'healthy');
same('healthy', state($pdo, 'cms')['confirmed'], 'Website-Timeout beeinträchtigt den CMS-Alarm nicht');
same(null, state($pdo, 'frontend')['confirmed'], 'Einzelner Timeout öffnet keinen Vorfall');
same('degraded', $pdo->query('SELECT status FROM customer_health WHERE customer_id = 1')->fetchColumn(), 'Dashboard zeigt den Rohstatus');

recordProbe($monitor, $cms, $site, 'ci', 'degraded', 'healthy');
same('problem', state($pdo, 'frontend')['confirmed'], 'Weitere Fehlmessung bestätigt den Website-Ausfall');
same(2, (int)$pdo->query('SELECT COUNT(*) FROM health_checks')->fetchColumn(), 'Beide Rohmessungen bleiben erhalten');

$site['http_code'] = 200;
$site['error'] = null;
$site['response_ms'] = 120;
recordProbe($monitor, $cms, $site, 'cron', 'healthy', 'healthy');
same('problem', state($pdo, 'frontend')['confirmed'], 'Erste Erholung bleibt unbestätigt');
recordProbe($monitor, $cms, $site, 'ci', 'healthy', 'healthy');
same('healthy', state($pdo, 'frontend')['confirmed'], 'Zweite Erholung bestätigt Entwarnung');

$site['http_code'] = 500;
recordProbe($monitor, $cms, $site, 'cron', 'degraded', 'healthy');
same('healthy', state($pdo, 'frontend')['confirmed'], 'Ein einzelner Website-500 öffnet keinen Vorfall');
same(true, state($pdo, 'frontend')['pending_since'] !== null, 'Website-500 bleibt als Kandidat gespeichert');
$site['http_code'] = 200;
recordProbe($monitor, $cms, $site, 'ci', 'healthy', 'healthy');
same(null, state($pdo, 'frontend')['pending_since'], 'Ein gesunder Check verwirft den einzelnen Website-500');
$site['http_code'] = 500;
recordProbe($monitor, $cms, $site, 'cron', 'degraded', 'healthy');
$site['http_code'] = 503;
recordProbe($monitor, $cms, $site, 'ci', 'degraded', 'healthy');
same('problem', state($pdo, 'frontend')['confirmed'], 'Zwei Website-5xx bestätigen den Vorfall');
$site['http_code'] = 200;
recordProbe($monitor, $cms, $site, 'cron', 'healthy', 'healthy');
recordProbe($monitor, $cms, $site, 'ci', 'healthy', 'healthy');
$site['http_code'] = 404;
recordProbe($monitor, $cms, $site, 'cron', 'degraded', 'healthy');
same('problem', state($pdo, 'frontend')['confirmed'], 'Website-404 meldet weiterhin sofort');
$site['http_code'] = 200;
recordProbe($monitor, $cms, $site, 'cron', 'healthy', 'healthy');
recordProbe($monitor, $cms, $site, 'ci', 'healthy', 'healthy');

$cms['http_code'] = 500;
$cms['body'] = null;
recordProbe($monitor, $cms, $site, 'cron', 'down', 'down');
same('problem', state($pdo, 'cms')['confirmed'], 'Klarer CMS-Ausfall meldet sofort');
same('healthy', state($pdo, 'frontend')['confirmed'], 'CMS-Fehler verändert den Website-Alarm nicht');
recordProbe($monitor, $cms, [], 'cron', 'down', 'down');
same('healthy', state($pdo, 'frontend')['confirmed'], 'Übersprungene Prüfung verändert den Website-Zustand nicht');

echo "Alarmzustände und Speicherung: OK\n";
