---
paths:
  - '{.github/workflows/ci.yml,scripts/git*.ps1,scripts/ci-*.php,scripts/release-policy.php,scripts/pdeploy_cloudways.sh,tests/Unit/*Release*Test.php}'
  - '{.github/workflows/ci.yml,scripts/git*.ps1,scripts/ci-*.php,scripts/release-policy.php,tests/Unit/*Release*Test.php}'
---

# Workflows Unit

## Keep extensive CI as asynchronous evidence
Main artifacts remain source-bound. Background CI preserves full PHP batches, merged coverage, Linux/infrastructure and native Windows checks; failures must retain failing conclusions. Documentation and frontend lanes may reuse a fully proven exact ancestor under identical policy blobs and conservative immutable Git-object classification. These CI rules classify background validation; they do not gate publication. Optional local -Full still uses owned disposable databases and stops on failure.

## Policy v3 reuses unchanged backend evidence for frontend releases
Supersedes the policy-v2 all-code-full rule: main frontend-only changes may reuse a FULL-proven exact ancestor under identical policy blobs. Frontend tests and a fresh source-bound build remain required; backend, Windows, dependencies, tests, tooling, unknown paths and policy changes stay on the full lane. The first policy-v3 release needs a full baseline. Deployment verifies pinned release identity and the bounded isolated runtime smoke.

## Publish after fast preflight with nonblocking background CI
Saving and feature publication do not wait for full local suites or remote CI. Live deployment reads the exact release's CI status once and stops on a reported failure. A pending CI run continues independently. Preserve builds, immutable source/artifact integrity, target/DB isolation, reservation/CAS and explicit RELEASE confirmations. Before live deployment, validate the exact Composer metadata with the pinned release Composer, run the bounded Composer and high-severity npm audits against the exact release locks, and run the exact-release bootstrap+/up smoke with isolated SQLite memory and no external services. Release preparation, CI and Cloudways releases use the same pinned Composer. Pushes to feature/** run background CI on their exact commits with real failure conclusions. Optional main -Full remains explicit.

## Rescan the recent credential history
Check the full changed commit range on pushes and pull requests, then recheck the most recent 250 commits during scheduled CI. Only emit credential categories and commit IDs. Do not copy credential values, patches or the underlying process errors into CI logs.

## Pin remote GitHub Actions to commits
Use a full 40-character commit SHA for each remote workflow action or reusable workflow. Confirm it belongs to the upstream repository and matches the reviewed release. Keep the release tag as a comment for review when updating the pin.
