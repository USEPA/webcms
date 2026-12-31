# Provision the WebCMS model library

The library uses the existing uploads bucket and task role for each site
and language. Choose one import policy per site and language.
With no model settings, Terraform creates no resources for the library
and leaves task definitions unchanged.

| Import policy | When to use it | Additional service |
| --- | --- | --- |
| Independently reviewed archives | A fixed collection of ZIPs reviewed before delivery | None in WebCMS |
| Existing scanner | Editors need to upload new, previously unseen archives | An approved private ClamAV endpoint |
| Shared scanner | Editors need live scans and no suitable endpoint exists | A private ClamAV service for the environment |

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
- **Live scanning only.** The scanner hostname must resolve to private
  IPv4 addresses in the RFC 1918 ranges from both Drupal and Drush.
  Restrict ingress to trusted clients and check egress from the Drupal
  security group. The [ClamAV TCP protocol](https://docs.clamav.net/manual/Usage/Scanning.html)
  has no built-in authentication or encryption. Use an approved private
  network and keep the port closed to public traffic. Check capacity,
  signature updates, UTC dates and the
  [scan limits](../services/drupal/MODEL_LIBRARY.md#before-enabling-scenes).
  Only scene imports add upload checks in this configuration.

## Independently reviewed archives

Use this option only when the site accepts an independent malware review.
It avoids a continuously running scanner for a small, fixed collection.
The reviewer scans the exact ZIP and every member outside WebCMS. Retain
the clean report in the approved review system. A checksum alone cannot
establish that a file was scanned.

In the site's scoped **webcms** `TERRAFORM_TFVARS`, set
`model_library_approvals` to a map of site-language keys to review lists.
For example, under `dev-en`, provide one record for the original archive
and another for any separately reviewed supplement. Use one to 16 distinct
archives per key and supply these fields for each record.

| Field | Value |
| --- | --- |
| `sha256` | The 64 lowercase hexadecimal characters of the exact ZIP digest. |
| `scanned_at` | Time the scan completed, in whole UTC seconds since the Unix epoch. |
| `expires_at` | Future expiry in the same units, at most 90 days after the scan. |
| `verdict` | `clean` after successful review of the archive and its contents. |
| `reviewer` | A nonsecret reviewer reference. |
| `evidence` | A nonsecret reference to the retained scan report. |

Use 1–120 printable ASCII characters for each reference, without leading
or trailing spaces. Keep review records, archives and hashes out of Git.
Terraform state and ECS task definitions contain these values. Restrict
access and never include credentials, personal details or signed links.

Omit the same key from `model_libraries`. Listing it twice fails the plan.
Leave `model_scanner` unset unless another site needs the shared service.
Terraform passes the list as `WEBCMS_MODEL_APPROVALS` to Drupal and Drush.
One invalid or expired record blocks the whole list during deployment
and import. There is no fallback to a scanner. Review changed ZIPs again,
including repackaged files.
Schedule renewals before expiry and roll out revised settings to all tasks.
To withdraw published content, follow the [withdrawal steps](../services/drupal/MODEL_LIBRARY.md#withdrawal-and-rollback).

## Provision a scanner only if needed

Skip this section for reviewed archives or an existing scanner. The shared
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

## Connect a live scanner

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

## Verify the deployment

Review the application plan. Both Drupal and Drush should receive the same
library settings. Nginx needs no changes. Use a full image build.
Confirm that both task revisions match the build before starting the update.
The [Drush preflight](../services/drupal/scripts/ecs/check-model-library.php)
writes a disposable object, verifies the stored bytes, requires an anonymous
read to return HTTP 403 and deletes the probe. Before changing maintenance
state it also validates the review list or, for live scanning, checks the
signature date of each scanner address. A failed check halts the update.
It cannot undo an ECS rollout already in progress.

Follow the [WebCMS acceptance checks](../services/drupal/MODEL_LIBRARY.md#deployment)
before approving content. Verify a scene saved on one task opens on another.
Test a cold import and concurrent imports on an isolated site. Confirm an
unapproved archive or a scanner outage blocks the relevant import while
ordinary uploads still work.

## Rollback

Keep the site binding in place during ordinary updates. Renew expiring
reviews before deployment. Removing the site from both maps before a
configuration import can uninstall the scene library. To suspend publication,
withdraw the Media items. To roll back a deployment, pause writes and restore
the matching application revision, variables, database and files together.
Keep the scene prefix and backups. Retire a shared scanner only after every
client has migrated. See the [withdrawal steps](../services/drupal/MODEL_LIBRARY.md#withdrawal-and-rollback).

## Local verification

Use a clean checkout without backend files or site variables. In each module
directory run `terraform init -backend=false` and `terraform validate`.
Use Terraform 1.7 or newer for `terraform test`. The tests use mock providers.
Install the locked Composer dependencies in `services/drupal` and use
PHP 8.3 with PDO MySQL. From the repository root, run `node --test ci/model-library.test.js`.
The AWS SDK and scanner tests use loopback services. Confirm account
permissions, connectivity and scanner throughput in the target environment.
