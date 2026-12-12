# Architecture

Elide is an ahead-of-time PHP transpiler for supported Laravel application paths. It moves eligible discovery and dispatch work into generated PHP; it does not compile all of Laravel, produce native machine code or serialize an application object graph.

[Documentation index](README.md) · [Getting started](getting-started.md) · [Pass reference](reference.md#compiler-passes) · [Coverage and limits](coverage.md)

## From source to execution

```mermaid
flowchart TD
    A[Project source, Composer metadata and installed public SDK] --> B[Analyze or compile]
    C[Optional CLI application boot] --> D[Registration recipes and application metadata]
    D --> B
    B --> E[AST indexing, SDK protocol checks and specialization plans]
    E --> F[Diagnostics and dynamic-operation inventory]
    E --> G[Compile: generated PHP and manifest]
    G --> H[Private staging directory and full verification]
    H --> I[Atomically published artifact]
    I --> J[Fresh worker: activate before affected declarations]
    J --> K{Artifact compatible?}
    K -->|No| L[Reject activation; rebuild and restart]
    K -->|Yes| M{Runtime plan guards pass?}
    M -->|Yes| N[Specialized PHP with live application state]
    M -->|No| O[Original PHP or Laravel path]
```

Analysis and compilation share the compiler pipeline. Analysis reports eligibility and unresolved dynamic operations without publishing a build. Compilation emits the generated files and manifest into a separate project-local output directory.

The source index uses nikic/php-parser to resolve declarations, imported names, inheritance, traits and supported receiver candidates. Installed SDK source is checked for the signatures and implementation protocols that each specialization understands. Optional application boot supplies registration metadata: class recipes and observed registration policy. Only Laravel's own normalized class-binding closures are decoded; arbitrary factory closures remain opaque. The metadata collector does not resolve services, though application bootstrap code itself can execute application work.

Passes turn accepted plans into source rewrites, generated container/application traits, dispatch helpers and selected SDK declaration overlays. A boot observation or receiver hint is an optimization candidate, not proof that every execution path is fixed. The [reference](reference.md#compiler-passes) describes individual passes; [coverage](coverage.md) records supported cases and conservative boundaries.

## Ownership and live state

| Phase | Reads | Writes or retains |
| --- | --- | --- |
| Analysis/build | Configured source roots, installed SDK, Composer metadata and optional boot metadata | Plans, diagnostics and generated PHP; compilation publishes only into its configured artifact area |
| Publication | Input and generated-file fingerprints | Private staged files, manifest, ownership marker and atomic output directory publication |
| Activation | Build compatibility and, normally, full fingerprints | Generated declarations, source-overlay selection and definition metadata for this process |
| Warm execution | Current bindings, aliases, instances, contextual overrides, callbacks, facade roots, configuration and mutable registries | Ordinary application state under Laravel's current lifetime rules; eligible guard caches retain immutable decisions rather than services |

No service instances, arbitrary closure captures, attribute objects, callback results or configuration values are frozen into generated plans. Literal configuration-path specialization retains access to the live repository. Supported parameter defaults remain runtime expressions; reflecting an object initializer or freezing a constant's evaluated value could execute work or capture build-time state, so unsupported defaults use native resolution.

Construction specialization runs inside Laravel's build pipeline, preserving consumer context, parameter overrides and callback order. Resolution still honors transient, singleton and scoped ownership, rebinding and deferred providers. A generated graph must not promote a request or scoped dependency into a process-wide object. Attribute handling uses fresh runtime reflection metadata with the installed framework's lifetime and cleanup policy.

SDK overlays and injected methods have declaration-ownership requirements. They must load before the affected original declarations. External parents, traits and interfaces used by structural source guards must already be loaded and match; guards do not autoload them just to establish eligibility. Already-loaded originals, substituted definitions or custom pipeline hooks can retain the native path or reject an incompatible overlay, depending on the integration boundary.

## Runtime guards and fallback

Artifact verification and runtime eligibility are separate checks. Verification establishes that a build belongs to the expected compiler, PHP runtime, release location and source/dependency inputs. Runtime guards then check whether the actual loaded definitions and current application policy still permit a particular generated plan.

Definition guards account for source origin, hierarchy and instantiability. Generated wiring preserves Laravel's distinct constructor, BoundMethod and controller parameter policies, including references, evaluation order and version-specific exception cleanup. Facade roots resolve after argument evaluation; Eloquent and macro call sites guard definitions and exact receiver classes before evaluating arguments. Failed eligibility checks preserve the original lexical call or framework pipeline where supported.

Dynamic names, opaque factories, unsupported signatures/defaults, conditional or evaluated declarations, custom resolver overrides and unrecognized SDK implementations are not silently treated as fixed. They remain diagnostic or fallback boundaries. Arbitrary `eval`, unsafe includes and anonymous-class identity can disable source overlays. These fallbacks do not make every dynamic PHP program eligible for compilation. Reflection still observes generated files, and exception source locations can differ even though source-location rewriting preserves `__FILE__`, `__DIR__` and `__LINE__` expressions.

## Publication, activation and stale builds

Compilation stages application material in a private directory, verifies the complete input/artifact fingerprints, and publishes by rename under an output lock. Existing output is not overwritten; cleanup requires Elide's ownership marker. The manifest records hashes, compiler/PHP compatibility, selected contracts, provenance and diagnostics. Generated PHP contains application source and must remain a private deployment artifact. Elide uses no compilation daemon, telemetry endpoint or remote artifact upload.

Activate in a fresh process before constructing the application or loading affected declarations. `Elide\Laravel\Bootstrap` selects the generated application during normal execution, the stock application during compilation and the instrumented application during profiling. It does not transfer a booted container into a replacement. Custom application subclasses and controller dispatchers require explicit integration.

The ordinary loader rejects changed source, metadata dependencies, SDK implementations, Composer metadata or generated files, as well as incompatible compiler/PHP versions and release paths. This rejection is an activation error, not automatic fallback to an older build. Missing output allows the bootstrap selector to use the stock application; incomplete output is an error. Rebuild in the final release path, deploy the verified artifact, and start fresh workers with the appropriate OPcache refresh. An already-running worker cannot exchange loaded PHP class definitions for a new artifact.

The explicit `release.immutable` contract changes this verification cost: publication and the verify command still perform full checks, while generated activation validates a minimal compatibility header without repeated filesystem fingerprint scans. Deployment then owns preservation of the entire verified release. Calling `Artifact::activate` directly still performs full verification. See [fresh-process activation](reference.md#activate-in-a-fresh-process) and the [immutable release contract](reference.md#immutable-release-contract).
