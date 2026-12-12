# Supported-runtime compatibility

Elide targets PHP releases and Laravel majors that still receive upstream active
or security maintenance. End-of-life branches are outside the support policy;
retaining older experimental backends is not a goal.

## Supported combinations

| Laravel | Supported PHP versions | Laravel security support through |
| --- | --- | --- |
| 12 | 8.2, 8.3, 8.4, 8.5 | February 24, 2027 |
| 13 | 8.3, 8.4, 8.5, 8.6 | March 17, 2028 |

These are eight combinations, rather than a full cross-product. Laravel 13 with
PHP 8.2 and Laravel 12 with PHP 8.6 are outside Laravel's supported ranges. Laravel
10 and 11 are end-of-life and are not targets. Review the matrix and package
constraints as upstream maintenance windows change.

The package requires `php:^8.2` and `nikic/php-parser:^5.9`. The parser minimum
includes PHP 8.6 partial-application syntax. Generated code must still be built
and deployed with the same PHP version; recognition of syntax is not permission
to execute it on an older engine.

See the official [Laravel support policy](https://laravel.com/docs/13.x/releases#support-policy)
and [PHP supported versions](https://www.php.net/supported-versions.php).

## Recorded execution evidence

All eight jobs passed for checkpoint
[`be9dde3582146b9b9f15a331e3a6c332d6fddbff`](https://github.com/0x15f/elide/tree/be9dde3582146b9b9f15a331e3a6c332d6fddbff):
[full CI run](https://github.com/0x15f/elide/actions/runs/48950069551).
Each job completed full functional verification, PHPStan, Pint, PHP lint,
production-dependency distribution installation, and the explicit OPcache/JIT
differentials and HTTP/graph smoke checks.

The newly added endpoints used genuine **PHP 8.2.36 / Laravel 12.77.0** and
**PHP 8.6.0 / Laravel 13.46.0**. The PHP 8.2 job also ran static analysis with
`phpVersion: 80200`. This replaces the initial static-only assessment: local
version-labelled binaries that resolved to PHP 8.4.7 were not counted as PHP 8.2
execution evidence.

At that checkpoint the PHP 8.2 job temporarily adjusted its package requirement
before installation. The package now declares `php:^8.2` directly; the workflow
uses the unchanged manifest for every supported combination, with no provisional
labels or requirement rewrite. The updated candidate must pass its own full run;
a prior green checkpoint does not validate later source changes.

Subsequent FORMAT 81 checkpoint
[`d936ad04c4e7ace596630cd8e139c8b498ea43b9`](https://github.com/0x15f/elide/tree/d936ad04c4e7ace596630cd8e139c8b498ea43b9)
also passed [all eight complete jobs](https://github.com/0x15f/elide/actions/runs/48955975466),
using the declared `php:^8.2` manifest without a temporary rewrite. That is the
exact compiler candidate used by the first locked 60% performance confirmation.

## Verification boundaries

- Check default guarded behavior and opt-in contracts separately. Assert that
  expected generated plans activate; an unintended native fallback is not proof
  of compilation coverage.
- Exercise HTTP, queue, callbacks, attributes, lifetimes, failures, source
  ownership, stale-build rejection and production-only installation. Changed SDK
  bodies, helper substitutions, missing APIs and custom overrides remain
  adversarial controls.
- Keep constraints, CI and public documentation aligned with upstream-supported
  pairings. A release requires every job to pass for its exact candidate SHA;
  syntax checks and partial subsets are insufficient.
- Supported runtimes do not imply every framework path can be compiled. Installed
  SDK protocols and current runtime state determine eligibility; unsupported
  behavior keeps documented native fallbacks.

Performance is separate from compatibility. Existing
[alpha HTTP results](http-throughput.md) concern PHP 8.4.7 / Laravel 13.46 and do
not establish PHP 8.2 or PHP 8.6 speedups. New claims require their own fixed-plan
measurements, response parity and explicit worker/timing boundaries.
