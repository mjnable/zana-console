<?php

declare(strict_types=1);

/*
 * Installs a release built by `release:build --bundle` on a shared host, and takes it back (FE-89, ADR-038).
 *
 *   php release-install.php install  --code=/home/me/api --public=/home/me/public_html [--archive=release.zip]
 *   php release-install.php rollback --code=/home/me/api --public=/home/me/public_html
 *   php release-install.php status   --code=/home/me/api --public=/home/me/public_html
 *
 * Options: --php=<path> (the PHP that runs bin/console, default this one), --check-url=<url> (a page that must not
 * answer 5xx once the release is live), --max-bytes=<n> (the largest archive accepted, default 300 MB), and --ssh:
 * the action is then read from SSH_ORIGINAL_COMMAND, which must be exactly install, rollback or status, and the
 * archive from standard input. That is how an SSH key restricted to this script (command="…" in authorized_keys)
 * deploys from a CI workflow and can do nothing else.
 *
 * Install, in order; nothing live changes before step 5:
 *  1. The archive is read (from standard input with --archive=- or --ssh), within --max-bytes.
 *  2. Every entry is checked: only <code folder>/…, public_html/… and release.json, no absolute path, no "..", and
 *     the uncompressed total within ten times --max-bytes. It must hold bin/console, vendor/autoload.php and
 *     public_html/index.php.
 *  3. It is unpacked into a staging folder beside the code, in .zana-release/<code folder>/.
 *  4. The live code must hold nothing at its top level that the new release lacks, other than .env, var/ and a
 *     plain file named error_log: anything else would be left behind in the previous release, so the install stops
 *     and names it. error_log, which PHP on cPanel hosts writes into the folder a script ran in, is moved into
 *     var/log/ just before the swap, so it travels with var/, and the output says so.
 *  5. The swap, three renames: the live var/ moves into the new code (data, sessions, logs, storage: never copied,
 *     never shipped by release:build), the live code becomes the previous release, the new code becomes live.
 *     .env is copied, so the previous release keeps its own.
 *  6. The files of public_html are copied over the document root; those they replace are kept for a rollback.
 *     Files the release no longer has stay (uploaded media are never touched).
 *  7. The stale compiled caches are removed, then bin/console migrate (when the application has it), cache:warm and
 *     check run, and --check-url is asked for.
 *  8. If any of 7 fails, the previous release goes back, automatically: the same three renames in reverse, the
 *     replaced public files restored, cache:warm run again. Migrations that ran are not undone: they are listed.
 *
 * One install or rollback runs at a time (a lock). The previous release is kept until the next install, so
 * `rollback` can bring it back by hand, and running it twice returns to the new one. Folders are removed without
 * ever following a link or a junction into what it points at.
 *
 * This file uses nothing but PHP and ext-zip, and loads no other file: PHP has compiled all of it before the swap
 * renames the folder it lives in, so the swap cannot leave it running half old, half new code.
 */

const ZANA_RELEASE_ACTIONS = ['install', 'rollback', 'status'];

final class ZanaReleaseFailure extends RuntimeException
{
}

final class ZanaReleaseInstaller
{
    private string $folder;
    private string $work;
    private string $stage;
    private string $previous;
    private string $failed;
    private string $backup;

    /** @var resource|null */
    private $lock = null;

    /** @var list<string> Lines of `migrate` that name a migration it ran */
    private array $migrated = [];

    public function __construct(
        private readonly string $code,
        private readonly string $public,
        private readonly string $php,
        private readonly ?string $checkUrl,
        private readonly int $maxBytes,
    ) {
        $this->folder = basename($code);
        $this->work = dirname($code) . '/.zana-release/' . $this->folder;
        $this->stage = "{$this->work}/stage";
        $this->previous = "{$this->work}/previous";
        $this->failed = "{$this->work}/failed";
        $this->backup = "{$this->work}/public-backup";
    }

    public function __destruct()
    {
        if (is_resource($this->lock)) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
        }
    }

    /** @param resource $input */
    public function install($input): void
    {
        $this->prepare();
        $upload = "{$this->work}/upload.zip";
        $this->receive($input, $upload);
        $release = $this->inspect($upload);
        $this->say('Archive accepted: ' . ($release['commit'] ?? 'no release.json') . '.');

        self::remove($this->stage);
        self::makeDirectory($this->stage);
        $zip = new ZipArchive();
        if ($zip->open($upload) !== true || !$zip->extractTo($this->stage)) {
            throw new ZanaReleaseFailure('The archive cannot be unpacked.');
        }
        $zip->close();
        @unlink($upload);

        $new = "{$this->stage}/{$this->folder}";
        $this->guard($new);
        if (is_dir("{$new}/var")) {
            if (self::entries("{$new}/var") !== []) {
                throw new ZanaReleaseFailure('The release has files in var/: release:build never ships any. Nothing was changed.');
            }
            rmdir("{$new}/var");
        }
        if (is_file("{$this->code}/.env") && !self::copyPrivately("{$this->code}/.env", "{$new}/.env")) {
            throw new ZanaReleaseFailure('.env cannot be copied into the new release. Nothing was changed.');
        }
        if (!is_file("{$new}/.env")) {
            throw new ZanaReleaseFailure("{$this->code}/.env is missing: the application would start without its configuration. Nothing was changed.");
        }
        $publicFiles = self::files("{$this->stage}/public_html");

        $this->setAsideErrorLog();
        $this->say('Swapping the code.');
        self::remove($this->previous);
        self::remove($this->failed);
        $this->swap($this->code, $new, $this->previous);
        try {
            $this->say('Copying ' . count($publicFiles) . ' public file(s) into ' . $this->public . '.');
            $this->publish("{$this->stage}/public_html", $publicFiles);
            $this->start($release);
        } catch (ZanaReleaseFailure $e) {
            $this->say('FAILED: ' . $e->getMessage());
            $this->say('Putting the previous release back.');
            $this->restore($this->failed);
            throw new ZanaReleaseFailure('The release was not installed; the previous one is live again.' . $this->migrationNote());
        }
        self::remove($this->stage);
        file_put_contents("{$this->work}/current.json", json_encode(['installed' => gmdate('c'), 'release' => $release, 'top' => self::entries($this->code)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->say('Installed' . (isset($release['commit']) ? " {$release['commit']}" : '') . '. The previous release is kept for `rollback`.');
    }

    public function rollback(): void
    {
        $this->prepare();
        if (!is_dir($this->previous)) {
            throw new ZanaReleaseFailure('There is no previous release to go back to.');
        }
        $this->say('Putting the previous release back.');
        self::remove($this->failed);
        $this->restore($this->failed);
        // The release just taken off becomes the previous one, so a second rollback returns to it.
        rename($this->failed, $this->previous);
        file_put_contents("{$this->work}/current.json", json_encode(['installed' => gmdate('c'), 'release' => ['commit' => 'rolled back'], 'top' => self::entries($this->code)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->say('The previous release is live. Run rollback again to return to the one before.' . $this->migrationNote());
    }

    public function status(): void
    {
        $current = is_file("{$this->work}/current.json") ? json_decode((string) file_get_contents("{$this->work}/current.json"), true) : null;
        $this->say('Live: ' . $this->code . (is_array($current) ? ', installed ' . $current['installed'] . ' (' . ($current['release']['commit'] ?? 'no commit recorded') . ')' : ', not installed by this installer'));
        $this->say('Previous release: ' . (is_dir($this->previous) ? 'kept, rollback can bring it back' : 'none'));
    }

    private function prepare(): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new ZanaReleaseFailure('The zip extension (ext-zip) is needed.');
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $this->folder) !== 1 || !is_dir($this->code) || !is_file("{$this->code}/bin/console")) {
            throw new ZanaReleaseFailure("{$this->code} is not the folder of a Zana application.");
        }
        if (!is_dir($this->public) || self::inside($this->public, $this->code) || self::inside($this->code, $this->public)) {
            throw new ZanaReleaseFailure("{$this->public} is not a document root beside the code.");
        }
        self::makeDirectory($this->work);
        // The kept releases hold a copy of .env: only the account may read them.
        @chmod(dirname($this->work), 0700);
        @chmod($this->work, 0700);
        $lock = fopen("{$this->work}/lock", 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new ZanaReleaseFailure('Another install or rollback is running.');
        }
        $this->lock = $lock;
    }

    /** @param resource $input */
    private function receive($input, string $file): void
    {
        $out = fopen($file, 'w');
        if ($out === false) {
            throw new ZanaReleaseFailure("{$file} cannot be written.");
        }
        $size = 0;
        while (!feof($input)) {
            $chunk = fread($input, 1 << 16);
            if ($chunk === false) {
                break;
            }
            $size += strlen($chunk);
            if ($size > $this->maxBytes) {
                fclose($out);
                @unlink($file);
                throw new ZanaReleaseFailure("The archive is larger than {$this->maxBytes} bytes. Nothing was changed.");
            }
            fwrite($out, $chunk);
        }
        fclose($out);
        if ($size === 0) {
            @unlink($file);
            throw new ZanaReleaseFailure('No archive was received. Nothing was changed.');
        }
    }

    /** @return array<string, mixed> What release.json says, when the archive has one */
    private function inspect(string $file): array
    {
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CHECKCONS) !== true) {
            throw new ZanaReleaseFailure('The archive is not a valid zip file. Nothing was changed.');
        }
        $total = 0;
        $names = [];
        if ($zip->numFiles > 100_000) {
            throw new ZanaReleaseFailure('The archive holds ' . $zip->numFiles . ' entries, more than 100000. Nothing was changed.');
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $name = is_array($stat) ? (string) $stat['name'] : '';
            $total += is_array($stat) ? (int) $stat['size'] : 0;
            $segments = explode('/', rtrim($name, '/'));
            $allowed = $name === 'release.json' || in_array($segments[0], [$this->folder, 'public_html'], true);
            if ($name === '' || !$allowed || str_contains($name, '\\') || str_contains($name, "\0") || str_contains($name, ':')
                || in_array('..', $segments, true) || in_array('.', $segments, true) || in_array('', $segments, true)) {
                throw new ZanaReleaseFailure('The archive holds an entry it must not: ' . json_encode($name) . '. Nothing was changed.');
            }
            if ($zip->getExternalAttributesIndex($i, $system, $attributes) && $system === ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0xF000) === 0xA000) {
                throw new ZanaReleaseFailure('The archive holds a link: ' . json_encode($name) . '. Nothing was changed.');
            }
            if ($name === "{$this->folder}/.env" || str_starts_with($name, "{$this->folder}/.env/")) {
                throw new ZanaReleaseFailure('The archive holds a .env: release:build never ships one, and the live one is kept. Nothing was changed.');
            }
            $names[$name] = true;
        }
        if ($total > 10 * $this->maxBytes) {
            throw new ZanaReleaseFailure('The archive unpacks to more than ' . (10 * $this->maxBytes) . ' bytes. Nothing was changed.');
        }
        foreach (["{$this->folder}/bin/console", "{$this->folder}/vendor/autoload.php", 'public_html/index.php'] as $required) {
            if (!isset($names[$required])) {
                throw new ZanaReleaseFailure("The archive has no {$required}: is it a release:build --bundle for the folder {$this->folder}? Nothing was changed.");
            }
        }
        if (!str_contains((string) $zip->getFromName('public_html/index.php'), "const PROJECT_FOLDER = '{$this->folder}';")) {
            throw new ZanaReleaseFailure("public_html/index.php does not look for the code in {$this->folder}: build the release with --folder={$this->folder}. Nothing was changed.");
        }
        $release = [];
        if (isset($names['release.json'])) {
            $decoded = json_decode((string) $zip->getFromName('release.json'), true);
            $release = is_array($decoded) ? array_filter($decoded, static fn (mixed $v): bool => is_string($v) && preg_match('/^[\w .:+-]{1,80}$/', $v) === 1) : [];
        }
        $zip->close();

        return $release;
    }

    /**
     * What the live code holds at its top level must all be in the new release, or be .env or var/: anything else
     * would stay behind in the previous release, and be deleted with it at the next install.
     */
    private function guard(string $new): void
    {
        $known = is_file("{$this->work}/current.json") ? (json_decode((string) file_get_contents("{$this->work}/current.json"), true)['top'] ?? []) : [];
        $kept = ['.env', 'var', ...($this->hasErrorLog() ? ['error_log'] : [])];
        $left = array_values(array_diff(self::entries($this->code), self::entries($new), $kept, is_array($known) ? $known : []));
        if ($left !== []) {
            throw new ZanaReleaseFailure('The live code holds what the new release does not, and it would be left behind: ' . implode(', ', $left)
                . '. Move it out of ' . $this->code . ' (into var/ if it is data), or remove it. Nothing was changed.');
        }
    }

    /**
     * PHP on cPanel hosts writes error_log into the folder a script ran in. A plain file of that name at the top of
     * the live code moves into var/log/, which every install and rollback carries along; a link stays, and stops the
     * install in guard().
     */
    private function setAsideErrorLog(): void
    {
        if (!$this->hasErrorLog()) {
            return;
        }
        $folder = "{$this->code}/var/log";
        self::makeDirectory($folder);
        $base = 'error_log-' . gmdate('Ymd-His');
        $name = $base;
        for ($n = 2; file_exists("{$folder}/{$name}") || is_link("{$folder}/{$name}"); $n++) {
            $name = "{$base}-{$n}";
        }
        $size = (int) filesize("{$this->code}/error_log");
        self::move("{$this->code}/error_log", "{$folder}/{$name}");
        $this->say("Moved error_log ({$size} bytes) into var/log/{$name}: PHP wrote errors there, have a look at it.");
    }

    private function hasErrorLog(): bool
    {
        return is_file("{$this->code}/error_log") && !self::isLink("{$this->code}/error_log");
    }

    /** The three renames: var/ into the new code, live → $aside, new → live; undone if one fails. */
    private function swap(string $live, string $new, string $aside): void
    {
        $done = [];
        try {
            if (is_dir("{$live}/var")) {
                self::move("{$live}/var", "{$new}/var");
                $done[] = ["{$new}/var", "{$live}/var"];
            }
            self::move($live, $aside);
            $done[] = [$aside, $live];
            self::move($new, $live);
        } catch (ZanaReleaseFailure $e) {
            foreach (array_reverse($done) as [$from, $to]) {
                @rename($from, $to);
            }
            throw new ZanaReleaseFailure($e->getMessage() . ' The swap was undone: the live code has not changed.');
        }
    }

    /** @param list<string> $files */
    private function publish(string $from, array $files): void
    {
        self::remove($this->backup);
        self::makeDirectory($this->backup);
        $added = [];
        foreach ($files as $file) {
            $target = "{$this->public}/{$file}";
            if (is_file($target)) {
                self::makeDirectory(dirname("{$this->backup}/files/{$file}"));
                copy($target, "{$this->backup}/files/{$file}");
            } else {
                $added[] = $file;
            }
        }
        file_put_contents("{$this->backup}/added.json", json_encode($added));
        foreach ($files as $file) {
            self::makeDirectory(dirname("{$this->public}/{$file}"));
            $temporary = "{$this->public}/{$file}.zana-new";
            if (!copy("{$from}/{$file}", $temporary) || !rename($temporary, "{$this->public}/{$file}")) {
                @unlink($temporary);
                throw new ZanaReleaseFailure("{$this->public}/{$file} cannot be written.");
            }
        }
    }

    /** @param array<string, mixed> $release */
    private function start(array $release): void
    {
        $this->clearCache();
        if (preg_match('/^migrate\s/m', $this->console(['list', '--raw'], false)) === 1) {
            $this->say('Running the migrations.');
            $out = $this->console(['migrate', '--no-interaction']);
            $this->migrated = array_values(array_filter(array_map('trim', explode("\n", $out)), static fn (string $l): bool => str_starts_with($l, '* ')));
        }
        $this->say('Compiling the caches.');
        $this->console(['cache:warm', '--no-interaction']);
        $this->say('Running check.');
        $this->console(['check', '--no-interaction']);
        if ($this->checkUrl !== null) {
            $this->say("Asking {$this->checkUrl}.");
            $status = self::httpStatus($this->checkUrl);
            if ($status === 0 || $status >= 500) {
                throw new ZanaReleaseFailure("{$this->checkUrl} answered " . ($status === 0 ? 'nothing' : $status) . '.');
            }
            $this->say("It answered {$status}.");
        }
    }

    /** Puts the previous release back; the live one goes to $aside. Used by a failed install and by rollback. */
    private function restore(string $aside): void
    {
        $this->swap($this->code, $this->previous, $aside);
        $this->restorePublic();
        $this->clearCache();
        try {
            $this->console(['cache:warm', '--no-interaction']);
        } catch (ZanaReleaseFailure $e) {
            $this->say('cache:warm failed on the previous release too: ' . $e->getMessage());
        }
    }

    /**
     * Puts back the public files the last install replaced, and removes those it added. What they are now is kept
     * first, in the same form, so the next rollback can put it back in turn.
     */
    private function restorePublic(): void
    {
        if (!is_file("{$this->backup}/added.json")) {
            return;
        }
        $added = array_values(array_filter((array) json_decode((string) file_get_contents("{$this->backup}/added.json"), true), static fn (mixed $f): bool => is_string($f) && $f !== '' && !str_contains($f, '..')));
        $kept = self::files("{$this->backup}/files");
        $next = "{$this->work}/public-backup-next";
        self::remove($next);
        self::makeDirectory("{$next}/files");
        $nextAdded = [];
        foreach ([...$kept, ...$added] as $file) {
            if (is_file("{$this->public}/{$file}")) {
                self::makeDirectory(dirname("{$next}/files/{$file}"));
                copy("{$this->public}/{$file}", "{$next}/files/{$file}");
            } else {
                $nextAdded[] = $file;
            }
        }
        file_put_contents("{$next}/added.json", json_encode($nextAdded));
        foreach ($added as $file) {
            @unlink("{$this->public}/{$file}");
        }
        foreach ($kept as $file) {
            self::makeDirectory(dirname("{$this->public}/{$file}"));
            copy("{$this->backup}/files/{$file}", "{$this->public}/{$file}");
        }
        self::remove($this->backup);
        self::move($next, $this->backup);
    }

    private function clearCache(): void
    {
        if (is_dir("{$this->code}/var/cache")) {
            $stale = "{$this->work}/stale-cache";
            self::remove($stale);
            if (@rename("{$this->code}/var/cache", $stale)) {
                self::remove($stale);
            } else {
                self::remove("{$this->code}/var/cache");
            }
        }
    }

    private function migrationNote(): string
    {
        return $this->migrated === [] ? '' : ' These migrations ran and were not undone: ' . implode('; ', $this->migrated) . '.';
    }

    /** @param list<string> $arguments */
    private function console(array $arguments, bool $show = true): string
    {
        // PHP's own errors go to the output, which reaches the cron mail, and not into an error_log file.
        $command = [$this->php, '-d', 'log_errors=0', '-d', 'display_errors=stderr', '-d', 'html_errors=0', "{$this->code}/bin/console", ...$arguments, '--no-ansi'];
        $log = (string) tempnam($this->work, 'out');
        $writer = fopen($log, 'w');
        // One handle for stdout and stderr, so the output stays in order and nothing can fill up.
        $process = $writer === false ? false : proc_open($command, [0 => ['pipe', 'r'], 1 => $writer, 2 => $writer], $pipes, $this->code);
        if (is_resource($writer)) {
            fclose($writer);
        }
        if (!is_resource($process)) {
            throw new ZanaReleaseFailure('bin/console cannot be started with ' . $this->php . '.');
        }
        fclose($pipes[0]);
        $started = time();
        while (($status = proc_get_status($process))['running']) {
            if (time() - $started > 600) {
                proc_terminate($process);
                throw new ZanaReleaseFailure('bin/console ' . $arguments[0] . ' did not finish within 600 seconds.');
            }
            usleep(100_000);
        }
        proc_close($process);
        $output = (string) file_get_contents($log);
        @unlink($log);
        if ($show && trim($output) !== '') {
            fwrite(STDOUT, preg_replace('/^/m', '    ', rtrim($output)) . "\n");
        }
        if ($status['exitcode'] !== 0) {
            throw new ZanaReleaseFailure('bin/console ' . $arguments[0] . ' failed (exit code ' . $status['exitcode'] . ').');
        }

        return $output;
    }

    private static function httpStatus(string $url): int
    {
        $context = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0, 'header' => "User-Agent: zana-release-install\r\n"]]);
        $body = @file_get_contents($url, false, $context, 0, 1);
        $line = $body === false ? null : (http_get_last_response_headers()[0] ?? null);

        return is_string($line) && preg_match('#^HTTP/\S+ (\d{3})#', $line, $m) === 1 ? (int) $m[1] : 0;
    }

    private function say(string $line): void
    {
        fwrite(STDOUT, '[' . gmdate('H:i:s') . "] {$line}\n");
    }

    private static function move(string $from, string $to): void
    {
        if (!@rename($from, $to)) {
            throw new ZanaReleaseFailure("{$from} cannot be renamed to {$to}.");
        }
    }

    /** Copies a file with the permissions of the original, never wider: a .env readable by its owner only stays so. */
    private static function copyPrivately(string $from, string $to): bool
    {
        $mode = @fileperms($from);
        $previous = umask(0077);
        try {
            $copied = @copy($from, $to);
        } finally {
            umask($previous);
        }
        if ($copied && $mode !== false) {
            @chmod($to, $mode & 0777);
        }

        return $copied;
    }

    private static function makeDirectory(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0755, true) && !is_dir($path)) {
            throw new ZanaReleaseFailure("{$path} cannot be created.");
        }
    }

    private static function inside(string $path, string $folder): bool
    {
        $path = rtrim(str_replace('\\', '/', (string) (realpath($path) ?: $path)), '/') . '/';
        $folder = rtrim(str_replace('\\', '/', (string) (realpath($folder) ?: $folder)), '/') . '/';

        return str_starts_with(strtolower($path), strtolower($folder));
    }

    /** @return list<string> The names in a folder, links included, nothing followed */
    private static function entries(string $folder): array
    {
        return is_dir($folder) ? array_values(array_diff(scandir($folder) ?: [], ['.', '..'])) : [];
    }

    /** @return list<string> Every file under a folder, relative, without going through a link */
    private static function files(string $folder, string $prefix = ''): array
    {
        $files = [];
        foreach (self::entries($folder) as $name) {
            $path = "{$folder}/{$name}";
            if (self::isLink($path)) {
                continue;
            }
            is_dir($path) ? array_push($files, ...self::files($path, "{$prefix}{$name}/")) : $files[] = "{$prefix}{$name}";
        }

        return $files;
    }

    /** Deletes a file or a folder; a link or a junction is removed, never followed. */
    private static function remove(string $path): void
    {
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        if (self::isLink($path) || !is_dir($path)) {
            if (!@unlink($path)) {
                @rmdir($path);
            }

            return;
        }
        foreach (self::entries($path) as $name) {
            self::remove("{$path}/{$name}");
        }
        @rmdir($path);
    }

    /**
     * On Windows is_link() is false for a junction, so the real path decides: an entry that is not where its
     * parent says is a link. In doubt the answer is yes, which can only leave something behind.
     */
    private static function isLink(string $path): bool
    {
        clearstatcache(true, $path);
        $real = realpath($path);
        $parent = realpath(dirname($path));
        if (is_link($path) || $real === false || $parent === false) {
            return true;
        }
        $expected = rtrim($parent, '/\\') . DIRECTORY_SEPARATOR . basename($path);

        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($real, $expected) !== 0 : $real !== $expected;
    }
}

/** @param list<string> $argv */
function zana_release_main(array $argv): int
{
    $options = [];
    $positional = [];
    foreach (array_slice($argv, 1) as $argument) {
        if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $argument, $m) === 1) {
            $options[$m[1]] = $m[2] ?? true;
        } else {
            $positional[] = $argument;
        }
    }
    $ssh = isset($options['ssh']);
    $action = $ssh ? trim((string) getenv('SSH_ORIGINAL_COMMAND')) : ($positional[0] ?? '');
    if (!in_array($action, ZANA_RELEASE_ACTIONS, true)) {
        fwrite(STDERR, 'Unknown action ' . json_encode(substr($action, 0, 80)) . ': use ' . implode(', ', ZANA_RELEASE_ACTIONS) . ".\n");

        return 2;
    }
    foreach (['code', 'public'] as $required) {
        if (!is_string($options[$required] ?? null) || $options[$required] === '') {
            fwrite(STDERR, "--{$required}=<folder> is needed.\n");

            return 2;
        }
    }
    $normalise = static fn (string $path): string => rtrim(str_replace('\\', '/', $path), '/');
    $installer = new ZanaReleaseInstaller(
        $normalise((string) $options['code']),
        $normalise((string) $options['public']),
        is_string($options['php'] ?? null) ? $options['php'] : PHP_BINARY,
        is_string($options['check-url'] ?? null) ? $options['check-url'] : null,
        is_string($options['max-bytes'] ?? null) && ctype_digit($options['max-bytes']) ? (int) $options['max-bytes'] : 300 * 1024 * 1024,
    );
    try {
        match ($action) {
            'install' => (static function () use ($installer, $options, $ssh): void {
                $archive = $ssh ? '-' : (is_string($options['archive'] ?? null) ? $options['archive'] : '-');
                $input = $archive === '-' ? STDIN : @fopen($archive, 'r');
                if ($input === false) {
                    throw new ZanaReleaseFailure("{$archive} cannot be read.");
                }
                $installer->install($input);
            })(),
            'rollback' => $installer->rollback(),
            'status' => $installer->status(),
        };
    } catch (ZanaReleaseFailure $e) {
        fwrite(STDOUT, 'ERROR: ' . $e->getMessage() . "\n");

        return 1;
    }

    return 0;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(zana_release_main($_SERVER['argv']));
}
