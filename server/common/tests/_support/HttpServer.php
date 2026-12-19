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
     */
    public function __construct(array $args, array $env, string $cwd)
    {
        $this->env = $env;
        $port = self::freePort();
        $this->base = "http://127.0.0.1:{$port}";
        $this->log = TestEnv::tmp() . "/server-{$port}.log";
        $cmd = array_merge([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-S', "127.0.0.1:{$port}"], $args);
        $this->proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $this->log, 'a'], 2 => ['file', $this->log, 'a']], $pipes, $cwd, $env);
        for ($i = 0; $i < 100; $i++) {
            $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($fp) {
                fclose($fp);

                return;
            }
            usleep(50000);
        }
        throw new \RuntimeException('php -S did not start: ' . @file_get_contents($this->log));
    }

    /** The api app (or another web root) under php -S with the dev router. */
    public static function app(string $app, array $env): self
    {
        $root = TestEnv::root();

        return new self(['-t', $root . "/{$app}/web", $root . '/router.php'], $env, $root);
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

    public function stop(): void
    {
        if ($this->proc !== null) {
            proc_terminate($this->proc);
            proc_close($this->proc);
            $this->proc = null;
        }
    }

    public function __destruct()
    {
        $this->stop();
    }

    private static function freePort(): int
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $name = stream_socket_get_name($sock, false);
        fclose($sock);

        return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
    }
}
