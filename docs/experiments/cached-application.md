# Cached dependencies in an HTTP application

Run the independently written application workload with a cached service shared by a root and a nested branch:

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 \
  -d opcache.jit=tracing -d opcache.jit_buffer_size=64M \
  benchmarks/application.php --cached-graphs --json
```

This uses a real Laravel HTTP kernel, FormRequest validation, middleware, events, synchronous jobs and scope reset. It performs no database or network I/O and is not an FPM or Octane load test. Each process runs one cold request, 1,024 warmup requests and 1,800 timed requests. Request creation, handling, termination and scoped reset are timed; response validation is excluded. Every response stream must match native Laravel.

The DI workload creates a root and a branch while both reuse the same cached interface implementation. It separately measures direct construction, construction inside an ordinary application constructor, repeated singleton-root reconstruction and warm singleton hits. Cached object identity, transient identity and 45,000 root callbacks per process are checked outside the timed loops.

There are nine fresh-process modes and nine fully rotated trials:

- `native`: ordinary Laravel.
- `constructors`: the ordinary constructor backend with the common SDK passes.
- `guarded`, `stock`, `immutable`, `stages`, `pure`: progressively different graph and activation controls, retaining the common SDK passes.
- `instances`: cached-dependency compilation with the common SDK passes.
- `di-only`: the same cached-dependency intrinsics with only the container and graph passes. This isolates the cost of the broader SDK transformations.

The label `constructors` identifies its DI backend; it does not mean that every other compiler pass is disabled. Immutable activation changes startup verification, not the workload's service lifetimes.

## Activation and remaining boundary

`cached_graph_ready` reports separate branch and root probes. For this workload the cached branch currently activates, while the outer root retains its ordinary construction path: its otherwise transient branch contains another hit on the shared cached dependency. The existing mixed backend flattens complete pure transient subtrees, so it cannot yet flatten this recursive mix.

`pure_graph_ready: false` in the `pure` control is expected for the cached workload. It is a measured fallback, not a successful root-flattening claim. `--smoke` checks behavior and activation with a short workload; its timings are not performance evidence.

A reordered guard experiment did not establish a reliable improvement and was not retained. Metadata checks in failed fast-path attempts remain a performance concern; recursive cached-node support is the larger missing optimization.

## Initial measurement

An initial eight-mode run, before adding the DI-only control, used PHP 8.4.7, Laravel 13.46.0, OPcache and tracing JIT with eight fully rotated trials. [Raw samples](results/cached-application-php84-laravel13.json) include the compiler revision and all per-trial results. The following are medians across fresh processes; this workload shares one cached service and creates two fresh graph objects.

| Mode | HTTP cycles/s | Direct DI (µs) | Nested DI (µs) | Peak PHP allocation (MiB) |
| --- | ---: | ---: | ---: | ---: |
| Native | 3,388 | 3.42 | 4.81 | 12 |
| Stages | 3,143 | 2.34 | 3.82 | 18 |
| Pure | 3,140 | 3.29 | 4.68 | 16 |
| Instances | 3,255 | 2.94 | 5.75 | 16 |

In paired trials, `instances` direct DI took 11–19% less time than native, while nested DI took 13–24% more time. Its paired HTTP throughput ratio ranged from 0.70 to 1.05, with a median of 0.97. These results do not establish an HTTP throughput gain. Every response stream, cached identity check and root callback count passed.

Later guard-order experiments and a nine-mode run varied substantially on this host and did not establish an improvement from the proposed reorder. That compiler change was removed. The DI-only control is available for reproducible follow-up measurements; the table above does not include it.

## Interpretation

Use paired per-trial comparisons and the reported memory, activation and cold-start costs. A faster isolated DI loop does not establish improved request throughput. The next graph optimization must handle cached nodes throughout a transient subtree while preserving callbacks, resolved flags, scope lifetimes and stack/override state.
