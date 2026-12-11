# Changelog

## Unreleased

- Use match lookup for wide distinct receiver sets with stable guards; preserve lexical/reference fallback and ordered duplicate/mutable-guard paths. Add selection benchmarks and adversarial dispatch checks.

- Infer relative parameter and trait-this receiver candidates from known source consumers while retaining unknown/subclass fallback and canonicalizing source class names.

- Preserve declaration/trait-consumer self/parent scope and late-bound static receiver scope when inferring member results.

- Infer trait member receiver candidates through nested composition, aliases, precedence and consumer self context without invoking trait code.

- Join for/foreach/while/do exit candidates, retaining zero-iteration entry types and intermediate assignments before early breaks.

- Join receiver candidates through try/catch/finally, including intermediate assignments before possible exception edges.

- Qualify injected model/DTO internal helpers so application namespace functions cannot intercept generated lookups or serializer configuration.

- Compile typed model relation lookup while retaining native precedence, relation/lazy-loading helpers and caches; verify custom-classifier and namespace-helper fallback.

- Benchmark traditional/Attribute accessor reads and warmed cached-accessor fallback, documenting gains and guard overhead.

- Compile traditional/Attribute accessor lookup while preserving original helpers, precedence, raw-value timing, factory calls, caching and mutable-object writeback.

- Benchmark custom caster and datetime reads, and enforce generated/native implementation identity before timing.

- Compile custom/other model cast lookup into the live Laravel cast pipeline without instantiating casters or freezing arguments/factories/null/cache/writeback policies.

- Compile native date/datetime/immutable/timestamp model casts through live date helpers, preserving runtime timezone, format and helper overrides.

- Infer receiver candidates from match results and null-coalescing expressions without changing strict/lazy evaluation or native errors.

- Join switch receiver candidates across matched/unmatched cases, breaks and fallthrough while retaining exact-class dispatch guards.

- Compile array-spread and constant-array lookup injection defaults without freezing constant values or key policies.

- Exercise competing compiler/clean processes, terminated lock-owner recovery and stable lock inode across repeated publications.

- Compile plain-array Data properties with live iterable-policy guards and native fallback for documented element metadata and partials.

- Add fresh-process model-cast benchmarks with implementation/result checks, alternating order and explicit fallback measurements.

- Specialize native float/JSON/object/collection model casts while preserving live model helpers, decoder changes/errors and cast-registry fallback.

- Compile capture-free generator macros with deferred execution, send/throw/return/finally behavior and live registration guards.

- Join receiver candidates across if/elseif/else and nested branches, retaining guarded dispatch and lexical fallback.

- Follow source-declared parent classes and interface inheritance for cached member receiver candidates without autoloading or evaluating members.

- Track source-declared/promoted property and method result types through local aliases into guarded dispatch candidates.

- Compile conditional default expressions without evaluating their branches during compilation; parenthesize embedded defaults to preserve precedence.

- Compile recursive SelfBuilding constructor wiring while retaining native factory hooks, reflection metadata and failure cleanup.

- Compile reference-returning method/controller targets while retaining Laravel's value-returning wrappers and nested/object identity.

- Compile complex/variadic/reference and relative route parameter signatures with native splicing and callback policies.
- Preserve unresolved parent type/default behavior and canonicalize aliased declarations before emitting class references.
- Guard constructor/method specialization against customized parameter/callback policies; prove empty-callback elision from installed source.

- Compile controller parameter attributes with live handlers, fresh metadata and native callback/default policies; retain custom dispatcher pipelines and runtime parameter-type classification.
- Allow opaque method-level attributes during method/controller parameter compilation without instantiating annotation objects.

- Compile class-at-method/default-method and invokable callbacks while preserving factory context, method-binding policies, current target resolution and single-resolution fallback.

- Compile inherited instance/static methods with declaring-class injection context and receiver-specific method bindings; deduplicate method definition metadata per class.

- Compile public static array/string container callbacks with Laravel method-binding distinctions, live attributes, cold-autoload order and version-specific exception cleanup.

- Guard Eloquent/macro dispatch and macro registration against substituted definitions before argument evaluation; preserve lexical calls, references and cold registration autoload.

- Guard injected methods before source loading; unresolved or substituted parents, traits and interfaces use original files without early dependency autoload.
- Add a PHP CLI for application inspection, compilation, verification and coverage diagnostics.
- Generate constructor, method injection, controller, facade, manager and typed Eloquent specializations with documented runtime fallbacks.
- Add a raw-expression intrinsic requiring explicit opt-in.
- Add synthetic compatibility tests and repeatable DI benchmarks.
- Add resolution profiling, atomic artifact publication, guarded native-model casts and optional plain scalar DTO serialization.
- Compile variadic and reference constructor/method arguments with Laravel-compatible contextual lookup, array packing and caller-reference boundaries.
- Verify production-only distribution and symlinked Composer installs; use Composer proxy autoload paths and exclude all default generated build artifacts from archives.
- Add opt-in immutable release activation, full deployment verification and a synthetic startup-cost benchmark.
- Track local, factory and closure receiver candidates; preserve lexical fallback calls, subclass references and reference-sensitive expression syntax.
- Add an Eloquent dispatch benchmark and make generated benchmark PHP immediately eligible for OPcache.
- Specialize the installed Eloquent dispatch body in its original helper namespace and class scope, retaining mutable branches and forwarding exceptions without separate scope/registry metadata guards.
- Compile surrounding wiring for attributed constructor/method parameters and class callbacks while retaining fresh metadata, live handlers/configuration and framework-specific policies.
- Preserve cold service autoload before dependency resolution and consumer-stack changes.
- Guard generated wiring with cached class/parent/trait/interface identity checks and retain native behavior for alternative definitions.
- Reject conflicting source ownership and preserve canonical symlink locations in overlays and macro recipes.
