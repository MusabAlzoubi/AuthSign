<?php

declare(strict_types=1);

use AuthSign\Client\Exception\TokenRequestException;
use AuthSign\Client\Http\CurlHttpClient;

/**
 * Starts `php -S` on a free loopback port serving a tiny script; returns [url, stop].
 *
 * @return array{0:string,1:callable}|null null when proc_open/curl are unavailable
 */
function curl_test_server(): ?array
{
    if (!function_exists('proc_open') || !function_exists('curl_init')) {
        return null;
    }
    $dir = sys_get_temp_dir() . '/authsign-curl-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700);
    file_put_contents($dir . '/index.php', '<?php echo str_repeat("x", (int) ($_GET["n"] ?? 0));');
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($sock, false), strrpos((string) stream_socket_get_name($sock, false), ':') + 1);
    fclose($sock);
    $proc = proc_open([PHP_BINARY, '-n', '-S', '127.0.0.1:' . $port, '-t', $dir], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    for ($i = 0; $i < 50; $i++) {
        $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($c !== false) {
            fclose($c);
            break;
        }
        usleep(100000);
    }

    return ['http://127.0.0.1:' . $port . '/index.php', static function () use ($proc, $dir): void {
        proc_terminate($proc);
        proc_close($proc);
        @unlink($dir . '/index.php');
        @rmdir($dir);
    }];
}

test('curl client: only http(s), and an oversized response body is refused', function (): void {
    // Non-http schemes are refused by curl itself, even in insecure (dev) mode.
    assertThrows(TokenRequestException::class, function (): void {
        (new CurlHttpClient(true))->get('file:///etc/hostname', [], 2);
    });
    assertThrows(TokenRequestException::class, function (): void {
        (new CurlHttpClient(false))->get('http://127.0.0.1/', [], 2);
    }, 'https required unless allowInsecure');

    $server = curl_test_server();
    if ($server === null) {
        return;
    }
    [$url, $stop] = $server;
    try {
        $client = new CurlHttpClient(true, 2048);
        $ok = $client->get($url . '?n=2048', [], 5);
        assertSame(200, $ok->status());
        assertSame(2048, strlen($ok->body()));
        assertThrows(TokenRequestException::class, function () use ($client, $url): void {
            $client->get($url . '?n=5000', [], 5);
        }, 'body over the cap');
        assertSame(100000, strlen((new CurlHttpClient(true))->get($url . '?n=100000', [], 5)->body()), 'default cap is generous');
    } finally {
        $stop();
    }
});
