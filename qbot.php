#!/usr/bin/env php
<?php
//coded by Sviatoslav 
// https://github.com/dominatos/qbittorrent-telegram-bot
declare(strict_types=1);

const QBOT_VERSION = '1.2.38';
const MAX_PENDING_LIMIT_ATTEMPTS = 5;

if (php_sapi_name() !== 'cli') {
    die("This script must be run from the command line.\n");
}

date_default_timezone_set('UTC');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/bot_errors.log');
ini_set('memory_limit', '256M');

interface LoggerInterface
{
    /**
     * Record an error-level log entry.
     *
     * Appends the given message (prefixed with a timestamp and an `ERROR` level tag) to the configured log and writes it to stdout.
     *
     * @param string $msg The error message to record.
     */
    public function error(string $msg): void;

    /**
     * Logs an informational message.
     *
     * @param string $msg The informational message to log.
     * @return void
     */
    public function info(string $msg): void;

    /**
     * Logs a warning message.
     *
     * @param string $msg The warning message to log.
     * @return void
     */
    public function warning(string $msg): void;
}

final class QBittorrentBot
{
    // =================== CONFIGURATION ===================
    /** @var array Bot configuration loaded from config.php */
    private array $config;

    // =================== STATE ===================
    /** @var array Telegram API base URLs (api and file) */
    private array $apiBase;
    /** @var array Pending download requests tracked per chat ID */
    private array $pendingDownloads = [];
    /** @var array Map of chat ID to array of last status message IDs for cleanup */
    private array $lastStatusMessageIds = [];
    /** @var array List of chat IDs the bot has interacted with or are whitelisted */
    private array $knownChatIds = [];
    /** @var array Map of torrent hash/ID to notification timestamp to prevent completion duplicates */
    private array $notifiedTorrentIds = [];
    /** @var array List of TorrServer hashes already notified to users */
    private array $notifiedTorrHashes = [];
    /** @var array Map of TorrServer hash to array of notification message info for cross-chat cleanup */
    private array $torrServerMsgIds = []; // hash => [['chat_id'=>int,'message_id'=>int], ...]
    /** @var array List of messages scheduled for deletion */
    private array $pendingDeletions = [];
    /** @var array Tracked background yt-dlp processes with metadata */
    private array $ytdlpProcesses = []; // ['pid'=>int,'chat_id'=>int,'url'=>string,'dir'=>string,'log_file'=>string,'started'=>int]
    /** @var array Enqueued yt-dlp jobs waiting for a concurrency slot */
    private array $ytdlpQueue = []; // ['url'=>string,'dir'=>string,'chat_id'=>int,'queued'=>int]
    /** @var string|null Active qBittorrent session SID cookie */
    private ?string $qbCookie = null;
    /** @var int Unix timestamp until which qbLogin() skips retry attempts after auth failure or IP ban */
    private int $qbLoginCooldownUntil = 0;
    /** @var array Map of torrent hash to attempt count and first-seen timestamp for retry logic */
    private array $pendingTorrents = []; // ['hash' => ['attempts' => 0, 'first_seen' => timestamp]]

    /** @var int Telegram update offset for polling */
    private int $offset = 0;
    /** @var int Timestamp of the last qBittorrent status check */
    private int $lastCheck = 0;
    /** @var int Timestamp of the last TorrServer polling check */
    private int $lastTorrCheck = 0;
    /** @var array Map of torrent hash to speed limit settings for async enforcement */
    private array $pendingLimits = [];
    /** @var int Timestamp of the last state file persistence */
    private int $lastSave = 0;
    /** @var int Timestamp of the last yt-dlp version check */
    private int $lastYtdlpVersionCheck = 0;
    /** @var int Consecutive failure count for TorrServer requests */
    private int $torrServerFailCount = 0;
    /** @var LoggerInterface Logger instance for recording system events */
    private LoggerInterface $logger;

    /**
     * Initialize the bot runtime: load configuration, prepare logging and API endpoints, restore state, and reattach background jobs.
     *
     * Loads and validates `config.php` (terminates the process with a brief message if the file is missing), builds Telegram API base URLs, ensures the configured log directory exists, instantiates a file-backed logger, restores persisted bot state, reattaches any tracked background yt-dlp processes, and initializes the status timestamp.
     * 
     * Validates that all required configuration keys (`bot_token`, `allowed_user_ids`, `disks`, `qb_url`, `categories`) are present.
     */
    public function __construct()
    {
        $configFile = __DIR__ . '/config.php';
        if (!file_exists($configFile)) {
            die("Error: config.php not found. Copy config.php.example to config.php and configure it.\n");
        }
        $this->config = require $configFile;

        // Basic validation
        $requiredKeys = ['bot_token', 'allowed_user_ids', 'disks', 'qb_url', 'categories']; // 'dirs' was renamed to 'categories' in example, need to match
        // Let's stick to 'categories' as used in example, but legacy code used DIRS. 
        // I should use 'categories' in config and code.
        foreach ($requiredKeys as $key) {
            if (!isset($this->config[$key])) {
                die("Error: Missing required config key: '$key'. Check config.php.\n");
            }
        }
        if (!is_array($this->config['allowed_user_ids']) || $this->config['allowed_user_ids'] === []) {
            die("Error: 'allowed_user_ids' must be a non-empty array of Telegram user IDs. Check config.php.\n");
        }

        $this->apiBase = [
            'api' => 'https://api.telegram.org/bot' . $this->config['bot_token'] . '/',
            'file' => 'https://api.telegram.org/file/bot' . $this->config['bot_token'] . '/'
        ];

        $logFile = $this->config['log_file'] ?? __DIR__ . '/data/bot.log';
        $logDir = dirname($logFile);
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }

        $this->logger = new class ($logFile) implements LoggerInterface {
            private string $logFile;
            /**
             * Set the log file path used by the instance.
             *
             * @param string $logFile Path to the log file where messages will be written.
             */
            public function __construct(string $logFile)
            {
                $this->logFile = $logFile;
            }
            /**
             * Logs an error message to the configured log file and echoes it to stdout.
             *
             * @param string $msg The error message to record.
             * @return void
             */
            public function error(string $msg): void
            {
                $out = "[" . date('Y-m-d H:i:s') . "] ERROR: $msg\n";
                if (file_put_contents($this->logFile, $out, FILE_APPEND) === false) {
                    error_log("Failed to write to log file {$this->logFile}. Original message: $msg");
                }
                echo "ERROR: $msg\n";
            }
            /**
             * Logs an informational message to the configured log file and to stdout, prefixed with a timestamp and "INFO:".
             *
             * @param string $msg The message to log.
             */
            public function info(string $msg): void
            {
                $out = "[" . date('Y-m-d H:i:s') . "] INFO: $msg\n";
                if (file_put_contents($this->logFile, $out, FILE_APPEND) === false) {
                    error_log("Failed to write to log file {$this->logFile}. Original message: $msg");
                }
                echo "INFO: $msg\n";
            }
            /**
             * Logs a warning message to the configured log file and to stdout, prefixed with a timestamp and "WARN:".
             *
             * @param string $msg The message to log.
             */
            public function warning(string $msg): void
            {
                $out = "[" . date('Y-m-d H:i:s') . "] WARN: $msg\n";
                if (file_put_contents($this->logFile, $out, FILE_APPEND) === false) {
                    error_log("Failed to write to log file {$this->logFile}. Original message: $msg");
                }
                echo "WARN: $msg\n";
            }
        };

        $this->loadState();
        $this->reattachYtdlpProcesses();
    }

    /**
     * Loads persisted bot state from the configured state file (or legacy file) and restores in-memory fields.
     *
     * Restores known chats, notified torrent IDs, notified TorrServer hashes, TorrServer message ID mappings,
     * last status message IDs (supports both single-ID and array formats), pending limit retries, TorrServer
     * metadata-retry tracking, and validated yt-dlp process entries.
     * 
     * Key restoration logic:
     * - Migrates `notified_torrents` from flat arrays to map format if needed.
     * - Handles `last_status_ids` legacy format (single ID) by wrapping them into arrays.
     * - Validates `ytdlp_processes` entries against required keys before restoration.
     * 
     * If the configured state file is missing, the legacy location is checked; if the file cannot be read, the method logs an error and returns without modifying state.
     *
     * Also merges any configured `allowed_user_ids` into the known chats list so those users receive notifications even if they have not interacted with the bot.
     */
    private function loadState(): void
    {
        $stateFile = $this->config['state_file'] ?? __DIR__ . '/data/bot_state.json';
        if (!file_exists($stateFile)) {
            // Check legacy location just in case
            $legacy = __DIR__ . '/bot_state.json';
            if (file_exists($legacy)) {
                $stateFile = $legacy;
            } else {
                $this->mergeAllowedUsersIntoKnownChats();
                return;
            }
        }
        $raw = @file_get_contents($stateFile);
        if ($raw === false) {
            $error = error_get_last();
            $this->logger->error("Failed to read state file: $stateFile. Error: " . ($error['message'] ?? 'Unknown'));
            $this->mergeAllowedUsersIntoKnownChats();
            return;
        }
        $state = $this->decodeJsonArray($raw, "state file ($stateFile)");
        if (is_array($state)) {
            $tmp = $state['known_chats'] ?? [];
            $this->knownChatIds = is_array($tmp) ? $tmp : [];

            $notified = $state['notified_torrents'] ?? [];
            $this->notifiedTorrentIds = [];
            foreach ($notified as $k => $v) {
                if (is_int($k)) {
                    $this->notifiedTorrentIds[$v] = time(); // Migrate old flat array format
                } else {
                    $this->notifiedTorrentIds[$k] = $v;
                }
            }

            $tmp = $state['notified_torr_hashes'] ?? [];
            $this->notifiedTorrHashes = is_array($tmp) ? $tmp : [];
            $tmp = $state['torrServerMsgIds'] ?? [];
            $this->torrServerMsgIds = is_array($tmp) ? $tmp : [];
            // Handle both old format (single ID) and new format (array of IDs)
            $statusIds = $state['last_status_ids'] ?? [];
            foreach ($statusIds as $chatId => $ids) {
                $this->lastStatusMessageIds[$chatId] = is_array($ids) ? $ids : [$ids];
            }

            $this->pendingLimits = $state['pendingLimits'] ?? [];
            if (!is_array($this->pendingLimits)) {
                $this->pendingLimits = [];
            }

            // Restore TorrServer metadata-retry tracking (backward-compatible: key may be absent)
            $this->pendingTorrents = [];
            foreach ($state['pendingTorrents'] ?? [] as $hash => $info) {
                if (is_array($info) && isset($info['attempts'], $info['first_seen'])) {
                    $this->pendingTorrents[(string) $hash] = [
                        'attempts' => (int) $info['attempts'],
                        'first_seen' => (int) $info['first_seen'],
                    ];
                }
            }

            // Restore yt-dlp version-check timestamp (backward-compatible: key may be absent)
            $ytv = $state['ytdlp_version_check'] ?? [];
            if (is_array($ytv)) {
                $this->lastYtdlpVersionCheck = isset($ytv['last_check']) && is_numeric($ytv['last_check'])
                    ? (int) $ytv['last_check']
                    : 0;
            }

            // Restore yt-dlp processes (backward-compatible: key may be absent)
            $tmp = $state['ytdlp_queue'] ?? [];
            $this->ytdlpQueue = is_array($tmp) ? $tmp : [];
            $requiredYtdlpKeys = ['pid', 'chat_id', 'url', 'dir', 'log_file', 'started'];
            foreach ($state['ytdlp_processes'] ?? [] as $proc) {
                if (!is_array($proc)) {
                    continue;
                }
                // Validate all required fields are present
                $valid = true;
                foreach ($requiredYtdlpKeys as $rk) {
                    if (!array_key_exists($rk, $proc)) {
                        $valid = false;
                        break;
                    }
                }
                if ($valid) {
                    $this->ytdlpProcesses[] = $proc;
                }
            }
        }

        // Feature: Automatically add allowed users to known chats so they receive
        // notifications even if they haven't messaged the bot yet (e.g. fresh state).
        $this->mergeAllowedUsersIntoKnownChats();
    }

    /**
     * Merges configured `allowed_user_ids` into `knownChatIds`.
     *
     * Ensures allowed users receive notifications even before they have messaged the bot,
     * including on a fresh install where no state file exists.
     */
    private function mergeAllowedUsersIntoKnownChats(): void
    {
        if (empty($this->config['allowed_user_ids'])) {
            return;
        }
        foreach ($this->config['allowed_user_ids'] as $uid) {
            if (!in_array($uid, $this->knownChatIds)) {
                $this->knownChatIds[] = $uid;
            }
        }
    }

    /**
     * Save selected runtime state to the configured state file for later restoration.
     *
     * Writes a JSON snapshot containing known chat IDs, notified torrent IDs and hashes,
     * TorrServer notification message IDs, last status message IDs, pending limit retries,
     * TorrServer metadata-retry tracking, tracked yt-dlp processes, and a timestamp to the
     * configured state file (defaults to `data/bot_state.json`).
     * 
     * Implementation details:
     * - Uses an atomic write pattern: writes to a `.tmp` file first, then renames it to the target file.
     * - Ensures the state directory exists before writing.
     * - Logs an error if the JSON encoding or the file write/rename fails.
     */
    private function saveState(): void
    {
        $state = [
            'known_chats' => array_values(array_unique($this->knownChatIds)),
            'notified_torrents' => $this->notifiedTorrentIds,
            'notified_torr_hashes' => $this->notifiedTorrHashes,
            'torrServerMsgIds' => $this->torrServerMsgIds,
            'last_status_ids' => $this->lastStatusMessageIds,
            'ytdlp_processes' => array_map(function ($p) {
                unset($p['proc']);
                return $p;
            }, $this->ytdlpProcesses),
            'ytdlp_queue' => $this->ytdlpQueue,
            'pendingLimits' => $this->pendingLimits,
            'pendingTorrents' => $this->pendingTorrents,
            'ytdlp_version_check' => [
                'last_check' => $this->lastYtdlpVersionCheck
            ],
            'timestamp' => time()
        ];
        $stateFile = $this->config['state_file'] ?? __DIR__ . '/data/bot_state.json';
        $stateDir = dirname($stateFile);
        if (!is_dir($stateDir)) {
            @mkdir($stateDir, 0775, true);
        }
        $tmp = $stateFile . '.tmp.' . getmypid();
        $json = json_encode($state);
        if ($json === false || json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error("saveState json_encode failed: " . json_last_error_msg());
            return;
        }
        $written = file_put_contents($tmp, $json);
        if ($written === strlen($json)) {
            if (!@rename($tmp, $stateFile)) {
                @unlink($tmp);
                $this->logger->error("saveState failed to rename tmp to state file: $stateFile");
            }
        } else {
            @unlink($tmp);
            $this->logger->error("saveState write size mismatch or failure for $stateFile (expected " . strlen($json) . ", got " . var_export($written, true) . ")");
        }
    }

    /**
     * Escapes Telegram MarkdownV1 special characters in the given text.
     *
     * Escapes the characters: underscore (`_`), asterisk (`*`), left bracket (`[`), and backtick (<code>`</code>)
     * so the returned string can be safely used with Telegram's MarkdownV1 formatting.
     *
     * @param string $text The input text to escape.
     * @return string The input text with MarkdownV1 special characters escaped.
     */

    private function decodeJsonArray(string $raw, string $context): ?array
    {
        if (trim($raw) === '') {
            return null;
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            return is_array($decoded) ? $decoded : null;
        } catch (\JsonException $e) {
            $this->logger->error("Invalid JSON in {$context}: " . $e->getMessage());
            return null;
        }
    }

    private function escapeMarkdown(string $text): string
    {
        return str_replace(['_', '*', '[', '`'], ['\_', '\*', '\[', '\`'], $text);
    }

    /**
     * Calls a Telegram Bot API method and returns the method result on success.
     *
     * Executes an HTTP POST to the configured Telegram API base URL with the provided parameters.
     * Uses cURL for the request and decodes the JSON response.
     *
     * @param string $method Telegram API method name (e.g., "sendMessage").
     * @param array $params Parameters to include in the POST request.
     * @return mixed The `result` field from the Telegram response, or `null` if the request failed or the response's `ok` flag is false (an error is logged on failure).
     * 
     * Note on PHP 8.0+: cURL handle cleanup is automatic as `$ch` is now an object (`CurlHandle`) that is garbage-collected when it falls out of scope. 
     * The `curl_close()` call is retained for legacy compatibility but is a no-op in modern PHP and deprecated since 8.5.
     */
    private function tgApiRequest(string $method, array $params = []): mixed
    {
        $ch = curl_init($this->apiBase['api'] . $method);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $params,
            CURLOPT_TIMEOUT => $this->config['poll_timeout'] + 5
        ]);
        $res = curl_exec($ch);
        curl_close($ch);
        $data = $this->decodeJsonArray((string) $res, "tgApiRequest($method)");
        if (!$data || !isset($data['ok']) || !$data['ok']) {
            $this->logger->error("tgApiRequest failed for method $method. Response: " . (string) $res);
            return null;
        }
        return $data['result'];
    }

    /**
     * Send a text message to a Telegram chat.
     *
     * @param int $chatId The target chat identifier.
     * @param string $text The message text to send. May include markup understood by Telegram when `$parseMode` is set.
     * @param string|null $parseMode Optional Telegram parse mode (for example "MarkdownV2" or "HTML").
     * @param array|null $replyMarkup Optional reply markup (inline keyboard or other). This array will be JSON-encoded.
     * @return mixed The decoded Telegram API response on success, or `null` on failure.
     */
    private function tgSendMessage(int $chatId, string $text, ?string $parseMode = null, ?array $replyMarkup = null): mixed
    {
        $params = ['chat_id' => $chatId, 'text' => $text];
        if ($parseMode)
            $params['parse_mode'] = $parseMode;
        if ($replyMarkup)
            $params['reply_markup'] = json_encode($replyMarkup);
        return $this->tgApiRequest('sendMessage', $params);
    }

    /**
     * Sends a photo to the specified Telegram chat with an optional caption and reply markup.
     *
     * @param int $chatId Target chat identifier.
     * @param string $photo Telegram `file_id`, an HTTP URL, or a multipart upload reference identifying the photo.
     * @param string $caption Caption text to include with the photo.
     * @param string|null $parseMode Optional parse mode for the caption (e.g., "MarkdownV2" or "HTML").
     * @param array|null $replyMarkup Optional reply markup array (inline keyboard / reply markup).
     * @return mixed The decoded Telegram API `result` on success, or `null` on failure.
     */
    private function tgSendPhoto(int $chatId, string $photo, string $caption, ?string $parseMode = null, ?array $replyMarkup = null): mixed
    {
        $params = ['chat_id' => $chatId, 'photo' => $photo, 'caption' => $caption];
        if ($parseMode)
            $params['parse_mode'] = $parseMode;
        if ($replyMarkup)
            $params['reply_markup'] = json_encode($replyMarkup);
        return $this->tgApiRequest('sendPhoto', $params);
    }

    /**
     * Builds an inline Telegram keyboard with category buttons and disk selection buttons.
     *
     * The keyboard contains one row per configured category (each button callback: `dl:{categoryKey}`)
     * and a final row with one button per configured disk. Disk buttons indicate the currently selected
     * disk with a checkmark and append available free space in GB when determinable; disk callbacks use
     * `set_disk:{index}`.
     *
     * @param int $currentDiskIdx Index of the currently selected disk (0-based).
     * @return array The Telegram inline keyboard payload: `['inline_keyboard' => [...]]`.
     */
    private function tgCategoryKeyboard(int $currentDiskIdx): array
    {
        $buttons = [];
        foreach ($this->config['categories'] as $key => $label) {
            $buttons[] = [['text' => $label, 'callback_data' => "dl:$key"]];
        }
        $diskRow = [];
        foreach ($this->config['disks'] as $idx => $path) {
            $freeInfo = "";
            if (is_dir($path)) {
                $freeSpace = @disk_free_space($path);
                if ($freeSpace !== false) {
                    $freeGb = round($freeSpace / 1024 / 1024 / 1024, 1);
                    $freeInfo = " [{$freeGb}GB]";
                }
            }
            $label = (($idx === $currentDiskIdx) ? "✅ Disk " . ($idx + 1) : "💾 D" . ($idx + 1)) . $freeInfo;
            $diskRow[] = ['text' => $label, 'callback_data' => "set_disk:$idx"];
        }
        $buttons[] = $diskRow;
        return ['inline_keyboard' => $buttons];
    }

    /**
     * Builds an inline Telegram keyboard for yt-dlp format selection.
     *
     * Returns a keyboard with two buttons: one for downloading a video and one for downloading just the audio.
     * Callbacks use `yt_fmt:video` and `yt_fmt:audio`.
     *
     * @return array The Telegram inline keyboard payload.
     */
    private function tgYtdlpFormatKeyboard(): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => '🎬 Video', 'callback_data' => 'yt_fmt:video'],
                    ['text' => '🎵 Audio', 'callback_data' => 'yt_fmt:audio']
                ]
            ]
        ];
    }

    /**
     * Attempt to log in to the configured qBittorrent server and store the session SID cookie.
     *
     * On success the extracted `SID` cookie is saved to `$this->qbCookie` for subsequent API requests.
     *
     * @return bool `true` if login succeeded and the SID cookie was stored, `false` otherwise.
     */

    private function qbLogin(): bool
    {
        if (time() < $this->qbLoginCooldownUntil) {
            return false;
        }
        $this->logger->info("Attempting qBittorrent login at " . $this->config['qb_url']);
        $ch = curl_init($this->config['qb_url'] . '/api/v2/auth/login');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['username' => $this->config['qb_user'], 'password' => $this->config['qb_pass']]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_TIMEOUT => 10
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);

        if ($resp === false) {
            $this->logger->error("qbLogin curl failed: $err");
            curl_close($ch);
            return false;
        }

        $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $header = substr((string) $resp, 0, $headerSize);
        curl_close($ch);

        // Extract session cookie first — qBittorrent may use SID= or QBT_SID_<port>= depending on version/config
        if (preg_match('/set-cookie:\s*((QBT_SID[^=]*|SID)=[^;\s]+)/i', $header, $matches)) {
            $this->qbCookie = $matches[1];
            $this->qbLoginCooldownUntil = 0;
            $this->logger->info("qBittorrent login successful. Cookie set.");
            return true;
        }

        // HTTP 204 with no session cookie means authentication is disabled (bypass mode)
        if ($code === 204) {
            $this->qbCookie = 'noauth';
            $this->qbLoginCooldownUntil = 0;
            $this->logger->info("qBittorrent returned 204 with no session cookie — authentication bypass mode. Proceeding without cookie.");
            return true;
        }

        $body = substr((string) $resp, $headerSize);
        if (str_contains($body, 'Fails.')) {
            $this->qbLoginCooldownUntil = time() + 60;
            $this->logger->error("qBittorrent login failed: Wrong username or password. Backing off for 60s.");
        } elseif (str_contains($body, 'Banned.') || $code === 403) {
            $this->qbLoginCooldownUntil = time() + 300;
            $this->logger->error("qBittorrent login failed: IP banned or forbidden (HTTP $code). Backing off for 300s.");
        } else {
            $this->qbLoginCooldownUntil = time() + 60;
            $this->logger->error("qBittorrent login failed. HTTP Code: $code. Response: " . $body);
        }
        return false;
    }

    /**
     * Send an authenticated request to the qBittorrent WebAPI and return its response.
     *
     * Ensures a valid qBittorrent session cookie (attempting login if missing), retries once on HTTP 403 by re-establishing the session, and treats HTTP 200, 201, and 204 responses as successful.
     *
     * @param string $endpoint API endpoint path appended to the configured qBittorrent base URL.
     * @param array $params Query parameters for GET or body parameters for POST.
     * @param bool $isPost If true, use POST; otherwise use GET.
     * @param bool $isFile When true and using POST, send $params as multipart/form-data (for file uploads); otherwise encode as application/x-www-form-urlencoded.
     * @param bool $hasRetried Internal flag to prevent repeated re-login attempts when a 403 has already been retried.
     * @return mixed Decoded JSON as an associative array when JSON decodes to a truthy value, the raw response string when HTTP 200/201/204 but JSON decode is falsy, or `null` on HTTP errors, cURL failures, or non-200/201/204 responses.
     */
    private function qbRequest(string $endpoint, array $params = [], bool $isPost = false, bool $isFile = false, bool $hasRetried = false)
    {
        if (!$this->qbCookie && !$this->qbLogin()) {
            $this->logger->error("qbRequest failed: No login cookie.");
            return null;
        }
        $url = $this->config['qb_url'] . $endpoint;
        $this->logger->info("qbRequest: $endpoint " . ($isPost ? "POST" : "GET") . " keys: " . implode(',', array_keys($params)));

        $ch = curl_init($url . (!$isPost ? '?' . http_build_query($params) : ''));
        $curlOpts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
        ];
        // Only send session cookie when a real SID is present (not in no-auth mode)
        if ($this->qbCookie !== 'noauth') {
            $curlOpts[CURLOPT_COOKIE] = $this->qbCookie;
        }
        curl_setopt_array($ch, $curlOpts);
        if ($isPost) {
            curl_setopt($ch, CURLOPT_POST, true);
            if ($isFile) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $params);
            } else {
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
            }
        }
        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($code === 403) {
            if (!$hasRetried) {
                $this->logger->info("qbRequest got 403, re-logging in...");
                $this->qbCookie = null;
                return $this->qbRequest($endpoint, $params, $isPost, $isFile, true);
            }
            $this->logger->error("qbRequest got 403 again after re-login. Aborting.");
            return null;
        }

        if ($res === false) {
            $this->logger->error("qbRequest curl failed: $err");
            return null;
        }

        $this->logger->info("qbRequest $endpoint returned code $code");
        // qBittorrent 4.x: POST actions return 200; qBittorrent 5.2+: POST actions with no body return 204.
        if (in_array($code, [200, 201, 204])) {
            $decoded = json_decode((string) $res, true);
            return json_last_error() === JSON_ERROR_NONE ? $decoded : $res;
        }
        return null;
    }

    /**
     * Route and handle a single Telegram update: commands, magnets, media, or callbacks.
     *
     * Processes the provided Telegram update by:
     * - Delegating callback queries to `handleCallback()`.
     * - Ignoring non-message updates or messages from unauthorized users.
     * - Registering new chats into the known chat list and persisting state.
     * - Handling the `/status` command by clearing the trigger and sending a status summary.
     * - Detecting magnet links and yt-dlp URLs to create pending download sessions.
     * - Forwarding other messages (documents, videos, photos) to `processMedia()`.
     *
     * @param array $u Telegram update object from `getUpdates`.
     */

    public function handleUpdate(array $u): void
    {
        if (isset($u['callback_query'])) {
            $this->handleCallback($u['callback_query']);
            return;
        }
        $m = $u['message'] ?? null;
        if (!$m)
            return;
        $chatId = $m['chat']['id'];
        if (!in_array($m['from']['id'], $this->config['allowed_user_ids']))
            return;
        if (!in_array($chatId, $this->knownChatIds)) {
            $this->knownChatIds[] = $chatId;
            $this->saveState();
        }

        $text = $m['text'] ?? '';
        if ($text === '/status') {
            $this->logger->info("Status command received from chat $chatId");
            $this->tgApiRequest('deleteMessage', ['chat_id' => $chatId, 'message_id' => $m['message_id']]);
            $this->sendTorrentStatusToChat($chatId, true);
            return;
        }

        if (stripos($text, 'magnet:?') === 0) {
            $this->pendingDownloads[$chatId] = ['type' => 'magnet', 'magnet' => $text, 'disk_idx' => $this->config['default_disk_idx'], 'user_id' => $m['from']['id'], 'expires' => time() + 600];
            $this->tgSendMessage($chatId, "🔗 Magnet detected. Choose destination:", 'Markdown', $this->tgCategoryKeyboard($this->config['default_disk_idx']));
            return;
        }

        if ($this->config['ytdlp_enabled'] ?? false) {
            $ytdlpUrl = $this->extractMessageUrl($m);
            if ($ytdlpUrl !== null) {
                $this->pendingDownloads[$chatId] = ['type' => 'ytdlp', 'url' => $ytdlpUrl, 'disk_idx' => $this->config['default_disk_idx'], 'user_id' => $m['from']['id'], 'expires' => time() + 600];
                $this->tgSendMessage($chatId, "🎬 URL detected. Choose format:", 'Markdown', $this->tgYtdlpFormatKeyboard());
                return;
            }
        }

        $this->processMedia($m, $chatId);
    }

    /**
     * Processes an incoming Telegram media message and initiates a pending download session.
     *
     * Extracts a file identifier and metadata from a `document`, `video`, or `photo` entry in the provided Telegram
     * message payload. If the file exceeds 20 MB, sends a Telegram warning and aborts. Otherwise registers a
     * pending download entry for the chat containing `type`, `file_id`, `name`, selected `disk_idx`, `user_id`, and
     * an expiration timestamp, then sends a destination selection message with the category/disk keyboard.
     *
     * @param array $m The Telegram message payload containing `document`, `video`, or `photo` fields and a `from.id`.
     * @param int $chatId The Telegram chat identifier where responses and destination selection should be sent.
     */
    private function processMedia(array $m, int $chatId): void
    {
        $fileId = null;
        $name = 'file';
        $type = '';
        $size = 0;
        if (isset($m['document'])) {
            $fileId = $m['document']['file_id'];
            $name = $m['document']['file_name'] ?? 'file';
            $type = 'file';
            $size = $m['document']['file_size'];
        } elseif (isset($m['video'])) {
            $fileId = $m['video']['file_id'];
            $name = $m['video']['file_name'] ?? 'video.mp4';
            $type = 'video';
            $size = $m['video']['file_size'];
        } elseif (isset($m['photo'])) {
            $p = end($m['photo']);
            $fileId = $p['file_id'];
            $name = "photo_" . time() . ".jpg";
            $type = 'photo';
            $size = $p['file_size'];
        }

        if ($fileId) {
            if ($size > 20 * 1024 * 1024) {
                $this->tgSendMessage($chatId, "⚠️ *File too large* (" . round($size / 1024 / 1024, 1) . "MB).\nBot API limit is *20MB*.", 'Markdown');
                return;
            }
            $this->pendingDownloads[$chatId] = ['type' => $type, 'file_id' => $fileId, 'name' => $name, 'disk_idx' => $this->config['default_disk_idx'], 'user_id' => $m['from']['id'], 'expires' => time() + 600];
            $safeName = $this->escapeMarkdown($name);
            $this->tgSendMessage($chatId, "📥 Received: `{$safeName}`\nChoose destination:", 'Markdown', $this->tgCategoryKeyboard($this->config['default_disk_idx']));
        }
    }

    /**
     * Authorize and handle an incoming Telegram callback query, then dispatch the selected action.
     *
     * Processes callback data for:
     * - Disk selection (`set_disk:{idx}`): Updates the pending download's target disk and refreshes the destination keyboard.
     * - Category confirmation (`dl:{category}`): Finalizes the download to the constructed path.
     * - TorrServer download (`ts_dl:{hash}`): Initiates a magnet download from TorrServer.
     * - TorrServer ignore (`ts_ignore:{hash}`): Marks a hash as seen to prevent future polling notifications.
     * 
     * Authorization logic:
     * - Users must either be in `allowed_user_ids` or be the owner of the `pendingDownloads` session for that chat.
     * - Session freshness is verified for TorrServer callbacks to prevent duplicate processing.
     *
     * @param array $cb The callback query object from Telegram.
     */
    private function handleCallback(array $cb): void
    {
        $chatId = $cb['message']['chat']['id'];
        $data = $cb['data'];
        $this->logger->info("Received callback data: $data from chat: $chatId");

        $callerId = $cb['from']['id'];
        $isPendingOwner = isset($this->pendingDownloads[$chatId]) && ($this->pendingDownloads[$chatId]['user_id'] ?? null) === $callerId;
        $isWhitelisted = in_array($callerId, $this->config['allowed_user_ids'] ?? []);

        if (!$isWhitelisted && !$isPendingOwner) {
            $this->logger->warning("Unauthorized callback ($data) attempt from user $callerId in chat $chatId.");
            $this->tgApiRequest('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => "Not authorized.", 'show_alert' => true]);
            return;
        }

        // Verify authorization for dl / set_disk / yt_fmt
        if (str_starts_with($data, 'set_disk:') || str_starts_with($data, 'dl:') || str_starts_with($data, 'yt_fmt:')) {
            if (!isset($this->pendingDownloads[$chatId])) {
                $this->logger->warning("Callback ($data) rejected: no pending download for chat $chatId.");
                $this->tgApiRequest('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => "No pending download or session expired.", 'show_alert' => true]);
                return;
            }
            if (($this->pendingDownloads[$chatId]['user_id'] ?? $callerId) !== $callerId) {
                $this->logger->warning("Callback ($data) rejected: user $callerId attempted to interact with a download owned by another user in chat $chatId.");
                $this->tgApiRequest('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => "Not authorized. This isn't your download.", 'show_alert' => true]);
                return;
            }

            // Verify disk_idx validity
            if (str_starts_with($data, 'set_disk:')) {
                $idx = substr($data, 9);
                if (!is_numeric($idx) || !isset($this->config['disks'][(int) $idx])) {
                    $this->logger->warning("Callback ($data) rejected: invalid disk_idx '$idx'.");
                    $this->tgApiRequest('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => "Invalid disk selected.", 'show_alert' => true]);
                    return;
                }
            } elseif (str_starts_with($data, 'dl:')) {
                $idx = $this->pendingDownloads[$chatId]['disk_idx'] ?? 0;
                if (!is_numeric($idx) || !isset($this->config['disks'][(int) $idx])) {
                    $this->logger->warning("Callback ($data) rejected: invalid disk_idx '$idx' configured.");
                    $this->tgApiRequest('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => "Invalid disk configured for download.", 'show_alert' => true]);
                    return;
                }
            }
        }

        // Validate ts_dl and ts_ignore freshness
        if (str_starts_with($data, 'ts_dl:') || str_starts_with($data, 'ts_ignore:')) {
            $hash = str_starts_with($data, 'ts_dl:') ? substr($data, 6) : substr($data, 10);
            if (!isset($this->torrServerMsgIds[$hash])) {
                if (in_array($hash, $this->notifiedTorrHashes)) {
                    $this->logger->warning("Callback ($data) rejected for user $callerId: TorrServer item already processed.");
                    $this->tgApiRequest('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => "This TorrServer item was already processed.", 'show_alert' => true]);
                } else {
                    $this->logger->warning("Callback ($data) rejected for user $callerId: Unrecognized TorrServer item.");
                    $this->tgApiRequest('answerCallbackQuery', ['callback_query_id' => $cb['id'], 'text' => "Unrecognized TorrServer item or session expired.", 'show_alert' => true]);
                }
                return;
            }
        }

        $this->tgApiRequest('answerCallbackQuery', ['callback_query_id' => $cb['id']]);

        if (str_starts_with($data, 'set_disk:')) {
            $idx = (int) substr($data, 9);
            $this->pendingDownloads[$chatId]['disk_idx'] = $idx;

            // If the original message is a photo, we can only edit its caption and markup using editMessageCaption
            if (isset($cb['message']['photo'])) {
                $this->tgApiRequest('editMessageCaption', [
                    'chat_id' => $chatId,
                    'message_id' => $cb['message']['message_id'],
                    'caption' => "💿 Disk: " . $this->config['disks'][$idx] . "\nChoose category:",
                    'reply_markup' => json_encode($this->tgCategoryKeyboard($idx))
                ]);
            } else {
                $this->tgApiRequest('editMessageText', [
                    'chat_id' => $chatId,
                    'message_id' => $cb['message']['message_id'],
                    'text' => "💿 Disk: " . $this->config['disks'][$idx] . "\nChoose category:",
                    'reply_markup' => json_encode($this->tgCategoryKeyboard($idx))
                ]);
            }
            $this->logger->info("set_disk updated message.");
        } elseif (str_starts_with($data, 'yt_fmt:')) {
            $format = substr($data, 7);
            if ($format !== 'video' && $format !== 'audio') {
                $this->logger->error("handleCallback aborted: unknown yt_fmt format $format");
                return;
            }
            $this->pendingDownloads[$chatId]['ytdlp_format'] = $format;
            $idx = $this->pendingDownloads[$chatId]['disk_idx'] ?? $this->config['default_disk_idx'];

            $fmtLabel = $format === 'audio' ? '🎵 Audio' : '🎬 Video';
            $this->tgApiRequest('editMessageText', [
                'chat_id' => $chatId,
                'message_id' => $cb['message']['message_id'],
                'text' => "Format: {$fmtLabel}\nChoose destination:",
                'reply_markup' => json_encode($this->tgCategoryKeyboard($idx))
            ]);
            $this->logger->info("yt_fmt selected ($format), updated message.");
        } elseif (str_starts_with($data, 'dl:')) {
            $sub = substr($data, 3);
            if (!isset($this->config['categories'][$sub])) {
                $this->logger->error("handleCallback aborted: unknown callback category $sub");
                return;
            }
            $diskPath = rtrim($this->config['disks'][$this->pendingDownloads[$chatId]['disk_idx'] ?? 0], '/');
            $path = $diskPath . '/' . $sub;
            $this->tgApiRequest('deleteMessage', ['chat_id' => $chatId, 'message_id' => $cb['message']['message_id']]);
            $this->finalizeDownload($chatId, $path);
        } elseif (str_starts_with($data, 'ts_dl:')) {
            $hash = substr($data, 6);
            $this->logger->info("ts_dl requested for hash: $hash");
            $success = $this->handleTorrServerDownload($chatId, $hash, $cb['message'], $cb['message']['message_id'], $cb['from']['id']);
            if ($success) {
                $this->deleteOtherTorrServerMessages($hash, $chatId);
                unset($this->torrServerMsgIds[$hash]);
                $this->saveState();
            }
        } elseif (str_starts_with($data, 'ts_ignore:')) {
            $hash = substr($data, 10);
            if (!in_array($hash, $this->notifiedTorrHashes)) {
                $this->notifiedTorrHashes[] = $hash;
                $this->saveState();
            }
            $this->tgApiRequest('deleteMessage', ['chat_id' => $chatId, 'message_id' => $cb['message']['message_id']]);
            $this->deleteOtherTorrServerMessages($hash, $chatId);
            unset($this->torrServerMsgIds[$hash]);
            $this->saveState();
        }
    }

    /**
     * Create a pending magnet download for a TorrServer torrent and prompt the chat to choose a destination.
     *
     * If the torrent is found, stores a `magnet`-type pending download for the chat (including owner and expiry)
     * and edits the triggering Telegram message to present the category/disk keyboard; otherwise sends an error message.
     *
     * @param int   $chatId    Telegram chat identifier where the action is anchored.
     * @param string $hash     TorrServer torrent hash to locate.
     * @param array $message   The original Telegram message object that triggered the action (used to determine whether to edit caption or text).
     * @param int   $messageId Telegram message id to edit with the destination prompt.
     * @param int   $userId    Telegram user id of the requester; stored as the pending download owner.
     */
    private function handleTorrServerDownload(int $chatId, string $hash, array $message, int $messageId, int $userId): bool
    {
        $this->logger->info("handleTorrServerDownload started for $hash");
        $res = $this->torrServerRequest('/torrents', ['action' => 'list']);
        if (!is_array($res)) {
            $this->logger->error("Could not reach TorrServer during handleTorrServerDownload");
            $this->tgSendMessage($chatId, "❌ Could not reach TorrServer.");
            return false;
        }

        $target = null;
        foreach ($res as $t) {
            if ($t['hash'] === $hash) {
                $target = $t;
                break;
            }
        }

        if (!$target) {
            $this->logger->error("Torrent $hash not found in TorrServer list");
            $this->tgSendMessage($chatId, "❌ Torrent not found in TorrServer.");
            return false;
        }

        $magnet = "";
        if (!empty($target['magnet'])) {
            $magnet = $target['magnet'];
        } else {
            $sanitizedHash = preg_replace('/[^a-fA-F0-9]/', '', $target['hash']);
            if (strlen($sanitizedHash) !== 40 && strlen($sanitizedHash) !== 32) {
                $this->logger->error("Invalid torrent hash: {$target['hash']}");
                $this->tgSendMessage($chatId, "❌ Invalid torrent hash format.");
                return false;
            }
            $title = urlencode($target['title'] ?? 'Unknown');
            $magnet = "magnet:?xt=urn:btih:{$sanitizedHash}&dn={$title}";
        }
        $this->logger->info("Generated/Found magnet: $magnet");

        $this->pendingDownloads[$chatId] = [
            'type' => 'magnet',
            'magnet' => $magnet,
            'disk_idx' => $this->config['default_disk_idx'],
            'source' => 'torrserver',
            'user_id' => $userId,
            'expires' => time() + 600
        ];

        $safeTitle = $this->escapeMarkdown($target['title'] ?? 'Unknown');

        // If the original message was a photo, we must use editMessageCaption.
        // Or we can delete the photo message and send a text one.
        if (isset($message['photo'])) {
            $this->tgApiRequest('editMessageCaption', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'caption' => "📥 From TorrServer: `{$safeTitle}`\nChoose destination:",
                'parse_mode' => 'Markdown',
                'reply_markup' => json_encode($this->tgCategoryKeyboard($this->config['default_disk_idx']))
            ]);
        } else {
            $this->tgApiRequest('editMessageText', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => "📥 From TorrServer: `{$safeTitle}`\nChoose destination:",
                'parse_mode' => 'Markdown',
                'reply_markup' => json_encode($this->tgCategoryKeyboard($this->config['default_disk_idx']))
            ]);
        }
        $this->logger->info("Edited message to show destination keyboard.");

        if (!in_array($hash, $this->notifiedTorrHashes)) {
            $this->notifiedTorrHashes[] = $hash;
            $this->saveState();
        }
        return true;
    }

    /**
     * Finalizes a pending download request for a chat by performing the selected action and notifying the user.
     *
     * Depending on the session type, this method will:
     * - `magnet`: Add the magnet URL to qBittorrent and optionally enforce speed limits for TorrServer sources.
     * - `ytdlp`: Start or queue a background yt-dlp job.
     * - `file`/`video`/`photo`: Download the media from Telegram servers and either add it as a torrent or move it to destination.
     * 
     * On success, a notification is sent to the chat and scheduled for automatic deletion if cleanup is enabled.
     *
     * @param int $chatId Telegram chat identifier that owns the pending download.
     * @param string $dir Target filesystem directory for the download.
     */
    private function finalizeDownload(int $chatId, string $dir): void
    {
        $p = $this->pendingDownloads[$chatId] ?? null;
        if (!$p)
            return;
        unset($this->pendingDownloads[$chatId]);

        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->logger->error("Failed to create destination directory: $dir");
            $this->tgSendMessage($chatId, "❌ Failed to create destination directory. Check permissions.");
            return;
        }

        $msgText = "";
        $success = false;
        if ($p['type'] === 'magnet') {
            $payload = ['urls' => $p['magnet'], 'savepath' => $dir];

            // Figure out speed limit
            $limitBytesPerSec = 0;
            $limitMbit = 0;
            if (($p['source'] ?? '') === 'torrserver') {
                $limitMbit = (int) ($this->config['torrserver_dl_limit_mbit'] ?? 100);
                if ($limitMbit > 0) {
                    $limitBytesPerSec = (int) ($limitMbit * 1024 * 1024 / 8);
                }
            }

            $res = $this->qbRequest('/api/v2/torrents/add', $payload, true);
            $this->logger->info("qbRequest torrents/add returned: " . json_encode($res));
            if ($res !== null) {
                $limitInfo = "";

                // qBittorrent often ignores dlLimit when adding magnets. Enforce it directly (async):
                if ($limitBytesPerSec > 0 && preg_match('/urn:btih:([a-zA-Z0-9]+)/i', $p['magnet'], $m)) {
                    $hash = strtolower($m[1]);
                    $this->pendingLimits[$hash] = [
                        'limit' => $limitBytesPerSec,
                        'mbit' => $limitMbit,
                        'attempts' => 0,
                        'next_attempt' => 0
                    ];
                    $limitInfo = "\nSpeed Limit: {$limitMbit} Mbit/s (Pending)";
                    $this->saveState();
                }

                $msgText = "✅ Magnet added to qBit.\nDir: `{$dir}`$limitInfo";
                $success = true;
            } else {
                $msgText = "❌ Failed to add magnet to qBit. Check bot.log for details.";
            }
        } elseif ($p['type'] === 'ytdlp') {
            $formatType = $p['ytdlp_format'] ?? 'video';
            $result = $this->startYtdlpDownload($p['url'], $dir, $chatId, $formatType);
            if ($result === 'queued') {
                $msgText = "⏳ yt-dlp download queued.\nURL: `" . $p['url'] . "`\nDir: `{$dir}`";
                $success = true;
            } elseif ($result === true) {
                $msgText = "⬇️ yt-dlp download started.\nURL: `" . $p['url'] . "`\nDir: `{$dir}`";
                $success = true;
            } else {
                $msgText = "❌ Failed to start yt-dlp download. Check bot.log for details.";
            }
        } else {
            $fileInfo = $this->tgApiRequest('getFile', ['file_id' => $p['file_id']]);
            if (!$fileInfo) {
                $this->tgSendMessage($chatId, "❌ Could not get file from Telegram (Check 20MB limit).");
                return;
            }

            $this->tgSendMessage($chatId, "📥 Downloading file...", 'Markdown');

            $tempDir = $this->config['temp_dir'] ?? sys_get_temp_dir();
            if (!is_dir($tempDir)) {
                @mkdir($tempDir, 0775, true);
            }
            $tempDirReal = realpath($tempDir);
            $destName = preg_replace('/[^a-zA-Z0-9\._\- ]/', '_', basename((string) ($p['name'] ?? 'file')));
            if ($destName === '' || $destName === '.' || $destName === '..') {
                $destName = 'file_' . time();
            }
            $stagingName = 'qbot_' . bin2hex(random_bytes(8));
            if ($tempDirReal === false) {
                $this->logger->error("Temp directory is not accessible: $tempDir");
                $this->tgSendMessage($chatId, "❌ Failed to prepare temp directory.");
                return;
            }
            $local = $tempDirReal . DIRECTORY_SEPARATOR . $stagingName;
            if (!str_starts_with($local, $tempDirReal . DIRECTORY_SEPARATOR)) {
                $this->logger->error("Invalid local file path rejected: $local");
                $this->tgSendMessage($chatId, "❌ Invalid file name.");
                return;
            }
            $fp = fopen($local, 'w+');
            if ($fp === false) {
                $this->logger->error("Failed to open file for writing: $local");
                $this->tgSendMessage($chatId, "❌ Failed to create local file.");
                return;
            }
            $ch = curl_init($this->apiBase['file'] . $fileInfo['file_path']);
            curl_setopt($ch, CURLOPT_FILE, $fp);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_FAILONERROR, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 60);

            $curlResult = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErrno = curl_errno($ch);
            $curlError = curl_error($ch);

            curl_close($ch);
            fclose($fp);

            if ($curlResult === false || $curlErrno !== 0 || $httpCode !== 200) {
                @unlink($local); // Clean up partially downloaded file
                $this->logger->error("Failed to download file from Telegram. HTTP Code: {$httpCode}, cURL Error [{$curlErrno}]: {$curlError}");
                $this->tgSendMessage($chatId, "❌ Failed to download file from Telegram.");
                return;
            }

            if ($p['type'] === 'file') {
                $res = $this->qbRequest('/api/v2/torrents/add', ['torrents' => new CURLFile($local), 'savepath' => $dir], true, true);
                if ($res !== null) {
                    $msgText = "✅ Torrent added.\nDir: `{$dir}`";
                    $success = true;
                } else {
                    $msgText = "❌ Failed to add torrent to qBit.";
                }
                @unlink($local);
            } else {
                $dest = $dir . '/' . $destName;
                if (@rename($local, $dest) || (@copy($local, $dest) && @unlink($local))) {
                    $msgText = "✅ Media saved to `{$dir}`";
                    $success = true;
                } else {
                    @unlink($local);
                    $msgText = "❌ Failed to move media file.";
                }
            }
        }

        $res = $this->tgSendMessage($chatId, $msgText, 'Markdown');
        if ($success && $res && isset($res['message_id'])) {
            $this->pendingDeletions[] = ['chat_id' => $chatId, 'message_id' => $res['message_id'], 'expires' => time() + $this->config['notification_cleanup_time']];
        }
    }

    /**
     * Determines whether a given text is an allowed yt-dlp URL based on configured domains.
     *
     * Trims the input, requires an http(s) URL with a valid host, and checks the host against
     * the configured `ytdlp_domains` (defaults to `youtube.com` and `youtu.be`), allowing exact
     * matches or subdomains.
     *
     * @return bool `true` if the text is an allowed yt-dlp URL, `false` otherwise.
     */
    private function isYtdlpUrl(string $text): bool
    {
        $text = trim($text);
        if (empty($text)) {
            return false;
        }
        // Must look like a URL
        if (!preg_match('#^https?://#i', $text)) {
            return false;
        }
        $host = parse_url($text, PHP_URL_HOST);
        if (!$host) {
            return false;
        }
        $host = strtolower($host);
        $domains = $this->config['ytdlp_domains'] ?? ['youtube.com', 'youtu.be'];
        foreach ($domains as $domain) {
            $domain = strtolower($domain);
            // Exact match or subdomain match (e.g. www.youtube.com matches youtube.com)
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Extracts the first allowlisted yt-dlp URL found anywhere in the given text.
     *
     * Unlike `isYtdlpUrl()`, this method does not require the whole string to be a URL, so it
     * handles links shared with a title or other surrounding text (e.g. mobile share actions).
     * Trailing punctuation is stripped before validation.
     *
     * @param string $text Arbitrary message text or caption.
     * @return string|null The clean allowlisted URL, or `null` when none is found.
     */
    private function extractYtdlpUrl(string $text): ?string
    {
        if (!preg_match_all('#https?://[^\s<>"\']+#i', $text, $matches)) {
            return null;
        }
        foreach ($matches[0] as $candidate) {
            $candidate = rtrim($candidate, ".,;:!?)]}'\"");
            if ($this->isYtdlpUrl($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Extracts an allowlisted yt-dlp URL from a Telegram message payload.
     *
     * Checks the message text, its caption, and hidden `text_link` entities. This supports
     * messages where the URL is embedded in surrounding text, attached to a title, or placed
     * in the caption of a media message.
     *
     * @param array $m The Telegram message payload.
     * @return string|null The clean allowlisted URL, or `null` when none is found.
     */
    private function extractMessageUrl(array $m): ?string
    {
        foreach (['text', 'caption'] as $field) {
            if (isset($m[$field]) && is_string($m[$field])) {
                $url = $this->extractYtdlpUrl($m[$field]);
                if ($url !== null) {
                    return $url;
                }
            }
        }
        foreach (['entities', 'caption_entities'] as $field) {
            if (!isset($m[$field]) || !is_array($m[$field])) {
                continue;
            }
            foreach ($m[$field] as $entity) {
                if (is_array($entity) && ($entity['type'] ?? '') === 'text_link' && isset($entity['url']) && is_string($entity['url'])) {
                    $url = $this->extractYtdlpUrl($entity['url']);
                    if ($url !== null) {
                        return $url;
                    }
                }
            }
        }
        return null;
    }

    /**
     * Start a background yt-dlp job to download the given URL into the specified directory and track the job for later completion.
     *
     * If concurrency limits are reached the job is enqueued; otherwise the yt-dlp process is started, its metadata is recorded in bot state and persisted so completion can be monitored and notifications delivered to the originating chat.
     *
     * @param string $url The yt-dlp-allowed URL to download.
     * @param string $dir Destination directory where yt-dlp will write files.
     * @param int $chatId Telegram chat ID to attribute the job to for notifications.
     * @return bool|string `true` if the yt-dlp process was started, `'queued'` if the job was enqueued due to concurrency limits, `false` on failure.
     */
    private function startYtdlpDownload(string $url, string $dir, int $chatId, string $formatType = 'video'): bool|string
    {
        $max = $this->config['ytdlp_max_concurrent'] ?? 0;
        if ($max > 0 && count($this->ytdlpProcesses) >= $max) {
            $this->logger->info("Concurrency limit reached ($max). Queuing yt-dlp job: $url");
            $this->ytdlpQueue[] = [
                'chat_id' => $chatId,
                'url' => $url,
                'dir' => $dir,
                'format' => $formatType,
                'queued' => time()
            ];
            $this->saveState(); // Persist queue
            return 'queued';
        }

        $binary = $this->config['ytdlp_binary'] ?? 'yt-dlp';
        if (strpos($binary, DIRECTORY_SEPARATOR) !== false && (!is_file($binary) || !is_executable($binary))) {
            $this->logger->error("yt-dlp binary not found or not executable: $binary");
            return false;
        }

        // Defense-in-depth: re-validate URL
        if (!$this->isYtdlpUrl($url)) {
            $this->logger->error("startYtdlpDownload called with non-allowed URL: $url");
            return false;
        }

        $format = $this->config['ytdlp_format'] ?? 'bestvideo[height<=1080]+bestaudio/best[height<=1080]';
        $extraArgs = $this->config['ytdlp_extra_args'] ?? [];

        $cmd = [
            $binary,
            '-o',
            $dir . '/%(title)s.%(ext)s',
            '--no-playlist',
            '--newline'
        ];

        if ($formatType === 'audio') {
            $cmd[] = '-f';
            $cmd[] = 'bestaudio';
            $cmd[] = '--extract-audio';
            $cmd[] = '--audio-format';
            $cmd[] = 'mp3';
        } else {
            $cmd[] = '-f';
            $cmd[] = $format;
        }

        foreach ($extraArgs as $arg) {
            if (is_scalar($arg)) {
                $cmd[] = (string) $arg;
            } else {
                $this->logger->warning("Invalid ytdlp_extra_args entry skipped.");
            }
        }
        $cmd[] = $url;

        // Log file for this download
        $logDir = dirname($this->config['log_file'] ?? __DIR__ . '/data/bot.log');
        $logFile = $logDir . '/ytdlp_' . time() . '_' . mt_rand(1000, 9999) . '.log';

        $jobId = basename($logFile, '.log');
        $this->logger->info("Starting yt-dlp job: $jobId");

        $descriptors = [
            1 => ['file', $logFile, 'a'],
            2 => ['file', $logFile, 'a']
        ];

        $env = $_ENV;
        if (empty($env['PATH'])) {
            $env['PATH'] = getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';
        }

        $nodeCheck = shell_exec('PATH=' . escapeshellarg($env['PATH']) . ' node -v 2>&1');
        $this->logger->info("Node check output: " . trim((string) $nodeCheck));
        $this->logger->info("PATH is: " . $env['PATH']);

        $proc = proc_open($cmd, $descriptors, $pipes, null, $env, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            $this->logger->error("Failed to start yt-dlp process via proc_open.");
            return false;
        }

        $status = proc_get_status($proc);
        $pid = (int) $status['pid'];

        $this->logger->info("yt-dlp started with PID $pid, log: $logFile");

        $exe = (string) @readlink("/proc/{$pid}/exe");
        $statData = @file_get_contents("/proc/{$pid}/stat");
        $starttime = '';
        if ($statData) {
            $statParts = explode(' ', $statData);
            if (isset($statParts[21])) {
                $starttime = $statParts[21];
            }
        }

        // Track for completion polling
        $this->ytdlpProcesses[] = [
            'pid' => $pid,
            'chat_id' => $chatId,
            'url' => $url,
            'dir' => $dir,
            'log_file' => $logFile,
            'started' => time(),
            'exe' => $exe,
            'starttime' => $starttime,
            'proc' => $proc
        ];

        $this->saveState(); // Persist immediately

        return true;
    }

    /**
     * Monitors tracked yt-dlp background jobs, finalizes completed jobs, and removes finished entries from tracking.
     *
     * For each tracked process that is no longer running, sends a Telegram message to the originating chat indicating
     * success or failure (including the last `ERROR:` line when present), logs the outcome, deletes the job's log file,
     * removes the job from internal tracking, triggers a Jellyfin library refresh on successful completion, and schedules
     * the success message for later deletion. If any jobs were pruned, compacts the tracking array and persists state.
     */
    private function checkYtdlpProcesses(): void
    {
        if (empty($this->ytdlpProcesses)) {
            return;
        }
        $initialCount = count($this->ytdlpProcesses);
        foreach ($this->ytdlpProcesses as $k => $proc) {
            // Check if process is still running via /proc/{pid} and verify identity to prevent PID recycle matches
            $isRunning = false;

            if (isset($proc['proc']) && is_resource($proc['proc'])) {
                $status = proc_get_status($proc['proc']);
                if ($status['running']) {
                    $isRunning = true;
                } else {
                    proc_close($proc['proc']);
                    $isRunning = false;
                }
            } elseif (file_exists("/proc/{$proc['pid']}")) {
                $exe = (string) @readlink("/proc/{$proc['pid']}/exe");
                $statData = (string) @file_get_contents("/proc/{$proc['pid']}/stat");
                $starttime = '';
                if ($statData) {
                    $statParts = explode(' ', $statData);
                    if (isset($statParts[21])) {
                        $starttime = $statParts[21];
                    }
                }

                if (empty($proc['exe']) && empty($proc['starttime'])) {
                    $cmdline = (string) @file_get_contents("/proc/{$proc['pid']}/cmdline");
                    if ($cmdline === '' || stripos($cmdline, $proc['url']) !== false || stripos($cmdline, 'yt-dlp') !== false) {
                        $isRunning = true;
                    }
                } else {
                    if ($exe === $proc['exe'] && $starttime === $proc['starttime']) {
                        $isRunning = true;
                    }
                }
            }
            if ($isRunning) {
                continue; // Still running
            }

            $this->logger->info("yt-dlp process PID {$proc['pid']} finished.");

            // Read the last lines of the log to determine success/failure
            $logContent = '';
            if (file_exists($proc['log_file'])) {
                $logContent = (string) file_get_contents($proc['log_file']);
            }

            // yt-dlp prints "ERROR:" on failure. If no ERROR lines and log is non-empty, assume success.
            $hasError = stripos($logContent, 'ERROR:') !== false;
            $isEmpty = trim($logContent) === '';

            if ($hasError || $isEmpty) {
                $errorDetail = '';
                if ($hasError) {
                    // Extract last ERROR line
                    $lines = explode("\n", trim($logContent));
                    foreach (array_reverse($lines) as $line) {
                        if (stripos($line, 'ERROR:') !== false) {
                            $errorDetail = "\n" . trim($line);
                            break;
                        }
                    }
                }
                $safeError = $this->escapeMarkdown($errorDetail);
                $this->tgSendMessage(
                    $proc['chat_id'],
                    "❌ yt-dlp download failed.\nURL: `{$proc['url']}`$safeError",
                    'Markdown'
                );
                $this->logger->error("yt-dlp PID {$proc['pid']} failed. Log: {$proc['log_file']}");
            } else {
                $res = $this->tgSendMessage(
                    $proc['chat_id'],
                    "✅ yt-dlp download finished.\nURL: `{$proc['url']}`\nDir: `{$proc['dir']}`",
                    'Markdown'
                );
                if ($res && isset($res['message_id'])) {
                    $this->pendingDeletions[] = ['chat_id' => $proc['chat_id'], 'message_id' => $res['message_id'], 'expires' => time() + $this->config['notification_cleanup_time']];
                }
                $this->logger->info("yt-dlp PID {$proc['pid']} completed successfully.");
                $this->jellyfinRefreshLibrary();
            }

            // Clean up log file only on success
            if (!$hasError) {
                @unlink($proc['log_file']);
            }
            unset($this->ytdlpProcesses[$k]);
        }
        if (count($this->ytdlpProcesses) !== $initialCount) {
            $this->ytdlpProcesses = array_values($this->ytdlpProcesses);
            $this->saveState(); // Flush pruned jobs dynamically to prevent polling ghosts.
        }

        // Drain queue if concurrency limit allows
        $max = $this->config['ytdlp_max_concurrent'] ?? 0;
        if ($max > 0 && !empty($this->ytdlpQueue)) {
            $queueShifted = false;
            while (!empty($this->ytdlpQueue) && count($this->ytdlpProcesses) < $max) {
                $next = array_shift($this->ytdlpQueue);
                $queueShifted = true;
                $formatType = $next['format'] ?? 'video';
                $res = $this->startYtdlpDownload($next['url'], $next['dir'], $next['chat_id'], $formatType);
                if ($res === true) {
                    $this->tgSendMessage($next['chat_id'], "⬇️ Dequeued and started yt-dlp download.\nURL: `" . $next['url'] . "`\nDir: `{$next['dir']}`", 'Markdown');
                } else {
                    $this->tgSendMessage($next['chat_id'], "❌ Failed to start dequeued yt-dlp download.\nURL: `" . $next['url'] . "`", 'Markdown');
                }
            }
            if ($queueShifted) {
                $this->saveState();
            }
        }
    }

    /**
     * Reads the installed yt-dlp version from the configured binary.
     *
     * @param string $binary Configured yt-dlp binary path or command name.
     * @return string|null Installed version (e.g. "2026.08.19"), or null if it cannot be determined.
     */
    private function getYtdlpInstalledVersion(string $binary): ?string
    {
        $path = getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';
        $cmd = 'PATH=' . escapeshellarg($path) . ' ' . escapeshellarg($binary) . ' --version 2>&1';
        $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return null;
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        $deadline = microtime(true) + 5.0;
        while (true) {
            $chunk = stream_get_contents($pipes[1]);
            if (is_string($chunk) && $chunk !== '') {
                $output .= $chunk;
            }
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) >= $deadline) {
                @proc_terminate($proc, 9);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);
                return null;
            }
            usleep(20000);
        }
        $tail = stream_get_contents($pipes[1]);
        if (is_string($tail) && $tail !== '') {
            $output .= $tail;
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        if (preg_match('/\b(\d{4}\.\d{2}\.\d{2}(?:\.\d+)?)\b/', $output, $m)) {
            return $m[1];
        }
        return null;
    }

    /**
     * Fetches the latest stable yt-dlp release version from the GitHub API.
     *
     * @return string|null Latest stable version (e.g. "2026.11.23"), or null on network/API failure.
     */
    private function getYtdlpLatestVersion(): ?string
    {
        $ch = curl_init('https://api.github.com/repos/yt-dlp/yt-dlp/releases/latest');
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_USERAGENT => 'qbot/' . QBOT_VERSION,
            CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json']
        ]);
        $res = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (!is_string($res) || $httpCode < 200 || $httpCode >= 300) {
            return null;
        }
        try {
            $data = json_decode($res, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->logger->warning('yt-dlp version check: invalid JSON from GitHub API: ' . $e->getMessage());
            return null;
        }
        $tag = is_array($data) ? ($data['tag_name'] ?? null) : null;
        if (is_string($tag) && preg_match('/\b(\d{4}\.\d{2}\.\d{2}(?:\.\d+)?)\b/', $tag, $m)) {
            return $m[1];
        }
        return null;
    }

    /**
     * Checks the installed yt-dlp version and notifies allowed users when it is missing or outdated.
     *
     * The check is skipped entirely when yt-dlp is disabled. If the GitHub API is unavailable,
     * a 90-day age fallback is used. The bot only sends update commands for manual copy/paste;
     * it never executes them.
     */
    private function checkYtdlpVersion(): void
    {
        if (!($this->config['ytdlp_enabled'] ?? false)) {
            return;
        }

        $binary = $this->config['ytdlp_binary'] ?? 'yt-dlp';
        $installed = $this->getYtdlpInstalledVersion($binary);
        $latest = $this->getYtdlpLatestVersion();
        $targetPath = strpos($binary, DIRECTORY_SEPARATOR) !== false ? $binary : '/usr/local/bin/yt-dlp';

        if ($latest === null) {
            $this->logger->warning("yt-dlp version check: could not fetch latest release from GitHub.");
            if ($installed === null) {
                $this->notifyYtdlpUpdate($targetPath, null, null, true);
                return;
            }
            $installedDate = str_replace('.', '-', substr($installed, 0, 10));
            $installedTs = strtotime($installedDate . ' UTC');
            if ($installedTs !== false && (time() - $installedTs) > (90 * 86400)) {
                $this->notifyYtdlpUpdate($targetPath, $installed, null, false);
            }
            return;
        }

        if ($installed === null) {
            $this->logger->warning("yt-dlp version check: binary '$binary' is missing or not executable.");
            $this->notifyYtdlpUpdate($targetPath, null, $latest, true);
            return;
        }

        if (version_compare($installed, $latest, '<')) {
            $this->logger->warning("yt-dlp version check: installed $installed is older than latest $latest.");
            $this->notifyYtdlpUpdate($targetPath, $installed, $latest, false);
        } else {
            $this->logger->info("yt-dlp version check: installed $installed is up to date (latest $latest).");
        }
    }

    /**
     * Sends yt-dlp update instructions to every allowed user.
     *
     * @param string $targetPath Binary path used in the copy/paste commands.
     * @param string|null $installed Installed version, or null when the binary is missing.
     * @param string|null $latest Latest version, or null when it could not be fetched.
     * @param bool $missing True when the binary is missing or not executable.
     */
    private function notifyYtdlpUpdate(string $targetPath, ?string $installed, ?string $latest, bool $missing): void
    {
        if ($missing) {
            $head = "⚠️ yt-dlp is missing or not executable.";
            $versions = "Expected binary: {$targetPath}";
        } else {
            $head = "⚠️ yt-dlp is outdated.";
            $versions = "Installed: " . ($installed ?? 'unknown');
            if ($latest !== null) {
                $versions .= "\nLatest:    {$latest}";
            } else {
                $versions .= "\nInstalled version is older than 90 days.";
            }
        }

        $escapedTarget = escapeshellarg($targetPath);
        $message = $head . "\n\n" . $versions . "\n\n"
            . "Update (copy/paste):\n"
            . "sudo wget -q https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp -O {$escapedTarget}\n"
            . "sudo chmod a+rx {$escapedTarget}\n"
            . "{$escapedTarget} --version\n\n"
            . "Then retry the download from Telegram.";

        $allowedUserIds = is_array($this->config['allowed_user_ids'] ?? null)
            ? $this->config['allowed_user_ids']
            : [];
        foreach ($allowedUserIds as $adminId) {
            $this->tgSendMessage((int) $adminId, $message);
        }
    }

    /**
     * Reattaches persisted yt-dlp jobs and reconciles their outcomes after a restart.
     *
     * Iterates tracked yt-dlp entries restored from state: if a recorded job's process is still running, keeps it under monitoring;
     * if the process is no longer present, determines success or failure from the job log, notifies the originating chat,
     * schedules deletion of success notifications, triggers a Jellyfin library refresh on successful completions, removes the job's log file,
     * and removes the job from persistent tracking. Finally, saves the updated yt-dlp process state.
     */
    private function reattachYtdlpProcesses(): void
    {
        if (empty($this->ytdlpProcesses)) {
            return;
        }

        $this->logger->info("Reattaching " . count($this->ytdlpProcesses) . " restored yt-dlp process(es).");

        $stillActive = [];
        foreach ($this->ytdlpProcesses as $proc) {
            $pid = (int) $proc['pid'];

            // Validate both PID existence and process identity to prevent PID recycle matches
            $isRunning = false;
            if (file_exists("/proc/{$pid}")) {
                $exe = (string) @readlink("/proc/{$pid}/exe");
                $statData = (string) @file_get_contents("/proc/{$pid}/stat");
                $starttime = '';
                if ($statData) {
                    $statParts = explode(' ', $statData);
                    if (isset($statParts[21])) {
                        $starttime = $statParts[21];
                    }
                }

                if (empty($proc['exe']) && empty($proc['starttime'])) {
                    $cmdline = (string) @file_get_contents("/proc/{$pid}/cmdline");
                    if ($cmdline === '' || stripos($cmdline, $proc['url']) !== false || stripos($cmdline, 'yt-dlp') !== false) {
                        $isRunning = true;
                    }
                } else {
                    if ($exe === $proc['exe'] && $starttime === $proc['starttime']) {
                        $isRunning = true;
                    }
                }
            }

            if ($isRunning) {
                // PID still running — keep tracking; checkYtdlpProcesses() handles the rest
                $this->logger->info("yt-dlp PID $pid is still running. Resuming monitoring.");
                $stillActive[] = $proc;
                continue;
            }

            // PID is gone — process finished (or was killed) while bot was down
            $this->logger->info("yt-dlp PID $pid is no longer running. Processing result.");

            $logContent = '';
            if (file_exists($proc['log_file'])) {
                $logContent = (string) file_get_contents($proc['log_file']);
            }

            $hasError = stripos($logContent, 'ERROR:') !== false;
            $isEmpty = trim($logContent) === '';

            if ($hasError || $isEmpty) {
                $errorDetail = '';
                if ($hasError) {
                    $lines = explode("\n", trim($logContent));
                    foreach (array_reverse($lines) as $line) {
                        if (stripos($line, 'ERROR:') !== false) {
                            $errorDetail = "\n" . trim($line);
                            break;
                        }
                    }
                }
                $safeError = $this->escapeMarkdown($errorDetail);
                $this->tgSendMessage(
                    (int) $proc['chat_id'],
                    "❌ yt-dlp download failed (detected after restart).\nURL: `{$proc['url']}`$safeError",
                    'Markdown'
                );
                $this->logger->error("yt-dlp PID $pid failed (post-restart). Log: {$proc['log_file']}");
            } else {
                $res = $this->tgSendMessage(
                    (int) $proc['chat_id'],
                    "✅ yt-dlp download finished (detected after restart).\nURL: `{$proc['url']}`\nDir: `{$proc['dir']}`",
                    'Markdown'
                );
                if ($res && isset($res['message_id'])) {
                    $this->pendingDeletions[] = [
                        'chat_id' => (int) $proc['chat_id'],
                        'message_id' => $res['message_id'],
                        'expires' => time() + $this->config['notification_cleanup_time']
                    ];
                }
                $this->logger->info("yt-dlp PID $pid completed successfully (post-restart).");
                $this->jellyfinRefreshLibrary();
            }

            // Clean up log file only on success
            if (!$hasError) {
                @unlink($proc['log_file']);
            }
        }

        $this->ytdlpProcesses = $stillActive;

        // Persist cleaned-up state immediately
        $this->saveState();
    }

    /**
     * Trigger a Jellyfin library refresh when Jellyfin integration is enabled.
     *
     * Sends a POST request to {jellyfin_url}/Library/Refresh with the header
     * `X-Emby-Token: {jellyfin_api_key}` and logs whether the refresh was triggered successfully.
     *
     * If `jellyfin_enabled` is falsey the method does nothing. If the API key is missing the method
     * logs an error and returns without making a request.
     */
    private function jellyfinRefreshLibrary(): void
    {
        if (!($this->config['jellyfin_enabled'] ?? false)) {
            return;
        }

        $url = rtrim($this->config['jellyfin_url'] ?? '', '/') . '/Library/Refresh';
        $apiKey = $this->config['jellyfin_api_key'] ?? '';

        if (empty($apiKey)) {
            $this->logger->error("Jellyfin API key is not configured.");
            return;
        }

        $this->logger->info("Triggering Jellyfin library refresh: $url");

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['X-Emby-Token: ' . $apiKey],
            CURLOPT_TIMEOUT => 10
        ]);
        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($code === 204 || $code === 200) {
            $this->logger->info("Jellyfin library refresh triggered successfully.");
        } else {
            $this->logger->error("Jellyfin library refresh failed. HTTP $code. Error: $err");
        }
    }

    /**
     * Send a Markdown snapshot of current qBittorrent torrents to a Telegram chat and track the sent message IDs for later cleanup.
     *
     * Deletes any previously stored status messages for the chat, fetches torrents from qBittorrent, applies the configured
     * status filter and display limit, formats each torrent with name, progress, and state, sends the composed Markdown message,
     * and records the returned `message_id` (retaining up to the last 5 IDs) so they can be removed on subsequent updates.
     *
     * @param int $chatId Telegram chat identifier to receive the status summary.
     * @param bool $interactive Reserved; currently unused but preserved for callers that may differentiate interactive updates.
     * @return void
     */
    private function sendTorrentStatusToChat(int $chatId, bool $interactive): void
    {
        // Delete all previous status messages for this chat
        if (isset($this->lastStatusMessageIds[$chatId]) && is_array($this->lastStatusMessageIds[$chatId])) {
            foreach ($this->lastStatusMessageIds[$chatId] as $msgId) {
                $this->tgApiRequest('deleteMessage', ['chat_id' => $chatId, 'message_id' => $msgId]);
            }
            $this->lastStatusMessageIds[$chatId] = []; // Clear array
        }

        $torrents = $this->qbRequest('/api/v2/torrents/info', ['filter' => 'all']);
        $this->logger->info("qBittorrent returned: " . (is_array($torrents) ? count($torrents) . " torrents" : "null"));
        if (!is_array($torrents))
            return;

        // Apply filter based on config
        if ($this->config['status_filter'] === 'downloading') {
            $torrents = array_filter(
                $torrents,
                fn($t) =>
                str_contains($t['state'], 'DL') || $t['state'] === 'downloading'
            );
            $torrents = array_values($torrents); // Reset array keys
        }

        // Apply limit based on config
        $limit = $this->config['status_show_limit'] ?? 10;
        if ($limit > 0) {
            $torrents = array_slice($torrents, 0, $limit);
        }

        $lines = [];
        foreach ($torrents as $t) {
            $prog = round((float) $t['progress'] * 100, 1);
            $name = str_replace(['`', '_', '*'], '', $t['name']);
            $lines[] = "• `{$name}`\n  {$prog}% | {$t['state']}";
        }
        $text = empty($lines) ? "📭 No active torrents." : "📊 *qBit Status*\n\n" . implode("\n", $lines);

        $links = [];
        if (!empty($this->config['qb_url'])) {
            $links[] = "[qBittorrent](" . $this->config['qb_url'] . ")";
        }
        if (!empty($this->config['torrserver_enabled']) && !empty($this->config['torrserver_url'])) {
            $links[] = "[TorrServer](" . $this->config['torrserver_url'] . ")";
        }
        if (!empty($this->config['jellyfin_enabled']) && !empty($this->config['jellyfin_url'])) {
            $links[] = "[Jellyfin](" . $this->config['jellyfin_url'] . ")";
        }
        if (!empty($links)) {
            $text .= "\n\n🔗 *Links*: " . implode(" | ", $links);
        }

        $this->logger->info("Sending status message with " . count($lines) . " torrents");
        $res = $this->tgSendMessage($chatId, $text, 'Markdown');
        if ($res && isset($res['message_id'])) {
            // Store new message ID in array
            if (!isset($this->lastStatusMessageIds[$chatId])) {
                $this->lastStatusMessageIds[$chatId] = [];
            }
            $this->lastStatusMessageIds[$chatId][] = $res['message_id'];
            // Keep only last 5 message IDs to prevent unbounded growth
            if (count($this->lastStatusMessageIds[$chatId]) > 5) {
                $this->lastStatusMessageIds[$chatId] = array_slice($this->lastStatusMessageIds[$chatId], -5);
            }
        } else {
            $this->logger->error("Failed to send status message. Response: " . json_encode($res));
        }
    }

    /**
     * Detects newly completed qBittorrent torrents, applies the configured post-completion action, notifies all known chats, and records the torrent as notified.
     *
     * The configured action is read from `config['action_on_complete']` and supports:
     * - `remove_data` / `delete_data`: remove torrent and delete files,
     * - `remove` / `delete`: remove torrent without deleting files,
     * - any other value: pause the torrent.
     *
     * After performing the action, a "Finished" message containing the torrent name is sent to every known chat.
     * The torrent hash is added to the bot's notified list and state is persisted only when at least one delivery succeeds.
     */
    private function checkTorrentCompletions(): void
    {
        $allTorrents = $this->qbRequest('/api/v2/torrents/info', ['filter' => 'all']);
        if (is_array($allTorrents)) {
            $currentHashes = array_column($allTorrents, 'hash');
            $this->notifiedTorrentIds = array_intersect_key(
                $this->notifiedTorrentIds,
                array_flip($currentHashes)
            );
        }

        $torrents = $this->qbRequest('/api/v2/torrents/info', ['filter' => 'completed']);
        if (!is_array($torrents))
            return;
        if (empty($this->knownChatIds)) {
            $this->logger->warning("checkTorrentCompletions: no known chats configured; skipping completion notifications and actions.");
            return;
        }
        foreach ($torrents as $t) {
            if (isset($this->notifiedTorrentIds[$t['hash']]))
                continue;

            $action = strtolower(trim((string) ($this->config['action_on_complete'] ?? 'stop')));
            $actionMsg = "";
            if (in_array($action, ['remove_data', 'delete_data'])) {
                $this->qbRequest('/api/v2/torrents/delete', ['hashes' => $t['hash'], 'deleteFiles' => 'true'], true);
                $actionMsg = " (Removed with data)";
            } elseif (in_array($action, ['remove', 'delete'])) {
                $this->qbRequest('/api/v2/torrents/delete', ['hashes' => $t['hash'], 'deleteFiles' => 'false'], true);
                $actionMsg = " (Removed from list)";
            } else {
                // qBittorrent 4.x uses /api/v2/torrents/pause; 5.0+ replaced it with /api/v2/torrents/stop
                if ($this->qbRequest('/api/v2/torrents/pause', ['hashes' => $t['hash']], true) === null) {
                    $this->qbRequest('/api/v2/torrents/stop', ['hashes' => $t['hash']], true);
                }
                $actionMsg = " (Paused)";
            }

            $delivered = false;
            foreach ($this->knownChatIds as $cid) {
                $safeName = $this->escapeMarkdown($t['name']);
                $safeActionMsg = $this->escapeMarkdown($actionMsg);
                if ($this->tgSendMessage($cid, "✅ *Finished:* `{$safeName}`{$safeActionMsg}", 'Markdown') !== null) {
                    $delivered = true;
                }
            }
            if ($delivered) {
                $this->notifiedTorrentIds[$t['hash']] = time();
                $this->saveState();
            } else {
                $this->logger->error("Failed to notify any chat for completed torrent {$t['hash']}; will retry next poll.");
            }
        }
    }

    /**
     * Perform a request to the configured TorrServer endpoint and decode its JSON response.
     *
     * When $data is empty a GET is performed; when $data is provided a JSON POST is sent.
     * If TorrServer credentials are configured, HTTP Basic authentication will be used.
     *
     * @param string $endpoint Path appended to the configured TorrServer base URL (e.g. '/torrents').
     * @param array $data Optional payload sent as JSON in a POST request when non-empty.
     * @return array|null Decoded response as an associative array, or `null` if the response is empty or not valid JSON.
     */
    private function torrServerRequest(string $endpoint, array $data = []): mixed
    {
        $url = rtrim($this->config['torrserver_url'], '/') . $endpoint;
        $this->logger->info("Requesting TorrServer: $url " . (empty($data) ? "POST action=list" : json_encode($data)));
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        if (!empty($this->config['torrserver_user'])) {
            $this->logger->info("Using TorrServer with credentials configured.");
            curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
            curl_setopt($ch, CURLOPT_USERPWD, $this->config['torrserver_user'] . ":" . ($this->config['torrserver_pass'] ?? ''));
        }
        if (!empty($data)) {
            $payload = json_encode($data);
            if ($payload === false) {
                $this->logger->error("Failed to JSON encode TorrServer request data: " . json_last_error_msg());
                curl_close($ch);
                return null;
            }
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
        }
        $res = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($res === false) {
            $this->logger->error("TorrServer request failed: Curl error");
        } else {
            $this->logger->info("TorrServer responded with code $code");
        }
        return $this->decodeJsonArray((string) $res, "torrServerRequest($endpoint)");
    }

    /**
     * Polls TorrServer for torrents and notifies known chats with an inline "Download / Ignore" prompt for new items.
     *
     * If TorrServer is disabled in configuration this is a no-op. On non-array or failed responses this increments
     * an internal failure counter; after 5 consecutive failures a warning is sent to all known chats and the counter is reset.
     *
     * Torrents with empty or "Unknown" titles are tracked in a pending map and retried until either metadata is available,
     * more than 10 attempts have occurred, or 600 seconds have elapsed — at which point the torrent is marked as notified and skipped.
     *
     * When a torrent has a valid title, a notification is sent to each known chat. If the torrent provides a valid poster URL
     * the poster is sent as a photo with the caption; otherwise a text message is sent. Each successful delivery stores the
     * chat/message id in the per-hash notification map and, if at least one delivery succeeds, the hash is added to the
     * notified-hashes list and state is persisted.
     */
    private function checkTorrServer(): void
    {
        if (!($this->config['torrserver_enabled'] ?? false))
            return;

        $this->logger->info("Checking TorrServer for new torrents...");
        $torrents = $this->torrServerRequest('/torrents', ['action' => 'list']);
        if (!is_array($torrents)) {
            $this->logger->error("TorrServer response is not an array: " . gettype($torrents));
            $this->torrServerFailCount++;
            if ($this->torrServerFailCount >= 5) {
                foreach ($this->knownChatIds as $cid) {
                    $this->tgSendMessage($cid, "⚠️ TorrServer unavailable after 5 attempts. Please check the service.");
                }
                $this->torrServerFailCount = 0;
            }
            return;
        }
        $this->torrServerFailCount = 0;

        // Prune notifiedTorrHashes and torrServerMsgIds against the live TorrServer hash list
        // to prevent unbounded growth in long-running deployments.
        $liveHashes = array_column($torrents, 'hash');
        $liveHashSet = array_flip($liveHashes);

        $beforeNotified = count($this->notifiedTorrHashes);
        $this->notifiedTorrHashes = array_values(array_filter(
            $this->notifiedTorrHashes,
            fn($h) => isset($liveHashSet[$h])
        ));
        $beforeMsgIds = count($this->torrServerMsgIds);
        $this->torrServerMsgIds = array_intersect_key($this->torrServerMsgIds, $liveHashSet);
        $beforePending = count($this->pendingTorrents);
        $this->pendingTorrents = array_intersect_key($this->pendingTorrents, $liveHashSet);

        if (
            count($this->notifiedTorrHashes) !== $beforeNotified ||
            count($this->torrServerMsgIds) !== $beforeMsgIds ||
            count($this->pendingTorrents) !== $beforePending
        ) {
            $this->logger->info("Pruned TorrServer state: notifiedTorrHashes {$beforeNotified} -> " . count($this->notifiedTorrHashes) . ", torrServerMsgIds {$beforeMsgIds} -> " . count($this->torrServerMsgIds) . ", pendingTorrents {$beforePending} -> " . count($this->pendingTorrents));
            $this->saveState();
        }

        $this->logger->info("Found " . count($torrents) . " torrents in TorrServer.");

        $pendingChanged = false;
        foreach ($torrents as $t) {
            $hash = $t['hash'];
            if (in_array($hash, $this->notifiedTorrHashes))
                continue;

            $name = $t['title'] ?? '';
            // If TorrServer hasn't finished loading the torrent, title might be empty or "Unknown"
            if (empty($name) || $name === 'Unknown') {
                $pendingChanged = true;
                if (!isset($this->pendingTorrents[$hash])) {
                    $this->pendingTorrents[$hash] = ['attempts' => 1, 'first_seen' => time()];
                } else {
                    $this->pendingTorrents[$hash]['attempts']++;
                    // If metadata doesn't load within 10 attempts or 10 minutes - give up and mark as notified
                    if (
                        $this->pendingTorrents[$hash]['attempts'] > 10 ||
                        (time() - $this->pendingTorrents[$hash]['first_seen']) > 600
                    ) {
                        $this->notifiedTorrHashes[] = $hash;
                        unset($this->pendingTorrents[$hash]);
                    }
                }
                continue;
            }
            // Clean up from pending if successfully processed
            unset($this->pendingTorrents[$hash]);

            $this->logger->info("Processing new torrent $hash ($name)");

            $poster = $t['poster'] ?? '';
            $fileInfoStr = "";
            $totalSize = $t['torrent_size'] ?? $t['size'] ?? $t['length'] ?? 0;

            if (!empty($t['data'])) {
                $parsedData = json_decode($t['data'], true);
                if ($parsedData && isset($parsedData['TorrServer']['Files']) && is_array($parsedData['TorrServer']['Files'])) {
                    $files = $parsedData['TorrServer']['Files'];
                    if (count($files) === 1) {
                        $fName = basename($files[0]['path'] ?? '');
                        $fSize = $files[0]['length'] ?? 0;
                        if ($fSize > 0) {
                            $fSizeMb = round($fSize / 1024 / 1024, 1);
                            $safeFName = $this->escapeMarkdown($fName);
                            $fileInfoStr = "\n📄 File: `{$safeFName}`\n📦 Size: {$fSizeMb} MB";
                        }
                    } else {
                        $totalSizeMb = round($totalSize / 1024 / 1024, 1);
                        $fileInfoStr = "\n📺 Episodes: " . count($files) . "\n📦 Total Size: {$totalSizeMb} MB";
                    }
                }
            }

            if (empty($fileInfoStr) && $totalSize > 0) {
                $totalSizeMb = round($totalSize / 1024 / 1024, 1);
                $fileInfoStr = "\n📦 Size: {$totalSizeMb} MB";
            }

            $safeName = $this->escapeMarkdown($name);
            $msg = "🎬 *New in TorrServer:*\n\n`{$safeName}`{$fileInfoStr}\n\nDownload to qBit?";

            $keyboard = [
                'inline_keyboard' => [
                    [
                        ['text' => '✅ Download', 'callback_data' => "ts_dl:{$hash}"],
                        ['text' => '🙈 Ignore', 'callback_data' => "ts_ignore:{$hash}"]
                    ]
                ]
            ];

            $this->logger->info("Sending message to known chats. Count: " . count($this->knownChatIds));
            $delivered = false;
            foreach ($this->knownChatIds as $cid) {
                $res = null;
                if (!empty($poster) && filter_var($poster, FILTER_VALIDATE_URL)) {
                    $res = $this->tgSendPhoto($cid, $poster, $msg, 'Markdown', $keyboard);
                    if (!$res || !isset($res['message_id'])) {
                        $this->logger->error("Failed to send photo to $cid, falling back to text.");
                        $res = null;
                    }
                }

                if (empty($poster) || !$res) {
                    $res = $this->tgSendMessage($cid, $msg, 'Markdown', $keyboard);
                    if (!$res || !isset($res['message_id'])) {
                        $this->logger->error("Failed to send text to $cid");
                    }
                }

                if ($res && isset($res['message_id'])) {
                    $this->torrServerMsgIds[$hash][] = ['chat_id' => $cid, 'message_id' => $res['message_id']];
                    $delivered = true;
                }
            }
            $this->notifiedTorrHashes[] = $hash;
            $this->saveState();
            
            if ($delivered) {
                $this->logger->info("Saved state for hash $hash");
            } else {
                $this->logger->error("All notifications failed for hash $hash, but saved state to prevent infinite loops.");
            }
        }

        if ($pendingChanged) {
            $this->saveState();
        }
    }

    /**
     * Remove TorrServer notification messages for a torrent hash from all chats except the acting chat.
     *
     * Deletes recorded Telegram messages for the given TorrServer torrent hash that were sent to other chats
     * and clears the internal per-hash message tracking entry.
     *
     * @param string $hash The TorrServer torrent hash whose notification messages should be removed.
     * @param int $actingChatId The chat ID to exclude from deletion.
     */
    private function deleteOtherTorrServerMessages(string $hash, int $actingChatId): void
    {
        if (empty($this->torrServerMsgIds[$hash])) {
            return;
        }
        foreach ($this->torrServerMsgIds[$hash] as $entry) {
            if ((int) $entry['chat_id'] !== $actingChatId) {
                $this->tgApiRequest('deleteMessage', [
                    'chat_id' => $entry['chat_id'],
                    'message_id' => $entry['message_id']
                ]);
                $this->logger->info("Deleted TorrServer notification for hash $hash from chat {$entry['chat_id']}");
            }
        }
        unset($this->torrServerMsgIds[$hash]);
    }

    /**
     * Apply queued download limits to torrents and prune entries on success or repeated failure.
     *
     * Iterates the internal `pendingLimits` map and, for each entry whose `next_attempt`
     * has passed, increments its attempt counter, schedules the next attempt (+5s),
     * verifies the torrent is present in qBittorrent, and attempts to apply the stored
     * download limit. Removes the entry if the limit is successfully applied or if the
     * attempts reach `MAX_PENDING_LIMIT_ATTEMPTS`. Logs informational and warning messages
     * when limits are applied or when an entry is abandoned. When any entry is changed,
     * marks the state for saving by resetting `lastSave`.
     */
    private function checkPendingLimits(): void
    {
        $changed = false;
        foreach ($this->pendingLimits as $hash => $limitData) {
            $nextAttempt = $limitData['next_attempt'] ?? 0;
            if (time() < $nextAttempt) {
                continue;
            }
            if ($this->qbCookie === null && time() < $this->qbLoginCooldownUntil) {
                $this->pendingLimits[$hash]['next_attempt'] = $this->qbLoginCooldownUntil;
                $changed = true;
                continue;
            }
            $this->pendingLimits[$hash]['attempts']++;
            $this->pendingLimits[$hash]['next_attempt'] = time() + 5;
            $changed = true;
            $info = $this->qbRequest('/api/v2/torrents/info', ['hashes' => $hash]);
            if (is_array($info) && count($info) > 0) {
                $res = $this->qbRequest('/api/v2/torrents/setDownloadLimit', ['hashes' => $hash, 'limit' => $limitData['limit']], true);
                if ($res !== null) {
                    $this->logger->info("Applied manual download limit {$limitData['limit']} to $hash");
                    unset($this->pendingLimits[$hash]);
                } elseif ($this->pendingLimits[$hash]['attempts'] >= MAX_PENDING_LIMIT_ATTEMPTS) {
                    $this->logger->warning("setDownloadLimit for $hash returned null after " . MAX_PENDING_LIMIT_ATTEMPTS . " attempts (torrent visible, gave up).");
                    unset($this->pendingLimits[$hash]);
                }
            } elseif ($this->pendingLimits[$hash]['attempts'] >= MAX_PENDING_LIMIT_ATTEMPTS) {
                $this->logger->warning("Failed to apply manual download limit to $hash after " . MAX_PENDING_LIMIT_ATTEMPTS . " attempts (gave up).");
                unset($this->pendingLimits[$hash]);
            }
        }
        if ($changed) {
            $this->lastSave = 0;
        }
    }

    /**
     * Run the bot's main loop, polling Telegram updates and executing periodic background tasks.
     *
     * Continuously fetches Telegram updates and dispatches them to the update handler, and periodically:
     * - checks for completed qBittorrent torrents,
     * - polls TorrServer for new torrents,
     * - monitors background yt-dlp jobs,
     * - saves persistent state,
     * - deletes scheduled Telegram messages,
     * - expires pending download requests and notifies the requesting chat.
     */
    /**
     * Removes inaccessible disks at boot, re-indexes the disk list, and keeps default_disk_idx valid.
     */
    private function filterAccessibleDisks(): void
    {
        $allowedUserIds = is_array($this->config['allowed_user_ids'] ?? null)
            ? $this->config['allowed_user_ids']
            : [];
        $accessible = [];
        $defaultIdx = (int) ($this->config['default_disk_idx'] ?? 0);
        $newDefaultIdx = 0;

        foreach ($this->config['disks'] as $idx => $disk) {
            if (!is_dir($disk) || !is_readable($disk) || !is_writable($disk)) {
                $warning = "⚠️ Warning: Disk $disk is not accessible on boot. It has been excluded from choices.";
                $this->logger->error($warning);
                foreach ($allowedUserIds as $adminId) {
                    $this->tgSendMessage((int) $adminId, $warning);
                }
                continue;
            }
            if ((int) $idx === $defaultIdx) {
                $newDefaultIdx = count($accessible);
            }
            $accessible[] = $disk;
        }

        $this->config['disks'] = $accessible;
        $this->config['default_disk_idx'] = $newDefaultIdx;
    }

    public function run(): void
    {
        $this->logger->info("Bot v" . QBOT_VERSION . " started.");
        $this->filterAccessibleDisks();

        while (true) {
            try {
                $updates = $this->tgApiRequest('getUpdates', ['offset' => $this->offset + 1, 'timeout' => $this->config['poll_timeout']]);
                if ($updates) {
                    foreach ($updates as $u) {
                        $this->offset = $u['update_id'];
                        $this->handleUpdate($u);
                    }
                }
                $now = time();
                if ($now - $this->lastCheck >= $this->config['check_interval']) {
                    $this->checkTorrentCompletions();
                    $this->lastCheck = $now;
                }
                if ($now - $this->lastTorrCheck >= ($this->config['torrserver_check_interval'] ?? 60)) {
                    $this->checkTorrServer();
                    $this->lastTorrCheck = $now;
                }
                $this->checkPendingLimits();
                $this->checkYtdlpProcesses();
                $ytdlpCheckInterval = (int) ($this->config['ytdlp_version_check_interval'] ?? 604800);
                if (($this->config['ytdlp_enabled'] ?? false)
                    && $ytdlpCheckInterval > 0
                    && $now - $this->lastYtdlpVersionCheck >= $ytdlpCheckInterval
                ) {
                    $this->checkYtdlpVersion();
                    $this->lastYtdlpVersionCheck = $now;
                    $this->lastSave = 0;
                }
                if ($now - $this->lastSave >= $this->config['state_save_interval']) {
                    $this->saveState();
                    $this->lastSave = $now;
                }
                foreach ($this->pendingDeletions as $k => $i) {
                    if ($now >= $i['expires']) {
                        $this->tgApiRequest('deleteMessage', ['chat_id' => $i['chat_id'], 'message_id' => $i['message_id']]);
                        unset($this->pendingDeletions[$k]);
                    }
                }
                foreach ($this->pendingDownloads as $cid => $pending) {
                    $expires = $pending['expires'] ?? 0;
                    if ($expires > 0 && $now >= $expires) {
                        $this->tgSendMessage($cid, "⏱ Download request expired. Please try again.");
                        unset($this->pendingDownloads[$cid]);
                    }
                }
            } catch (Throwable $e) {
                $this->logger->error($e->getMessage());
                sleep(2);
            }
            usleep(100000);
        }
    }
}

if (!defined('QBOT_LIBRARY_ONLY')) {
    $opts = getopt('v', ['version']);
    if (isset($opts['v']) || isset($opts['version'])) {
        echo "QBittorrent Telegram Bot v" . QBOT_VERSION . "\n";
        exit(0);
    }

    try {
        (new QBittorrentBot())->run();
    } catch (Throwable $e) {
        error_log($e->getMessage());
        exit(1);
    }
}


