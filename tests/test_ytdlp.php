<?php

declare(strict_types=1);

TestHarness::test('isYtdlpUrl, extractYtdlpUrl, and extractMessageUrl recognize supported URLs', function (): void {
    ['bot' => $bot] = TestHarness::createBot(['ytdlp_enabled' => true]);

    TestHarness::assertTrue(TestHarness::call($bot, 'isYtdlpUrl', ['https://www.youtube.com/watch?v=abc']));
    TestHarness::assertFalse(TestHarness::call($bot, 'isYtdlpUrl', ['https://example.com/file.zip']));
    TestHarness::assertSame(
        'https://youtu.be/dQw4w9WgXcQ',
        TestHarness::call($bot, 'extractYtdlpUrl', ['Check this https://youtu.be/dQw4w9WgXcQ please'])
    );
    TestHarness::assertSame(
        'https://www.youtube.com/watch?v=123',
        TestHarness::call($bot, 'extractMessageUrl', [[
            'caption' => 'Watch this',
            'caption_entities' => [['type' => 'text_link', 'url' => 'https://www.youtube.com/watch?v=123']],
        ]])
    );
});

TestHarness::test('getYtdlpInstalledVersion reads version from executable stub', function (): void {
    $tmp = TestHarness::createTempDir();
    $stub = $tmp . '/yt-dlp-stub.sh';
    file_put_contents($stub, "#!/bin/sh\necho '2026.08.19'\n");
    chmod($stub, 0755);

    ['bot' => $bot] = TestHarness::createBot(['ytdlp_binary' => $stub]);
    $ver = TestHarness::call($bot, 'getYtdlpInstalledVersion', [$stub]);
    TestHarness::assertSame('2026.08.19', $ver);
    TestHarness::assertSame(null, TestHarness::call($bot, 'getYtdlpInstalledVersion', [$tmp . '/nonexistent']));
});

TestHarness::test('checkYtdlpVersion is a no-op when disabled and notifyYtdlpUpdate guards allowed_user_ids', function () use ($mock): void {
    $mock->setRoutes([]);
    ['bot' => $botDisabled] = TestHarness::createBot(['ytdlp_enabled' => false], $mock->baseUrl);
    TestHarness::call($botDisabled, 'checkYtdlpVersion');
    TestHarness::assertSame([], $mock->getRequests());

    $mock->setRoutes([
        'POST /tg/bot/sendMessage' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => ['message_id' => 77]])],
    ]);
    ['bot' => $bot] = TestHarness::createBot(['allowed_user_ids' => [1001]], $mock->baseUrl);
    TestHarness::call($bot, 'notifyYtdlpUpdate', ['/usr/local/bin/yt-dlp', '2025.01.01', '2026.11.23', false]);
    $reqs = $mock->getRequests();
    TestHarness::assertSame(1, count($reqs));
    TestHarness::assertStringContains('2025.01.01', $reqs[0]['post']['text'] ?? '');

    // Non-array allowed_user_ids must not crash or warn
    ['bot' => $botBadUsers] = TestHarness::createBot(['allowed_user_ids' => 'invalid'], $mock->baseUrl);
    TestHarness::call($botBadUsers, 'notifyYtdlpUpdate', ['/usr/local/bin/yt-dlp', null, null, true]);
});

TestHarness::test('startYtdlpDownload, checkYtdlpProcesses, and reattachYtdlpProcesses manage stub jobs', function () use ($mock): void {
    $mock->setRoutes([
        'POST /tg/bot/sendMessage' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => ['message_id' => 88]])],
    ]);
    $tmp = TestHarness::createTempDir();
    $stub = $tmp . '/yt-dlp-dl.sh';
    file_put_contents($stub, "#!/bin/sh\necho '[download] 100% of 1.00MiB'\nexit 0\n");
    chmod($stub, 0755);

    ['bot' => $bot] = TestHarness::createBot([
        'ytdlp_enabled' => true,
        'ytdlp_binary' => $stub,
        'ytdlp_max_concurrent' => 1,
    ], $mock->baseUrl);

    $outDir = $tmp . '/out';
    mkdir($outDir, 0775, true);
    $res = TestHarness::call($bot, 'startYtdlpDownload', ['https://youtu.be/abc', $outDir, 1001, 'video']);
    TestHarness::assertTrue($res === true, 'Expected startYtdlpDownload to return true');

    // Poll checkYtdlpProcesses until the stub process exits and is reaped or deadline expires
    $deadline = microtime(true) + 2.0;
    do {
        TestHarness::call($bot, 'checkYtdlpProcesses');
        if (TestHarness::getProp($bot, 'ytdlpProcesses') === []) {
            break;
        }
        usleep(20000);
    } while (microtime(true) < $deadline);
    TestHarness::assertSame([], TestHarness::getProp($bot, 'ytdlpProcesses'));

    // reattachYtdlpProcesses cleans up dead PIDs
    TestHarness::setProp($bot, 'ytdlpProcesses', [[
        'pid' => 999999,
        'chat_id' => 1001,
        'url' => 'https://youtu.be/dead',
        'dir' => $outDir,
        'log_file' => $tmp . '/dead.log',
        'started' => time() - 10,
    ]]);
    file_put_contents($tmp . '/dead.log', "ERROR: failed_[token]* `bad`\n");
    TestHarness::call($bot, 'reattachYtdlpProcesses');
    TestHarness::assertSame([], TestHarness::getProp($bot, 'ytdlpProcesses'));
    $reqs = $mock->getRequests();
    $last = end($reqs);
    TestHarness::assertStringContains('failed\_\[token]\* \`bad\`', $last['post']['text'] ?? '');
});

TestHarness::test('CLI --version flag prints QBOT_VERSION and exits 0', function (): void {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../qbot.php') . ' --version';
    exec($cmd, $out, $code);
    TestHarness::assertSame(0, $code);
    TestHarness::assertStringContains('QBittorrent Telegram Bot v' . QBOT_VERSION, implode("\n", $out));
});
