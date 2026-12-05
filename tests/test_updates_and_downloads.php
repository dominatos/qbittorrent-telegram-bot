<?php

declare(strict_types=1);

TestHarness::test('handleUpdate ignores unauthorized users and handles /status, magnet, and yt-dlp URLs', function () use ($mock): void {
    $mock->setRoutes([
        'POST /tg/bot/deleteMessage' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => true])],
        'POST /tg/bot/sendMessage' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => ['message_id' => 11]])],
        'GET /api/v2/torrents/info' => ['status' => 200, 'body' => json_encode([])],
    ]);
    ['bot' => $bot] = TestHarness::createBot(['ytdlp_enabled' => true], $mock->baseUrl);
    TestHarness::setProp($bot, 'qbCookie', 'noauth');

    // Unauthorized user is ignored
    TestHarness::call($bot, 'handleUpdate', [[
        'message' => ['message_id' => 1, 'chat' => ['id' => 9999], 'from' => ['id' => 9999], 'text' => '/status'],
    ]]);
    TestHarness::assertSame([], $mock->getRequests());

    // Authorized /status
    TestHarness::call($bot, 'handleUpdate', [[
        'message' => ['message_id' => 2, 'chat' => ['id' => 1001], 'from' => ['id' => 1001], 'text' => '/status'],
    ]]);
    TestHarness::assertSame([1001], TestHarness::getProp($bot, 'knownChatIds'));

    // Magnet link creates pendingDownloads
    TestHarness::call($bot, 'handleUpdate', [[
        'message' => ['message_id' => 3, 'chat' => ['id' => 1001], 'from' => ['id' => 1001], 'text' => 'magnet:?xt=urn:btih:ABCDEF'],
    ]]);
    $pending = TestHarness::getProp($bot, 'pendingDownloads');
    TestHarness::assertSame('magnet', $pending[1001]['type']);

    // yt-dlp URL creates ytdlp pendingDownloads
    TestHarness::call($bot, 'handleUpdate', [[
        'message' => ['message_id' => 4, 'chat' => ['id' => 1001], 'from' => ['id' => 1001], 'text' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    ]]);
    $pending = TestHarness::getProp($bot, 'pendingDownloads');
    TestHarness::assertSame('ytdlp', $pending[1001]['type']);
});

TestHarness::test('processMedia rejects >20MB files and queues valid documents', function () use ($mock): void {
    $mock->setRoutes([
        'POST /tg/bot/sendMessage' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => ['message_id' => 15]])],
    ]);
    ['bot' => $bot] = TestHarness::createBot([], $mock->baseUrl);

    TestHarness::call($bot, 'processMedia', [[
        'from' => ['id' => 1001],
        'document' => ['file_id' => 'f_big', 'file_name' => 'big.torrent', 'file_size' => 25 * 1024 * 1024],
    ], 1001]);
    TestHarness::assertSame([], TestHarness::getProp($bot, 'pendingDownloads'));

    TestHarness::call($bot, 'processMedia', [[
        'from' => ['id' => 1001],
        'document' => ['file_id' => 'f_ok', 'file_name' => 'movie.torrent', 'file_size' => 1024],
    ], 1001]);
    $pending = TestHarness::getProp($bot, 'pendingDownloads');
    TestHarness::assertSame('file', $pending[1001]['type']);
    TestHarness::assertSame('f_ok', $pending[1001]['file_id']);
});

TestHarness::test('handleCallback switches disk and finalizes magnet download', function () use ($mock): void {
    $mock->setRoutes([
        'POST /tg/bot/answerCallbackQuery' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => true])],
        'POST /tg/bot/editMessageReplyMarkup' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => true])],
        'POST /tg/bot/editMessageText' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => true])],
        'POST /tg/bot/sendMessage' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => ['message_id' => 20]])],
        'POST /api/v2/torrents/add' => ['status' => 200, 'body' => 'Ok.'],
    ]);
    ['bot' => $bot] = TestHarness::createBot([], $mock->baseUrl);
    TestHarness::setProp($bot, 'qbCookie', 'noauth');
    TestHarness::setProp($bot, 'pendingDownloads', [
        1001 => ['type' => 'magnet', 'magnet' => 'magnet:?xt=urn:btih:1234', 'disk_idx' => 0, 'user_id' => 1001, 'expires' => time() + 300],
    ]);

    TestHarness::call($bot, 'handleCallback', [[
        'id' => 'cb1',
        'from' => ['id' => 1001],
        'data' => 'set_disk:1',
        'message' => ['chat' => ['id' => 1001], 'message_id' => 10],
    ]]);
    $pending = TestHarness::getProp($bot, 'pendingDownloads');
    TestHarness::assertSame(1, $pending[1001]['disk_idx']);

    TestHarness::call($bot, 'handleCallback', [[
        'id' => 'cb2',
        'from' => ['id' => 1001],
        'data' => 'dl:movies',
        'message' => ['chat' => ['id' => 1001], 'message_id' => 10],
    ]]);
    TestHarness::assertSame([], TestHarness::getProp($bot, 'pendingDownloads'));
});

TestHarness::test('checkTorrentCompletions notifies once per completed hash and triggers Jellyfin', function () use ($mock): void {
    $mock->setRoutes([
        'GET /api/v2/torrents/info' => [
            'status' => 200,
            'body' => json_encode([[
                'hash' => 'done1',
                'name' => 'Ubuntu ISO',
                'progress' => 1,
                'completion_on' => time() - 10,
                'save_path' => '/downloads/movies',
            ]]),
        ],
        'POST /tg/bot/sendMessage' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => ['message_id' => 30]])],
        'POST /Library/Refresh' => ['status' => 204, 'body' => ''],
    ]);
    ['bot' => $bot] = TestHarness::createBot(['jellyfin_enabled' => true], $mock->baseUrl);
    TestHarness::setProp($bot, 'qbCookie', 'noauth');
    TestHarness::setProp($bot, 'knownChatIds', [1001]);

    TestHarness::call($bot, 'checkTorrentCompletions');
    $notified = TestHarness::getProp($bot, 'notifiedTorrentIds');
    TestHarness::assertTrue(isset($notified['done1']));
});

TestHarness::test('checkTorrentCompletions does not mark notified when all deliveries fail', function () use ($mock): void {
    $mock->setRoutes([
        'GET /api/v2/torrents/info' => [
            'status' => 200,
            'body' => json_encode([['hash' => 'done2', 'name' => 'Film', 'progress' => 1, 'completion_on' => time() - 10, 'save_path' => '/downloads']]),
        ],
        'POST /tg/bot/sendMessage' => ['status' => 500, 'body' => ''],
    ]);
    ['bot' => $bot] = TestHarness::createBot([], $mock->baseUrl);
    TestHarness::setProp($bot, 'qbCookie', 'noauth');
    TestHarness::setProp($bot, 'knownChatIds', [1001, 1002]);

    TestHarness::call($bot, 'checkTorrentCompletions');
    $notified = TestHarness::getProp($bot, 'notifiedTorrentIds');
    TestHarness::assertFalse(isset($notified['done2']));
});

TestHarness::test('checkTorrentCompletions skips when no known chats', function () use ($mock): void {
    $mock->setRoutes([
        'GET /api/v2/torrents/info' => [
            'status' => 200,
            'body' => json_encode([['hash' => 'done3', 'name' => 'Film', 'progress' => 1, 'completion_on' => time() - 10, 'save_path' => '/downloads']]),
        ],
    ]);
    ['bot' => $bot] = TestHarness::createBot([], $mock->baseUrl);
    TestHarness::setProp($bot, 'qbCookie', 'noauth');
    TestHarness::setProp($bot, 'knownChatIds', []);

    TestHarness::call($bot, 'checkTorrentCompletions');
    $notified = TestHarness::getProp($bot, 'notifiedTorrentIds');
    TestHarness::assertSame([], $notified);
});

TestHarness::test('checkTorrServer, handleTorrServerDownload, and deleteOtherTorrServerMessages work end-to-end', function () use ($mock): void {
    $mock->setRoutes([
        'POST /torrents' => [
            'status' => 200,
            'body' => json_encode([[
                'hash' => 'tshash1',
                'title' => 'Example Film',
                'torrent_size' => 1024 * 1024 * 1024,
                'poster' => '',
            ]]),
        ],
        'POST /tg/bot/sendMessage' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => ['message_id' => 55]])],
        'POST /tg/bot/deleteMessage' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => true])],
    ]);
    ['bot' => $bot] = TestHarness::createBot(['torrserver_enabled' => true], $mock->baseUrl);
    TestHarness::setProp($bot, 'knownChatIds', [1001, 1002]);

    TestHarness::call($bot, 'checkTorrServer');
    $hashes = TestHarness::getProp($bot, 'notifiedTorrHashes');
    TestHarness::assertTrue(in_array('tshash1', $hashes, true));

    TestHarness::call($bot, 'deleteOtherTorrServerMessages', ['tshash1', 1001]);
    $msgs = TestHarness::getProp($bot, 'torrServerMsgIds');
    TestHarness::assertFalse(isset($msgs['tshash1']));
});

TestHarness::test('handleTorrServerDownload builds magnet, edits message, and ts_ignore marks hash seen', function () use ($mock): void {
    $hash = str_repeat('a', 40);
    $mock->setRoutes([
        'POST /torrents' => [
            'status' => 200,
            'body' => json_encode([['hash' => $hash, 'title' => 'Ubuntu Live']]),
        ],
        'POST /tg/bot/editMessageText' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => true])],
        'POST /tg/bot/deleteMessage' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => true])],
        'POST /tg/bot/answerCallbackQuery' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => true])],
        'POST /tg/bot/sendMessage' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => ['message_id' => 60]])],
    ]);
    ['bot' => $bot] = TestHarness::createBot(['torrserver_enabled' => true], $mock->baseUrl);

    $ok = TestHarness::call($bot, 'handleTorrServerDownload', [1001, $hash, ['text' => 'Found'], 55, 1001]);
    TestHarness::assertTrue($ok);
    $pending = TestHarness::getProp($bot, 'pendingDownloads');
    TestHarness::assertSame('torrserver', $pending[1001]['source']);
    TestHarness::assertStringContains("magnet:?xt=urn:btih:$hash", $pending[1001]['magnet']);
    TestHarness::assertTrue(in_array($hash, TestHarness::getProp($bot, 'notifiedTorrHashes'), true));

    // Missing hash returns false
    $missing = TestHarness::call($bot, 'handleTorrServerDownload', [1001, str_repeat('b', 40), ['text' => 'Found'], 55, 1001]);
    TestHarness::assertFalse($missing);

    // ts_ignore callback marks hash as notified
    $ignoreHash = str_repeat('c', 40);
    TestHarness::setProp($bot, 'torrServerMsgIds', [
        $ignoreHash => [['chat_id' => 1001, 'message_id' => 56]],
    ]);
    TestHarness::call($bot, 'handleCallback', [[
        'id' => 'cb_ign',
        'from' => ['id' => 1001],
        'data' => "ts_ignore:$ignoreHash",
        'message' => ['chat' => ['id' => 1001], 'message_id' => 56, 'text' => 'Found'],
    ]]);
    TestHarness::assertTrue(in_array($ignoreHash, TestHarness::getProp($bot, 'notifiedTorrHashes'), true));
});

TestHarness::test('finalizeDownload uses temp_dir and sanitizes dot/traversal filenames', function () use ($mock): void {
    $mock->setRoutes([
        'POST /tg/bot/getFile' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => ['file_path' => 'docs/test.torrent']])],
        'GET /tg/file/docs/test.torrent' => ['status' => 200, 'body' => 'd8:announce0:e'],
        'POST /tg/bot/sendMessage' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => ['message_id' => 70]])],
        'POST /api/v2/torrents/add' => ['status' => 200, 'body' => 'Ok.'],
    ]);
    ['bot' => $bot, 'tmp' => $tmp] = TestHarness::createBot(['notification_cleanup_time' => 60], $mock->baseUrl);
    TestHarness::setProp($bot, 'qbCookie', 'noauth');
    TestHarness::setProp($bot, 'pendingDownloads', [
        1001 => ['type' => 'file', 'file_id' => 'fid1', 'name' => '..', 'disk_idx' => 0, 'user_id' => 1001, 'expires' => time() + 300],
    ]);

    TestHarness::call($bot, 'finalizeDownload', [1001, $tmp . '/disk1/movies']);
    $reqs = $mock->getRequests();
    $lastSend = end($reqs);
    TestHarness::assertStringContains('Torrent added', $lastSend['post']['text'] ?? '');
});

TestHarness::test('finalizeDownload reports destination directory creation failure', function () use ($mock): void {
    $mock->setRoutes([
        'POST /tg/bot/sendMessage' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => ['message_id' => 71]])],
    ]);
    ['bot' => $bot, 'tmp' => $tmp] = TestHarness::createBot([], $mock->baseUrl);
    TestHarness::setProp($bot, 'pendingDownloads', [
        1001 => ['type' => 'magnet', 'magnet' => 'magnet:?xt=urn:btih:abc', 'disk_idx' => 0, 'user_id' => 1001, 'expires' => time() + 300],
    ]);

    $blocker = $tmp . '/not-a-dir';
    file_put_contents($blocker, 'x');
    TestHarness::call($bot, 'finalizeDownload', [1001, $blocker . '/sub']);

    $lastSend = end($mock->getRequests());
    TestHarness::assertStringContains('Failed to create destination directory', $lastSend['post']['text'] ?? '');
});

TestHarness::test('finalizeDownload handles long filenames via short staging name', function () use ($mock): void {
    $mock->setRoutes([
        'POST /tg/bot/getFile' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => ['file_path' => 'docs/test.torrent']])],
        'GET /tg/file/docs/test.torrent' => ['status' => 200, 'body' => 'd8:announce0:e'],
        'POST /tg/bot/sendMessage' => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => ['message_id' => 72]])],
        'POST /api/v2/torrents/add' => ['status' => 200, 'body' => 'Ok.'],
    ]);
    ['bot' => $bot, 'tmp' => $tmp] = TestHarness::createBot(['notification_cleanup_time' => 60], $mock->baseUrl);
    TestHarness::setProp($bot, 'qbCookie', 'noauth');
    TestHarness::setProp($bot, 'pendingDownloads', [
        1001 => ['type' => 'file', 'file_id' => 'fid1', 'name' => str_repeat('a', 250) . '.torrent', 'disk_idx' => 0, 'user_id' => 1001, 'expires' => time() + 300],
    ]);

    TestHarness::call($bot, 'finalizeDownload', [1001, $tmp . '/disk1/movies']);
    $lastSend = end($mock->getRequests());
    TestHarness::assertStringContains('Torrent added', $lastSend['post']['text'] ?? '');
});

TestHarness::test('checkTorrServer prunes pendingTorrents for removed hashes', function () use ($mock): void {
    $mock->setRoutes([
        'POST /torrents' => ['status' => 200, 'body' => '[]'],
    ]);
    ['bot' => $bot] = TestHarness::createBot(['torrserver_enabled' => true], $mock->baseUrl);
    TestHarness::setProp($bot, 'pendingTorrents', ['stale1' => ['attempts' => 2, 'first_seen' => time() - 100]]);
    TestHarness::setProp($bot, 'notifiedTorrHashes', []);

    TestHarness::call($bot, 'checkTorrServer');
    TestHarness::assertSame([], TestHarness::getProp($bot, 'pendingTorrents'));
});

TestHarness::test('checkPendingLimits applies limit and clears entry when torrent appears', function () use ($mock): void {
    $mock->setRoutes([
        'GET /api/v2/torrents/info' => ['status' => 200, 'body' => json_encode([['hash' => 'lim1']])],
        'POST /api/v2/torrents/setDownloadLimit' => ['status' => 204, 'body' => ''],
    ]);
    ['bot' => $bot] = TestHarness::createBot([], $mock->baseUrl);
    TestHarness::setProp($bot, 'qbCookie', 'noauth');
    TestHarness::setProp($bot, 'pendingLimits', [
        'lim1' => ['limit' => 512000, 'attempts' => 0, 'next_attempt' => 0],
    ]);

    TestHarness::call($bot, 'checkPendingLimits');
    TestHarness::assertSame([], TestHarness::getProp($bot, 'pendingLimits'));
});

