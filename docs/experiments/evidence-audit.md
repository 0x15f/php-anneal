# Current alpha HTTP evidence audit

The new alpha artifacts were copied byte-for-byte from the completed formal runs into [kernel JSON](results/elide-alpha-kernel-php84-laravel13.json) and [socket JSON](results/elide-alpha-socket-php84-laravel13.json). This audit performed no load or reruns and did not change any historical artifact.

| Current run | Samples / pairs | Requests per sample | Recomputed geometric mean | Recomputed lower bound | Decision |
| --- | --- | --- | --- | --- | --- |
| Alpha kernel | 40 / 20 | 18,000 | 1.5019368510918372 | 1.4903594875355215 | Pass |
| Alpha socket | 40 / 20 | 20,000 | 1.4454029827150088 | 1.427715336967349 | Pass |

Kernel geometric mean differs from the stored value by floating-point rounding only. The formulas retain the planned paired sample standard deviation and kernel 1.7291328 / socket 1.96 multipliers. Both lower bounds exceed 1.30; neither geometric mean reaches 1.60. The 60% stretch target is unmet.

All counts and stored paired ratios match raw values. Kernel pair order and chronological sample order alternate AB/BA. Socket execution_order contains 40 records, matching raw row pair/mode/order/start/end metadata, alternating AB/BA with monotonically non-overlapping worker timestamps. Socket records span 2026-12-12T05:05:46.133013Z through 2026-12-12T05:09:24.296572Z. Kernel start/completion were observed at 05:01:15/05:04:53 UTC; the artifact does not contain an exact kernel end timestamp.

Each run reports PHP 8.4.7, Laravel v13.46.0, OPcache and JIT enabled, CLI OPcache 1, file-update protection 0, tracing JIT, and buffer 64M consistently across all samples. Every stock sample reports validation_success_ready and validation_results_ready true; both are null for native. Stock cached_graph_ready and pure_graph_ready remain null. Socket internal_warmup_requests is 1,024 in every sample, with 256 network warmup requests in options. There are 720,000 measured kernel cycles and 800,000 measured socket responses; every socket pair exceeds 1.30. Common response hashes are given in the [report](http-throughput.md). Kernel hashes are exact streams; socket hashes are canonical after the harness's response and sequence checks.

Report throughput, latency, startup, and memory medians were derived independently from the raw samples. Socket startup/memory telemetry is absent. Source provenance identifies candidate `8a4f158d7c12e8c73f0b9443550bfacf09bd8c4b`, compiler 0.1.0-alpha.1 / FORMAT 78, and execution HEAD `658b670`; compiler and harness source are identical between those commits. The separate [fixed plan](elide-confirmation-plan.md) records the pre-measurement lock. Source revision and host details are provenance supplied separately from the JSON, rather than new runtime measurements.

File SHA-256 checksums:

- Kernel: `f148d1143133a58d2f6a78c8518e4c04dbbe83a04579032f8ac146fd0ca55e1a`
- Socket: `cee12a2355741863162b2d000bd5d4d6750f0bcbc74d976ff9ba7d56e6f85877`

The 30% real HTTP criterion is now met for this public synthetic loopback workload through the custom single persistent worker. This supplies no FPM/Octane, database-heavy, universal application, or model-derived performance guarantee. Historical socket failure remains valid for its own source/harness/counts and is preserved below.

# Historical HTTP evidence audit

This audit recomputes the three retained HTTP confirmations from raw per-process throughput values. It runs no benchmark, changes no raw artifact, and supplies no performance evidence for the current compiler source. The artifacts describe historical synthetic workloads; they do not establish a general application speedup.

| Retained run | Pairs / samples | Requests per sample | Geometric mean ratio | Recorded-rule lower bound | Bound ≥ 1.30 |
| --- | --- | --- | --- | --- | --- |
| Initial kernel | 20 / 40 | 1,800 | 1.4240985736627243 | 1.26512046522813 | Fail |
| Final kernel | 20 / 40 | 18,000 | 1.5747569525766145 | 1.3966337591272175 | Pass |
| First socket | 20 / 40 | 5,000 | 1.0822165921688374 | 0.8431987144547546 | Fail |

The socket lower bound differs from the serialized value by floating-point rounding only. No arithmetic or table-median error was found in [the throughput report](http-throughput.md). Every numeric kernel summary median matches its raw samples. Socket throughput and latency medians also match. Initial and final kernel runs cover 72,000 and 720,000 timed cycles respectively; socket samples cover 200,000 measured network requests, excluding warmup.

Both kernel artifacts retain alternating native/stock then stock/native order, with exactly one of each mode per numbered pair. Raw sample order and pair throughput values agree. This is alternating AB/BA (an ABBA sequence across adjacent pairs). Socket data retain both modes for pair IDs 0–19 and reproduce every stored paired ratio, but serialize modes separately and contain no execution-order field or timestamps. Socket AB/BA order is supported by the harness and plan, not independently attested by this artifact.

All 40 samples in each run report PHP 8.4.7 and JIT enabled. Both kernel artifacts also explicitly report OPcache enabled, and all 20 stock samples in each report validation-success specialization ready. Socket samples lack explicit OPcache, specialization-readiness, activation-time, and internal-warmup fields. The harness propagates OPcache/JIT settings and exports the application bootstrap through the boundary after its cold request and 1,024 internal warmup cycles; its options record another 256 network warmup requests. These are harness/plan facts, not additional runtime telemetry in the socket artifact.

Each artifact has one common response hash across both modes: initial kernel `a69df2274b6c07c7aba4bd567c2abe7f554112474a86f038b11051307cd40b91`; final kernel `014a5c47bedcdf74f0633475b98108c845fbd2899ea75a88547ab2b4874d3a53`; socket `5578afe97fbab80710026af8fdcfe9c24def2d0fc6f77c7ebb95ae0804e5214b`. Cross-run hashes need not match: kernel stream lengths differ, and socket hashes normalize verified sequence fields. Hash equality and harness checks support correctness of this fixture, not equivalence for arbitrary requests.

The harness retains the application and kernel within a sample, terminates each request, and resets scoped instances. Socket kernel execution remains serial inside one custom persistent worker despite concurrency eight. This does not reproduce FPM or Octane lifecycle behavior. The kernel activation/startup and memory penalties are correctly reported separately from warm throughput. Raw files do not themselves attest host isolation, exact execution date, Laravel version, source identity, or preregistration chronology; those depend on provenance records and source history.

The kernel rule uses paired log ratios with sample standard deviation (denominator n−1) and the one-sided 95% Student t critical value 1.7291328 for 19 degrees of freedom. Socket uses the preregistered conservative multiplier 1.96 rather than that t critical value. These bounds are statistical calculations under assumptions about the paired observations, not guarantees about future runs or other workloads. No serial-dependence or host-drift adjustment is supplied by the raw data.

The historical final kernel passes its rule. The initial kernel and socket confirmations fail theirs and must remain visible. A 30% real HTTP throughput improvement remains **unproven**, as does the 60% stretch target. A client-loop correction or short diagnostic cannot change the failed socket outcome or establish performance of revised source.

Reproduce the ratio calculation from the repository root with Python's standard library:

```python
import json, math, statistics
from pathlib import Path

paths = Path("docs/experiments/results")
for path in sorted([*paths.glob("http-*.json"),
                    *paths.glob("elide-alpha-*.json")]):
    data = json.loads(path.read_text())
    socket = "raw" in data
    rows = data["raw"] if socket else {
        mode: [r for r in data["samples"] if r["mode"] == mode]
        for mode in ("native", "stock")
    }
    key = "pair" if socket else "trial"
    native = {r[key]: r for r in rows["native"]}
    stock = {r[key]: r for r in rows["stock"]}
    assert len(native) == len(stock) == 20
    assert native.keys() == stock.keys()
    logs = [math.log(stock[i]["throughput"] / native[i]["throughput"])
            for i in sorted(native)]
    mean = statistics.mean(logs)
    multiplier = 1.96 if socket else 1.7291328
    lower = math.exp(mean - multiplier * statistics.stdev(logs)
                     / math.sqrt(len(logs)))
    print(path.name, math.exp(mean), lower, lower >= 1.30)
```
