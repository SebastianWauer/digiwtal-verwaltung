<?php
declare(strict_types=1);

/**
 * Prueft Kundeninstanzen und schreibt das Ergebnis in die Verwaltung.
 *
 * Warum ein Service und nicht Code im Cron-Skript: Geprueft wird von zwei
 * Seiten - vom Cron der Verwaltung und von GitHub Actions (geplanter Lauf und
 * Rollout). Wuerde jede Seite ihr eigenes Urteil faellen, liefen Anzeige und
 * Alarmierung auseinander. Hier liegt beides an einer Stelle; scripts/health_check.php
 * ist nur noch ein duenner Aufruf darum herum, genauso wie scripts/migrate.php
 * um den MigrationRunner.
 *
 * Zwei Lehren aus dem August 2026 stecken in dieser Klasse:
 *
 *  1. Die API des CMS haengt hinter api.php. Ein Aufruf von /api/health landet
 *     beim Admin-Front-Controller und antwortet 404 - die Instanz galt dann als
 *     "down", obwohl sie lief.
 *  1a. Gemessen wird mit denselben statischen Methoden, egal wer misst -
 *      der Cron hier oder .github/scripts/health_sweep.php im Runner.
 *  2. Ein Monitoring, das still stirbt, ist schlimmer als keines: Es zeigt
 *     wochenlang einen eingefrorenen Wert. Deshalb protokolliert jeder Lauf
 *     seinen Zeitpunkt in monitor_runs, und das Dashboard sagt es, wenn dort
 *     nichts Neues mehr ankommt.
 */
final class HealthMonitor
{
    /** Ab wann ein Pruflauf als ausgeblieben gilt (Sekunden). */
    public const RUN_STALE_AFTER = 1200;

    /** @var array<int,string> */
    public const SOURCES = ['cron', 'ci', 'rollout', 'manual'];

    private const TIMEOUT = 10;

    public function __construct(
        private PDO $pdo,
        private string $alertEmail = '',
        private ?PushService $push = null,
        private ?PushSubscriptionRepository $pushRepo = null
    ) {
    }

    // ---------------------------------------------------------------
    // Ziele
    // ---------------------------------------------------------------

    /**
     * Aktive Kunden, die ueberwacht werden koennen.
     *
     * Frueher fiel die Abfrage auf sa.host zurueck, wenn keine Health-URL
     * gesetzt war. Das ist der SFTP-Host, keine Website - der Check ging
     * zwangslaeufig ins Leere. Wer keine Health-CMS-URL hinterlegt hat, wird
     * jetzt ehrlich als nicht ueberwachbar gefuehrt.
     *
     * @return array<int, array{id:int,name:string,cms_url:string,frontend_url:string,token:string}>
     */
    public function targets(): array
    {
        $stmt = $this->pdo->query("
            SELECT c.id, c.name, sa.health_cms_url, sa.health_frontend_url,
                   sa.health_token_enc, sa.health_token_nonce, sa.health_token_tag
            FROM customers c
            INNER JOIN server_access sa ON c.id = sa.customer_id
            WHERE c.abo_status = 'active'
              AND c.is_active = 1
              AND (c.abo_active_until IS NULL OR c.abo_active_until >= CURRENT_DATE)
              AND sa.health_cms_url != ''
              AND sa.health_token_enc != ''
            ORDER BY c.id ASC
        ");

        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        if (!is_array($rows)) {
            return [];
        }

        $targets = [];
        foreach ($rows as $row) {
            $customerId = (int)$row['id'];
            $token = $this->decryptToken($row, $customerId);
            if ($token === null || $token === '') {
                // Ein leeres Token wandert sonst als leerer Wert in die .env der
                // Instanz - und das CMS behandelt eine leere Erwartung als
                // "verboten". Der Check bekaeme dauerhaft 403.
                FileLogger::channel('verwaltung')->error("[HC] token_missing customer_id={$customerId}");
                continue;
            }

            $targets[] = [
                'id'           => $customerId,
                'name'         => (string)$row['name'],
                'cms_url'      => (string)$row['health_cms_url'],
                'frontend_url' => (string)($row['health_frontend_url'] ?? ''),
                'token'        => $token,
            ];
        }

        return $targets;
    }

    /** @param array<string,mixed> $row */
    private function decryptToken(array $row, int $customerId): ?string
    {
        $enc   = (string)($row['health_token_enc'] ?? '');
        $nonce = (string)($row['health_token_nonce'] ?? '');
        $tag   = (string)($row['health_token_tag'] ?? '');
        if ($enc === '' || $nonce === '' || $tag === '') {
            return null;
        }

        try {
            return VaultCrypto::decrypt($enc, $nonce, $tag, 'cust:' . $customerId);
        } catch (Throwable) {
            FileLogger::channel('verwaltung')->error("[HC] decrypt_failed customer_id={$customerId}");
            return null;
        }
    }

    // ---------------------------------------------------------------
    // Adressen
    // ---------------------------------------------------------------

    public static function normalizeBaseUrl(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (!preg_match('#^https?://#i', $value)) {
            $value = 'https://' . $value;
        }

        return rtrim($value, '/');
    }

    /**
     * Adresse des Health-Endpunkts einer Instanz.
     *
     * Die .htaccess des CMS leitet alles, was keine echte Datei ist, an
     * index.php - den Admin-Router. Die API haengt deshalb hinter api.php,
     * genau wie CMS_API_URL im Frontend (".../api.php/api/v1").
     */
    public static function cmsHealthUrl(string $base): string
    {
        $base = self::normalizeBaseUrl($base);
        if ($base === '') {
            return '';
        }
        // Fertige Adresse unveraendert durchreichen: /api/ci/instances liefert
        // sie bereits vollstaendig, damit die Pipeline nichts zusammenbauen muss.
        if (str_ends_with($base, '/api/health')) {
            return $base;
        }
        if (!str_ends_with($base, '/api.php')) {
            $base .= '/api.php';
        }

        return $base . '/api/health';
    }

    // ---------------------------------------------------------------
    // Messen
    // ---------------------------------------------------------------

    /**
     * Ruft den Health-Endpunkt einer Instanz auf.
     *
     * @return array{url:string,http_code:int,response_ms:int,error:?string,body:?array<string,mixed>}
     */
    public static function probeCms(string $cmsBaseUrl, string $token): array
    {
        $url = self::cmsHealthUrl($cmsBaseUrl);
        $start = microtime(true);

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            // Token im Header: der Query-Parameter ist im CMS als deprecated
            // markiert und stuende im Access-Log jedes Aufrufs.
            CURLOPT_HTTPHEADER     => ['X-Health-Token: ' . $token, 'Accept: application/json'],
        ]);

        $body      = curl_exec($ch);
        $httpCode  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErrno = curl_errno($ch);
        curl_close($ch);

        $responseMs = (int)((microtime(true) - $start) * 1000);

        $decoded = null;
        if (is_string($body) && $body !== '') {
            $json = json_decode($body, true);
            if (is_array($json)) {
                $decoded = $json;
            }
        }

        return [
            'url'         => $url,
            'http_code'   => $httpCode,
            'response_ms' => $responseMs,
            'error'       => $curlErrno === 28 ? 'timeout' : ($curlErrno !== 0 ? 'curl_' . $curlErrno : null),
            'body'        => $decoded,
        ];
    }

    /**
     * Ruft die oeffentliche Website auf.
     *
     * @return array{checked:bool,url:string,http_code:int,response_ms:int,error:?string}
     */
    public static function probeFrontend(string $frontendUrl): array
    {
        $url = self::normalizeBaseUrl($frontendUrl);
        if ($url === '') {
            return ['checked' => false, 'url' => '', 'http_code' => 0, 'response_ms' => 0, 'error' => null];
        }

        $start = microtime(true);
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // Eine Weiterleitung auf www oder https ist beim Frontend normal.
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_NOBODY         => true,
        ]);

        curl_exec($ch);
        $httpCode  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErrno = curl_errno($ch);
        curl_close($ch);

        return [
            'checked'     => true,
            'url'         => $url,
            'http_code'   => $httpCode,
            'response_ms' => (int)((microtime(true) - $start) * 1000),
            'error'       => $curlErrno === 28 ? 'timeout' : ($curlErrno !== 0 ? 'curl_' . $curlErrno : null),
        ];
    }

    // ---------------------------------------------------------------
    // Bewerten
    // ---------------------------------------------------------------

    /**
     * Aus zwei Messungen wird ein Urteil. Die einzige Stelle, an der das
     * passiert - der Cron misst selbst, die Pipeline schickt ihre Messung
     * hierher, bewertet wird identisch.
     *
     * @param array<string,mixed> $cms
     * @param array<string,mixed> $frontend
     * @return array{status:string,response_ms:int,cms_version:?string,frontend_version:?string,php_version:?string,raw_response:array<string,mixed>}
     */
    public function evaluate(array $cms, array $frontend, string $source): array
    {
        $source = in_array($source, self::SOURCES, true) ? $source : 'manual';

        $httpCode   = (int)($cms['http_code'] ?? 0);
        $responseMs = (int)($cms['response_ms'] ?? 0);
        $error      = $cms['error'] ?? null;
        $body       = is_array($cms['body'] ?? null) ? $cms['body'] : null;

        $frontendChecked = (bool)($frontend['checked'] ?? false);
        $frontendCode    = (int)($frontend['http_code'] ?? 0);
        $frontendOk      = $frontendChecked
            && ($frontend['error'] ?? null) === null
            && $frontendCode >= 200 && $frontendCode < 400;

        $frontendHealth = [
            'checked'     => $frontendChecked,
            'ok'          => $frontendChecked ? $frontendOk : true,
            'status'      => $frontendChecked ? ($frontendOk ? 'healthy' : 'down') : 'skipped',
            'http_code'   => $frontendCode,
            'response_ms' => (int)($frontend['response_ms'] ?? 0),
            'url'         => (string)($frontend['url'] ?? ''),
            'error'       => $frontend['error'] ?? null,
        ];

        $raw = [
            'source'          => $source,
            'url'             => (string)($cms['url'] ?? ''),
            'http_code'       => $httpCode,
            'frontend_health' => $frontendHealth,
        ];

        if ($error === 'timeout') {
            return $this->result('timeout', $responseMs, null, $raw + ['error' => 'timeout'], $frontendHealth);
        }

        if ($error !== null || $httpCode !== 200 || $body === null) {
            $raw['error'] = $body === null && $httpCode === 200 ? 'invalid_json' : 'http_error';
            if ($httpCode === 403) {
                // Haeufigste Ursache: HEALTH_TOKEN fehlt in der .env der Instanz
                // oder weicht vom hinterlegten ab. Das CMS behandelt eine leere
                // Erwartung ebenfalls als "verboten".
                $raw['hint'] = 'health_token_mismatch_or_missing';
            }
            if ($httpCode === 404) {
                $raw['hint'] = 'endpoint_not_found_check_api_php_path';
            }
            if ($error !== null) {
                $raw['error'] = $error;
            }

            return $this->result('down', $responseMs, $body, $raw, $frontendHealth);
        }

        $status = (string)($body['status'] ?? '');
        if (!in_array($status, ['healthy', 'degraded'], true)) {
            $raw['error'] = 'unknown_status';

            return $this->result('down', $responseMs, $body, $raw, $frontendHealth);
        }

        // Die Website ist Teil des Versprechens: Ein gesundes CMS hinter einer
        // toten Startseite ist fuer den Kunden kein gesunder Zustand.
        $combinedStatus = $status === 'healthy' && $frontendChecked && !$frontendOk ? 'degraded' : $status;

        return $this->result($status, $responseMs, $body, $raw, $frontendHealth, $combinedStatus);
    }

    /**
     * @param array<string,mixed>|null $body
     * @param array<string,mixed> $raw
     * @param array<string,mixed> $frontendHealth
     * @return array{status:string,response_ms:int,cms_version:?string,frontend_version:?string,php_version:?string,raw_response:array<string,mixed>}
     */
    private function result(string $cmsStatus, int $responseMs, ?array $body, array $raw, array $frontendHealth, ?string $combinedStatus = null): array
    {
        if (is_array($body)) {
            $raw = array_merge($body, $raw);
        }

        $raw['cms_health'] = ['status' => $cmsStatus, 'response_ms' => $responseMs];

        return [
            'status'           => $combinedStatus ?? $cmsStatus,
            'response_ms'      => max($responseMs, (int)($frontendHealth['response_ms'] ?? 0)),
            'cms_version'      => isset($body['cms_version']) ? (string)$body['cms_version'] : null,
            'frontend_version' => isset($body['frontend_version']) && $body['frontend_version'] !== null
                ? (string)$body['frontend_version']
                : null,
            'php_version'      => isset($body['php_version']) ? (string)$body['php_version'] : null,
            'raw_response'     => $raw,
        ];
    }

    // ---------------------------------------------------------------
    // Speichern und alarmieren
    // ---------------------------------------------------------------


    /**
     * Speichert jeden Messwert. Alarmzustand und Rohmessung werden gemeinsam
     * geschrieben; Cron, CI und manuelle Prüfungen dürfen parallel laufen.
     *
     * @param array<string,mixed> $result Rückgabewert von evaluate()
     */
    public function record(int $customerId, string $customerName, array $result, string $source): void
    {
        $status = (string)($result['status'] ?? 'down');
        $raw = is_array($result['raw_response'] ?? null) ? $result['raw_response'] : [];
        $alerts = [];

        $this->pdo->beginTransaction();
        try {
            // Vor dem ersten Alarm existiert noch keine Zustandszeile. Daher
            // sperren wir stattdessen den vorhandenen Kundendatensatz.
            $lock = $this->pdo->prepare("SELECT id FROM customers WHERE id = ? FOR UPDATE");
            $lock->execute([$customerId]);
            if ($lock->fetchColumn() === false) {
                throw new RuntimeException("Health-Messung: Kunde nicht gefunden ({$customerId})");
            }
            $lock->closeCursor();

            $stamp = (string)$this->pdo->query("SELECT NOW()")->fetchColumn();
            $stmt = $this->pdo->prepare("
                INSERT INTO health_checks (customer_id, checked_at, status, cms_version, frontend_version, php_version, response_ms, raw_response)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $customerId, $stamp, $status, $result['cms_version'] ?? null,
                $result['frontend_version'] ?? null, $result['php_version'] ?? null,
                (int)($result['response_ms'] ?? 0),
                json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            ]);

            $mapped = match ($status) {
                'healthy'  => 'online',
                'degraded' => 'degraded',
                default    => 'offline',
            };
            $sync = $this->pdo->prepare("
                INSERT INTO customer_health (customer_id, status, last_check_at)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE status = VALUES(status), last_check_at = VALUES(last_check_at)
            ");
            $sync->execute([$customerId, $mapped, $stamp]);

            $signals = [
                'cms' => [
                    'status' => (string)($raw['cms_health']['status'] ?? $status),
                    'url' => (string)($raw['url'] ?? ''),
                    'response_ms' => (int)($raw['cms_health']['response_ms'] ?? 0),
                ],
            ];
            $frontend = $raw['frontend_health'] ?? [];
            if (!empty($frontend['checked'])) {
                $frontendHttpCode = (int)($frontend['http_code'] ?? 0);
                $signals['frontend'] = [
                    'status' => ($frontend['error'] ?? null) === 'timeout' ? 'timeout' : (string)$frontend['status'],
                    'url' => (string)$frontend['url'],
                    'response_ms' => (int)$frontend['response_ms'],
                    'http_code' => $frontendHttpCode,
                    'confirm_failure' => $frontendHttpCode >= 500 && $frontendHttpCode < 600,
                ];
            }
            // Ein übersprungener Check (z. B. beim Rollout) ist keine Aussage
            // über die Website und ändert deren Alarmzustand nicht.

            foreach ($signals as $component => $signal) {
                $state = $this->pdo->prepare("SELECT confirmed, pending_since, incident_started_at FROM health_alert_states WHERE customer_id = ? AND component = ?");
                $state->execute([$customerId, $component]);
                $previous = $state->fetch(PDO::FETCH_ASSOC) ?: [];
                [$next, $event] = self::advanceAlert($previous, $signal['status'], $stamp, $signal['confirm_failure'] ?? false);
                $upsert = $this->pdo->prepare("
                    INSERT INTO health_alert_states (customer_id, component, confirmed, pending_since, incident_started_at)
                    VALUES (?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE confirmed = VALUES(confirmed), pending_since = VALUES(pending_since),
                        incident_started_at = VALUES(incident_started_at)
                ");
                $upsert->execute([$customerId, $component, $next['confirmed'], $next['pending_since'], $next['incident_started_at']]);
                if ($event !== null) {
                    $alerts[] = [$component, $signal, $event];
                }
            }

            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        // I/O erst nach Commit, damit der Versand die Sperre nicht verlängert.
        foreach ($alerts as [$component, $signal, $event]) {
            $this->alert($customerId, $customerName, $component, $signal, $event, $result, $source, $stamp);
        }
    }

    /**
     * Timeouts und HTTP-5xx bei Websites brauchen eine weitere Fehlmessung.
     * Andere klare Fehler melden sofort; Erholung braucht zwei gute Checks.
     *
     * @internal Separat testbare Zustandslogik, ohne Netzwerk oder Datenbank.
     */
    public static function advanceAlert(array $state, string $observation, string $stamp, bool $confirmFailure = false): array
    {
        $confirmed = $state['confirmed'] ?? null;
        $pending = $state['pending_since'] ?? null;
        $start = $state['incident_started_at'] ?? null;
        if ($pending !== null && strtotime($stamp) - strtotime($pending) > self::RUN_STALE_AFTER) {
            $pending = null;
        }

        $event = null;
        if ($observation === 'healthy') {
            if ($confirmed === 'problem') {
                if ($pending === null) {
                    $pending = $stamp;
                } else {
                    $event = ['kind' => 'recovery', 'start' => $start, 'end' => $pending];
                    [$confirmed, $pending, $start] = ['healthy', null, null];
                }
            } else {
                [$confirmed, $pending] = ['healthy', null];
            }
        } elseif ($confirmed === 'problem') {
            $pending = null;
        } elseif (($observation === 'timeout' || $confirmFailure) && $pending === null) {
            $pending = $stamp;
        } else {
            $start = $pending ?? $stamp;
            [$confirmed, $pending] = ['problem', null];
            $event = ['kind' => 'problem', 'start' => $start, 'end' => null];
        }

        return [['confirmed' => $confirmed, 'pending_since' => $pending, 'incident_started_at' => $start], $event];
    }

    private function alert(int $customerId, string $customerName, string $component, array $signal, array $event, array $result, string $source, string $stamp): void
    {
        $label = $component === 'cms' ? 'CMS' : 'Website';
        $name = "{$customerName} ({$label})";
        $status = $signal['status'];
        $url = $signal['url'];
        $body  = "Kunde: {$customerName}\n";
        $body .= "Komponente: {$label}\n";
        $body .= "Geprueft: {$url}\n";
        $body .= "Quelle: {$source}\n";
        $body .= "CMS: " . (string)($result['cms_version'] ?? '-') . "\n";

        if ($event['kind'] === 'problem') {
            $firstSeen = $event['start'];
            $body .= "Status: {$status}\n";
            if (($signal['http_code'] ?? 0) > 0) {
                $body .= "HTTP: " . $signal['http_code'] . "\n";
            }
            $body .= "Zeitpunkt: {$stamp}\n";
            $body .= "Erstmals gemessen: {$firstSeen}\n";
            $body .= "Antwortzeit: " . $signal['response_ms'] . "ms\n";
            $body .= "PHP: " . (string)($result['php_version'] ?? '-') . "\n";
            $body .= "\nDetails:\n" . json_encode($result['raw_response'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $this->sendMail("DIGIWTAL Health Alert: {$name} ist {$status}", $body);
            $this->sendPush("⚠️ {$name} ist {$status}", $url !== '' ? $url : 'Health-Prüfung fehlgeschlagen', "health-alert-{$customerId}-{$component}");
            return;
        }

        $duration = 'unbekannt';
        if ($event['start'] !== null && $event['end'] !== null) {
            $seconds = max(0, strtotime($event['end']) - strtotime($event['start']));
            $duration = $seconds < 60 ? 'unter 1 Minute' : sprintf('%d min %02d s', intdiv($seconds, 60), $seconds % 60);
        }
        $firstHealthy = $event['end'];
        $body .= "Wiederhergestellt: {$firstHealthy}\n";
        $body .= "Bestätigt: {$stamp}\n";
        $body .= "Gemessener Zeitraum: {$duration}\n";
        $this->sendMail("DIGIWTAL Recovery: {$name} wieder healthy - Dauer {$duration}", $body);
        $this->sendPush("✅ {$name} wieder online", "Gemessener Zeitraum: {$duration}", "health-recovery-{$customerId}-{$component}");
    }

    private function sendMail(string $subject, string $body): void
    {
        if ($this->alertEmail === '') {
            return;
        }
        $headers = "From: noreply@digiwtal.de\r\nContent-Type: text/plain; charset=utf-8\r\n";
        @mail($this->alertEmail, $subject, $body, $headers);
    }

    private function sendPush(string $title, string $body, string $tag): void
    {
        if ($this->push === null || $this->pushRepo === null || !$this->push->isConfigured()) {
            return;
        }
        $this->push->sendToAll($this->pushRepo->listAll(), $title, $body, '/admin/dashboard', $tag);
    }

    // ---------------------------------------------------------------
    // Der Waechter wird bewacht
    // ---------------------------------------------------------------

    public function noteRun(string $source, int $customersChecked, string $note = ''): void
    {
        if (!in_array($source, self::SOURCES, true)) {
            $source = 'manual';
        }

        $stmt = $this->pdo->prepare("
            INSERT INTO monitor_runs (source, last_run_at, customers_checked, note)
            VALUES (?, NOW(), ?, ?)
            ON DUPLICATE KEY UPDATE
                last_run_at = VALUES(last_run_at),
                customers_checked = VALUES(customers_checked),
                note = VALUES(note)
        ");
        $stmt->execute([$source, $customersChecked, mb_substr($note, 0, 255)]);
    }

    /**
     * Zustand der Pruflaeufe selbst.
     *
     * @return array{runs:array<int,array<string,mixed>>, last_run_at:?string, age_seconds:?int, stale:bool}
     */
    public function monitorState(): array
    {
        try {
            $stmt = $this->pdo->query("SELECT source, last_run_at, customers_checked, note FROM monitor_runs ORDER BY last_run_at DESC");
            $runs = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (Throwable) {
            // Migration 026 noch nicht eingespielt - dann ist der Zustand
            // schlicht unbekannt, kein Grund die Seite zu stoppen.
            return ['runs' => [], 'last_run_at' => null, 'age_seconds' => null, 'stale' => true];
        }

        $runs = is_array($runs) ? $runs : [];
        $latest = $runs[0]['last_run_at'] ?? null;
        $age = null;
        if (is_string($latest) && $latest !== '') {
            $ts = strtotime($latest);
            $age = $ts === false ? null : max(0, time() - $ts);
        }

        return [
            'runs'        => $runs,
            'last_run_at' => is_string($latest) ? $latest : null,
            'age_seconds' => $age,
            'stale'       => $age === null || $age > self::RUN_STALE_AFTER,
        ];
    }
}
