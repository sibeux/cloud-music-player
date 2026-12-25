<?php

$tests = require __DIR__ . '/admin_artists_test.php';

$passed = 0;
$failed = 0;

foreach ($tests as $name => $testFn) {
    try {
        $testFn();
        echo "[PASS] {$name}\n";
        $passed++;
    } catch (Throwable $error) {
        echo "[FAIL] {$name}\n       {$error->getMessage()}\n";
        $failed++;
    }
}

echo "\nResults: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
