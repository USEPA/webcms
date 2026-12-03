# Deployment Architecture

## Vision

Select an application release by SemVer and deploy the exact staging-approved
container bundle without rebuilding or changing its base images. Preserve
source, build and production deployment identities separately. Automate copying
and validation while retaining explicit release and production approvals.

## Evidence and limits

This guide describes the checked-in CI/Terraform/scripts, not a verified inventory
of live GitLab settings or AWS resources. SSH access to the production remote was
not available during review, so the local production checkout must be compared
with the authoritative GitLab branch before rollout. Confirm the server CI config
path/overrides, template versions, mirror behavior, permissions and actual task
images with the operators. Local tests do not constitute deployment acceptance.

Candidate capture verifies build artifacts against current ECR tags. It does not
query ECS running tasks, independently prove which image QA exercised, or create
a signed QA attestation. Keep staging stable during validation and verify running
image digests for both languages before approval. Production environment health,
vulnerability policy and database compatibility remain operator responsibilities.

## Repository boundaries

- GitHub `USEPA/webcms`: Drupal source, reviews, protected application tags.
- GitLab `drupalcloud/drupalclouddeployment`: GitHub mirror, application builds,
  staging deployments, security jobs, candidate and release manifest packages.
- GitLab `production/drupalcloudproduction/drupalcloudproduction`: independent
  production configuration repository, currently deploying from `master`.
  It is not a mirror and its commit SHA is not the application source SHA.

No application `main` merge is required for the implemented handoff. Existing
main/back-merge governance can be reconciled separately; a main push does not
prove that production was deployed. This is a pipeline-driven promotion design,
not a claim that a GitOps reconciliation controller is installed.

## Artifact flow

1. The staging pipeline builds Drupal, nginx and Drush once. Each Kaniko job
   writes its image digest as a pipeline artifact under `image-digests/stage/`.
2. English and Spanish deployments/updates finish. After security review and QA,
   a release approver runs `release:candidate`, which verifies those build
   digests against `staging-<full-SHA>` tags. It stores an approved candidate
   manifest keyed by the source SHA.
3. The release manager creates a protected SemVer tag in GitHub at that exact
   candidate SHA. The mirror receives it. Its tag pipeline does not build.
4. Approved `release:publish` binds that version to the candidate, publishing a
   release manifest in the deployment project's generic package registry.
5. Production receives `RELEASE_VERSION`, downloads from the configured trusted
   project using its job token, validates the complete image allowlist and
   provenance, and preflights all source/destination images.
6. Skopeo copies registry-to-registry using `--all --preserve-digests` and verifies
   the destination digest for each image. There is no Dockerfile/command execution
   and no container daemon requirement. Cross-account ECR pull/push is required.
7. Only a complete verified bundle emits Terraform digest inputs and deployment
   metadata. Existing manual English/Spanish apply gates remain. Drush checks
   the expected digest against the service-selected task revision before migrations.
   Updates and applies share a per-language lock, and RunTask pins the verified ARN.

## Manifest protocol (schema 1)

Both projects maintain independently owned implementations of this small JSON
contract. Keep producer/consumer tests synchronized when changing the schema.

- `schema_version`: integer 1.
- `source_project_id`: numeric staging GitLab project ID represented as a string.
- `source_sha`: full 40-character application commit SHA from GitHub.
- `staging_pipeline_id`: pipeline that built and approved the candidate.
- `images`: exactly `drupal`, `nginx`, `drush`, each with repository and SHA256 digest.
- `version`: stable `vMAJOR.MINOR.PATCH`, added by release publication.

Dockerfile GIT_COMMIT/GIT_TAG values are baked at staging build time. Promotion
does not rewrite image metadata, so a release's SemVer is recorded in the manifest
and deployment evidence rather than assumed to appear in a baked GIT_TAG value.

Candidate package: `webcms-candidate/<source_sha>/manifest.json`.
Release package: `webcms-release/<version>/manifest.json`.
Production also records `production_config_sha`, destination registry and selected
version in `promoted-release.json`. It generates the digest map consumed by
Terraform and metadata consumed by Drush. The update bootstrap reads the artifact
files directly rather than trusting caller-overridden dotenv values. None of these
release metadata artifacts contains secrets; Terraform plans may contain secrets
and must have restricted artifact access/retention.

## Required setup before activation

1. Protect staging and release tags in GitHub, including preventing deletion or
   retargeting. Restrict release creation to authorized staff. Mirror those refs
   and protect `staging` and `v*` in GitLab; validate the mirror's actual sync and
   pipeline behavior. Enable protected runners/variables and protected production
   environments with authorized approvers. Protect production `master`.
2. Enable the deployment project's generic package registry. Disable duplicate
   generic-package versions/files with no matching exceptions; restrict package
   upload/delete permissions and retention so published release mappings cannot
   be silently replaced or expired. Publication checks for conflicts and serializes
   jobs, but these server-side controls are part of the immutability boundary.
3. If packages use object storage, configure GitLab proxied downloads. HTTP
   redirects are deliberately rejected to avoid forwarding CI_JOB_TOKEN elsewhere.
   Configure corporate CA trust if required; do not disable TLS verification.
4. Allow the production project in the deployment project's CI job-token inbound
   allowlist, with package read access. The triggering user/job must also have
   permission to read packages. No broad GitHub PAT or mirrored writeback is needed.
5. In production configure protected trusted variables `RELEASE_PROJECT_ID`
   (numeric deployment project ID), `SOURCE_ECR_REGISTRY` (existing source ECR
   registry) and `WEBCMS_REPO_URL` (production ECR registry). Retain existing
   AWS_REGION/backend_tf/TERRAFORM_TFVARS and least-privilege AWS runner identity.
   Restrict who may override pipeline variables; trusted project/registry values
   must not be supplied by untrusted callers. Do not manually override promotion output variables. The Drush bootstrap
   derives its expected digest and version from the downloaded artifact files.
6. Grant source ECR DescribeImages/BatchGetImage/GetDownloadUrlForLayer and
   destination DescribeRepositories/DescribeImages/BatchCheckLayerAvailability/
   InitiateLayerUpload/UploadLayerPart/CompleteLayerUpload/PutImage, plus
   GetAuthorizationToken. Production update identity also needs ECS DescribeServices
   and DescribeTaskDefinition in addition to existing RunTask/SSM/PassRole access.
   Configure source cross-account repository access. Use
   workload/runner identity, not credential literals or debug tracing.
7. Review/apply the production infrastructure plan setting the three application
   repositories to IMMUTABLE before promotion. Cache/database tooling repositories
   remain unchanged. Inventory consumers of the old floating live tag: the new
   path will not update live/latest aliases. Never revert immutable repositories
   while publishing releases through this path.
8. Retain candidate/release packages and required ECR source/destination images.
   Store long-term release evidence according to retention policy rather than
   relying only on expiring job artifacts. Runner access to Alpine packages and
   approved python3/aws-cli/skopeo tooling is required; an internally maintained
   digest-pinned tool image can replace package installation under platform policy.

## Rollout

Deploy/review the consumer and immutability configuration in the production
repository first; do not enable it by merely merging the application branch.
The current production pipeline allows only protected default-branch runs, so
validate changes with GitLab CI lint and offline tests before merge. Test real
multi-image copying against non-production ECR repositories with scoped test
credentials before the first live release. Then enable RELEASES_ENABLED in the
staging project, build/deploy a new staging commit with digest artifacts, approve
a candidate, publish a GitHub tag and perform the first approved versioned deploy.

Legacy full-SHA selection requires ALLOW_LEGACY_SHA=true and cannot be combined
with RELEASE_VERSION. It still copies by digest but lacks candidate approval
provenance. Disable it after migration. Production infrastructure/database tooling
jobs remain otherwise unchanged; they are not part of the application release.

## Failure, retries and rollback

Missing inputs, incomplete bundles, untrusted repositories, absent source images,
mutable destination repositories or conflicting release tags fail closed. Network
and permission errors are never treated as missing images. TLS is always verified.
Temporary registry credentials are passed on stdin and removed with their auth file.

Registry writes are not atomic across three images: a failed copy can leave a
partial release. No deployment artifacts are emitted until all images verify.
Retrying the same release reuses matching destination tags and completes missing
copies. Never reuse a version for different artifacts. A digest mismatch blocks
promotion rather than falling back to a SHA or rebuilding.

For application rollback, select a previous approved release and review its
Terraform plans and database/config compatibility. Production health verification
is still required; CDN caching or rolling ECS updates do not guarantee zero
customer-facing downtime. Release publication is not a deployment record.

## Release-mode execution gates

With RELEASES_ENABLED=true, Semgrep, Gemnasium and the three Prisma jobs must
complete successfully, as must both language applies and Drush updates, before
candidate approval can run. This prevents DAG scheduling and optional manual-job
semantics from bypassing those execution gates. Secret Detection is also included,
but its exact job rules and outcomes depend on the installed template; review it
in the merged pipeline and include its findings in sign-off. Scanner success is
not a claim that a particular vulnerability threshold was enforced.

Publication remains disabled by default. Non-release staging pipelines retain
optional manual apply behavior and advisory Prisma failures. The preproduction
infrastructure apply is automatic in the existing application pipeline; do not
mistake its comments or the separate production manual apply for a preproduction
infrastructure approval control.

## Deferred automation

Automatic version bump selection, GitHub release-note publication, multi-project
pipeline triggering, signed attestations/SBOM policy, enforced vulnerability
thresholds and reconciliation-based GitOps are separate follow-up capabilities.
Manual candidate approval must still review findings and QA. Automatic scanner
threshold enforcement beyond exit codes is not claimed. The existing Drush CI
images are Node 18 (staging) and Node 14 (production), both EOL; runtime upgrades
and real dependency-install smoke tests remain required platform follow-up work.

See [Versioning](../VERSIONING.md), [Git Workflow](GIT_WORKFLOW.md) and
[CI/CD Pipeline](cicd-pipeline.md) for operator and contributor guidance.

## Rollback execution caveat

The production pipeline automatically starts its normal Drush deploy sequence
after each successful language apply. There is no implemented skip-migrations
switch. If the previous release cannot safely run that sequence against the
current database/configuration, do not approve its apply as a blind rollback:
use an explicitly approved restore/maintenance procedure or a forward fix.

## Additional pre-existing controls to verify

The Prisma authentication/download commands in the application pipeline currently
use curl -k. The new package/promotion clients verify TLS, but that does not make
all legacy pipeline traffic certificate-verified. Configure trusted internal CAs
and remediate those scanner commands before claiming end-to-end verified TLS.
Confirm image OS/architecture compatibility with the target Fargate services;
copying every manifest does not by itself establish runtime compatibility.
