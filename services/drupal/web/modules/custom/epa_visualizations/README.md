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

The supplied `mod_01.obj` through `mod_06.obj` are the upper-airway components.
Default and editable upper airways use these same original components and the
coordinate transform from the respiratory application. The original face
meshes and their matching morph targets are also bundled without alteration.
Three.js 0.180.0 and its loaders/controls retain their bundled license notices.

`models/NEW/newlaw.stl` is identified as a **lower** airway by the original EPA
viewer. It must not be relabeled as a default upper airway. The supplied local
copy is empty; an existing nonempty copy on the original EPA host is generated
output, rather than a known baseline tied to a particular user's dimensions.
It is deliberately not included as an anatomical replacement.

Generation accepts height in meters and weight in kilograms. Face morphing and
upper-airway deformation happen in the browser. The downloaded surface includes
the selected upper airway and the generated lower airway. I check the response size in Drupal and check decoded triangles for nonfinite
coordinates and zero area in the browser. The loader can ignore an incomplete
trailing ASCII facet. These checks do not establish clinical validity, watertightness, or a fused
CFD-ready volume. The anatomical data and combined alignment require scientific
owner acceptance for research use.

## Generation service

The browser calls a same-origin Drupal endpoint. Drupal uses the fixed public
EPA proxy at `https://3dhrs.epa.gov/proxy/`: `create`, `status?session=…`, and
`fetch?id=…`. The older application's `iris5.hesc.epa.gov` hostname is not used.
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
That keyboard/deformation/export test mocks only generation responses; it uses
real Drupal rendering, Three.js, and anatomical assets. Synthetic service meshes
are test fixtures, never scientific fallbacks. Live service acceptance and
manual assistive-technology testing remain separate from those fixture tests.

## Maintainer

Jeremy Michael Cerda

- Primary: <jmcerda@wilkesliberty.com>
- EPA: <cerda.jeremy@epa.gov>
