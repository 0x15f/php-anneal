# Supported-runtime compatibility assessment

Compatibility work targets combinations supported by PHP and Laravel upstream.
The expansion candidates are **PHP 8.2 with Laravel 12** and **PHP 8.6 with
Laravel 13**. Package requirements and published support claims must follow passing
execution and distribution checks, rather than static analysis alone.

## Target matrix

| Laravel | Upstream PHP range | Security support through |
| --- | --- | --- |
| 12 | PHP 8.2–8.5 | February 24, 2027 |
| 13 | PHP 8.3–8.6 | March 17, 2028 |

These upstream ranges define candidate combinations, not a claim that every Elide
job has passed. Laravel 10 and 11 are outside upstream security support and are not
expansion targets. Earlier compatibility probes do not widen Elide's declared
requirements or justify shipping separate legacy backends.

See the official [Laravel support policy](https://laravel.com/docs/13.x/releases#support-policy)
and [PHP supported versions](https://www.php.net/supported-versions.php).

## Evidence boundaries

PHPStan completed with `phpVersion: 80200` and no errors during the initial audit.
That is static analysis only. Locally installed binaries labelled with older PHP
versions resolved to PHP 8.4.7; their execution cannot count as PHP 8.2 coverage.
Genuine runtime execution must establish both new endpoint combinations.

Existing declared PHP 8.3–8.5 / Laravel 12–13 checks remain regression requirements.
The configured CI matrix, completed executions and package constraints must agree
before broader support is published. Unsupported combinations should fail dependency
resolution or have explicit exclusions, rather than being represented by another
runtime with a matching filename.

## Acceptance gates

1. Run the full suite on genuine PHP 8.2 with installed public Laravel 12 and genuine
   PHP 8.6 with Laravel 13. Record exact runtime and dependency versions. Retain the
   existing supported matrix and explicit incompatible-combination exclusions.
2. Check default guarded mode and supported opt-in contracts separately. Confirm
   that expected generated plans activate and unsupported protocols explicitly
   retain native behavior; passing tests through unintended fallback do not prove
   compilation coverage.
3. Complete HTTP, queue, callbacks, attributes, lifetimes, failures, source ownership,
   stale-build rejection and production-dependency distribution-install checks.
   Exercise changed SDK bodies, missing APIs, helper substitutions and custom
   overrides as adversarial controls.
4. Keep package constraints, lock files, CI configuration and public documentation
   consistent with the passing matrix. Do not claim support from syntax checks,
   static analysis or a partial command subset alone.
5. Establish performance separately on each exact accepted source/runtime pair.
   Existing [alpha HTTP results](http-throughput.md) concern PHP 8.4.7 / Laravel 13.46;
   they provide no PHP 8.2 or PHP 8.6 speedup evidence. Preserve fixed pair counts,
   response parity and the distinction between the custom persistent worker and
   production server integrations.

This assessment describes the verification gates. It does not itself change
installation requirements or promise faster execution on a new runtime.
