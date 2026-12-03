<?php

declare(strict_types=1);

TestHarness::test('escapeMarkdown escapes special Markdown characters', function (): void {
    ['bot' => $bot] = TestHarness::createBot();
    $out = TestHarness::call($bot, 'escapeMarkdown', ['file_name [v1]* `test`']);
    TestHarness::assertSame('file\_name \[v1]\* \`test\`', $out);
});

TestHarness::test('tgCategoryKeyboard builds category and disk rows with active disk marker', function (): void {
    ['bot' => $bot] = TestHarness::createBot();
    $kb = TestHarness::call($bot, 'tgCategoryKeyboard', [1]);
    TestHarness::assertTrue(isset($kb['inline_keyboard']), 'Missing inline_keyboard');
    TestHarness::assertSame('dl:movies', $kb['inline_keyboard'][0][0]['callback_data']);
    TestHarness::assertSame('dl:series', $kb['inline_keyboard'][1][0]['callback_data']);
    $diskRow = $kb['inline_keyboard'][2];
    TestHarness::assertStringContains('💾 D1', $diskRow[0]['text']);
    TestHarness::assertStringContains('✅ Disk 2', $diskRow[1]['text']);
    TestHarness::assertSame('set_disk:0', $diskRow[0]['callback_data']);
    TestHarness::assertSame('set_disk:1', $diskRow[1]['callback_data']);
});

TestHarness::test('tgYtdlpFormatKeyboard builds video and audio buttons', function (): void {
    ['bot' => $bot] = TestHarness::createBot();
    $kb = TestHarness::call($bot, 'tgYtdlpFormatKeyboard');
    TestHarness::assertSame('yt_fmt:video', $kb['inline_keyboard'][0][0]['callback_data']);
    TestHarness::assertSame('yt_fmt:audio', $kb['inline_keyboard'][0][1]['callback_data']);
});

TestHarness::test('saveState and loadState round-trip persisted state', function (): void {
    ['bot' => $bot, 'tmp' => $tmp] = TestHarness::createBot();
    TestHarness::setProp($bot, 'knownChatIds', [1001, 1002]);
    TestHarness::setProp($bot, 'notifiedTorrentIds', ['abc' => 1700000000]);
    TestHarness::setProp($bot, 'notifiedTorrHashes', ['ts1']);
    TestHarness::setProp($bot, 'pendingLimits', ['abc' => ['limit' => 1024, 'attempts' => 1, 'next_attempt' => 0]]);
    TestHarness::setProp($bot, 'lastYtdlpVersionCheck', 1700001234);
    TestHarness::setProp($bot, 'ytdlpQueue', [['url' => 'https://youtu.be/xyz', 'dir' => '/tmp', 'chat_id' => 1001, 'queued' => 1700000000]]);

    TestHarness::call($bot, 'saveState');
    TestHarness::assertTrue(file_exists($tmp . '/bot_state.json'), 'State file not created');

    ['bot' => $bot2] = TestHarness::createBot(['state_file' => $tmp . '/bot_state.json']);
    TestHarness::call($bot2, 'loadState');
    TestHarness::assertSame([1001, 1002], TestHarness::getProp($bot2, 'knownChatIds'));
    TestHarness::assertSame(['abc' => 1700000000], TestHarness::getProp($bot2, 'notifiedTorrentIds'));
    TestHarness::assertSame(['ts1'], TestHarness::getProp($bot2, 'notifiedTorrHashes'));
    TestHarness::assertSame(1700001234, TestHarness::getProp($bot2, 'lastYtdlpVersionCheck'));
    TestHarness::assertSame(1, count(TestHarness::getProp($bot2, 'ytdlpQueue')));
});

TestHarness::test('loadState handles missing and corrupt state files gracefully', function (): void {
    ['bot' => $bot, 'tmp' => $tmp] = TestHarness::createBot();
    TestHarness::call($bot, 'loadState');
    TestHarness::assertSame([], TestHarness::getProp($bot, 'knownChatIds'));

    file_put_contents($tmp . '/bot_state.json', '{invalid-json');
    TestHarness::call($bot, 'loadState');
    TestHarness::assertSame(0, TestHarness::getProp($bot, 'lastYtdlpVersionCheck'));
});

