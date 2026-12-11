# Architecture

Anneal specializes runtime discovery into ordinary PHP. It is not a PHP-to-native compiler and does not serialize an application object graph.

## Compilation

1. Load the project Composer autoloader. Optionally boot the application in the current CLI process.
2. Parse configured source roots and resolve imported names using nikic/php-parser.
3. Read constructor/method metadata. With a booted container, inspect registered class recipes. Only Laravel's own normalized class-binding closures are decoded; arbitrary factories remain opaque.
4. Generate supported passes and a broad inventory of unresolved dynamic operations.
5. Emit rewritten source, generated dispatch/container classes and a deterministic manifest into a separate project-local directory.

Boot observations are not proof that other execution paths cannot exist. Generated DI retains Laravel resolution around specialized construction. Runtime macros and subclass overrides use fallback paths rather than a single observed implementation.

## Semantics that matter

Constructor specialization occurs inside build(), preserving Laravel's consumer build stack. Cold class autoload completes before that consumer is pushed or its dependencies are resolved, retaining top-level binding side effects. Generated closure bindings alone can change contextual behavior, so they are not the general strategy. Parameter overrides trigger the original build path.

Default expressions are parsed rather than obtained through ReflectionParameter::getDefaultValue(): reflecting `new` defaults can execute constructors, and freezing constant values can capture build-time configuration. Supported constant/literal expressions remain runtime expressions. Private constants, object initializers and unsupported lexical defaults retain the original path. Conditional/evaluated declarations and conditional ancestors are not treated as fixed recipes from one boot observation.

Facade proxies accept variadic arguments and resolve their root inside the method, after arguments have been evaluated. Moving root resolution into the receiver expression would change behavior when evaluating an argument swaps the facade. Arguments are unpacked from the proxy's local array, retaining the original magic-call reference boundary.

Eloquent adapters evaluate the receiver and arguments in source order. An exact-class branch selects a cached static closure bound to Builder scope. Its body is cloned from the installed public __call implementation with a literal method input, retaining the original helper namespace, scalar-call mode, mutable registries, scopes, passthrough rules and forwarding exceptions. The closure captures no builder or request objects. Unsupported dispatch-local reflection, nested execution, static local state and scope-relative return types retain the original implementation.

Generated source preserves __FILE__, __DIR__ and __LINE__ through source-location rewriting, including constant expressions. Reflection still sees generated files, and exception stack locations change. Builds are tied to their release path to avoid relocating reflected default values. Unsafe include/eval/anonymous-class identity currently disables source overlays. A complete deployment system must also account for eager Composer files and source reflection; see the coverage document for current limits.

## Artifacts and privacy

The manifest records relative paths, source/artifact hashes, compiler/PHP versions, selected contracts, Composer metadata hashes and diagnostics. No environment variables, container instances or arbitrary closure captures are serialized. Generated source is application source and must remain a private deployment artifact. It is excluded from this package's archives and Git exports.

No daemon, telemetry endpoint, external compilation service or remote artifact upload is used.

## Integration boundaries

Generated application classes must be selected before the application is constructed. Anneal does not copy an already-booted container into a replacement. Source overlays must load before original application classes. A custom Application or controller dispatcher requires explicit integration; automatically replacing it could discard user behavior.

Default semantics favor dynamic fallback. A future frozen-production mode can eliminate more guards only under explicit, testable immutability contracts. It must never quietly promote scoped/request dependencies to process-wide singletons.

Metadata provenance includes source files used by accepted recipes, including parents and traits outside configured source directories. Configuration and booted bootstrap files are also fingerprinted. External dependencies are located through Composer without loading original overlay classes. Changing those files invalidates activation.

Parameter defaults are compiled from syntax rather than evaluated through reflection. Supported constant expressions remain runtime expressions; object initializers and inaccessible class constants use Laravel fallback. Conditional or runtime-created class declarations cannot become unconditional construction recipes.

`Anneal\Laravel\Bootstrap` selects the generated application during normal execution, the stock application while compiling, and an instrumented application while profiling. Selection happens before construction, so stale builds do not prevent rebuilding.

Generated constructor and facade dispatch files deliberately use weak scalar call semantics, matching Laravel reflection and magic dispatch even when the application caller uses `strict_types=1`. Source overlays retain the original file declaration.

Constructor primitive, union and intersection parameters follow Laravel's non-class dependency policy: contextual name binding, then default or nullable value, then a matching resolution exception. Unions are not resolved by selecting a member type. Method calls follow BoundMethod's different policy: explicit name wins over type-key override; unbound optional classes use defaults on Laravel 13 while Laravel 12 resolves them, and leftover arguments are appended in insertion order. Compiled missing-parameter exceptions retain the original messages and dependency evaluation order.

Variadic construction follows Container's array-merge and contextual-alias policies, including its missing-binding fallback; method injection follows BoundMethod's injected-array flattening and final positional packing. These policies differ. Explicitly named/type-key overrides become local values, while unconsumed trailing positional references retain their original aliases. Generated calls preserve those boundaries, including references retained by constructor properties. Reference-returning methods retain fallback.

Method-call failure cleanup is also version-specific: Laravel 12 retains the pushed consumer after an exception, while Laravel 13 uses a finally block to remove it. Generated calls follow the installed implementation, including the effect on later contextual resolution; compilation does not silently repair framework behavior.

The `release.immutable` contract moves repeated filesystem verification out of activation. Build publication and the explicit verify command always check full fingerprints. Generated loaders embed a minimal PHP header and call `activateImmutable`, which checks compiler/build format, PHP version and release location without reading manifest JSON or hashing files. Deployment must preserve the entire verified release. The ordinary `Artifact::activate` API still performs full verification even for an immutable build.

Receiver hints collect local aliases, new instances, native function return declarations and closure captures without invoking factories. Their function-return and declared-member indexes are built once and shared across file visitors. Declared and promoted properties and method results can seed local aliases without reading properties or invoking methods during compilation; Source-declared parent classes and interface inheritance supply cached member candidates; dynamic member names, external ancestors and trait composition remain unsupported. If/elseif/else joins merge entry and branch-exit candidates, including nested branches, without claiming reachability proofs. Switch joins retain entry, case and fallthrough candidates. Match-arm results and null-coalescing expressions merge receiver candidates without rewriting their evaluation. Loops and exception-flow joins remain future work. These are optimization candidates, not control-flow proofs. Eloquent and macro paths branch on the receiver's exact class before evaluating arguments; the other branch retains the original method call in its original lexical scope. Reference-sensitive expression positions retain source syntax because replacing a call with a conditional expression can change PHP's reference rules.

Attributed parameter wiring delegates to the installed Laravel resolver with fresh reflection metadata. Constructor metadata remains alive through construction and class callbacks; method metadata is released before invoking the callback, matching BoundMethod. The runtime bridge is a stateless closure bound to BoundMethod scope, preserving its called class without retaining containers. Class attribute callbacks run after construction. Attribute instances, handler registrations, configuration values and callback results are never captured during compilation.

Definition plans validate class origin and hierarchy before generated constructor/method/controller wiring runs. Source-file origins are translated through the generated source map, including canonical symlink targets. Decisions cache booleans only; services and reflection parameter objects remain uncached. Class, parent, trait, interface-name or instantiability mismatches use the original framework path. Loaded declarations conflicting with indexed source ownership reject source-overlay publication.

Files receiving injected model, serializer or macro methods have an additional source-load guard. Every dependency outside the same source file (parent, traits and interfaces, recursively) must already be loaded and match its compiled definition. An unresolved or substituted dependency selects the original file, and the definition registry records its original location. The guard never triggers dependency autoload itself: top-level file side effects keep their normal order. This conservative fallback can reduce structural-pass coverage on a cold application; dependencies normally loaded during framework boot remain eligible.

Eloquent and macro call sites additionally check definition identity before evaluating arguments. Each generated dispatch class stores the expected graph once as a constant and caches only the boolean result for that immutable loaded class; no services, receivers or parameter values enter this cache. A name-matching replacement therefore takes the original lexical call, preserving declared-method reference binding and visibility. Macro registration uses the same guard only after the target is loaded, so a cold registration retains ordinary PHP autoload. Reference-sensitive static registration expressions retain their entire original syntax.

Method injection also specializes public static methods through canonical class-array, object-array and `Class::method` callbacks. The original callback is retained for fallback. String callbacks bypass method bindings as Laravel does; arrays preserve current binding lookup and rebinding. Class definitions load before the consumer stack is pushed, then generated argument resolution runs with the declaring class context. Native paths retain aliased static callbacks and unsupported signatures.

Inherited method plans are keyed by receiver class and method, but push the method's declaring class onto the consumer stack, matching Laravel's callable reflection. Direct invocation retains the actual object/class and late static binding. Method bindings still use the receiver class, while parameter `self`/`parent` types and attribute metadata use the original declaration. The generated method-definition table stores one expected graph per class rather than repeating it for each inherited method.

Factory callback normalization preserves BoundMethod's separate policy: targets resolve through `make()` without forwarding method arguments to the constructor, and method injection keeps the ambient consumer context. Bindings and lifetime changes remain live. A fallback after target resolution calls BoundMethod with the already-resolved target, avoiding a second factory execution. Direct invokable objects preserve their declaring context and bypass method bindings; array and factory invocations honor bindings. Implicit invokable class strings use the generated route when the class is already loaded, while cold implicit strings keep the original autoload path. Ordinary callback arrays skip factory parsing.

Controller attribute plans retain a fresh complete parameter vector per dispatch and delegate attributed parameters to the installed route transform. Defaults, skipped-value sentinels and after-attribute callbacks keep their native order and lifetime. Ordinary parameters retain generated lookup/splice instructions; enum classification checks the actual loaded parameter class and caches only its immutable boolean, preserving missing-type errors before service resolution. Definition graphs are stored once per controller class. Dispatcher class policies are checked once per concrete dispatcher class; overrides of the dependency pipeline select native resolution. Opaque method annotations stay on the invoked method, including PHP engine attributes, and compilation does not instantiate attribute argument objects.

The artifact loader checks the framework dispatcher definition before requiring its generated subclass, including immutable activation. A substituted framework parent is rejected before PHP compiles an incompatible generated inheritance declaration. Custom subclasses that retain the compiled framework parent continue to use the pipeline policy guard and native fallback.

Route signature plans follow the framework's distinction between named class types and union/intersection/DNF types: complex types receive existing route values/defaults without class injection. Scalar variadics retain route arguments; named-class variadics preserve the native single-value splice instead of adopting constructor/method flattening rules. Reference-bearing parameter arrays stay intact. Relative class types resolve against the method's declaring class, including inherited trait methods; an unresolved parent remains the literal native lookup name. Parent constants with no declaring parent retain native default evaluation. All route parameters keep their after-attribute callback, including empty lists and their shared skipped-value sentinel.

Constructor and method wiring can elide empty callbacks only after the installed callback body is proven to be an attribute-array foreach with no outside work and a compatible signature. Concrete container classes with overridden callback, parameter-resolution or callable-context hooks select their parent pipeline; immutable class metadata caches booleans only. Callback-policy source is fingerprinted with the build. Plan keys and class references use reflected canonical names rather than alias spelling.

Reference-returning targets are eligible for generated parameter resolution. The generated container call and inherited controller dispatch remain value-returning wrappers, matching Laravel: assigning the wrapper result does not expose the target's reference, while reference-bearing array entries, object handles and reference-yielding generators retain their normal identity. The target itself is invoked with its original reference-return declaration intact.

Injected model and DTO implementation helpers use fully qualified global function names. Application namespace functions retain their original call sites and cannot intercept generated internal array checks, object-variable reads or Laravel configuration access.
