<?php

declare(strict_types=1);

namespace common\tests\_support;

/** A `php -S` server for black-box HTTP tests (one process, stopped by stop()/destructor). */
final class HttpServer
{
    public string $base;
    public string $log;
    /** @var array<string,string> the environment the server runs with */
    public array $env;
    /** @var resource|null */
    private $proc;

    /**
     * @param string[]             $args after `php -S host:port`, e.g. ['-t', 'api/web', 'router.php']
     * @param array<string,string> $env
     * @param array<string,string> $ini  extra php.ini settings (override the defaults below)
     */
    public function __construct(array $args, array $env, string $cwd, array $ini = [])
    {
        $flags = [];
        foreach ($ini + ['display_errors' => '0', 'log_errors' => '1', 'error_reporting' => '-1'] as $k => $v) {
            array_push($flags, '-d', "{$k}={$v}");
        }
        $this->env = $env;
        // The free port can be taken by a parallel run between freePort() and
        // php -S binding it; then our server exits and fsockopen would reach the
        // other run's server. Only accept while our own process is alive, and
        // retry on a fresh port otherwise.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $port = self::freePort();
            $this->base = "http://127.0.0.1:{$port}";
            $this->log = TestEnv::tmp() . "/server-{$port}.log";
            $cmd = array_merge([PHP_BINARY], $flags, ['-S', "127.0.0.1:{$port}"], $args);
            $this->proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $this->log, 'a'], 2 => ['file', $this->log, 'a']], $pipes, $cwd, $env);
            for ($i = 0; $i < 100; $i++) {
                if (!proc_get_status($this->proc)['running']) {
                    break;
                }
                $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
                if ($fp) {
                    fclose($fp);
                    usleep(50000);
                    if (proc_get_status($this->proc)['running']) {
                        return;
                    }
                    break;
                }
                usleep(50000);
            }
            proc_close($this->proc);
        }
        throw new \RuntimeException('php -S did not start: ' . @file_get_contents($this->log));
    }

    /**
     * The api app (or another web root) under php -S with the dev router.
     *
     * @param array<string,string> $ini extra php.ini settings
     */
    public static function app(string $app, array $env, array $ini = []): self
    {
        $root = TestEnv::root();

        return new self(['-t', $root . "/{$app}/web", $root . '/router.php'], $env, $root, $ini);
    }

    /** The legacy public/index.php (the contract reference). */
    public static function legacyIssuer(array $env): self
    {
        $repo = TestEnv::repo();

        return new self([$repo . '/public/index.php'], $env, $repo);
    }

    public function logContents(): string
    {
        return (string) @file_get_contents($this->log);
    }

    /** Stops the server; fails the test run if PHP logged any deprecation, notice, warning or error. */
    public function stop(): void
    {
        if ($this->proc === null) {
            return;
        }
        proc_terminate($this->proc);
        proc_close($this->proc);
        $this->proc = null;
        if (preg_match('/PHP (Deprecated|Notice|Warning|Fatal error|Parse error|Strict Standards):[^\n]*/', $this->logContents(), $m) === 1) {
            throw new \RuntimeException('Server under test logged: ' . $m[0]);
        }
    }

    public function __destruct()
    {
        try {
            $this->stop();
        } catch (\RuntimeException $e) {
            fwrite(STDERR, "\n" . $e->getMessage() . "\n");
            self::$problems[] = $e->getMessage();
        }
    }

    /** @var string[] PHP errors seen in servers stopped by their destructor */
    public static array $problems = [];

    private static function freePort(): int
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $name = stream_socket_get_name($sock, false);
        fclose($sock);

        return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
    }
}
