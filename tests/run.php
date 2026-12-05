<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$mock = new MockHttpServer();

try {
    require __DIR__ . '/test_state_and_formatting.php';
    require __DIR__ . '/test_qb_and_tg_api.php';
    require __DIR__ . '/test_updates_and_downloads.php';
    require __DIR__ . '/test_ytdlp.php';
} finally {
    $mock->stop();
    TestHarness::cleanup();
}

$total = TestHarness::$passed + TestHarness::$failed;
echo "\nQA Summary: " . TestHarness::$passed . "/$total passed, " . TestHarness::$failed . " failed.\n";
exit(TestHarness::$failed > 0 ? 1 : 0);

