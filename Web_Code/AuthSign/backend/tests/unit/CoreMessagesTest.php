<?php

declare(strict_types=1);

namespace backend\tests\unit;

use AuthSign\Admin\AdminService;
use AuthSign\Admin\ArrayAdminStore;
use AuthSign\Admin\Exception\AdminException;
use AuthSign\Support\FixedClock;
use backend\components\CoreMessages;
use PHPUnit\Framework\TestCase;

/** Every AdminService error message the dashboard can show has an Arabic translation. */
final class CoreMessagesTest extends TestCase
{
    protected function setUp(): void
    {
        new \yii\console\Application(['id' => 'test', 'basePath' => dirname(__DIR__, 2), 'language' => 'ar']);
    }

    protected function tearDown(): void
    {
        \Yii::$app = null;
    }

    /** @return string[] real messages, produced by the core */
    private static function coreMessages(): array
    {
        $clock = new FixedClock(1_800_000_000);
        $store = new ArrayAdminStore($clock);
        $svc = new AdminService($store, $clock, 3600, 'signing-kid');
        $svc->createClient('app-one', 'App', null, ['a:read'], 600, 't');
        $store->addKey('signing-kid', '{}', 'active');
        $store->addKey('other-kid', '{}', 'active');
        $store->addKey('old-kid', '{}', 'next');
        $tries = [
            static function () use ($svc) { $svc->createClient('app-one', 'App', null, ['a:read'], 600, 't'); },
            static function () use ($svc) { $svc->createClient('1bad', 'App', null, ['a:read'], 600, 't'); },
            static function () use ($svc) { $svc->createClient('app-two', '', null, ['a:read'], 600, 't'); },
            static function () use ($svc) { $svc->createClient('app-two', 'App', null, ['bad'], 600, 't'); },
            static function () use ($svc) { $svc->createClient('app-two', 'App', null, [], 600, 't'); },
            static function () use ($svc) { $svc->createClient('app-two', 'App', null, array_map(static function (int $i): string { return "m{$i}:read"; }, range(1, 201)), 600, 't'); },
            static function () use ($svc) { $svc->createClient('app-two', 'App', null, array_map(static function (int $i): string { return 'module-' . $i . '/controller/' . str_repeat('a', 150); }, range(1, 30)), 600, 't'); },
            static function () use ($svc) { $svc->createClient('app-two', 'App', null, ['a:read'], 99999, 't'); },
            static function () use ($svc) { $svc->deleteClient('app-one', 't'); },
            static function () use ($svc) { $svc->setEnabled('app-one', false, 't'); $svc->deleteClient('app-one', 't'); },
            static function () use ($svc) { $svc->revokeTokens('ghost', 't'); },
            static function () use ($svc) { $svc->activateKey('other-kid', 't'); },
            static function () use ($svc) { $svc->retireKey('other-kid', 't'); },
            static function () use ($svc) { $svc->deleteKey('other-kid', 't'); },
            static function () use ($svc) { $svc->retireKey('old-kid', 't'); $svc->deleteKey('old-kid', 't'); },
            static function () use ($svc) { $svc->activateKey('nope', 't'); },
            static function () use ($svc) { $svc->retireKey('signing-kid', 't'); },
            static function () use ($svc) { $svc->deleteKey('signing-kid', 't'); },
        ];
        $messages = [];
        foreach ($tries as $try) {
            try {
                $try();
                $messages[] = '(no exception)';
            } catch (AdminException $e) {
                $messages[] = $e->getMessage();
            }
        }

        return $messages;
    }

    public function testEveryCoreMessageIsTranslated(): void
    {
        $messages = self::coreMessages();
        $this->assertNotContains('(no exception)', $messages);
        foreach ($messages as $message) {
            $ar = CoreMessages::translate($message);
            $this->assertNotSame($message, $ar, "untranslated: {$message}");
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $ar);
            $this->assertStringNotContainsString('$', $ar, 'placeholders filled');
        }
    }

    public function testEnglishAndUnknownMessagesPassThrough(): void
    {
        $this->assertSame('Something new.', CoreMessages::translate('Something new.'));
        \Yii::$app->language = 'en-US';
        $this->assertSame("Unknown client 'x'.", CoreMessages::translate("Unknown client 'x'."));
    }

    public function testEveryUiStringHasAnArabicTranslation(): void
    {
        $ar = require dirname(__DIR__, 2) . '/messages/ar/admin.php';
        $files = array_merge(glob(dirname(__DIR__, 2) . '/{controllers,components}/*.php', GLOB_BRACE) ?: [], glob(dirname(__DIR__, 2) . '/views/*/*.php') ?: []);
        $missing = [];
        foreach ($files as $file) {
            preg_match_all("/Ui::t\\(\\s*'((?:\\\\'|[^'])*)'|Ui::t\\(\\s*\"((?:[^\"])*)\"/", (string) file_get_contents($file), $m, PREG_SET_ORDER);
            foreach ($m as $hit) {
                $key = isset($hit[2]) && $hit[2] !== '' ? $hit[2] : str_replace("\\'", "'", $hit[1]);
                if (!isset($ar[$key])) {
                    $missing[] = basename($file) . ': ' . $key;
                }
            }
        }
        $this->assertSame([], $missing);
    }

    public function testCatalogImportMessagesAreTranslated(): void
    {
        $parser = new \AuthSign\Scope\Catalog\OpenApiCatalogParser(null, 2048, 8, 1, 1);
        $many = '{"openapi":"3.0.0","paths":{"/a/x":{"get":{}},"/a/y":{"get":{}}}}';
        $mods = '{"openapi":"3.0.0","paths":{"/a/x":{"get":{}},"/b/y":{"get":{}}}}';
        $docs = ['', 'nope', '1', str_repeat('[', 20) . str_repeat(']', 20), '{}', '{"openapi":"3.0.0"}', '{"openapi":"3.0.0","paths":{"x":{}}}', $many, str_repeat(' ', 3000)];
        $seen = [];
        foreach ($docs as $json) {
            try {
                $parser->parseJson($json);
                $this->fail('expected an exception');
            } catch (\AuthSign\Scope\Catalog\CatalogImportException $e) {
                $seen[] = $e->getMessage();
            }
        }
        try {
            (new \AuthSign\Scope\Catalog\OpenApiCatalogParser(null, 2048, 8, 10, 1))->parseJson($mods);
        } catch (\AuthSign\Scope\Catalog\CatalogImportException $e) {
            $seen[] = $e->getMessage();
        }
        $this->assertCount(10, array_unique($seen), implode(' | ', $seen));
        foreach ($seen as $message) {
            $ar = CoreMessages::translate($message);
            $this->assertNotSame($message, $ar, "untranslated: {$message}");
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $ar);
            $this->assertStringNotContainsString('$', $ar);
        }
    }
}
