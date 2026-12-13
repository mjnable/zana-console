# Changelog

All Zana packages share one version number and are released together. A release that did
not change this package is not listed.

## 2.45.1 — 2026-12-13

### Fixed

- `bin/release-install.php` no longer stops a deploy on cPanel's `error_log`. PHP on cPanel hosts writes errors into a
  file of that name in the folder a script ran in, so one turns up at the top of the live code after a manual
  `bin/console` run, and the installer refused to leave it behind. A plain file named `error_log` there now moves into
  `var/log/error_log-<UTC time>` just before the swap, so it travels with `var/` on every install and rollback, and
  the output says so. A link of that name still stops the install, as does anything else the release lacks.
- The `bin/console` commands the installer runs (`migrate`, `cache:warm`, `check`) send PHP's own errors to their
  output, which reaches the cron mail, instead of into a new `error_log`.

## 2.45.0 — 2026-12-13

### Added

- `bin/release-fetch.php` (FE-89, ADR-038 amendment) deploys where SSH is closed to CI: a cron job runs it every
  minute, and the server asks GitHub instead of CI connecting to the server. It takes the newest published release
  whose tag starts with `deploy-` (`--tag-prefix`) and holds a `release.zip`, downloads it with a fine-grained token
  read from `--token-file` (which must be readable by its owner only), follows GitHub's redirect to its storage without
  the token, refuses it unless its SHA-256 is the digest GitHub lists, and installs it with `release-install.php`. A
  release that is refused or fails to install is never tried again; a download or an API answer that fails is tried
  again on the next run. Quiet when there is nothing to do, and the same failure is said once an hour, so cron mail
  comes for an install or a problem. One run at a time; the token goes to `api.github.com` only and is never printed.

## 2.44.0 — 2026-12-13

### Added

- `bin/release-install.php` (FE-89, ADR-038) installs a release on a shared host from a CI workflow over SSH, or by
  hand. It checks every entry of the archive before unpacking it, refuses what is outside the code and public folders,
  links, and archives over `--max-bytes`. It swaps the code with three renames, moving `var/` (data, storage, logs)
  into the new release and copying `.env`, so nothing is copied or shipped. It copies the public files over the
  document root, keeping what they replace, and leaves files the release does not have (uploads). It runs `migrate`
  (when the application has it), `cache:warm` and `check`, and asks `--check-url`. If one fails, the previous release
  goes back by itself; migrations that ran are listed, not undone. `rollback` brings back the previous release by
  hand, and returns to the new one when run again. It stops when the live code holds something the new release would
  leave behind. One install at a time; folders are removed without following links or junctions. `--ssh` reads the
  action from `SSH_ORIGINAL_COMMAND`, which must be `install`, `rollback` or `status`. `.env` keeps its permissions in
  the new release, the kept releases are readable by the account only, and an archive may not hold a `.env` or more
  than 100,000 entries.
- `release:build --bundle` also writes `build/release.zip`: the code under `<folder>/`, the public files under
  `public_html/`, and `release.json` with the commit.

## 2.35.0 — 2026-11-21

### Security

- `check` warns (`core.compiled_signing`) when the compiled container and the configuration cache are not signed: set
  `security.secret` in `.env`. Needs mj-zana/core 2.35; with an earlier core, nothing is reported.

## 2.30.0 — 2026-11-21

### Added

- `check` reads `architecture.shared_kernel` (FE-76, ADR-034) and applies the shared kernel's rules: every layer may use
  it, and it may use only plain PHP, `Zana\Ddd` and the other kernels. A setting that names something other than a
  module's Contracts is an error (`architecture.shared_kernel`), a kernel whose module has no Contracts directory a
  warning, and the passing line names the kernel. A Domain or Contracts class that uses another module's Contracts
  gets a hint about the kernel; a kernel class that uses a module or a service, one about moving it to Infrastructure.

## 2.21.0 — 2026-11-14

### Security

- `release:build` runs the security rules of `check` first (FE-68, ADR-033). With `security.strict: true`, an error
  among them stops it before git or Composer runs, and lists the findings. Without strict, they are printed and the
  build goes on, as before. Other findings of `check` do not stop the build.
- The JSON of `check` gives each finding a `security` field.
- Requires mj-zana/core 2.21.

## 2.19.0 — 2026-11-07

### Added

- `release:clean` applies the release exclusion rules on a live server: sparse-checkout in a Git checkout,
  deletion elsewhere. It runs only in production; `--dry-run` works anywhere. A checkout needs Git 2.35
  (FE-66).
- `doctor` warns in production when files the rules exclude are on the server (`release.files`).
- `Release\ExclusionRules`, the one list of those rules.

## 2.18.0 — 2026-11-07

### Added

- `release:build --no-public` leaves `public/` out of the code archive, for the split layout, where
  `public_html.zip` is the only copy that is served (FE-65).

### Changed

- `release:build` leaves `AGENTS.md`, `CLAUDE.md`, `README.md` and `.env.example` out of the code archive
  (FE-65).

## 2.11.0 — 2026-11-01

### Changed

- `ConsoleKernel::runBuilder()` and `runApplication()` record the script of the real command line in
  `ConsoleScript`, relative to the application (FE-54).
- Requires `mj-zana/core` ^2.11.

## 2.10.0 — 2026-11-01

### Changed

- A `ValidationException` (mj-zana/validation) is printed as its field errors, one per line
  (ADR-025).

## 2.7.0 — 2026-10-31

### Added

- `inspect [section] [--format=json]`: the environment, modules, services with their lifetimes and
  origins, console commands, configuration keys with their types (never their values), packages, and
  the sections packages add (FE-45).
- `check [--format=json]`: the container builds, the deployment checks, every singleton can be
  created, the architecture rules of `mj-zana/testing` on `modules/`, and the checks packages add.
  Problems are findings with an id, a severity, a file and a hint; exit code 1 on an error (FE-46).
- `doctor --format=json`, with the same report as `check`.
- `ConsoleKernel::runBuilder()`: builds the application and runs the console, so that `check`
  reports a container that does not build.

### Changed

- `doctor` lists its problems as findings, the same way as `check`.
- Requires `mj-zana/core` ^2.7.

## 2.5.0 — 2026-10-27

### Added

- `release:build`, moved from the website skeleton (ADR-021): the upload archives for shared hosting,
  built from a commit. Fixed on Windows (FE-41):
  - git and Composer write to a file instead of pipes, so a command writing more than a pipe holds no
    longer blocks for ever;
  - Composer is found on the `PATH`, including the `composer.phar` beside `composer.bat`, and a `.bat`
    runs through `cmd /c`;
  - `-v` shows the output as it comes, and `--timeout` (600 seconds) stops the build, showing the end
    of the output.
- `ext-zip` is suggested, for `release:build`.
## 2.4.0 — 2026-10-26

### Changed

- `cache:clear` deletes the configuration cache and `cache:warm` writes it, failing with the key
  that cannot be cached (ADR-019). `about` and `doctor` report it.
- `doctor` creates every singleton once and reports the ones that cannot be created, such as a
  factory resolving a scoped service (FE-40).
- Requires `mj-zana/core` ^2.4.

## 2.3.0 — 2026-10-26

### Changed

- Tests and tooling (`tests/`, `phpunit.xml.dist`, `phpstan.neon.dist`) are no longer in Composer
  archives, so they stay out of production `vendor/` folders (FE-17).

## 2.2.0 — 2026-10-26

### Added

- `cache:clear`, `cache:warm`, `about` and `doctor` (FE-18).

### Changed

- Requires `mj-zana/core` ^2.2.

## 2.0.0 — 2026-10-26

The final 2.0 release. No changes since 2.0.0-rc.1.

## 2.0.0-beta.1 — 2026-10-25

### Added

- Every command runs with a correlation id, taken from `ZANA_CORRELATION_ID` when it is valid.

## 2.0.0-alpha.3 — 2026-10-24

First release of the 2.0 line. Console commands on Symfony Console, each run in its own container scope. Requires PHP 8.5 or later.

Documentation: [the console guide](https://github.com/mjnable/zana-docs/blob/main/guides/console.md).
