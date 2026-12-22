# CI/CD Pipeline

This document explains how code becomes a running environment for the EPA
WebCMS. It is an overview and index; the **authoritative configuration** is
[`.gitlab-ci.yml`](../.gitlab-ci.yml) and the includes under
[`.gitlab/`](../.gitlab). Where this document and the pipeline configuration
disagree, the configuration wins — update this document to match.

For the branching and promotion rules that drive the pipeline, see
[docs/GIT_WORKFLOW.md](GIT_WORKFLOW.md). For the day-to-day deploy commands, see
[CONTRIBUTING.md](../CONTRIBUTING.md#deployment-guide).

## Table of Contents

- [Architecture](#architecture)
- [Branch-to-Environment Mapping](#branch-to-environment-mapping)
- [Pipeline Stages](#pipeline-stages)
- [How a Pipeline Is Triggered](#how-a-pipeline-is-triggered)
- [Build Once, Deploy Many](#build-once-deploy-many)
- [Skip-Build & Build Detection](#skip-build--build-detection)
- [Security Scanning](#security-scanning)
- [Advanced Pipeline Variables](#advanced-pipeline-variables)
- [Notifications](#notifications)
- [Automated Back-Merge](#automated-back-merge)
- [Performance Optimizations](#performance-optimizations)
- [Troubleshooting](#troubleshooting)
- [Reference Map](#reference-map)

## Architecture

GitHub `USEPA/webcms` owns Drupal source and release tags. Its GitLab mirror
`drupalcloud/drupalclouddeployment` builds and deploys dev/stage. Independent
GitLab project `production/drupalcloudproduction/drupalcloudproduction` owns
production deployment configuration and runs on protected `master`.

Staging approves a candidate containing the three build digests. A protected
GitHub SemVer tag at that exact commit publishes a release manifest through
the mirror. Production accepts RELEASE_VERSION, copies that bundle with Skopeo
without rebuilding, verifies digests, and passes them to Terraform.

Mirror synchronization and pipeline triggering depend on project settings. Sync
tags and explicitly run the mirrored tag pipeline if necessary; do not assume a
GitHub tag automatically starts production. See
[Deployment Architecture](DEPLOYMENT_ARCHITECTURE.md) and [Versioning](../VERSIONING.md).

## Branch-to-Environment Mapping

| Branch | Environment | Trigger | Security scans | Typical duration |
|--------|-------------|---------|----------------|------------------|
| development | Dev | Explicit pipeline or deployment helper | Selected analyzers/template rules; offline release tests run | Measure in your runners |
| staging | Stage | Sync mirror/start pipeline, then manual applies/updates | Configured analyzers; release mode blocks on named scanner execution | Measure in your runners |
| GitHub stable SemVer tag | Release publication | Approved mirrored tag pipeline | Uses approved staging candidate | No application build |
| Production repo `master` | Production | RELEASE_VERSION, manual applies | Consumes reviewed release manifest | Depends on Terraform/ECS |

The `development` branch trades security scanning for speed; the `staging` branch
runs configured security jobs; release eligibility additionally requires the
blocking release-mode execution gates and human review. See
[Security Scanning](#security-scanning).

## Pipeline Stages

The pipeline defines the following stages (from
[`.gitlab-ci.yml`](../.gitlab-ci.yml)). Which stages actually run depends on the
branch and on pipeline variables.

| Stage | Purpose | Runs on |
|-------|---------|---------|
| `Build` | Build Drupal/nginx/Drush; record staging digests | development/staging only, never release tags |
| `Test` | Offline release tests plus configured security analyzers | Release tests on all admitted pipelines; security analyzers follow template/branch rules |
| `Scan` | Prisma Cloud image vulnerability scanning | `staging` only |
| `Infrastructure:Preprod:Init/Plan/Apply` | Provision/adjust shared preproduction infrastructure; current apply is automatic | `staging` |
| `Deploy:Dev:Init/Plan/Apply` | Terraform deploy to the dev ECS services | `development`; or `staging` when `DEPLOY_TO_DEV=true` (manual) |
| `Deploy:Stage:Init/Plan/Apply` | Terraform deploy to the stage ECS services (English + Spanish, parallel) | `staging` |
| `Update` | Drush database updates and config import via ECS tasks (parallel by site/language) | After a successful deploy |
| `Artifacts` | Create deployment artifacts | After deploy |
| `Release` | Manually approve/publish candidate and SemVer manifests | Protected staging or stable tags; RELEASES_ENABLED=true |

The deploy stages follow the standard Terraform lifecycle — **Init → Validate →
Plan → Apply** — so every infrastructure change is planned before it is applied.
The `Update` stage runs `drush deploy` semantics (database updates, config
import, cache rebuild) against the freshly deployed containers; see
[`ci/README.md`](../ci/README.md) for the ECS Drush automation that drives it.

## How a Pipeline Is Triggered

Pipelines are created only for the sources allowed by the `workflow:` rules in
[`.gitlab-ci.yml`](../.gitlab-ci.yml): `push` (includes mirror updates), `web`
(manual UI run), `api`, `trigger`, `schedule`, and tag creation. Everything else
is rejected.

The typical paths:

- **Dev:** `./scripts/push-dev.sh` from your machine. It pushes to GitHub, helps sync the
  mirror, and triggers the `development` pipeline. It also auto-detects whether a
  full build is needed (see below).
- **Stage:** promote through a reviewed PR, sync the mirror and run its staging
  pipeline if necessary. Approve both language applies/updates; mirror auto-trigger
  behavior is an external project setting, not guaranteed by workflow rules.
- **Release:** tag the approved candidate in GitHub, sync the mirror and approve
  release:publish in its tag pipeline.
- **Production:** run the separate production repository pipeline on protected
  master with RELEASE_VERSION, then review/approve both language deployments.

## Build Once, Deploy Many

The staging pipeline records Kaniko digest artifacts for Drupal, nginx and Drush.
After both language deployments/updates, security review and QA, release:candidate
stores the exact approved bundle keyed by source SHA. release:publish binds a
protected GitHub SemVer tag to that same candidate; tag pipelines do not rebuild.

Production's Skopeo copy uses --all --preserve-digests, rejects conflicting or
mutable destination tags, and verifies all images before emitting deployment
inputs. Terraform references repository@sha256 digests. The separate database
initialization tooling image remains outside the application release bundle.

The release feature is disabled until the package registry, tag protection,
job-token permissions and ECR immutability prerequisites are configured. Existing
Prisma is advisory outside release mode. In release mode named scanner jobs must
succeed, but their exit codes alone do not establish a vulnerability policy.
Human approval must review findings, Secret Detection results and QA.

## Skip-Build & Build Detection

The dev helper checks application build-context changes conservatively. Every
change under services/drupal/ requires a rebuild, including PHP, custom modules,
Twig, config and Drush commands: the Dockerfile COPYs them into the images.

SKIP_BUILD=true only reuses development-latest. It does not inject new source
files into a container. Use ./scripts/push-dev.sh --force-build when uncertain;
reserve --skip-build for intentional reuse of existing contents. Release candidate
builds never use floating dev tags. See [Contributing](../CONTRIBUTING.md#automatic-build-detection--skip-build-deployments).

## Security Scanning

The root YAML includes GitLab SAST, dependency and Secret Detection templates.
Local rules scope Semgrep/Gemnasium and Prisma to staging; Secret Detection keeps
its included template rules. Do not claim all analyzers are staging-only or that
vendor files are scanned without inspecting the server's merged configuration.

With RELEASES_ENABLED=true, candidate capture explicitly waits for Semgrep,
Gemnasium, three Prisma jobs and both language applies/updates; those jobs are
blocking in release mode. Outside that mode Prisma remains advisory. Scanner
completion does not imply zero findings or enforce an undocumented threshold.

Template job names/behavior vary by installed GitLab version. Some expose
configuration-only parents such as sast/dependency_scanning; secret_detection is
an executable job in the template described by the troubleshooting guide. Always
use server-side merged CI lint to verify the actual template and job scripts.
See [Security Troubleshooting](../.gitlab/SECURITY_SCANNING_TROUBLESHOOTING.md).

## Advanced Pipeline Variables

Set these as CI/CD variables when triggering a pipeline from the GitLab UI
(Pipelines → Run pipeline).

| Variable | Default | Effect |
|----------|---------|--------|
| `RELEASES_ENABLED` | `false` | Enable protected candidate/tag manifest publication after setup. |
| `SKIP_BUILD` | `false` | Skip dev image builds and reuse development-latest; does not deploy new application source. |
| `DEPLOY_TO_DEV` | `false` | On the `staging` branch, also build for and deploy to dev (the dev deploy job stays **manual**). Ignored on `development`. |
| `WEBCMS_SITE_FILTER` | unset | On the `staging` branch, restrict deployment to a single site: `stage` (stage English + Spanish) or `dev` (dev only, with `DEPLOY_TO_DEV=true`). Ignored on `development`. |

`DEPLOY_TO_DEV` and `WEBCMS_SITE_FILTER` are documented with worked examples in
[README.md → Advanced Pipeline Variables](../README.md#advanced-pipeline-variables)
and [CONTRIBUTING.md → Advanced Pipeline Variables](../CONTRIBUTING.md#advanced-pipeline-variables).

## Notifications

The pipeline posts Microsoft Teams notifications for major events (pipeline
started, build success/failure, manual approval required, deployment lifecycle,
security scan issues, pipeline completed). Notifications are driven by the
`TEAMS_WEBHOOK_URL` CI/CD variable and the jobs in
[`.gitlab/teams-notifications.yml`](../.gitlab/teams-notifications.yml). Setup and
troubleshooting: [`.gitlab/TEAMS_NOTIFICATIONS.md`](../.gitlab/TEAMS_NOTIFICATIONS.md).

## Automated Back-Merge

After any push to `main`, the `open-backmerge-pr` job opens a GitHub PR from
`main` → `development` as a branch-maintenance aid. This is not triggered by production deployment and
does not prove that main represents the running release.
It is idempotent (skips if an open back-merge PR already exists). See
[docs/GIT_WORKFLOW.md → Automated Back-Merge](GIT_WORKFLOW.md#automated-back-merge)
for the job definition and required `GITHUB_TOKEN` setup.

## Performance Optimizations

The current dev build passes --cache=false. The staging build passes --cache and
a dedicated cache repository through KANIKO_CACHE_ARGS. Neither active command
sets --cache-ttl=168h nor --cache-copy-layers=true. Dev init then validate execute
sequentially within the same job; they are not parallel Terraform operations.
Dev plan omits the plan-json report. Measure real durations/cache behavior in job
logs; there are no measured speedup guarantees in this change. See
[Pipeline Optimizations](../.gitlab/PIPELINE_OPTIMIZATIONS.md).

## Troubleshooting

| Symptom | Where to look |
|---------|---------------|
| Pipeline did not start after a push | Mirror not synced yet — sync manually, then re-trigger. See [`.gitlab/DEPLOYMENT_WORKFLOW.md`](../.gitlab/DEPLOYMENT_WORKFLOW.md). |
| `push-dev.sh` runs but no pipeline appears | GitLab token expired/invalid, or mirror not synced. See [CONTRIBUTING.md → Troubleshooting](../CONTRIBUTING.md#gitlab-pipeline-fails-to-trigger). |
| Pipeline rejected before any job runs | GitLab CI config merge issue (often a security-template override). See [`.gitlab/SECURITY_SCANNING_TROUBLESHOOTING.md`](../.gitlab/SECURITY_SCANNING_TROUBLESHOOTING.md). |
| Skip-build deploy fails with "image not found" | No `:development-latest` image yet — run a full build first (`./scripts/push-dev.sh --force-build`). |
| Changes deployed but not visible | Browser or Drupal cache, or wrong image deployed. See [CONTRIBUTING.md → Troubleshooting](../CONTRIBUTING.md#changes-not-visible-after-deployment). |
| Deployment failed mid-pipeline | Open the failed job's logs; common causes: AWS credentials expired, Terraform state locked, Docker build error. |

## Reference Map

| Topic | Authoritative source |
|-------|----------------------|
| Full pipeline definition | [`.gitlab-ci.yml`](../.gitlab-ci.yml) |
| Active Docker build jobs | .gitlab-ci.yml build:drupal:dev / build:drupal:stage; .gitlab/docker.yml is an unused child template |
| Active Terraform jobs | .gitlab-ci.yml; .gitlab/terraform.yml is an unused child template |
| Teams notifications | [`.gitlab/teams-notifications.yml`](../.gitlab/teams-notifications.yml), [`.gitlab/TEAMS_NOTIFICATIONS.md`](../.gitlab/TEAMS_NOTIFICATIONS.md) |
| Manual deploy flow | [`.gitlab/DEPLOYMENT_WORKFLOW.md`](../.gitlab/DEPLOYMENT_WORKFLOW.md) |
| Pipeline optimizations | [`.gitlab/PIPELINE_OPTIMIZATIONS.md`](../.gitlab/PIPELINE_OPTIMIZATIONS.md) |
| Security scanning gotchas | [`.gitlab/SECURITY_SCANNING_TROUBLESHOOTING.md`](../.gitlab/SECURITY_SCANNING_TROUBLESHOOTING.md) |
| ECS Drush update automation | [`ci/README.md`](../ci/README.md) |
| Branching & releases | [docs/GIT_WORKFLOW.md](GIT_WORKFLOW.md) |
| Infrastructure (Terraform) | [terraform/infrastructure/README.md](../terraform/infrastructure/README.md), [terraform/webcms/README.md](../terraform/webcms/README.md) |
