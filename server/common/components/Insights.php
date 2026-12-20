<?php

declare(strict_types=1);

namespace common\components;

use AuthSign\Issuer\Repository\PdoIssuedTokenStore;
use PDO;

/**
 * Read-only dashboard queries over the issuer database: counters and charts, the
 * issued-token list and the failures log.
 *
 * Every query is bounded by a time window on an indexed column (issued_tokens.issued_at,
 * audit_log (event, at)), so the cost follows the window, not the table size. Every
 * user value is a bound parameter; sort columns and directions come from a whitelist;
 * LIKE wildcards in user input are escaped. Counts stop at {@see COUNT_CAP}.
 */
final class Insights
{
    public const COUNT_CAP = 10000;
    public const MAX_RANGE_DAYS = 92;
    public const EXPORT_MAX = 50000;

    /** Refused requests and other security events (the Failures page). */
    public const FAILURE_EVENTS = ['token_denied', 'introspect_denied', 'rate_limited', 'admin_login_failed', 'admin_login_rate_limited', 'admin_forbidden', 'guard_events_denied'];

    /** Attempts without (valid) permission: counted as "unauthorized attempts" on the dashboard. */
    public const UNAUTHORIZED_EVENTS = ['token_denied', 'introspect_denied', 'admin_login_failed', 'admin_login_rate_limited', 'admin_forbidden', 'guard_events_denied'];

    /** Dashboard time ranges (seconds); the trend compares with the period before. */
    public const RANGES = ['24h' => 86400, '7d' => 604800, '30d' => 2592000];

    public const PAGE_SIZES = [25, 50, 100];

    /** Reason codes a guard reports (DenyReporter::REASONS). */
    public const DENIAL_REASONS = \AuthSign\Guard\DenyReporter::REASONS;

    /** Changes made by people (dashboard or console), for "recent admin actions". */
    public const ADMIN_EVENTS = [
        'client_created', 'client_updated', 'client_enabled', 'client_disabled', 'client_deleted',
        'secret_rotated', 'secret_deleted', 'tokens_revoked', 'revocation_cleared', 'token_revoked', 'tokens_exported',
        'key_generated', 'key_activated', 'key_retired', 'key_deleted',
        'admin_created', 'admin_role_changed', 'admin_enabled', 'admin_disabled', 'admin_password_reset', 'admin_unlocked',
        'scope_catalog_imported', 'scope_override_set', 'scope_override_reviewed', 'scope_override_removed', 'scope_routes_imported',
    ];

    public const TOKEN_SORTS = ['issued_at', 'expires_at', 'client_id'];

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    // ---- dashboard -----------------------------------------------------------

    /** @return array<string,int> issued_24h, issued_7d, denied_24h, denied_7d, revoked_tokens_live */
    public function counters(int $now): array
    {
        $d1 = $now - 86400;
        $d7 = $now - 7 * 86400;
        $t = $this->one(
            'SELECT COUNT(*) AS n7, COALESCE(SUM(issued_at >= :d1), 0) AS n1 FROM issued_tokens WHERE issued_at >= :d7',
            [':d1' => $d1, ':d7' => $d7]
        );
        $d = $this->one(
            "SELECT COUNT(*) AS n7, COALESCE(SUM(at >= :d1), 0) AS n1 FROM audit_log WHERE event = 'token_denied' AND at >= :d7",
            [':d1' => self::dt($d1), ':d7' => self::dt($d7)]
        );
        $r = $this->one('SELECT COUNT(*) AS n FROM issued_tokens WHERE revoked_at IS NOT NULL AND expires_at >= :now', [':now' => $now]);

        return [
            'issued_24h' => (int) $t['n1'],
            'issued_7d' => (int) $t['n7'],
            'denied_24h' => (int) $d['n1'],
            'denied_7d' => (int) $d['n7'],
            'revoked_tokens_live' => (int) $r['n'],
        ];
    }

    /**
     * Tokens issued and token requests denied per UTC day, oldest first.
     *
     * @return array<int,array{day:string,issued:int,denied:int}>
     */
    public function daily(int $now, int $days = 14): array
    {
        $days = max(1, min(60, $days));
        $start = intdiv($now, 86400) * 86400 - ($days - 1) * 86400;
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $out[gmdate('Y-m-d', $start + $i * 86400)] = ['day' => gmdate('Y-m-d', $start + $i * 86400), 'issued' => 0, 'denied' => 0];
        }
        $st = $this->pdo->prepare('SELECT FLOOR(issued_at / 86400) AS d, COUNT(*) AS n FROM issued_tokens WHERE issued_at >= :s GROUP BY d');
        $st->execute([':s' => $start]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $key = gmdate('Y-m-d', (int) $row['d'] * 86400);
            if (isset($out[$key])) {
                $out[$key]['issued'] = (int) $row['n'];
            }
        }
        $st = $this->pdo->prepare("SELECT DATE(at) AS d, COUNT(*) AS n FROM audit_log WHERE event = 'token_denied' AND at >= :s GROUP BY DATE(at)");
        $st->execute([':s' => self::dt($start)]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $key = (string) $row['d'];
            if (isset($out[$key])) {
                $out[$key]['denied'] = (int) $row['n'];
            }
        }

        return array_values($out);
    }

    /** @return array<int,array{label:string,n:int}> clients with the most tokens since $since */
    public function topClients(int $since, int $limit = 8): array
    {
        $limit = max(1, min(50, $limit));
        $st = $this->pdo->prepare("SELECT client_id, COUNT(*) AS n FROM issued_tokens WHERE issued_at >= :s GROUP BY client_id ORDER BY n DESC, client_id LIMIT {$limit}");
        $st->execute([':s' => $since]);

        return array_map(static function (array $r): array {
            return ['label' => (string) $r['client_id'], 'n' => (int) $r['n']];
        }, $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** @return array<int,array{label:string,n:int}> */
    public function topDenialReasons(int $since, int $limit = 6): array
    {
        $limit = max(1, min(50, $limit));
        $st = $this->pdo->prepare("SELECT COALESCE(reason, '') AS reason, COUNT(*) AS n FROM audit_log WHERE event = 'token_denied' AND at >= :s GROUP BY reason ORDER BY n DESC, reason LIMIT {$limit}");
        $st->execute([':s' => self::dt($since)]);

        return array_map(static function (array $r): array {
            return ['label' => (string) $r['reason'], 'n' => (int) $r['n']];
        }, $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** @param string[] $events @return array<int,array<string,mixed>> newest first, within the last $days */
    public function recentEvents(array $events, int $now, int $limit = 8, int $days = 30): array
    {
        $limit = max(1, min(100, $limit));
        [$in, $params] = self::in('e', $events);
        $params[':since'] = self::dt($now - $days * 86400);
        $st = $this->pdo->prepare("SELECT id, event, actor, client_id, ip, reason, at FROM audit_log WHERE event IN ({$in}) AND at >= :since ORDER BY at DESC, id DESC LIMIT {$limit}");
        $st->execute($params);

        return array_map([self::class, 'auditRow'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** The dashboard range key from the query string (24h, 7d or 30d; default 7d). */
    public static function rangeKey($v): string
    {
        return is_string($v) && isset(self::RANGES[$v]) ? $v : '7d';
    }

    /**
     * Headline numbers for [now - range, now) and the period before it, for the trend.
     *
     * @return array<string,array{cur:int,prev:int}> issued, denied, unauthorized, api_denied
     */
    public function summary(int $now, int $range): array
    {
        $mid = $now - $range;
        $start = $now - 2 * $range;
        $t = $this->one(
            'SELECT COALESCE(SUM(issued_at >= :mid), 0) AS cur, COALESCE(SUM(issued_at < :mid2), 0) AS prev FROM issued_tokens WHERE issued_at >= :s',
            [':mid' => $mid, ':mid2' => $mid, ':s' => $start]
        );
        [$in, $p] = self::in('u', self::UNAUTHORIZED_EVENTS);
        $st = $this->pdo->prepare(
            "SELECT event, COALESCE(SUM(at >= :mid), 0) AS cur, COALESCE(SUM(at < :mid2), 0) AS prev FROM audit_log WHERE event IN ({$in}) AND at >= :s GROUP BY event"
        );
        $st->execute($p + [':mid' => self::dt($mid), ':mid2' => self::dt($mid), ':s' => self::dt($start)]);
        $denied = ['cur' => 0, 'prev' => 0];
        $unauth = ['cur' => 0, 'prev' => 0];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $unauth['cur'] += (int) $r['cur'];
            $unauth['prev'] += (int) $r['prev'];
            if ($r['event'] === 'token_denied') {
                $denied = ['cur' => (int) $r['cur'], 'prev' => (int) $r['prev']];
            }
        }
        $g = $this->one(
            'SELECT COALESCE(SUM(at >= :mid), 0) AS cur, COALESCE(SUM(at < :mid2), 0) AS prev FROM guard_denials WHERE at >= :s',
            [':mid' => $mid, ':mid2' => $mid, ':s' => $start]
        );

        return [
            'issued' => ['cur' => (int) ($t['cur'] ?? 0), 'prev' => (int) ($t['prev'] ?? 0)],
            'denied' => $denied,
            'unauthorized' => $unauth,
            'api_denied' => ['cur' => (int) ($g['cur'] ?? 0), 'prev' => (int) ($g['prev'] ?? 0)],
        ];
    }

    /**
     * Change versus the previous period, in whole percent; null when there is nothing
     * to compare with (previous period empty).
     */
    public static function trend(int $cur, int $prev): ?int
    {
        if ($prev === 0) {
            return null;
        }

        return (int) round(($cur - $prev) * 100 / $prev);
    }

    /**
     * Issued vs denied token requests in buckets over the range: hourly for 24h, daily
     * otherwise (UTC). Shape of {@see daily()}: 'day' is "Y-m-d" or "Y-m-d H:00".
     *
     * @return array<int,array{day:string,issued:int,denied:int}>
     */
    public function series(int $now, string $rangeKey): array
    {
        if ($rangeKey !== '24h') {
            return $this->daily($now, intdiv(self::RANGES[$rangeKey] ?? 604800, 86400));
        }
        $start = intdiv($now, 3600) * 3600 - 23 * 3600;
        $out = [];
        for ($i = 0; $i < 24; $i++) {
            $out[gmdate('Y-m-d H:00', $start + $i * 3600)] = ['day' => gmdate('Y-m-d H:00', $start + $i * 3600), 'issued' => 0, 'denied' => 0];
        }
        $st = $this->pdo->prepare('SELECT FLOOR(issued_at / 3600) AS h, COUNT(*) AS n FROM issued_tokens WHERE issued_at >= :s GROUP BY h');
        $st->execute([':s' => $start]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $key = gmdate('Y-m-d H:00', (int) $row['h'] * 3600);
            if (isset($out[$key])) {
                $out[$key]['issued'] = (int) $row['n'];
            }
        }
        $st = $this->pdo->prepare("SELECT DATE_FORMAT(at, '%Y-%m-%d %H:00') AS h, COUNT(*) AS n FROM audit_log WHERE event = 'token_denied' AND at >= :s GROUP BY h");
        $st->execute([':s' => self::dt($start)]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $key = (string) $row['h'];
            if (isset($out[$key])) {
                $out[$key]['denied'] = (int) $row['n'];
            }
        }

        return array_values($out);
    }

    /**
     * Attempts without permission since $since, by kind, each with the filter that
     * lists them (Failures or Access denied (API) page).
     *
     * @return array<int,array{key:string,n:int,page:string,query:array<string,string>}>
     */
    public function unauthorized(int $since): array
    {
        [$in, $p] = self::in('u', self::UNAUTHORIZED_EVENTS);
        $st = $this->pdo->prepare(
            "SELECT event, CASE WHEN event = 'token_denied' THEN SUBSTRING_INDEX(COALESCE(reason, ''), ':', 1) ELSE '' END AS k, COUNT(*) AS n
             FROM audit_log WHERE event IN ({$in}) AND at >= :s GROUP BY event, k"
        );
        $st->execute($p + [':s' => self::dt($since)]);
        $counts = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $key = $r['event'] === 'token_denied' ? 'token_denied:' . ($r['k'] === 'invalid_scope' ? 'invalid_scope' : ($r['k'] === 'invalid_client' ? 'invalid_client' : 'other')) : (string) $r['event'];
            $counts[$key] = ($counts[$key] ?? 0) + (int) $r['n'];
        }
        $from = gmdate('Y-m-d', $since);
        $kinds = [
            'token_denied:invalid_client' => ['failures', ['event' => 'token_denied', 'reason' => 'invalid_client']],
            'token_denied:invalid_scope' => ['failures', ['event' => 'token_denied', 'reason' => 'invalid_scope']],
            'token_denied:other' => ['failures', ['event' => 'token_denied']],
            'introspect_denied' => ['failures', ['event' => 'introspect_denied']],
            'admin_login_failed' => ['failures', ['event' => 'admin_login_failed']],
            'admin_login_rate_limited' => ['failures', ['event' => 'admin_login_rate_limited']],
            'admin_forbidden' => ['failures', ['event' => 'admin_forbidden']],
            'guard_events_denied' => ['failures', ['event' => 'guard_events_denied']],
        ];
        $out = [];
        foreach ($kinds as $key => [$page, $query]) {
            $out[] = ['key' => $key, 'n' => $counts[$key] ?? 0, 'page' => $page, 'query' => $query + ['from' => $from]];
        }
        $g = $this->one('SELECT COUNT(*) AS n FROM guard_denials WHERE at >= :s', [':s' => $since]);
        $out[] = ['key' => 'api_denied', 'n' => (int) ($g['n'] ?? 0), 'page' => 'denials', 'query' => ['from' => $from]];

        return $out;
    }

    /**
     * The IPs and clients behind most attempts without permission since $since
     * (audit log rows with an ip / a registered client id), and the clients the guards
     * denied most.
     *
     * @return array{ips:array<int,array{label:string,n:int}>,clients:array<int,array{label:string,n:int}>,api_clients:array<int,array{label:string,n:int}>}
     */
    public function offenders(int $since, int $limit = 8): array
    {
        $limit = max(1, min(50, $limit));
        [$in, $p] = self::in('u', self::UNAUTHORIZED_EVENTS);
        $p[':s'] = self::dt($since);
        $map = static function (array $rows, string $col): array {
            return array_map(static function (array $r) use ($col): array {
                return ['label' => (string) $r[$col], 'n' => (int) $r['n']];
            }, $rows);
        };
        $st = $this->pdo->prepare("SELECT ip, COUNT(*) AS n FROM audit_log WHERE event IN ({$in}) AND at >= :s AND ip IS NOT NULL GROUP BY ip ORDER BY n DESC, ip LIMIT {$limit}");
        $st->execute($p);
        $ips = $map($st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'ip');
        $st = $this->pdo->prepare("SELECT client_id, COUNT(*) AS n FROM audit_log WHERE event IN ({$in}) AND at >= :s AND client_id IS NOT NULL AND client_id <> '(unknown client)' GROUP BY client_id ORDER BY n DESC, client_id LIMIT {$limit}");
        $st->execute($p);
        $clients = $map($st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'client_id');
        $st = $this->pdo->prepare("SELECT client_id, COUNT(*) AS n FROM guard_denials WHERE at >= :s AND client_id IS NOT NULL GROUP BY client_id ORDER BY n DESC, client_id LIMIT {$limit}");
        $st->execute([':s' => $since]);
        $api = $map($st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'client_id');

        return ['ips' => $ips, 'clients' => $clients, 'api_clients' => $api];
    }

    // ---- tokens ----------------------------------------------------------------

    /**
     * Normalise the token-list filters from a query string. Unknown or malformed values
     * fall back to defaults; nothing from the request reaches SQL except as a parameter.
     *
     * @param array<string,mixed> $q
     * @return array<string,mixed>
     */
    public static function tokenFilters(array $q, int $now): array
    {
        [$from, $to] = self::range($q, $now, 7);
        $status = self::str($q['status'] ?? '');
        $sort = self::str($q['sort'] ?? '');
        $dir = self::str($q['dir'] ?? '');

        return [
            'client' => mb_substr(trim(self::str($q['client'] ?? '')), 0, 100),
            'status' => in_array($status, ['active', 'expired', 'revoked'], true) ? $status : '',
            'scope' => mb_substr(trim(self::str($q['scope'] ?? '')), 0, 100),
            'jti' => mb_substr(trim(self::str($q['jti'] ?? '')), 0, 64),
            'from' => $from,
            'to' => $to,
            'sort' => in_array($sort, self::TOKEN_SORTS, true) ? $sort : 'issued_at',
            'dir' => $dir === 'asc' ? 'asc' : 'desc',
        ] + self::paging($q);
    }

    /**
     * @param array<string,mixed> $f from tokenFilters()
     * @return array{rows:array<int,array<string,mixed>>,total:int,capped:bool}
     */
    public function tokens(array $f, int $now, int $perPage = 50, ?int $limitOverride = null): array
    {
        [$where, $params] = $this->tokenWhere($f, $now);
        $order = $f['sort'] . ' ' . ($f['dir'] === 'asc' ? 'ASC' : 'DESC') . ', jti ' . ($f['dir'] === 'asc' ? 'ASC' : 'DESC');
        if ($limitOverride !== null) {
            $limit = max(1, $limitOverride);
            $offset = 0;
        } else {
            $limit = max(1, min(200, $perPage));
            $offset = ($f['page'] - 1) * $limit;
        }
        $st = $this->pdo->prepare("SELECT jti, client_id, scope, issued_at, expires_at, ip, revoked_at, revoked_by, revoke_reason FROM issued_tokens WHERE {$where} ORDER BY {$order} LIMIT {$limit} OFFSET {$offset}");
        $st->execute($params);
        $rows = array_map([PdoIssuedTokenStore::class, 'row'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
        if ($limitOverride !== null) {
            return ['rows' => $rows, 'total' => count($rows), 'capped' => false];
        }
        $cap = self::COUNT_CAP + 1;
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM (SELECT 1 FROM issued_tokens WHERE {$where} LIMIT {$cap}) t");
        $st->execute($params);
        $total = (int) $st->fetchColumn();

        return ['rows' => $rows, 'total' => min($total, self::COUNT_CAP), 'capped' => $total > self::COUNT_CAP];
    }

    /** @return array{0:string,1:array<string,mixed>} */
    private function tokenWhere(array $f, int $now): array
    {
        $w = ['issued_at >= :from', 'issued_at < :to'];
        $p = [':from' => $f['from'], ':to' => $f['to']];
        if ($f['client'] !== '') {
            $w[] = 'client_id = :client';
            $p[':client'] = $f['client'];
        }
        if ($f['jti'] !== '') {
            $w[] = 'jti LIKE :jti';
            $p[':jti'] = self::like($f['jti']) . '%';
        }
        if ($f['scope'] !== '') {
            $w[] = 'scope LIKE :scope';
            $p[':scope'] = '%' . self::like($f['scope']) . '%';
        }
        if ($f['status'] === 'revoked') {
            $w[] = 'revoked_at IS NOT NULL';
        } elseif ($f['status'] === 'active') {
            $w[] = 'revoked_at IS NULL AND expires_at >= :now';
            $p[':now'] = $now;
        } elseif ($f['status'] === 'expired') {
            $w[] = 'revoked_at IS NULL AND expires_at < :now';
            $p[':now'] = $now;
        }

        return [implode(' AND ', $w), $p];
    }

    // ---- failures ----------------------------------------------------------------

    /** @param array<string,mixed> $q @return array<string,mixed> */
    public static function failureFilters(array $q, int $now): array
    {
        [$from, $to] = self::range($q, $now, 1);
        $event = self::str($q['event'] ?? '');

        return [
            'client' => mb_substr(trim(self::str($q['client'] ?? '')), 0, 100),
            'reason' => mb_substr(trim(self::str($q['reason'] ?? '')), 0, 100),
            'ip' => mb_substr(trim(self::str($q['ip'] ?? '')), 0, 45),
            'event' => in_array($event, self::FAILURE_EVENTS, true) ? $event : '',
            'from' => $from,
            'to' => $to,
        ] + self::paging($q);
    }

    /**
     * @param array<string,mixed> $f from failureFilters()
     * @return array{rows:array<int,array<string,mixed>>,total:int,capped:bool,reasons:array<int,array<string,mixed>>,ips:array<int,array<string,mixed>>}
     */
    public function failures(array $f, int $perPage = 50): array
    {
        [$in, $p] = self::in('ev', $f['event'] !== '' ? [$f['event']] : self::FAILURE_EVENTS);
        $w = ["event IN ({$in})", 'at >= :from', 'at < :to'];
        $p[':from'] = self::dt($f['from']);
        $p[':to'] = self::dt($f['to']);
        if ($f['client'] !== '') {
            $w[] = 'client_id = :client';
            $p[':client'] = $f['client'];
        }
        if ($f['reason'] !== '') {
            $w[] = 'reason LIKE :reason';
            $p[':reason'] = '%' . self::like($f['reason']) . '%';
        }
        if ($f['ip'] !== '') {
            // Our own rows carry the IP in `ip`; dashboard sign-in rows carry "ip=…" in reason.
            $w[] = '(ip = :ip OR reason = :ipr OR reason LIKE :ipr2)';
            $p[':ip'] = $f['ip'];
            $p[':ipr'] = 'ip=' . $f['ip'];
            $p[':ipr2'] = 'ip=' . self::like($f['ip']) . ' %';
        }
        $where = implode(' AND ', $w);
        $limit = max(1, min(200, $perPage));
        $offset = ($f['page'] - 1) * $limit;
        $st = $this->pdo->prepare("SELECT id, event, actor, client_id, ip, reason, at FROM audit_log WHERE {$where} ORDER BY at DESC, id DESC LIMIT {$limit} OFFSET {$offset}");
        $st->execute($p);
        $rows = array_map([self::class, 'auditRow'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
        $cap = self::COUNT_CAP + 1;
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM (SELECT 1 FROM audit_log WHERE {$where} LIMIT {$cap}) t");
        $st->execute($p);
        $total = (int) $st->fetchColumn();
        $st = $this->pdo->prepare("SELECT event, COALESCE(reason, '') AS reason, COUNT(*) AS n FROM audit_log WHERE {$where} AND event IN ('token_denied','introspect_denied','rate_limited','guard_events_denied') GROUP BY event, reason ORDER BY n DESC LIMIT 20");
        $st->execute($p);
        $reasons = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $st = $this->pdo->prepare("SELECT ip, COUNT(*) AS n, MAX(at) AS last_at FROM audit_log WHERE {$where} AND ip IS NOT NULL GROUP BY ip ORDER BY n DESC LIMIT 20");
        $st->execute($p);
        $ips = array_map(static function (array $r): array {
            return ['ip' => (string) $r['ip'], 'n' => (int) $r['n'], 'last_at' => strtotime((string) $r['last_at'] . ' UTC') ?: 0];
        }, $st->fetchAll(PDO::FETCH_ASSOC) ?: []);

        return [
            'rows' => $rows,
            'total' => min($total, self::COUNT_CAP),
            'capped' => $total > self::COUNT_CAP,
            'reasons' => array_map(static function (array $r): array {
                return ['event' => (string) $r['event'], 'reason' => (string) $r['reason'], 'n' => (int) $r['n']];
            }, $reasons),
            'ips' => $ips,
        ];
    }

    // ---- audit log ----------------------------------------------------------------

    /** @param array<string,mixed> $q @return array<string,mixed> */
    public static function auditFilters(array $q, int $now): array
    {
        [$from, $to] = self::range($q, $now, 30);
        $event = trim(self::str($q['event'] ?? ''));

        return [
            'event' => preg_match('/^[a-z_]{1,60}$/', $event) === 1 ? $event : '',
            'client' => mb_substr(trim(self::str($q['client'] ?? '')), 0, 100),
            'ip' => mb_substr(trim(self::str($q['ip'] ?? '')), 0, 45),
            'q' => mb_substr(trim(self::str($q['q'] ?? '')), 0, 100),
            'from' => $from,
            'to' => $to,
        ] + self::paging($q);
    }

    /**
     * One page of the audit log, newest first. The window (at most MAX_RANGE_DAYS) is on
     * the indexed `at` column, an event filter uses (event, at); the offset never goes past
     * COUNT_CAP rows (narrow the filters to see older rows).
     *
     * @param array<string,mixed> $f from auditFilters()
     * @return array{rows:array<int,array<string,mixed>>,total:int,capped:bool}
     */
    public function audit(array $f): array
    {
        $w = ['at >= :from', 'at < :to'];
        $p = [':from' => self::dt($f['from']), ':to' => self::dt($f['to'])];
        if ($f['event'] !== '') {
            $w[] = 'event = :event';
            $p[':event'] = $f['event'];
        }
        if ($f['client'] !== '') {
            $w[] = 'client_id = :client';
            $p[':client'] = $f['client'];
        }
        if ($f['q'] !== '') {
            $w[] = '(reason LIKE :q OR actor LIKE :q2)';
            $p[':q'] = '%' . self::like($f['q']) . '%';
            $p[':q2'] = '%' . self::like($f['q']) . '%';
        }
        if ($f['ip'] !== '') {
            $w[] = '(ip = :ip OR reason = :ipr OR reason LIKE :ipr2)';
            $p[':ip'] = $f['ip'];
            $p[':ipr'] = 'ip=' . $f['ip'];
            $p[':ipr2'] = 'ip=' . self::like($f['ip']) . ' %';
        }

        return $this->page('audit_log', 'id, event, actor, client_id, ip, reason, at', implode(' AND ', $w), $p, 'at DESC, id DESC', $f, [self::class, 'auditRow']);
    }

    /** @return string[] distinct event names seen in the window (for the filter list) */
    public function auditEventNames(int $since): array
    {
        $st = $this->pdo->prepare('SELECT DISTINCT event FROM audit_log WHERE at >= :s ORDER BY event LIMIT 200');
        $st->execute([':s' => self::dt($since)]);

        return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    // ---- access denied (API) -------------------------------------------------------

    /** @param array<string,mixed> $q @return array<string,mixed> */
    public static function denialFilters(array $q, int $now): array
    {
        [$from, $to] = self::range($q, $now, 7);
        $reason = self::str($q['reason'] ?? '');
        $route = strtolower(trim(self::str($q['route'] ?? '')));

        return [
            'client' => mb_substr(trim(self::str($q['client'] ?? '')), 0, 100),
            'reason' => in_array($reason, self::DENIAL_REASONS, true) ? $reason : '',
            'route' => preg_match('#^[a-z0-9/_.*-]{1,190}$#', $route) === 1 ? $route : '',
            'ip' => mb_substr(trim(self::str($q['ip'] ?? '')), 0, 45),
            'from' => $from,
            'to' => $to,
        ] + self::paging($q);
    }

    /**
     * @param array<string,mixed> $f from denialFilters()
     * @return array{rows:array<int,array<string,mixed>>,total:int,capped:bool,routes:array,clients:array,reasons:array}
     */
    public function denials(array $f): array
    {
        $w = ['at >= :from', 'at < :to'];
        $p = [':from' => $f['from'], ':to' => $f['to']];
        if ($f['client'] !== '') {
            $w[] = 'client_id = :client';
            $p[':client'] = $f['client'];
        }
        if ($f['reason'] !== '') {
            $w[] = 'reason = :reason';
            $p[':reason'] = $f['reason'];
        }
        if ($f['route'] !== '') {
            $w[] = 'route LIKE :route';
            $p[':route'] = self::like($f['route']) . '%';
        }
        if ($f['ip'] !== '') {
            $w[] = 'ip = :ip';
            $p[':ip'] = $f['ip'];
        }
        $where = implode(' AND ', $w);
        $result = $this->page('guard_denials', 'id, at, reporter, api, api_version, client_id, reason, route, method, required_scope, ip, jti', $where, $p, 'at DESC, id DESC', $f, static function (array $r): array {
            $r['id'] = (int) $r['id'];
            $r['at'] = (int) $r['at'];

            return $r;
        });
        $group = function (string $col) use ($where, $p): array {
            $st = $this->pdo->prepare("SELECT {$col} AS label, COUNT(*) AS n, MAX(at) AS last_at FROM guard_denials WHERE {$where} GROUP BY {$col} ORDER BY n DESC, label LIMIT 10");
            $st->execute($p);

            return array_map(static function (array $r): array {
                return ['label' => $r['label'] !== null ? (string) $r['label'] : '', 'n' => (int) $r['n'], 'last_at' => (int) $r['last_at']];
            }, $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
        };

        return $result + ['routes' => $group('route'), 'clients' => $group('client_id'), 'reasons' => $group('reason')];
    }

    // ---- helpers -------------------------------------------------------------------

    /**
     * page and per (25/50/100, default 50) from the query string. The page is capped so
     * that the offset stays below COUNT_CAP: deep pages cost like the first ones.
     *
     * @param array<string,mixed> $q
     * @return array{page:int,per:int}
     */
    public static function paging(array $q): array
    {
        $per = (int) self::str($q['per'] ?? '50');
        $per = in_array($per, self::PAGE_SIZES, true) ? $per : 50;
        $maxPage = (int) ceil(self::COUNT_CAP / $per);

        return ['page' => max(1, min($maxPage, (int) self::str($q['page'] ?? '1'))), 'per' => $per];
    }

    /**
     * @param array<string,mixed> $params
     * @param array<string,mixed> $f with page and per
     * @return array{rows:array<int,array<string,mixed>>,total:int,capped:bool}
     */
    private function page(string $table, string $cols, string $where, array $params, string $order, array $f, callable $map): array
    {
        $limit = (int) $f['per'];
        $offset = ((int) $f['page'] - 1) * $limit;
        $st = $this->pdo->prepare("SELECT {$cols} FROM {$table} WHERE {$where} ORDER BY {$order} LIMIT {$limit} OFFSET {$offset}");
        $st->execute($params);
        $rows = array_map($map, $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
        $cap = self::COUNT_CAP + 1;
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM (SELECT 1 FROM {$table} WHERE {$where} LIMIT {$cap}) t");
        $st->execute($params);
        $total = (int) $st->fetchColumn();

        return ['rows' => $rows, 'total' => min($total, self::COUNT_CAP), 'capped' => $total > self::COUNT_CAP];
    }

    // ----

    /**
     * A [from, to) window in unix time from from=YYYY-MM-DD / to=YYYY-MM-DD (UTC, both
     * days included). Defaults to the last $defaultDays days; never longer than
     * MAX_RANGE_DAYS (the start is moved up).
     *
     * @param array<string,mixed> $q
     * @return array{0:int,1:int}
     */
    public static function range(array $q, int $now, int $defaultDays): array
    {
        $to = self::day(self::str($q['to'] ?? ''));
        $to = $to !== null ? $to + 86400 : $now + 1;
        $from = self::day(self::str($q['from'] ?? ''));
        $from = $from ?? $to - $defaultDays * 86400;
        if ($from >= $to) {
            $from = $to - 86400;
        }
        if ($to - $from > self::MAX_RANGE_DAYS * 86400) {
            $from = $to - self::MAX_RANGE_DAYS * 86400;
        }

        return [$from, $to];
    }

    private static function day(string $v): ?int
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return gmmktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]) ?: null;
    }

    /** @param mixed $v */
    private static function str($v): string
    {
        return is_string($v) ? $v : '';
    }

    private static function like(string $v): string
    {
        return strtr($v, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }

    /** @param string[] $values @return array{0:string,1:array<string,string>} */
    private static function in(string $prefix, array $values): array
    {
        $names = [];
        $params = [];
        foreach (array_values($values) as $i => $v) {
            $names[] = ":{$prefix}{$i}";
            $params[":{$prefix}{$i}"] = (string) $v;
        }

        return [implode(',', $names), $params];
    }

    private static function dt(int $ts): string
    {
        return gmdate('Y-m-d H:i:s', $ts);
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    private function one(string $sql, array $params): array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);

        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /** @param array<string,mixed> $r @return array<string,mixed> */
    public static function auditRow(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'event' => (string) $r['event'],
            'actor' => $r['actor'] !== null ? (string) $r['actor'] : null,
            'client_id' => $r['client_id'] !== null ? (string) $r['client_id'] : null,
            'ip' => $r['ip'] !== null ? (string) $r['ip'] : null,
            'reason' => $r['reason'] !== null ? (string) $r['reason'] : null,
            'at' => strtotime((string) $r['at'] . ' UTC') ?: 0,
        ];
    }
}
