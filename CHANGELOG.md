# Changelog

Changes are recorded here before they are tagged. Elide is experimental; an implemented transformation may still retain native fallback or regress on a particular workload. See the [coverage report](docs/coverage.md) and [release policy](docs/RELEASING.md).

## Unreleased

### Added

- Event interface-list metadata caching with live listener preparation and registration.
- Stock-helper-only Router specialization for eligible flat, unaliased middleware lists, preserving live sorting and native fallback.
- Definition-guarded FormRequest attribute-location plans, recursive validation placeholder replacement, and negative filtered route-signature metadata plans.
- Cached immutable DI guard decisions while retaining live container policies.

- Stock-helper model primitive-cast guards that read live cast policies, warm facade-root lookup from live resolved entries, and bounded middleware string-parse caching.
- PHP 8.6 partial-application syntax preservation; the parser dependency now requires `nikic/php-parser:^5.9`.
- Owned container callback-body compilation skips irrelevant live callback maps while retaining native dispatch for matching callbacks and unsupported receivers.
- Source-targeted method dispatch avoids expanding untargeted inherited external methods; bounded validation rule-path metadata reduces repeated extraction work without caching data or results.
- Validation helper names are assembled and lowercased at compile time; the same 37 ordered helper-existence checks remain live on every validation.

### Fixed

- Collection-eliding validation paths now verify constructor, destructor, property-hook and helper protocols before skipping allocations, preserving observable lifecycle behavior through native fallback.
- Method-injection definition guards cache immutable receiver-class acceptance while checking live method bindings on every call; pure factories reuse already-proved root identity without caching container policies.
- Ordinary constructor and method calls retain inherited SDK execution to preserve namespace helper effects and first-call binding. Their specialization and dependent graph factories require the explicit `framework.stock-helpers` contract.
- Model plans decline private storage shadows and uninitialized storage before generated reads, preserving magic, warnings and lazy-object behavior.
- Validation success paths preserve MessageBag constructor and replacement lifecycle effects; FormRequest overlays reject unsupported lexical execution hooks and unrelated declaration injection.
- Method-digest validation recipes now also reject lexical execution hooks in SDK traits and files, preserving tick callbacks through native fallback.

Unreleased candidate identity is `0.1.0-alpha.2` with artifact format 82. The PHP requirement is `^8.2`; supported combinations follow upstream maintenance: Laravel 12 on PHP 8.2–8.5 and Laravel 13 on PHP 8.3–8.6. FORMAT 81 passed all eight combinations at the recorded [compatibility checkpoint](docs/experiments/compatibility-expansion.md); this new candidate requires its own full matrix run and confirmation before release.

The FORMAT 81 [fixed confirmation](docs/experiments/elide-60-attempt1.md) measured
+61.42% socket throughput with conservative lower bound +59.80%, failing the new
60% criterion. Kernel throughput was +65.29%, with lower bound +64.23%. All
1,520,000 measured responses/cycles passed; independent audit and raw evidence
are retained. Later source changes require their own confirmation. Published
alpha measurements below remain tied to their original source and configuration.

## 0.1.0-alpha.1 — 2026-12-12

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

- The preregistered alpha confirmation on PHP 8.4.7 / Laravel 13.46.0 measured **+50.2%** synthetic in-process kernel throughput (one-sided 95% lower bound **+49.0%**) and **+44.5%** real loopback HTTP throughput (conservative lower bound **+42.8%**), with 20 fresh paired trials per harness. Both pass the fixed 30% acceptance threshold.
- The socket run verified **800,000 measured responses** in a custom single persistent PHP worker. These results cover the independently written synthetic workload with OPcache/JIT enabled; they do not establish FPM, Octane, database-bound, or universal application gains. The 60% stretch target remains unmet.
- The first kernel confirmation and earlier socket confirmation failed and remain published. The [HTTP report and raw results](docs/experiments/http-throughput.md) identify all measured sources, runtime flags, timing boundaries, trial order, and historical results. The alpha runs measured source-identical compiler and benchmark code at commit `658b6700357ace74d12f1ca773887c1ee5d02701`; subsequent release edits contain documentation and evidence only.
- Activation must follow the documented loading order and use the deployment PHP version and final build location. Unsupported SDK revisions and dynamic behavior retain fallback; explicit intrinsics carry additional contracts. Some isolated experimental passes are slower than native Laravel.

The current code is prepared as candidate `v0.1.0-alpha.1`, subject to the release gates below. Published tags and assets are listed on [GitHub Releases](https://github.com/0x15f/elide/releases).
