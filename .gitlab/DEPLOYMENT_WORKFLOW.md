# Development Deployment Workflow

This guide covers the application repository's dev deployment, not production.
For approved staging candidates and the independent production project, see
[Versioning](../VERSIONING.md) and [Deployment Architecture](../docs/DEPLOYMENT_ARCHITECTURE.md).

## Repository and Pipeline Boundaries

GitHub USEPA/webcms owns source and tags. GitLab drupalcloud/drupalclouddeployment
mirrors that source and runs the checked-in dev/stage pipeline. Pipeline workflow
rules permit selected sources; they do not themselves synchronize the mirror or
prove that server-side automatic triggers are enabled. Confirm actual settings
with the project administrators, not an assumed interval or UI checkbox.

## Reviewed Development Deployment

1. Merge reviewed work into development according to branch protection policy.
2. Verify the exact commit is visible in the GitLab mirror. If needed, ask an
   authorized maintainer to request mirror synchronization through the supported
   UI/API for the installed server. Do not create mirror-only source commits.
3. Start a pipeline on development in the deployment project's pipeline UI, or
   use scripts/trigger-pipeline.sh development with a securely supplied GITLAB_TOKEN.
   Do not put tokens in command arguments, source files or shared logs.
4. Monitor image builds, Terraform init/validate/plan/apply, and the manual dev
   Drush update. Dev apply is automatic in the current YAML; the update is manual.
5. Verify actual ECS image references and application behavior. A successful
   mirror sync or pipeline creation is not proof of a successful deployment.

## Helper Behavior

From the repository root, scripts/push-dev.sh requires the development branch,
checks pending differences against origin/development before pushing, and invokes
its sibling trigger-pipeline.sh. All changes under services/drupal/ trigger a
full build because PHP, Twig, custom modules, config and Drush commands are baked
into images. Use --force-build when uncertain. Do not manually push first if you
want the helper's comparison to inspect those pending changes.

SKIP_BUILD=true/--skip-build only reuses development-latest image contents. It
cannot deploy new source edits, and selecting an unchanged tag may produce no
ECS service change. It is not a way to publish a new release.

The trigger helper requests mirror synchronization and polls for the local HEAD
commit before requesting a pipeline. Its existing polling loop can continue past
its nominal five-minute warning; it does not enforce a hard timeout or verify
that every possible requested branch/tag ref was updated. Prefer the UI and
explicit ref verification for SemVer publication. Credential/timeout hardening
of this legacy helper is separate from the release package protocol.

## Troubleshooting

- No pipeline after push: confirm the exact mirror ref and installed trigger settings.
- Invalid CI before any job: inspect server-side merged CI lint, including the
  installed security templates; valid YAML alone is insufficient.
- New code missing: confirm new images were built; reusing development-latest
  cannot inject changed files. Compare ECS digests before investigating caches.
- Failed deployment/update: inspect Terraform/ECS/Drush logs, backups, IAM and
  state locking. Maintenance mode may remain enabled after a failed Drush step.

See [Security Troubleshooting](SECURITY_SCANNING_TROUBLESHOOTING.md) and
[Contributing](../CONTRIBUTING.md) for additional detail. Never post credentials
or raw Terraform plans containing secrets as troubleshooting evidence.
