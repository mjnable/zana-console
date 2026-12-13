<?php

declare(strict_types=1);

namespace Zana\Console\Tests;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;

/**
 * bin/release-fetch.php (FE-89, ADR-038 amendment), run as cron runs it: a separate PHP process, against a fake
 * GitHub served by PHP's built-in server, installing into the same fake application as ReleaseInstallTest.
 */
final class ReleaseFetchTest extends TestCase
{
    use ReleaseFixtures {
        setUp as private setUpApplication;
    }

    private const string SCRIPT = __DIR__ . '/../bin/release-fetch.php';
    private const string TOKEN = 'github_pat_0123456789abcdefABCDEF_secret';

    /** @var resource|null */
    private $server = null;
    private int $port = 0;

    /** @var list<array<string, mixed>> */
    private array $releases = [];

    protected function setUp(): void
    {
        $this->setUpApplication();
        mkdir("{$this->root}/github");
        file_put_contents("{$this->root}/github/router.php", self::router());
        $this->writeReleases();
        file_put_contents("{$this->root}/token", self::TOKEN);
        chmod("{$this->root}/token", 0600);
        $this->startGitHub();
    }

    #[After]
    public function stopGitHub(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
    }

    public function testTheNewestReleaseIsInstalledThenNothingIsDoneUntilThereIsANewOne(): void
    {
        $this->publish('deploy-1', $this->bundle(2), '2026-12-13T10:00:00Z');
        $this->publish('deploy-0', $this->bundle(9), '2026-12-12T10:00:00Z');
        $this->publish('v9.9.9', $this->bundle(8), '2026-12-14T10:00:00Z');
        $this->publish('deploy-9', $this->bundle(7), '2026-12-14T11:00:00Z', draft: true);
        $this->publish("deploy-8\n[OK] Installed", $this->bundle(6), '2026-12-14T12:00:00Z');

        [$code, $output] = $this->fetch();
        $this->assertSame(0, $code, $output);
        $this->assertSame('2', $this->read('api/VERSION'), 'the newest published deploy- release, not a draft, another tag, or a tag that is not plain');
        $this->assertSame('every developer', $this->read('api/var/app.sqlite'));
        $this->assertStringContainsString('Release deploy-1 found.', $output);
        $this->assertStringContainsString('Installed abc123', $output);
        $this->assertFileDoesNotExist("{$this->home()}/.zana-release/api/download.zip", 'the download is deleted');
        $this->assertSame('installed', $this->state()['result']);

        [$code, $output] = $this->fetch();
        $this->assertSame([0, ''], [$code, $output], 'nothing new: nothing said, for cron');
        $this->assertStringContainsString('releases 304', $this->requests(), 'the unchanged list is not downloaded again');

        $this->publish('deploy-2', $this->bundle(3), '2026-12-13T11:00:00Z');
        [$code, $output] = $this->fetch();
        $this->assertSame(0, $code, $output);
        $this->assertSame('3', $this->read('api/VERSION'));
        $this->assertSame('2', $this->read('.zana-release/api/previous/VERSION'));
    }

    public function testTheTokenGoesToTheApiOnlyAndIsNeverPrinted(): void
    {
        $this->publish('deploy-1', $this->bundle(2), '2026-12-13T10:00:00Z');

        [, $output] = $this->fetch();
        $requests = $this->requests();
        $this->assertMatchesRegularExpression('#^releases 200 auth=yes#m', $requests);
        $this->assertMatchesRegularExpression('#^asset 302 auth=yes#m', $requests);
        $this->assertMatchesRegularExpression('#^storage 200 auth=no#m', $requests, 'the redirect to the storage is followed without the token');
        $this->assertStringNotContainsString(self::TOKEN, $output);
    }

    public function testAReleaseThatDoesNotMatchItsDigestIsRefusedForGood(): void
    {
        $before = $this->snapshot();
        $this->publish('deploy-1', $this->bundle(2), '2026-12-13T10:00:00Z', digest: str_repeat('0', 64));

        [$code, $output] = $this->fetch();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('does not match its digest', $output);
        $this->assertSame($before, $this->snapshot(), 'nothing changed');
        $this->assertSame([0, ''], $this->fetch(), 'not tried again');

        $this->publish('deploy-2', $this->bundle(3), '2026-12-13T11:00:00Z', digest: null);
        [$code, $output] = $this->fetch();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('has no digest', $output);
        $this->assertSame('1', $this->read('api/VERSION'));
    }

    public function testAFailedInstallIsNotTriedAgainAndTheNextReleaseIs(): void
    {
        $this->publish('deploy-1', $this->bundle(2, ['api/FAIL_CHECK' => '1']), '2026-12-13T10:00:00Z');

        [$code, $output] = $this->fetch();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('the previous one is live again', $output);
        $this->assertStringContainsString('will not be tried again', $output);
        $this->assertSame('1', $this->read('api/VERSION'));
        $this->assertSame('failed', $this->state()['result']);
        $this->assertSame([0, ''], $this->fetch());

        $this->publish('deploy-2', $this->bundle(3), '2026-12-13T11:00:00Z');
        $this->assertSame(0, $this->fetch()[0]);
        $this->assertSame('3', $this->read('api/VERSION'));
    }

    public function testWhenGitHubFailsItSaysSoOnceAndTriesAgainEachRun(): void
    {
        $this->publish('deploy-1', $this->bundle(2), '2026-12-13T10:00:00Z');
        file_put_contents("{$this->root}/github/fail-releases", '401');

        [$code, $output] = $this->fetch();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('GitHub answered 401', $output);
        $this->assertStringContainsString('check that the token', $output);
        $this->assertSame([1, ''], $this->fetch(), 'the same failure is not said again within the hour');

        unlink("{$this->root}/github/fail-releases");
        file_put_contents("{$this->root}/github/fail-storage", '500');
        [$code, $output] = $this->fetch();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('answered 500', $output, 'a new failure is said');
        $this->assertSame('1', $this->read('api/VERSION'));

        unlink("{$this->root}/github/fail-storage");
        [$code, $output] = $this->fetch();
        $this->assertSame(0, $code, $output);
        $this->assertSame('2', $this->read('api/VERSION'), 'a failed download is tried again');
        $this->assertArrayNotHasKey('error', $this->state(), 'and the failure is forgotten');
    }

    public function testATooLargeReleaseIsRefused(): void
    {
        $this->publish('deploy-1', $this->bundle(2), '2026-12-13T10:00:00Z');

        [$code, $output] = $this->fetch(['--max-bytes=100']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('larger than 100 bytes', $output);
        $this->assertSame('1', $this->read('api/VERSION'));
    }

    public function testTheTokenGoesNowhereButGitHub(): void
    {
        foreach (['--api=https://api.example.com', '--api=http://example.com', '--api=file:///etc'] as $api) {
            [$code, $output] = $this->fetch([$api]);
            $this->assertSame(1, $code, $api);
            $this->assertStringContainsString('API address', $output, $api);
        }

        $this->publish('deploy-1', $this->bundle(2), '2026-12-13T10:00:00Z');
        file_put_contents("{$this->root}/github/redirect", 'http://example.com/release.zip');
        [$code, $output] = $this->fetch();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('download address must use HTTPS', $output);
        $this->assertSame('1', $this->read('api/VERSION'));
    }

    public function testTheTokenFileMustBeTheOwnersOnly(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX permissions.');
        }
        chmod("{$this->root}/token", 0644);

        [$code, $output] = $this->fetch();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('chmod 600', $output);
        $this->assertStringNotContainsString('releases', $this->requests(), 'GitHub is not asked');
    }

    public function testOneRunAtATime(): void
    {
        $this->publish('deploy-1', $this->bundle(2), '2026-12-13T10:00:00Z');
        mkdir("{$this->home()}/.zana-release/api", 0700, true);
        $lock = fopen("{$this->home()}/.zana-release/api/fetch.lock", 'c');
        $this->assertNotFalse($lock);
        flock($lock, LOCK_EX);
        try {
            $this->assertSame([0, ''], $this->fetch());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $this->assertSame('1', $this->read('api/VERSION'));
    }

    /**
     * @param list<string> $options
     * @return array{0: int, 1: string}
     */
    private function fetch(array $options = []): array
    {
        $command = [PHP_BINARY, self::SCRIPT, '--repository=acme/site', "--token-file={$this->root}/token", "--code={$this->home()}/api", "--public={$this->home()}/public_html", "--api=http://127.0.0.1:{$this->port}", ...$options];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }

    private function publish(string $tag, string $archive, string $published, bool $draft = false, ?string $digest = 'actual'): void
    {
        $id = count($this->releases) + 1;
        copy($archive, "{$this->root}/github/asset-{$id}.zip");
        $asset = ['id' => $id, 'name' => 'release.zip', 'state' => 'uploaded'];
        if ($digest !== null) {
            $asset['digest'] = 'sha256:' . ($digest === 'actual' ? hash_file('sha256', $archive) : $digest);
        }
        array_unshift($this->releases, ['tag_name' => $tag, 'draft' => $draft, 'published_at' => $draft ? null : $published, 'assets' => [$asset]]);
        $this->writeReleases();
    }

    private function writeReleases(): void
    {
        file_put_contents("{$this->root}/github/releases.json", (string) json_encode($this->releases));
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $state = json_decode($this->read('.zana-release/api/fetch.json'), true);

        return is_array($state) ? $state : [];
    }

    private function requests(): string
    {
        return is_file("{$this->root}/github/requests.log") ? (string) file_get_contents("{$this->root}/github/requests.log") : '';
    }

    private function startGitHub(): void
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $port = random_int(20000, 45000);
            $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", "{$this->root}/github/router.php"], [0 => ['pipe', 'r'], 1 => ['file', "{$this->root}/github/server.log", 'a'], 2 => ['file', "{$this->root}/github/server.log", 'a']], $pipes, "{$this->root}/github");
            $this->assertIsResource($server);
            for ($wait = 0; $wait < 50; $wait++) {
                $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
                if ($socket !== false) {
                    fclose($socket);
                    $this->server = $server;
                    $this->port = $port;

                    return;
                }
                if (!proc_get_status($server)['running']) {
                    break;
                }
                usleep(50_000);
            }
            proc_terminate($server);
            proc_close($server);
        }
        self::fail('The fake GitHub did not start.');
    }

    /**
     * GitHub's three answers the fetcher needs: the list of releases (with an ETag), an asset (a redirect to the
     * storage, only with the token), and the storage itself. Each request is logged with whether it carried the
     * token; files beside it make an answer fail or redirect elsewhere.
     */
    private static function router(): string
    {
        return <<<'PHP'
            <?php
            $dir = __DIR__;
            $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
            $token = trim((string) file_get_contents(dirname($dir) . '/token'));
            $log = static function (string $what, int $status) use ($dir, $auth): void {
                file_put_contents("{$dir}/requests.log", "{$what} {$status} auth=" . ($auth === '' ? 'no' : 'yes') . "\n", FILE_APPEND);
            };
            if ($path === '/repos/acme/site/releases') {
                if (is_file("{$dir}/fail-releases") || $auth !== "Bearer {$token}") {
                    $status = is_file("{$dir}/fail-releases") ? (int) file_get_contents("{$dir}/fail-releases") : 401;
                    http_response_code($status);
                    $log('releases', $status);
                    echo '{"message":"Bad credentials"}';
                    return true;
                }
                $body = (string) file_get_contents("{$dir}/releases.json");
                $etag = '"' . md5($body) . '"';
                if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
                    http_response_code(304);
                    $log('releases', 304);
                    return true;
                }
                header("ETag: {$etag}");
                header('Content-Type: application/json');
                $log('releases', 200);
                echo $body;
                return true;
            }
            if (preg_match('#^/repos/acme/site/releases/assets/(\d+)$#', $path, $m) === 1) {
                if ($auth !== "Bearer {$token}") {
                    http_response_code(404);
                    $log('asset', 404);
                    return true;
                }
                $location = is_file("{$dir}/redirect") ? (string) file_get_contents("{$dir}/redirect") : "http://127.0.0.1:{$_SERVER['SERVER_PORT']}/storage/{$m[1]}";
                header("Location: {$location}", true, 302);
                $log('asset', 302);
                return true;
            }
            if (preg_match('#^/storage/(\d+)$#', $path, $m) === 1) {
                $status = is_file("{$dir}/fail-storage") ? (int) file_get_contents("{$dir}/fail-storage") : 200;
                http_response_code($status);
                $log('storage', $status);
                if ($status === 200) {
                    header('Content-Type: application/octet-stream');
                    readfile("{$dir}/asset-{$m[1]}.zip");
                }
                return true;
            }
            http_response_code(404);
            $log('unknown ' . $path, 404);
            return true;
            PHP;
    }
}
