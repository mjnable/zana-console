<?php

declare(strict_types=1);

namespace Zana\Console\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * bin/release-install.php (FE-89, ADR-038), run as it runs on a server: a separate PHP process, on a fake
 * application whose bin/console records what it is asked and fails on demand. What matters is what is on disk
 * afterwards: the live code, the data in var/, .env, the public files, and that a refused archive changes nothing.
 */
final class ReleaseInstallTest extends TestCase
{
    use ReleaseFixtures;

    private const string SCRIPT = __DIR__ . '/../bin/release-install.php';

    public function testAnInstallSwapsTheCodeAndKeepsTheDataAndTheUploads(): void
    {
        [$code, $output] = $this->install($this->bundle(2));

        $this->assertSame(0, $code, $output);
        $this->assertSame('2', $this->read('api/VERSION'));
        $this->assertSame('every developer', $this->read('api/var/app.sqlite'), 'var/ moved into the new code, untouched');
        $this->assertSame('APP_ENV=production', $this->read('api/.env'));
        $this->assertFileDoesNotExist("{$this->home()}/api/var/cache/old-container.php", 'the old compiled caches are gone');
        $this->assertFileExists("{$this->home()}/api/var/cache/warm-2");
        $this->assertSame(["2 list --raw", '2 migrate --no-interaction', '2 cache:warm --no-interaction', '2 check --no-interaction'], $this->calls());

        $this->assertSame('1', $this->read('.zana-release/api/previous/VERSION'), 'the previous release is kept');
        $this->assertFileDoesNotExist("{$this->home()}/.zana-release/api/previous/var", 'without the data');
        $this->assertSame('APP_ENV=production', $this->read('.zana-release/api/previous/.env'));

        $this->assertSame('body { color: navy }', $this->read('public_html/assets/site.css'));
        $this->assertSame('new', $this->read('public_html/assets/new.js'));
        $this->assertSame('a photo', $this->read('public_html/media/photo.jpg'), 'uploaded files stay');
        $this->assertFileDoesNotExist("{$this->home()}/.zana-release/api/stage");
        $this->assertStringContainsString('Installed abc123', $output);

        [, $status] = $this->runInstaller(['status']);
        $this->assertStringContainsString('(abc123)', $status);
        $this->assertStringContainsString('Previous release: kept', $status);
    }

    public function testAFailingStepPutsThePreviousReleaseBack(): void
    {
        [$code, $output] = $this->install($this->bundle(2, ['api/FAIL_CHECK' => '1']));

        $this->assertSame(1, $code);
        $this->assertStringContainsString('bin/console check failed', $output);
        $this->assertStringContainsString('the previous one is live again', $output);
        $this->assertStringContainsString('These migrations ran and were not undone: * 2026_12_13_add_column', $output);
        $this->assertSame('1', $this->read('api/VERSION'));
        $this->assertSame('every developer', $this->read('api/var/app.sqlite'));
        $this->assertSame('body { color: teal }', $this->read('public_html/assets/site.css'), 'the replaced public files are back');
        $this->assertFileDoesNotExist("{$this->home()}/public_html/assets/new.js", 'and the added ones gone');
        $this->assertFileExists("{$this->home()}/api/var/cache/warm-1", 'the caches of the previous release are compiled again');
        $this->assertSame('2', $this->read('.zana-release/api/failed/VERSION'), 'the failed release is kept to look at');
    }

    public function testAPageThatAnswersNothingPutsThePreviousReleaseBack(): void
    {
        [$code, $output] = $this->install($this->bundle(2), ['--check-url=http://127.0.0.1:9/']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('http://127.0.0.1:9/ answered nothing', $output);
        $this->assertSame('1', $this->read('api/VERSION'));
    }

    public function testRollbackGoesBackAndASecondOneReturns(): void
    {
        $this->assertSame(0, $this->install($this->bundle(2))[0]);

        [$code, $output] = $this->runInstaller(['rollback']);
        $this->assertSame(0, $code, $output);
        $this->assertSame('1', $this->read('api/VERSION'));
        $this->assertSame('every developer', $this->read('api/var/app.sqlite'));
        $this->assertSame('body { color: teal }', $this->read('public_html/assets/site.css'));
        $this->assertFileDoesNotExist("{$this->home()}/public_html/assets/new.js");

        [$code, $output] = $this->runInstaller(['rollback']);
        $this->assertSame(0, $code, $output);
        $this->assertSame('2', $this->read('api/VERSION'));
        $this->assertSame('every developer', $this->read('api/var/app.sqlite'));
        $this->assertSame('body { color: navy }', $this->read('public_html/assets/site.css'));
        $this->assertSame('new', $this->read('public_html/assets/new.js'));

        $this->assertSame(0, $this->install($this->bundle(3))[0], 'and an install after a rollback works');
        $this->assertSame('3', $this->read('api/VERSION'));
        $this->assertSame('2', $this->read('.zana-release/api/previous/VERSION'));
    }

    public function testRollbackWithoutAPreviousReleaseChangesNothing(): void
    {
        [$code, $output] = $this->runInstaller(['rollback']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('no previous release', $output);
        $this->assertSame('1', $this->read('api/VERSION'));
    }

    /**
     * @return iterable<string, array{0: \Closure(self): string, 1: string}>
     */
    public static function hostileArchives(): iterable
    {
        $entry = static fn (string $name): \Closure => static fn (self $test): string => $test->bundle(2, [$name => '<?php echo "pwned";']);
        yield 'a parent folder' => [$entry('api/../../evil.php'), 'must not'];
        yield 'a parent folder at the top' => [$entry('../evil.php'), 'must not'];
        yield 'an absolute path' => [$entry('/evil.php'), 'must not'];
        yield 'a backslash' => [$entry('api\\..\\..\\evil.php'), 'must not'];
        yield 'a drive' => [$entry('C:/evil.php'), 'must not'];
        yield 'a folder other than the code and public_html' => [$entry('cgi-bin/evil.php'), 'must not'];
        yield 'a dot segment' => [$entry('api/./evil.php'), 'must not'];
        yield 'another case of the folder' => [$entry('API/evil.php'), 'must not'];
        yield 'the folder with a space' => [$entry('api /evil.php'), 'must not'];
        yield 'under release.json' => [$entry('release.json/evil.php'), 'must not'];
        yield 'a double slash' => [$entry('api//evil.php'), 'must not'];
        yield 'data in var/' => [$entry('api/var/app.sqlite'), 'files in var/'];
        yield 'a .env' => [$entry('api/.env'), 'holds a .env'];
        yield 'more than 100000 entries' => [static fn (self $test): string => $test->bundle(2, array_fill_keys(array_map(static fn (int $i): string => "api/many/{$i}", range(1, 100_000)), '')), 'more than 100000'];
        yield 'no bin/console' => [static fn (self $test): string => $test->bundle(2, [], ['api/bin/console']), 'no api/bin/console'];
        yield 'built for another folder' => [static fn (self $test): string => $test->bundle(2, ['public_html/index.php' => "<?php const PROJECT_FOLDER = 'website';"]), 'does not look for the code in api'];
        yield 'not a zip' => [static fn (self $test): string => $test->file('not.zip', 'PK this is not an archive'), 'not a valid zip'];
        yield 'empty' => [static fn (self $test): string => $test->file('empty.zip', ''), 'No archive was received'];
        yield 'a link' => [static fn (self $test): string => $test->bundle(2, [], [], 'api/src/link'), 'holds a link'];
    }

    /** @param \Closure(self): string $archive */
    #[DataProvider('hostileArchives')]
    public function testAHostileArchiveChangesNothing(\Closure $archive, string $reason): void
    {
        $before = $this->snapshot();
        [$code, $output] = $this->install($archive($this));

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString($reason, $output);
        $this->assertStringContainsString('Nothing was changed', $output);
        $this->assertSame($before, $this->snapshot(), 'the live code, the data and the public files are as they were');
        $this->assertSame([], $this->calls(), 'bin/console never ran');
        $this->assertSame([], glob("{$this->root}/{,*/,*/*/}evil.php", GLOB_BRACE) ?: []);
    }

    public function testAnArchiveLargerThanTheLimitIsRefused(): void
    {
        $before = $this->snapshot();
        [$code, $output] = $this->install($this->bundle(2), ['--max-bytes=1000']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('larger than 1000 bytes', $output);
        $this->assertSame($before, $this->snapshot());
    }

    public function testDotEnvKeepsItsPermissionsAndTheKeptReleasesArePrivate(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX permissions.');
        }
        chmod("{$this->home()}/api/.env", 0600);
        umask(0022);

        $this->assertSame(0, $this->install($this->bundle(2))[0]);

        clearstatcache();
        $this->assertSame(0600, fileperms("{$this->home()}/api/.env") & 0777, 'readable by the account only, as before');
        $this->assertSame(0600, fileperms("{$this->home()}/.zana-release/api/previous/.env") & 0777);
        $this->assertSame(0700, fileperms("{$this->home()}/.zana-release") & 0777, 'the kept releases hold .env');
        $this->assertSame(0700, fileperms("{$this->home()}/.zana-release/api") & 0777);
    }

    public function testWhatTheNewReleaseWouldLeaveBehindStopsTheInstall(): void
    {
        mkdir("{$this->home()}/api/uploads");
        file_put_contents("{$this->home()}/api/uploads/contract.pdf", 'signed');
        $before = $this->snapshot();

        [$code, $output] = $this->install($this->bundle(2));

        $this->assertSame(1, $code);
        $this->assertStringContainsString('would be left behind: uploads', $output);
        $this->assertSame($before, $this->snapshot());
    }

    public function testAnErrorLogMovesIntoVarAndSurvivesARollback(): void
    {
        file_put_contents("{$this->home()}/api/error_log", '[13-Dec-2026 14:51:04 UTC] PHP Fatal error: from a manual run');

        [$code, $output] = $this->install($this->bundle(2));

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Moved error_log (61 bytes) into var/log/error_log-', $output);
        $this->assertFileDoesNotExist("{$this->home()}/api/error_log");
        $moved = glob("{$this->home()}/api/var/log/error_log-*") ?: [];
        $this->assertCount(1, $moved);
        $this->assertStringContainsString('from a manual run', (string) file_get_contents($moved[0]));
        $this->assertSame('2', $this->read('api/VERSION'));

        [$code, $output] = $this->runInstaller(['rollback']);

        $this->assertSame(0, $code, $output);
        $this->assertSame('1', $this->read('api/VERSION'));
        $this->assertSame($moved, glob("{$this->home()}/api/var/log/error_log-*") ?: [], 'var/ went back with the log');
    }

    public function testAnErrorLogThatIsALinkStillStopsTheInstall(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('A file link needs privileges on Windows.');
        }
        file_put_contents("{$this->root}/elsewhere", 'not ours');
        symlink("{$this->root}/elsewhere", "{$this->home()}/api/error_log");
        $before = $this->snapshot();

        [$code, $output] = $this->install($this->bundle(2));

        $this->assertSame(1, $code);
        $this->assertStringContainsString('would be left behind: error_log', $output);
        $this->assertSame($before, $this->snapshot());
        $this->assertTrue(is_link("{$this->home()}/api/error_log"));
    }

    public function testPhpErrorsDuringTheInstallReachTheOutputAndNoErrorLog(): void
    {
        // What a cPanel host's PHP does: errors are logged into error_log in the current folder, and not shown.
        mkdir("{$this->root}/ini");
        file_put_contents("{$this->root}/ini/host.ini", "log_errors=1\nerror_log=error_log\ndisplay_errors=0\n");

        [$code, $output] = $this->runInstaller(
            ['install', '--archive=' . $this->bundle(2, ['api/WARN_CHECK' => '', 'api/FAIL_CHECK' => ''])],
            environment: ['PHP_INI_SCAN_DIR' => PATH_SEPARATOR . "{$this->root}/ini"],
        );

        $this->assertSame(1, $code);
        $this->assertStringContainsString('a warning from check', $output);
        $this->assertSame('1', $this->read('api/VERSION'));
        $logs = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->home(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_starts_with($file->getFilename(), 'error_log')) {
                $logs[] = $file->getPathname();
            }
        }
        $this->assertSame([], $logs);
    }

    public function testOverSshOnlyTheThreeActionsAreAccepted(): void
    {
        foreach (['', 'install; rm -rf ~', 'rollback --code=/', 'sh', 'INSTALL'] as $command) {
            [$code, $output] = $this->runInstaller(['--ssh'], null, $command);
            $this->assertSame(2, $code, $command);
            $this->assertStringContainsString('Unknown action', $output);
        }
        $this->assertSame('1', $this->read('api/VERSION'));

        [$code, $output] = $this->runInstaller(['--ssh'], $this->bundle(2), 'install');
        $this->assertSame(0, $code, $output);
        $this->assertSame('2', $this->read('api/VERSION'), 'the archive comes on standard input');
        $this->assertSame(0, $this->runInstaller(['--ssh'], null, 'rollback')[0]);
        $this->assertSame('1', $this->read('api/VERSION'));
    }

    /**
     * On the server the installer runs from the live code's vendor/, under the restricted key, so the swap renames
     * the folder it runs from. Linux allows that; Windows does not rename a folder while a file in it is open.
     */
    public function testItRunsFromInsideTheCodeItReplaces(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows does not rename the folder a running script is in.');
        }
        $script = 'api/vendor/mj-zana/console/bin/release-install.php';
        mkdir(dirname("{$this->home()}/{$script}"), 0777, true);
        copy(self::SCRIPT, "{$this->home()}/{$script}");
        $inside = "{$this->home()}/{$script}";

        [$code, $output] = $this->runInstaller(['--ssh'], $this->bundle(2, [$script => (string) file_get_contents(self::SCRIPT)]), 'install', $inside);
        $this->assertSame(0, $code, $output);
        $this->assertSame('2', $this->read('api/VERSION'));
        $this->assertSame('every developer', $this->read('api/var/app.sqlite'));
        $this->assertStringContainsString('Installed abc123', $output);

        [$code, $output] = $this->runInstaller(['--ssh'], null, 'rollback', $inside);
        $this->assertSame(0, $code, $output);
        $this->assertSame('1', $this->read('api/VERSION'), 'the rollback runs from inside the live code too');
        $this->assertSame('every developer', $this->read('api/var/app.sqlite'));

        [$code, $output] = $this->runInstaller(['--ssh'], $this->bundle(3, [$script => (string) file_get_contents(self::SCRIPT), 'api/FAIL_CHECK' => '1']), 'install', $inside);
        $this->assertSame(1, $code, $output);
        $this->assertSame('1', $this->read('api/VERSION'), 'and so does the automatic rollback');
    }

    public function testOneInstallAtATime(): void
    {
        mkdir("{$this->home()}/.zana-release/api", 0777, true);
        $lock = fopen("{$this->home()}/.zana-release/api/lock", 'c');
        $this->assertNotFalse($lock);
        flock($lock, LOCK_EX);
        try {
            [$code, $output] = $this->install($this->bundle(2));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Another install or rollback is running', $output);
        $this->assertSame('1', $this->read('api/VERSION'));
    }

    public function testRemovingAReleaseNeverFollowsALink(): void
    {
        mkdir("{$this->root}/outside");
        file_put_contents("{$this->root}/outside/keep.txt", 'precious');
        $this->assertSame(0, $this->install($this->bundle(2))[0]);
        // A link inside the kept previous release, to a folder outside it.
        $link = "{$this->home()}/.zana-release/api/previous/linked";
        if (PHP_OS_FAMILY === 'Windows') {
            exec('mklink /J ' . escapeshellarg(str_replace('/', '\\', $link)) . ' ' . escapeshellarg(str_replace('/', '\\', "{$this->root}/outside")), $out, $status);
        } else {
            $status = symlink("{$this->root}/outside", $link) ? 0 : 1;
        }
        $this->assertSame(0, $status, 'the link is made');
        $this->assertFileExists("{$link}/keep.txt");

        $this->assertSame(0, $this->install($this->bundle(3))[0], 'removes the old previous release');

        $this->assertSame('precious', file_get_contents("{$this->root}/outside/keep.txt"));
        $this->assertSame('2', $this->read('.zana-release/api/previous/VERSION'));
    }

    public function testAnApplicationWithoutDatabaseIsNotMigrated(): void
    {
        [$code, $output] = $this->install($this->bundle(2, ['api/NO_MIGRATE' => '1']));

        $this->assertSame(0, $code, $output);
        $this->assertSame(['2 list --raw', '2 cache:warm --no-interaction', '2 check --no-interaction'], $this->calls());
    }

    public function file(string $name, string $content): string
    {
        file_put_contents("{$this->root}/{$name}", $content);

        return "{$this->root}/{$name}";
    }

    /**
     * @param list<string> $options
     * @return array{0: int, 1: string}
     */
    private function install(string $archive, array $options = []): array
    {
        return $this->runInstaller(['install', "--archive={$archive}", ...$options]);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     * @return array{0: int, 1: string}
     */
    private function runInstaller(array $arguments, ?string $stdin = null, ?string $sshCommand = null, string $script = self::SCRIPT, array $environment = []): array
    {
        $command = [PHP_BINARY, $script, ...$arguments, "--code={$this->home()}/api", "--public={$this->home()}/public_html"];
        $environment = [...getenv(), ...$environment];
        if ($sshCommand !== null) {
            $environment['SSH_ORIGINAL_COMMAND'] = $sshCommand;
        }
        $process = proc_open($command, [0 => $stdin === null ? ['pipe', 'r'] : ['file', $stdin, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root, $environment);
        $this->assertIsResource($process);
        if ($stdin === null) {
            fclose($pipes[0]);
        }
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
