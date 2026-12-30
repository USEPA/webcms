# Pipeline Performance and Safety Limits

This document describes the current root pipeline, not historic templates or
measured production timings. See ../docs/cicd-pipeline.md and ../VERSIONING.md.

## What the Code Actually Does

- Development builds three application targets for dev only. Staging builds
  three stage targets, plus dev targets only when DEPLOY_TO_DEV=true; unused dev
  matrix jobs exit without building.
- Dev Kaniko builds explicitly use --cache=false. Staging uses --cache with a
  configured ECR cache repository. The active commands do not specify a seven-day
  cache TTL or --cache-copy-layers=true.
- Init and validate execute in sequence in the same dev/stage init jobs. Plan
  waits for init; dev plan does not generate a plan-json report.
- Dev plans expire after one day, stage plans after three days. Expired plans
  require fresh planning; short retention is not a safety guarantee.
- Named local security analyzers and Prisma run on staging. Secret Detection
  follows its installed template; release unit tests run on admitted pipelines.
- Release-mode scanner execution, language applies and updates are blocking.
  Candidate approval still requires review of findings, runtime images and QA.
- Production registry promotion copies approved digests without application
  rebuilds. It does not modify base-image contents or publish floating aliases.

## Skip-Build Is Image Reuse, Not Source Deployment

The application Dockerfile COPYs PHP, Twig, custom modules, config and Drush code
into images. Those changes require new builds. The dev helper now treats changes
under services/drupal/ as build-affecting and locates its trigger helper relative
to itself. SKIP_BUILD=true merely selects development-latest; it cannot deploy
newly edited code. Use --force-build whenever uncertain. Release candidates do
not use skip-build or floating dev tags.

## Controls That Are Not Guarantees

Resource groups serialize jobs sharing a key, not an entire multi-job pipeline.
Production applies and updates share a per-language key, but operators still
coordinate releases and review stale plans. Terraform does not automatically
roll back application, database or configuration changes or classify every
unsafe change. Review plans and maintain backups/compatibility procedures.

Preproduction infrastructure apply is automatic in the current root pipeline;
production infrastructure apply is manual in its independent repository. Do not
infer one project's approvals from the other. ECS rolling updates and CDN caches
do not guarantee zero downtime or a fixed recovery time.

## Measure Before Claiming Improvements

Use pipeline/job durations, Kaniko cache logs and ECS rollout health in the actual
installation. Historical percentage speedups and minute estimates are not
validated by repository inspection. The hidden .build trigger and .gitlab Docker/
Terraform child templates are not the active jobs in the current root pipeline.
