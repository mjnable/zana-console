<?php

declare(strict_types=1);

namespace Zana\Console\Tests;

use PHPUnit\Framework\Attributes\After;

/**
 * A fake application on a fake server, for release-install.php and release-fetch.php: release 1 live under home/,
 * and archives of later releases whose bin/console records what it is asked and fails on demand.
 */
trait ReleaseFixtures
{
    private string $root = '';

    protected function setUp(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            self::markTestSkipped('ext-zip is needed.');
        }
        $this->root = str_replace('\\', '/', sys_get_temp_dir()) . '/zana-install-' . bin2hex(random_bytes(4));
        mkdir("{$this->root}/home", 0777, true);
        $this->liveApplication();
    }

    #[After]
    public function cleanUp(): void
    {
        exec(PHP_OS_FAMILY === 'Windows' ? 'rmdir /s /q ' . escapeshellarg(str_replace('/', '\\', $this->root)) : 'rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * A release:build --bundle of the fake application.
     *
     * @param array<string, string> $extra Entries to add or replace
     * @param list<string> $without Entries to leave out
     */
    public function bundle(int $version, array $extra = [], array $without = [], ?string $link = null): string
    {
        $entries = [
            'release.json' => (string) json_encode(['commit' => 'abc123', 'built' => '2026-12-13 10:00:00 UTC', 'folder' => 'api']),
            'api/bin/console' => self::console(),
            'api/vendor/autoload.php' => '<?php',
            'api/VERSION' => (string) $version,
            'api/src/Page.php' => "<?php // version {$version}",
            'public_html/index.php' => "<?php const PROJECT_FOLDER = 'api';",
            'public_html/assets/site.css' => 'body { color: navy }',
            'public_html/assets/new.js' => 'new',
            ...$extra,
        ];
        $file = "{$this->root}/release-{$version}-" . bin2hex(random_bytes(3)) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::CREATE);
        $zip->addEmptyDir('api/var');
        foreach ($entries as $name => $content) {
            if (!in_array($name, $without, true)) {
                $zip->addFromString($name, $content);
            }
        }
        if ($link !== null) {
            $zip->addFromString($link, '/etc');
            $zip->setExternalAttributesName($link, \ZipArchive::OPSYS_UNIX, (0120777 << 16));
        }
        $zip->close();

        return $file;
    }

    private function home(): string
    {
        return "{$this->root}/home";
    }

    private function read(string $path): string
    {
        return (string) file_get_contents("{$this->home()}/{$path}");
    }

    /** @return list<string> What bin/console was asked, as "<version> <arguments>", across releases */
    private function calls(): array
    {
        $log = "{$this->home()}/api/var/console.log";

        return is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
    }

    /** Release 1, live: code, .env, data and caches in var/, and a document root with an uploaded photo. */
    private function liveApplication(): void
    {
        $files = [
            'api/bin/console' => self::console(),
            'api/vendor/autoload.php' => '<?php',
            'api/VERSION' => '1',
            'api/src/Page.php' => '<?php // version 1',
            'api/.env' => 'APP_ENV=production',
            'api/var/app.sqlite' => 'every developer',
            'api/var/cache/old-container.php' => '<?php // compiled by release 1',
            'public_html/index.php' => "<?php const PROJECT_FOLDER = 'api';",
            'public_html/assets/site.css' => 'body { color: teal }',
            'public_html/media/photo.jpg' => 'a photo',
        ];
        foreach ($files as $path => $content) {
            @mkdir(dirname("{$this->home()}/{$path}"), 0777, true);
            file_put_contents("{$this->home()}/{$path}", $content);
        }
    }

    /**
     * A bin/console that records each call in var/console.log, prefixed with its release's VERSION, and fails
     * check when the release holds FAIL_CHECK (with a PHP warning first when it holds WARN_CHECK), and has no migrate
 * when it holds NO_MIGRATE.
     */
    private static function console(): string
    {
        return <<<'PHP'
            <?php
            $root = dirname(__DIR__);
            $version = trim((string) file_get_contents("{$root}/VERSION"));
            $arguments = array_values(array_filter(array_slice($argv, 1), static fn (string $a): bool => $a !== '--no-ansi'));
            @mkdir("{$root}/var", 0777, true);
            file_put_contents("{$root}/var/console.log", $version . ' ' . implode(' ', $arguments) . "\n", FILE_APPEND);
            switch ($arguments[0] ?? '') {
                case 'list':
                    echo is_file("{$root}/NO_MIGRATE") ? "about    Shows the application\ncheck    Checks\n" : "about    Shows the application\nmigrate  Runs the migrations\ncheck    Checks\n";
                    exit(0);
                case 'migrate':
                    echo "\n * 2026_12_13_add_column\n\n [OK] Ran 1 migration.\n";
                    exit(0);
                case 'cache:warm':
                    @mkdir("{$root}/var/cache", 0777, true);
                    touch("{$root}/var/cache/warm-{$version}");
                    exit(0);
                case 'check':
                    if (is_file("{$root}/WARN_CHECK")) {
                        trigger_error('a warning from check', E_USER_WARNING);
                    }
                    exit(is_file("{$root}/FAIL_CHECK") ? 1 : 0);
            }
            exit(1);
            PHP;
    }

    /** @return array<string, string> Every file under home/ but the installer's own folder, with its content */
    private function snapshot(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->home(), \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            assert($file instanceof \SplFileInfo);
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($this->home()) + 1));
            if ($file->isFile() && !str_starts_with($relative, '.zana-release/')) {
                $files[$relative] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }
}
