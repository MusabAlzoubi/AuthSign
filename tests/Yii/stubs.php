<?php

// Minimal stand-ins for the few Yii 2 classes ClientTokenFilter touches, so the
// filter can be unit-tested without installing Yii. Loaded only when Yii is absent.

declare(strict_types=1);

namespace yii\base {
    class InvalidConfigException extends \Exception
    {
    }

    class ActionFilter
    {
        /** @param array<string,mixed> $config */
        public function __construct(array $config = [])
        {
            foreach ($config as $name => $value) {
                $this->$name = $value;
            }
            $this->init();
        }

        public function init(): void
        {
        }
    }
}

namespace yii\caching {
    interface CacheInterface
    {
        public function get($key);

        public function set($key, $value, $duration = null, $dependency = null);

        public function delete($key);
    }
}

namespace yii\web {
    class Response
    {
        public const FORMAT_JSON = 'json';
        public $statusCode = 200;
        public $format;
        public $data;
        /** @var HeaderCollection */
        public $headers;

        public function __construct()
        {
            $this->headers = new HeaderCollection();
        }
    }

    class HeaderCollection
    {
        /** @var array<string,string> */
        public array $values = [];

        public function get($name, $default = null)
        {
            return $this->values[strtolower((string) $name)] ?? $default;
        }

        public function set($name, $value): void
        {
            $this->values[strtolower((string) $name)] = $value;
        }

        public function has($name): bool
        {
            return isset($this->values[strtolower((string) $name)]);
        }
    }

    class Request
    {
        /** @var HeaderCollection */
        public $headers;
        /** the method Yii would report (may be overridden by X-Http-Method-Override) */
        public string $method = 'GET';

        public function __construct()
        {
            $this->headers = new HeaderCollection();
        }

        public function getMethod(): string
        {
            return $this->method;
        }

        public ?string $userIP = '127.0.0.1';

        public function getUserIP(): ?string
        {
            return $this->userIP;
        }
    }
}

namespace {
    class Yii
    {
        /** @var object */
        public static $app;
        /** @var array<int,array{0:string,1:string,2:string}> level, message, category */
        public static array $logs = [];

        public static function warning($message, $category = 'application'): void
        {
            self::$logs[] = ['warning', (string) $message, (string) $category];
        }

        public static function info($message, $category = 'application'): void
        {
            self::$logs[] = ['info', (string) $message, (string) $category];
        }

        public static function error($message, $category = 'application'): void
        {
            self::$logs[] = ['error', (string) $message, (string) $category];
        }
    }
}
