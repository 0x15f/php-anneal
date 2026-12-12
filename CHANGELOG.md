# Changelog

Changes are recorded here before they are tagged. Elide is experimental; an implemented transformation may still retain native fallback or regress on a particular workload. See the [coverage report](docs/coverage.md) and [release policy](docs/RELEASING.md).

## Unreleased

### Added

- A standalone Composer package and CLI for ahead-of-time transpilation of Laravel applications, with `init`, `analyze`, `compile`, `verify`, `explain`, `profile`, and owned-artifact cleanup commands.
- Generated application/container integration and constructor/method dependency plans that keep current bindings, overrides, contextual values, attributes, callbacks, and scoped/shared lifetimes live.
- Dependency graph factories and opt-in flattening of proved storage-only constructors, including promoted/assigned properties, literal defaults, inherited and trait constructors, and mixed recursive cached/transient dependencies.
- Guarded specialization of typed method calls, facades/managers, configuration lookups, supported model magic/accessors/casts/relations, and opted-in Macroable recipes.
- Experimental SDK overlays for controller/route dispatch, middleware pipelines, events, sync jobs, validation, and optional Spatie Data serialization. These preserve supported native dispatch frames and retain native behavior at unsupported boundaries.
- A source-proved builtin validation success path, array-only input lookup, plain-rule setup/filtering plans, live SDK-definition/helper/cache guards, and native fallback for custom or unsupported validation behavior.
- Artifact integrity, source/dependency fingerprints, atomic publication, verified Composer-preloaded source ownership, and an explicit immutable-release activation contract.
- Differential tests for runtime rebinding, callbacks, attributes, references, exceptions, autoload order, substituted SDK declarations, constructor cleanup, validation state, and request scope reset. CI covers PHP 8.3–8.5 with Laravel 12 and 13.
- Fresh-process synthetic HTTP kernel and loopback socket harnesses, paired confirmation statistics, retained failed results, a client-loop regression test, and distribution-consumer checks without development dependencies.

### Changed

- Renamed the project and package from Anneal / `0x15f/anneal` to **Elide / `0x15f/elide`**, with the description “Ahead-of-time transpilation for Laravel applications.”
- Renamed the PHP namespace to `Elide\`, the executable to `bin/elide`, project configuration to `elide.php`, and generated output to `.elide`. Existing development integrations must update their imports, commands, configuration paths, and activation paths, then regenerate artifacts.
- Separated introductory documentation, advanced reference, experimental coverage, and release procedures.

### Fixed

- Preserved native policies for restricted property writes, constructor overrides and failure cleanup, lexical default-expression scope, facade execution scope, source ownership, and ambiguous declarations.
- Bounded adversarial child probes, recorded last-case diagnostics, and removed child stderr pipe deadlocks. PHP 8.5's expected native `NAN` coercion warnings are compared between native and compiled execution rather than dropping the test case.
- Declined nonfinite validation values before speculative checks and retained live helper, SDK-definition, and string-cache policies.
- Drove newly queued socket-client transfers before waiting and kept the client handle set separate from libcurl's last reported running count. This correction does not erase the retained failed socket confirmation.

### Performance evidence and limits

- One recorded PHP 8.4.7 / Laravel 13.46.0 synthetic **in-process HTTP kernel** confirmation measured a paired geometric mean of **1.5748×** and a one-sided 95% lower bound of **1.3966×** over 20 pairs. This passes that fixture's preregistered 1.30× threshold.
- The retained first kernel confirmation failed its lower-bound threshold. The retained socket confirmation also failed: geometric mean **1.0822×**, lower bound **0.8432×**. A real socket throughput improvement of at least 30%, the 60% stretch target, and universal Laravel speedups remain unproven.
- These are historical source/runtime-specific measurements, not a benchmark certification of every subsequent change or release. The [HTTP report and raw results](docs/experiments/http-throughput.md) identify the measured source and workload. Reconfirm claims on the exact release candidate before attributing them to that release.
- Activation must follow the documented loading order and use the deployment PHP version and final build location. Unsupported SDK revisions and dynamic behavior retain fallback; explicit intrinsics carry additional contracts. Some isolated experimental passes are slower than native Laravel.

The current code is prepared as candidate `v0.1.0-alpha.1`, subject to the release gates below. Published tags and assets are listed on [GitHub Releases](https://github.com/0x15f/elide/releases).
