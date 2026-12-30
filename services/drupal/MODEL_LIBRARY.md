# Maps and the 3D model library

The default deployment enables [ArcGIS](https://www.drupal.org/project/arcgis),
[3D Models](https://www.drupal.org/project/models_3d),
[Visualizations](https://www.drupal.org/project/visualizations) and
[Content Doctor](https://www.drupal.org/project/content_doctor). Site builders
can place the approved map on a Basic page under **Layout → Add block → Maps →
ArcGIS map or scene**. Add a text alternative and keep loading on request.

The [model library configuration split](config/sync/config_split.config_split.model_library.yml)
is off by default. It adds [3D Model Scenes][scenes], [3D Anatomy][anatomy],
[Upload Guard](https://www.drupal.org/project/upload_guard) and
[ClamAV](https://www.drupal.org/project/clamav). Supply model files and
approvals separately. Remote airway generation stays off.

## Before enabling scenes

**Only 3D scene imports add scanning to the upload workflow.** The deployment
locks [Upload Guard 1.1.0](https://www.drupal.org/project/upload_guard/releases/1.1.0)
to **Explicit integrations only**. The scene importer checks the ZIP and its
parts. A missing verdict, stale signatures or an unavailable scanner blocks
the import. Ordinary document, image and ZIP fields retain their existing
Drupal validation without a new scanner dependency.

Review any new integration that calls Upload Guard before enabling it.
Verified Storage would also scan ordinary writes. Leave it disabled here.
This change grants no scene export permission. If an authorized administrator
exports a portable scene, 3D Models also checks the generated ZIP.

1. Back up the database, configuration, existing files and any scene volume
   together. Retain the previous image and environment settings.
2. Provision a persistent directory shared by web, worker and Drush processes.
   Use a canonical absolute path outside the web root and separate from public
   and private files. Give only the service accounts read and write access.
   Block public access to this directory. The dedicated `models3d://`
   storage leaves [S3 File System](https://www.drupal.org/project/s3fs) in
   place for ordinary files.
3. Restrict the ClamAV daemon to a private network and trusted clients.
   Confirm that `VERSION` reports signatures no more than 48 hours old.
   Set `StreamMaxLength` and `MaxFileSize` to at least 96 MiB. A scene ZIP
   can contain up to 64 MiB compressed and 96 MiB expanded. Allow room for
   both in `MaxScanSize` and enable `AlertExceedsMax`. Budget temporary
   space for two concurrent scans. Test socket and daemon timeouts against
   the 60-second scan budget.
4. In staging, check that `drush upload-guard:status` reports
   `scan_scope` as `integrations` and `maximum_bytes` as `100663296`.
   Verify an import with the scanner online. On an isolated test site,
   disconnect the scanner and confirm that preview and save fail while
   ordinary uploads still work. Reconnect the scanner and retry the import.

## Deployment

Set these nonsecret variables consistently on every task, including the
deployment task, **before the first configuration import**. Keep credentials,
archive contents and inventory files out of the repository.

| Variable | Value |
| --- | --- |
| `WEBCMS_MODEL_LIBRARY` | Set to `1` to enable the split. Leave unset for a new site without scenes. |
| `WEBCMS_MODEL_LIBRARY_PATH` | Absolute path to the existing shared directory. |
| `WEBCMS_MODEL_CLAMAV_HOST` | Private scanner hostname without a URL scheme or credentials. |
| `WEBCMS_MODEL_CLAMAV_PORT` | TCP port from 1 to 65535. Omit for 3310. |

1. Build the images from the same revision. The [Dockerfile](Dockerfile)
   builds the viewer from its lockfile. Confirm PHP ZIP is available and
   the local viewer assets load.
2. Apply the [environment overrides](web/sites/default/settings.php) to the
   deployment task and all replicas. Run the
   [standard update stage](../../docs/cicd-pipeline.md) and compare
   `drush config:status` with the predeployment baseline.
3. Check **Reports → Status report** and **Configuration → Media → Upload Guard**.
   Confirm the scanner is ready, the mount is writable and a small test scene
   saved on one replica opens on another. After approving the inventory in
   staging, repeat the import. Confirm the approval survives and neither the
   main export nor the [split export](config/model_library) contains the inventory.

## Approve and place a scene

1. Verify the original ZIP’s SHA-256 digest, inventory and permission to
   publish **every** part with the owner. An administrator with **Approve
   3D anatomy source archives** can then open
   `/admin/config/media/models-3d/anatomy`, upload the reviewed JSON and
   confirm the title, part count and digest in each environment.
2. In the intended Web Area, choose **Create media → 3D scene**
   (`/group/{group}/media/create`). WebCMS blocks direct Media creation.
   An administrator needs both permission to create scenes in that Web Area
   and **Import and assemble 3D scenes**.
   Upload the unchanged ZIP, choose **Preview parts**, review every warning,
   select the approved profile under **Viewer** and add a text alternative.
   Publish after review. To add detail, select the matching published scene
   under **Additional high-resolution scene** in the profile.
3. On a Basic page, an editor with layout access can select **Layout → Add
   block → Media → 3D scene from Media**, search for the published scene
   and save the layout. Check access signed out and outside the Web Area.
   Page editors and reviewers receive no approval, assembly or export rights.
   Visitors can retrieve all published geometry, including hidden parts.
   Verify that the original ZIP and unpublished scenes remain restricted.

## Withdrawal and rollback

Unpublish the Media to withdraw a scene. Withdrawing the profile alone
leaves the standard viewer available. Keep the split enabled while saved
scenes depend on it. For a rollback, pause writes and restore the matching
database, scene volume, files, environment and images together. Verify
existing uploads and page access before resuming writes. For permanent
removal, preserve the originals and revisions, migrate dependent content
and follow the [configuration removal workflow](CONFIG_SYNC_WORKFLOW.md)
before removing any packages.

[scenes]: https://git.drupalcode.org/project/models_3d/-/blob/1.x/modules/models_3d_scene/README.md
[anatomy]: https://git.drupalcode.org/project/models_3d/-/blob/1.x/modules/models_3d_anatomy/README.md
