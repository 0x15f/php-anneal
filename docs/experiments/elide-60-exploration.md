# Exploration toward the 60% HTTP target

These measurements guide candidate selection. They are not the fixed confirmation
described in [the confirmation plan](elide-60-plan.md), and none establishes the
new acceptance criterion. The published alpha results remain separate.

## Socket exploration

These runs used the existing synthetic application, native Laravel baseline,
stock compiler configuration, PHP 8.4.7 / Laravel 13.46, OPcache and tracing JIT.
Each completed four alternating pairs of 10,000 requests per worker, concurrency
eight, 256 network warmup requests and 1,024 internal warmup requests. All 80,000
measured responses per run passed verification. Source ownership and effective
worker settings were checked; the runs used separate frozen source trees.

| Frozen candidate | Geometric throughput ratio | Median native req/s | Median compiled req/s | 60% accepted |
| --- | ---: | ---: | ---: | --- |
| `ed620b256f39511b6295551d4176a84f212a4079` | 1.571652 | 3,345.51 | 5,260.71 | No |
| Development snapshot, December 12 2026, 08:43 UTC | 1.514735 | 3,500.51 | 5,283.06 | No |
| `d936ad04c4e7ace596630cd8e139c8b498ea43b9` (format 81) | 1.602262 | 3,413.87 | 5,481.53 | No |

The development snapshot includes owned SDK callback compilation and additional
model-storage, validation MessageBag lifecycle and FormRequest source guards.
It is not a released revision. Separate-run differences cannot isolate the
effect of callback compilation: both native throughput and compiled code changed.
Four pairs do not satisfy the preregistered sample count, and no accepted lower
bound is reported.

The format 81 run includes source-targeted method dispatch and bounded validation
path metadata. Its four ratios were 1.60426, 1.53208, 1.60707 and 1.66857. A point
estimate above 1.60 does not establish the required conservative lower bound;
the fixed confirmation has not run for this candidate.

Raw result SHA-256 identifiers retained with the experiment records:

- Checkpoint: `c663665203f42aff11ab113186f0189eb5510c29aea7c2518fce3e3ce3267513`.
- Development: `a130b7ea15b19fb9f91039e9e52284ba617f350080cad695c6aca8ac930406cf`.
- Format 81: `af86d75d99cde71af2721a7090c4f496034f6740418db6d0b37b92729100c159`.

These identifiers identify retained local evidence; they are not links to
published, independently reproducible artifacts. Final confirmation requires a
committed candidate, locked plan, public evidence and independent verification.

## Profiling and next candidate

A separate instrumented frozen-checkpoint run attributed substantial middleware
time to CORS handling, maintenance checks and dependency resolution. These
inclusive middleware operations contain live configuration, host/path checks,
maintenance-file checks and service resolution. Their results cannot safely be
cached across requests. Instrumentation changes timings; its throughput ratio
is not a performance result.

The next experiment targets repeated, proven no-op alias and deferred-provider
checks inside the original application/container method bodies. Callback maps,
contextual bindings, instances and deferred-provider state must remain live.
The four-way exploratory kernel comparison then rejected these resolver
prototypes. Four balanced blocks of four fresh processes, each measuring 4,000
cycles, compared the callback control with container-only, application-only and
combined body specializations. Every response, runtime setting, activation check
and source-freeze check passed. Mean cycle costs were 156.15 microseconds for the
control, 158.54 for container-only, 169.56 for application-only and 165.86 for both.
The variants therefore regressed this workload and are not selected for
integration. This is in-process exploration, not socket evidence.

## Dispatcher selection

A separate four-block ABBA comparison omitted inherited external dispatch cases
that were not explicit application targets. Those calls retained the existing
native fallback. The generated hot method fell from 22,748 to 1,163 opcodes and
from 224 to 12 temporary slots; the actual application methods stayed compiled.
All four block comparisons favored the smaller dispatcher: +4.21%, +2.87%,
+3.17% and +1.50% full-kernel throughput, averaging +2.94%. Every response and
activation check passed. This supports implementing source-targeted selection;
it does not establish a socket gain or satisfy the 60% acceptance criterion.

A later balanced experiment reduced controller dependency dispatch and SDK action
catalogs separately. Despite substantially fewer opcodes, temporary-slot counts
did not fall. Geometric throughput changes were +0.14%, −1.36% and +1.52% for
dependency dispatch, action catalogs and both respectively; all uncertainty
intervals crossed zero. These variants were not promoted. All 64,000 kernel
responses and activation/source checks passed.

A separate bounded native-build `ReflectionClass` cache also failed to establish
a gain: −0.41% geometric throughput across four ABBA blocks. It preserved fresh
parameter/attribute reflection and corrected two custom by-reference helper
cases before timing, but the metadata lookup cost offset the allocation saving.
All 64,000 kernel responses and activation/source checks passed. The prototype
remains outside production source.

## Safe model primitive reads

The earlier primitive-cast improvement predates required storage-initialization
guards and must not describe the current implementation. A new six-rotation,
three-way comparison used the same initialization guard for both compiled
variants. Integer, boolean, string and float reads took median 470, 448, 468 and
476 nanoseconds with the new primitive guards, compared with 622, 610, 633 and
643 nanoseconds using the older predicates with the same safety guard. Native
reads took 863, 913, 934 and 958 nanoseconds respectively.

The changed-cast fallback control regressed against native: 1,235 versus 917
nanoseconds. The result therefore supports bounded eligible-read improvements,
not an across-the-board Eloquent gain. All 18 workers passed runtime-setting and
activation checks. No model microbenchmark result is an HTTP throughput result.
