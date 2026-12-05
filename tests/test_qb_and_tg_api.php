<?php

declare(strict_types=1);

TestHarness::test('qbLogin supports qBittorrent 4.x (200 + SID=)', function () use ($mock): void {
    $mock->setRoutes([
        'POST /api/v2/auth/login' => [
            'status' => 200,
            'headers' => ['Set-Cookie: SID=abc123; path=/; HttpOnly'],
            'body' => 'Ok.',
        ],
    ]);
    ['bot' => $bot] = TestHarness::createBot([], $mock->baseUrl);
    $ok = TestHarness::call($bot, 'qbLogin');
    TestHarness::assertTrue($ok);
    TestHarness::assertSame('SID=abc123', TestHarness::getProp($bot, 'qbCookie'));
});

TestHarness::test('qbLogin supports qBittorrent 5.2+ (204 + QBT_SID_<port>=)', function () use ($mock): void {
    $mock->setRoutes([
        'POST /api/v2/auth/login' => [
            'status' => 204,
            'headers' => ['Set-Cookie: QBT_SID_8080=xyz987; path=/'],
            'body' => '',
        ],
    ]);
    ['bot' => $bot] = TestHarness::createBot([], $mock->baseUrl);
    $ok = TestHarness::call($bot, 'qbLogin');
    TestHarness::assertTrue($ok);
    TestHarness::assertSame('QBT_SID_8080=xyz987', TestHarness::getProp($bot, 'qbCookie'));
});

TestHarness::test('qbLogin supports qBittorrent 5.2+ auth bypass (204 without cookie)', function () use ($mock): void {
    $mock->setRoutes([
        'POST /api/v2/auth/login' => [
            'status' => 204,
            'body' => '',
        ],
    ]);
    ['bot' => $bot, 'logger' => $logger] = TestHarness::createBot([], $mock->baseUrl);
    $ok = TestHarness::call($bot, 'qbLogin');
    TestHarness::assertTrue($ok);
    TestHarness::assertSame('noauth', TestHarness::getProp($bot, 'qbCookie'));
    TestHarness::assertTrue($logger->hasMessage('info', 'authentication bypass mode'));
});

TestHarness::test('qbLogin logs wrong credentials and IP ban failures', function () use ($mock): void {
    $mock->setRoutes([
        'POST /api/v2/auth/login' => ['status' => 200, 'body' => 'Fails.'],
    ]);
    ['bot' => $bot, 'logger' => $logger] = TestHarness::createBot([], $mock->baseUrl);
    TestHarness::assertFalse(TestHarness::call($bot, 'qbLogin'));
    TestHarness::assertTrue($logger->hasMessage('error', 'Wrong username or password'));

    $mock->setRoutes([
        'POST /api/v2/auth/login' => ['status' => 403, 'body' => 'Banned.'],
    ]);
    ['bot' => $bot2, 'logger' => $logger2] = TestHarness::createBot([], $mock->baseUrl);
    TestHarness::assertFalse(TestHarness::call($bot2, 'qbLogin'));
    TestHarness::assertTrue($logger2->hasMessage('error', 'IP banned'));
    $reqsBeforeCooldown = count($mock->getRequests());
    TestHarness::assertFalse(TestHarness::call($bot2, 'qbLogin'));
    TestHarness::assertSame($reqsBeforeCooldown, count($mock->getRequests()));
});

TestHarness::test('qbRequest handles GET JSON, POST 204, and single 403 re-login retry', function () use ($mock): void {
    $mock->setRoutes([
        'POST /api/v2/auth/login' => [
            'status' => 200,
            'headers' => ['Set-Cookie: SID=fresh'],
            'body' => 'Ok.',
        ],
        'GET /api/v2/torrents/info' => [
            'sequence' => [
                ['status' => 403, 'body' => 'Forbidden'],
                ['status' => 200, 'body' => json_encode([['hash' => 'h1', 'name' => 'Ubuntu']])],
            ],
        ],
        'POST /api/v2/torrents/pause' => [
            'status' => 204,
            'body' => '',
        ],
    ]);
    ['bot' => $bot] = TestHarness::createBot([], $mock->baseUrl);
    TestHarness::setProp($bot, 'qbCookie', 'SID=stale');

    $info = TestHarness::call($bot, 'qbRequest', ['/api/v2/torrents/info', ['filter' => 'all']]);
    TestHarness::assertTrue(is_array($info) && count($info) === 1);
    TestHarness::assertSame('h1', $info[0]['hash']);
    TestHarness::assertSame('SID=fresh', TestHarness::getProp($bot, 'qbCookie'));

    $pauseRes = TestHarness::call($bot, 'qbRequest', ['/api/v2/torrents/pause', ['hashes' => 'h1'], true]);
    TestHarness::assertSame('', $pauseRes);
});

TestHarness::test('checkTorrentCompletions falls back to torrents/stop when torrents/pause returns 404 (qBittorrent 5.x)', function () use ($mock): void {
    $mock->setRoutes([
        'GET /api/v2/torrents/info' => [
            'status' => 200,
            'body' => json_encode([['hash' => 'h5', 'name' => 'Debian']]),
        ],
        'POST /api/v2/torrents/pause' => ['status' => 404, 'body' => ''],
        'POST /api/v2/torrents/stop' => ['status' => 200, 'body' => ''],
        'POST /tg/bot/sendMessage' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => ['message_id' => 1]])],
    ]);
    ['bot' => $bot] = TestHarness::createBot(['action_on_complete' => 'stop'], $mock->baseUrl);
    TestHarness::setProp($bot, 'qbCookie', 'QBT_SID_18080=abc');
    TestHarness::setProp($bot, 'knownChatIds', [1001]);

    TestHarness::call($bot, 'checkTorrentCompletions');

    $paths = array_map(fn(array $r): string => $r['method'] . ' ' . $r['uri'], $mock->getRequests());
    TestHarness::assertTrue(in_array('POST /api/v2/torrents/pause', $paths, true));
    TestHarness::assertTrue(in_array('POST /api/v2/torrents/stop', $paths, true));
    TestHarness::assertTrue(isset(TestHarness::getProp($bot, 'notifiedTorrentIds')['h5']));
});

TestHarness::test('checkPendingLimits defers without incrementing attempts during qbLoginCooldownUntil', function () use ($mock): void {
    $mock->setRoutes([]);
    ['bot' => $bot] = TestHarness::createBot([], $mock->baseUrl);
    $cooldownUntil = time() + 120;
    TestHarness::setProp($bot, 'qbCookie', null);
    TestHarness::setProp($bot, 'qbLoginCooldownUntil', $cooldownUntil);
    TestHarness::setProp($bot, 'pendingLimits', [
        'lim_cool' => ['limit' => 500000, 'attempts' => 0, 'next_attempt' => 0],
    ]);

    TestHarness::call($bot, 'checkPendingLimits');

    $limits = TestHarness::getProp($bot, 'pendingLimits');
    TestHarness::assertSame(0, $limits['lim_cool']['attempts']);
    TestHarness::assertSame($cooldownUntil, $limits['lim_cool']['next_attempt']);
    TestHarness::assertSame([], $mock->getRequests());
});

TestHarness::test('tgApiRequest, tgSendMessage, and tgSendPhoto parse Telegram responses', function () use ($mock): void {
    $mock->setRoutes([
        'POST /tg/bot/sendMessage' => [
            'status' => 200,
            'body' => json_encode(['ok' => true, 'result' => ['message_id' => 42]]),
        ],
        'POST /tg/bot/sendPhoto' => [
            'status' => 200,
            'body' => json_encode(['ok' => true, 'result' => ['message_id' => 43]]),
        ],
    ]);
    ['bot' => $bot] = TestHarness::createBot([], $mock->baseUrl);
    $r1 = TestHarness::call($bot, 'tgSendMessage', [1001, 'Hello', 'Markdown', ['inline_keyboard' => []]]);
    TestHarness::assertSame(42, $r1['message_id']);

    $r2 = TestHarness::call($bot, 'tgSendPhoto', [1001, 'https://example.com/p.jpg', 'Poster']);
    TestHarness::assertSame(43, $r2['message_id']);
});

TestHarness::test('jellyfinRefreshLibrary handles disabled, missing key, and HTTP 204', function () use ($mock): void {
    $mock->setRoutes([]);
    ['bot' => $botDisabled] = TestHarness::createBot(['jellyfin_enabled' => false], $mock->baseUrl);
    TestHarness::call($botDisabled, 'jellyfinRefreshLibrary');
    TestHarness::assertSame([], $mock->getRequests());

    ['bot' => $botNoKey, 'logger' => $loggerNoKey] = TestHarness::createBot([
        'jellyfin_enabled' => true,
        'jellyfin_api_key' => '',
    ], $mock->baseUrl);
    TestHarness::call($botNoKey, 'jellyfinRefreshLibrary');
    TestHarness::assertTrue($loggerNoKey->hasMessage('error', 'API key is not configured'));

    $mock->setRoutes(['POST /Library/Refresh' => ['status' => 204, 'body' => '']]);
    ['bot' => $botOk, 'logger' => $loggerOk] = TestHarness::createBot(['jellyfin_enabled' => true], $mock->baseUrl);
    TestHarness::call($botOk, 'jellyfinRefreshLibrary');
    TestHarness::assertTrue($loggerOk->hasMessage('info', 'triggered successfully'));
});

TestHarness::test('torrServerRequest sends JSON payload and parses array response', function () use ($mock): void {
    $mock->setRoutes([
        'POST /torrents' => [
            'status' => 200,
            'body' => json_encode([['hash' => 'ts1', 'title' => 'Movie']]),
        ],
    ]);
    ['bot' => $bot] = TestHarness::createBot([
        'torrserver_user' => 'tsuser',
        'torrserver_pass' => 'tspass',
    ], $mock->baseUrl);
    $res = TestHarness::call($bot, 'torrServerRequest', ['/torrents', ['action' => 'list']]);
    TestHarness::assertTrue(is_array($res) && $res[0]['hash'] === 'ts1');
});
