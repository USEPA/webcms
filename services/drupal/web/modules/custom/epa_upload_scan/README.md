# EPA Upload Scan

I built this module so WebCMS can apply one upload policy across managed
file fields. I use **drupal/clamav ^2.1** for scanning. The module works
independently of EPA Visualizations.

I replace the contrib validation subscriber and call its scanner service
once per incoming validation.
New incoming files must pass their existing field validators, an explicit
clean ClamAV result, fresh signatures, bounded admission and digest checks.
An unavailable, disabled or permissively configured scanner blocks uploads.
Existing file references are not rescanned when editing content.

## Provision before enabling

Install the Composer dependency and provision an isolated ClamAV daemon with
automatic signature updates. Do not expose the unauthenticated ClamAV TCP port
publicly. Use a Unix socket or a private container network. Run the daemon in
UTC because its version response omits the signature timestamp's time zone.
Use daemon mode, enabled scanning, blocked unchecked files and quiet logging
in `clamav.settings`. Executable mode is intentionally refused.

Set the application ceiling explicitly in server-owned settings.php:

```php
$settings['epa_upload_scan'] = [
  'maximum_bytes' => 128 * 1024 * 1024,
  'signature_max_age_hours' => 48,
  'max_concurrent_scans' => 2,
];
```

This is an example ceiling for model qualification. Inventory production
upload sizes before choosing the sitewide ceiling. Existing EPA web/PHP
configuration allows much larger uploads; this module does not change it.
An absent ceiling blocks uploads rather than silently reducing coverage.
Align PHP upload/POST limits and daemon StreamMaxLength, MaxFileSize and
MaxScanSize with that ceiling. Enable AlertExceedsMax and encrypted-container
alerts; bound archive expansion, file counts, recursion and scan time. Test
files near those limits: a daemon may otherwise skip bytes and report clean.

Files are copied to random, mode-0600 local PHP temporary files, made read-only
for scanning, then removed in finally. The scan uses the actual byte count.
The source path is reopened and checked against the scanned digest before
core stores the upload. This works before core moves files to S3-backed
public/private storage; it does not rely on a local private:// rename.
Processes terminated before finally can leave quarantine orphans: configure
the host's private PHP temporary-directory cleanup policy.

Enable only after successful readiness and clean/EICAR/outage/limit tests.
Enabling changes validation globally for new managed uploads. No existing
database, attachment, field limit, allowed extension or role is rewritten.
There is no scanning bypass permission. Only trusted site administrators
should receive contrib's `administer clamav`; editors, authors and model
reviewers do not need it. Administrator roles already have that permission
through Drupal's administrator flag, so no extra grant is necessary.

## Coverage and other uses

`drush epa-upload-scan:audit` reports readiness, the actual subscriber, active
file/image field policies, relevant enabled modules and scanner-admin roles.
It prints no uploaded filenames, contents, owner details or credentials.

The existing site has nine file/image fields: documents, audio, transcripts,
images, banners, Other downloads, paragraph images and author photographs.
Standard Media Library, Entity Browser and managed Webform uploads use
Drupal file validation before storage. REST/JSON:API uploads also use this
path when enabled. They are useful deployment targets alongside STL/OBJ
uploads; acceptance still requires exercising each enabled UI/API ingress.

This event is not a guarantee that every filesystem write was scanned.
Webform signatures, remote-video thumbnail fetching, generated exports,
imports and direct repository/filesystem writes need separate classification
and integration. Production Webform configuration is ignored by source sync,
so a fresh local database cannot establish production Webform coverage.
Media replacement must be tested; it may overwrite an existing URI after
validating a new file. Scientific model revisions must use new file objects.
Do not add a global repository interception that breaks legitimate generated
files while still missing direct filesystem writes.

## Qualification limits

Contrib 2.1.0's daemon adapters do not implement their own hard overall
deadline or verify the transmitted byte count. EPA verifies the input size
and digest around the call, but daemon and transport failure tests remain
required. These are candidates for upstream improvements rather than a second
EPA scanner implementation. Do not claim that the module is production
qualified until real daemon, S3 and site-ingress tests pass.

Module source does not store executable code in database fields. Antivirus
does not replace file-format/geometry validation, authorization, review or
Section 508 testing.

## Integration test

On an isolated DDEV site with this module enabled and `clamav.settings`
pointing to a reachable fresh daemon, run
`ddev drush php:script web/modules/custom/epa_upload_scan/tests/integration.php`.
The script simulates policy failures with in-memory overrides and leaves
stored scanner configuration unchanged. It creates no file entities or content. It tests the real engine
and Drupal event path; it does not qualify browser transport, S3 persistence
or large-file/expanded-archive boundaries.

## Maintainer

Jeremy Michael Cerda

- Primary: <jmcerda@wilkesliberty.com>
- EPA: <cerda.jeremy@epa.gov>

## How I verify coverage

I run `drush epa-upload-scan:audit` on each target and keep its output private.
I check active Webforms including nested standard file elements and signatures.
Custom elements and generated signatures need separate inspection. The inventory
reads definitions only. It never inspects submissions or certifies a scan.

On a disposable replica I send clean and EICAR test files through each enabled
upload widget, Webform, API and media replacement path. I check that rejected
replacements leave the previous digest intact and create no public object.
I repeat with the daemon offline. For imports, thumbnails, generated signatures
and direct repository writes I trace where bytes first enter storage. I require
untrusted inputs to pass the policy in local temporary storage before promotion.
I record the route, owner, verdict and storage result for each path and keep
unverified paths out of any claim of sitewide coverage.
