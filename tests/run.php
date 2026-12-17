<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

// Load every *_test.php file (each registers tests via test()).
foreach (glob(__DIR__ . '/*/*_test.php') ?: [] as $file) {
    require $file;
}

$failures = [];
$passed = 0;

foreach (T::$tests as [$name, $fn]) {
    try {
        $fn();
        $passed++;
        echo "  ok   {$name}\n";
    } catch (\Throwable $e) {
        $failures[] = [$name, $e];
        echo "  FAIL {$name}\n";
    }
}

echo "\n";
foreach ($failures as [$name, $e]) {
    echo "--- {$name}\n{$e->getMessage()}\n\n";
}

printf(
    "%d tests, %d assertions, %d passed, %d failed\n",
    count(T::$tests),
    T::$assertions,
    $passed,
    count($failures)
);

exit($failures === [] ? 0 : 1);
