# Zana Console

Console commands on Symfony Console, each run in its own container scope.
Requires PHP 8.5 or later.

```
composer require mj-zana/console
```

## Usage

```php
// bin/zana
$app = require __DIR__ . '/../bootstrap/app.php';   // with ConsoleServiceProvider
exit(Zana\Console\ConsoleKernel::runApplication($app));
```

```php
#[AsCommand(name: 'bmi:report', description: 'Print the BMI report of a patient')]
final class BmiReportCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('patient', InputArgument::REQUIRED);
    }

    public function handle(InputInterface $input, SymfonyStyle $io, MeasurementRepository $measurements): int
    {
        $io->table(['Date', 'BMI'], $measurements->rowsFor($input->getArgument('patient')));

        return self::SUCCESS;   // or null
    }
}
```

Register commands as services tagged `console.commands`:

```php
$services->transient(BmiReportCommand::class)->tag(ConsoleKernel::TAG, BmiReportCommand::class);
```

- **Scope:** every run gets a fresh scope (`ScopeMetadata::cli('bmi:report')`),
  disposed afterwards.
- **`handle()` injection:** the command's dependencies are injected, plus the
  current input, output and a `SymfonyStyle`, by type.
- **Plain Symfony commands** work too.

## Deployment commands

| Command | |
|---|---|
| `cache:clear`, `cache:warm` | The compiled container, the configuration cache, and tagged caches |
| `about` | The application, its environment and its Zana packages |
| `doctor` | Checks the server before going live, singletons included |
| `release:build` | Upload archives for shared hosting, from a commit (2.5). `-v` shows git and Composer, `--timeout` stops a stuck build. `--bundle` also writes `release.zip`, both archives in one, for the installer (2.44) |

The installer (2.44) is not a command: `vendor/mj-zana/console/bin/release-install.php` installs a `release.zip` on the
server, keeps `.env` and `var/`, runs `migrate`, `cache:warm` and `check`, and puts the previous release back if a
step fails. It is a plain PHP file because it renames the folder it runs from; run it with `install`, `rollback` or
`status`, `--code=<folder>` and `--public=<document root>`. With `--ssh`, the action comes from the SSH command and the
archive from standard input, for a deploy key restricted to it. Its header lists every step and option.

Where SSH is closed to CI, `vendor/mj-zana/console/bin/release-fetch.php` (2.45) turns it around: run by cron every
minute, it downloads the newest `deploy-` release a CI workflow published on GitHub, checks its SHA-256 against the
digest GitHub lists, and installs it with the installer. Give it `--repository=owner/name`, `--token-file=<file>` (a
fine-grained token that can read that repository, readable by its owner only), `--code` and `--public`. It is silent
when there is nothing new; its header lists every step and option.

## License

MIT — see [LICENSE](LICENSE).
