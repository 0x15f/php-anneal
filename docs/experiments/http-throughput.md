# HTTP throughput confirmation report

**Current alpha confirmation: kernel and real loopback HTTP both pass the preregistered 30% threshold.** These results apply to the public synthetic fixture and custom single persistent PHP worker described below. They establish neither FPM/Octane performance nor a universal production application gain. The **60% stretch target remains unmet**.

The candidate is compiler **0.1.0-alpha.1, FORMAT 78**, `stock` versus native Laravel, at source revision `8a4f158d7c12e8c73f0b9443550bfacf09bd8c4b`. The [new fixed plan](elide-confirmation-plan.md) was locked at 2026-12-12 04:53:08 UTC and committed before timing; execution HEAD was `658b670`, with identical compiler and benchmark source. This candidate includes validation-result specialization and DI guard hoisting. The socket client-loop correction also separates this harness from the failed historical socket run; socket batches increased from 5,000 to 20,000 requests. These combined changes prevent attributing the gain to any one optimization.

Runtime and recorded worker flags: **PHP 8.4.7, Laravel 13.46.0**, OPcache enabled, CLI OPcache `1`, file-update protection `0`, tracing JIT enabled with a `64M` buffer. Host: macOS 15.6, arm64. Runs executed serially on 2026-12-12 UTC. Kernel start was observed at 05:01:15 UTC and completion observed at 05:04:53 UTC; these are observation times, not per-process timestamps. Socket worker timestamps span **05:05:46.133013–05:09:24.296572 UTC** and are retained in the raw JSON.

| Current alpha measurement | Native median throughput | Stock median throughput | Paired geometric mean ratio | Lower bound | Decision | Raw evidence |
| --- | --- | --- | --- | --- | --- | --- |
| In-process HTTP kernel | 4,074.09 cycles/s | 6,123.69 cycles/s | 1.50193685 (+50.2%) | 1.49035949 (+49.0%) | **Pass** | [40 samples / 20 pairs](results/elide-alpha-kernel-php84-laravel13.json) |
| Real loopback HTTP | 3,573.57 requests/s | 5,188.80 requests/s | 1.44540298 (+44.5%) | 1.42771534 (+42.8%) | **Pass** | [40 samples / 20 pairs](results/elide-alpha-socket-php84-laravel13.json) |

All fixed pairs completed, with no samples removed. Each kernel process measures 18,000 cycles after 1,024 warmup requests: **720,000 timed cycles** total. Each socket worker receives 1,024 internal warmup requests, 256 network warmup requests, and 20,000 measured requests at concurrency eight: **800,000 verified measured HTTP responses** total. Both designs alternate native/stock then stock/native. Every socket pair exceeds 1.30, independently of the aggregate acceptance calculation.

Both modes perform identical fixture work: FormRequest validation, controller dependency injection, transient and cached dependencies, middleware, synchronous jobs, events, termination, and scoped reset. Verification occurs outside timing. The socket client uses actual loopback TCP/HTTP/1.1 and wall-clock timing including scheduling and transport, with a serial kernel inside a persistent worker. There is no database, storage, or external service workload. All 40 samples per run report the expected runtime settings; all 20 stock samples report both validation-success and validation-result specialization ready. Native readiness fields remain null. Cached/pure graph readiness fields are null for this stock mode and are not claimed as activated.

Kernel responses share exact stream hash `014a5c47bedcdf74f0633475b98108c845fbd2899ea75a88547ab2b4874d3a53`. All socket samples share canonical hash `3429f8f40f34b82362d21c53ab7f904e7c4c6a0a04ea6e9a29e8005401a783e9`, after the existing full-response and contiguous scope/job/event checks and sequence normalization.

The calculation uses paired logs `x = log(stock/native)` and `exp(mean(x))`. Kernel lower bound: `exp(mean(x) - 1.7291328 * sample_sd(x) / sqrt(20))`; socket lower bound uses the preregistered conservative multiplier **1.96**. Each must reach **1.30** independently. These are statistical bounds for the observed design, not guarantees for future workloads. Throughput medians above differ from the paired geometric means.

| Current alpha metric, median across processes | Native | Stock |
| --- | --- | --- |
| Kernel p50 / p95 / p99, µs | 242.67 / 257.85 / 285.96 | 160.96 / 171.96 / 195.27 |
| Socket transfer p50 / p95 / p99, µs | 1,827.0 / 3,781.0 / 4,010.5 | 1,215.5 / 2,499.0 / 2,653.0 |
| Kernel activation, ms | <0.001 | 34.59 |
| Kernel setup, ms | 30.11 | 66.75 |
| Kernel cold first request, ms | 104.02 | 105.25 |
| Kernel cold start, ms | 134.16 | 175.61 |
| Kernel peak PHP allocation, MiB | 12 | 16 |
| Kernel peak RSS, MiB | 59.20 | 65.68 |
| Kernel OPcache allocation, MiB | 27.87 | 31.75 |

Latency values are medians of per-process percentiles, not pooled percentiles. Startup metrics are separately calculated medians and need not sum. Stock adds startup and memory costs while improving warm throughput. PHP allocation, RSS, and OPcache allocation are distinct measures and must not be added together. Socket startup/memory metrics were not captured and are not inferred from kernel measurements. [Independent evidence audit and reproduction](evidence-audit.md).

## Historical confirmations retained unchanged

The remaining sections describe earlier source and harness versions. Their failures and successes remain separate historical outcomes; statements that the socket threshold was unproven refer to those earlier confirmations.

**Status: the in-process kernel confirmation passes; the socket confirmation fails its 30% threshold.** The kernel result establishes a gain for the synthetic in-process workload only. Preserve the initial failed confirmation and report the socket outcome separately. A suspected client scheduling problem is under investigation; the failed socket samples remain intact.

The selected candidate is `stock`, compared with native Laravel. The measured source is [commit 5b0ab670f379c312c4977052112c0b3b0cc8828b](https://github.com/0x15f/elide/tree/5b0ab670f379c312c4977052112c0b3b0cc8828b). The [preregistered confirmation plan](https://github.com/0x15f/elide/blob/5b0ab670f379c312c4977052112c0b3b0cc8828b/docs/experiments/http-confirmation-plan.md) fixes the candidate, counts, pair order, acceptance thresholds, and stopping rule before the final runs. Both recorded runs completed all fixed pairs without dropping samples. The socket harness is being investigated separately before any further confirmation.

## Runtime and workload

Runtime: **PHP 8.4.7, Laravel 13.46.0**, with these exact flags for the parent and worker PHP processes:

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M
```

Host: macOS 15.6 on arm64; execution date: 2026-12-12 UTC. Performance runs execute serially, without another benchmark competing for CPU. Native and compiled samples use fresh processes; each pair alternates native-first and stock-first order.

The application fixture is independently synthetic and public. The workload remains the same across native and compiled modes: a POST `/bench` route with FormRequest validation of a trimmed name and three nested item counts; controller dependency injection; transient and cached service dependencies; global and route middleware; synchronous jobs; events; kernel termination; and scoped-instance reset. Both modes execute the same work and preserve live container bindings, callbacks, request data, and lifetime behavior. The socket client sends JSON to preserve the same typed numeric payload values.

There is no database, external network service, storage workload, or private application code/data. The kernel benchmark times request creation, handling, termination, and scoped reset in-process. The socket benchmark adds actual loopback TCP and HTTP/1.1 transport through a custom single persistent PHP worker. Application and kernel objects survive socket requests, while scoped instances reset after each request. Kernel execution is serial even when eight client connections are active. This is **not FPM, Octane, a production web server, or evidence of the same gain in an application dominated by database or external I/O**.

Every response is checked outside timing. The kernel benchmark requires exact response streams. The socket benchmark checks every status and complete JSON body, verifies unique contiguous scope counters and corresponding job/event results, then compares canonical hashes with only those verified sequence values normalized. Report correctness failures rather than dropping samples.

## Retained initial confirmation

The [initial kernel confirmation raw results](results/http-kernel-initial-confirmation-php84-laravel13.json) measured a geometric mean throughput ratio of **1.4240985736627243** (**+42.4%**), with a one-sided 95% lower bound of **1.26512046522813** (**+26.5%**). Its `accepted` result is **false** because the lower bound does not reach 1.30.

That run used earlier compiler source and shorter measurement batches. The revised source and longer, fixed final batches are a new confirmation, not a replacement for the failed result. The final batch measures 18,000 requests per process versus 1,800 in the initial confirmation; it also uses the revised compiler source linked above. The revised validation path proves array-only attribute lookup and reuses pure size calculations; runtime helper and live string-cache guards remain enabled.

The retained initial run reports peak PHP allocation of **12 MiB native versus 16 MiB stock**. This is an allocation baseline, not a claim about final-run memory. PHP allocation, process RSS, and OPcache allocation measure different things and must not be added together.

## Final fixed runs

| Measurement | Native throughput | Stock throughput | Paired geometric mean ratio | One-sided lower bound | Acceptance | Raw evidence |
| --- | --- | --- | --- | --- | --- | --- |
| Final in-process HTTP kernel | 2,549.45 cycles/s | 3,942.95 cycles/s | 1.57475695 (+57.5%) | 1.39663376 (+39.7%) | **Pass** | [40 process samples and 20 pairs](results/http-kernel-final-confirmation-php84-laravel13.json) |
| First loopback socket HTTP | 2,566.31 requests/s | 3,094.26 requests/s | 1.08221659 (+8.2%) | 0.84319871 (−15.7%) | **Fail** | [40 worker samples and 20 pairs](results/http-socket-final-confirmation-php84-laravel13.json) |

Native/stock throughput columns report medians of per-process throughput; these are distinct from the paired geometric mean. The kernel ratio and bound were independently recomputed from all 20 raw pairs. Include raw process samples, pair order, and response hashes in the linked artifacts. A kernel pass cannot substitute for a socket pass.

### Kernel confirmation

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M benchmarks/application.php --cached-graphs --confirm=stock --requests=18000 --json
```

The fixed design uses 20 fresh-process pairs, 1,024 warmup requests and 18,000 timed requests per process. For `x = log(stock throughput / native throughput)`, the reported paired ratio is `exp(mean(x))`; the one-sided 95% Student t lower bound is `exp(mean(x) - 1.7291328 * sample_sd(x) / sqrt(20))`. Acceptance requires that lower bound to reach **1.30**.

All 40 raw process samples report PHP 8.4.7, OPcache and JIT enabled, 18,000 measured requests, and the same response hash: `014a5c47bedcdf74f0633475b98108c845fbd2899ea75a88547ab2b4874d3a53`. All 20 stock samples report validation-success specialization ready. Pair order alternates as planned; each pair contains exactly one native and one stock sample. The raw data therefore cover 720,000 measured kernel cycles across both modes.

The following values are medians of the 20 per-process metrics for each mode. Latency percentiles are medians of process percentiles, not percentiles of pooled requests. Cold metric medians are calculated separately and need not add up.

| Kernel metric | Native | Stock |
| --- | --- | --- |
| Per-process throughput range, cycles/s | 860.65–3,177.73 | 1,558.80–4,788.39 |
| p50 latency, µs | 282.92 | 185.71 |
| p95 latency, µs | 746.31 | 448.21 |
| p99 latency, µs | 1,967.52 | 956.23 |
| Activation, ms | <0.001 | 66.54 |
| Setup, ms | 57.29 | 127.70 |
| Cold first request, ms | 184.89 | 237.74 |
| Cold start, ms | 247.34 | 359.42 |
| Peak PHP allocation, MiB | 12 | 16 |
| Peak RSS, MiB | 57.52 | 63.62 |
| OPcache allocation, MiB | 27.87 | 31.23 |

The stock mode saves warm execution time while increasing startup time and memory in this run. The broad throughput ranges remain visible in the retained samples; the acceptance decision uses paired log ratios rather than a favorable individual process. All fixed pairs completed; no samples were removed. Host throughput varied substantially, as shown by the full ranges.

### Socket confirmation

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M benchmarks/http.php --mode=stock --pairs=20 --requests=5000 --concurrency=8 --warmup=256
```

The fixed design uses 20 fresh-worker pairs. Each worker retains the fixture's internal 1,024-request warmup, then receives 256 network warmup requests and 5,000 measured requests at concurrency eight. Client wall-clock timing includes request scheduling, TCP/HTTP transfer, full kernel handling, termination, and scoped reset. Client response verification is excluded. Curl transfer latency includes queueing at the serial worker.

The paired geometric mean uses the same log ratios, with the preregistered conservative **1.96** confidence multiplier. Acceptance independently requires the lower bound to reach **1.30**. The single persistent worker lifecycle and loopback transport are part of the result's scope.

The first socket run completed all 20 pairs with correct response hashes and 5,000 measured requests per worker. Median transfer p50/p95/p99 were 2,281.5/5,602.5/8,972.5 µs native and 1,641.0/4,911.5/10,989.0 µs stock. Its paired geometric mean was +8.2%, with a lower bound of −15.7%; it fails acceptance. Some samples have low wall-clock throughput despite much lower median transfer latency. The client event loop is being investigated for scheduling gaps; this does not justify removing or relabeling the recorded failed result.

## Reporting decision

**Kernel: accepted. Socket: not accepted.** The final kernel geometric mean gain is 57.5%, with a one-sided lower bound of 39.7%; it passes the preregistered 30% threshold. This is an in-process HTTP kernel result, so a 30% real socket throughput claim remains unproven. Retain the failed initial result and the eventual socket result independently. The 60% stretch target remains **unproven**.

## Client-loop investigation

The socket client formerly called its wait operation after adding replacement handles, before driving those handles. Its running count also mixed libcurl's previous progress result with a manually incremented count. The corrected loop drives newly added handles before waiting and uses its owned handle set for liveness. This follows the [libcurl multi perform contract](https://curl.se/libcurl/c/curl_multi_perform.html). `tests/http-client-loop.php` checks the invariant with a deterministic driver; the legacy loop fails it.

A small live echo-server probe demonstrated the ordering difference but **did not reproduce long select stalls or establish a throughput gain from the fix**. The failed socket confirmation therefore remains a failed measurement; the loop correction is not evidence that its low result should be discarded. A separate instrumented two-pair server diagnostic found no waits over 100 ms and no client CPU ceiling. It suggested approximately 1.29× throughput, below the margin needed for a robust 30% claim. Those short instrumented timings are diagnostic, not an acceptance result.
