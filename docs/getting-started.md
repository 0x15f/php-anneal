# Getting started

This guide integrates Elide into an existing Laravel application. Elide is an experimental development preview; use the development branch deliberately and keep the application's Composer lock file under version control.

[Documentation index](README.md) · [Full reference](reference.md) · [Project overview](../README.md)

## 1. Install

You need PHP ^8.2 with a supported Laravel combination: Laravel 12 on PHP 8.2–8.5, or Laravel 13 on PHP 8.3–8.6. Only upstream active- or security-maintained releases are targets; see the [support policy](experiments/compatibility-expansion.md). Build and deploy with the same PHP version. Elide's generated loader is a runtime dependency, so install the package without `--dev`:

```sh
composer config repositories.elide vcs https://github.com/0x15f/elide
composer require 0x15f/elide:dev-main
vendor/bin/elide help
```

This VCS installation does not require a Packagist release. `dev-main` is a moving development branch; the lock file records the chosen revision. See the [release policy](RELEASING.md) for the project's publishing requirements.

## 2. Create configuration

From the application root:

```sh
vendor/bin/elide init
```

This creates trusted PHP configuration in `elide.php`:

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

`init` refuses to replace an existing configuration. Paths are project-relative; the output must be separate from source directories. Start with the generated passes, then add supported passes based on diagnostics and application tests. The [pass reference](reference.md#compiler-passes) explains dependencies and opt-in contracts.

Constructor and method-injection specialization currently requires
`'intrinsics' => ['framework.stock-helpers']`. Enable it only when the installed
SDK namespace helper functions remain stock for the process lifetime. Without
that contract, these operations retain native Laravel execution so custom helper
effects and PHP's helper binding remain intact. Bindings and callback maps remain
live in either mode.

Add the private build paths to your application's `.gitignore`:

```gitignore
/.elide/
/.elide.lock
```

Artifacts include application source and metadata. Do not publish them as part of the public compiler package. Elide sends no telemetry or application content to a service.

## 3. Analyze the application

```sh
vendor/bin/elide analyze
vendor/bin/elide analyze --boot --json
```

Without `--boot`, Elide reads source and explicitly configured classes after loading Composer. Composer autoload files and project configuration execute PHP. With `--boot`, it also runs the application bootstrap and console-kernel bootstrapping, including service-provider effects. Use controlled build configuration and dependencies; neither mode is a sandbox.

For another project directory, use:

```sh
vendor/bin/elide analyze --project=/path/to/application --boot
```

Diagnostics distinguish compiled behavior, retained declarations, explicit fallbacks and unresolved dynamic candidates. An unresolved source candidate is not proof that a particular runtime request uses magic. Use representative application tests and profiling to identify the important paths.

`--strict` refuses a build if any fallback or unresolved candidate remains. It is intentionally conservative; ordinary builds retain unsupported operations on their native paths where supported by the selected pass.

## 4. Compile and inspect

```sh
vendor/bin/elide compile --boot
vendor/bin/elide verify
vendor/bin/elide explain
vendor/bin/elide explain --json
```

Compilation writes a separate `.elide` artifact; it does not edit application or vendor files. Generated source overlays, where eligible, are loaded instead of their original files after activation. Reflection, source locations and stack ownership can therefore expose generated code.

An existing output directory is not overwritten. Rebuild explicitly in an inactive build/release workspace:

```sh
vendor/bin/elide clean
vendor/bin/elide compile --boot
vendor/bin/elide verify
```

`clean` removes only an Elide-owned artifact. Do not remove a running worker's active release files. Prefer preparing a new release and starting fresh workers against its verified build.

## 5. Activate in a fresh process

Composer's autoloader must already be loaded. In a stock Laravel application's `bootstrap/app.php`, select the application class through Elide's helper:

```php
$application = \Elide\Laravel\Bootstrap::application(dirname(__DIR__));

return $application::configure(basePath: dirname(__DIR__))
    // Preserve the application's existing withRouting, withMiddleware,
    // withExceptions and other builder configuration here.
    ->create();
```

Replace the application-class selection and preserve the existing builder chain. The helper chooses:

| Context | Application |
| --- | --- |
| No build exists | Native Laravel |
| Elide analysis or compilation | Native Laravel |
| Elide profiling | Profiling application |
| Normal execution with a build | Generated application |

If `output` differs from `.elide`, pass that project-relative directory as the helper's second argument.

Activation must precede affected application/framework declarations. Already-loaded original source files can retain their implementation, while some SDK ownership passes require their target class to be cold. Generated DI plans check runtime definition identity and keep their documented native boundaries.

For manual loading, custom Application subclasses, standalone containers or a custom controller dispatcher, follow the [activation reference](reference.md#activate-in-a-fresh-process). The `controllers` pass needs its generated dispatcher integrated explicitly; do not replace a custom dispatcher without preserving its behavior.

## 6. Verify the deployment

The default loader checks source, SDK, Composer and generated-artifact fingerprints and rejects a stale or incompatible build. Build in the final release path with the deployment PHP version. Rebuild after relevant source, dependency, configuration or compiler changes. Start fresh workers and refresh OPcache when deploying the new release.

Run the application's own representative HTTP, queue, callback and lifetime tests against native and compiled execution. Confirm response values, side effects and errors, rather than comparing latency alone. The repository's synthetic tests establish compiler checks, not correctness of every application integration.

For fingerprint verification without autoloading cold framework declarations:

```sh
vendor/bin/elide verify --no-autoload
```

Configuration PHP still executes. The advanced [`release.immutable` contract](reference.md#immutable-release-contract) trades runtime fingerprint scans for an explicit immutable-deployment obligation; keep full verification while developing.

## Profile and measure

A trusted project-local runner can exercise representative application paths:

```php
<?php

return static function ($app): void {
    // Exercise representative application entrypoints here.
};
```

Save it as `tools/profile.php`, then run:

```sh
vendor/bin/elide profile --boot --runner=tools/profile.php
```

The [profiling reference](reference.md#profile-actual-resolutions) explains bootstrap/workload separation and report fields. Keep profiling instrumentation out of normal production execution.

Performance depends on the chosen passes, SDK, workload and deployment lifecycle. The alpha [HTTP confirmation](experiments/http-throughput.md) completed fixed 20-pair runs on PHP 8.4.7 / Laravel 13.46 with OPcache and tracing JIT: kernel throughput increased **50.2%** (one-sided 95% lower bound **49.0%**), and socket throughput increased **44.5%** (lower bound **42.8%**). Both passed the 30% criterion; all 800,000 measured socket responses were correct. The socket test uses a custom single persistent PHP worker, so it does not establish FPM, Octane or universal application speedups. Results apply to the recorded source and configuration; earlier results remain historical evidence.

## Next steps

- [Technical reference](reference.md): every pass and advanced integration contract.
- [Coverage and roadmap](coverage.md): supported behavior and remaining boundaries.
- [Architecture](architecture.md): compiler inputs, generated plans and runtime guards.
- [Security](../SECURITY.md): private artifacts and vulnerability reporting.
- [Release policy](RELEASING.md): verification and publishing process.
