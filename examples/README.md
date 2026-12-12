# Configuration examples

These examples contain configuration only, with no application snapshot or data.
Elide is experimental and unreleased. Follow [Getting started](../docs/getting-started.md)
for installation, fresh-process activation and deployment checks.

Copy [elide.php](elide.php) to your application's root. Paths are relative to that
root. The file returns the default guarded profile:

```php
'passes' => ['container', 'facades'],
'intrinsics' => [],
```

Supported constructor wiring and facade dispatch use runtime guards. Unsupported
operations retain their documented native boundaries; inspect diagnostics and test
the application. Framework overlays change observable source locations and frames.

## Optional stock-helper profile

Replace the two entries with:

```php
'passes' => ['container', 'facades', 'pipelines'],
'intrinsics' => ['framework.stock-helpers'],
```

This enables eligible middleware dispatch and explicitly assumes that the relevant
SDK namespaces have no helper-function overrides for the entire process lifetime.
Existing overrides reject compilation; introducing them later violates the contract.
Global helpers and live service bindings remain runtime concerns. Read the
[stock-helper contract](../docs/reference.md#sdk-helper-namespaces) before opting in.

## Experimental graph profile

For guarded dependency factories, use:

```php
'passes' => ['container', 'facades', 'graphs'],
'intrinsics' => [],
```

To also specialize proven SDK factory stages, keep those passes and use:

```php
'intrinsics' => ['framework.stock-helpers', 'graphs.stages'],
```

Stage specialization requires the stock-helper contract above and extends it to
the graph helpers described in the [graph reference](../docs/reference.md#dependency-graphs).
Bindings, instances, lifetimes and callbacks stay live. Unknown installed protocols,
unsupported declarations and changed runtime policies retain native boundaries.
Generated factory frames are observable. These choices provide no guaranteed
performance gain; measure representative paths without profiling instrumentation.

## Build, verify and rebuild

Run from the application root after installing Elide:

```sh
vendor/bin/elide analyze --boot
vendor/bin/elide compile --boot
vendor/bin/elide verify
vendor/bin/elide explain --json
```

`--boot` executes application bootstrapping and providers; use controlled release
configuration. Configuration and Composer autoloading also execute PHP.
Keep `.elide/` and `.elide.lock` private and ignored by version control.
Activate through the [bootstrap integration](../docs/getting-started.md#5-activate-in-a-fresh-process).

Existing output is not overwritten. After changing a profile, rebuild in an
inactive build/release workspace:

```sh
vendor/bin/elide clean
vendor/bin/elide compile --boot
vendor/bin/elide verify
```

Build in the final release path using the deployment PHP version, run application
parity tests, then start fresh workers and refresh OPcache. Keep the default full
fingerprint verification while trying these profiles.
