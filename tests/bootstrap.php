<?php

declare(strict_types=1);

define('QBOT_LIBRARY_ONLY', true);
require_once __DIR__ . '/../qbot.php';

final class TestLogger implements LoggerInterface
{
    /** @var array<int, array{level: string, msg: string}> */
    public array $entries = [];

    public function error(string $msg): void
    {
        $this->entries[] = ['level' => 'error', 'msg' => $msg];
    }

    public function info(string $msg): void
    {
        $this->entries[] = ['level' => 'info', 'msg' => $msg];
    }

    public function warning(string $msg): void
    {
        $this->entries[] = ['level' => 'warning', 'msg' => $msg];
    }

    public function hasMessage(string $level, string $needle): bool
    {
        foreach ($this->entries as $entry) {
            if ($entry['level'] === $level && str_contains($entry['msg'], $needle)) {
                return true;
            }
        }
        return false;
    }
}

final class MockHttpServer
{
    public string $baseUrl;
    private string $dir;
    private string $routesFile;
    private string $requestsFile;
    /** @var resource|null */
    private $proc = null;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir() . '/qbot_mock_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
        $this->routesFile = $this->dir . '/routes.json';
        $this->requestsFile = $this->dir . '/requests.jsonl';
        file_put_contents($this->routesFile, json_encode([]));
        file_put_contents($this->requestsFile, '');

        $routerFile = $this->dir . '/router.php';
        $routerCode = <<<'PHP'
<?php
$routes = json_decode((string) file_get_contents(__DIR__ . '/routes.json'), true) ?: [];
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$query = $_SERVER['QUERY_STRING'] ?? '';
$rawBody = file_get_contents('php://input');
$headers = [];
foreach ($_SERVER as $k => $v) {
    if (str_starts_with($k, 'HTTP_')) {
        $headers[strtolower(substr($k, 5))] = $v;
    }
}
file_put_contents(
    __DIR__ . '/requests.jsonl',
    json_encode([
        'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
        'uri' => $uri,
        'query' => $query,
        'post' => $_POST,
        'body' => $rawBody,
        'headers' => $headers,
    ]) . "\n",
    FILE_APPEND
);

$matchKey = ($_SERVER['REQUEST_METHOD'] ?? 'GET') . ' ' . $uri;
$route = $routes[$matchKey] ?? $routes[$uri] ?? null;
if ($route === null) {
    http_response_code(404);
    echo json_encode(['error' => 'Not found', 'uri' => $uri]);
    exit;
}

if (isset($route['sequence']) && is_array($route['sequence'])) {
    $idxFile = __DIR__ . '/seq_' . md5($matchKey) . '.txt';
    $idx = file_exists($idxFile) ? (int) file_get_contents($idxFile) : 0;
    $route = $route['sequence'][$idx] ?? end($route['sequence']);
    file_put_contents($idxFile, (string) ($idx + 1));
}

http_response_code((int) ($route['status'] ?? 200));
foreach (($route['headers'] ?? []) as $h) {
    header($h);
}
echo $route['body'] ?? '';
PHP;
        file_put_contents($routerFile, $routerCode);

        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock === false) {
            throw new RuntimeException("Failed to allocate port: $errstr");
        }
        $name = stream_socket_get_name($sock, false);
        fclose($sock);
        $port = (int) substr((string) strrchr((string) $name, ':'), 1);

        $this->baseUrl = "http://127.0.0.1:$port";
        $cmd = [PHP_BINARY, '-S', "127.0.0.1:$port", $routerFile];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ];
        $this->proc = proc_open($cmd, $descriptors, $pipes, $this->dir);
        if (!is_resource($this->proc)) {
            throw new RuntimeException('Failed to start mock HTTP server');
        }
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }

        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline) {
            $conn = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.1);
            if ($conn !== false) {
                fclose($conn);
                return;
            }
            usleep(20000);
        }
        $this->stop();
        throw new RuntimeException('Mock HTTP server did not start in time');
    }

    public function setRoutes(array $routes): void
    {
        foreach (glob($this->dir . '/seq_*.txt') ?: [] as $f) {
            @unlink($f);
        }
        file_put_contents($this->requestsFile, '');
        file_put_contents($this->routesFile, json_encode($routes));
    }

    /** @return array<int, array<string, mixed>> */
    public function getRequests(): array
    {
        $lines = file($this->requestsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        return array_map(fn (string $l) => json_decode($l, true), $lines);
    }

    public function stop(): void
    {
        if (is_resource($this->proc)) {
            proc_terminate($this->proc);
            proc_close($this->proc);
            $this->proc = null;
        }
        if (is_dir($this->dir)) {
            foreach (glob($this->dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->dir);
        }
    }

    public function __destruct()
    {
        $this->stop();
    }
}

final class TestHarness
{
    public static int $passed = 0;
    public static int $failed = 0;
    /** @var string[] */
    public static array $tempDirs = [];

    public static function createTempDir(): string
    {
        $dir = sys_get_temp_dir() . '/qbot_test_' . bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        self::$tempDirs[] = $dir;
        return $dir;
    }

    public static function cleanup(): void
    {
        foreach (self::$tempDirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $file) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($dir);
        }
        self::$tempDirs = [];
    }

    /** @return array{bot: QBittorrentBot, logger: TestLogger, tmp: string} */
    public static function createBot(array $configOverrides = [], ?string $mockBaseUrl = null): array
    {
        $tmp = self::createTempDir();
        $disk1 = $tmp . '/disk1';
        $disk2 = $tmp . '/disk2';
        mkdir($disk1, 0775, true);
        mkdir($disk2, 0775, true);

        $base = $mockBaseUrl ?? 'http://127.0.0.1:9';
        $config = array_merge([
            'bot_token' => 'test-token',
            'allowed_user_ids' => [1001],
            'disks' => [$disk1, $disk2],
            'default_disk_idx' => 0,
            'categories' => ['movies' => '🎬 Movies', 'series' => '📺 Series'],
            'qb_url' => $base,
            'qb_user' => 'admin',
            'qb_pass' => 'secret',
            'state_file' => $tmp . '/bot_state.json',
            'log_file' => $tmp . '/bot.log',
            'temp_dir' => $tmp . '/tmp',
            'poll_timeout' => 1,
            'status_limit' => 5,
            'status_filter' => 'all',
            'pending_expiry' => 300,
            'state_save_interval' => 60,
            'ytdlp_enabled' => false,
            'ytdlp_max_concurrent' => 2,
            'ytdlp_binary' => 'yt-dlp',
            'ytdlp_version_check_interval' => 604800,
            'ytdlp_format' => 'best',
            'ytdlp_extra_args' => [],
            'torrserver_enabled' => false,
            'torrserver_url' => $base,
            'torrserver_user' => '',
            'torrserver_pass' => '',
            'torrserver_check_interval' => 30,
            'jellyfin_enabled' => false,
            'jellyfin_url' => $base,
            'jellyfin_api_key' => 'jf-key',
        ], $configOverrides);

        $ref = new ReflectionClass(QBittorrentBot::class);
        /** @var QBittorrentBot $bot */
        $bot = $ref->newInstanceWithoutConstructor();
        $logger = new TestLogger();

        self::setProp($bot, 'config', $config);
        self::setProp($bot, 'logger', $logger);
        self::setProp($bot, 'apiBase', [
            'api' => $base . '/tg/bot/',
            'file' => $base . '/tg/file/',
        ]);
        self::setProp($bot, 'pendingDownloads', []);
        self::setProp($bot, 'lastStatusMessageIds', []);
        self::setProp($bot, 'knownChatIds', []);
        self::setProp($bot, 'notifiedTorrentIds', []);
        self::setProp($bot, 'notifiedTorrHashes', []);
        self::setProp($bot, 'torrServerMsgIds', []);
        self::setProp($bot, 'pendingDeletions', []);
        self::setProp($bot, 'ytdlpProcesses', []);
        self::setProp($bot, 'ytdlpQueue', []);
        self::setProp($bot, 'pendingTorrents', []);
        self::setProp($bot, 'offset', 0);
        self::setProp($bot, 'lastCheck', 0);
        self::setProp($bot, 'lastTorrCheck', 0);
        self::setProp($bot, 'pendingLimits', []);
        self::setProp($bot, 'lastSave', 0);
        self::setProp($bot, 'lastYtdlpVersionCheck', 0);
        self::setProp($bot, 'torrServerFailCount', 0);
        self::setProp($bot, 'qbCookie', null);

        return ['bot' => $bot, 'logger' => $logger, 'tmp' => $tmp];
    }

    public static function call(QBittorrentBot $bot, string $method, array $args = []): mixed
    {
        $rm = new ReflectionMethod(QBittorrentBot::class, $method);
        if (PHP_VERSION_ID < 80100) {
            $rm->setAccessible(true);
        }
        return $rm->invokeArgs($bot, $args);
    }

    public static function getProp(QBittorrentBot $bot, string $prop): mixed
    {
        $rp = new ReflectionProperty(QBittorrentBot::class, $prop);
        if (PHP_VERSION_ID < 80100) {
            $rp->setAccessible(true);
        }
        return $rp->getValue($bot);
    }

    public static function setProp(QBittorrentBot $bot, string $prop, mixed $val): void
    {
        $rp = new ReflectionProperty(QBittorrentBot::class, $prop);
        if (PHP_VERSION_ID < 80100) {
            $rp->setAccessible(true);
        }
        $rp->setValue($bot, $val);
    }

    public static function test(string $name, callable $fn): void
    {
        try {
            $fn();
            self::$passed++;
            echo "PASS: $name\n";
        } catch (Throwable $e) {
            self::$failed++;
            echo "FAIL: $name — {$e->getMessage()}\n";
        }
    }

    public static function assertTrue(bool $cond, string $msg = 'Expected true'): void
    {
        if (!$cond) {
            throw new RuntimeException($msg);
        }
    }

    public static function assertFalse(bool $cond, string $msg = 'Expected false'): void
    {
        if ($cond) {
            throw new RuntimeException($msg);
        }
    }

    public static function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
    {
        if ($expected !== $actual) {
            $exp = var_export($expected, true);
            $act = var_export($actual, true);
            throw new RuntimeException(($msg ? "$msg: " : '') . "Expected $exp, got $act");
        }
    }

    public static function assertStringContains(string $needle, string $haystack, string $msg = ''): void
    {
        if (!str_contains($haystack, $needle)) {
            throw new RuntimeException(($msg ? "$msg: " : '') . "Expected string containing '$needle'");
        }
    }
}
