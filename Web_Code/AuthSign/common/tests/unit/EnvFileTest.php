<?php

declare(strict_types=1);

namespace common\tests\unit;

use common\tests\_support\TestEnv;
use PHPUnit\Framework\TestCase;

/** common/config/env.php: .env fills gaps, real environment variables win, nothing leaks. */
final class EnvFileTest extends TestCase
{
    /** @param array<string,string> $env @return array<string,mixed> what the child process saw */
    private static function probe(array $env): array
    {
        $script = TestEnv::newDir('envprobe') . '/probe.php';
        file_put_contents($script, '<?php require ' . var_export(TestEnv::root() . '/vendor/autoload.php', true) . ';'
            . ' require ' . var_export(TestEnv::root() . '/common/config/env.php', true) . ';'
            . ' echo json_encode(['
            . '"file" => \common\components\Env::get("AUTH_T_FILE"),'
            . '"real" => \common\components\Env::get("AUTH_T_REAL"),'
            . '"getenv" => getenv("AUTH_T_FILE"),'
            . '"server" => isset($_SERVER["AUTH_T_FILE"]),'
            . ']);');
        $proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + ['PATH' => (string) getenv('PATH'), 'XDEBUG_MODE' => 'off']);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        $code = proc_close($proc);
        self::assertSame(0, $code, $out . $err);

        return (array) json_decode($out, true);
    }

    public function testDotEnvFillsGapsAndNeverOverridesTheRealEnvironment(): void
    {
        $file = TestEnv::newDir('dotenv') . '/.env';
        file_put_contents($file, "AUTH_T_FILE=from-file\nAUTH_T_REAL=from-file\n");
        $seen = self::probe(['AUTH_ENV_FILE' => $file, 'AUTH_T_REAL' => 'from-real-env']);
        $this->assertSame('from-file', $seen['file']);
        $this->assertSame('from-real-env', $seen['real'], 'a real environment variable wins');
        $this->assertFalse($seen['getenv'], 'never putenv(): not inherited by child processes');
        $this->assertFalse($seen['server'], 'never copied into $_SERVER');
    }

    public function testAMissingOrDisabledDotEnvIsFine(): void
    {
        $this->assertNull(self::probe(['AUTH_ENV_FILE' => TestEnv::tmp() . '/no-such-dir/.env'])['file']);
        $file = TestEnv::newDir('dotenv-off') . '/.env';
        file_put_contents($file, "AUTH_T_FILE=from-file\n");
        $this->assertNull(self::probe(['AUTH_ENV_FILE' => 'none'])['file'], 'AUTH_ENV_FILE=none reads no file');
    }
}
