# Git Workflow

This is the authoritative branching, merging, and release reference for the EPA
WebCMS. It applies to everyone who contributes code — EPA staff, contractors,
and middleware engineers alike. [CONTRIBUTING.md](../CONTRIBUTING.md) links here
for the full workflow; this document is the single source of truth for how
changes move from a developer's machine to production.

Our process adapts **GitHub Flow** to the EPA WebCMS multi-environment
deployment model. Code lives on GitHub (`USEPA/webcms`); deployment runs through
a GitLab mirror into AWS ECS. See [docs/cicd-pipeline.md](cicd-pipeline.md) for
how each branch maps onto the pipeline.

## Table of Contents

- [Goals](#goals)
- [Branch Roles](#branch-roles)
- [The Promotion Path at a Glance](#the-promotion-path-at-a-glance)
- [Issue Tracking (Jira)](#issue-tracking-jira)
- [Branch Naming](#branch-naming)
- [Standard Feature Flow](#standard-feature-flow)
- [Hotfix Flow](#hotfix-flow)
- [Why Branch From `development`?](#why-branch-from-development)
- [Merge Strategy](#merge-strategy)
- [Commit Message Convention](#commit-message-convention)
- [Pull Request Guidelines](#pull-request-guidelines)
- [Release Cadence & Coordination](#release-cadence--coordination)
- [Release Tagging Process](#release-tagging-process)
- [Stage-to-Production Promotion Checklist](#stage-to-production-promotion-checklist)
- [Freeze Protocol](#freeze-protocol)
- [Automated Back-Merge](#automated-back-merge)
- [Branch Protection Configuration](#branch-protection-configuration)
- [Roles & Responsibilities](#roles--responsibilities)
- [FAQs](#faqs)

## Goals

1. Identify production by its approved release manifest and successful deployment,
   not by assuming the application main branch is deployed.
2. Ensure every change is validated in the dev environment (`development`
   branch) before moving to stage or production.
3. Provide a lightweight, repeatable promotion path:
   **feature → development → staging → approved SemVer release → production project**.
4. Support urgent hotfixes without blocking regular feature work.
5. Preserve a clear audit trail: any commit in production can be traced back to
   the review, the stage validation, and the release tag that shipped it.

## Branch Roles

- development: active integration; dev deployment through the GitLab mirror.
- staging: candidate builds, security review and English/Spanish QA.
- Protected GitHub vMAJOR.MINOR.PATCH tag: exact approved staging commit; the
  mirrored tag pipeline publishes its release manifest without rebuilding.
- main: retained application branch; not currently the production trigger or a
  reliable indicator of deployed source. Branch reconciliation is separate work.
- Short-lived feature/bugfix branches: branch from development and PR back there.
- Production configuration: independent GitLab drupalcloudproduction repository
  on protected master, selecting application artifacts with RELEASE_VERSION.

## The Promotion Path at a Glance

Feature PR -> development -> staging build/deploy -> candidate approval ->
GitHub SemVer tag -> mirrored release publication -> production registry copy ->
manual production applies -> Drush updates and verification.

GitHub remains authoritative for application source and tags. Never create
release tags only in the GitLab mirror. See [Versioning](../VERSIONING.md).

## Issue Tracking (Jira)

WebCMS work is tracked in **Jira**, not GitHub Issues. The Jira project is
**`WEBCMS`** (for example, `WEBCMS-307`), served from
`https://jira.epa.gov/browse/WEBCMS`. Jira is the **system of record**
for bugs and features; the GitHub Issues tab is disabled and redirects there (see
[`.github/ISSUE_TEMPLATE/config.yml`](../.github/ISSUE_TEMPLATE/config.yml)).

So that every change is traceable back to the work that motivated it:

- **Branch** — include the WEBCMS key in the name:
  `feature/WEBCMS-412-alert-banner`.
- **Commit** — start the subject with the key, or reference it in the footer:
  `feat(alerts): WEBCMS-412 add site-wide alert banner`.
- **Pull request** — link the Jira issue in the description (the
  [PR template](../.github/pull_request_template.md) opens with
  `Closes WEBCMS-XXXX`).

A change without a Jira key has no traceable home — create or find the WEBCMS
issue before you start. (Deployment-pipeline and CI/CD infrastructure issues are
tracked separately in GitLab; see
[CONTRIBUTING.md → Getting Help](../CONTRIBUTING.md#getting-help).)

## Branch Naming

Use a `type/` prefix and a short, hyphenated, lowercase description. Include the
WEBCMS Jira key so the branch, commits, and PR all link back to the same work
item.

| Type | Use for | Branch from | PR target | Example |
|------|---------|-------------|-----------|---------|
| `feature/` | New functionality | `development` | `development` | `feature/WEBCMS-412-alert-banner` |
| `bugfix/` | Non-urgent bug fixes | `development` | `development` | `bugfix/WEBCMS-418-menu-breakpoint` |
| `hotfix/` | Urgent production fixes | Deployed release SHA | Coordinated staging review | `hotfix/WEBCMS-431-xss-patch` |

Guidelines:

- Keep slugs short but descriptive — the branch name should make the intent
  obvious without opening the PR.
- One logical change per branch. If you find yourself naming a branch
  `feature/several-things`, split it.
- Delete the branch after it merges (locally and on the remote).

## Standard Feature Flow

1. **Sync `development`**
   ```bash
   git checkout development
   git pull origin development
   ```
2. **Branch from `development`**
   ```bash
   git checkout -b feature/<short-description>
   ```
   Include the ticket number in the branch name if applicable.
3. **Develop & validate locally**
   - Use the DDEV commands documented in
     [CONTRIBUTING.md](../CONTRIBUTING.md).
   - Follow [Conventional Commits](#commit-message-convention) and keep commits
     focused.
   - Periodically sync with the latest integrated work:
     ```bash
     git fetch origin && git rebase origin/development
     ```
   - Run the local quality gates before opening a PR:
     ```bash
     ddev drush updb -y
     ddev drush cex          # export config you changed
     ddev composer phpcs
     ddev composer phpstan
     ```
4. **Open a PR into `development`**
   - Target branch: `development`.
   - Fill out the [pull request template](../.github/pull_request_template.md)
     completely, including the tracking issue link and manual-test evidence.
   - After merge, trigger `./scripts/push-dev.sh --skip-build` for fast validation in
     the dev environment.
   - Resolve review feedback. Merge with **squash or rebase** to keep
     `development` history clean.
5. **Promote to Stage** — EPA staff: merge development into staging through a
   reviewed PR and run its pipeline. Complete both language deployments, Drush
   updates, security review and QA. Approve release:candidate for that pipeline.
6. **Publish the application release** — tag the exact approved commit in GitHub
   with a protected stable SemVer tag, sync the mirror and approve release:publish.
7. **Deploy production** — use RELEASE_VERSION in the separate production
   repository. Review plans, approve both language applies and verify updates and
   application health. No application main merge or rebuild is required.

## Hotfix Flow

Start from the source commit recorded in the running production release manifest,
not an assumed main HEAD. Implement/review the fix, then arrange an isolated
staging build, security review and QA without pulling in unapproved integration
changes. The hotfix must receive its own approved candidate and SemVer tag before
production promotion. This implementation does not offer an untested hotfix
bypass. Merge the fix back through reviewed PRs into development/staging as needed.

Coordinate the target branches and any release freeze with the release manager;
never retarget an existing release tag.

## Why Branch From `development`?

- **Continuous integration:** Features integrate in the active development
  branch, the way GitHub Flow / Git Flow intend.
- **Early conflict detection:** Features see each other immediately, catching
  integration issues during development rather than at PR time.
- **Simplified workflow:** No need for developers to manually rebase against a
  `development` that has diverged from `main`.
- **Natural integration:** Multiple features can be tested together in the dev
  environment before promotion.
- **Aligned with the deployment model:** The branch you develop in is the branch
  that deploys to dev.

## Merge Strategy

The merge method is deliberate and differs by the kind of merge:

| Merge | Method | Why |
|-------|--------|-----|
| Feature/bugfix PR → `development` | **Squash or rebase** | Keeps a clean, linear history on the integration branch. |
| `development` → `staging` | **Merge commit** | A release maps to one identifiable merge. |
| `staging` → `main` (when reconciled) | **Merge commit** | Branch maintenance, not a deployment trigger. |
| Hotfix → coordinated staging review | **Merge commit** | Preserve the reviewed fix and release provenance. |
| `main` → `development` (when needed) | **Merge commit** | Preserve commit history without treating main as the deployed release. |

## Commit Message Convention

Follow [Conventional Commits](https://www.conventionalcommits.org/):

```
<type>(<scope>): <subject>

<body>

<footer>
```

Common types: `feat`, `fix`, `docs`, `style`, `refactor`, `perf`, `test`,
`chore`.

When a change has a tracking issue, reference it in the subject or footer so the
commit links back to the work item.

Examples:

```bash
git commit -m "feat(workflow): add approval step for content editors"
git commit -m "fix(theme): correct responsive menu breakpoint"
git commit -m "docs: update deployment guide with skip-build instructions"
```

Write commit messages and PR descriptions in your own words, and read anything
you are about to submit before you submit it. A description is a request for
someone else's time — make sure it is accurate and that you have validated every
claim in it.

## Pull Request Guidelines

- **Target branches:** Feature/bugfix work → `development`; coordinate hotfix staging review with the release manager.
- **Use the template:** Fill out the
  [pull request template](../.github/pull_request_template.md), including the
  tracking issue link.
- **Keep PRs reviewable** (roughly less than a day of work). Several small PRs
  beat one large one. Use draft PRs for early feedback.
- **Run the local gates first:** `ddev drush updb`, `ddev drush cex`,
  `ddev composer phpcs`, `ddev composer phpstan`, theme builds, and relevant
  tests before requesting review.
- **Provide evidence:** Include notes on how you manually tested, rationale for
  specific implementation choices, and screenshots or a screen recording for
  visual changes. The reviewer should be able to see that the work was validated
  before it reached them.
- **Require at least one maintainer approval.**
- **Do not bundle unrelated module updates** into one PR, unless they are
  genuinely coupled (for example, `metatag` and `metatag_schema`).
- **Configuration changes travel with code.** Never commit configuration in code
  and database simultaneously, and follow the
  [Config Sync Workflow](../services/drupal/CONFIG_SYNC_WORKFLOW.md) when adding
  or removing modules.

## Release Cadence & Coordination

Merge development work through normal reviews. Promote a release candidate to
staging for security review and QA. EPA release staff approve candidate capture,
GitHub tagging and release publication. Production operators select that version
in the separate deployment project and approve its Terraform applies. Record
actual deployment results; creating a release tag does not mean it is running.

## Release Tagging Process

Use stable SemVer vMAJOR.MINOR.PATCH (for example v1.2.3), selected by the release
manager. After release:candidate succeeds, create an annotated protected tag in
GitHub at its exact source SHA. Mirror the tag and approve release:publish.
It refuses candidates from different commits and conflicting version mappings.
No main merge is required, no release is rebuilt, and there is no automatic
version-bump or changelog commit. See [Versioning](../VERSIONING.md) for the full
procedure and [Deployment Architecture](DEPLOYMENT_ARCHITECTURE.md) for setup.

## Stage-to-Production Promotion Checklist

- Confirm the candidate's source SHA, staging pipeline, all three image digests,
  both language applies/updates, security findings and QA sign-off.
- Confirm backups and database/configuration migration/rollback compatibility.
- Approve release:candidate, then create the protected GitHub SemVer tag at that
  exact SHA. Sync tags and approve release:publish in the mirror.
- Run the production repository's protected master pipeline with RELEASE_VERSION
  and no CONTAINER_SHA. Confirm trusted manifest and digest-preserving promotion.
- Review saved Terraform plans and approve English and Spanish deployments.
- Verify Drush completion, ECS task digests/health and key application workflows.
- Record/announce the deployed release and production pipeline. Reconcile source
  branches through reviewed PRs as needed, without moving published tags.

## Freeze Protocol

A code freeze restricts merges to stabilize the codebase before a production
release.

**Initiating a freeze:**

1. The release manager (Michael Hessling) announces the freeze in #webcms-dev
   with the expected duration and target release date.
2. During the freeze, **no new PRs are merged into `development`** except:
   - Critical bug fixes required for the release
   - Documentation-only changes
3. In-progress feature branches should be rebased on `development` but held until
   the freeze lifts.

**During the freeze:**

1. QA and validation happen on the `staging` (stage) environment.
2. Critical fixes follow the [hotfix flow](#hotfix-flow): start from the deployed
   release SHA and arrange an isolated reviewed staging candidate.
3. All hotfixes merged during the freeze must be communicated in #webcms-dev.

**Lifting the freeze:**

1. The production release is deployed and verified.
2. Merge approved freeze-period fixes into development/staging through reviewed
   PRs without moving published release tags.
3. The release manager announces the freeze is lifted in #webcms-dev.
4. Held PRs can resume merging into `development`.

## Automated Back-Merge

The existing open-backmerge-pr job still runs on application main pushes and
opens main -> development PRs. It is branch-maintenance automation, not evidence
of a production deployment: the independent production project does not merge
application main. Review whether to retain or revise it as a separate governance
change. Do not use it to infer the running version or to block versioned promotion.

## Branch Protection Configuration

GitHub branch protection rules for this repository. Audit these periodically to
ensure they remain in effect.

**To configure:** GitHub → Repository Settings → Branches → Branch protection
rules.

### `main` (application branch; not the production pipeline)

- Require a pull request before merging
  - Required approvals: **1** (maintainer)
  - Dismiss stale pull request approvals when new commits are pushed
- Require status checks to pass before merging
- Require branches to be up to date before merging
- Do not allow force pushes
- Do not allow deletions
- Restrict who can push: EPA staff / repository maintainers only

### `staging` (stage)

- Require a pull request before merging
  - Required approvals: **1** (maintainer)
- Require status checks to pass before merging
- Do not allow force pushes
- Do not allow deletions
- Restrict who can push: EPA staff / repository maintainers only

### `development` (dev)

- Require a pull request before merging
  - Required approvals: **1**
- Do not allow force pushes

### Feature branches (`feature/*`, `bugfix/*`, `hotfix/*`)

- No branch protection rules required
- Developers manage their own branches
- Delete branches after merge

## Roles & Responsibilities

| Role | Who | Responsibilities |
|------|-----|------------------|
| Contributor | All developers and middleware engineers | Branch from `development`, open well-evidenced PRs, respond to review, keep configuration and code in sync. |
| Maintainer / Reviewer | Repository maintainers | Review and approve PRs, enforce the merge strategy, ensure branch protection holds. |
| Release manager | Michael Hessling | Approve candidates, protect/tag exact release commits in GitHub, publish SemVer manifests, coordinate production approval and freezes. |

Promotion to `staging` and `main`, production pipeline triggers, and release
tagging are **EPA staff only**. Contractors and middleware engineers contribute
through `development` and PRs; they do not merge to or deploy from `staging` or
`main`.

## FAQs

- **Why not branch from `main` directly?** Branching from `main` causes feature
  branches to diverge from active development work. By the time a feature is
  ready, it is missing weeks of changes merged to `development`, leading to
  late-stage conflicts.
- **Can I deploy from a feature branch?** No. Only `development` (dev) and
  `staging` (stage) trigger automatic deployments. Production deploys from the separate production repository on master,
  selecting an approved application RELEASE_VERSION.
- **What if a feature spans multiple sprints?** Periodically rebase on
  `development` to stay current with integrated work. Use feature flags for
  incomplete functionality.
- **How do freeze periods work?** See the [Freeze Protocol](#freeze-protocol) for
  the full process.
- **Who can tag a release or deploy to production?** The release manager, and
  EPA staff only. See [Roles & Responsibilities](#roles--responsibilities).
