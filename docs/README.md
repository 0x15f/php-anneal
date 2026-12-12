# Elide documentation

Elide is an experimental PHP CLI for ahead-of-time transpilation of supported Laravel application paths. The package and CLI are `0x15f/elide` and `elide`; generated artifacts remain private to the application.

[Project overview](../README.md) · [Changelog](../CHANGELOG.md) · [Security](../SECURITY.md)

## Start here

| Document | Purpose |
| --- | --- |
| [Getting started](getting-started.md) | Install `dev-main`, configure, analyze, compile, activate and rebuild |
| [Technical reference](reference.md) | Complete pass details, profiling, deployment contracts and integration boundaries |
| [Coverage and roadmap](coverage.md) | Supported behavior, conservative fallbacks and work still open |
| [Architecture](architecture.md) | Source analysis, generated code, artifacts and runtime checks |

The technical reference preserves the advanced material previously held in the project README. Its commands and examples use the Elide package, namespace, executable and configuration names.

## Reference shortcuts

- [Compiler passes](reference.md#compiler-passes).
- [Fresh-process activation](reference.md#activate-in-a-fresh-process) and [immutable releases](reference.md#immutable-release-contract).
- [Resolution profiling](reference.md#profile-actual-resolutions).
- [Dependency graphs](reference.md#dependency-graphs).
- [SDK helper namespace contract](reference.md#sdk-helper-namespaces).
- [Data serialization](reference.md#nested-data-serialization) and [plain DTO contract](reference.md#optional-scalar-dto-contract).
- [Configuration paths](reference.md#literal-configuration-paths), [helpers](reference.md#helper-calls) and [macros](reference.md#optional-macro-materialization).

## Experiments and evidence

These documents report synthetic workloads and specific source/runtime configurations. A local microbenchmark or an in-process kernel result is not a production HTTP throughput guarantee. Failed and slower controls remain part of the evidence.

| Document | Scope |
| --- | --- |
| [HTTP throughput report](experiments/http-throughput.md) | Retained kernel confirmation, failed socket confirmation, methodology and raw evidence |
| [HTTP confirmation plan](experiments/http-confirmation-plan.md) | Preselected candidate, pair counts, ordering and acceptance rules |
| [Socket harness](../benchmarks/http.md) | Actual loopback HTTP/1.1 around a custom persistent PHP worker |
| [Validation success and setup](experiments/validation-success.md) | Eligibility, live SDK/configuration guards and differential checks |
| [Cached application graphs](experiments/cached-application.md) | Cached service graph experiment and baseline measurements |
| [Pure graphs](experiments/pure-graphs.md) | Flattening eligibility and measured limitations |
| [Class-attribute elision](experiments/class-attribute-elision.md) | Optional native no-op attribute specialization |

The retained HTTP result is **+57.5% in-process kernel throughput**, with a **+39.7% one-sided 95% lower bound**, for the source revision identified in the report. Its socket confirmation **failed**; a 30% socket throughput gain and the 60% stretch target remain unproven. Later source changes and the Elide rename require fresh confirmation.

Raw evidence: [kernel samples](experiments/results/http-kernel-final-confirmation-php84-laravel13.json), [socket samples](experiments/results/http-socket-final-confirmation-php84-laravel13.json), and the [retained initial failed kernel confirmation](experiments/results/http-kernel-initial-confirmation-php84-laravel13.json).

## Development and releases

- [Contributing](../CONTRIBUTING.md): development checks and change expectations.
- [Release policy](RELEASING.md): candidate verification and publication requirements.
- [Draft first prerelease notes](releases/v0.1.0-alpha.1-draft.md): pending work and explicitly unreleased status.
- [Changelog](../CHANGELOG.md): implemented changes and current status.
- [License](../LICENSE) and [third-party notices](../THIRD_PARTY_NOTICES.md).

The live [Tests workflow](https://github.com/0x15f/elide/actions/workflows/tests.yml) is the source for CI status. Its configured matrix covers PHP 8.3–8.5 with Laravel 12 and 13; configuration alone is not a claim that every current job passed.
