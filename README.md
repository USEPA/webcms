# EPA WebCMS

The United States Environmental Protection Agency's Web Content Management System, built on Drupal 10.6.x.

## Quick Start

```bash
# Clone repository
git clone -b development git@github.com:USEPA/webcms.git
cd webcms/services/drupal

# Start development environment
ddev start

# Complete setup
ddev aws-setup                    # Create local S3 bucket
ddev import-db                    # Import database (place .tar in .ddev/db/)
cp .env.example .env              # Copy environment configuration
ddev composer install
ddev drush deploy -y              # Run deployment workflow
ddev drush user:unblock drupalwebcms-admin
```

Access the site at: <https://epa.ddev.site>

## Documentation

- **[Contributing Guide](CONTRIBUTING.md)** - Complete setup instructions, development workflows, and deployment guide
- **[Git Workflow](docs/GIT_WORKFLOW.md)** - Branching, merging, promotion, and release process
- **[Versioning Guide](VERSIONING.md)** - Approved SemVer release procedure
- **[Deployment Architecture](docs/DEPLOYMENT_ARCHITECTURE.md)** - Two-project artifact promotion and required setup
- **[CI/CD Pipeline](docs/cicd-pipeline.md)** - Pipeline architecture, stages, and variables (configuration: [`.gitlab-ci.yml`](.gitlab-ci.yml))
- **[Deployment Workflow](.gitlab/DEPLOYMENT_WORKFLOW.md)** - Step-by-step deployment process
- **[Pipeline Optimizations](.gitlab/PIPELINE_OPTIMIZATIONS.md)** - Performance optimization details
- **[Security Scanning Troubleshooting](.gitlab/SECURITY_SCANNING_TROUBLESHOOTING.md)** - Root cause, debugging steps, and mitigation for GitLab security template override failures
- **[Drupal Config Sync Workflow](services/drupal/CONFIG_SYNC_WORKFLOW.md)** - Proper module uninstall, config export, Composer update, and deployment-safe workflow
- **[Security Policy](SECURITY.md)** - How to report a vulnerability
- **[License](LICENSE.md)** - MIT License
- **[Terraform Infrastructure](terraform/infrastructure/README.md)** - AWS infrastructure provisioning
- **[Terraform WebCMS](terraform/webcms/README.md)** - Application deployment configuration

## Key Features

- **Deployment Helpers** - Build-context changes require images to be rebuilt; skip-build only reuses existing dev images
- **Rolling Deployments** - ECS rolling updates; availability still depends on health checks and compatible database/config changes
- **Infrastructure as Code** - Complete AWS infrastructure managed via Terraform
- **Automated Testing** - Security scanning with Prisma Cloud and GitLab SAST
- **Multi-Environment** - Separate dev, stage, and production environments

## Development Workflow

### Daily Development
```bash
# Start local environment
cd services/drupal
ddev start

# Develop on a feature branch and merge through the reviewed PR process.
# From the repository root, authorized deployment staff can use the helper:
cd ../..

# After syncing the reviewed development branch, request a full image build
./scripts/push-dev.sh --force-build

# Only to reuse existing image contents, not to deploy new PHP/config/template edits
./scripts/push-dev.sh --skip-build
```

See [CONTRIBUTING.md](CONTRIBUTING.md) for complete development guide.

## Architecture

- **Application build:** Drupal 10.6.22; Dockerfile PHP-FPM/CLI bases pin 8.3.37 (not a claim about the running production version)
- **Theme:** Gesso USWDS (Pattern Lab + USWDS 3.9.0)
- **Infrastructure:** AWS ECS (Fargate), MySQL-compatible RDS/Aurora endpoints, S3 and CloudFront; live resource configuration must be verified separately
- **CI/CD:** GitLab CI/CD with GitHub mirror
- **Containers:** Multi-stage Docker builds with Kaniko (drupal, nginx, drush)
- **IaC:** Terraform for infrastructure and application deployment
- **Multi-site:** English and Spanish sites share the same codebase and infrastructure; each site/language pair is its own ECS service.
- **Authentication:** SimpleSAMLphp service backs production SSO; local development uses the mock IdP in `services/simplesaml/` so contributors can test SAML flows without external access.

### Deployment Pipeline

```
Developer → GitHub (branch) → GitLab Mirror → CI/CD → AWS ECS
```

**Branch to Environment Mapping:**
- `development` → Dev site (automatic deployment)
- `staging` → Stage site (manual trigger, includes security scans)
- GitHub `vMAJOR.MINOR.PATCH` tag → approved release manifest in the GitLab mirror
- Separate `drupalcloudproduction` repository, protected `master` → production using `RELEASE_VERSION`

**Pipeline Stages:**
- Development branch: Build → Deploy → Update (~10-15 min)
- Staging branch: Build → Test → Scan → Deploy → Update (~25-35 min)
- Release tag pipeline: publish the already-approved staging candidate (no rebuild)
- Production project: verify manifest → digest-preserving copy → plan → manual apply → Drush updates

Release publication is opt-in (`RELEASES_ENABLED=false` by default). See the
[setup and rollout requirements](docs/DEPLOYMENT_ARCHITECTURE.md#required-setup-before-activation).
Application `main` is not currently the production deployment trigger.

## Quick Commands

### Local Development

| Command | Description |
|---------|-------------|
| `ddev start` | Start development environment |
| `ddev drush cr` | Clear Drupal cache |
| `ddev drush deploy -y` | Run deployment workflow (updb + cim + cr) |
| `ddev drush cex` | Export configuration |
| `ddev drush cim -y` | Import configuration |
| `ddev drush uli` | Generate one-time login URL |
| `ddev composer phpcs` | Run PHP Code Sniffer |
| `ddev composer phpcbf` | Auto-fix coding standards |
| `ddev composer phpstan` | Run PHPStan static analysis |

### Deployment

|| Command | Description |
||---------|-------------|
|| `./scripts/push-dev.sh` | Auto-detect build need & deploy to dev |
|| `./scripts/push-dev.sh --skip-build` | Force skip build (fast, reuse images) |
|| `./scripts/push-dev.sh --force-build` | Force full build even if not detected |
|| `./scripts/push-dev.sh --skip-build -f` | Force push with skip-build |
|| `./scripts/trigger-pipeline.sh development` | Manually trigger GitLab pipeline |

**Automatic Build Detection:**
By default, `scripts/push-dev.sh` analyzes changed files and automatically determines if a full build is required.

**Rebuild required:** Any change under services/drupal/ (including PHP, Twig,
custom modules, config and Drush commands), Docker build inputs, or relevant CI
configuration. These files are baked into container images.

**Skip-build:** Reuses development-latest contents; it cannot deploy newly edited
application files. Reserve it for deliberate redeployment/maintenance of existing
images or changes that do not affect the application artifact. Use --force-build
when uncertain; the helper's detection is a conservative heuristic, not provenance.

**Manual Override Flags:**
- Use `--skip-build` to force skip when you know images are compatible
- Use `--force-build` to force rebuild (e.g., base image updates)

See [CONTRIBUTING.md](CONTRIBUTING.md#helpful-commands) for complete command reference.

## CI/CD

- **Active System:** GitLab CI (`.gitlab-ci.yml`, `.gitlab/release.yml`, security templates and Teams include); `.gitlab/docker.yml` is an unused child-pipeline template in the current root configuration
- **Deprecated:** Buildkite pipelines (`.buildkite/`) - retained for historical reference only
- **Deployment Pipeline:** GitHub → GitLab Mirror → Docker Build → AWS ECS

### Advanced Pipeline Variables

#### Deploying Dev from the `staging` Branch

By default, pipelines on `staging` build images and deploy only to the stage environment. Use `DEPLOY_TO_DEV=true` when you need the stage build running in dev as well—for example, to reproduce a stage-only bug with dev tooling, keep dev aligned during a stage freeze, or validate infrastructure fixes before reopening `development`.

**Steps:**
1. Open the GitLab pipeline form: `https://gitlab.epa.gov/drupalcloud/drupalclouddeployment/-/pipelines/new`
2. Select the `staging` branch.
3. Add a CI/CD variable:
   - **Key:** `DEPLOY_TO_DEV`
   - **Value:** `true`
4. Click **Run pipeline**, then approve the manual `deploy:dev:apply-en` job when it appears.

**What happens:**
- The `build:drupal:stage` job builds images for both `stage` and `dev` (dev builds are skipped unless `DEPLOY_TO_DEV=true`).
- Stage init/plan jobs run automatically; applies and Drush updates require manual actions. Release mode makes those actions blocking.
- The dev deploy job stays **manual** when triggered from `staging`, so you must click the play button after stage validation.

Notes:
- `DEPLOY_TO_DEV` is ignored on the `development` branch (dev deploys always happen there).
- Use this flow sparingly—every dev deploy from `staging` requires manual approval and will reuse the `staging` branch artifacts.

#### Filtering Deployments by Site

Use `WEBCMS_SITE_FILTER` to selectively deploy to only one site when running pipelines on the `staging` branch. This is useful for debugging site-specific issues (e.g., Spanish site configuration) or deploying emergency fixes to a single environment.

**Steps:**
1. Open the GitLab pipeline form: `https://gitlab.epa.gov/drupalcloud/drupalclouddeployment/-/pipelines/new`
2. Select the `staging` branch.
3. Add a CI/CD variable:
   - **Key:** `WEBCMS_SITE_FILTER`
   - **Value:** `stage` (to deploy only stage) or `dev` (to deploy only dev when combined with `DEPLOY_TO_DEV=true`)
4. Click **Run pipeline**.

**What happens:**
- When `WEBCMS_SITE_FILTER=stage`: Only stage site jobs run (English and Spanish)
- When `WEBCMS_SITE_FILTER=dev` with `DEPLOY_TO_DEV=true`: Only dev site jobs run (English only)
- All other site deployments, security scans, and update jobs are skipped

**Common use cases:**
- **Spanish site hotfix:** Set `WEBCMS_SITE_FILTER=stage` to deploy only to stage Spanish site
- **Emergency stage fix:** Deploy to stage without affecting dev environment
- **Isolated testing:** Test changes on one site before rolling out to both

Notes:
- Leave `WEBCMS_SITE_FILTER` unset for normal deployments to all sites
- This variable is ignored on the `development` branch (dev site always deploys)

## Repository Structure

```
webcms/
├── .gitlab-ci.yml              # CI/CD pipeline configuration
├── .gitlab/                    # Pipeline includes & documentation
├── services/
│   ├── drupal/                 # Main Drupal application
│   │   ├── .ddev/              # DDEV configuration & commands
│   │   ├── config/             # Drupal configuration management
│   │   ├── web/                # Drupal webroot
│   │   │   ├── modules/custom/ # EPA custom modules (26+ modules)
│   │   │   └── themes/         # epa_theme (Gesso USWDS), epa_claro
│   │   ├── composer.json       # PHP dependencies
│   │   └── Dockerfile          # Multi-stage Docker build
│   ├── drush/                  # Drush container for ECS tasks
│   ├── minio/                  # Local S3 emulation
│   └── simplesaml/             # SAML authentication
├── terraform/                  # Infrastructure as code
├── ci/                         # CI automation scripts
└── scripts/                    # Helper scripts
    ├── push-dev.sh             # Deploy to dev helper script
    └── trigger-pipeline.sh     # Manual pipeline trigger
```

### Custom Modules

The application includes 26+ EPA-specific custom modules in `services/drupal/web/modules/custom/`:
- **Core functionality:** epa_core, epa_workflow, epa_web_areas, epa_forms
- **Content features:** epa_clone, epa_content_tracker, epa_metatag, epa_node_export
- **Media/Assets:** epa_media, epa_media_s3fs, epa_s3fs, epa_wysiwyg
- **Search/Navigation:** epa_elasticsearch, epa_breadcrumbs, epa_viewsreference
- **AWS Integration:** epa_cloudfront, epa_cloudwatch, epa_snapshot
- **Authentication:** f1_sso, epa_es_auth
- **Utilities:** epa_alerts, epa_layouts, epa_links, epa_rss

## Configuration Management

**Critical Rule:** Never commit configuration in both code and database simultaneously. Always choose one source of truth.

```bash
# Export configuration after UI changes
ddev drush cex

# Import configuration when pulling changes
ddev drush cim -y
```

### Key Environment Variables

Most runtime configuration lives in `.env` (see `services/drupal/.env.example`). The most important variables are:
- `WEBCMS_SITE` – environment name (`local`, `dev`, `stage`, `prod`) used to load site-specific settings.
- `WEBCMS_LANG` – language code (`en`, `es`) so each ECS service can read the correct configs and secrets.
- `WEBCMS_ENV_STATE` – set to `build` before installing or importing data, and switch to `run` once caches (memcached/Redis) should be enabled.

Copy `.env.example` to `.env` before editing; never commit actual secrets or site-specific values.

## Coding Standards

### PHP/Drupal
- Follow Drupal Coding Standards
- PHP 8.2+ features preferred
- Type hint all parameters and return values
- Run `ddev composer phpcs` before committing
- Auto-fix with `ddev composer phpcbf`

### Theme/Frontend
- BEM naming convention for CSS
- Mobile-first responsive design
- WCAG 2.1 AA accessibility compliance
- ES6+ JavaScript (no `var`)

### Git Workflow
Follow [Conventional Commits](https://www.conventionalcommits.org/):
- `feat:` - New feature
- `fix:` - Bug fix
- `docs:` - Documentation
- `style:` - Formatting
- `refactor:` - Code restructuring
- `chore:` - Maintenance

**Branch Strategy:**
- `main` - Stable release (matches production)
- `staging` - Pre-production (deploys to stage)
- `development` - Active development (deploys to dev)
- `feature/*`, `bugfix/*`, `hotfix/*` - Feature branches

See the [Git Workflow](docs/GIT_WORKFLOW.md) for the full branching, merging,
promotion, hotfix, freeze, and release-tagging process.

## Troubleshooting

### Common Issues

**Elasticsearch Errors:**
```bash
ddev poweroff
docker volume rm ddev-epa-ddev_elasticsearch
ddev start
ddev drush search-api:reindex
```

**Composer Install Fails:**
```bash
rm -rf services/drupal/.ddev/vendor
ddev composer clearcache
ddev composer install
```

**Database Import Timeout:**
```bash
ddev status  # Get MySQL port
mysql -h 127.0.0.1 -P <port> -u db -pdb db < backup.sql
```

**Skip-Build Deployment Fails:**
```bash
# Run full build first to create :development-latest images
./scripts/push-dev.sh
```

See [CONTRIBUTING.md](CONTRIBUTING.md#troubleshooting) for more troubleshooting steps.

## Local Environment URLs
- Main site: <https://epa.ddev.site>
- PhpMyAdmin: <https://epa.ddev.site:8036>
- MailHog: <https://epa.ddev.site:8025>

## Requirements

- DDEV 1.24 or higher
- Docker Desktop
- Git
- Composer
- Node.js >=16 and npm

## Disclaimer

The United States Environmental Protection Agency (EPA) GitHub project code is provided on an "as is" basis and the user assumes responsibility for its use.  EPA has relinquished control of the information and no longer has responsibility to protect the integrity , confidentiality, or availability of the information.  Any reference to specific commercial products, processes, or services by service mark, trademark, manufacturer, or otherwise, does not constitute or imply their endorsement, recommendation or favoring by EPA.  The EPA seal and logo shall not be used in any manner to imply endorsement of any commercial product or activity by EPA or the United States Government.
