# Deployment Architecture: Enterprise GitOps with Semantic Versioning

This document describes the WebCMS deployment architecture, semantic versioning strategy, and the vision for automated release management.

## Table of Contents

- [Vision and Goals](#vision-and-goals)
- [Current vs. Future State](#current-vs-future-state)
- [Architecture Overview](#architecture-overview)
- [Image Tagging Strategy](#image-tagging-strategy)
- [Environment Promotion Flow](#environment-promotion-flow)
- [Deployment Pipeline](#deployment-pipeline)
- [Rollback Strategy](#rollback-strategy)
- [Implementation Roadmap](#implementation-roadmap)

## Vision and Goals

### Primary Objectives

1. **Immutable Artifacts**: Build container images once, deploy everywhere
2. **Semantic Versioning**: Use meaningful version numbers (v2.14.3) instead of SHAs
3. **Automated Releases**: Eliminate manual tagging and deployment steps
4. **Traceable Deployments**: Know exactly what version is deployed in each environment
5. **Fast Rollbacks**: Redeploy previous versions without rebuilding

### Design Principles

- **Build Once, Deploy Many**: Same image digest promotes through all environments
- **Tag-Driven Deployments**: Git tags trigger production deployments, not manual pipelines
- **Conventional Commits**: Commit messages drive version determination
- **Zero Manual Steps**: Fully automated from commit to production deployment

## Current vs. Future State

### Current State (Date-Based, Manual)

**Tagging**:
- Manual tags on `staging` branch: `version-20260930`
- Tags created before merge to `main`
- No connection between tag and actual deployed artifacts

**Image Tags**:
- `development-$SHA` for dev environment
- `staging-$SHA` for stage environment  
- SHA-based, not human-readable
- Different image for each environment (rebuild)

**Deployment**:
- Manual GitLab pipeline trigger for production
- Manual tag creation by release manager
- Manual changelog updates

**Problems**:
- Tags created before production merge (semantic disconnect)
- Can't easily identify deployed version
- Manual process prone to errors
- SHA-based tags not meaningful

### Future State (Semver, Automated)

**Tagging**:
- Automatic semver tags on `main` branch: `v2.14.3`
- Tags created after merge from `staging`
- Generated from conventional commits
- Tags represent actual production releases

**Image Tags**:
- Build: `staging-$SHA` (temporary build identifier)
- Release: `2.14.3`, `2.14`, `2`, `latest` (all point to same digest)
- Human-readable version numbers
- Same image promoted through all environments

**Deployment**:
- Automatic tag creation on `main` merge
- Automatic image re-tagging with semver
- Automatic GitHub release with changelog
- Tag-triggered production deployment

**Benefits**:
- Clear version identification in every environment
- Full automation eliminates human error
- Meaningful version numbers aid debugging
- Fast rollbacks to any previous version

## Architecture Overview

### High-Level Flow

```
┌──────────────┐
│  Developer   │
│  Local Work  │
└──────┬───────┘
       │ git push
       ↓
┌──────────────────────────────────────────────────────────┐
│                     GitHub (Primary)                      │
│  ┌────────────┐    ┌──────────┐    ┌──────────────┐     │
│  │ development│───→│ staging  │───→│     main     │     │
│  │  (dev env) │    │(stage env)│   │  (prod env)  │     │
│  └────────────┘    └──────────┘    └──────────────┘     │
└────────────┬──────────────┬────────────────┬─────────────┘
             │              │                │
             │ mirror       │ mirror         │ mirror
             ↓              ↓                ↓
┌────────────────────────────────────────────────────────┐
│                   GitLab CI/CD                         │
│  ┌────────────┐  ┌──────────────┐  ┌────────────────┐│
│  │   Build    │→ │   Deploy     │→ │    Version     ││
│  │   Images   │  │   to Stage   │  │  & Re-tag      ││
│  │            │  │              │  │   (main only)  ││
│  └────────────┘  └──────────────┘  └────────────────┘│
└────────┬─────────────────┬────────────────┬───────────┘
         │                 │                │
         ↓                 ↓                ↓
┌─────────────┐   ┌──────────────┐   ┌─────────────┐
│  ECR Images │   │ ECS Services │   │   GitHub    │
│             │   │              │   │  Releases   │
│ staging-SHA │   │  Dev, Stage  │   │  v2.14.3    │
│  → 2.14.3   │   │     Prod     │   │ + changelog │
│  → latest   │   │              │   │             │
└─────────────┘   └──────────────┘   └─────────────┘
```

### Component Responsibilities

**GitHub (Source of Truth)**:
- Primary git repository
- Branch protection and PR reviews
- Git tags (created by GitLab CI)
- Release notes and changelog

**GitLab CI/CD (Automation Engine)**:
- Mirror of GitHub repository
- Docker image builds
- Terraform deployments
- Semantic versioning automation
- Image re-tagging

**ECR (Artifact Registry)**:
- Container image storage
- Multi-tag support (SHA + semver)
- Immutable image digests

**ECS (Runtime)**:
- Container orchestration
- Rolling deployments
- Zero-downtime updates

## Image Tagging Strategy

### Tagging Lifecycle

```
1. Build on staging branch:
   staging-a1b2c3d4567890 ◄── Initial build tag (SHA-based)

2. After main merge + semver tag creation:
   staging-a1b2c3d4567890 ◄── Original tag (retained)
   2.14.3                 ◄── Full semver tag
   2.14                   ◄── Minor version tag
   2                      ◄── Major version tag  
   latest                 ◄── Latest release pointer

   All tags → same image digest (sha256:abc123...)
```

### Tag Naming Conventions

**Build Tags** (temporary, SHA-based):
- Format: `{branch}-{sha}`
- Examples: `development-a1b2c3d`, `staging-b2c3d4e`
- Purpose: Track which commit built the image
- Retention: Keep for audit/rollback capability

**Release Tags** (permanent, semver-based):
- Format: `{major}.{minor}.{patch}`
- Examples: `2.14.3`, `2.14`, `2`, `latest`
- Purpose: Human-readable version identification
- Retention: Permanent

**Special Tags**:
- `latest`: Most recent production release
- `{major}`: Latest patch for major version (e.g., `2` → `2.14.3`)
- `{major}.{minor}`: Latest patch for minor version (e.g., `2.14` → `2.14.3`)

### Why Multiple Tags?

**Flexibility in deployment**:
```bash
# Exact version pinning (production)
image: webcms-drupal:2.14.3

# Minor version tracking (stage validation)
image: webcms-drupal:2.14

# Major version tracking (dev environment)
image: webcms-drupal:2

# Latest release (testing new deployments)
image: webcms-drupal:latest
```

## Environment Promotion Flow

### Development Environment

**Branch**: `development`

**Pipeline**:
1. Build images → `development-$SHA`
2. Deploy to dev ECS automatically
3. No semver tagging (dev only)

**Purpose**: Rapid iteration, frequent deployments

**Image Retention**: 30 days

### Staging Environment

**Branch**: `staging`

**Pipeline**:
1. Build images → `staging-$SHA`
2. Run security scans (SAST, Prisma)
3. Deploy to stage ECS automatically
4. QA validation

**Purpose**: Pre-production testing, security validation

**Image Retention**: 90 days (may become production)

### Production Environment

**Branch**: `main` (via tag trigger)

**Pipeline**:
1. Merge `staging` → `main` (merge commit)
2. Semantic-release analyzes commits
3. Creates git tag `vX.Y.Z` on GitHub
4. Re-tags staging images with semver
5. Tag push triggers production deployment
6. Deploy to prod ECS (manual approval)

**Purpose**: Production releases

**Image Retention**: Indefinite

## Deployment Pipeline

### Stage 1: Build (development/staging branches)

```yaml
build:drupal:stage:
  stage: Build
  rules:
    - if: '$CI_COMMIT_BRANCH == "staging"'
  script:
    - build Docker images
    - tag as staging-$CI_COMMIT_SHA
    - push to ECR
```

**Output**: Container images in ECR with SHA-based tags

### Stage 2: Deploy to Stage

```yaml
deploy:stage:apply-en:
  stage: Deploy:Stage:Apply
  rules:
    - if: '$CI_COMMIT_BRANCH == "staging"'
  variables:
    WEBCMS_IMAGE_TAG: staging-$CI_COMMIT_SHA
  script:
    - terraform apply
    - update ECS task definition
    - trigger rolling deployment
```

**Output**: Stage environment running SHA-tagged images

### Stage 3: Version & Re-tag (main branch only)

```yaml
semantic-release:
  stage: Version
  rules:
    - if: '$CI_COMMIT_BRANCH == "main"'
  script:
    - analyze commits since last tag
    - determine next version (e.g., v2.14.3)
    - create git tag on GitHub
    - generate changelog
    - create GitHub release

retag-release-images:
  stage: Version
  needs: [semantic-release]
  script:
    - get staging SHA from main merge commit
    - for each image (drupal, nginx, drush):
        - find staging-$SHA in ECR
        - re-tag as 2.14.3
        - re-tag as 2.14
        - re-tag as 2
        - re-tag as latest
```

**Output**: 
- Git tag `v2.14.3` on GitHub `main` branch
- ECR images multi-tagged with semver
- GitHub release with changelog

### Stage 4: Deploy to Production (tag trigger)

```yaml
deploy:prod:apply-en:
  stage: Deploy:Prod:Apply
  rules:
    - if: '$CI_COMMIT_TAG =~ /^v[0-9]+\.[0-9]+\.[0-9]+$/'
  variables:
    WEBCMS_IMAGE_TAG: ${CI_COMMIT_TAG#v}  # Remove 'v' prefix
  script:
    - terraform apply
    - update ECS task definition with version 2.14.3
    - trigger rolling deployment
  when: manual  # Require approval
```

**Output**: Production environment running semver-tagged images

## Rollback Strategy

### Scenario 1: Production Issue After Deployment

**Immediate Rollback** (using ECS task definition):

```bash
# Revert ECS service to previous task definition
aws ecs update-service \
  --cluster webcms-prod \
  --service webcms-prod-drupal-en \
  --task-definition webcms-prod-drupal-en:42

# Task definition :42 references previous version
```

**Time**: < 5 minutes (ECS rolling deployment)

### Scenario 2: Need to Redeploy Previous Version

**Tag-Based Rollback** (via GitLab pipeline):

1. Find previous version tag: `git tag -l "v*"`
2. Trigger pipeline on that tag
3. Manual approval for production deployment
4. ECS deploys previous version

**Time**: ~10 minutes (Terraform + ECS deployment)

### Scenario 3: Emergency Hotfix

**Hotfix Flow**:

1. Branch from `main`: `git checkout -b hotfix/critical-fix`
2. Implement fix, commit with conventional commit
3. PR to `main` (bypasses staging for emergencies)
4. Merge triggers semantic-release
5. Creates patch version: `v2.14.4`
6. Auto-tags images, deploys to prod
7. Cherry-pick to `staging` and `development`

**Time**: As fast as code review + deployment

### Version History Tracking

Every production deployment is auditable:

```bash
# List all production releases
git tag -l "v*" --sort=-version:refname

# View specific release
git show v2.14.3

# See what changed between versions
git log v2.14.2..v2.14.3 --oneline
```

## Implementation Roadmap

### Phase 1: Foundation (Current - Week 1)

**Status**: ✅ Complete

**Deliverables**:
- [x] `package.json` with semantic-release dependencies
- [x] `.releaserc.json` configuration
- [x] `VERSIONING.md` guide
- [x] `DEPLOYMENT_ARCHITECTURE.md` (this document)

**Outcome**: Team understands vision, tooling in place

### Phase 2: CI/CD Automation (Week 2-3)

**Status**: 🔄 In Progress

**Tasks**:
- [ ] Add `Version` stage to `.gitlab-ci.yml`
- [ ] Implement `semantic-release` job
- [ ] Implement `retag-release-images` job
- [ ] Update build jobs to skip on tag events
- [ ] Create production deployment jobs
- [ ] Configure GitHub token in GitLab CI variables

**Deliverables**:
- Updated `.gitlab-ci.yml` with versioning automation
- Tested image re-tagging in staging
- Documented token setup

**Outcome**: Automatic semver tagging on `main` merge

### Phase 3: Production Deployment (Week 4)

**Status**: ⏳ Planned

**Tasks**:
- [ ] Create production ECS infrastructure (if separate from preprod)
- [ ] Configure production Terraform state
- [ ] Test tag-triggered deployment in staging
- [ ] Deploy first production release via tag
- [ ] Validate rollback procedures

**Deliverables**:
- Production deployment jobs functional
- Rollback playbook documented
- Team training completed

**Outcome**: Tag-based production deployments live

### Phase 4: Optimization (Week 5-6)

**Status**: ⏳ Planned

**Tasks**:
- [ ] Add pre-release versions (alpha, beta, rc)
- [ ] Implement deployment notifications (Slack)
- [ ] Add version badge to README
- [ ] Automate old image cleanup
- [ ] Performance tuning

**Deliverables**:
- Enhanced workflow with pre-releases
- Automated notifications
- Optimized image storage costs

**Outcome**: Fully mature release pipeline

### Phase 5: Team Adoption (Week 7+)

**Status**: ⏳ Planned

**Tasks**:
- [ ] Team training on conventional commits
- [ ] Update contribution guidelines
- [ ] Deprecate old `version-YYYYMMDD` pattern
- [ ] Monitor and iterate based on feedback

**Deliverables**:
- Team comfortable with new workflow
- Old patterns deprecated
- Continuous improvement

**Outcome**: New workflow is team default

## Success Metrics

### Deployment Velocity

- **Current**: ~1 production deployment per sprint (manual)
- **Target**: 2-3 production deployments per sprint (automated)

### Deployment Reliability

- **Current**: Manual process, occasional errors
- **Target**: Zero deployment errors from automation

### Mean Time to Recovery (MTTR)

- **Current**: 30+ minutes (rebuild + deploy)
- **Target**: < 10 minutes (rollback to previous version)

### Version Clarity

- **Current**: "What version is in prod?" → check git log manually
- **Target**: "What version is in prod?" → `git tag` or GitHub releases

## Questions and Answers

### Why not tag on staging before merging to main?

**Problem**: Staging tag creates semantic disconnect.

If we tag `v2.14.3` on staging, then merge to main:
- Tag exists before production deployment
- Tag commit SHA differs from main HEAD
- Tag doesn't represent actual production state

**Solution**: Tag on main after merge.

Tag `v2.14.3` on main after staging merge:
- Tag represents actual production commit
- Tag and deployment happen together
- Clear audit trail

### Why re-tag images instead of building new ones?

**Principle**: Build once, deploy many (immutable artifacts)

If we rebuild on main:
- Different image than what was tested on stage
- Introduces risk of build-time variance
- Wastes CI/CD time and resources

Re-tagging:
- Exact same image as tested on stage
- Zero-risk promotion
- Fast (seconds vs. minutes)

### What if semantic-release determines wrong version?

**Mitigation 1**: Dry-run mode

```bash
# GitLab pipeline variable
SEMANTIC_RELEASE_DRY_RUN=true
```

**Mitigation 2**: Manual override

```bash
# GitLab pipeline variable
FORCE_VERSION=v2.15.0
```

**Mitigation 3**: Fix commits

Adjust commit types in staging before merge to main.

### How do we handle breaking changes?

**Convention**: Use `!` or `BREAKING CHANGE` in commit

```
feat(api)!: redesign authentication endpoints

BREAKING CHANGE: OAuth endpoints moved from /auth to /v2/oauth
```

Triggers major version bump: `v2.14.3` → `v3.0.0`

### Can we deploy to prod without going through staging?

**Hotfix scenario**: Yes, via hotfix branch from main

**Standard scenario**: No, staging validation is required

This ensures:
- Security scans run (Prisma, SAST)
- QA validation occurs
- Images are tested before production

## Related Documentation

- [Versioning Guide](../VERSIONING.md) - Semantic versioning details
- [Git Workflow](GIT_WORKFLOW.md) - Branching and merging strategy
- [CI/CD Pipeline](cicd-pipeline.md) - Pipeline architecture details
- [Contributing Guide](../CONTRIBUTING.md) - Developer workflows

## Glossary

**Conventional Commits**: Commit message format (`feat:`, `fix:`) driving version bumps

**GitOps**: Git as single source of truth for deployments

**Immutable Artifacts**: Built once, never modified, deployed multiple times

**Image Digest**: Cryptographic hash (SHA256) uniquely identifying container image

**Image Promotion**: Adding new tags to existing image without rebuilding

**Semantic Versioning (semver)**: Version numbering scheme (MAJOR.MINOR.PATCH)

**Tag-Driven Deployment**: Git tags trigger production pipeline, not manual triggers

---

**Document Version**: 1.0.0  
**Last Updated**: 2026-12-01  
**Maintained By**: Platform Engineering Team  
**Questions**: #webcms-dev Slack channel
