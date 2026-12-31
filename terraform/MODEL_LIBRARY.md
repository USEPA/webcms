# Provision the WebCMS model library

The library uses the existing uploads bucket and task role for each site
and language. Choose a private ClamAV service before enabling imports.
With no model settings, Terraform creates no resources for the library
and leaves task definitions unchanged.

## Check storage and scanning

- **Storage.** The [uploads bucket](infrastructure/s3.tf) uses encryption
  and versioning. Its anonymous read policy covers `files/` and `archive/`.
  Keep `models-3d-scenes/` private, outside both paths. The site's
  [task role](infrastructure/drupal_iam_task.tf) already allows the
  required object reads, writes and deletes. No additional bucket,
  credentials, file system or mount is required. Review any extra grants,
  signed URL rules and replication destinations before enabling scenes.
  Confirm that backups cover the scene prefix and test restoring it with
  the matching database. Account for S3 requests, stored versions,
  replication and transfer when estimating costs.
- **Scanner.** The name must resolve to private IPv4 addresses in the RFC
  1918 ranges from both Drupal and Drush. Restrict ingress to trusted clients
  and check egress from the Drupal security group. The [ClamAV TCP
  protocol](https://docs.clamav.net/manual/Usage/Scanning.html) has no built-in
  authentication or encryption. Use an approved protected network. Do not
  expose the port publicly. Confirm UTC signature dates, updates, capacity
  and the [scan limits](../services/drupal/MODEL_LIBRARY.md#before-enabling-scenes).
  Only scene imports add upload checks in this configuration.

## Provision a scanner only if needed

Skip this section if an approved private scanner is available. The shared
[infrastructure](infrastructure/) and [application](webcms/) modules have
separate Terraform states. Set the inputs in the corresponding scoped GitLab
`TERRAFORM_TFVARS` files. Keep account settings and model files outside Git.

The [pipeline](../.gitlab-ci.yml) runs shared preproduction infrastructure
from the staging branch. A development application deployment does not
provision it. Confirm the protected environment approval rules with the
platform owner before starting a pipeline. The shared apply job does not
specify a manual pause. Review the full plan for unrelated changes first.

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

Set `model_libraries` in the site's **webcms** variables. Omit sites that
do not use the library. For an existing scanner, replace the example DNS
name and port with the approved values.

```hcl
model_libraries = {
  dev-en = {
    scanner = { hostname = "scanner.example.internal", port = 3310 }
  }
}
```

For a scanner provisioned by the shared infrastructure module, use the
environment's Systems Manager binding instead.

```hcl
model_libraries = { dev-en = { scanner = null } }
```

The deployment role needs read access to
`/webcms/<environment>/model-library/scanner` for this option. A missing
parameter stops the plan. Neither option changes how the site receives
its uploads bucket and region.

Review the application plan. Both Drupal and Drush should receive the same
three library settings. Nginx needs no changes. Use a full image build.
Confirm that both task revisions match the build before starting the update.
The [Drush preflight](../services/drupal/scripts/ecs/check-model-library.php)
writes a disposable object, verifies the stored bytes, requires an anonymous
read to return HTTP 403 and deletes the probe. It also checks the signature
date of each scanner address before changing maintenance state. A failed
check halts the update. It cannot undo an ECS rollout already in progress.

Follow the [WebCMS acceptance checks](../services/drupal/MODEL_LIBRARY.md#deployment)
before approving content. Verify a scene saved on one task opens on another.
Test a cold import, concurrent imports and scanner failure on an isolated
site. Confirm ordinary uploads still work.

## Rollback

Keep the site binding in place during ordinary updates. Removing it before
a configuration import can uninstall the scene library. To suspend publication,
withdraw the Media items. To roll back a deployment, pause writes and restore
the matching application revision, variables, database and files together.
Keep the scene prefix and backups. Retire a shared scanner only after every
client has migrated. See the [withdrawal steps](../services/drupal/MODEL_LIBRARY.md#withdrawal-and-rollback).

## Local verification

Use a clean checkout without backend files or site variables. In each module
directory run `terraform init -backend=false` and `terraform validate`.
Use Terraform 1.7 or newer for `terraform test`. The tests use mock providers.
Install the locked Composer dependencies in `services/drupal` and use
PHP 8.3. From the repository root, run `node --test ci/model-library.test.js`.
The AWS SDK and scanner tests use loopback services. Confirm account
permissions, connectivity and scanner throughput in the target environment.
