# Contributing to EPA WebCMS

Thank you for contributing to the EPA WebCMS project! This guide will help you set up your development environment and understand our development workflows.

Note that a good pull request has the following characteristics:

- The code works, and you are confident that it works. Your job is to deliver code that works.
- The change is small enough to be reviewed efficiently without inflicting too much additional cognitive load on the reviewer. Several small PRs beat one big one, and splitting work into separate, focused commits is straightforward with `git add -p` and an interactive rebase.
- The PR includes additional context to help explain the change. What's the higher-level goal that the change serves? Linking to relevant issues or specifications is useful here.
- A convincing-looking pull request description still has to be accurate. Read and validate your own description before you ask anyone else to read it — it's rude to expect a reviewer to work through text you haven't checked yourself.

Given how easy it is to hand unreviewed code to a reviewer, please include some form of evidence that you've put that extra work in yourself. Notes on how you manually tested it, comments on specific implementation choices, or even screenshots and video of the feature working go a long way toward demonstrating that a reviewer's time will not be wasted digging into the details.

## Table of Contents

- [First-Time Setup](#first-time-setup)
- [Development Environment](#development-environment)
- [Daily Development Workflow](#daily-development-workflow)
- [Deployment Guide](#deployment-guide)
  - [Skip-Build Deployments](#skip-build-deployments)
  - [Full Build Deployments](#full-build-deployments)
- [Git Workflow](#git-workflow)
- [Testing](#testing)
- [Code Standards](#code-standards)
- [Helpful Commands](#helpful-commands)
- [Troubleshooting](#troubleshooting)

---

## First-Time Setup

**Prerequisites:**
- DDEV 1.24 or higher
- Docker Desktop
- Git
- Composer
- Node.js and npm

### Step-by-Step Setup

1. **Clone the repository:**

   ```bash
   git clone -b development git@github.com:USEPA/webcms.git
   cd webcms
   ```

2. **Start DDEV:**

   ```bash
   cd services/drupal
   ddev start
   ```

3. **Create S3 bucket for s3fs:**

   ```bash
   ddev aws-setup
   ```

4. **Obtain the latest database:**
   - Contact Michael Hessling for the latest database dump
   - Place the `.tar` file in `services/drupal/.ddev/db/`

5. **Import the database:**

   ```bash
   ddev import-db
   ```

   > **Note:** For very large dumps, this may timeout. DDEV may continue the import in the background—verify with `docker stats`. If DDEV kills the process, connect a MySQL client directly using the forwarded port from `ddev status`.

6. **Copy environment file:**

   ```bash
   cp .env.example .env
   ```

7. **Install PHP dependencies:**

   ```bash
   ddev composer install
   ```

   > If you encounter errors, delete `services/drupal/.ddev/vendor` and run: `ddev composer clearcache`

8. **Verify the imported database:**

   Confirm the expected database import and configuration are present. Do not run
   drush site:install / drush si after importing an existing site: installation is
   a separate destructive initialization procedure, not a configuration update.
   Apply normal pending updates with drush deploy in the next step.

9. **Run deployment updates:**

    ```bash
    ddev drush deploy -y
    ```

10. **Enable runtime caching:**

    Edit `services/drupal/.env` and change:
    ```
    ENV_STATE=build
    ```
    to:
    ```
    ENV_STATE=run
    ```

11. **Unblock admin user:**

    ```bash
    ddev drush user:unblock drupalwebcms-admin
    ```

12. **Install SSL certificates (first time only):**

    ```bash
    ddev stop --all
    mkcert -install
    ```

    For Firefox users, install `nss`:
    ```bash
    brew install nss
    mkcert -install
    ```

13. **Access the site:**

    Open <https://epa.ddev.site> in your browser.

---

## Development Environment

### Project Structure

```
webcms/
├── .gitlab-ci.yml              # CI/CD pipeline configuration
├── .gitlab/                    # Pipeline includes
│   ├── docker.yml              # Docker build jobs
│   └── teams-notifications.yml # MS Teams alerts
├── services/                   # Application services
│   ├── drupal/                 # Main Drupal codebase
│   │   ├── config/             # Configuration management
│   │   ├── drush/              # Drush commands
│   │   ├── patches/            # Composer patches
│   │   ├── scripts/            # Custom scripts
│   │   ├── web/                # Drupal web root
│   │   │   ├── modules/custom/ # Custom modules
│   │   │   └── themes/custom/  # Custom themes
│   │   ├── composer.json       # PHP dependencies
│   │   └── Dockerfile          # Multi-stage Docker build
│   ├── drush/                  # Drush container
│   ├── minio/                  # Local S3 emulation
│   ├── mysql/                  # Database container
│   └── simplesaml/             # SAML authentication
├── terraform/                  # Infrastructure as code
│   ├── infrastructure/         # AWS infrastructure
│   └── webcms/                 # Application deployment
├── ci/                         # CI automation scripts
└── scripts/                    # Helper scripts
    ├── push-dev.sh             # Deploy to development
    └── trigger-pipeline.sh     # Manual pipeline trigger
```

### Key Technologies

- **Drupal 10** - Content management system
- **PHP >=8.2** - Composer minimum; current application Dockerfile pins PHP 8.3.37
- **Docker** - Containerization
- **DDEV** - Local development environment
- **Terraform** - Infrastructure provisioning
- **GitLab CI/CD** - Continuous integration and deployment
- **AWS ECS** - Container orchestration
- **AWS RDS** - Managed database
- **AWS S3** - File storage

---

## Daily Development Workflow

### 1. Start Your Day

```bash
# Start DDEV (if not already running)
cd services/drupal
ddev start

# Pull latest changes from development branch
git checkout development
git pull origin development

# Create a feature branch
git checkout -b feature/your-feature-name

### 2. Make Your Changes

- **PHP/Module Development:** Edit files in `services/drupal/web/modules/custom/`
- **Theme Development:** Edit files in `services/drupal/web/themes/custom/epa_theme/`
- **Configuration Changes:** Export config with `ddev drush cex`

### 3. Test Locally

```bash
# Clear cache
ddev drush cr

# Run updates
ddev drush updb -y

# Import configuration
ddev drush cim -y

# View site
open https://epa.ddev.site
```

### 4. Commit Your Changes

```bash
# Stage changes
git add .

# Commit with descriptive message
git commit -m "feat: Add new feature description"

# Push to GitHub
git push origin feature/your-feature-name
```

### 5. Deploy to Development Environment

See [Deployment Guide](#deployment-guide) below.

---

## Deployment Guide

The WebCMS uses a **GitHub → GitLab CI/CD → AWS** deployment pipeline. Code is hosted on GitHub but deployed via GitLab CI/CD.

### Deployment Workflow

```
Developer → GitHub (development branch) → GitLab Mirror → CI/CD Pipeline → AWS ECS
```

### Environments

| Branch | Environment | Purpose | Deployment Method |
|--------|-------------|---------|-------------------|
| `development` | Dev site | Active development | Automatic via `scripts/push-dev.sh` |
| `staging` | Stage site | Pre-production testing | Manual trigger |
| Separate production repo master | Production | Approved release bundle | RELEASE_VERSION plus manual applies |

---

## Automatic Build Detection & Skip-Build Deployments

### Automatic Build Detection

From the repository root, scripts/push-dev.sh compares HEAD to origin/development
before pushing. It conservatively requires a full build for services/drupal/,
Docker inputs and CI changes. Use --force-build when unsure. The helper locates
trigger-pipeline.sh beside itself rather than assuming it is in the current directory.

### Full Builds Are Required for Application Changes

The Dockerfile COPYs web/, config/, drush/ and other application inputs into the
images. Changes to custom modules, PHP, Twig, Drupal configuration, Drush commands,
dependencies and build assets therefore require new images. Promoting a tested
existing release is different: it copies those existing immutable images, not new
source edits, and does not rebuild them.

### Skip-Build Deployments

SKIP_BUILD=true is a development-only reuse mechanism: it skips the dev image
build jobs and selects development-latest. It does not synchronize source code
into existing containers, and it cannot deploy newly edited application files.
Use it only for deliberate reuse of existing image contents. Staging release
candidates require full builds and recorded digests; floating dev tags are not
valid release inputs. Timing depends on runners and ECS; no percentage speedup
or successful redeployment is guaranteed merely by skipping a build.

### Commands

Use ./scripts/push-dev.sh --force-build for application edits. Use
./scripts/push-dev.sh --skip-build only for intentional image reuse. These are
push/deployment actions, not local tests; follow protected-branch/review policy.
Alternatively run the pipeline in the GitLab UI after syncing the mirror.

## Full Build Deployments

### Standard Deployment to Development

```bash
# Ensure you're on development branch
git checkout development

# Sync development without assuming main represents production
git pull origin development

# Push to GitHub and trigger full CI/CD pipeline
./scripts/push-dev.sh
```

### What Happens During Full Build

1. **GitHub Push**
   - Code pushed to `development` branch on GitHub
   - scripts/push-dev.sh invokes its sibling pipeline trigger helper

2. **GitLab Mirror Sync**
   - GitLab pulls latest code from GitHub mirror
   - Confirm the target commit appears in the mirror; timing depends on server settings

3. **Build Stage** (~8-12 minutes)
   - Kaniko builds 3 Docker images in parallel:
     - `drupal` - PHP-FPM with Drupal application
     - `nginx` - Web server with Drupal configuration
     - `drush` - CLI tools for database operations
   - Images pushed to AWS ECR
   - Images also pushed to GitLab Container Registry

4. **Deploy Stage** (~2-3 minutes)
   - Terraform initializes and validates configuration
   - Terraform plans ECS service changes
   - Terraform applies changes:
     - Updates ECS task definitions with new image tags
     - Triggers ECS service update
     - ECS performs a rolling deployment; verify health and compatibility

5. **Update Stage** (~1-2 minutes)
   - Drush runs database updates (`drush updb`)
   - Drush imports configuration (`drush cim`)
   - Drush clears caches (`drush cr`)

6. **Monitoring**
   - View pipeline: https://gitlab.epa.gov/drupalcloud/drupalclouddeployment/-/pipelines
   - View logs in GitLab UI
   - Check ECS service: AWS Console → ECS → webcms-preproduction-dev cluster

### Deployment to Stage (Pre-Production)

Stage deployments are triggered from the `staging` branch. The staging pipeline **builds the Docker images** that will also be used for production (build once, deploy many):

```bash
# Merge development into staging
git checkout staging
git pull origin staging
git merge development
git push origin staging

# Sync the GitLab mirror, then start the staging pipeline if needed.
# Approve stage applies/updates; mirror-trigger settings are installation-specific.
```

### Advanced Pipeline Variables

#### WEBCMS_SITE_FILTER - Selective Site Deployment

Use `WEBCMS_SITE_FILTER` to deploy to only one site when triggering pipelines on the `staging` branch. This is particularly useful for:
- **Spanish site fixes:** Deploy changes only to the Spanish stage site without affecting English
- **Emergency hotfixes:** Apply fixes to one environment without triggering unnecessary builds/deploys
- **Testing isolation:** Validate changes on a single site before full rollout

**Usage:**

1. Navigate to: https://gitlab.epa.gov/drupalcloud/drupalclouddeployment/-/pipelines/new
2. Select branch: `staging`
3. Click "Add variable"
   - Key: `WEBCMS_SITE_FILTER`
   - Value: `stage` (for stage site only) or `dev` (for dev site only when combined with `DEPLOY_TO_DEV=true`)
4. Click "Run pipeline"

**Behavior:**
- `WEBCMS_SITE_FILTER=stage` - Only stage site jobs execute (both English and Spanish)
- `WEBCMS_SITE_FILTER=dev` - Only dev site jobs execute (when `DEPLOY_TO_DEV=true` is also set)
- Unset (default) - All sites deploy normally

**Example: Spanish Stage Site Hotfix**
```bash
# 1. Make fix and push to staging branch
git checkout staging
# ... make changes ...
git push origin staging

# 2. Trigger pipeline with filter via GitLab UI
# Set WEBCMS_SITE_FILTER=stage
# Only stage-en and stage-es jobs will run
```

**Note:** This variable is ignored on the `development` branch - dev site always deploys there.

#### DEPLOY_TO_DEV - Deploy to Dev from Staging Branch

See [README.md Advanced Pipeline Variables](README.md#advanced-pipeline-variables) for full documentation on `DEPLOY_TO_DEV`.

---

## Git Workflow

Application source and release tags live on GitHub; GitLab drupalclouddeployment
mirrors them for builds and dev/stage deployments. Production configuration lives
in the independent drupalcloudproduction GitLab repository.

1. Branch from development with the ticket key and open a reviewed PR back there.
2. Follow the local code/configuration checks in this guide; use Conventional
   Commits and meaningful PR descriptions.
3. EPA staff promote development -> staging through a PR. Complete both language
   deployments/updates, security review and QA before candidate approval.
4. The release manager tags the exact approved candidate in GitHub using stable
   SemVer. The mirrored tag pipeline publishes its immutable release manifest.
5. Production operators run the separate project's protected master pipeline with
   RELEASE_VERSION, review digest-pinned Terraform plans and approve applies.

Application main is not currently the production trigger. Hotfixes start from the
actual deployed release SHA and require their own staging-approved candidate.
No tags are created only in the mirror. This change does not automate version
selection, GitHub release notes or production approval.

See [Git Workflow](docs/GIT_WORKFLOW.md), [Versioning](VERSIONING.md) and
[Deployment Architecture](docs/DEPLOYMENT_ARCHITECTURE.md) for authoritative
branch, release, setup and migration details.

### Commit Message Convention

Follow [Conventional Commits](https://www.conventionalcommits.org/):

```
<type>(<scope>): <subject>

<body>

<footer>
```

Common types: `feat`, `fix`, `docs`, `style`, `refactor`, `perf`, `test`, `chore`.

Examples:
```bash
git commit -m "feat(workflow): add approval step for content editors"
git commit -m "fix(theme): correct responsive menu breakpoint"
git commit -m "docs: update deployment guide with skip-build instructions"
```

---

## Testing

### Local Testing

```bash
# Clear cache
ddev drush cr

# Run database updates
ddev drush updb -y

# Import configuration
ddev drush cim -y

# Check status
ddev drush status

# Run cron
ddev drush cron

# Rebuild cache
ddev drush rebuild
```

### Code Quality Checks

```bash
# PHP CodeSniffer
ddev composer phpcs

# PHP CodeSniffer auto-fix
ddev composer phpcbf

# PHPStan static analysis
ddev composer phpstan

# Run all checks
ddev composer check
```

### Testing in Dev Environment

After deploying to dev environment:

1. **Verify Deployment:**
   - Check GitLab pipeline completed successfully
   - Verify ECS service updated in AWS Console

2. **Smoke Test:**
   - Access dev site URL
   - Login as admin
   - Create/edit/delete content
   - Test key workflows

3. **Configuration Verification:**
   ```bash
   # SSH into ECS task (via AWS Console or ECS Exec)
   drush status
   drush config:status
   ```

---

## Code Standards

### PHP Standards

- Follow [Drupal Coding Standards](https://www.drupal.org/docs/develop/standards)
- Keep PHP code compatible with the declared Composer requirement (>=8.2)
- Type hint all parameters and return values
- Document all public methods with PHPDoc

### CSS/SCSS Standards

- Follow BEM naming convention
- Use design tokens from theme configuration
- Mobile-first responsive design
- Accessibility: WCAG 2.1 AA compliance

### JavaScript Standards

- ES6+ syntax
- Use `const` and `let` (no `var`)
- Drupal behaviors for initialization
- Document complex functions

### Configuration Management

- **Always export configuration after changes:**
  ```bash
  ddev drush cex
  ```
- **When removing a module, uninstall it in Drupal before touching Composer or deleting code**
  - Uninstall the module first, then export config, then update Composer or remove the custom code.
  - Never remove a module from `composer.json` alone and assume deployment will sort it out.
  - See [Drupal Config Sync Workflow](services/drupal/CONFIG_SYNC_WORKFLOW.md) for the full sequence.

- **Never edit `core.extension.yml` by hand**
  - Let Drupal update active config through uninstall/install operations, then export with `ddev drush cex`.

- **Never commit configuration in code and database simultaneously**
- **Test configuration imports in clean environment**

### Security Best Practices

- Never commit secrets or credentials
- Use environment variables for sensitive data
- Sanitize all user input
- Follow [Drupal Security Best Practices](https://www.drupal.org/docs/security-in-drupal)

---

## Helpful Commands

### DDEV Commands

| Command | Description |
|---------|-------------|
| `ddev start` | Start the development environment |
| `ddev stop` | Stop the development environment |
| `ddev restart` | Restart all containers |
| `ddev ssh` | SSH into the web container |
| `ddev describe` | Show project details and URLs |
| `ddev logs` | View container logs |
| `ddev import-db` | Import a database dump |
| `ddev export-db` | Export database with timestamp |
| `ddev phpmyadmin` | Open PhpMyAdmin in browser |
| `ddev aws-setup` | Configure local S3 emulation |

### Drush Commands

| Command | Description |
|---------|-------------|
| `ddev drush cr` | Clear all caches |
| `ddev drush updb -y` | Run database updates |
| `ddev drush cim -y` | Import configuration |
| `ddev drush cex` | Export configuration |
| `ddev drush deploy -y` | Run deployment workflow (updb + cim + cr) |
| `ddev drush status` | Show Drupal status |
| `ddev drush uli` | Generate one-time login link |
| `ddev drush user:unblock <username>` | Unblock a user account |
| `ddev drush sqlq "SELECT * FROM users"` | Run SQL query |

### Composer Commands

| Command | Description |
|---------|-------------|
| `ddev composer install` | Install PHP dependencies |
| `ddev composer update` | Update PHP dependencies |
| `ddev composer require <package>` | Add new dependency |
| `ddev composer remove <package>` | Remove dependency |
| `ddev composer clearcache` | Clear Composer cache |

### Deployment Commands

|| Command | Description |
||---------|-------------|
|| `./scripts/push-dev.sh` | Auto-detect build need & deploy to dev |
|| `./scripts/push-dev.sh --skip-build` | Force skip build (fast, reuse images) |
|| `./scripts/push-dev.sh --force-build` | Force full build even if not detected |
|| `./scripts/push-dev.sh -f` | Force push with auto-detection |
|| `./scripts/push-dev.sh --skip-build -f` | Force push with skip-build |
|| `./scripts/trigger-pipeline.sh development` | Manually trigger GitLab pipeline |

---

## Troubleshooting

### Common Issues

#### Elasticsearch Errors

If you encounter Elasticsearch errors:

```bash
ddev poweroff
docker volume rm ddev-epa-ddev_elasticsearch
ddev start
```

Then re-index content:
```bash
ddev drush search-api:reindex
ddev drush search-api:index
```

#### Composer Install Errors

If `ddev composer install` fails:

```bash
# Delete vendor directory and clear cache
rm -rf services/drupal/.ddev/vendor
ddev composer clearcache
ddev composer install
```

#### Database Import Timeout

For large database imports that timeout:

1. Check if import is running in background: `docker stats`
2. If process was killed, connect MySQL client directly:
   ```bash
   # Get MySQL port
   ddev status
   
   # Connect directly (use port from status)
   mysql -h 127.0.0.1 -P <port> -u db -pdb db < backup.sql
   ```

#### SSL Certificate Warnings

Install mkcert certificates:

```bash
ddev stop --all
mkcert -install
ddev start
```

For Firefox users:
```bash
brew install nss
mkcert -install
ddev start
```

#### Deployment Failed: "Image not found"

**Problem:** Skip-build deployment fails with "image not found" error.

**Cause:** No `:development-latest` image exists yet.

**Solution:** Run a full build first:
```bash
./scripts/push-dev.sh  # Without --skip-build
```

#### Changes Not Visible After Deployment

**Problem:** Deployed successfully but changes aren't visible on dev site.

**Possible causes:**
1. Browser cache - Hard refresh (Ctrl+Shift+R)
2. Drupal cache - Run Drush update job manually in GitLab
3. Wrong image deployed - Check ECS task definition in AWS Console

**Solution:**
```bash
# SSH into ECS container and verify
drush cr
drush status
```

#### GitLab Pipeline Fails to Trigger

**Problem:** `scripts/scripts/push-dev.sh` completes but pipeline doesn't start.

**Causes:**
1. GitLab token expired or invalid
2. GitHub → GitLab mirror not syncing
3. GitLab project path changed

**Solution:**
```bash
# 1. Verify token exists
echo $GITLAB_TOKEN

# 2. Create new token if needed
# https://gitlab.epa.gov/-/user_settings/personal_access_tokens
# Required scope: "api"

# 3. Set token
export GITLAB_TOKEN="your-token-here"

# 4. Manually trigger mirror sync in GitLab UI
# https://gitlab.epa.gov/drupalcloud/drupalclouddeployment/-/settings/repository
# Click "Update now" next to GitHub mirror
```

#### Memory Limit Errors

If you encounter PHP memory limit errors:

```bash
# Increase PHP memory limit in .ddev/config.yaml
# Add or modify:
php_version: "8.1"
webserver_type: nginx-fpm
php_memory_limit: "512M"

# Restart DDEV
ddev restart
```

### Getting Help

- **Slack:** #webcms-dev channel
- **Email:** webcms-team@epa.gov
- **Issue tracking (Jira):** WebCMS work is tracked in Jira under the **`WEBCMS`** project — `https://jira.epa.gov/browse/WEBCMS`. This is the system of record for bugs and features; branches, commits, and PRs reference the WEBCMS key.
- **Deployment pipeline issues (GitLab):** https://gitlab.epa.gov/drupalcloud/drupalclouddeployment/-/issues
- **Documentation:** See the [`docs/`](docs/) directory and the [Additional Resources](#additional-resources) below

---

## Additional Resources

**Project documentation**

- [Git Workflow](docs/GIT_WORKFLOW.md) — branching, merging, promotion, and release process
- [CI/CD Pipeline](docs/cicd-pipeline.md) — pipeline architecture, stages, and variables
- [Deployment Workflow](.gitlab/DEPLOYMENT_WORKFLOW.md) — step-by-step manual deployment
- [Pipeline Optimizations](.gitlab/PIPELINE_OPTIMIZATIONS.md) — dev vs. stage performance tuning
- [Security Scanning Troubleshooting](.gitlab/SECURITY_SCANNING_TROUBLESHOOTING.md) — GitLab security template gotchas
- [Config Sync Workflow](services/drupal/CONFIG_SYNC_WORKFLOW.md) — safe module add/remove and config export
- [Teams Notifications](.gitlab/TEAMS_NOTIFICATIONS.md) — pipeline notification setup
- [Terraform Infrastructure](terraform/infrastructure/README.md)
- [Terraform WebCMS Deployment](terraform/webcms/README.md)
- [Docker Build Configuration](.gitlab/docker.yml)
- [Security Policy](SECURITY.md) — reporting vulnerabilities

**External documentation**

- [Drupal Documentation](https://www.drupal.org/docs)
- [DDEV Documentation](https://ddev.readthedocs.io/)
- [Conventional Commits](https://www.conventionalcommits.org/)

---

## License

This project is released under the MIT License; see [`LICENSE.md`](LICENSE.md).
The bundled Drupal application code carries its own GNU General Public License v2
(or later); see [`services/drupal/LICENSE`](services/drupal/LICENSE). As a work
of the United States Government, EPA-authored content is generally not subject to
domestic copyright protection (see the [Disclaimer](#disclaimer) below).

## Disclaimer

The United States Environmental Protection Agency (EPA) GitHub project code is provided on an "as is" basis and the user assumes responsibility for its use. EPA has relinquished control of the information and no longer has responsibility to protect the integrity, confidentiality, or availability of the information. Any reference to specific commercial products, processes, or services by service mark, trademark, manufacturer, or otherwise, does not constitute or imply their endorsement, recommendation or favoring by EPA. The EPA seal and logo shall not be used in any manner to imply endorsement of any commercial product or activity by EPA or the United States Government.
