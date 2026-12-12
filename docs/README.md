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
| [HTTP throughput report](experiments/http-throughput.md) | Alpha kernel/socket confirmations, historical failures, methodology and raw evidence |
| [HTTP confirmation plan](experiments/elide-confirmation-plan.md) | Preselected candidate, pair counts, ordering and acceptance rules |
| [60% confirmation, attempt 1](experiments/elide-60-attempt1.md) | Independently audited FORMAT 81 result: socket lower bound +59.80%, below target |
| [Socket harness](../benchmarks/http.md) | Actual loopback HTTP/1.1 around a custom persistent PHP worker |
| [Validation success and setup](experiments/validation-success.md) | Eligibility, live SDK/configuration guards and differential checks |
| [Cached application graphs](experiments/cached-application.md) | Cached service graph experiment and baseline measurements |
| [Pure graphs](experiments/pure-graphs.md) | Flattening eligibility and measured limitations |
| [Class-attribute elision](experiments/class-attribute-elision.md) | Optional native no-op attribute specialization |

The published alpha measured **+50.2% in-process kernel throughput** (one-sided 95% lower bound **+49.0%**) and **+44.5% socket throughput** (conservative lower bound **+42.8%**). Both fixed confirmations passed the 30% criterion on the synthetic persistent-worker workload. The new 60% target remains unproven; later development changes require their own confirmation.

Raw alpha evidence: [kernel samples](experiments/results/elide-alpha-kernel-php84-laravel13.json) and [socket samples](experiments/results/elide-alpha-socket-php84-laravel13.json). The [full report](experiments/http-throughput.md) retains earlier failed outcomes. See the [new exploration record](experiments/elide-60-exploration.md) and [draft 60% plan](experiments/elide-60-plan.md) for ongoing development.

The [first locked 60% attempt](experiments/elide-60-attempt1.md) completed both
20-pair stages on FORMAT 81. Its socket mean was +61.42%, with lower bound
+59.80%; the 60% criterion failed. Its kernel lower bound was +64.23%.

## Development and releases

- [Contributing](../CONTRIBUTING.md): development checks and change expectations.
- [Release policy](RELEASING.md): candidate verification and publication requirements.
- [Published alpha release](https://github.com/0x15f/elide/releases/tag/v0.1.0-alpha.1): release notes and distribution artifacts.
- [Changelog](../CHANGELOG.md): implemented changes and current status.
- [License](../LICENSE) and [third-party notices](../THIRD_PARTY_NOTICES.md).

The live [Tests workflow](https://github.com/0x15f/elide/actions/workflows/tests.yml) is the source for CI status. Its eight-combination matrix covers Laravel 12 on PHP 8.2–8.5 and Laravel 13 on PHP 8.3–8.6, following upstream active or security support. See the [support policy and recorded full-run evidence](experiments/compatibility-expansion.md); configuration alone does not prove a later candidate passed.
