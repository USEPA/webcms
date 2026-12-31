# Provision the WebCMS model library

Start by asking the platform team which private storage and scanning services
the site can use. Make those decisions independently. With no model settings,
Terraform creates no resources for the library and leaves the application
tasks unchanged. Installing the packages alone does not enable imports.

| Available service | What to configure |
| --- | --- |
| Approved EFS file system and dedicated access point | Supply both IDs in the site settings. |
| No suitable storage | Request a new file system for the site and language in the infrastructure settings. |
| Approved private ClamAV service | Supply its private DNS name and TCP port in the site settings. |
| No suitable scanner | Request one private scanner for the environment in the infrastructure settings. |

The library needs a shared file system with normal file locking, pathname
and rename operations. Keep the existing S3 backend for ordinary files.
The scanner receives streams and has no need to mount the model library.

## Check existing services first

- **Storage.** Confirm encryption, backups, private mount targets in each
  task availability zone and TCP 2049 access from the Drupal security group.
  Use a separate access point and directory per site and language. Require
  TLS and authorize only the site's ECS task role to mount and write through
  that access point. Review any independent IAM grants. Use UID and GID 82
  and permissions 0700 for the directory.
- **Scanner.** The name must resolve to private IPv4 addresses in the RFC
  1918 ranges from both Drupal and Drush. Restrict ingress to trusted clients
  and check egress from the Drupal security group. The [ClamAV TCP
  protocol](https://docs.clamav.net/manual/Usage/Scanning.html) has no built-in
  authentication or encryption. Use an approved protected network. Do not
  expose the port publicly. Confirm UTC signature dates, updates, capacity
  and the [scan limits](../services/drupal/MODEL_LIBRARY.md#before-enabling-scenes).
  Only scene imports add upload checks in this configuration.

## Provision only missing services

Skip this section when both services already exist. The shared
[infrastructure](infrastructure/) and [application](webcms/) modules have
separate Terraform states. Set the inputs in the corresponding scoped GitLab
`TERRAFORM_TFVARS` files. Keep account settings and model files outside Git.

The [pipeline](../.gitlab-ci.yml) runs shared preproduction infrastructure
from the staging branch. A development application deployment does not
provision it. Confirm the protected environment approval rules with the
platform owner before starting a pipeline. The shared apply job does not
specify a manual pause. Review the full plan for unrelated changes first.

For a new [storage volume](infrastructure/model_storage.tf), set only the
required keys from the infrastructure module's sites and languages.

```hcl
model_storage_sites = ["dev-en"]
```

Terraform creates an encrypted regional EFS file system with automatic
backups, an access point and private mount targets. The tasks use an IAM-authorized TLS
mount. Keep each key in this list for as long as the
data must be retained. Terraform blocks destruction of a managed file system
while the resource definition remains in place. Verify retention and a test
restore against the site's backup policy.

For a new [scanner](infrastructure/model_scanner.tf), specify an approved
private ECR repository in the same account and region. Replace the example
digest with the image's actual SHA-256 digest. Leave this variable unset if
an existing scanner meets the requirements.

```hcl
model_scanner = "approved/clamav@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
```

The shared service uses the existing ECS cluster, private subnets and HTTPS
egress. It requires VPC DNS, an available `webcms-<environment>.internal`
namespace and an approved route to ECR, CloudWatch Logs and signature updates.
It creates no NAT gateway, public IP address or load balancer. Only the
environment's Drupal security group can reach port 3310. Confirm that all
members of that group are trusted scanner clients.

The Linux x86-64 image must start clamd on TCP 3310, include current
definitions, run freshclam with a working reload mechanism and support
`clamdscan --ping=1` locally. Set `StreamMaxLength` and `MaxFileSize` to at
least 96 MiB. Allow headroom beyond 160 MiB in `MaxScanSize`, turn on
`AlertExceedsMax` and test two concurrent imports. Monitor signature age,
update failures, free space, queue depth and memory during reload. The ECS
health check tests responsiveness. The deployment check also verifies
signature freshness.

Test the health command inside the approved image. A TCP listener alone
may accept remote scans while the local client fails to find the daemon.
One option is a private Unix socket alongside the TCP listener. Both local
processes must have permission to use it. The following settings illustrate
the socket and size limits for an image with an existing update process.

```text
TCPSocket 3310
LocalSocket /tmp/clamd.sock
LocalSocketMode 600
StreamMaxLength 112M
MaxFileSize 112M
MaxScanSize 256M
AlertExceedsMax yes
```

One task with 1 vCPU and 4 GiB of memory serves the environment by default.
Measure the largest expected uploads together against the 60-second scan
budget. If there is little headroom, test `model_scanner_cpu = 2048` for
2 vCPUs before adding another task. Use `model_scanner_replicas = 2`
if availability requirements justify twice the compute cost. A single task
can interrupt new imports during an outage. Check ongoing Fargate, private
DNS, monitoring, network, storage and backup charges with the account owner.

## Connect the site

Set `model_libraries` in the site's **webcms** variables. This example reuses
both services. Replace the example identifiers and hostname. An omitted
site key leaves a new site disabled.

```hcl
model_libraries = {
  dev-en = {
    storage = {
      file_system_id  = "fs-0123456789abcdef0"
      access_point_id = "fsap-0123456789abcdef0"
    }
    scanner = { hostname = "scanner.example.internal", port = 3310 }
  }
}
```

Set only the binding that the shared module provisions to `null`. For
example, keep the scanner hostname and use `storage = null` to reuse the
scanner with new storage. With both services provisioned, use the following.

```hcl
model_libraries = { dev-en = { storage = null, scanner = null } }
```

A null binding reads the corresponding Systems Manager parameter. A missing
parameter stops the plan. Grant the deployment role read access to the
applicable paths.

- `/webcms/<environment>/<site>/<language>/model-library/storage`
- `/webcms/<environment>/model-library/scanner`

Review the application plan for the intended site. Both Drupal and Drush
need the same volume at `/mnt/webcms-models` and the same four library
settings. Nginx needs neither. Use a full image build. Confirm both task
revisions match the build before starting the update. The Drush task checks
the mount, writes and removes a probe file, and checks the signature date of
each scanner address before changing maintenance state. A failed check halts
the update. It cannot undo an ECS rollout that has already started.

Follow the [WebCMS acceptance checks](../services/drupal/MODEL_LIBRARY.md#deployment)
before approving content. Verify a scene saved on one task opens on another.
Test a cold import, concurrent imports and scanner failure on an isolated
site. Confirm ordinary uploads still work.

## Rollback

Keep the site binding in place during ordinary updates. Removing it before
a configuration import can uninstall the scene library. To suspend publication,
withdraw the Media items. To roll back a deployment, pause writes and restore
the matching application revision, variables, database and files together.
Keep the storage keys and backups. Retire a shared scanner only after every
client has migrated. See the [withdrawal steps](../services/drupal/MODEL_LIBRARY.md#withdrawal-and-rollback).

## Local verification

Use a clean checkout without backend files or site variables. In each module
directory run `terraform init -backend=false` and `terraform validate`.
Use Terraform 1.7 or newer for `terraform test`. The tests use mock providers.
From the repository root, run `node --test ci/model-library.test.js` with
PHP 8.3 available. These checks leave account permissions, connectivity and
scanner throughput for the target environment.
