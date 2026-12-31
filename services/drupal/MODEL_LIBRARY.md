# Maps and the 3D model library

The default deployment enables [ArcGIS](https://www.drupal.org/project/arcgis),
[3D Models](https://www.drupal.org/project/models_3d),
[Visualizations](https://www.drupal.org/project/visualizations) and
[Content Doctor](https://www.drupal.org/project/content_doctor). Site builders
can place the approved map on a Basic page under **Layout → Add block → Maps →
ArcGIS map or scene**. Add a text alternative and keep loading on request.

The [model library configuration split](config/sync/config_split.config_split.model_library.yml)
is off by default. It adds [3D Model Scenes][scenes], [3D Interactions][interactions],
[Upload Guard](https://www.drupal.org/project/upload_guard) and
[ClamAV](https://www.drupal.org/project/clamav). Supply model files and
approvals separately. Remote airway generation stays off.

## Before enabling scenes

Use the [Terraform setup guide](../../terraform/MODEL_LIBRARY.md) to connect
the site's existing uploads bucket and choose a private scanner. Drupal
and Drush share these settings.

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

1. Back up the database, configuration and uploads bucket together. Include
   the private scene objects and any previous storage locations. Retain the
   previous image and environment settings.
2. Reserve `models-3d-scenes/` in the site's uploads bucket for scene packages.
   [3D Models][scenes] uses the existing task role and AWS SDK to store
   archives under `models3ds3://`. Keep this prefix out of public policies,
   proxies and signed download rules. Leave [S3 File System](https://www.drupal.org/project/s3fs)
   in place for ordinary files. Follow the [private S3 storage guide][storage].
   Each task needs a private temporary directory with file locking and hard
   links. Allow up to 256 MiB for the archive cache per service user, plus
   space for active imports. Existing archives keep their original locations.
   Keep the bucket name and object keys intact when restoring a backup.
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

If this environment already uses version 1.1 profiles, follow the
[3D Models upgrade guide][upgrade] before replacing the code. Stage the
approvals and uninstall the retired extension while version 1.1 is still
available. Keep the scene library and its Media items. After the split
enables 3D Interactions, restore the staged approvals before adding new
ones. Verify existing placements and permissions before resuming writes.

Set these nonsecret variables consistently on every task, including the
deployment task, **before the first configuration import**. Keep credentials,
archive contents and inventory files out of the repository.

| Variable | Value |
| --- | --- |
| `WEBCMS_MODEL_LIBRARY` | Set to `1` to enable the split. Leave unset for a new site without scenes. |
| `WEBCMS_S3_BUCKET` | Existing uploads bucket for this site and language. |
| `WEBCMS_S3_REGION` | Existing region of the uploads bucket. |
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
   Confirm the scanner is ready and a small test scene saved on one replica
   opens on another. Verify that anonymous requests for its S3 object fail.
   After approving the inventory in staging, repeat the import. Confirm that
   the approval survives and neither the main export nor the
   [split export](config/model_library) contains the inventory.

## Prepare the Human Respiratory System Model

This workflow requires [3D Models 2.1.0](https://www.drupal.org/project/models_3d/releases/2.1.0).
The site builder needs the original `3dhrs.zip` and a separate
[version 2 interaction profile][profiles] from the model owner. The JSON
inventory maps the parts to the model’s controls. The viewer uses these
settings without running code from the archive. Keep both files outside Git.

### Approve the profile in each environment

1. Confirm the ZIP’s SHA-256 digest and the inventory with the owner. Verify
   permission to publish **every** mesh. Visitors can retrieve the geometry
   of hidden parts as well as visible ones.
2. A site administrator with **Approve 3D interaction profiles** opens
   **Configuration → Media → 3D interaction profiles**
   (`/admin/config/media/models-3d/interactions`). Under **Reviewed inventory
   (JSON)**, upload the profile, confirm verification and save.
3. Check the approved digest, title, 46 parts, variants and six editable
   airway parts. If any detail differs, withdraw the approval and check
   the source files with the owner before proceeding.

### Create the reusable scene

1. In the intended Web Area, choose **Create media → 3D scene**
   (`/group/{group}/media/create`). WebCMS blocks direct Media creation.
   The administrator needs permission to create scenes in that Web Area
   and **Import and assemble 3D scenes**.
2. Enter **Human Respiratory System Model**, upload the unchanged ZIP and
   select **Preview parts**. Expect 46 verified parts. Choose **Review scene**
   and **Review file paths**. Check the empty file, six missing material
   references and 280 missing texture references with the owner. The preview
   uses part colors. Keep the original intact. If the owner supplies a
   corrected ZIP, have a site administrator approve its new inventory
   before previewing it.
3. Drupal selects the approved profile automatically. Check its title under
   **Viewer → Interaction profile**. If the title is missing, check the
   approval and ZIP digest. Add a text alternative,
   then choose **Try interactive model**. Check the controls and select
   **Close preview** to return to the editor. Publish the Media item when
   approved.
4. For high resolution, import the owner’s separate six-part ZIP as another
   3D scene in the same Web Area. Give it a distinct title, review it and
   publish it. On the profile approval page, select this Media item under
   **Additional high-resolution scene** and save. Visitors need access to
   both scenes for this option. The original parts remain available without
   the supplement.

### Place and check the scene

1. With layout access, open or create a Basic page in the Web Area.
   Include the introduction, a text description and a link to the
   original application. Leave the page script field empty. Save a draft.
2. Select **Layout**. Beneath the introduction in the main column, choose
   **Add block → Media → 3D scene from Media**. Search for the published
   model by title, choose the original scene, select **Add block**, then
   **Save layout**. Changes to the Media item affect every placement.
3. Launch the viewer. Try each variant, rotate and zoom, inspect the six
   airway parts, move a grid point, then undo and redo the change. Test
   the keyboard controls, small screens and the text alternative. Remote
   surface generation and combined STL export stay off in this deployment.
4. Check the page through the normal review workflow. On staging, verify
   access signed out and outside the Web Area. Confirm visitors cannot
   download the source ZIP or retrieve unpublished parts. Page editors and
   reviewers receive no approval, assembly or export rights.

## Withdrawal and rollback

Unpublish the scene Media and any separate supplement to withdraw their
geometry. Removing a block affects only its page. Withdrawing the profile
alone leaves the standard viewer available. Keep the split enabled while saved
scenes depend on it. For a rollback, pause writes and restore the matching
database, uploads, environment and images together. Verify
existing uploads and page access before resuming writes. For permanent
removal, preserve the originals and revisions, migrate dependent content
and follow the [configuration removal workflow](CONFIG_SYNC_WORKFLOW.md)
before removing any packages.

[storage]: https://git.drupalcode.org/project/models_3d/-/blob/2.1.0/modules/models_3d_scene/README.md#private-amazon-s3-storage
[scenes]: https://git.drupalcode.org/project/models_3d/-/blob/2.1.0/modules/models_3d_scene/README.md
[interactions]: https://git.drupalcode.org/project/models_3d/-/blob/2.x/modules/models_3d_interactions/README.md
[upgrade]: https://git.drupalcode.org/project/models_3d/-/blob/2.x/UPGRADE.md
[profiles]: https://git.drupalcode.org/project/models_3d/-/blob/2.x/modules/models_3d_interactions/PROFILES.md
