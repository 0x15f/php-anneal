# Elide HTTP confirmation plan

This plan is committed before either confirmation starts. The candidate revision identifies the compiler and harness source; the plan-only commit does not change that source. No result is claimed by this plan.

- `candidateRevision`: `8a4f158d7c12e8c73f0b9443550bfacf09bd8c4b`
- `lockedAtUtc`: `2026-12-12 04:53:08 UTC`
- Compiler version: `0.1.0-alpha.1`.
- Candidate: `stock`, compiler FORMAT 78, including validation-result specialization, DI guard hoisting, and rejection of unsupported property hooks.
- Comparison: native Laravel using the same fixture and installed dependency versions.
- Runtime: PHP **8.4.7**, Laravel **13.46.0**.

Use these flags for the benchmark parent and PHP workers:

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M
```

Record the exact source revision, runtime, dependency versions, host, UTC start/end timestamps, and effective OPcache/JIT settings with the results. Run performance work serially on the host. Correctness checks must pass before timing.

## Workload and scope

Use the existing independently synthetic public application fixture without changing its request content or application work. It exercises FormRequest validation, controller dependency injection, transient and cached dependencies, global and route middleware, events, synchronous jobs, HTTP kernel termination, and scoped-instance reset. No private application source or data is used. There is no database or external service workload.

The kernel benchmark measures request construction, handling, termination, and scoped reset in-process. The socket benchmark measures actual loopback TCP and HTTP/1.1 through the existing custom single persistent PHP worker. Application and kernel objects survive socket requests; scoped instances reset after every request. Kernel execution remains serial at client concurrency eight. This lifecycle is not FPM or Octane, and neither result establishes a universal production application speedup.

Keep response verification outside timing and retain the existing complete response and scope-counter checks. An invalid response, missing request, lifecycle mismatch, or crash is a correctness failure, not a sample to exclude.

## Fixed kernel confirmation

Run once:

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M benchmarks/application.php --cached-graphs --confirm=stock --requests=18000 --json
```

Use **20 fresh-process pairs**, each containing native and stock exactly once. Let A be native and B be stock: pair order alternates AB, BA, repeated ten times, producing ABBA blocks. Each process executes **1,024 warmup requests** and **18,000 timed requests**. Preserve all 40 process samples and 20 paired ratios.

For each pair, let `x = log(stock throughput / native throughput)`. Report `exp(mean(x))` and the one-sided 95% Student t lower bound with 19 degrees of freedom:

```text
exp(mean(x) - 1.7291328 * sample_sd(x) / sqrt(20))
```

The kernel target passes only if this lower bound is **at least 1.30**. Report latency percentiles, startup costs, and memory separately. A kernel pass cannot substitute for a socket pass.

## Fixed socket confirmation

Run once after the kernel confirmation, including if the kernel threshold fails, provided correctness remains valid:

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M benchmarks/http.php --mode=stock --pairs=20 --requests=20000 --concurrency=8 --warmup=256
```

Use **20 fresh-worker pairs**, with the same AB, BA ordering as the kernel run. Each worker executes **1,024 internal warmup requests**, **256 network warmup requests**, and **20,000 timed network requests** at concurrency **eight**. Preserve all 40 worker samples and 20 paired ratios. Client wall-clock timing includes scheduling, TCP/HTTP transfer, complete kernel handling, termination, and scoped reset; verification is excluded.

Use the same paired log ratios and report the geometric mean ratio and the preregistered conservative lower bound:

```text
exp(mean(x) - 1.96 * sample_sd(x) / sqrt(20))
```

The real socket HTTP target passes only if this lower bound is **at least 1.30**. Report this outcome independently from the kernel outcome. A 60% gain remains a separate stretch target; do not infer it from passing the 30% criterion.

## Stopping and reporting

Complete the fixed counts without interim acceptance decisions, optional stopping, sample removal, or rerunning to obtain a favorable outcome. Preserve raw outputs and report every planned outcome, including failures. If an external interruption prevents completion, retain the partial output and document the cause; any replacement requires a separately recorded plan and must not silently replace the interrupted run.

Retain every prior confirmation, including failed kernel and socket results, under their existing filenames. Store these new confirmations in separate files tied to `candidateRevision`. Report source and harness differences, including the increase from 5,000 to 20,000 timed socket requests per worker, alongside the historical outcomes. Do not claim a current throughput improvement until the corresponding fixed confirmation finishes and its correctness and acceptance calculations have been checked.

## Pre-measurement integration note

Before any confirmation ran, concurrent documentation-site and branding commits were merged. The compiler and harness source is byte-identical to `5bece77bd4472395035d18ae3095b4e274bbb246`; the candidate revision above includes the integrated package metadata and site exclusions. Pair counts, workload, flags, acceptance rules and stopping conditions are unchanged.
