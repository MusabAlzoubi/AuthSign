<?php

declare(strict_types=1);

namespace console\controllers;

use AuthSign\Scope\Catalog\CatalogImportException;
use AuthSign\Scope\Catalog\UrlRuleRouteMap;
use AuthSign\Scope\ScopeOverrides;
use common\components\AuthSign;
use common\components\Env;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * The scope catalog the dashboard's scope picker shows (modules and endpoints of the
 * protected API, from its OpenAPI document).
 *
 *   ./yii scope-catalog/import /path/to/swagger.json
 *       Import a local OpenAPI 3.x / Swagger 2.0 JSON file (replaces the catalog).
 *   ./yii scope-catalog/import
 *       Without a file: fetch AUTH_SCOPE_CATALOG_URL (http/https, set by ops; the
 *       dashboard never fetches URLs). Timeout AUTH_SCOPE_CATALOG_TIMEOUT (10 s), no
 *       redirects, at most AUTH_SCOPE_CATALOG_MAX_BYTES.
 *   ./yii scope-catalog/show
 *       Modules, endpoint counts and the scopes they need. URL rules (route map) that
 *       the OpenAPI document does not list are shown as endpoints too.
 *   ./yii scope-catalog/routes /path/to/api
 *       Read the API's urlManager rules (<version>/modules/<M>/config/main.php, as TEXT,
 *       never executed) so catalog URLs are linked to the guard's Yii routes.
 *   ./yii scope-catalog/overrides --format=php|json
 *       Print the route overrides for ClientTokenFilter (scopeOverrides / scopeOverridesFile).
 */
final class ScopeCatalogController extends Controller
{
    /** @var string php | json (scope-catalog/overrides) */
    public $format = 'php';

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), $actionID === 'overrides' ? ['format'] : []);
    }

    public function actionRoutes(string $dir): int
    {
        try {
            $map = UrlRuleRouteMap::fromDirectory($dir);
        } catch (\RuntimeException $e) {
            $this->stderr('Not imported: ' . $e->getMessage() . "\n");

            return ExitCode::DATAERR;
        }
        $r = $this->authsign()->scopeCatalogService()->importRouteMap($map['rows'], 'console:' . basename(rtrim($dir, '/')), 'console');
        $this->stdout(sprintf(
            "Route map: %d rules from %d files (%d skipped: <params> or invalid route). Catalog endpoints linked: %d of %d. Routes not in the OpenAPI document, listed too: %d.\n",
            $r['rules'],
            $map['files'],
            $map['skipped'],
            $r['linked'],
            $r['endpoints'],
            $r['rules_only']
        ));
        $n = count($this->authsign()->scopeCatalogService()->suggestions());
        if ($n > 0) {
            $this->stdout("{$n} GET operation(s) look like writes and have no override: review them in the dashboard (Scope catalog → Overrides).\n");
        }

        return ExitCode::OK;
    }

    public function actionOverrides(): int
    {
        $map = $this->authsign()->scopeCatalogService()->exportOverrides();
        if ($this->format === 'json') {
            $this->stdout(ScopeOverrides::toJson($map));
        } elseif ($this->format === 'php') {
            $this->stdout(ScopeOverrides::toPhp($map));
        } else {
            $this->stderr("--format must be php or json.\n");

            return ExitCode::USAGE;
        }

        return ExitCode::OK;
    }
    public function actionImport(string $file = ''): int
    {
        $max = AuthSign::scopeCatalogMaxBytes();
        if ($file !== '') {
            if (!is_file($file) || !is_readable($file)) {
                $this->stderr("Cannot read {$file}.\n");

                return ExitCode::NOINPUT;
            }
            $json = (string) file_get_contents($file, false, null, 0, $max + 1);
            $source = 'console:' . basename($file);
        } else {
            $url = Env::get('AUTH_SCOPE_CATALOG_URL');
            if ($url === null) {
                $this->stderr("Give a file, or set AUTH_SCOPE_CATALOG_URL.\n");

                return ExitCode::USAGE;
            }
            try {
                $json = self::fetch($url, $max, max(1, Env::int('AUTH_SCOPE_CATALOG_TIMEOUT', 10)));
            } catch (\RuntimeException $e) {
                $this->authsign()->scopeCatalogService()->refused('url:' . self::safeUrl($url), $e->getMessage(), 'console');
                $this->stderr($e->getMessage() . "\n");

                return ExitCode::UNAVAILABLE;
            }
            $source = 'url:' . self::safeUrl($url);
        }

        try {
            $r = $this->authsign()->scopeCatalogService()->import($json, $source, 'console');
        } catch (CatalogImportException $e) {
            $this->stderr('Not imported: ' . $e->getMessage() . "\n");

            return ExitCode::DATAERR;
        }

        $this->stdout(sprintf(
            "Imported %s: %d modules, %d endpoints; %d skipped, %d warnings.\n",
            $r['source'],
            $r['modules'],
            $r['endpoints'],
            $r['skipped_count'],
            $r['warning_count']
        ));
        $versions = [];
        foreach ($r['versions'] as $v => $n) {
            $versions[] = ($v === '' ? '(none)' : $v) . '=' . $n;
        }
        $this->stdout('Versions: ' . implode(' ', $versions) . "\n");
        if ($r['added'] !== []) {
            $this->stdout('New modules: ' . implode(' ', $r['added']) . "\n");
        }
        if ($r['removed'] !== []) {
            $this->stdout('Removed modules: ' . implode(' ', $r['removed']) . "\n");
        }
        foreach ($r['skipped'] as $s) {
            $this->stdout(sprintf("  skipped %-7s %s — %s\n", $s['method'] === '' ? '-' : $s['method'], $s['path'], $s['reason']));
        }
        foreach ($r['clients_outside'] as $client => $scopes) {
            $this->stdout(sprintf("  client %s has scopes outside the catalog: %s\n", $client, implode(' ', $scopes)));
        }

        return ExitCode::OK;
    }

    public function actionShow(): int
    {
        $catalog = $this->authsign()->scopeCatalogService()->catalog();
        if ($catalog->isEmpty()) {
            $this->stdout("The scope catalog is empty. Import one: ./yii scope-catalog/import <file>\n");

            return ExitCode::OK;
        }
        $this->stdout(sprintf("%s, imported %s UTC\n", (string) $catalog->source(), gmdate('Y-m-d H:i', (int) $catalog->importedAt())));
        foreach ($catalog->modules() as $m) {
            $reads = 0;
            $rules = 0;
            foreach ($m['endpoints'] as $e) {
                $reads += substr((string) $e['scope'], -5) === ':read' ? 1 : 0;
                $rules += ($e['source'] ?? '') === 'rules' ? 1 : 0;
            }
            $this->stdout(sprintf(
                "%-22s %4d endpoints  %s:read %d, %s:write %d%s\n",
                $m['module'],
                count($m['endpoints']),
                $m['module'],
                $reads,
                $m['module'],
                count($m['endpoints']) - $reads,
                $rules > 0 ? "  ({$rules} from URL rules, not in the OpenAPI document)" : ''
            ));
        }

        return ExitCode::OK;
    }

    /**
     * GET $url with curl: http/https only (also for redirects, which are not followed),
     * a TOTAL deadline of $timeout seconds for connect + headers + body (a server that
     * trickles bytes cannot hold the command), and at most $max + 1 bytes kept.
     *
     * @throws \RuntimeException with a message safe to print (no URL, no credentials)
     */
    private static function fetch(string $url, int $max, int $timeout): string
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true) || $url !== trim($url)) {
            throw new \RuntimeException('AUTH_SCOPE_CATALOG_URL must be an http or https URL.');
        }
        $body = '';
        $tooLarge = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeout,              // total, not per read
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, &$tooLarge, $max): int {
                $body .= $chunk;
                if (strlen($body) > $max) {
                    $body = substr($body, 0, $max + 1);
                    $tooLarge = true;

                    return 0; // abort the transfer
                }

                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($tooLarge) {
            return $body; // the parser reports "too large"
        }
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            throw new \RuntimeException("AUTH_SCOPE_CATALOG_URL timed out (limit {$timeout} s in total).");
        }
        if ($ok === false) {
            throw new \RuntimeException('Could not fetch AUTH_SCOPE_CATALOG_URL (curl error ' . $errno . ').');
        }
        if ($status !== 200) {
            throw new \RuntimeException("AUTH_SCOPE_CATALOG_URL answered HTTP {$status} (expected 200; redirects are not followed).");
        }

        return $body;
    }

    /** scheme://host[:port]/path only: never the user, password, query or fragment. */
    private static function safeUrl(string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p) || !isset($p['scheme'], $p['host'])) {
            return 'invalid-url';
        }

        return $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . ($p['path'] ?? '');
    }

    private function authsign(): AuthSign
    {
        return Yii::$app->get('authsign');
    }
}
