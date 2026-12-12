# Elide 60% confirmation, attempt 1

**The preregistered socket throughput target failed.** The geometric mean improved
61.422881%, but its conservative lower bound was **59.795846%**, below the required
60%. Do not round this into a pass. The separate in-process kernel target passed.
An independent audit recomputed both results and validated all 80 worker samples,
counts, ordering, runtime flags, readiness, hashes and frozen source identity.

This retained attempt tests candidate
[`d936ad04c4e7ace596630cd8e139c8b498ea43b9`](https://github.com/0x15f/elide/commit/d936ad04c4e7ace596630cd8e139c8b498ea43b9),
`0.1.0-alpha.2-dev`, artifact format 81, using the existing stock configuration.
The [locked attempt plan](elide-60-confirmation-d936ad0-plan.md) was committed in
[`3b8a4cb`](https://github.com/0x15f/elide/commit/3b8a4cb) before measurement;
[all eight supported CI combinations passed](https://github.com/0x15f/elide/actions/runs/48955975466).
See the [general protocol](elide-60-plan.md) and
[earlier exploration](elide-60-exploration.md) for their separate scope.

## Results

| Stage | Paired geometric mean | Conservative lower bound | Required lower bound | Result |
| --- | ---: | ---: | ---: | --- |
| Real socket HTTP | 1.6142288075 (+61.422881%) | 1.5979584597 (+59.795846%) | 1.60 | **Fail** |
| In-process HTTP kernel | 1.6528919496 (+65.289195%) | 1.6422709527 (+64.227095%) | 1.60 | Pass |

Both stages completed their fixed 20 pairs, alternating native/stock and
stock/native in fresh workers. All **1,520,000** measured responses/cycles passed
verification: 800,000 socket requests and 720,000 kernel cycles. No reruns,
sample exclusions, optional stopping or pooling entered this attempt. Both
stderr files were empty. OPcache and tracing JIT were enabled in every worker;
stock workers passed the startup activation and frozen-source ownership checks.

| Median across workers | Native | Stock |
| --- | ---: | ---: |
| Socket throughput, requests/s | 3,521.85 | 5,671.75 |
| Socket p50 latency, µs | 1,851.5 | 1,067.5 |
| Socket p95 latency, µs | 3,830.5 | 2,173.0 |
| Socket p99 latency, µs | 4,044.0 | 2,372.0 |
| Kernel throughput, cycles/s | 4,035.48 | 6,675.00 |
| Kernel p50 latency, µs | 244.6455 | 147.8960 |
| Kernel p95 latency, µs | 259.9585 | 158.3955 |
| Kernel p99 latency, µs | 303.3540 | 181.3750 |

Throughput ratios use paired log samples, rather than ratios of these medians.
The lower bounds use sample standard deviation with denominator 19 and the
locked critical values 1.96 (socket) and 1.7291328 (kernel).

## Startup and memory costs

The kernel harness also records untimed startup and peak memory. These medians
show a startup and memory cost despite the warm throughput improvement.

| Kernel worker metric | Native | Stock |
| --- | ---: | ---: |
| Setup, ms | 30.749 | 61.652 |
| Activation, ms | 0.000125 | 25.919 |
| Cold request, ms | 104.606 | 104.906 |
| Cold start, ms | 135.333 | 168.171 |
| PHP peak memory, MiB | 12.000 | 14.000 |
| Process peak RSS, MiB | 59.313 | 63.211 |
| OPcache memory, MiB | 27.895 | 29.965 |

Setup, activation and cold request are separately recorded metrics; their medians
need not sum to the median cold start. The socket harness does not report these
startup/memory metrics, so these figures must not be presented as socket results.

## Evidence and provenance

Host: Apple M1 Pro, 16 GiB, macOS 15.6; PHP 8.4.7 arm64 and Laravel 13.46.0.
Kernel execution ran 2026-12-12 09:39:52.531144–09:43:04.479809 UTC; socket execution
ran 09:43:04.481526–09:46:40.324097 UTC, as recorded by the sequential runner.
Both modes used the same PHP executable, dependencies, synthetic application,
payload and application configuration. The two startup-only harness patches add
assertions before timing and reporting after timing; they preserve timed work,
verification and statistics.

Raw result files are **verbatim originals**, with no redactions:

| Evidence | SHA-256 |
| --- | --- |
| [Kernel raw JSON](results/elide-60-attempt1-d936ad0-kernel-php84-laravel13.json) | `63d82507a5d23915f6c09e912284a5f98bae53a1ec8d49b725f59fac10465656` |
| [Socket raw JSON](results/elide-60-attempt1-d936ad0-socket-php84-laravel13.json) | `868ed8204f8cacd089abecc29ff03eb1f9521b729b9f3f8e0e123df17067fc1e` |
| [Ready manifest](results/elide-60-attempt1-d936ad0-ready.json) | `7947ef788742c76628d4f09211bfb7a19e54e7db45cd82e0fd5738a5397214c2` |
| [Sequential runner](results/elide-60-attempt1-d936ad0-run.py) | `4f555b1573f0c574219b6c729e2a0155699c6e5f5abb97cfd41fdd3ac92fb462` |

Additional public evidence:

- [Independent audit](results/elide-60-attempt1-d936ad0-independent-audit.json) and [auditor script](results/elide-60-attempt1-d936ad0-independent-audit.py) independently recompute acceptance. The socket lower bound misses the target by 0.204154 percentage points.
- [Independent post-run source proof](results/elide-60-attempt1-d936ad0-independent-source-postproof.json) confirms all 268 frozen input hashes and 234 Git source checks; ready manifest, runner and dependency lock remained unchanged.

- [Exact measurement dependency lock](results/elide-60-attempt1-d936ad0-dependencies.composer.lock), SHA-256 `df62f37036ec4afccb5bcda205e4a4b56f53241489aaf7c4998061a2ac80d506`, records all 86 production/development package versions and source references. This is the **historical measurement lock**: its Composer content-hash is stale after the PHP constraint edit. Its bytes are retained unchanged; it is not the current project installation lock. The complete lock was audited for private paths, repositories and credentials before publication; all package sources are public OSS.

- [Pre-run source proof](results/elide-60-attempt1-d936ad0-head-source-proof.json): 234 unchanged source files checked against the candidate; the ready manifest inventories 268 frozen inputs.
- [Startup readiness](results/elide-60-attempt1-d936ad0-startup-readiness.json), [execution record](results/elide-60-attempt1-d936ad0-execution.json) and [runner summary](results/elide-60-attempt1-d936ad0-summary.json).
- [Kernel startup patch](results/elide-60-attempt1-d936ad0-application.php.startup.patch) and [socket startup patch](results/elide-60-attempt1-d936ad0-http.php.startup.patch).
- [Evidence manifest](results/elide-60-attempt1-d936ad0-evidence-manifest.json) records original and published hashes for supporting artifacts. All published supporting artifacts are verbatim; none required path-only redaction. The manifest retains original and published hashes. The loader bridge body is withheld because it contains a local absolute home path; its hash remains in the ready manifest.

The workload uses real loopback TCP/HTTP/1.1 with a custom single persistent PHP
worker, concurrency eight and serial kernel execution. It exercises DI,
controllers, middleware, validation, jobs, events and scoped resets, without a
database or external services. Socket timing includes transport and complete
handle/terminate/reset work; response verification runs outside timing. These
results describe this public synthetic persistent-worker workload and host.
They establish no universal Laravel, PHP-FPM or Octane speedup.
