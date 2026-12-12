# Draft: 60% HTTP throughput confirmation

**Not locked. No candidate is selected and no confirmation is authorized by this draft.** Fill in and commit the candidate revision, lock timestamp, source/harness differences, and run identifiers after exploratory work and correctness checks, before starting either fixed confirmation. The published alpha passed the 30% criterion; its kernel and socket lower bounds of 1.49035949 and 1.42771534 do not meet this new 1.60 target.

## Exploration and candidate selection

Exploratory measurements may guide implementation and candidate selection, but must be labeled exploratory and kept separate from confirmation artifacts. Record source revisions, settings, sample counts, and outcomes, including unfavorable results. Do not pool exploratory samples into confirmation or relabel an exploratory success as confirmation. Run performance work serially on the host; arrange the benchmark slot before any load.

Before locking, identify one stock compiler candidate and baseline native Laravel, establish correctness on the supported PHP/Laravel matrix, and check specialization readiness. Keep the existing independently synthetic public fixture, request payload, application work, and correctness checks. Freeze source, dependencies, flags, pair counts, warmup, timing boundary, and thresholds together. The lock must record full candidate SHA, compiler version/FORMAT, PHP/Laravel versions, host, UTC timestamp, and unique output filenames. Candidate and lock identifiers remain unset in this draft.

## Fixed design after lock

Use PHP 8.4.7 and Laravel 13.46.0 with these parent/worker settings:

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M
```

Run the kernel confirmation once, then the socket confirmation once, including after a kernel threshold failure provided correctness remains valid:

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M benchmarks/application.php --cached-graphs --confirm=stock --requests=18000 --json
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M benchmarks/http.php --mode=stock --pairs=20 --requests=20000 --concurrency=8 --warmup=256
```

Each uses 20 fresh-process/worker pairs alternating native/stock then stock/native (ABBA across adjacent pairs). Kernel processes execute 1,024 warmup requests and 18,000 measured cycles, for 720,000 measured cycles total. Socket workers execute 1,024 internal warmup requests, 256 network warmup requests, and 20,000 measured network requests at concurrency eight, for 800,000 measured responses total.

Preserve all 40 raw samples and 20 paired ratios per run. Record effective runtime settings, readiness, response hashes, execution order, source identity, and UTC start/end observations. Clearly distinguish observation times from timestamps captured by the harness. Verify exact kernel response streams and complete socket response/status/scope/job/event correctness; verification stays outside timing. Startup/readiness telemetry must stay outside timed cycles.

For each pair set `x = log(stock throughput / native throughput)`. Use sample standard deviation with denominator n−1. Report the geometric mean `exp(mean(x))` and independently compute:

```text
Kernel lower bound = exp(mean(x) - 1.7291328 * sample_sd(x) / sqrt(20))
Socket lower bound = exp(mean(x) - 1.96 * sample_sd(x) / sqrt(20))
```

The kernel multiplier is the one-sided 95% Student t value for 19 degrees of freedom. Socket retains the conservative 1.96 multiplier. The new target requires a **socket lower bound ≥ 1.60**, not merely a point estimate ≥ 1.60. Report kernel success against 1.60 separately; it cannot substitute for socket success. The existing kernel `accepted` and socket `accepted_30_percent` fields retain their 1.30 semantics. Socket `accepted_60_percent` applies the 1.60 rule and remains false for smoke or diagnostic runs or insufficient pairs. Neither legacy acceptance field proves the new target.

## Stopping, evidence, and scope

Finish the fixed counts without interim acceptance decisions, optional stopping, sample removal, or favorable reruns. Retain failure outcomes. Invalid responses, crashes, or lifecycle mismatches are correctness failures, not slow samples to exclude. If interrupted, preserve partial evidence and document why; a replacement requires a separately locked plan. Later source changes require a new candidate and new plan, while retaining every previous result.

Store new evidence under unique filenames separate from all historical and alpha artifacts. Report ratio bounds, throughput/latency medians, startup and memory costs where captured, source/harness changes, and all outcomes. Do not claim the 60% goal until independently checked fixed socket evidence satisfies it.

Scope remains the same public synthetic fixture through actual loopback TCP/HTTP/1.1 and a custom single persistent PHP worker with serial kernel execution. The workload has FormRequest validation, dependency injection, middleware, synchronous jobs, events, termination, and scoped reset, without database or external service work. Results do not establish FPM/Octane performance or a universal production application gain. Statistical bounds are not guarantees for future runs or other workloads.
