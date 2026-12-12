# Socket HTTP benchmark

`http.php` sends actual HTTP/1.1 JSON POST requests over an ephemeral IPv4 loopback socket to the synthetic Laravel application used by `application.php`.

The benchmark client requires PHP's curl extension.

```sh
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M benchmarks/http.php --smoke
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M benchmarks/http.php --mode=stock > /tmp/anneal-http.json
```

The server is a custom, single persistent PHP worker: application and kernel objects survive requests, and kernel execution is serial. A small socket loop handles concurrent connections. It is **not FPM, Octane, or a production web server**. Its results establish performance for this worker lifecycle and workload only. Network parsing, response transfer, and the socket loop are identical in both modes.

Each native/compiled pair uses fresh worker processes and alternates execution order. The application bootstrap retains its activation, definition and graph assertions and internal warmup. Each worker then receives 256 network warmup requests and 5,000 measured requests at concurrency eight. Defaults are the preselected `stock` mode and 20 pairs; `--mode`, `--pairs`, `--requests`, `--concurrency`, and `--warmup` can be set explicitly. Smoke uses tiny request counts and never passes the performance acceptance gate.

The measured client wall clock covers request scheduling, TCP/HTTP transfer, full kernel handling, middleware termination, and scoped instance reset. Client body validation runs after timing. Every response must have status 200 and the expected complete JSON shape; scoped counters must advance exactly once, and job/event values must match their scope. Canonical hashes normalize the verified sequence counter before native/compiled comparison. Latencies are curl transfer times, including queueing at the serial worker.

The JSON preserves every process sample and paired throughput ratio, their geometric mean, and a conservative one-sided lower confidence bound on the log ratios (1.96 standard errors, available for at least ten pairs). The 30% acceptance field requires that lower bound to reach 1.30 and smoke mode to be off. Inspect the raw results, latency and process variability alongside this field. No automatic extension or stopping rule selects a favorable result.

Workers bind only `127.0.0.1` on an operating-system-selected port. A `finally` block terminates the active worker and deletes the exported temporary fixture. A filesystem sandbox may require approval for local socket binding. `application.php --cached-graphs --export-fixture` exports a retained synthetic fixture without measuring it; callers of that lower-level option own its cleanup.
