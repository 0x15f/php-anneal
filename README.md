<p align="center">
  <a href="https://github.com/0x15f/elide">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="site/public/brand/logo-dark.svg">
      <img src="site/public/brand/logo.svg" alt="Elide" height="64">
    </picture>
  </a>
</p>

# Elide

**Ahead-of-time transpilation for Laravel applications.**

[![Tests](https://github.com/0x15f/elide/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/0x15f/elide/actions/workflows/tests.yml)
[![PHP 8.2–8.6](https://img.shields.io/badge/PHP-8.2--8.6-777BB4?logo=php&logoColor=white)](composer.json)
[![Laravel 12 / 13](https://img.shields.io/badge/Laravel-12%20%2F%2013-FF2D20?logo=laravel&logoColor=white)](.github/workflows/tests.yml)
[![MIT license](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![Experimental](https://img.shields.io/badge/status-experimental-orange)](CHANGELOG.md)
[![Release](https://img.shields.io/github/v/release/0x15f/elide?include_prereleases)](https://github.com/0x15f/elide/releases)

Elide inspects a Laravel application and generates PHP for supported dependency injection, dispatch, validation and framework paths. The result runs on PHP and OPcache. Application and vendor source stay untouched; generated code lives in a separate build directory.

**This is an experimental development preview.** Supported transformations have explicit eligibility checks and native fallbacks; arbitrary dynamic PHP and every Laravel extension are not covered. Read the generated diagnostics and test your application before deployment.

**[Docs site](https://0x15f.github.io/elide/)** · [Getting started](docs/getting-started.md) · [Documentation](docs/README.md) · [Technical reference](docs/reference.md) · [Coverage](docs/coverage.md)

## Install the development version

Requirements: **PHP ^8.2** and a **Laravel 12 or 13** application, using an officially supported combination:

| Laravel | PHP versions |
| --- | --- |
| 12 | 8.2, 8.3, 8.4, 8.5 |
| 13 | 8.3, 8.4, 8.5, 8.6 |

Support follows upstream active or security maintenance; end-of-life releases are outside the target. All eight combinations run the full compatibility workflow. See the [support policy and recorded CI evidence](docs/experiments/compatibility-expansion.md).

Install the development branch from the public VCS repository:

```sh
composer config repositories.elide vcs https://github.com/0x15f/elide
composer require 0x15f/elide:dev-main
vendor/bin/elide help
```

Keep Elide in production dependencies: generated bootstraps use its runtime loader. Commit your application's Composer lock file and rebuild artifacts when upgrading. No Packagist release or stability guarantee is implied by `dev-main`.

## Analyze, compile, verify

Run these commands from your application's root:

```sh
vendor/bin/elide init
vendor/bin/elide analyze --boot
vendor/bin/elide compile --boot
vendor/bin/elide verify
vendor/bin/elide explain --json
```

`init` creates `elide.php` with a small starting configuration:

```php
<?php

return [
    'sources' => ['app'],
    'output' => '.elide',
    'passes' => ['container', 'facades'],
    'classes' => [],
    'intrinsics' => [],
];
```

Constructor and method-injection specialization currently requires the explicit
`'intrinsics' => ['framework.stock-helpers']` contract: relevant SDK namespace
helpers must remain stock for the process lifetime. Without it, those operations
use native Laravel execution. Bindings, services and callbacks remain live.

`--boot` executes the application's bootstrap and service providers. Use a controlled build environment with the intended release configuration. Without that flag, Composer autoloading still executes PHP; analysis is not a sandbox.

Add these paths to your application's `.gitignore`:

```gitignore
/.elide/
/.elide.lock
```

Generated artifacts contain application source and metadata. Keep them private. Elide sends no telemetry, source, configuration or traces to a service.

## Activate the build

After Composer's autoloader has loaded, select the application class in `bootstrap/app.php`. Keep your existing routing, middleware and exception configuration in the builder chain:

```php
$application = \Elide\Laravel\Bootstrap::application(dirname(__DIR__));

return $application::configure(basePath: dirname(__DIR__))
    // Keep your existing builder configuration here.
    ->create();
```

The helper chooses native Laravel when no build exists or compilation is running, and generated code during normal execution. Profiling selects the profiling application automatically.

Activate in a **fresh process** before affected application or framework declarations load. The default loader checks source, dependency, Composer and generated-artifact fingerprints and rejects stale builds. Build with the deployment PHP version in the final release path; restart workers and refresh OPcache for a new release.

Existing output is not overwritten. Rebuild an Elide-owned artifact explicitly:

```sh
vendor/bin/elide clean
vendor/bin/elide compile --boot
vendor/bin/elide verify
```

Custom Application subclasses and controller dispatchers need explicit integration. See [Getting started](docs/getting-started.md) and the [activation reference](docs/reference.md#activate-in-a-fresh-process).

## What can be compiled?

Passes are selective. The default configuration enables `container` and `facades`; additional passes and contracts are opt-in.

| Area | Passes | Scope |
| --- | --- | --- |
| Dependency injection | `container`, `methods`, `controllers` | Supported constructor and callable wiring with live resolution policies |
| Dependency graphs | `graphs`, `resolution` | Experimental factories and proved native resolution stages |
| Framework dispatch | `facades`, `managers`, `routes`, `pipelines`, `events`, `jobs` | Supported installed SDK protocols with runtime guards |
| Validation | `validators` | Literal builtin dispatch, eligible success paths and plain-rule setup |
| Models and data | `eloquent`, `models`, `serializers` | Selected forwarding, casts/accessors and explicit Data contracts |
| Other opt-ins | `config`, `helpers`, `macros`, `raw` | Literal paths/calls and documented specialization contracts |

Live bindings, callbacks, configuration, request values and service lifetimes remain runtime concerns. Plans contain supported code and declaration metadata, rather than captured application services or request data.

Reports distinguish compiled behavior, retained declarations, deliberate fallbacks and unresolved dynamic candidates. `--strict` refuses a build when any fallback or unresolved candidate remains. Coverage is conservative; a source candidate count is not a runtime profile.

See the [pass reference](docs/reference.md#compiler-passes), [coverage and roadmap](docs/coverage.md), and [architecture](docs/architecture.md).

## Performance: measured, with limits

The alpha confirmation used PHP 8.4.7, Laravel 13.46, OPcache and tracing JIT on a public synthetic application. Each measurement completed its fixed 20 paired trials:

| Measurement | Paired throughput gain | One-sided 95% lower bound | 30% criterion |
| --- | --- | --- | --- |
| In-process HTTP kernel | **+50.2%** | **+49.0%** | Passed for that workload |
| Loopback socket HTTP | **+44.5%** | **+42.8%** | Passed for that workload |

**The alpha confirmation passed the 30% real socket HTTP throughput criterion**, with all 800,000 measured socket responses correct. The socket harness uses a custom single persistent PHP worker; these results do not establish FPM, Octane or universal application speedups. Kernel cycles exclude network I/O.

Results apply to the exact source and configuration recorded in the [full report](docs/experiments/http-throughput.md). Earlier confirmations, including the failed socket run, remain historical evidence for their original source revisions.

The unreleased FORMAT 81 [fixed confirmation](docs/experiments/elide-60-attempt1.md)
measured **+61.42% socket throughput**, with a conservative lower bound of
**+59.80%**. It **failed the new 60% lower-bound criterion**. All 800,000 socket
responses passed verification; this result has an independent audit and retained
raw samples. It does not replace the published alpha's source-specific results.

Read the [methodology and results](docs/experiments/http-throughput.md), [alpha kernel raw samples](docs/experiments/results/elide-alpha-kernel-php84-laravel13.json), and [alpha socket raw samples](docs/experiments/results/elide-alpha-socket-php84-laravel13.json). The [socket harness guide](benchmarks/http.md) describes its lifecycle. Measure your own workload before choosing passes or deployment contracts.

## Project status and documentation

Elide is **experimental**. Check [Releases](https://github.com/0x15f/elide/releases) for published tagged previews and assets. The public source, synthetic fixtures, diagnostics and retained benchmark evidence are available now. Full PHP/Laravel behavior coverage, universal speedups and production-web-server performance have not been established.

- [Getting started](docs/getting-started.md): installation, configuration, activation and rebuilds.
- [Documentation index](docs/README.md): guides, internals and experiment notes.
- [Technical reference](docs/reference.md): complete pass and deployment-contract details.
- [Changelog](CHANGELOG.md): implemented changes and current development status.
- [Release policy](docs/RELEASING.md): verification and publishing requirements.
- [Security policy](SECURITY.md): private artifacts and responsible reporting.

## Contribute

```sh
git clone https://github.com/0x15f/elide.git
cd elide
composer install
composer verify
composer test:distribution
```

Tests use independently written synthetic applications and public SDKs. They contain no private application snapshots, credentials or production traces. See [Contributing](CONTRIBUTING.md) for the development workflow.

MIT license. Copyright Jake Casto. See [LICENSE](LICENSE) and [third-party notices](THIRD_PARTY_NOTICES.md).
