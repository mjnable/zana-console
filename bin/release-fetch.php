<?php

declare(strict_types=1);

/*
 * Fetches the newest release a CI workflow published on GitHub, and installs it with release-install.php (FE-89,
 * ADR-038 amendment). For hosts whose SSH is closed to CI: a cron job runs this every minute, so nothing connects
 * to the server; the server asks GitHub.
 *
 *   php release-fetch.php --repository=owner/name --token-file=/home/me/.zana-token-api
 *                         --code=/home/me/api --public=/home/me/public_html [--check-url=<url>] [--php=<path>]
 *                         [--max-bytes=<n>] [--tag-prefix=deploy-]
 *
 * Each run, in order:
 *  1. Another run still busy: this one stops, quietly.
 *  2. The token is read from --token-file: a fine-grained token that can read that one repository's contents. The
 *     file must be readable by its owner only.
 *  3. GitHub's list of releases is asked, with the ETag of the last answer: unchanged, the run stops, quietly.
 *  4. The newest published release whose tag starts with --tag-prefix and that holds a release.zip asset is the
 *     candidate. Already handled (installed, or failed: a failed release is never tried again), the run stops.
 *  5. The asset is downloaded: GitHub answers with a redirect to its storage, which is followed without the token.
 *     Within --max-bytes, into .zana-release/<code folder>/, readable by its owner only.
 *  6. Its SHA-256 must be the digest GitHub lists for the asset; without one, it is refused.
 *  7. release-install.php, beside this file, installs it: every check, the swap, migrate, cache:warm, check, the
 *     --check-url, and the automatic rollback are its own (see that file).
 *  8. What happened is kept in .zana-release/<code folder>/fetch.json, and the download is deleted.
 *
 * Quiet when there is nothing to do, so cron sends mail only for an install or a failure. Exit 0 when nothing
 * failed, 1 otherwise. The token is never printed and never sent anywhere but the GitHub API.
 */

final class ZanaFetchFailure extends RuntimeException
{
    /** @param bool $final Refused for good: the release is not tried again (a wrong digest, too large, a failed install) */
    public function __construct(string $message, public readonly bool $final = false)
    {
        parent::__construct($message);
    }
}

final class ZanaReleaseFetcher
{
    private string $folder;
    private string $work;

    /** @var resource|null */
    private $lock = null;

    public function __construct(
        private readonly string $repository,
        private readonly string $tokenFile,
        private readonly string $code,
        private readonly string $public,
        private readonly string $api,
        private readonly string $tagPrefix,
        private readonly int $maxBytes,
        /** @var list<string> */
        private readonly array $installerOptions,
    ) {
        if (preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repository) !== 1) {
            throw new ZanaFetchFailure('--repository must be owner/name.');
        }
        if (preg_match('/^[A-Za-z0-9_.-]+$/', $tagPrefix) !== 1) {
            throw new ZanaFetchFailure('--tag-prefix may hold letters, digits, ".", "_" and "-" only.');
        }
        if ($api !== 'https://api.github.com') {
            self::assertSafeUrl($api, 'The API address');
            if (str_starts_with($api, 'https://')) {
                throw new ZanaFetchFailure('The API address is https://api.github.com.');
            }
        }
        $this->folder = basename($code);
        $this->work = dirname($code) . "/.zana-release/{$this->folder}";
    }

    public function __destruct()
    {
        if ($this->lock !== null) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
        }
    }

    /** @return bool Whether a release was installed or failed, so the caller knows there is something to say */
    public function run(): bool
    {
        if (!is_dir($this->work) && !@mkdir($this->work, 0700, true) && !is_dir($this->work)) {
            throw new ZanaFetchFailure("{$this->work} cannot be made.");
        }
        @chmod($this->work, 0700);
        $lock = fopen("{$this->work}/fetch.lock", 'c');
        if ($lock === false) {
            throw new ZanaFetchFailure("{$this->work}/fetch.lock cannot be opened.");
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return false;
        }
        $this->lock = $lock;

        $token = $this->token();
        $state = $this->state();
        [$status, $headers, $body] = $this->request(
            "{$this->api}/repos/{$this->repository}/releases?per_page=20",
            ['Accept: application/vnd.github+json', "Authorization: Bearer {$token}", ...(is_string($state['etag'] ?? null) ? ['If-None-Match: ' . $state['etag']] : [])],
        );
        if ($status === 304) {
            return false;
        }
        if ($status !== 200) {
            throw new ZanaFetchFailure("GitHub answered {$status} for the releases of {$this->repository}" . ($status === 401 || $status === 404 ? ': check that the token is valid and can read this repository.' : '.'));
        }
        $releases = json_decode($body, true);
        if (!is_array($releases)) {
            throw new ZanaFetchFailure('GitHub\'s list of releases is not JSON.');
        }
        $candidate = $this->candidate($releases);
        $etag = self::header($headers, 'etag');
        if ($candidate === null || $candidate['tag'] === ($state['tag'] ?? null)) {
            $this->save(['etag' => $etag] + $state, false);

            return false;
        }

        $this->say("Release {$candidate['tag']} found.");
        $archive = "{$this->work}/download.zip";
        try {
            $this->download($candidate['asset'], $token, $archive);
            $actual = hash_file('sha256', $archive);
            if ($candidate['digest'] === null || !hash_equals($candidate['digest'], (string) $actual)) {
                throw new ZanaFetchFailure("{$candidate['tag']}'s release.zip " . ($candidate['digest'] === null ? 'has no digest on GitHub' : 'does not match its digest on GitHub') . ': it was not installed, and will not be tried again.', true);
            }
            $code = $this->install($archive);
        } catch (ZanaFetchFailure $e) {
            if ($e->final) {
                $this->save(['etag' => $etag, 'tag' => $candidate['tag'], 'result' => 'refused', 'at' => gmdate('c')]);
            }
            throw $e;
        } finally {
            @unlink($archive);
        }
        $this->save(['etag' => $etag, 'tag' => $candidate['tag'], 'result' => $code === 0 ? 'installed' : 'failed', 'at' => gmdate('c')]);
        if ($code !== 0) {
            throw new ZanaFetchFailure("{$candidate['tag']} was not installed; it will not be tried again. Push a fix to publish a new release.", true);
        }

        return true;
    }

    private function token(): string
    {
        if (!is_file($this->tokenFile)) {
            throw new ZanaFetchFailure("{$this->tokenFile} does not exist.");
        }
        if (DIRECTORY_SEPARATOR === '/' && ((int) fileperms($this->tokenFile) & 0077) !== 0) {
            throw new ZanaFetchFailure("{$this->tokenFile} can be read by others: chmod 600 it.");
        }
        $token = trim((string) file_get_contents($this->tokenFile));
        if (preg_match('/^[A-Za-z0-9_]{20,255}$/', $token) !== 1) {
            throw new ZanaFetchFailure("{$this->tokenFile} does not hold a GitHub token.");
        }

        return $token;
    }

    /**
     * @param array<mixed> $releases
     * @return array{tag: string, asset: int, digest: string|null}|null The newest published release for this site
     */
    private function candidate(array $releases): ?array
    {
        $best = null;
        foreach ($releases as $release) {
            if (!is_array($release) || ($release['draft'] ?? true) !== false || !is_string($release['tag_name'] ?? null)
                || !str_starts_with($release['tag_name'], $this->tagPrefix) || preg_match('/^[A-Za-z0-9._-]{1,100}$/', $release['tag_name']) !== 1 || !is_string($release['published_at'] ?? null)) {
                continue;
            }
            foreach (is_array($release['assets'] ?? null) ? $release['assets'] : [] as $asset) {
                if (is_array($asset) && ($asset['name'] ?? null) === 'release.zip' && is_int($asset['id'] ?? null) && ($asset['state'] ?? 'uploaded') === 'uploaded') {
                    $digest = is_string($asset['digest'] ?? null) && preg_match('/^sha256:([0-9a-f]{64})$/', $asset['digest'], $m) === 1 ? $m[1] : null;
                    if ($best === null || strcmp($release['published_at'], $best['published']) > 0) {
                        $best = ['tag' => $release['tag_name'], 'asset' => $asset['id'], 'digest' => $digest, 'published' => $release['published_at']];
                    }
                }
            }
        }

        return $best === null ? null : ['tag' => $best['tag'], 'asset' => $best['asset'], 'digest' => $best['digest']];
    }

    private function download(int $asset, string $token, string $file): void
    {
        [$status, $headers] = $this->request("{$this->api}/repos/{$this->repository}/releases/assets/{$asset}", ['Accept: application/octet-stream', "Authorization: Bearer {$token}"], $file);
        if (in_array($status, [301, 302, 303, 307, 308], true)) {
            $location = self::header($headers, 'location');
            if ($location === null) {
                throw new ZanaFetchFailure('GitHub redirected the download nowhere.');
            }
            self::assertSafeUrl($location, 'The download address');
            [$status] = $this->request($location, ['Accept: application/octet-stream'], $file);
        }
        if ($status !== 200) {
            throw new ZanaFetchFailure("The download of release.zip answered {$status}.");
        }
    }

    private function install(string $archive): int
    {
        $command = [PHP_BINARY, __DIR__ . '/release-install.php', 'install', "--archive={$archive}", "--code={$this->code}", "--public={$this->public}", "--max-bytes={$this->maxBytes}", ...$this->installerOptions];
        $process = proc_open($command, [0 => ['file', DIRECTORY_SEPARATOR === '/' ? '/dev/null' : 'NUL', 'r'], 1 => STDOUT, 2 => STDOUT], $pipes, dirname($this->code));
        if (!is_resource($process)) {
            throw new ZanaFetchFailure('release-install.php cannot be started.');
        }

        return proc_close($process);
    }

    /**
     * @param list<string> $headers
     * @return array{0: int, 1: list<string>, 2: string} The status, the response headers, and the body unless saved
     */
    private function request(string $url, array $headers, ?string $saveTo = null): array
    {
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => [...$headers, 'User-Agent: zana-release-fetch', 'X-GitHub-Api-Version: 2022-11-28'],
            'follow_location' => 0,
            'ignore_errors' => true,
            'timeout' => 60,
        ], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $stream = @fopen($url, 'r', false, $context);
        if ($stream === false) {
            throw new ZanaFetchFailure('No answer from ' . (string) parse_url($url, PHP_URL_HOST) . '.');
        }
        try {
            $response = http_get_last_response_headers() ?? [];
            $status = preg_match('#^HTTP/\S+\s+(\d{3})#', $response[0] ?? '', $m) === 1 ? (int) $m[1] : 0;
            if ($saveTo !== null && $status === 200) {
                $old = umask(0077);
                $out = fopen($saveTo, 'w');
                umask($old);
                if ($out === false) {
                    throw new ZanaFetchFailure("{$saveTo} cannot be written.");
                }
                $copied = stream_copy_to_stream($stream, $out, $this->maxBytes + 1);
                fclose($out);
                if ($copied === false || $copied > $this->maxBytes) {
                    throw new ZanaFetchFailure("release.zip is larger than {$this->maxBytes} bytes: it was not installed, and will not be tried again.", true);
                }

                return [$status, $response, ''];
            }
            $body = stream_get_contents($stream, 5 * 1024 * 1024);

            return [$status, $response, (string) $body];
        } finally {
            fclose($stream);
        }
    }

    /** @param list<string> $headers */
    private static function header(array $headers, string $name): ?string
    {
        $found = null;
        foreach ($headers as $line) {
            if (stripos($line, "{$name}:") === 0) {
                $found = trim(substr($line, strlen($name) + 1));
            }
        }

        return $found;
    }

    /** HTTPS only, but for this machine (the tests). */
    private static function assertSafeUrl(string $url, string $what): void
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || ($scheme !== 'https' && !($scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost'], true)))) {
            throw new ZanaFetchFailure("{$what} must use HTTPS.");
        }
    }

    /** Whether this failure should be said: a new one, a final one, or the same one an hour later. */
    public function shouldReport(ZanaFetchFailure $e): bool
    {
        if ($e->final) {
            return true;
        }
        $state = $this->state();
        $same = ($state['error'] ?? null) === $e->getMessage() && is_int($state['error_said'] ?? null) && time() - $state['error_said'] < 3600;
        if (!$same && is_dir($this->work)) {
            $this->save(['error' => $e->getMessage(), 'error_said' => time()] + $state, true);
        }

        return !$same;
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $state = is_file("{$this->work}/fetch.json") ? json_decode((string) file_get_contents("{$this->work}/fetch.json"), true) : null;

        return is_array($state) ? $state : [];
    }

    /**
     * @param array<string, mixed> $state
     * @param bool $keepError Whether the remembered failure stays: a run that got through forgets it
     */
    private function save(array $state, bool $keepError = false): void
    {
        if (!$keepError) {
            unset($state['error'], $state['error_said']);
        }
        file_put_contents("{$this->work}/fetch.json", json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function say(string $line): void
    {
        fwrite(STDOUT, '[' . gmdate('H:i:s') . "] {$line}\n");
    }
}

/** @param list<string> $argv */
function zana_fetch_main(array $argv): int
{
    $options = [];
    foreach (array_slice($argv, 1) as $argument) {
        if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $argument, $m) !== 1) {
            fwrite(STDERR, 'Unknown argument ' . json_encode(substr($argument, 0, 80)) . ".\n");

            return 2;
        }
        $options[$m[1]] = $m[2] ?? '';
    }
    foreach (['repository', 'token-file', 'code', 'public'] as $required) {
        if (($options[$required] ?? '') === '') {
            fwrite(STDERR, "--{$required} is needed.\n");

            return 2;
        }
    }
    $normalise = static fn (string $path): string => rtrim(str_replace('\\', '/', $path), '/');
    $passed = [];
    foreach (['php', 'check-url'] as $name) {
        if (($options[$name] ?? '') !== '') {
            $passed[] = "--{$name}={$options[$name]}";
        }
    }
    $fetcher = null;
    try {
        $fetcher = new ZanaReleaseFetcher(
            $options['repository'],
            $options['token-file'],
            $normalise($options['code']),
            $normalise($options['public']),
            rtrim($options['api'] ?? 'https://api.github.com', '/'),
            ($options['tag-prefix'] ?? '') !== '' ? $options['tag-prefix'] : 'deploy-',
            ctype_digit($options['max-bytes'] ?? '') ? (int) $options['max-bytes'] : 300 * 1024 * 1024,
            $passed,
        );
        $fetcher->run();
    } catch (ZanaFetchFailure $e) {
        if ($fetcher !== null && !$fetcher->shouldReport($e)) {
            return 1;
        }
        fwrite(STDOUT, 'ERROR: ' . $e->getMessage() . "\n");

        return 1;
    }

    return 0;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    exit(zana_fetch_main($_SERVER['argv']));
}
