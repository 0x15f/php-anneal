# Native validation success protocol

This experiment removes repeated rule parsing, data lookup, optional-rule checks and failure bookkeeping from successful plain builtin validation. It applies to live validator rules and input, without identifying an application, route, request class or benchmark value. It does not establish an HTTP throughput result; that requires the integrated application benchmark.

## Eligibility and fallback

The generated prefix runs only for the exact native `Illuminate\Validation\Validator` class. Subclasses, registered extensions, existing excluded attributes, an exponent callback, empty rule sets and nondefault numeric or dependent-rule state use the native `passes()` body. The dependent-rule comparison uses immutable SDK defaults and remains live even after callers clear the public extension registry. Relevant helper overrides in the Validation, Validation\Concerns and Support namespaces also decline. Every newly introduced builtin call uses its explicit global name.

The native Str studly cache remains live. A scope-bound reader, created once without capturing application state, reads its current contents on each attempt. Unexpected cached spellings of the supported builtin names decline; a subclass exposing that protected cache cannot redirect native parsing while the prefix silently assumes default spellings. No reflection runs for this check on each request.

Each attribute lookup follows the verified native Arr precedence: an exact full key first, then dotted segments. Every traversed container must be a plain array, and the selected value must be an array, scalar or null. Missing keys, object accessors and resources decline before invoking them. Selected arrays need no recursive scan because the supported rules only inspect their type and count; unrelated request data is not traversed. Every expanded attribute must include the literal `required` rule, and every rule must be a lowercase `required`, `string`, `array`, `integer`, or `min:N`/`max:N` with a nonnegative bound of at most nine digits. Laravel still performs wildcard expansion; the prefix consumes its current expanded rules. Unsupported schemas and unsuccessful checks return to the complete native validation body.

Nonfinite selected floats decline before speculative builtin calls, preserving PHP 8.5's observable coercion warning sequence when validation fails.

Required, string, array and integer checks call the verified native builtin methods. Integer-rule membership is read once per attribute. Size comparisons reuse exact integer operands for array counts, string lengths without an integer rule, and integer values with an integer rule. These values remain stable across the supported pure checks. Numeric strings and other supported scalar values retain uncached native size validation, including decimal and scientific-notation handling. No validation data or rule schema is captured during compilation.

## Source proofs

`ValidationSuccessRecipe` permits exact installed method-body digests for the native validation protocol and its elided transitive methods. It also checks complete source digests for `ValidationRuleParser`, `Str` and `Arr`, and records these SDK classes as source dependencies. Missing methods or unknown digests decline the success optimization; the existing literal rule-dispatch transformation remains available where its own protocol matches.

Runtime checks require Str, Arr and ValidationRuleParser to be already loaded, then verify their actual definitions against the compiled SDK metadata. The prefix does not autoload those dependencies to establish eligibility. Cold dependencies and substituted SDK declarations use native validation. Only immutable definition identity is cached; helper availability and the Str cache contents remain live.

The independently inspected public Laravel 12 and 13 variants differ in exclusion storage, numeric-string whitespace handling and caught math exception types. Empty exclusions and the restricted integer comparison domain make those differences equivalent here; other numeric operands continue through the installed native methods. Parser object-rule additions and Str Unicode changes do not change the supported lowercase ASCII rule names. The optional Laravel 13 `isNumeric` method has its own exact proof.

## Plain rule setup

`ValidationSetupRecipe` separately proves the installed `setRules`, native attribute encoder, Collection class and Enumerable trait bodies. For the exact native validator with string or arrays-of-string rule definitions, it replaces the Collection map/conversion pipeline with a direct map of the current rule keys through the native attribute encoder. It then performs the same `initialRules` and `rules` writes and invokes native `addRules`; wildcard expansion and conditional filtering remain live.

All rule values are checked before encoding or state writes. Object/Arrayable rules, subclasses, unknown SDK bodies and relevant Support or Support\Traits namespace helper overrides retain the complete native setup path. The `Arrayable::toArray` and virtual encoder cases are explicitly tested, including their effects. No rule configuration, validator data or service is retained between calls.

Setup also requires already loaded Collection and Arr declarations whose runtime definition identities match the proved SDK. Cold or substituted dependencies use the native Collection pipeline, preserving autoload timing and observable replacement behavior.

## State and callbacks

The prefix writes no validator properties before every check succeeds. It requires the current numeric-rule state to equal the native default, so native fallback does not inherit speculative mutations. On success it creates the normal message bag, clears distinct-value and failed-rule state, and preserves the final original rule in `currentRule`.

The original after-callback loop runs in the `passes()` frame after successful state initialization. Callbacks can inspect validation state, add errors, mutate data or rules, and throw. The final result comes from the message bag after those callbacks. Failure messages, custom rules, extensions, nullable/sometimes/bail behavior and unsupported cases are produced by the native body.

## Differential evidence

`tests/validation-perf.php` compares 540 validation snapshots in separate native and compiled PHP processes, including errors, rules, data, `currentRule`, numeric state, distinct state and failed rules. It exercises failures, repeated passes, changed rules/input, callbacks, stop-on-first-failure, extensions and custom validator subclasses. Namespace-helper cases ensure newly introduced global checks cannot be redirected by application helpers. Unknown SDK revisions explicitly check native fallback rather than requiring activation.

The test passed with an active success protocol against the independent public Laravel 12 installation on PHP 8.4.7 and the workspace Laravel 13 installation. `tests/validation-adversarial.php` adds about 1,300 configurations covering Unicode and malformed bytes, numeric boundaries, rule ordering, missing/nullable input, wildcards, literal dots, after-callback mutations and helper interception. Existing validator and HTTP FormRequest differential tests also passed. These are functional checks, not throughput measurements.
