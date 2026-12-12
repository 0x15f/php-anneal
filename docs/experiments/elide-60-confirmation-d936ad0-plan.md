# Locked confirmation: d936ad0, attempt 1

**Locked 2026-12-12 09:35:41 UTC, before timing. Results unknown.** This selects
one execution of each stage in the [fixed general protocol](elide-60-plan.md).
Exploratory observations remain separate and cannot enter confirmation samples.

Candidate: `d936ad04c4e7ace596630cd8e139c8b498ea43b9`, compiler
`0.1.0-alpha.2-dev`, FORMAT **81**. Compare native Laravel with the existing
**stock** configuration. All eight supported combinations passed
[exact-source CI](https://github.com/0x15f/elide/actions/runs/48955975466).
Local functional tests, PHPStan, Pint, lint and production-only installs passed.

Host: Apple M1 Pro, 16 GiB RAM, macOS 15.6; PHP **8.4.7 arm64**, Laravel
**13.46.0**. Shell uname reports x86_64; the PHP process reports arm64.
Both modes use the same PHP executable and public dependencies.

## Freeze and evidence

Execution directory: `/private/tmp/elide-formal-d936ad0-attempt1`.
Frozen tree: its `frozen` subdirectory. Every Elide PSR-4/class-map entry selects
frozen source; unexpected eager Elide classes reject startup. `ready.json`
inventories 268 frozen inputs and the exact argv/output paths; its Git audit
verifies 234 unchanged files against the candidate. The two recorded harness
patches add only assertions before timing and reporting after timing. Application
work, payload, configuration, timed loops, verification and statistics are unchanged.

| Frozen record | SHA-256 |
| --- | --- |
| Ready manifest | `7947ef788742c76628d4f09211bfb7a19e54e7db45cd82e0fd5738a5397214c2` |
| Sequential runner | `4f555b1573f0c574219b6c729e2a0155699c6e5f5abb97cfd41fdd3ac92fb462` |
| Canonical kernel | `64191b402fea03884339b7adc457bbe321b1f942410c5d9601fa31fd21b377ef` |
| Patched kernel | `2cd8c68f9b0411a2b2c5b816af1384097894107b53f46fb6331b83f617ad73ce` |
| Canonical socket | `f650bc0e1b750b950eeeed2d6126291739d3247b8ccd9dedf12a03803d1d094d` |
| Patched socket | `05ae419a52fc75377f7738079827cedd7abc82d996902f5a27c4f03382c89ad5` |

The manifest also hashes the dependency lock, loader bridge, startup patches and
startup evidence. The untimed 1,024-cycle probe passed all plans, five cached
validation paths, eight method targets and frozen source ownership. Every measured
worker repeats these startup checks. These hashes identify retained local files;
public evidence must preserve provenance and disclose any path-only redaction.

## Fixed run

Run kernel once, then socket once, including after a statistical kernel failure.
Stop only for correctness, startup/source/runtime failure or crash; retain partial
evidence. Outputs must not exist before launch. No interim ratios, optional
stopping, sample exclusions, pooling or favorable reruns.

From the frozen tree, propagate all four settings to every fresh process:

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M benchmarks/application.php --cached-graphs --requests=18000 --confirm=stock --json
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M benchmarks/http.php --mode=stock --pairs=20 --requests=20000 --concurrency=8 --warmup=256
```

Both stages use 20 pairs / 40 fresh processes or workers, alternating native/stock
then stock/native. Kernel: 1,024 warmup cycles, 18,000 measured cycles per process,
**720,000 measured cycles** total. Socket: 1,024 internal plus 256 network warmups,
20,000 measured requests at concurrency eight per worker, **800,000 measured
responses** total. Verify every response/status/scope/job/event result outside timing.

Launch `python3 /private/tmp/elide-formal-d936ad0-attempt1/run.py` once. Retain
`kernel.json`, `kernel.err`, `socket.json`, `socket.err`, `execution.json`, all raw
samples/ratios, runtime/readiness/source checks and UTC observations. Distinguish
harness timestamps from observations. Keep all other agent CPU workloads off the
host throughout both stages.

## Acceptance

For `x = log(stock throughput / native throughput)` use sample sd with denominator
19. Geometric mean is `exp(mean(x))`. Kernel lower is
`exp(mean(x) - 1.7291328 * sd(x) / sqrt(20))`; socket conservative lower is
`exp(mean(x) - 1.96 * sd(x) / sqrt(20))`. Require **socket lower >= 1.60** and all
correctness/fixed-design checks. Report kernel 1.60 separately. Neither a mean
above 1.60 nor legacy 1.30 acceptance substitutes. Independent audit must recompute
both bounds from all 40 samples and verify pairing, order, counts, flags, readiness,
hashes and source identity.

Scope: the same public synthetic workload, real loopback TCP/HTTP/1.1 and custom
single persistent PHP worker with serial kernel execution. No database/external
service work. No universal, FPM or Octane performance claim.
