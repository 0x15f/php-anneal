# HTTP throughput confirmation plan

Locked before the final runs at **2026-12-12 02:54:15 UTC**. These are synthetic public fixtures; no private application code or data is used.

The selected candidate is **stock**. The baseline is native Laravel. The runtime is PHP 8.4.7 with Laravel 13.46.0 and these flags:

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M
```

The first kernel confirmation is retained, including its failure to satisfy the acceptance criterion. Its geometric mean throughput ratio was **1.4240985736627243**, its one-sided lower bound was **1.26512046522813**, and `accepted` was **false**. The original is `/private/tmp/anneal-stock-confirmation.json`; the retained repository copy is `docs/experiments/results/http-kernel-initial-confirmation-php84-laravel13.json`.

The next confirmation uses revised compiler source and a longer, fixed measurement batch. Request content and application work stay the same: request construction, Laravel HTTP kernel handling, FormRequest validation, controller dependency injection, middleware, events, sync jobs, termination, and scoped-instance reset. Response verification remains outside timing. Source changes and measurement changes must be reported alongside both outcomes.

## Kernel confirmation

Run the following once after correctness checks pass:

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M benchmarks/application.php --cached-graphs --confirm=stock --requests=18000 --json
```

Use 20 fresh-process native/stock pairs, alternating native-first and stock-first. Each process has 1,024 warmup requests and 18,000 timed requests. Preserve every raw process sample and pair in a new result file, separate from the first confirmation.

For each pair, take the logarithm of stock throughput divided by native throughput. Report the exponential of the mean log ratio and this one-sided 95% Student t lower bound:

```text
exp(mean(log ratios) - 1.7291328 * sample_sd(log ratios) / sqrt(20))
```

Accept the kernel target only if the lower bound is at least **1.30**. Report latency percentiles and cold-start costs separately. This measures a synthetic in-process HTTP kernel, without network transport.

## Socket confirmation

Run the following once after the kernel confirmation, without concurrent performance work:

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M benchmarks/http.php --mode=stock --pairs=20 --requests=5000 --concurrency=8 --warmup=256
```

Use 20 fresh-worker AB/BA pairs and the same application fixture. Each worker retains the fixture's 1,024 internal warmup requests, then receives 256 network warmup requests and 5,000 timed requests at concurrency 8. Preserve every raw process sample and paired ratio in a separate result file. Timing includes real loopback TCP and HTTP transfer through one persistent PHP worker, complete kernel handling, termination, and scoped reset; response verification is excluded. This is a custom worker, not FPM or Octane.

Use the same paired log-ratio calculation, with the conservative **1.96** multiplier. Accept the socket target only if its lower bound is at least **1.30**. Report the socket outcome independently of the kernel outcome.

## Stopping and reporting

Do not optionally rerun either confirmation until a favorable result appears. Keep failed results and report all planned outcomes. A crash or invalid response is a correctness failure, not an excluded slow sample. If an external interruption prevents completion, retain the partial output, document the interruption, and record any replacement run as a new run rather than silently replacing it.
