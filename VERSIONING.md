# WebCMS Versioning

## Scope and status

GitHub `USEPA/webcms` owns Drupal source and application release tags. GitLab
`drupalcloud/drupalclouddeployment` mirrors GitHub and builds/deploys staging.
The independent GitLab repository `production/drupalcloudproduction/drupalcloudproduction`
owns production infrastructure and deployments. Application `main` is not the
production release trigger. See [Deployment Architecture](docs/DEPLOYMENT_ARCHITECTURE.md).

The repository implements approved candidate manifests, mirrored SemVer-tag
publication, and a production manifest consumer. Publication is disabled by
`RELEASES_ENABLED=false` until prerequisites are configured. This is not a claim
that the live projects have been migrated or that a release has been deployed.

## Version contract

Use stable tags `vMAJOR.MINOR.PATCH`, for example `v1.2.3`. Leading zeroes,
prerelease identifiers and build metadata are not supported by this first release
protocol. Select an initial version with the release manager; none is created by
this change. Preserve historical date-based tags.

- MAJOR: incompatible changes to supported application interfaces/requirements.
- MINOR: backward-compatible functionality.
- PATCH: backward-compatible fixes, including security fixes.

Define compatibility in terms of supported APIs, configuration and operating
requirements. A database migration is not automatically a breaking release,
but always requires a database/configuration rollback assessment.

Conventional Commit messages (`feat:`, `fix:`, `BREAKING CHANGE:` or `!`) help
release review. Version selection is currently an explicit release-manager
choice, not an automated commit parser. The earlier main-driven semantic-release
configuration and root npm manifest were removed because they describe a
workflow this deployment architecture does not use. There is no FORCE_VERSION
implementation and no reason to run semantic-release locally to publish.

## Release procedure

1. Merge reviewed application work into `development`, then promote to `staging`
   using the existing PR process. Build and deploy the exact staging commit.
2. Complete English/Spanish apply and Drush updates, security review and QA.
   Approve `release:candidate` in that staging pipeline. It records Kaniko's
   three build digests, verifies the staging SHA tags still match, and publishes
   `webcms-candidate/<full-source-SHA>/manifest.json` in the deployment project's
   generic package registry. Release-mode scanner execution and both language
   applies/updates are blocking; the approver must still review findings, Secret
   Detection results and QA rather than equating green jobs with security sign-off.
   Candidate capture checks ECR tags/build artifacts, not running ECS tasks: verify
   the actual task digests and keep staging stable during QA.
3. Create an annotated protected tag such as `v1.2.3` in GitHub on that exact
   candidate commit. Do not tag a later merge or guess the SHA from a moving branch.
4. Sync the GitLab mirror, including tags. If mirror updates do not create a
   pipeline in your installation, explicitly run a pipeline on the mirrored tag.
5. Approve `release:publish`. It requires the candidate for the exact tag SHA and
   publishes `webcms-release/v1.2.3/manifest.json`. No images are rebuilt.
6. In the separate production project, run the protected `master` pipeline with
   `RELEASE_VERSION=v1.2.3`; leave `CONTAINER_SHA` empty. Production validates the
   trusted manifest, copies all three images by digest, and verifies the copies.
7. Review both Terraform plans and approve the English/Spanish applies. Each
   Drush update follows its language's apply and checks its expected image digest.
8. Verify ECS health, task image digests, Drush logs and application behavior.
   Record the successful production pipeline in the release/change record.

A Git tag or published manifest means an approved release exists, not that it
has successfully deployed. Production pipeline results and ECS task definitions
are the record of what is actually running. Keep CHANGELOG.md and GitHub release
notes updated through normal reviewed changes; they are not generated here.

## Immutable artifacts

The GitHub tag and production ECR tag both retain the `v` prefix. SemVer is the
operator-facing selector; the manifest maps it to source SHA, staging pipeline
ID and the `drupal`, `nginx`, `drush` repository/digest pairs. Terraform uses
`repository@sha256:...`, not a floating tag. Promotion neither rebuilds the
application nor modifies its base image. New source/dependency/base-image changes
require a new build and a new approved version.

Do not reassign or delete a published release. Retry the same mapping, or issue
a new version. If an existing destination tag differs, promotion fails rather
than replacing it. `latest`, `live`, major and minor aliases are not updated.

## Rollback and migration

Select a previous `RELEASE_VERSION` and run the same reviewed production pipeline.
Do not blindly run old migrations: establish database/configuration compatibility
and a backup/restore plan before approving a rollback.

For the transition only, production accepts `ALLOW_LEGACY_SHA=true` with a full
40-character `CONTAINER_SHA` instead of RELEASE_VERSION. This path resolves
SHA tags to digests but does not provide approved SemVer provenance. Remove the
opt-in after the release workflow is established. No floating live tag is pushed,
including in compatibility mode; inventory external consumers before cutover.

Legacy Kaniko-copied production tags may have a different manifest digest from
the original staging image. The compatibility path intentionally rejects such a
conflict; it does not overwrite the tag or disable immutability. Prefer a newly
approved SemVer release for cutover. Source images must remain available even
when retrying an existing production version, because promotion preflights them.

## Validation

From this repository root, run
`python3 -m unittest discover -s ci -p "test_release*.py" -v`.
Production has its own offline tests:
`python3 -m unittest discover -s ci -p "test_promote*.py" -v`, then
`node --test ci/test-release-digest.js` using Node 22 or later.
The YAML contract tests require PyYAML (installed as py3-yaml in CI); helper
tests also require Bash, or Git for Windows' bundled Bash. CI installs Bash.
These mock network/registry operations; a non-production ECR transfer and GitLab
CI lint are still required before enabling the live workflow.

## Rollback execution caveat

The production pipeline automatically starts its normal Drush deploy sequence
after each successful language apply. There is no implemented skip-migrations
switch. If the previous release cannot safely run that sequence against the
current database/configuration, do not approve its apply as a blind rollback:
use an explicitly approved restore/maintenance procedure or a forward fix.
