<?php

declare(strict_types=1);

namespace AuthSign\Issuer\Repository;

use AuthSign\Issuer\RateLimiter;
use PDO;

/**
 * Writes the issuer's refused requests to the audit log (table audit_log), for the
 * dashboard's Failures page and its counters. Used as (part of) the TokenEndpoint's
 * security-event callable, next to the error-log line.
 *
 * Recorded: token_denied, introspect_denied (reason = "<OAuth error>:<machine reason>",
 * e.g. invalid_client:wrong_secret, invalid_client:unknown_client, invalid_client:client_disabled,
 * invalid_client:missing_credentials, invalid_scope:scope_not_allowed), guard_events_denied
 * (POST /guard/events without a valid reporting token; same reason format),
 * guard_events_dropped (reason = dropped=N api=…: denials a guard could not deliver) and
 * rate_limited (reason = limit=…, at most once per limit and IP per window when a $dedupe
 * limiter is given, so a flood is one row, not millions).
 *
 * Never recorded: secrets, tokens, headers or request bodies. The client id is stored
 * only when it names a registered client; anything else is stored as "(unknown client)"
 * (a caller may paste a secret into the id field).
 *
 * Best effort: a failed write is swallowed (the TokenEndpoint already ignores logger
 * errors); the error-log line remains the source of truth for the SIEM.
 */
final class PdoSecurityEventLog
{
    public const UNKNOWN_CLIENT = '(unknown client)';
    private const EVENTS = ['token_denied', 'introspect_denied', 'rate_limited', 'guard_events_denied', 'guard_events_dropped'];

    private PDO $pdo;
    private ?RateLimiter $dedupe;

    public function __construct(PDO $pdo, ?RateLimiter $dedupe = null)
    {
        $this->pdo = $pdo;
        $this->dedupe = $dedupe;
    }

    /** @param array<string,mixed> $context */
    public function __invoke(string $event, array $context): void
    {
        if (!in_array($event, self::EVENTS, true)) {
            return;
        }
        $ip = isset($context['ip']) ? substr((string) $context['ip'], 0, 45) : null;
        if ($event === 'rate_limited') {
            $reason = 'limit=' . substr((string) ($context['limit'] ?? ''), 0, 40);
            if ($this->dedupe !== null && !$this->dedupe->hit($reason . '|' . $ip)) {
                return;
            }
        } elseif ($event === 'guard_events_dropped') {
            $reason = 'dropped=' . (int) ($context['dropped'] ?? 0) . ' api=' . substr((string) ($context['api'] ?? ''), 0, 64);
        } else {
            // "<oauth error>:<machine reason>", e.g. invalid_client:wrong_secret, so filtering on
            // either part works ("Reason contains").
            $error = (string) ($context['error'] ?? 'denied');
            $detail = (string) ($context['reason'] ?? '');
            $reason = substr($detail !== '' && $detail !== $error ? $error . ':' . $detail : $error, 0, 80);
        }
        try {
            $this->pdo->prepare(
                'INSERT INTO audit_log (event, actor, client_id, ip, reason, at) VALUES (:e, NULL, :c, :ip, :r, :at)'
            )->execute([
                ':e' => $event,
                ':c' => $this->knownClient(isset($context['client_id']) ? (string) $context['client_id'] : null),
                ':ip' => $ip,
                ':r' => $reason,
                ':at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // best effort
        }
    }

    /**
     * Delete the rows this class writes (issuer failures; never dashboard or console
     * actions) dated before $before (unix time), in batches. Returns the number removed.
     */
    public function purge(int $before, int $batch = 5000): int
    {
        $batch = max(1, min(50000, $batch));
        $in = implode(', ', array_map(static function (string $e): string {
            return "'{$e}'";
        }, self::EVENTS));
        $total = 0;
        do {
            $stmt = $this->pdo->prepare("DELETE FROM audit_log WHERE event IN ({$in}) AND at < :b ORDER BY at LIMIT {$batch}");
            $stmt->execute([':b' => gmdate('Y-m-d H:i:s', $before)]);
            $n = $stmt->rowCount();
            $total += $n;
        } while ($n === $batch);

        return $total;
    }

    private function knownClient(?string $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        $id = strtolower(trim($id));
        if (preg_match('/^[a-z][a-z0-9._-]{1,99}$/', $id) !== 1) {
            return self::UNKNOWN_CLIENT;
        }
        try {
            $stmt = $this->pdo->prepare('SELECT id FROM clients WHERE id = :id');
            $stmt->execute([':id' => $id]);
            $found = $stmt->fetchColumn();
        } catch (\Throwable $e) {
            return self::UNKNOWN_CLIENT;
        }

        return $found === false ? self::UNKNOWN_CLIENT : (string) $found;
    }
}
