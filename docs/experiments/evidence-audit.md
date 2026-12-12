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

for path in sorted(Path("docs/experiments/results").glob("http-*.json")):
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
