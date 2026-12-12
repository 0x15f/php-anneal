# Releasing Elide

Elide is experimental. Release tags identify a tested source snapshot; they do not certify an arbitrary Laravel application or promise a universal speedup. Start with [getting started](getting-started.md), consult the [reference](reference.md), and record user-visible changes in the [changelog](../CHANGELOG.md).

## Version policy

Use Semantic Versioning with experimental prereleases. The proposed first tag is **`v0.1.0-alpha.1`**; subsequent alpha/beta/RC versions advance only after their own checks. A `0.x` release may change interfaces or intrinsic contracts; document breaking changes and migrations explicitly. Do not call a prerelease stable, and do not reuse, move, or overwrite a published tag.

The compiler currently reports the candidate version `0.1.0-alpha.1`; this does not itself publish a tag or release. For a release candidate, update `Elide\Compiler\Compiler::VERSION` to the tag version without its leading `v` (for example, `0.1.0-alpha.1`). Confirm the installed CLI reports `Elide 0.1.0-alpha.1` and generated manifests record the same compiler version. Change the artifact `FORMAT` only when its compatibility contract requires it; do not treat the version bump as a format migration.

Composer derives the package version from its VCS tag: keep `composer.json` free of a manually maintained `version` field. Package name `0x15f/elide`, `Elide\` autoloading, `bin/elide`, repository links, install instructions, changelog heading, CLI output, and release notes must agree. Freeze the relevant Unreleased entries into a dated release section, leaving a new Unreleased section for later changes.

## Required gates

All gates apply to the **exact candidate commit**, after the version and documentation changes. A previous green commit does not validate later edits.

1. **Complete checks:** `composer validate --strict`, `composer verify` (the full functional suite, PHPStan, Pint, and PHP lint), and `composer test:distribution` must pass. Keep the full suite even when individual diagnostic steps run first.
2. **Eight supported CI configurations:** Laravel 12 on PHP 8.2, 8.3, 8.4 and 8.5, plus Laravel 13 on PHP 8.3, 8.4, 8.5 and 8.6, must all pass for the candidate SHA. Keep the matrix aligned with upstream active or security support; end-of-life branches and upstream-unsupported pairings are outside the target. Pending, canceled, timed-out, and failed jobs are not passes. Keep the explicit OPcache/JIT differential and HTTP smoke checks. The native PHP 8.5 `NAN` diagnostic must remain covered and compared; do not skip that fixture to make CI green.
3. **Distribution and privacy:** inspect the Composer archive from a clean candidate checkout. It must exclude vendor dependencies, development tests/benchmarks, `.git`, `.github`, caches, generated `.elide*` directories, staging builds, `composer.lock`, `.env` files, credentials, and private application data. Keep public source, `LICENSE`, `THIRD_PARTY_NOTICES.md`, package metadata, and intended documentation. Check public SDK-derived templates against their installed dependency notices; retain applicable notices for distributed generated SDK overlays as well. Do not attach a working-directory archive or generated application artifact. The distribution test must install the archive into a synthetic consumer with `--no-dev --no-scripts --no-plugins` and exercise its installed executable and activation.
4. **Compatibility and rename:** check the installed package name, namespace, CLI name, configuration/output paths, repository URLs, and examples. Verify installation and basic commands from the distributed package, not only from the repository checkout. Historical commits/results can retain their original names; current instructions must use Elide.
5. **Reproducible performance statements:** every numerical claim must identify the measured commit, PHP/Laravel versions, runtime flags, host, workload, process/worker lifecycle, timing boundary, trial count/order, and raw samples. Correctness must be checked for every response. Preserve failed runs; distinguish measured kernel cycles from socket requests and from isolated DI microbenchmarks. Do not convert a kernel pass into a socket or production-app claim.
6. **Review and publication:** review the final changelog and release body against evidence. Record the candidate SHA, all eight CI links/statuses, archive review, and any performance acceptance result. Only then create an immutable tag and publish an explicitly marked prerelease when publication is authorized.

Do not edit source during a confirmation. If the source changes, identify the older measurement as historical and preregister a new confirmation before claiming the new source achieves the threshold. Acceptance must follow the recorded stopping rule and confidence calculation, without selecting favorable trials or repeatedly rerunning until a pass appears. See the [HTTP confirmation plan](experiments/http-confirmation-plan.md) and [report](experiments/http-throughput.md).

## Candidate review record

Copy this record into the candidate's release-preparation notes and fill it with observed results:

```text
Version/tag:
Candidate SHA:
CLI/compiler/manifest version agreement:
Composer validation / full verification / distribution:
PHP 8.2 + Laravel 12:
PHP 8.3 + Laravel 12:
PHP 8.3 + Laravel 13:
PHP 8.4 + Laravel 12:
PHP 8.4 + Laravel 13:
PHP 8.5 + Laravel 12:
PHP 8.5 + Laravel 13:
PHP 8.6 + Laravel 13:
Archive/privacy review:
Performance claim, exact measured SHA, raw results, and scope:
Known failures, limits, and migration notes:
Publication authorization and final review:
```

Use separate output files for each attempted confirmation. Retain failed and interrupted runs with an explanation; do not replace them with a favorable result. For a new candidate, lock the selected mode and measurement plan before running. The recorded first socket result remains failed unless a separate, transparently reported confirmation establishes a new result.

## Tag and prerelease preparation

Create the version commit and allow CI to validate that exact commit. Check that the proposed tag does not already exist locally or remotely. Prepare the release body from [the initial draft](releases/v0.1.0-alpha.1-draft.md), replacing every pending field with evidence. Do not include raw private profiles or application artifacts.

After the gates pass and publication is authorized, create and push the annotated `v0.1.0-alpha.1` tag at the reviewed commit, then publish a GitHub release marked **prerelease** with that exact tag and reviewed notes. If a distribution archive is attached, create it from that tagged checkout and record its checksum. Confirm the resulting source archive and Composer package resolve to the same tag; verify Packagist availability separately before claiming a Packagist installation command works.

If a gate is not green, leave the release unpublished and state the blocker. Do not mark an alpha as a stable/latest release merely to make it visible.

## Executable release checklist

Run these commands from the repository root. The coordinator first sets `src/Compiler/Compiler.php`'s `VERSION` to `0.1.0-alpha.1`, finalizes the changelog and release notes, and commits those changes. `FORMAT` is currently `78`; a version change alone does not change it. Do not run publication commands until the preceding checks pass.

```sh
# Establish the immutable candidate after all release edits are committed.
git status --short
release_tag=v0.1.0-alpha.1
release_sha=$(git rev-parse HEAD)
php bin/elide version
composer validate --strict
composer verify
php tests/distribution.php

# Confirm the workflow for this exact SHA, including all eight matrix jobs.
gh run list --repo 0x15f/elide --workflow tests.yml --commit "$release_sha"
# Substitute the observed run ID, then inspect all job conclusions.
gh run view RUN_ID --repo 0x15f/elide
gh run view RUN_ID --repo 0x15f/elide --json headSha,conclusion,jobs

# Both checks must show that the proposed tag is absent.
git tag --list "$release_tag"
git ls-remote --tags origin "refs/tags/$release_tag" "refs/tags/$release_tag^{}"

# Build the reviewable distribution from committed source, outside the checkout.
release_assets=$(mktemp -d /private/tmp/elide-release.XXXXXX)
git archive --format=zip --output="$release_assets/elide-$release_tag.zip" "$release_sha"
unzip -l "$release_assets/elide-$release_tag.zip"
(cd "$release_assets" && shasum -a 256 "elide-$release_tag.zip" > SHA256SUMS)
```

A clean `git status --short` is required before freezing the SHA. The coordinator audits the candidate ZIP's contents and count-only privacy/secret scan, verifies required files and exclusions, and records its checksum. The distribution test checks Composer's archive and a production-only synthetic consumer; the attached Git archive gets its own inventory/privacy review. Compare the compiler version, CLI output, and a newly generated manifest. Record the run URL as `https://github.com/0x15f/elide/actions/runs/RUN_ID` and confirm `headSha` equals `release_sha`.

After recording every gate and final publication authorization, execute:

```sh
# Prepare final notes outside the checkout; replace draft/pending fields with evidence.
cp docs/releases/v0.1.0-alpha.1-draft.md "$release_assets/release-notes.md"
# Edit and review $release_assets/release-notes.md before continuing.
git tag -a "$release_tag" "$release_sha" -m 'Elide 0.1.0-alpha.1 experimental prerelease'
git push origin "refs/tags/$release_tag"
gh release create "$release_tag" \
  "$release_assets/elide-$release_tag.zip" "$release_assets/SHA256SUMS" \
  --repo 0x15f/elide --verify-tag --prerelease --latest=false \
  --title 'Elide 0.1.0-alpha.1' \
  --notes-file "$release_assets/release-notes.md"
gh release view "$release_tag" --repo 0x15f/elide --json url,isPrerelease,tagName,assets
```

The resulting release URL is `https://github.com/0x15f/elide/releases/tag/v0.1.0-alpha.1`. The external release notes file must contain final evidence, with its draft banner and pending placeholders removed before publication. Keep the ZIP checksum in the separately attached `SHA256SUMS`, avoiding a self-referential checksum inside archived release notes. Exact candidate SHA and CI evidence may be supplied in the final release body prepared outside the checkout after validation; do not amend the candidate merely to record its own SHA.

### Assets and proof

Attach the audited ZIP and `SHA256SUMS`. Both Git archive and GitHub's automatic tag source archives honor `.gitattributes` export exclusions; tests, benchmarks, and `.github` are intentionally absent. Composer's distribution uses its archive exclusions as well. Do not attach `vendor`, application output, or a working-directory ZIP. GitHub automatically supplies its source ZIP/tarball; these are separate downloads from the explicitly named audited asset, so verify checksums against the attached ZIP only.

Keep performance evidence in the repository and link to full-commit URLs in release notes. The development checkout, rather than the distribution ZIP, contains the excluded benchmark harness. Link the historical measured commit and retained initial kernel, final kernel, and failed socket JSON separately; do not label them candidate-specific measurements. A new candidate claim requires its own preregistered run and committed proof.
