# Coverage and implementation roadmap

The objective is application-wide compilation of Laravel's wiring and magic. This is an active compiler project, not a claim that all dynamic behavior is already statically resolved.

## Implemented

- CLI: init, analyze, compile, verify, explain, profile and owned-build clean; JSON reports and conservative strict mode.
- Project boot and non-instantiating registration capture.
- Source parsing, imported class resolution, rewritten source overlays, generated class maps and input/artifact integrity checks.
- Constructor builds for named-class dependencies, contextual primitives, union/intersection parameter policies, variadic dependencies, reference arguments and supported constant-expression, array-spread/lookup and conditional defaults.
- Recursive SelfBuilding constructor wiring with native factory hooks, fresh factory reflection and version-specific failure cleanup.
- Attributed constructor/method parameters and class callbacks with live handlers/configuration and fresh reflection identity/lifetime policies.
- Cold class autoload before dependency/context resolution, including top-level service-binding side effects.
- Cached definition-identity checks for constructor/method/controller plans, alternative-definition fallback and source-ownership rejection.
- Canonical symlink source locations and mapped definition identities.
- Structural source-load guards for injected model/serializer/macro methods: unresolved or substituted dependencies load original files without early dependency autoload.
- Method injection for supported object and static array/string callbacks with named/type overrides, defaults, variadics, reference arguments, trailing arguments and matching missing-parameter errors.
- Inherited instance/static/trait method injection with declaring-class context, late static binding, live parameter attributes and receiver-specific method bindings.
- Class-at-method/default-method factories and direct invokable objects with ambient/declaring context policies, current method bindings, singleton targets and single-resolution fallback. Loaded implicit invokable class strings are eligible; cold implicit strings retain native autoload.
- Union/intersection/DNF routes, scalar/class variadics, reference-backed route values and declaring-scope self/parent types.
- Constructor/method policy guards preserve customized parameter/callable resolution; empty-attribute elision requires a proven no-op body. Unresolved parent types keep native lookup and unresolvable parent constants keep native default evaluation.
- Controller metadata with live parameter attributes, fresh reflection lifetimes, native sentinel/default/callback policies and custom-pipeline fallback. Attributed complex, variadic and reference parameters are supported.
- Reference-returning method/controller targets preserve value-returning wrapper semantics and existing nested/object identity.
- Opaque method-level annotations remain on original methods during generated injection; engine attributes and explicit reflection remain available.
- Attributed class graph factories retain fresh class/parameter attribute handling, callback-driven rebinding, live configuration, attribute-based scoped lifetimes, exception behavior and container release; class attributes are recorded as live planning metadata rather than a blanket native boundary.
- Experimental warm pure-graph flattening emits nested direct allocations for promoted-property and assignment-only constructor trees, including subgraphs in ordinary constructors. Cold definitions, mutable registration/lifetime policy, applicable callbacks, opaque factories, execution hooks and unsupported declarations keep the existing backend. Live callback-type filtering retains late class aliases without keeping callbacks or containers alive. Tests cover cold loading context, native discovery/resolution state, stack/override pointer state, transient/scoped identities and policy mutation fallback.
- Real HTTP and serialized sync-queue parity tests, including validation/authorization, middleware/events, failure hooks, method rebinding and consecutive scope reset.
- Literal facade targets in the native SDK magic frame, preserving dynamic roots and access scope; preloaded base facades retain native dispatch.
- Guarded stock database/cache manager forwarding.
- Wide receiver dispatch uses match for four or more distinct classes with stable guards; small/duplicate/unproven sites retain ordered chains.
- Definition-aware Eloquent/macro dispatch and macro registration, with original reference binding, lexical visibility, return values and cold autoload fallback.
- Fixed-point loop-carried receiver candidates reach early body/condition/update sites and nested loops, without evaluating application code; candidates retain exact-class guards and original-call fallback.
- For/foreach/while/do exit joins retain entry/intermediate candidates, with exact-class guards for zero/repeated iterations and early breaks.
- Try/catch/finally receiver joins retain intermediate assignments and native exception/finally execution.
- Match-result and null-coalescing receiver candidates retain strict/lazy expression evaluation and native unmatched/reference behavior.
- Nested if/elseif/else and switch/fallthrough candidate joins retain exact-class dispatch guards and original-call fallback.
- Relative parameter and trait-this candidates from known source consumers, including nested traits and canonical source class names, without invoking/autoloading consumers.
- Lexical self/parent and receiver-specific static member hints across inherited methods and trait composition, with scope-specific caches.
- Trait properties/methods, nested composition, alias/precedence rules and consumer-specific self hints, without executing trait code.
- Source-declared/promoted/inherited property and method-return receiver hints for local aliases, without evaluating members during compilation.
- Stable already-loaded external class/interface/trait member declarations supply receiver candidates, including declaring self/parent and consuming-class trait scope. Metadata sources are fingerprinted; unknown classes are not autoloaded and untyped/evaluated members retain native dispatch.
- Guarded Eloquent forwarding for receiver candidates, including local aliases, native factories and lexical macro/scope/subclass fallback.
- Typed relation lookup preserves native relation/lazy-loading helpers, attribute/cast precedence, cache identity and mutation; custom classification and framework namespace method-helper overrides retain fallback.
- Traditional and Attribute accessor lookup with original helper invocation, raw capture before factory side effects, precedence, cached values and mutable-object writeback.
- Direct custom/other model cast-pipeline entry with live caster arguments/factories/nulls, object caching and mutation writeback; compilation does not instantiate casters.
- Supported native scalar/float/JSON/object/collection/date/timestamp model casts with live decoder/date helpers, timezone and format behavior with custom-pipeline, cast-registry, cache and subclass fallback.
- Optional plain scalar/array Spatie Data serializers with explicit contract, effective cached metadata/transformer/selection checks and partial/additional/mapping/depth/subclass fallback. Cold/lazy metadata and custom resolver/visibility/default-wrap policies remain native; cached compiler closures retain no resolver.
- Opted-in application-owned, capture-free Macroable recipes, including lazy generators with send/throw/return/finally parity, materialized with current-registration identity guards.
- Stock canonical/imported app/resolve helper inlining with pure literal arguments, current-container access, signature/body proofs, function-identity guards and metadata fingerprints. Dynamic arguments, reference-sensitive uses, first-class callables and unqualified namespace resolution caches retain native syntax.
- Experimental data.native plans compile the installed transformation protocol and nested/annotated DTO field loops while retaining native value/context helpers. Tests cover child mutation, dates/enums, documented arrays, mapping/partials/depth, schema drift, custom pipelines, normal/exceptional destructor order and exception receiver lifetime. Scope binding currently makes this path slower in the isolated benchmark.
- Experimental data.scope emits owned public SDK resolver declarations with direct private field methods and no receiver binding. Cold trait loading order, dependency substitution fallback, already-loaded target rejection and post-load artifact verification are tested. Only immutable class-definition proofs are cached; live property aliases/subclasses and mid-call metadata mutation retain native behavior. It remains slower than native in the isolated benchmark.
- Experimental pipeline SDK overlays compile known public middleware handle calls in native closure/exception frames, with live container/parameter policies, callable priority and generic custom-pipeline fallback. Real HTTP global/route middleware and termination, identity substitutions, magic property reads, retained exceptions and cold trait/interface loading order are tested.
- Stock parser-body proof and literal bare middleware-name parsing, preserving leading slashes, colon parameters/class aliases, custom parser policy and late helper substitution checks. Combined container/pipeline benchmarks exercise injected middleware constructors and report both gains and regression cases.
- Shared pure parentless SDK declaration overlays preserve direct trait/interface order and reject existing namespace helper substitutes. Guarded helper calls reject late substitutions; an explicit framework.stock-helpers contract qualifies calls to globals and forbids later namespace substitutions. Both modes remain slower than native in the isolated pipeline benchmark.
- Event dispatcher queue reflection lowered to a direct loaded-type predicate, preserving original cold-symbol autoload and reflection error handling. No registration, receiver or queue decision is snapshotted. Tests cover cloning, live queue preferences/options/bindings, delivery, event/listener commits, wildcard/subscriber/invokable order, stop propagation, subclass overrides, SDK argument layouts, substituted interfaces and both exception-argument settings.
- Experimental bus dispatcher trait metadata compilation with complete parent/nested-trait order, global helper source/identity proofs and substituted-definition fallback. Real sync-queue delivery, current bindings/handlers, pipeline hooks, sync job reuse, custom helper fallback and retained exceptions are tested in guarded and stock-helper modes. Benchmarks separate trait discovery from combined method injection gains and include a traitless regression control.
- Same-line ambiguous helper declarations retain native lookup rather than proving a different conditional body.
- Experimental validator SDK overlays lower known public rule dispatch to literal virtual calls in the original frame, retaining runtime parsing/data, extension changes, implicit/dependent/wildcard policies, messages, rule objects, callbacks, subclass overrides, argument unpacking and retained exceptions. Unsupported call layouts report fallback. Fresh-process HTTP FormRequest tests cover authorization, request-dependent rules and scope reset alongside DI/controller/event/pipeline compilation. Benchmarks include unchanged overlay and custom-extension controls.
- Experimental route SDK overlays compile observed public action names into literal virtual calls inside the dispatcher and base controller frames. Live parameter hooks, callAction overrides, static/invokable/magic/private-substitution cases, references, variadics, named helper arguments/errors, unsupported layout fallback and retained exceptions are tested. HTTP FormRequest coverage combines routes with DI/controllers, pipelines, events and validation; benchmarks separate unchanged SDK overlays, native/compiled parameter plans, direct calls and magic regressions.
- Default expressions are resolved within the actual declaring class or consumed trait, following direct/nested trait aliases. Same-line sibling methods cannot supply each other’s defaults, and trait aliases cannot accidentally use an unrelated class’s matching method name. Ambiguous trait origins retain fallback.
- Real Application constructor eligibility uses a full installed class-resolution body/signature proof before relaxing bound() ownership. Optional/default calls remain live, including deferred providers and custom bound() behavior; modified SDK protocols retain native fallback. Tests cover rebinding, contextual/scoped services and call ordering.
- Counterbalanced fresh-process application benchmarks include real HTTP, active DI/SDK-plan checks, response-stream parity, latency/throughput, cold setup/activation, PHP/RSS/OPcache memory, transient graph construction and singleton controls. Current results do not establish an overall request-throughput gain and show a memory cost.
- Same-file duplicate declaration sites are ineligible for metadata specialization, including alternate declarations with identical file/inheritance identity; constructor, callback and controller defaults retain native boot selection.
- Explicit stock raw-expression intrinsic.
- Diagnostic inventory for helper calls, instance calls, properties, macros, serializers and magic definitions.
- Synchronous resolution and container-callback profiling with separate boot/workload phases, nested/singleton/failure accounting and cross-category exclusive time. Requested callback labels avoid early autoload, captured values and object retention; closure locations become project-relative and anonymous-class identifiers omit embedded source paths. Tests cover references/factories, cold class order, lazy generators, active-session recovery, CLI output and real HTTP FormRequest rules/authorization plus scoped resolution. Instrumentation includes user bodies; direct SDK calls and overlapping coroutine requests remain outside this attribution model.
- Concurrent build/clean exclusion, terminated-owner recovery and single-winner publication/cleanup tests with verified artifacts and stable lock inode.
- Optional verification/activation against pinned framework source files without declaring cold framework classes; loaded substitutions and changed inputs still reject. Native-scope serializer overlays use this path before installing their owned class map.
- Locked, staged artifact publication; source, framework, Composer and artifact fingerprints.
- Explicit immutable-release activation with deployment-time verification and a small runtime compatibility header.

## Next compiler work

1. Prioritize complete DI service-graph and facade/manager chain elimination over small dispatch rewrites. Warm purely structural graphs can now flatten; user-code and dynamic graph boundaries still retain nested resolution. Expand unsupported default-expression policies; reduce reflective policy work only under equivalent metadata contracts. Match Laravel's exact version-specific policies.
2. Complete source-overlay compatibility: Composer eager files, includes/requires, anonymous-class identity and source reflection. Source magic constants support constant-expression contexts; currently unsafe file-identity cases disable overlays rather than emitting misleading output.
3. Expand local receiver analysis with unloaded external-ancestor, unknown-consumer and dynamic property/method-return analysis, and use them for managers, model calls and helper specialization.
4. Expand capture-free Macroable recipes into additional lexical forms and framework-owned macro call sites without snapshotting bound objects/resources. Retain registration identity guards and lexical scope.
5. Deepen custom model cast/accessor resolution and expand untyped/dynamic relation dispatch only with equivalent missing-attribute, lazy-loading and mutation behavior.
6. Optimize live metadata checks in the experimental native-scope nested/annotated DTO backend, deepen serializer specialization, and deepen validator parsing and dispatch with live transformer/context/authorization policies.
7. Deepen middleware pipeline compilation beyond guarded literal dispatch; deepen event listener/callable and queue-option compilation; deepen route execution and job dispatch and framework helper calls without losing ordering, hooks or request/job scope.
8. Optimize Eloquent body specialization beyond its current guarded control without freezing mutable runtime behavior. Deepen dispatch attribution beyond container callbacks and add budgeted pass selection; source inventory and instrumented timings are not end-to-end performance evidence.
9. Run a full Laravel 12/13, PHP 8.3–8.5, OPcache/JIT, HTTP/queue/long-running-worker compatibility matrix and adversarial mutation tests.
10. Expand concurrent build testing, deployment integration, privacy/release checks and package publication.

## Dynamic operations need a contract

Applications can introduce new classes through eval(), register macros or swap services after boot, inspect method_exists()/reflection, and select implementations using request data. A single boot cannot establish all future behavior. Whole-application compilation therefore requires both generated code and a policy: preserve dynamic operations, guard assumptions with fallback, or explicitly freeze the supported parts of the application.

Strict mode is a way to find those boundaries. It is not a promise that ordinary Laravel applications currently have zero unresolved candidates.
