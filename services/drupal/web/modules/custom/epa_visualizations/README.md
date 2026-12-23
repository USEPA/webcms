# EPA Visualizations

I built the `epa_visualizations_respiratory` block so editors can place the Human
Respiratory System Model without putting executable code in a page. I use
deployed Twig, CSS, JavaScript, Three.js modules, and anatomical OBJ assets.
Block configuration contains only placement and presentation settings. Editors
cannot supply executable source or change the generation service URL.

Enable `epa_visualizations`, then add **EPA Visualizations → Human Respiratory System Model** to a
Basic page in Layout Builder. The Page display must allow this block category
and plugin. Existing Layout Builder and content-editing permissions control
placement; viewing and generation require the existing `access content`
permission. No additional administrative access is granted. The layout editor
shows a static description; the public page contains the interactive model.

The public UI uses the existing EPA theme's USWDS classes. Keyboard users can
switch tabs, adjust camera controls, edit demographic values, select lattice
points, enter coordinates, preview a model, and download its STL. Status and
error messages use live regions. WebGL and JavaScript are required for rendering.
Each block instance owns its scene and is cleaned up when Drupal unloads it.

## Anatomical assets and scientific boundaries

I use EPA's high-resolution upper airway by default (8,618 triangles).
I retrieved `mod_01.obj` through `mod_06.obj` from
[the EPA viewer](https://3dhrs.epa.gov/MIDDLE/SetDefaultModel.js) under
`https://3dhrs.epa.gov/FFD/models/high/` on December 23, 2026. I verified
all six files against a second download and bundled them in `assets/high/`.
The supplied files in `assets/` match EPA's low-resolution set (740 triangles).
Both sets use the original coordinate transform. The editor keeps the groups
within each anatomical part together during deformation. The original face
meshes and their matching morph targets are also bundled without alteration.
I use one shared copy of Three.js 0.180.0 for both viewers. I include
the upstream MIT license in `assets/js/LICENSE.txt`. The scientific assets
come from the EPA application. I have no separate redistribution
license for those meshes and keep their provenance separate from Three.js.

`models/NEW/newlaw.stl` is identified as a **lower** airway by the original EPA
viewer. It must not be relabeled as a default upper airway. The supplied local
copy is empty; an existing nonempty copy on the original EPA host is generated
output, rather than a known baseline tied to a particular user's dimensions.
It is deliberately not included as an anatomical replacement.

Generation accepts height in meters and weight in kilograms. Face morphing and
upper-airway deformation happen in the browser. The downloaded surface includes
the selected upper airway and the generated lower airway. I validate the STL before Drupal streams it. I check the complete ASCII
facet sequence or exact binary record count and reject nonfinite or collapsed
triangles. I also check decoded triangles in the browser. These checks cannot
establish clinical validity, watertightness or a fused CFD-ready volume.
The anatomical data and combined alignment require scientific
owner acceptance for research use.

## Inspecting and editing a model

I use **View controls and cutaway** to see inside the preview. Choose an axis and
move the depth slider with the arrow keys. Full view removes the cut. The
renderer clips the display only, so a download always contains the full
upper and lower surfaces.

The block renders directly on the Drupal page without an iframe. The
**Upper airway** tab keeps the viewer and tab row in place. Use the
original shape to inspect all six parts in the viewer. The head and any
lower surface are temporarily hidden. **Continue to lower airway** restores
the camera and moves focus to the height field. **Edit upper airway** opens
the workspace. **Back to upper airway options** returns without applying
the draft. From the review, **Back to height and weight** keeps the measurements.
**Back to upper airway** restores the selected resolution and returns focus
to the default preview or the editor button. **Back to model options**
returns to the base model. These actions keep the page URL unchanged. I use **Show only the selected part** to center that
part, **Show triangle edges** to switch between wireframe and solid surfaces,
and **Reset view** to reframe the camera. Applying changes includes all six
parts even when only one is visible.

Under **Upper airway**, choose **Low** for faster editing on slower devices.
Use the default airway or apply changes in the editor to confirm the choice.
Each resolution keeps its own draft for this page visit. Switching back
restores the edited surface. The lower airway is generated separately and
its resolution is unchanged. A missing file prompts a retry or a deliberate
change of resolution.

The editor keeps the last 20 moves for the current part and grid in memory.
Undo and redo restore vertex positions and control points. Changing the
part, grid or resolution clears its edit history. Apply airway changes to use the edited
surface in the combined model.

Before requesting a surface I check the metric height and weight in the
review panel. Values are rounded for display only. The generator receives
the unrounded conversions. The face stays in the browser and is excluded
from the STL. Once a surface is available, the triangle counts distinguish
upper and lower detail. They do not verify anatomy, connectivity or printability.

## Generation service

The browser calls a same-origin Drupal endpoint. By default Drupal uses the fixed public
EPA proxy at `https://3dhrs.epa.gov/proxy/`: `create`, `status?session=…`, and
`fetch?id=…`.
Creation requires POST, valid metric dimensions, and a CSRF token for authenticated
users. Drupal limits requests and associates up to four recent jobs with the
browser session. Redirects, arbitrary destinations, and cross-session job access
are refused. Responses are private and never cached. Download streaming is capped
at 128 MiB; empty and oversized responses are rejected before streaming.

The EPA `fetch` operation has also been used by the original viewer to populate
a shared `models/NEW/newlaw.stl` file while returning an empty body. This module
rejects that response. It never downloads a shared output file as though it
belonged to the current job. Full live export requires a qualified endpoint that
returns the requested session's STL bytes. A successful create/status exchange
alone is insufficient qualification.

### Direct service qualification

On an EPA test network I first confirm that the Drupal runtime resolves
iris5.hesc.epa.gov and trusts its HTTPS certificate. I enable the original
application's fixed service in server settings only for qualification.

~~~php
$settings['epa_visualizations_direct'] = TRUE;
~~~

I can check both service contracts offline with
`ddev drush php:script web/modules/custom/epa_visualizations/tests/generation.php`.
For live verification I start a fresh job. Drupal calls the original /lung/3DMorpher/gen/ endpoints
create_airways?h=…&w=…, status?id=… and send_obj?id=… on that host. A browser
cannot select the host. Jobs stay scoped to the service that created them.
I run the live test below and require owner verification of the returned
geometry before rollout. I remove the setting to restore the public proxy.
A client VPN alone cannot establish connectivity for a deployed Drupal server.

### Retiring the standalone viewer

I serve the viewer from the module. I verified that the six low-resolution upper-airway
meshes and 24 face meshes match the supplied
files byte for byte. The original script references the default age-70
targets only. I excluded the 16 other age-70 meshes, 40 unused material
files and the empty STL. Twig and Drupal behaviors replace the HTML and
application script. The generation backend remains a separate service.

I archive the full original source before retirement. I inventory legacy
pages, file links and integrations, migrate and verify each consumer, then
check access logs for remaining requests. I retain the archive under the
applicable records policy. Removing the viewer must preserve the generation
service and any proxy routes still in use.

## Optional model library

I keep the library separate so sites can use the respiratory viewer without
changing upload policy. The library requires EPA Upload Scan and its configured
ClamAV daemon. I verify that scanner before enabling `epa_model_library`.
Enabling the dependency changes validation for all managed uploads.

1. Open **Content → 3D models** at `/admin/content/3d-models`.
2. Enter a name, a description of what the model shows, its source and version,
   and the units. Submit an STL or triangular OBJ up to 90 MiB. OBJ accepts
   comments, three-coordinate vertices and positive numbered triangular faces.
   Export without material references, normals or texture coordinates.
3. Review the source and download the pending mesh to verify the data. Select
   **Publish** to make the file publicly downloadable, even before placement.
4. On a Basic page, add **EPA Visualizations → 3D model** and select the
   published model. Save the layout. The description and download work
   without WebGL. **View in 3D** loads the interactive preview on demand.
5. To replace a model, submit the new file, publish it after review, change
   the selection on each page, then withdraw the earlier file. Withdrawal
   removes its viewer and download. It retains the stored file.
   Drupal blocks library removal while any records remain, including withdrawn models.

I grant submission to Layout Editors, System Editors and System Webmasters
on normal installation. System Editors and System Webmasters also receive
publication and withdrawal permissions. Administrators inherit both.
Reviewers can publish their own submissions. Page editing still requires
existing Layout Builder and Web Area access. I grant no scanner permissions.

For configuration-managed installation, export these role grants and the
Page display allowlist along with module enablement from a provisioned site.
The default sync enables only the respiratory viewer. The library depends
on private storage. I require direct web access to private objects to be
blocked at the storage layer. I use a new private path for each upload
and verify its digest on save and download. Model IDs are local content
references. I do not export them as shared site defaults.

## Optional legacy-content migration

I keep `epa_visualizations_migrate` optional. Enabling it leaves content intact.
I start by comparing all revisions with the current revisions.

```sh
ddev drush epa-visualizations:audit > /tmp/epa-executable-content.jsonl
ddev drush epa-visualizations:audit --current-only
```

The audit examines node, reusable block, and paragraph text fields across
translations and revisions. It reports entity IDs, revision IDs, field names,
and SHA-256 hashes; it does not print the executable source. Every nonempty
`field_page_head` is reported because the EPA theme emits that field as Page
Javascript. Scripts, styles, active embeds, event handlers, and executable URLs
in other text fields are also reported. Findings require review; this is not
an automatic sanitizer or a complete database security certification.

For a single-language Basic page with no pending revision, prepare a JSON list
with reviewed replacements for populated, single-value Page text fields:

```json
[
  {
    "nid": 123,
    "langcode": "en",
    "fields": [
      {
        "name": "field_page_head",
        "sha256": "REPLACE_WITH_THE_AUDITED_FIELD_HASH",
        "value": ""
      }
    ]
  }
]
```

```sh
ddev drush epa-visualizations:migrate /tmp/reviewed-respiratory-pages.json
# After reviewing the dry run and taking a database backup:
ddev drush epa-visualizations:migrate /tmp/reviewed-respiratory-pages.json --apply
```

The command checks every record before saving, preserves unrelated fields and
existing layout sections, appends the respiratory block in an EPA one-column
section, and creates new revisions. It refuses stale hashes, duplicate pages,
executable replacements, existing respiratory placements, translated pages,
and pages with pending revisions. Page Javascript can only be cleared.
Paragraph and reusable-block findings require separate reviewed conversions;
the command does not rewrite shared or nested revision references implicitly.

Old revisions retain the original executable markup and remain visible to the
audit. Their cleanup requires a separately approved retention decision and
backup; the migration never deletes history. Restrict legacy Page Javascript
and permissive text-format access after inventorying other applications that
still rely on them. Uninstall this submodule after the migration is accepted.

## Dependency maintenance

I deploy the checked-in JavaScript assets. No browser CDN, import map or
Node installation is required on the Drupal server. For a dependency update
I use a clean development checkout of this module and run the following.

```sh
npm ci --ignore-scripts
npm audit
npm run build
git diff --exit-code -- assets/js
```

The build copies the pinned upstream engine, core and license. It changes
the five add-ons' bare imports to use the local engine. I review any diff
when updating the lockfile, rerun browser tests and commit the matching
assets with the lockfile. Playwright is a test-only dependency.

I install PHP dependencies from the WebCMS Composer lockfile. Drupal core
supplies Guzzle and PSR logging. The optional library depends on the separate
EPA Upload Scan module, Drupal File, User and the provisioned ClamAV service.
I use Drush 13 for the optional migration commands with EPA Layouts and Node.
I keep the optional modules disabled until their prerequisites are available.

## Verification

I use these checks on a disposable DDEV site with both modules enabled.

```sh
ddev exec php vendor/bin/phpcs web/modules/custom/epa_visualizations
ddev exec php vendor/bin/phpstan analyse web/modules/custom/epa_visualizations
ddev drush php:script web/modules/custom/epa_visualizations/tests/integration.php
```

The integration script creates and removes synthetic legacy content. It checks
dry-run behavior, new revisions, historical detection, stale hashes, session
ownership, invalid dimensions, POST-only creation, and empty-download rejection.
Use it only on an isolated local test database.

With Playwright installed in a test environment, set `EPA_MODEL_URL` to a
published Drupal Page containing the block and run `tests/respiratory.spec.cjs`.
These keyboard, deformation and export tests simulate generation responses and a missing asset. They use
real Drupal rendering, Three.js, and anatomical assets. Synthetic service meshes
are test fixtures, never scientific fallbacks. Live service acceptance and
manual assistive-technology testing remain separate from those fixture tests.

## Maintainer

Jeremy Michael Cerda

- Primary: <jmcerda@wilkesliberty.com>
- EPA: <cerda.jeremy@epa.gov>

## Acceptance record

I record the revision, environment, date, reviewer, expected and actual
results and evidence for each check. I leave an item open until verified.

- **Configuration.** I run `drush config:status` and `drush php:script web/modules/custom/epa_visualizations/tests/config.php` after import on an EPA replica.
  I isolate differences by configuration name. I exclude unrelated drift
  and review translations separately. For library activation I export
  scanner dependencies, Page placement and role grants together on a clean
  replica. I verify scanner readiness separately before accepting uploads.
- **Live output.** I set `EPA_LIVE_ORIGIN` to the HTTPS DDEV origin and run
  `tests/live.spec.cjs` with Playwright. I require a successful session-owned
  download. A completed job with an empty response fails. I need the service
  owner to confirm a job-specific result endpoint before changing the proxy.
  I never substitute the shared lower airway for a generated result.
- **Scientific review.** I ask the model owner for approved reference inputs,
  units, coordinate system and tolerances. I compare landmark alignment,
  deformation, junctions, normals, boundary openings and mesh integrity
  against those references. I record input dimensions, source revisions,
  triangle counts and output hashes. I require separate CFD approval.
- **Storage.** I run `tests/library.spec.cjs` with a disposable DDEV site
  backed by the target private S3 adapter. I verify anonymous denial at the
  object, CDN and Drupal private paths before, during and after publication.
  I replace only the disposable object with different bytes and require
  denial at the model route. I restore the fixture, withdraw it and retest
  from a fresh browser and a warm cache. A network error proves nothing.
- **Accessibility and editorial review.** I use keyboard only to place,
  configure, save, reopen and remove the block. I tab in both directions
  through controls, operate rotation, zoom, reset and download, and verify
  visible focus and escape from the viewer. I repeat with NVDA and Firefox
  and VoiceOver and Safari, including errors and progress announcements.
  I check forced colors, reduced motion, 200% text and 400% zoom at 1280px.
  I compare headings, labels, spacing, buttons, alerts and focus against
  the EPA theme and USWDS examples. I ask an editor to verify the textual
  alternative conveys the model's purpose without WebGL.
- **Legacy cleanup.** I keep audit output restricted, compare all revisions
  with current content and reconcile translations and shared blocks. I
  obtain records approval for historical retention. I dry-run reviewed
  mappings on a replica, compare rendered pages and rerun the inventory
  after application. I record unresolved IDs separately. Preserving old
  revisions means historical executable text can remain in storage.
