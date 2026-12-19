<?php

declare(strict_types=1);

namespace common\tests\_support;

/** Runs ./yii against the test database. */
final class Console
{
    /**
     * @param string[]             $args
     * @param array<string,string> $env extra env
     * @return array{0:int,1:string,2:string} exit code, stdout, stderr
     */
    public static function run(array $args, array $env = [], ?string $stdin = null): array
    {
        $cmd = array_merge([PHP_BINARY, TestEnv::root() . '/yii'], $args, ['--interactive=0']);
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, TestEnv::root(), TestEnv::serverEnv($env));
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), $out, $err];
    }

    public static function migrate(): void
    {
        [$code, $out, $err] = self::run(['migrate']);
        if ($code !== 0) {
            throw new \RuntimeException("migrate failed:\n{$out}\n{$err}");
        }
    }
}
