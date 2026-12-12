# Standard HTTP server feasibility

Read-only inventory, 2026-12-12 UTC. No server was launched, dependency installed, or performance measurement made for this plan.

The existing socket harness establishes only its custom persistent-worker lifecycle. A standard-server result needs its own adapter, correctness checks, fixed confirmation plan and raw samples. It cannot inherit the kernel acceptance result.

## Available environment

`command -v` and version/module inspection found PHP CLI and FPM 8.4.7, curl, sockets, pcntl, OPcache, Composer, `wrk` and ApacheBench. No `nginx`, `caddy`, `rr`, `roadrunner` or `frankenphp` was found on PATH; PHP lists neither Swoole nor Open Swoole. The project lock contains no Octane/RoadRunner dependency. Docker's executable is present; daemon/image availability was not checked. PATH inventory does not establish that a binary is absent elsewhere.

FPM is a FastCGI server and would additionally need an HTTP frontend. Conventional Laravel requests enter through `public/index.php`, load the autoloader and obtain the application from `bootstrap/app.php`; see the [Laravel lifecycle](https://laravel.com/php/docs/13.x/lifecycle) and [PHP FPM configuration](https://www.php.net/manual/en/install.fpm.configuration.php). Reusing an FPM process does not establish reuse of the same Laravel application object. A normal FPM experiment would measure a different application boot lifecycle from the current persistent worker and should be reported separately.

## Smallest suitable persistent-server follow-up

Use Laravel Octane with RoadRunner in a separate temporary benchmark application, with pinned Composer dependencies and a recorded RoadRunner binary checksum. RoadRunner avoids requiring a new PHP extension. Octane officially supports RoadRunner and boots the application once for repeated requests; installation and worker settings are documented in [Laravel Octane](https://laravel.com/php/docs/13.x/octane). This is a proposal, not a tested integration.

1. Export the public synthetic application using the existing `application.php --cached-graphs --export-fixture` facility. Retain its workload source and generated native/stock artifacts. Record source commit, PHP configuration and dependency lock. Do not copy company application code or data.
2. Add only standard application scaffolding (`artisan`, `bootstrap/app.php`, writable runtime directories, Octane configuration) and a bootstrap adapter. Extract the existing application creation/bindings into the adapter without changing the route, controller, FormRequest, graph, middleware, synchronous job, event or scope factory. Native and stock must receive the same server, configuration and dependencies; stock activation must still precede framework class loading. Preserve activation/ownership assertions.
3. Let Octane perform its normal request sandbox, dispatch, termination and cleanup. Do not replace its worker loop with the custom socket loop or call the existing 1,024-request kernel warmup inside bootstrap: that loop creates request state before Octane's lifecycle begins. Warm through actual HTTP after readiness. Account explicitly for the changed warmup design in the new plan.
4. Start one application worker, bind loopback only, disable file watching, and fix the maximum request count above the full readiness/warmup/measurement budget. Octane's documented default recycles at 500 requests, so leaving that default would mix restarts into the present 5,000-request measurement. Record worker PID across the run. Keep all server logs and stop only owned processes.
5. Smoke-check repeated POST `/bench` JSON responses through the standard server. Verify status, complete shape, trimmed name, counts `[1,2,3]`, graph `4`, hops `3`, scope lifetime and matching job/event values. Octane sandboxing may change sequence-counter persistence; establish observed legitimate semantics before locking the assertion, preserving exactly one scoped value per request. A reset counter cannot simply be normalized away without checking request isolation. Verify native/stock equality and failure behavior before timing.
6. Fix the candidate, client, worker count, concurrency, warmup, request count, pair count, confidence calculation and stopping rule before confirmation. Reuse the corrected validating curl client if feasible; `wrk` is available as an independent diagnostic but its default output does not validate every JSON body. Run no other performance work concurrently. Keep fresh-server AB/BA pairs, every process sample, canonical response hashes, p50/p95/p99, startup costs and failures. Accept this server/workload's 30% target only when the prespecified one-sided lower bound reaches 1.30.

The adapter is substantive: Octane clones/resets application state and owns its request lifecycle, whereas the existing harness holds one kernel directly and manually forgets scoped instances. Whether generated application classes and caches behave correctly under Octane must be checked; merely installing Octane does not prove compatibility.

## What can be established now

The installed environment and missing prerequisites above are established by read-only checks. The existing fixture is reusable without private code, and a reproducible standard persistent-server experiment can be specified. There is no standard-server compatibility or throughput evidence from this inventory.

Within a short deadline, correctness scaffolding and a smoke run may be feasible after dependencies and local server execution are authorized, but completion time depends on package/binary access and Octane compatibility. A 20-pair confirmation is justified only after that passes and its design is fixed. No deadline guarantees a favorable speedup. FPM performance, multiworker scaling, database/I/O-heavy applications, production reliability and any universal 30% claim remain outside this proposed single-worker synthetic experiment.
