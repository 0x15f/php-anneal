# Elide reference

The complete technical reference for Elide. For an initial application integration, use [Getting started](getting-started.md); for navigation, see the [documentation index](README.md).

Ahead-of-time transpilation for Laravel applications.

Elide is a PHP CLI that inspects an application, generates constructor and method-injection code, and specializes supported facade, manager and Eloquent dispatch. Your source stays editable. Generated PHP lives in a separate, verifiable build directory and runs under PHP and OPcache.

**Experimental and under active development.** Supported transformations have runtime fallbacks. Elide does not claim that arbitrary dynamic PHP, every Eloquent feature, or every Laravel extension can already be compiled without changing behavior. The coverage report makes those boundaries visible; strict mode refuses unresolved candidates.

## Installation

PHP ^8.2. Supported Laravel combinations are Laravel 12 on PHP 8.2–8.5 and Laravel 13 on PHP 8.3–8.6. Support follows upstream active or security maintenance. All eight combinations have passed full CI at the recorded checkpoint; see the [support policy and exact evidence](experiments/compatibility-expansion.md). Eligibility still depends on supported installed SDK protocols and runtime state.

The source is public; there is no tagged Packagist release yet. To install the development version into an existing application:

```sh
composer config repositories.elide vcs https://github.com/0x15f/elide
composer require 0x15f/elide:dev-main
vendor/bin/elide help
```

Keep Elide in production dependencies: generated bootstraps use its runtime artifact loader. The development branch can change; commit your application's Composer lock file and rebuild generated code when upgrading.

To work on the compiler itself:

```sh
git clone https://github.com/0x15f/elide.git
cd elide
composer install
php bin/elide help
```

The Composer package name is `0x15f/elide` and the executable is `vendor/bin/elide`. See the [compatibility CI](https://github.com/0x15f/elide/actions/workflows/tests.yml) for the current matrix results.

## Start with an analysis

Run from the application root, or provide `--project=/path/to/application`:

```sh
vendor/bin/elide init
vendor/bin/elide analyze
vendor/bin/elide analyze --boot --json
```

The generated `elide.php` is trusted PHP configuration:

```php
return [
    'sources' => ['app'],
    'output' => '.elide',
    'passes' => ['container', 'facades'],
    'classes' => [],
    'intrinsics' => [],
];
```

Add `/.elide/` and `/.elide.lock` to your application's `.gitignore`. Builds contain application code and metadata and should stay private. Elide sends no telemetry, source code, configuration or traces to a service.

`--boot` deliberately executes your application's bootstrap and console kernel bootstrapping, including service-provider side effects. Use a controlled build environment with the release's configuration and dependencies. It is not a sandbox. Without `--boot`, Elide loads the project's Composer autoloader and analyzes source plus explicitly listed classes. Autoloaded PHP is executable too.

## Build and inspect

```sh
vendor/bin/elide compile --boot
vendor/bin/elide verify
vendor/bin/elide explain
vendor/bin/elide explain --json
```

Each diagnostic identifies a compiler pass, source location where available, symbol, status and reason. Statuses distinguish compiled code, retained declared behavior, deliberate fallback and unresolved dynamic candidates. Source counts are not runtime profiles. Generic method/property inventory entries are conservative candidates, not proof that every such call invokes magic.

`--strict` exits with status 2 before writing a build when any fallback or unresolved candidate remains. This is intentionally conservative. Default builds preserve those original operations. Compilation never silently invents equivalent behavior.

An existing output directory is never overwritten. Remove only an Elide-owned build explicitly:

```sh
vendor/bin/elide clean
vendor/bin/elide compile --boot
```

## Activate in a fresh process

For stock Laravel applications, select the application class in `bootstrap/app.php` after Composer's autoloader has loaded:

```php
$application = \Elide\Laravel\Bootstrap::application(dirname(__DIR__));

return $application::configure(basePath: dirname(__DIR__))
    // Keep your application's existing builder configuration here.
    ->create();
```

The helper uses Laravel before a build exists, generated code during normal execution, and the original application during Elide compilation. This lets you analyze and rebuild a stale artifact. During `profile`, it selects the profiling application automatically. Pass a second argument if your configured output directory differs from `.elide`.

For manual integration, require `.elide/autoload.php` after Composer and before any application classes, then construct `Elide\Generated\Application`.

Standalone container users can use `Elide\Generated\Container`. Custom Application subclasses require explicit integration of the generated `BuildsServices` and optional `CallsServices` traits; the `graphs` pass also needs `GraphFactories` in the same class. Generated factories check the owned build method's source and retain native boundaries for custom construction/resolution hooks.

The controller pass emits `Elide\Generated\ControllerDispatcher`. Explicitly bind it only where the stock dispatcher is intended:

```php
$app->bind(
    Illuminate\Routing\Contracts\ControllerDispatcher::class,
    Elide\Generated\ControllerDispatcher::class,
);
```

Do not replace a custom/decorated controller dispatcher without integrating its behavior. The generated dispatcher inherits ordinary dispatch, middleware selection and `callAction`; only supported parameter metadata is specialized.

Builds are immutable local artifacts. By default, the loader verifies input, framework and artifact hashes and fails on stale code, changed Composer metadata, incompatible compiler/build formats or PHP versions, or conflicting source ownership. Build with the exact PHP version used in deployment. Compile in the final release path: relocated builds are rejected because source-location expressions and bootstrap metadata depend on their original location. Verification scans the source tree; account for startup cost, especially under PHP-FPM. Worker-based deployments should activate once per fresh worker. Restart workers and refresh OPcache when deploying a new build. Do not activate multiple generated applications in one PHP process: generated classes share a namespace. Files already loaded from verified original source paths retain their original implementation as whole files, including classes reached indirectly through Composer eager files. Cold files remain eligible for overlays, and generated DI plans can operate on both original and overlaid definitions. Source-rewrite optimizations require activation before the affected file loads. Keep release files immutable from class loading through activation; activation uses an isolated scope and preserves caller variables.

Build publication uses a staging directory and a stable lock, then atomically renames verified output into place. Failed builds do not expose partially written output. Explicit include/eval, conditional declarations or anonymous-class identity currently disables source overlays for that build; DI and method generation can still run, and the report explains the fallback.

### Immutable release contract

For deployments that keep the complete release directory immutable, opt into:

```php
'intrinsics' => ['release.immutable'],
```

Compilation still fully verifies the staged build before publication. Run `vendor/bin/elide verify` in the final release path before accepting traffic; that command always checks all recorded fingerprints. The generated loader then uses a small PHP header with compiler/build-format, exact PHP-version and location checks, avoiding manifest decoding and source/dependency/artifact hashing during startup.

This mode trusts deployment files. Edits after deployment verification are not detected at runtime; deploy a newly verified release and restart workers instead of modifying an active release. Existing lifetime, rebinding, macro and fallback policies still apply. Keep the default full verification for mutable development environments.

For verification before framework declarations are loaded, use `vendor/bin/elide verify --no-autoload` (also supported by `explain`). The manifest pins framework source locations and hashes, so this mode does not invoke autoloaders for cold framework symbols. Already-loaded definitions are still checked, and all source, metadata, Composer and generated-artifact checks remain enabled. Project configuration PHP still executes; this option is not a sandbox. Default generated activation keeps its existing framework loading behavior. Integrations that need to preserve cold declarations can call `Artifact::activate($directory, autoloadFramework: false)` before installing their class maps.

## Compiler passes

| Pass | Generated behavior | Retained runtime behavior |
| --- | --- | --- |
| `container` | Constructor argument discovery | Aliases, contextual bindings, dependency lookup, callbacks, extenders and lifetimes |
| `resolution` | Experimental specialization of proven native resolution stages; observed transitive dependency graph in the manifest | Live aliases, bindings, instances, contextual values, extenders, callbacks and custom helper overrides; requires `container` |
| `graphs` | Experimental executable dependency factories and transitive constructor plans | Current bindings/instances, shared/scoped lifetimes, constructor frames, extenders and callbacks; dynamic pre-resolution policies fall back per dependency; requires `container` |
| `config` | Experimental literal array paths in the owned SDK configuration repository | Current values, flat dotted-key precedence, nulls, defaults, mutations, object-backed paths, unknown keys and custom storage policies |
| `methods` | Injection for supported object, static, factory and invokable callbacks, including defaults and explicit argument overrides | Callback-specific method bindings, unsupported signatures, cold implicit invokable class strings |
| `controllers` | Route action metadata with live parameter attributes | Bound models, configuration/attribute handlers, custom dispatcher pipelines and unsupported parameter policies |
| `facades` | Literal target dispatch inside the owned SDK `__callStatic` frame | Facade root swaps/resets, original argument evaluation and named argument packing |
| `managers` | Stock database/cache manager forwarding inside the SDK facade frame | Driver selection, database manager macros, custom manager subclasses |
| `eloquent` | Known query calls on guarded Eloquent receiver candidates | Subclasses, local/global macros, named scopes, global-scope application and fluent identity |
| `models` | Native casts, direct entry into other cast pipelines, traditional/Attribute accessor lookup and typed relation lookup | Live accessor/caster/relation factories, lazy loading, caching and writeback; custom attribute pipelines, changed cast registries, cached casts, missing attributes and subclasses |
| `serializers` | Opted-in plain native-scalar/array Spatie Data `toArray()` | Cold metadata, live transformers/field selection/output mapping, partials, additional data, depth policies, attributes, custom pipelines and subclasses |
| `macros` | Opted-in capture-free Macroable recipes and typed instance call sites | Registration replacement/flush, captured closures, static calls, subclasses and unsupported lexical behavior |
| `helpers` | Stock canonical/imported `app` and `resolve` calls with side-effect-free literal arguments | Current container, bindings, lifetimes and custom global helpers; dynamic arguments, reference-sensitive calls and namespaced fallback caches remain native |
| `routes` | Experimental literal action calls in owned SDK dispatcher/controller frames | Current route parameters, virtual methods, custom `callAction`, magic targets, references, bindings and exceptions |
| `validators` | Experimental literal public rule calls, proved plain-builtin success paths and plain-rule setup | Current input/rules, virtual overrides, custom/implicit/dependent extensions, rule objects, callbacks, cold/substituted SDK definitions and failures |
| `jobs` | Experimental verified trait metadata in the native bus dispatcher frame | Live job/queue state, handlers and bindings, pipelines, sync job initialization, custom helpers and substituted definitions |
| `events` | Experimental lowering of loaded listener queue-reflection queries to a native type-relation predicate | Registration/order, bindings, wildcard/subscriber/invokable listeners, queue preferences/options/delivery, after-commit behavior, cold autoload and reflection errors |
| `pipelines` | Experimental literal middleware `handle` calls in owned native SDK pipeline frames | Current container and parameters, callable priority, callbacks, errors, hooks, custom pipelines, other method names and substituted middleware definitions |
| `raw` | Opted-in native `Expression` construction | No automatic sanitization or parameter binding |

The facade pass keeps source calls unchanged and specializes literal method names inside an owned copy of Laravel's base facade. Root lookup, argument packing and protected access remain in the native magic-method scope. Activation must precede loading the base facade to use this optimization; if it is already loaded, calls retain native dispatch. Installed facade and manager bodies must match the supported SDK recipes. Custom magic methods and manager subclasses retain their original behavior. Generated source locations and stack traces are observable, as with other framework overlays. Run `php tests/facades.php` for fresh-process parity checks, or add `--benchmark` for an exploratory dispatch measurement; these timings include callback overhead and are not HTTP throughput results.

`methods` currently requires `container`. Static callbacks support `[Class::class, 'method']`, `[$object, 'staticMethod']` and `'Class::method'`. Laravel method bindings apply to arrays and are bypassed by static strings. Inherited instance/static methods preserve their declaring-class injection context and late static binding. Factory callbacks (`Class@method` or a class with an explicit default method) resolve targets through the live container and keep ambient injection context. Already-loaded invokable class strings can use generated factories; cold implicit invokable strings retain native autoload. Direct invokable objects bypass method bindings, while array and factory forms honor them. Unsupported signatures retain the native path after resolving a factory target once. `managers` specializes the owned facade frame, so enable `facades` too. Eloquent and macro receiver hints recognize typed parameters, local aliases, `new` expressions, native function return types, source-declared/inherited/trait property and method result types, and stable already-loaded external member declarations, including trait aliases, lexical self/parent and late-bound static member context, plus relative parameters and known trait-this consumers and captured closure variables. Hints are candidates rather than type proofs: exact-class and cached definition-identity guards retain original calls for other receivers or substituted definitions. Calls directly used as arguments, reference assignments and reference-returning functions retain their original syntax. If/elseif/else and switch joins preserve candidate unions, including fallthrough and unmatched cases. Match results and null-coalescing expressions also supply candidate unions. Try/catch/finally joins retain intermediate receiver candidates. Loop-exit joins retain entry and intermediate candidates. Fixed-point analysis carries candidates through repeated and nested loops, including early body calls, conditions and updates, without evaluating application code. Whole-program inference remains future work.

Classes with multiple named declaration sites in one file retain native metadata, even if the observed boot selected an unconditional site. This prevents alternate declarations with the same file and inheritance shape from receiving stale constructor or callback defaults. Compiled constructor, method and controller cases check loaded definition identity before using their plans. Checks cover class origin, parent/trait definitions, implemented interface names and instantiability, then cache the decision for that immutable PHP class. Alternative definitions retain Laravel's original wiring. Source overlays reject conflicting observed ownership and preserve canonical magic-constant paths for symlinked files. Files with injected methods additionally require matching, already-loaded parent, trait and interface definitions; unresolved or substituted dependencies select the original file without early autoload. This preserves file-side-effect ordering and can reduce structural-pass coverage during a cold boot.

Constructor generation supports required class dependencies, contextual primitives, union/intersection parameter policies and supported literal/array/public-constant, array-spread/lookup and conditional default expressions. Default syntax is inspected without executing object initializers or freezing configuration constant values. Conditional/evaluated declarations and non-attributed object defaults currently fall back to Laravel. SelfBuilding services retain Laravel’s factory hook and compile recursive constructor wiring; factory discovery still uses fresh reflection. Attributed constructor/method parameters retain fresh reflection metadata and Laravel's installed resolver inside compiled wiring; class attribute callbacks remain dynamic. Compilation does not instantiate attributes or freeze their configuration values. Opaque method annotations remain on the original callable and do not block parameter compilation. Constructor and method injection support variadics and reference arguments with Laravel's distinct argument-packing policies. Controller plans support union/intersection/DNF types, scalar/class variadics, references and declaring-scope self/parent types with Laravel's own route splicing policies. Parameter attributes use the stock route transform. Reference-returning targets preserve Laravel's value-returning wrappers, including nested array references and object identity. Unsupported default expressions retain fallback. Custom dispatcher dependency pipelines retain the native path. Constructor/method plans also retain native resolution when containers override the parameter-resolution or callable-context hooks they would otherwise specialize; empty-attribute elision requires a proven no-op base implementation. Route plans preserve after-attribute calls even for empty attribute lists. Unsupported magic is counted rather than rewritten. See [coverage and roadmap](coverage.md).

## Profile actual resolutions

The bootstrap helper above selects profiling automatically. For a custom synchronous development/build bootstrap, use `Elide\Profiling\Application` in place of Laravel's Application class, or `Elide\Profiling\Container` for a standalone container. Keep this instrumentation out of normal production execution.

Create a trusted project-local runner returning a callable:

```php
return static function ($app): void {
    // Exercise representative HTTP requests, jobs or service entrypoints here.
};
```

```sh
vendor/bin/elide profile --boot --runner=tools/profile.php
```

The JSON report separates bootstrap from workload and ranks abstract types by exclusive resolution time. It counts singleton hits, nested resolutions and failures without recording parameter values or serializing services. The existing `boot` and `workload` resolution maps remain available; `profile_format: 1` adds `calls.boot`, `calls.workload` and per-phase `duration_ns`.

Callback rows identify requests through `Container::call()`: object/static method arrays, raw string callbacks, explicit class factories, invokable objects and closures. Labels do not autoload targets or inspect closure captures. Project closures use relative file/line locations; closures outside that root use basename/line, and anonymous receivers are grouped by their debug type. Generated anonymous-class string identifiers omit their embedded source-path suffix. Aliases, implicit invokable strings and functions remain unresolved descriptors, so attribution does not move native class loading earlier. Callback bodies, bindings and arguments remain live. Failed counts mean an operation threw, rather than that it returned false.

Inclusive callback time includes dependency injection and the callback body. Exclusive time subtracts direct nested instrumented calls and resolutions once across both categories. It does not isolate dynamic lookup cost from user code, I/O or other uninstrumented work. Direct event/controller/middleware calls that bypass the container are not separately attributed. Lazy callbacks are timed until they return their generator; later iteration is not charged to the creation call. `Session::stopReport()` exposes both categories to programmatic users; `Session::stop()` preserves the resolution-only API. Active sessions cannot be restarted or stopped while an instrumented operation is running.

Timings include profiler overhead and extra call frames; use them to identify candidate entrypoints, then benchmark without instrumentation. Profiling can affect stack inspection and exception-argument lifetimes and is not a production execution mode or a source of projected speedups. This profiler is synchronous and is not designed for overlapping coroutine requests. Reports contain private application type names and source locations, so keep them private too.

The `serializers` pass checks the effective resolver, transformer registry and cached field metadata, rather than treating the config repository as the complete serialization policy. Cold factories and unresolved lazy metadata run through Spatie first. Custom resolvers/visibility, mapped or changed fields, live scalar transformers and custom default wrapping retain the native path. The compiler caches only scope-access closures; it does not retain a resolver or cache a mutable policy decision. Run `php benchmarks/serializers.php` to compare warm scalar/array DTOs and changed-registry fallback. One PHP 8.4.7 tracing-JIT run measured warm scalar DTOs at 2.0 µs compiled versus 3.9 µs native, arrays at 2.7 µs versus 4.6 µs, and changed-registry fallback at 5.9 µs versus 3.9 µs. These isolated measurements exclude startup and I/O; dynamic fallback has a cost. For nested/annotated DTOs, the separate experimental `data.native` contract compiles the installed transformation protocol and field loops. It currently costs more than native execution in the benchmark below.

### Event listeners

Add `events` to `passes` to emit an owned public `Illuminate\Events\Dispatcher` declaration. Its stock queue-interface reflection expression becomes a direct native type-relation query when both the class and `ShouldQueue` interface are already loaded. Cold symbols still use the original reflection expression inside its original exception handler. This preserves autoload ordering and caught autoload failures. Non-class inputs, traits and interfaces retain their native path. No listener registration, object, metadata snapshot or queue preference is cached.

Unreleased interface-list specialization caches only engine-owned interface names for already-loaded class strings. Listener registrations and prepared listeners are read live; cold symbols, object inputs and native errors keep their original paths, including the helper call site’s initial function binding.

Laravel still resolves the registered listener through the current container, calls live `shouldQueue` policies, clones queued payloads, reads current queue options and handles delivery and commit callbacks. Custom dispatcher overrides remain in control. As with other SDK overlays, activate before the dispatcher is loaded; vendor files stay untouched, while SDK source/reflection locations change. Tests cover aliases, enums, anonymous classes, object/error inputs, substituted marker interfaces, valid/unknown SDK named arguments, retained exceptions, event/listener commit behavior and live binding replacements.

Run `php benchmarks/events.php` for separate native/compiled processes with an injected listener constructor and a closure control. A PHP 8.4.7 tracing-JIT run measured guarded class-listener dispatch at 2.2 µs compiled versus 1.9 µs native; the closure control cost 700 ns versus 419 ns. With `--stock-helpers`, class listeners measured about 1.9 µs in both modes and closures 371 ns versus 401 ns. Adding `--container` to that explicit helper contract measured class listeners at 1.4 µs compiled versus 1.9 µs native. These isolated measurements exclude startup and I/O; the combined result includes DI compilation and does not establish an application throughput gain.

### Application-level performance

Run `php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M benchmarks/application.php --json` from the source checkout. This independently written workload exercises a real Laravel HTTP kernel with FormRequest validation, transient service construction, global/route middleware, events, jobs and scoped reset. It includes no database or network I/O and is not an FPM or Octane load test. Request creation, handling, termination and scope reset are timed; response verification is excluded. Each response stream must match native Laravel exactly.

Four fresh-process trials per mode rotate execution order. Each trial has 1,024 warmup requests and 1,800 timed requests. Reports retain raw trials and summarize medians of per-process metrics, including throughput ranges, p50/p95/p99 latency, cold activation/setup/request time, PHP peak allocation, peak RSS where available, and OPcache allocation. RSS and PHP/OPcache figures describe different memory measures and must not be added together. The immutable mode is fully verified before its small activation header is used. These deployment contracts are not equivalent, so startup comparisons need that context. `--smoke` runs correctness and activation checks only; it is included in CI without performance thresholds.

An earlier run, before the validation-success protocol, measured native warm throughput at a median 2,470 kernel cycles/s (range 1,956–3,106), guarded compilation at 2,409 (2,167–2,728), and the stock-helper contract at 2,327 (2,145–2,879). Those noisy, overlapping trials do not establish an application throughput win. Native peak PHP allocation was 12 MiB versus 16–18 MiB compiled; OPcache allocation increased from about 27.8 MiB to 31.4–31.5 MiB. Code generation currently has a material memory cost.

The published alpha's fixed 20-pair PHP 8.4.7 / Laravel 13.46 tracing-JIT confirmations measured **+50.2% in-process HTTP-kernel throughput** (one-sided 95% lower bound **+49.0%**) and **+44.5% real socket throughput** (conservative lower bound **+42.8%**). Both passed the 30% criterion. The [full report and raw evidence](experiments/http-throughput.md) identify the exact candidate, locked plan, workload and retained historical failures. The 60% target remains unproven, and these results do not establish a universal application speedup. [Current exploration](experiments/elide-60-exploration.md) is separate from confirmation.

Enable `'intrinsics' => ['http.middleware']` with the `container` pass to include the installed SDK's literal default global HTTP middleware in constructor compilation. Discovery reads the stock `getGlobalMiddleware()` source without booting an application or creating middleware; an unknown source layout leaves discovery disabled. Actual constructor bodies, bindings, callbacks, middleware configuration and termination remain live under the existing definition guards. This option adds constructor candidates only; it does not enable middleware or skip construction.

The `validators` pass also recognizes a verified success protocol for plain builtin rules. It reads current rules and data, preserves after callbacks and validator state, and falls back for unsupported schemas, SDK revisions, extensions or helper overrides. See [eligibility and differential checks](experiments/validation-success.md).

Use `benchmarks/application.php --cached-graphs --confirm=stock --json` for a preselected 20-pair confirmation rather than selecting the best exploratory trial. Acceptance requires the one-sided 95% lower confidence bound to exceed 1.30× throughput. The separate [socket HTTP benchmark](../benchmarks/http.md) measures actual loopback traffic around the same synthetic application in a single persistent worker; its lifecycle is explicitly different from FPM and Octane.

The same fully booted application measures a four-object graph with interface bindings: roughly 5.85 µs native versus 5.01 µs compiled, about 0.84 µs or 14% saved. Warm singleton resolution remained around 170 ns. This is constructor-metadata compilation, not elimination of the full service-resolution graph. The benchmark checks that application constructor, callback, route and SDK plans actually activate before timing. Earlier standalone-container measurements do not prove application-level eligibility.

`php benchmarks/application.php --resolution` separately exercises the experimental `resolution` pass. This copies only a proven installed resolver protocol and specializes its stages without retaining services or registration snapshots. An initial OPcache/tracing-JIT run showed guarded overhead and no overall application win; it is excluded from the default benchmark configuration. Unsupported framework protocols and custom lookup/helper implementations retain native resolution. The application specialization preserves Foundation's deferred-provider layer, including entry through `get()` and normalized binding closures; an unproven or custom parent resolver retains its native layer.

### Dependency graphs

Both `resolution` and `graphs` record a `dependency_graph` in the manifest: transitive constructor edges, observed class bindings and lifetime flags, source identities, and explicit boundaries for opaque factories, cycles, defaults, attributes and runtime parameters. Planning does not resolve services, invoke factories, evaluate object defaults or serialize factory captures. The manifest is planning metadata, not a guarantee that runtime registrations stay unchanged.

Add `graphs` alongside `container` to generate executable factories. Known dependency calls enter private generated factories instead of repeatedly entering `make()`, `resolve()` and the public build dispatcher. Factories reuse constructor cases and read current bindings and instances. Proven Laravel class-binding closures can enter the concrete's factory directly while preserving the binding frame, parameter read and suppressed concrete callbacks. The recipe cache uses weak closure keys and retains only scalar metadata. Rebinding, scoped resets, extenders and callbacks stay live, including changes made during a constructor. Aliases, contextual maps, before-resolving callbacks, deferred providers, custom construction/resolution policies, opaque factories and unsupported declarations keep native boundaries. Classes with attributes can use graph factories through the existing constructor plans. Attribute instances and parameter reflection remain fresh; class/parameter handlers and their binding/configuration mutations stay live, and attribute-based singleton/scoped lifetimes use the installed SDK policy. Unsupported constructor/default protocols retain native fallback. Source/helper ownership is checked; only proven installed protocols specialize. Proven Laravel 12 and 13 protocols are supported; other protocols retain native behavior. Laravel 12 retains its contextual lookup to preserve build-stack pointer behavior and keeps native boundaries for abstracts with registered aliases. Closure stack markers follow the installed SDK (`spl_object_hash` or `spl_object_id`). Combining it with `resolution` currently selects native factory boundaries because the resolver owner differs.

Constructor arguments observe the current override frame before each parameter, including frames left by caught nested resolution failures. Parameter attributes use Laravel's complete dependency resolver with fresh parameter reflection. Generated argument methods preserve temporary argument cleanup before build-stack unwinding. Under `framework.stock-helpers`, exact SDK override-helper proofs allow literal parameter names instead of runtime reflection for constructors without parameter attributes; overridden helpers retain native fallback.

The optional `attributes.noop` intrinsic requires the `container` pass. It can skip class-attribute walks after native warmup when the attributes are already loaded, non-contextual, and the live callback registry is empty. Cold attributes, contextual attributes, registered handlers, custom callback lookup/storage and SDK namespace helper overrides retain native handling. It caches declaration metadata only. This is experimental; no HTTP throughput improvement has been established. See [the experiment notes](experiments/class-attribute-elision.md).

Use `php benchmarks/application.php --graphs --json` to compare native Laravel, constructor-only compilation, guarded factories, stock-helper factories and immutable activation in five counterbalanced trials. The benchmark verifies the live binding recipe before timing. Use explicit PHP OPcache/JIT flags when comparing those configurations. Factory generation is experimental; fewer container frames alone do not establish a performance improvement, and graph flattening still has room to remove repeated per-node work.

With `graphs` enabled, add `graphs.stages` and `framework.stock-helpers` to `intrinsics` to inline proven SDK `getConcrete`, `getExtenders` and `isShared` stages inside dependency factories. Bindings, attribute-discovery caches, extenders and shared/scoped decisions remain live. Virtual attribute-resolution and scope helpers remain calls; overridden stage methods or unsupported storage ownership retain native resolution. Exact installed helper bodies must match; unsupported protocols report fallback. This extends the stock-helper namespace contract to `is_string`, `class_exists` and `in_array`. Laravel 12's environment-resolver condition is retained.

`php benchmarks/application.php --graph-stages --json` adds a stage-inlining control and runs six rotated trials. After the constructor failure/override fixes, a Laravel 13 / PHP 8.4.7 OPcache/tracing-JIT run measured 5.44 µs native, 5.39 µs constructor-only, 5.70 µs guarded factories, 5.02 µs stock-helper factories, 4.39 µs immutable activation and 4.68 µs inlined stages. That is about 14% saved by stages and 19% by immutable activation in this run; guarded factories regressed. Earlier measurements showing about 23% predate these correctness changes and are not the current result. Singleton hits stayed around 155–166 ns. HTTP throughput did not improve: native measured 3,428 cycles/s versus 3,283 with stages, and compiled modes used 16–18 MiB peak PHP allocation versus 12 MiB native. Other runs varied materially; no general application speedup is established. A separate guarded source-call rewrite of literal root resolutions regressed transient construction and singleton hits and was removed; root `make()` calls remain native.

Add `graphs.pure` alongside `graphs.stages` and `framework.stock-helpers` to flatten eligible warm graphs into nested `new` expressions. This experimental path works for root builds and subgraphs inside ordinary constructors. Eligible constructors store required class/interface dependencies through promotion or straight assignments to declared properties. Every parameter must be stored once; ordinary properties must be untyped or use the same named type as the parameter without narrowing nullability, with scalar/null or recursively literal-array defaults. Integer array keys must leave room for implicit appends; float keys, unpacking, constant lookups and executable initializers retain the existing path. Live static state is not captured, and constructors cannot write through static properties. Mixed promotion/assignment and readonly properties are supported. Storage-only inherited constructors and literal inherited field defaults are supported when every declaration in the parent chain passes the same structural checks. Storage-only trait constructors, nested traits, constructor aliases and literal trait-field defaults are supported after checking the full trait composition and actual constructor source. Internal ancestors and unsupported parent/trait constructors or initializers retain ordinary resolution. Readonly/private-set writes across declaring scopes conservatively retain ordinary construction, preserving failed-constructor resolution state. Attributes, destructors, constants, computed assignments, application calls, lexical execution hooks, executable or nonliteral parameter defaults, references, variadics and cyclic/oversized graphs retain the existing backend. Trailing primitive or untyped parameters with literal defaults may be omitted from generated calls: PHP initializes those defaults per invocation. Their values are neither evaluated during planning nor embedded in the generated construction expression. Contextual primitive bindings and custom primitive resolvers retain ordinary resolution. It does not freeze registrations: current bindings, aliases, contexts, callbacks, instances, extenders, overrides, deferred services and discovery/scope caches are checked before allocation. Changed or cold state falls back. Only declaration/type metadata is cached; service objects remain transient.

`php benchmarks/application.php --pure-graphs --json` adds a flattening control with `pure_graph_ready` to confirm activation. Reports also measure a graph nested inside an ordinary constructor as `di_nested_ns`. See [the pure graph notes](experiments/pure-graphs.md) for eligibility, validation and measured limits.

`php benchmarks/application.php --cached-graphs --json` uses a cached service shared across nested dependencies and runs nine fully rotated trials. It reports branch/root activation separately and adds a DI-only control to isolate broader SDK overhead. See [the cached application experiment](experiments/cached-application.md) for the workload and remaining recursive-cache boundary.

Use `--assignment-graphs --json` to run the same application benchmark with ordinary constructor assignments instead of promoted properties; it requires active flattening in every pure-mode process.

A six-trial Laravel 13 / PHP 8.4.7 OPcache/tracing-JIT run with active flattening measured the direct graph at 5.49 µs native versus 2.08 µs compiled (about 62% saved), and a graph inside an ordinary constructor at 6.95 µs versus 4.07 µs (about 41%). Singleton resolution stayed around 162–163 ns. HTTP throughput was 3,724 cycles/s native versus 3,655 compiled, so this establishes a DI improvement rather than an overall request-throughput win. Peak PHP allocation was 12 MiB native versus 16 MiB with flattening. These synthetic results apply to the eligible warm graph, not arbitrary application code.

The assignment-only variant measured 5.64 → 2.14 µs for the direct graph (about 62%) and 7.19 → 4.18 µs nested (about 42%) in a separate six-trial run under the same PHP/Laravel/OPcache/JIT configuration. All pure-mode trials verified activation. HTTP throughput was 3,606 cycles/s native versus 3,464 compiled; this extension broadens DI coverage without establishing an overall HTTP gain.

Root resolution policies remain with Laravel: singleton/scoped bindings, root callbacks, extenders, aliases and deferred providers do not by themselves block dependency flattening. Explicit `build()` still constructs a fresh root even when that root has a cached instance. Child lifetime and policy changes retain the existing fallback. The compiler separately proves the installed constructor dependency loop, class/primitive/variadic resolution and parameter/attribute helpers; changed protocols or lexical helper execution hooks retain native constructor building with a diagnostic. Overridden missing-primitive errors also remain native.

The root-rebuild benchmark (`di_root_build_ns`) forgets a singleton instance before each construction and checks one root callback per build. A six-trial PHP 8.4.7 / Laravel 13 tracing-JIT run measured 5.68 µs native versus 2.46 µs flattened (about 57%), with all 45,000 expected callbacks per process. Cached singleton hits remained around 166–173 ns. HTTP throughput did not improve (3,699 cycles/s native versus 3,646 compiled).

Add `graphs.instances` alongside `graphs.pure` to enable an experimental path for roots with immediate dependencies present in the container's instance cache. It can combine cached arguments with eligible transient construction recursively, including the same cached service at multiple depths. Unsupported constructor nodes must already be cached; other nodes retain guarded storage-only construction. The root must satisfy the same constructor restrictions, but cached services may have opaque factories or arbitrary constructors: their construction is skipped. Current objects are read on every build and checked against their declared types. Every uncached node must have a warm, proven construction recipe; otherwise ordinary resolution is retained. Aliases, contextual bindings, parameter overrides or applicable callbacks also retain ordinary resolution. All selected branches are checked before allocation. Cached parents skip descendant checks and resolution writes; transient nodes preserve native resolution flags and override-stack pointer state. Dependency resolution flags, cache-hit callback behavior and ambient stack pointers follow native behavior. No service objects or factory captures are serialized. Planning reports include `cached_dependencies` and eligible `mixed_transient_dependencies`; a cached-only plan also records its `transient_fallback` boundary. This option extends the stock-helper contract to `is_subclass_of`. Performance is still being evaluated.

`analyze --boot --json` and `explain --json` include `pure_graphs`, keyed by attempted constructor class. An emitted plan reports `status: compiled`, allocation count and participating classes. Unsupported graphs report `status: fallback` and a specific structural reason, such as a computed assignment, property default, unsupported property type or constructor lifetime behavior. A class with no declared constructor dependency edges reports `status: skipped` because the ordinary constructor plan is sufficient; this does not fail strict mode. `graphs.pure` diagnostics also appear in text explanations. These are planning results: live guards can still choose native behavior, and runtime activation is measured separately. These planning entries contain names and reasons, not default values, service objects or factory captures.

The factory pass preserves container build-stack and parameter state, while PHP backtraces contain generated factory methods. Code depending on exact native PHP call frames is outside this pass's compatibility contract.

A Laravel 12.77 / PHP 8.4.7 OPcache/tracing-JIT run across five rotated trials measured the same transient graph at 6.11 µs native, 5.17 µs constructor-only, 5.69 µs guarded and 4.97 µs stock-helper factories. The stock-helper result saves about 1.14 µs (19%) against native and 0.20 µs (4%) beyond constructor compilation. Its singleton control measured 276 ns versus 197 ns native; HTTP trial ranges overlapped, and compiled modes used 4 MiB more PHP peak memory. This expands compilation coverage without establishing an application throughput gain.

Actual `Application` constructor eligibility requires a proven installed class-resolution protocol. When `bound()` is called only for optional defaults, generated construction preserves that call and allows the application's deferred-service override. Unknown protocols retain the stricter guard. Deferred providers, `bound()` call ordering, rebinding, contextual bindings and scoped lifetimes have native/compiled parity coverage. Broader DI graph and facade/manager chain elimination remain priority work; small dynamic-call wins should not be presented as a substitute.

### Route action calls

Add `routes` to `passes` to emit owned public `Illuminate\Routing\ControllerDispatcher` and `Illuminate\Routing\Controller` declarations. Public method names observed on stable application classes become literal virtual action calls in the SDK's existing frames. The dispatcher still resolves current parameters and checks `callAction`; custom `callAction` implementations remain authoritative. Unknown names retain dynamic dispatch. An exact known name can still reach an overridden or magic method on another receiver, so action bodies and receiver definitions are not frozen by this name selection.

Argument variables, unpacking and the native `array_values` call remain in their original scope and order, including named helper arguments and their errors. Other SDK call shapes retain native dispatch with a fallback diagnostic. References, variadics, value-returning wrappers and retained-exception receiver lifetimes are tested. Activate before loading either SDK class; generated source locations are visible to reflection. The guarded/default and explicit `framework.stock-helpers` policies match the other SDK overlays. Add `controllers` separately to compile route dependency metadata.

`php benchmarks/routes.php` compares fresh native, unchanged-overlay and compiled processes, with plain/controller routes, direct `callAction`, and a magic-method control. With PHP 8.4.7 tracing JIT and `--stock-helpers`, direct `callAction` measured 68 ns compiled versus 100 ns native and 101 ns in the unchanged overlay. Full dispatch remained around 1.5 µs. Adding `--controllers` measured plain dispatch at 0.90 µs compiled versus 1.48 µs native, and controller dispatch at 0.87 µs versus 1.53 µs. Both the framework policy and concrete parameter plans are checked before timing; this combined gain includes dependency metadata compilation. Its magic control regressed to 389 ns versus 338 ns native. A default guarded run also regressed: plain dispatch measured 1.68 µs versus 1.42 µs and direct `callAction` 101 ns versus 92 ns. These isolated measurements exclude startup and I/O and do not establish application throughput gains.

Unreleased negative filtered-signature plans can return an empty parameter list for proved action definitions. Callback normalization remains live; cold parameter types, enum autoload, unknown conditions and substituted definitions retain native reflection. Reflection/action objects are not retained.

### Validation

Add `validators` to `passes` to emit an owned public `Illuminate\Validation\Validator` declaration. Its dynamic rule call becomes a `match` over installed public method names with literal calls. Those calls remain virtual, so subclass methods still run. Unknown methods retain the original dynamic call and extension lookup. Rule parsing, wildcard expansion, current input, parameters, extension registrations, translation, custom rule objects, exclusion policies and callbacks remain live. No rule object or validation result is cached.

The call stays in Laravel's original validator frame with its original arguments, including unpacking. Unsupported SDK dispatch layouts produce a fallback diagnostic. Activate before loading the SDK validator; generated source locations are visible to reflection. Guarded namespace helpers use the same overlay policy as other SDK passes. The explicit `framework.stock-helpers` contract removes those namespace checks by forbidding later substitutions.

`php benchmarks/validators.php` compares fresh processes for native Laravel, an unchanged SDK overlay, and literal dispatch. It measures a reused validator, construction plus validation, and a custom-extension control. The unchanged overlay separates helper qualification and source/JIT effects from dispatch lowering. A PHP 8.4.7 tracing-JIT run with `--stock-helpers` measured reused validation at 39.3 µs compiled, 43.7 µs for the unchanged overlay and 44.9 µs native. Construction plus validation measured 45.1 µs, 48.5 µs and 49.9 µs respectively; custom extensions remained about 2.1 µs for both overlays versus 2.3 µs native. These are isolated measurements with startup and I/O excluded. The default guarded mode regressed in another run: reused validation measured 49.7 µs compiled versus 42.7 µs native, and construction plus validation 54.5 µs versus 47.4 µs. Both modes remain experimental.

Unreleased validator specialization also reuses the current placeholder needles across recursive array-key replacement. Exact SDK-body and ordinary-storage checks gate this path; subclasses, helper substitutions, unsupported layouts and strict SDK files retain native behavior, preserving native integer-key coercion/errors. No input or validation result is cached.

Unreleased FormRequest overlays compile immutable nearest-attribute locations for supported `StopOnFirstFailure`, redirect, error-bag and unknown-field policies. Definition guards and property-shadowing rules retain native lookup for unknown classes or queries. Attribute instances, configuration and validation behavior remain live; native parent/interface/trait loading is preserved.

### Job dispatch

Add `jobs` to `passes` to emit an owned public `Illuminate\Bus\Dispatcher` declaration. For verified application classes, the recursive parent/trait walk in `dispatchNow` becomes a literal ordered trait set. Both global trait helpers must match their supported source bodies and runtime function identities. Job definition guards cover the parent/trait graph. Unknown or substituted jobs and custom global helpers retain native lookup; custom helpers observed during compilation disable this pass without executing them.

Job objects, queue state, handler bindings, method injection and middleware remain live. Sync job initialization still runs in Laravel's original dispatcher frame, preserving existing jobs and retained-exception receiver lifetimes. Activate before loading the SDK dispatcher. As with other SDK overlays, generated source locations are visible to reflection. The default helper guards reject late namespace substitutions; `framework.stock-helpers` explicitly forbids those substitutions for the process lifetime.

Run `php benchmarks/jobs.php` for independent native/compiled processes with nested inherited traits and a traitless control. A PHP 8.4.7 tracing-JIT run measured nested dispatch at 1.8 µs compiled versus 2.1 µs native, while the traitless control regressed to 1.9 µs versus 1.8 µs. With `--stock-helpers`, nested dispatch measured 1.6 µs versus 2.1 µs and the control 1.7 µs versus 1.8 µs. Adding `--container` also compiles method injection: nested dispatch measured 1.2 µs versus 2.1 µs and the control 1.3 µs versus 1.8 µs. The combined gain includes dependency wiring compilation. Timings exclude startup and I/O and do not establish application throughput gains.

### Middleware pipelines

Add `pipelines` to `passes` to emit an owned copy of the public `Illuminate\Pipeline\Pipeline` declaration. Known public `handle` methods get literal calls inside Laravel's existing middleware closure and exception frame. The stock base and routing pipelines use these cases after immutable class-identity checks. Resolution stays live: container replacements, string parameters, callable priority, repeated `$next` calls, callbacks, transaction/finally policy and routing hooks remain under Laravel's control. Custom pipeline subclasses, other method names, non-public methods and substituted middleware definitions use native dispatch. When the installed parser body matches the stock policy, bare middleware class names have literal parse results. Leading slashes are preserved; names containing colons, parameterized strings and parser overrides retain native parsing. No middleware instance, binding or request value is cached.

Activate generated code before the SDK pipeline class loads. SDK parser and dispatch argument layouts are checked; unknown named arguments reject compilation. Direct traits and interfaces load in their original order inside the generated declaration file; substituted dependencies select the original SDK source. SDK reflection, source locations and stack ownership change under this explicit pass. Original vendor files stay untouched. Both guarded and stock-helper modes are tested with real global/route middleware, termination, combined Data overlays, retained exceptions and both exception-argument settings.

Run `php benchmarks/pipelines.php` for independent native and compiled processes. A PHP 8.4.7 tracing-JIT run measured three object stages at 2.2 µs compiled versus 1.4 µs native, bare class strings at 6.8 µs versus 5.3 µs, and parameterized strings at 7.4 µs versus 6.0 µs. The string cases construct middleware with an injected dependency. Guarded pipeline compilation currently costs more than native execution.

Unreleased Router specialization under `pipelines` requires `framework.stock-helpers`. A supported exact Router with a flat string middleware list, no exclusions or applicable aliases/groups, ordinary mapping storage and verified warm dependencies can skip collection transformations. Sorting, priorities and middleware construction remain live. Subclasses, cold/substituted dependencies, property hooks, non-array storage and unsupported SDK bodies retain native resolution. No route, middleware instance or mapping is cached.

### SDK helper namespaces

Owned framework overlays check unqualified SDK helper calls before invocation and reject namespaced substitutes. Existing substitutes reject compilation too. This avoids adding a new function-resolution cache that could silently choose a different helper. Checks also cover substitutions introduced during a container callback, rather than checking only at pipeline entry.

The optional `'intrinsics' => ['framework.stock-helpers']` contract freezes the absence of namespace-specific helper functions in owned SDK classes for the entire process lifetime. Elide qualifies these calls to their global functions and omits those per-call checks. Existing namespace overrides still reject compilation; introducing them later violates this explicit contract and is unsupported. Global helpers, service bindings, metadata and transformer registries remain live. This contract applies to owned pipeline and `data.scope` declarations, and is separate from immutable-filesystem activation.

The unreleased Router path additionally freezes the absence of these namespace helpers for the process lifetime; existing substitutions reject compilation:

| SDK namespace | Helpers |
| --- | --- |
| `Illuminate\Support` | `is_null`, `is_scalar`, `array_values`, `array_keys`, `array_map`, `array_combine`, `is_array` |
| `Illuminate\Support\Traits` | `func_num_args` |
| `Illuminate\Routing` | `array_pad`, `explode`, `is_null` |

These unreleased specializations have no new accepted HTTP throughput result. Published alpha results remain tied to their recorded source and configuration.

Run `php benchmarks/pipelines.php --stock-helpers` to measure this mode. With native DI, one run measured three object stages at 1.5 µs compiled versus 1.5 µs native, bare class strings at 5.4 µs versus 5.5 µs, and parameterized strings at 6.0 µs versus 6.2 µs. These small differences should not be treated as a general speedup. Add `--container` to compare the combined container/pipeline compiler: that run measured bare class strings at 4.3 µs compiled versus 5.6 µs native and parameterized strings at 4.8 µs versus 6.3 µs. The generated constructor policy is checked before timing; existing middleware objects remain slower, about 1.6 µs versus 1.5 µs. Both baselines run in separate processes with the original container and SDK pipeline. `php benchmarks/serializers.php --scope --stock-helpers` measured scalar DTOs at 3.7 µs versus 3.5 µs and nested DTOs at 5.4 µs versus 5.2 µs. These measurements exclude startup and I/O; neither mode establishes an application throughput gain.

### Nested Data serialization

The experimental `data.scope` contract emits an owned copy of the installed public Spatie `TransformedDataResolver` class, adding specialized private field methods in its actual class scope. It avoids per-call closure binding and leaves DTO transformation methods and vendor files untouched. Load the generated autoloader before the SDK resolver is declared. Activation verifies pinned framework inputs without autoloading them; direct traits are checked at the generated class declaration, and substituted dependencies load the original SDK class. Already-loaded target classes reject activation. Unsupported SDK file layouts reject compilation.

The immutable Collection/DataClass declaration proof is cached as a boolean; field order and property objects remain live on every call. Nested values, contexts, visibility, wrapping, live transformers and schema drift retain native helpers. Exact resolver subclasses use the generic private loop; custom resolver overrides remain in control. SDK reflection and stack/source locations change under this explicit contract. Both nested backends require stock vendor helper namespaces; namespaced helper substitutions reject supported generated execution. Run `php benchmarks/serializers.php --scope` for separate native and compiled processes, so the baseline cannot accidentally use the generated SDK class. This remains experimental: removing closure binding alone has not produced a speedup with the required live metadata guards. A PHP 8.4.7 tracing-JIT run measured scalar DTOs at 4.3 µs compiled versus 3.7 µs native, arrays at 5.1 µs versus 4.2 µs, and nested DTOs at 6.4 µs versus 5.3 µs. These isolated timings exclude startup and I/O.


With `'passes' => ['serializers']` and `'intrinsics' => ['data.native']`, Elide compiles stock `transform()` implementations into scope-preserving plans. Choose one of `data.native`, `data.scope` or `data.plain`; they cannot be combined. Nested DTOs, documented DTO arrays, enums/dates, property transformers, mapping, partials, wrapping and depth use the installed Spatie helpers and live metadata. Custom root `transform()` methods remain native. Changed field schemas use the generic loop without repeating context, metadata factories or visibility callbacks. Plans bind receivers only for each invocation and retain no DTO/resolver, including through exception arguments.

This opt-in contract changes method ownership, stack frames and generated source locations. It requires stock vendor helper namespaces: defining `config` in Spatie's concerns namespace or `array_key_exists`/`array_merge` in its resolver namespace is rejected at compilation, or raises a contract error if introduced afterward. Unsupported installed method/local-state layouts retain native serialization. Vendor files are read as compiler inputs and remain unchanged.

Run `php benchmarks/serializers.php --native` before enabling this experimental path for performance. One PHP 8.4.7 tracing-JIT run measured a nested DTO at 7.3 µs compiled versus 5.1 µs native, scalar DTOs at 4.5 µs versus 3.5 µs, and arrays at 5.4 µs versus 4.2 µs. Temporary scope binding and live schema guards currently outweigh the saved field-loop work. These warm-object measurements exclude startup and I/O; the plain scalar/array contract remains the faster option for eligible DTOs.

### Helper calls

Add `helpers` to `passes` to inline supported `\app()` / `\app('service', [...])` and `\resolve(...)` calls. Function imports such as `use function app;` are also canonical. Helper bodies and signatures are checked against the stock policy, their source files are fingerprinted, and cached function-identity guards retain native calls for replacement definitions. Each call reads the current container; no service instance is captured.

Arguments currently support literal scalars, null/booleans, ordinary `Class::class` names and nested literal arrays with string/integer keys. Expressions that can execute code, throw (including array index overflow) or need runtime signature validation stay native, preserving argument-before-container ordering. Reference-sensitive uses and first-class callables retain their syntax and identity. Unqualified calls inside namespaces remain native because PHP caches global fallback separately at each call site and trait consumer. Inlined calls remove the helper stack frame; stack inspection can observe the generated path.

Run `php benchmarks/helpers.php` for the isolated helper comparison. One PHP 8.4.7 tracing-JIT run measured current-container access at 84 ns compiled versus 92 ns native, a bound service at 154 ns versus 153 ns, and parameterized resolution at 724 ns versus 775 ns. The guard can erase the benefit of removing a helper call. These measurements exclude startup and I/O and do not establish application throughput gains.

### Explicit raw-expression contract

To opt into bypassing stock `DB::raw()` dispatch:

```php
'passes' => ['container', 'raw', 'facades'],
'intrinsics' => ['db.raw'],
```

This replaces supported one-positional-argument calls with `new Illuminate\Database\Query\Expression(...)`. It intentionally skips default-connection resolution, facade mocks and custom `Connection::raw()` overrides. SQL is trusted verbatim, just as with raw expressions. Values still belong in bound query-builder methods. This optimization cannot make interpolated SQL safe.

### Optional scalar DTO contract

With Spatie Laravel Data 4 installed, enable `serializers` and opt into `'intrinsics' => ['data.plain']` to specialize supported scalar and plain-array DTO shapes. The contract assumes the stock Data resolver and configuration services: application overrides of the transformation pipeline must retain the original path instead. The compiler rejects custom transformation methods and property/class attributes; runtime checks retain ordinary behavior for partials, appended data, output naming, depth limits and subclasses. Plain arrays require no class/property/constructor documentation and disabled iterable transformation; changing that policy retains native serialization. Documented element types, nested Data, enums, dates, lazy/optional properties and custom transformers are not yet specialized.

This pass emits an explicit `toArray()` implementation in rewritten DTO source. Other APIs such as `transform()` and `toJson()` retain their library implementation.

### Optional macro materialization

Enable `macros` and `'intrinsics' => ['macros.static']` to materialize supported application-owned Macroable recipes. This contract permits reserved public `__elide_*` implementation methods in rewritten classes, so reflection/method enumeration can see them. Cross-file recipes retain their original `strict_types` mode through artifact-owned generated traits when the class file uses a different mode. Reflection can see these traits and their generated source locations; activation rejects conflicting definitions. Vendor classes are not modified. Generator bodies retain deferred execution, send/throw/return behavior and finally cleanup; existing generators survive registration changes. Generator reflection exposes the generated method under this contract. Only ordinary capture-free closures with supported lexical behavior are copied; closures using captured values, static local state, reference returns/parameters, relative signature types or ambiguous namespace calls retain the original path.

Generated registration tags use a WeakMap keyed by the actual closure. Each compiled call checks the current registration before selecting a body, so replacing or flushing a macro falls back correctly without freezing an old callable. Captured services and request objects are never exported into generated code. Unpacked calls and unknown receiver flows remain dynamic.

### Literal configuration paths

Add `config` to `passes` to emit an owned `Illuminate\Config\Repository` getter. String keys observed in application `config()` calls, Config facade calls and configuration array access become path candidates, alongside literal database/cache manager keys from the installed public SDK. Plans contain key names and class metadata, never configuration values. Values remain live: setting or unsetting a key, changing a database default, and replacing array-backed storage all take effect immediately.

The native getter keeps array input and `getMany()` behavior. Plain array paths preserve literal dotted-key precedence and explicit nulls. Missing paths, lazy defaults, object-backed paths, unknown keys, magic storage and property hooks retain native lookup. The first cold array-helper load also stays native. Activate before the repository class loads; as with other SDK ownership passes, reflection exposes its generated file. Native PHP interfaces such as `ArrayAccess` are checked by symbol kind and identity rather than a nonexistent source file.

Guarded mode checks the relevant `Illuminate\Support` array-helper namespace on each specialized lookup. With the explicit `framework.stock-helpers` contract, those namespace overrides must remain absent for the process lifetime and the checks are omitted; this extends that contract to the array helpers used by this pass. Global default helpers remain live. Unsupported installed getter/helper protocols produce an explicit fallback.

`php benchmarks/config.php` compares native, guarded and stock-helper repositories in three counterbalanced fresh-process trials, with nine rounds per component. Results include callback cost and verify owned-getter activation. A PHP 8.4.7 OPcache/tracing-JIT run measured a dotted repository read at 308 ns native versus 107 ns with stock helpers, and container-plus-repository access at 425 ns versus 243 ns. `DB::raw` measured 954 ns versus 695 ns; a legacy facade/manager proxy control measured 839 ns versus 604 ns (this control is not the current facade pass). Guarded repository reads measured 333 ns and regressed slightly. These synthetic results exclude SQL/PDO and do not establish HTTP throughput gains. The pass remains experimental.

## Unreleased implementation boundaries

The following changes are development work after the published alpha confirmation;
no final microbenchmark or new HTTP acceptance result is attributed to them.

- Under `models` and `framework.stock-helpers`, eligible primitive casts read current
  cast definitions, cache and key policies. The first eligible read performs native
  `getCasts()` lookup to preserve initial namespace-helper binding; only immutable
  decisions are cached. Existing helper substitutions can decline transformation,
  and late substitutions retain native execution.
- Eligible literal facade accessors read a live warm `resolvedInstance` array entry
  inside the original facade frame. Cold entries, custom accessors/root methods,
  non-array storage and substituted definitions retain native lookup. This adds no
  separate service-object cache and preserves swaps and resets.
- Under `pipelines` and `framework.stock-helpers`, proved stock parser methods cache
  at most 64 string parses, each at most 4,096 bytes. Custom parsers, unproved class
  definitions and other inputs retain native parsing. Cached values are parsed names
  and string parameters, never middleware instances or request objects.
- Method-injection guards cache immutable definition acceptance by runtime receiver
  class, while checking receiver-specific method bindings on every call. Pure
  factories reuse root identity already proved at entry; reflective/default helpers
  retain their checks. Services, callbacks and mutable container policy are not cached.
- Collection-eliding validation paths prove constructor/destructor, property-storage
  and helper behavior before omitting allocations. Unsupported lifecycle hooks,
  property hooks and helper protocols retain the native Collection path.
- PHP 8.6 partial-application syntax is preserved at unsupported rewrite sites,
  including call placeholders, rather than treated as ordinary call arguments.
  Parsing requires `nikic/php-parser:^5.9`; syntax preservation alone does not claim
  execution support for every PHP/runtime combination.

## Performance

Run the repeatable synthetic benchmarks:

```sh
composer benchmark
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable benchmarks/run.php
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable benchmarks/methods.php
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable benchmarks/controllers.php
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable benchmarks/activation.php
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable benchmarks/eloquent.php
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=disable benchmarks/models.php
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M benchmarks/guarded-dispatch.php
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M benchmarks/run.php
php -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d opcache.jit=tracing -d opcache.jit_buffer_size=64M benchmarks/config.php
```

The DI benchmark constructs five fresh objects per graph across nine rounds of 10,000 graphs. The method benchmark isolates container-driven own and inherited object/static calls, class-at-method factories and invokable objects/factories with a singleton dependency, comparing defaults and named overrides across nine rounds of 20,000 calls. Both alternate execution order and report medians/ranges. The controller benchmark compares ordinary metadata, live Config attributes and bound-record dispatch with a singleton dependency and no HTTP I/O. The Eloquent benchmark compares guarded fluent forwarding and SQL passthrough with ordinary Laravel dispatch. The model benchmark uses nine alternating fresh-process pairs to compare native integer/float/JSON/object/collection, custom-caster, datetime and traditional/Attribute accessor reads plus cached-accessor and changed-cast fallbacks, warming each case and excluding process/build startup. It verifies the loaded implementation and output types. The activation benchmark compares full fingerprint verification, JSON decoding and immutable header activation on 512 synthetic files; it isolates activation checks and excludes Composer/class-map startup. Do not equate a microbenchmark with endpoint latency or assume every pass improves every workload. The experimental `eloquent` pass specializes the installed framework dispatch body into cached, class-scoped closures. The current guarded control can be slightly slower than native Laravel dispatch, so it remains optional rather than a default performance recommendation. Measure actual application paths before enabling it.

One PHP 8.4.7 run with OPcache on and JIT off measured generated scalar/JSON/collection reads at 637–1,033 ns versus Laravel’s 1,705–2,087 ns. A custom caster measured 2,908 ns versus 3,443 ns; datetime measured 2,822 ns versus 3,905 ns. With tracing JIT, the custom caster measured 1,683 ns versus 1,997 ns and datetime measured 2,032 ns versus 2,802 ns. A changed-cast fallback remained slower: 2,033 ns versus 1,703 ns without JIT, and 1,228 ns versus 1,031 ns with JIT. These local medians include attribute access and benchmark-call overhead; they are workload measurements, not portable latency guarantees.

The accessor extension measured 520 ns versus 737 ns for a traditional accessor and 911 ns versus 1,097 ns for an uncached Attribute accessor with JIT off. With tracing JIT, these measured 288 ns versus 405 ns and 438 ns versus 611 ns. A warmed cached accessor took the native fallback and measured 1,030 ns versus 966 ns without JIT, or 582 ns versus 558 ns with JIT; its fallback overhead remains part of the cost.

The guarded-dispatch benchmark isolates receiver selection plus a trivial method, rather than Laravel callback cost. A PHP 8.4.7 tracing-JIT run measured a 16-class last-arm lookup at 112 ns with a first-arm conditional plus match versus 434 ns with the linear chain; rotating all 16 classes measured 209 ns versus 340 ns. First-arm hits measured 90 ns versus 86 ns. Three-class rotation favored the chain, so match is selected only at four or more distinct paths with stable definition guards.

## Development

```sh
composer install
composer validate --strict
composer lint
composer test
composer test:distribution
```

Tests use independently written synthetic applications and public Laravel APIs. They do not contain private application snapshots, production traces, credentials or company-specific fixtures. See [architecture](architecture.md), [contributing](../CONTRIBUTING.md) and [security](../SECURITY.md).

MIT, copyright Jake Casto.

The separate distribution check requires Composer and the PHP zip extension. It archives the package, installs only production dependencies in temporary consumers, and exercises both distribution and symlinked path repositories. It does not use your global Composer configuration.

Benchmark processes disable OPcache file-update protection so their newly generated PHP is cacheable immediately. The command-line setting also makes the benchmark entry script eligible; this changes only the benchmark process.
