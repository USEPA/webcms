# Versioning Guide

This document describes the semantic versioning strategy for EPA WebCMS releases.

## Overview

WebCMS follows [Semantic Versioning 2.0.0](https://semver.org/) for all releases:

```
vMAJOR.MINOR.PATCH
```

- **MAJOR**: Incompatible changes, breaking changes, major Drupal version upgrades
- **MINOR**: New features, backwards-compatible functionality additions
- **PATCH**: Bug fixes, security patches, backwards-compatible corrections

## Current State

**Status**: Manual versioning with date-based tags
**Latest Tag Format**: `version-YYYYMMDD` (e.g., `version-20260930`)
**Automation**: Not yet implemented

## Transitioning to Semantic Versioning

### Phase 1: Configuration and Tooling (Current)

The repository now includes semantic-release configuration and tooling:

- `package.json`: Defines semantic-release and plugin dependencies
- `.releaserc.json`: Configures version bump rules and changelog generation
- `CHANGELOG.md`: Will be automatically updated by semantic-release

These files establish the foundation for automated versioning but **do not yet automate the release process**.

### Phase 2: Manual Semantic Versioning

Until automation is enabled, releases will follow this manual process:

1. After staging QA sign-off, determine the next version manually
2. Review commits since last release to decide version bump
3. Create tag on `main` after merge from `staging`
4. Update CHANGELOG.md manually or run semantic-release locally
5. Create GitHub release manually

### Phase 3: Automated Versioning (Future)

Future implementation will automate the release process via GitLab CI:

- Automatic version determination from conventional commits
- Automatic tag creation on `main` branch merge
- Automatic changelog generation
- Automatic GitHub release creation
- Automatic Docker image re-tagging

## Conventional Commits

Semantic versioning relies on [Conventional Commits](https://www.conventionalcommits.org/) to automatically determine version bumps.

### Commit Message Format

```
<type>[optional scope]: <description>

[optional body]

[optional footer(s)]
```

### Commit Types and Version Impact

| Type | Version Bump | Example |
|------|--------------|---------|
| `feat:` | MINOR | `feat(alerts): add site-wide alert banner` |
| `fix:` | PATCH | `fix(menu): correct responsive breakpoint` |
| `perf:` | PATCH | `perf(search): optimize query performance` |
| `refactor:` | PATCH | `refactor(forms): simplify validation logic` |
| `build:` | PATCH | `build(deps): update composer dependencies` |
| `revert:` | PATCH | `revert: remove broken feature X` |
| `docs:` | No bump | `docs: update deployment guide` |
| `style:` | No bump | `style: fix code formatting` |
| `test:` | No bump | `test: add unit tests for alerts` |
| `chore:` | No bump | `chore: update .gitignore` |
| `ci:` | No bump | `ci: add new pipeline stage` |

### Breaking Changes

Breaking changes trigger a MAJOR version bump:

```
feat(api)!: redesign REST API endpoints

BREAKING CHANGE: API v1 endpoints removed, all clients must migrate to v2
```

Or using the footer:

```
feat(drupal): upgrade to Drupal 11

BREAKING CHANGE: Requires PHP 8.3+, removes support for PHP 8.2
```

## Examples

### Patch Release (Bug Fix)

**Commits since last release:**
```
fix(search): resolve pagination error on results page
fix(forms): validate email format correctly
docs: update search configuration guide
```

**Version Bump:** `v2.14.2` → `v2.14.3`

**Reasoning:** Only bug fixes (`fix:`), no features or breaking changes

### Minor Release (New Features)

**Commits since last release:**
```
feat(alerts): add emergency alert banner system
feat(search): implement autocomplete suggestions
fix(menu): correct mobile navigation collapse
refactor(theme): consolidate CSS utilities
```

**Version Bump:** `v2.14.3` → `v2.15.0`

**Reasoning:** New features (`feat:`), patch counter resets to 0

### Major Release (Breaking Changes)

**Commits since last release:**
```
feat(drupal)!: upgrade to Drupal 11

BREAKING CHANGE: 
- Requires PHP 8.3+ (removes PHP 8.2 support)
- Removes deprecated Drupal 10 APIs
- Module compatibility updates required

feat(theme): new USWDS 4.0 theme
fix(config): resolve sync conflicts
```

**Version Bump:** `v2.15.0` → `v3.0.0`

**Reasoning:** Breaking change detected, major version increment

## Best Practices

### Writing Good Commit Messages

**Do:**
- Start with a type prefix (`feat:`, `fix:`, etc.)
- Use present tense ("add feature" not "added feature")
- Keep the subject line under 72 characters
- Reference Jira issues: `feat(WEBCMS-412): add alert banner`
- Explain **what** and **why**, not **how** (use the body)

**Don't:**
- Mix multiple types in one commit
- Use vague descriptions ("fix stuff", "update files")
- Include implementation details in the subject line
- Forget to document breaking changes

### Squashing Commits

When squashing commits in a PR, ensure the final commit message follows conventional commits:

```bash
# Bad: loses all context
git commit -m "merge feature branch"

# Good: preserves type and description
git commit -m "feat(alerts): add site-wide emergency alert system"
```

### Breaking Changes Checklist

Before marking a commit as breaking:

- [ ] Does it remove or change public APIs?
- [ ] Does it change data structures or database schema?
- [ ] Does it remove configuration options?
- [ ] Does it change Drupal version requirements?
- [ ] Does it change PHP version requirements?
- [ ] Will it require manual intervention during deployment?

If any answer is "yes," document it as a BREAKING CHANGE.

## Version History

### Current Versioning Scheme

- **Pattern**: `version-YYYYMMDD[.N]`
- **Examples**: `version-20260930`, `version-20260724`
- **Created**: Manually on `staging` branch before merge to `main`

### Future Semver Scheme

- **Pattern**: `vMAJOR.MINOR.PATCH`
- **Examples**: `v3.0.0`, `v3.1.0`, `v3.1.1`
- **Created**: Automatically on `main` branch after merge from `staging`

## Troubleshooting

### No Version Bump Occurs

**Symptoms:** Commits merged but no version created

**Causes:**
- All commits use non-bumping types (`docs:`, `chore:`, `test:`)
- Commits don't follow conventional commit format
- No commits since last release

**Solutions:**
- Ensure at least one `feat:` or `fix:` commit exists
- Verify commit message format matches conventional commits spec
- Check that commits are on the correct branch (`main`)

### Wrong Version Bump

**Symptoms:** Expected MINOR but got PATCH (or vice versa)

**Causes:**
- Incorrect commit type used
- Breaking change not properly documented
- Multiple commit types in one commit

**Solutions:**
- Review commit types in the version determination
- Use `feat:` for features, `fix:` for fixes
- Document breaking changes in commit footer
- Split mixed commits into separate commits per type

### Manual Version Override

If automatic version determination is incorrect, versions can be manually specified:

**Using semantic-release CLI:**
```bash
# Locally test what version would be created
npx semantic-release --dry-run

# Force a specific version (future automation)
FORCE_VERSION=v3.1.0 npx semantic-release
```

## Enterprise Deployment Architecture

For comprehensive information about the deployment pipeline, image promotion strategy, and rollback procedures, see [Deployment Architecture](docs/DEPLOYMENT_ARCHITECTURE.md).

### Key Concepts

**Immutable Artifacts**: Container images are built once on `staging` branch and promoted to production without rebuilding.

**Image Multi-Tagging**: Each release gets multiple tags pointing to the same image digest:
- `staging-a1b2c3d4` (build identifier)
- `2.14.3` (full semantic version)
- `2.14` (minor version)
- `2` (major version)
- `latest` (most recent release)

**Tag-Driven Deployments**: Production deployments are triggered by git tags, not manual pipeline triggers.

### Deployment Flow (Automated)

1. **Development → Dev**
   - Merge PR to `development` branch
   - Pipeline builds images → `development-$SHA`
   - Automatic deployment to dev environment

2. **Development → Stage**
   - Merge `development` → `staging` via PR
   - Pipeline builds images → `staging-$SHA`
   - Security scans (SAST, Prisma Cloud)
   - Automatic deployment to stage environment
   - QA validation

3. **Stage → Production**
   - Merge `staging` → `main` via PR
   - Pipeline analyzes commits, creates semver tag (e.g., `v2.14.3`)
   - Re-tags staging images with semver (`2.14.3`, `latest`)
   - Tag push triggers production deployment pipeline
   - Manual approval required
   - Zero-downtime rolling deployment

4. **Rollback**
   - Trigger pipeline on previous version tag
   - Or revert ECS task definition to previous version
   - No rebuild required

## References

- [Semantic Versioning 2.0.0](https://semver.org/)
- [Conventional Commits](https://www.conventionalcommits.org/)
- [semantic-release Documentation](https://semantic-release.gitbook.io/)
- [Keep a Changelog](https://keepachangelog.com/)
- [Git Workflow](docs/GIT_WORKFLOW.md)
- [Deployment Architecture](docs/DEPLOYMENT_ARCHITECTURE.md)

## Questions?

For questions about versioning strategy or semantic-release configuration:

- Review this document first
- Check the [Git Workflow](docs/GIT_WORKFLOW.md) documentation
- Ask in #webcms-dev Slack channel
- Contact the release manager (Michael Hessling)
