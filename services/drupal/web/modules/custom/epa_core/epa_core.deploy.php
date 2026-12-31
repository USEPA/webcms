<?php

/**
 * @file
 */

use Drupal\group\Entity\Group;
use Drupal\media\Entity\Media;
use Drupal\search_api\Entity\Server;

/**
 *
 */
function _epa_core_populate_search_index_queue() {
  $queue = \Drupal::queue('epa_search_text_indexer');
  // Query all current revisions that lack a value in the search text field.
  $current_revs = \Drupal::database()->query(
    "SELECT vid
           FROM {node} n
           LEFT JOIN {node_revision__field_search_text} nf
           ON n.vid = nf.revision_id WHERE nf.revision_id IS NULL")
    ->fetchCol();

  $latest_revs = \Drupal::database()->query(
    "SELECT n.nid, n.vid as vid
          FROM {node_revision} n
          INNER JOIN
              (SELECT nid,
                   max(vid) AS latest_vid
              FROM {node_revision}
              GROUP BY  nid) nr_latest
              ON n.vid = nr_latest.latest_vid
          LEFT JOIN {node_revision__field_search_text} nf
              ON n.vid = nf.revision_id
          WHERE nf.revision_id IS NULL")
    ->fetchCol(1);

  // Remove current revs from latest revs.
  $latest_revs = array_diff($latest_revs, $current_revs);

  $current_revs = array_fill_keys($current_revs, 'current');
  $latest_revs = array_fill_keys($latest_revs, 'latest');
  $revisions = $current_revs + $latest_revs;

  \Drupal::logger('epa_core')->notice('Queueing ' . count($revisions) . ' revisions that need to have their search text field populated');

  foreach ($revisions as $vid => $type) {
    $queue->createItem(['vid' => $vid, 'type' => $type]);
  }
}

/**
 * Populates the search text fields for existing content.
 */
function epa_core_deploy_0001_populate_search_text(&$sandbox) {
  _epa_core_populate_search_index_queue();
}

/**
 * Sets terms with empty description to global term description token.
 */
function epa_core_deploy_0001_update_term_descriptions(&$sandbox) {
  $text = 'This page shows all of the pages at epa.gov that are tagged with \[term:name\] at this time.';
  if (!isset($sandbox['total'])) {
    // Query all terms that don't have a description set.
    $result = \Drupal::database()->query(
      'SELECT tid FROM taxonomy_term_field_data
        WHERE description__value IS NULL OR
              description__value = :value OR
              description__value REGEXP :regex', [':value' => 'This page shows all of the pages at epa.gov that are tagged with [term:name] at this time.', ':regex' => '^<p>This page shows all of the pages at epa\\.gov that are tagged with \\[term:name\\] at this time\\.<\\/p>[[:space:]]*$'])
      ->fetchCol();

    $sandbox['total'] = count($result);
    $sandbox['current'] = 0;

    \Drupal::logger('epa_core')->notice($sandbox['total'] . ' terms with outdated descriptions.');
  }

  // Query 500 at a time for batch.
  $tids = \Drupal::database()->query(
    'SELECT tid FROM taxonomy_term_field_data
        WHERE description__value IS NULL OR
              description__value = :value OR
              description__value REGEXP :regex
            LIMIT 500;', [':value' => 'This page shows all of the pages at epa.gov that are tagged with [term:name] at this time.', ':regex' => '^<p>This page shows all of the pages at epa\\.gov that are tagged with \\[term:name\\] at this time\\.<\\/p>[[:space:]]*$'])
    ->fetchCol();

  if (empty($tids)) {
    $sandbox['#finished'] = 1;
    return;
  }

  $terms = \Drupal::entityTypeManager()
    ->getStorage('taxonomy_term')
    ->loadMultiple($tids);

  foreach ($terms as $term) {
    $term->set('description', ['value' => '[term:term-description]', 'format' => 'filtered_html']);
    $term->save();
    $sandbox['current']++;
  }

  \Drupal::logger('epa_core')->notice($sandbox['current'] . ' terms descriptions updated.');

  if ($sandbox['current'] >= $sandbox['total']) {
    $sandbox['#finished'] = 1;
  }
  else {
    $sandbox['#finished'] = ($sandbox['current'] / $sandbox['total']);
  }
}

/**
 * Explicitly sets each taxonomy term to have its path set by pathauto then re-saves
 * terms to ensure they get the latest generated path.
 */
function epa_core_deploy_0002_update_term_path(&$sandbox) {
  if (!isset($sandbox['total'])) {
    // Query all terms that don't have a description set.
    $result = \Drupal::database()->query(
      'SELECT tid FROM taxonomy_term_field_data;')
      ->fetchCol();

    $sandbox['total'] = count($result);
    $sandbox['current'] = 0;

    \Drupal::logger('epa_core')->notice($sandbox['total'] . ' term paths to be updated.');
  }

  // Query 500 at a time for batch.
  $tids = \Drupal::database()->query(
    'SELECT tid FROM taxonomy_term_field_data
        ORDER BY tid ASC
        LIMIT 500
        OFFSET ' . $sandbox['current'] . ';')
    ->fetchCol();

  if (empty($tids)) {
    $sandbox['#finished'] = 1;
    return;
  }

  $terms = \Drupal::entityTypeManager()
    ->getStorage('taxonomy_term')
    ->loadMultiple($tids);

  foreach ($terms as $term) {
    $term->path->pathauto = 1;
    $term->save();
    $sandbox['current']++;
  }

  \Drupal::logger('epa_core')->notice($sandbox['current'] . ' term paths updated.');

  if ($sandbox['current'] >= $sandbox['total']) {
    $sandbox['#finished'] = 1;
  }
  else {
    $sandbox['#finished'] = ($sandbox['current'] / $sandbox['total']);
  }
}

/**
 * Tag all search indexes as needing reindexing due to the changes to our
 * processor and field settings.
 */
function epa_core_deploy_refresh_indexes() {
  _epa_core_refresh_indexes('localhost');
}

/**
 * Helper function to refresh all search indexes on a server.
 */
function _epa_core_refresh_indexes($server_name) {
  $localhost = Server::load($server_name);
  foreach ($localhost->getIndexes() as $index) {
    $index->reindex();
  }
}

/**
 * Updating the field definition config for node__field_press_office cardinality
 * to be 1.
 */
function epa_core_deploy_0003_update_node_field_press_office_cardinality() {
  $manager = \Drupal::entityDefinitionUpdateManager();
  $storage_definition = $manager->getFieldStorageDefinition('field_press_office', 'node');
  $storage_definition->setCardinality(1);
  $manager->updateFieldStorageDefinition($storage_definition);
}

/**
 * Moves images on banner slides to banner image field
 * and creates banner image entity where necessary.
 */
function epa_core_deploy_0003_update_banner_slide_images(&$sandbox) {
  $prefixes = ['paragraph_revision', 'paragraph'];

  $replacements = [
    ':group_type' => 'web_area-group_node-%',
    ':value' => 'banner_slide',
  ];

  if (!isset($sandbox['total'])) {
    $sandbox['total'] = 0;
    $sandbox['current'] = 0;
    $sandbox['images_created'] = 0;
    // Query all images that are being used with banner slides.
    foreach ($prefixes as $prefix) {
      $result = \Drupal::database()->query(
        'SELECT DISTINCT fi.field_image_target_id
FROM {' . $prefix . '__field_image} AS fi
LEFT JOIN {file_managed} AS fm
    ON fm.fid = fi.field_image_target_id
LEFT JOIN {' . $prefix . '__field_banner_image} AS pfb
    ON fi.revision_id = pfb.revision_id
LEFT JOIN {paragraph_revision__field_banner_slides} AS fbs
    ON fi.revision_id = fbs.field_banner_slides_target_revision_id
LEFT JOIN {node_revision__field_banner} AS nfb
    ON nfb.field_banner_target_revision_id = fbs.revision_id
LEFT JOIN {group_relationship_field_data} gfd
    ON gfd.entity_id = nfb.entity_id
        AND gfd.type LIKE :group_type
WHERE pfb.revision_id IS NULL
        AND fi.bundle = :value
        AND gid IS NOT NULL;', $replacements)->fetchCol();

      $sandbox['total'] += count($result);

    }

    \Drupal::logger('epa_core')->notice($sandbox['total'] . ' image files associated with banner slides.');
  }

  foreach ($prefixes as $prefix) {

    $files = \Drupal::database()->query(
      'SELECT DISTINCT fi.field_image_target_id,
         fi.field_image_alt,
         fm.filename,
         fm.langcode,
         fi.entity_id,
         fi.revision_id,
         gfd.gid
FROM {' . $prefix . '__field_image} AS fi
LEFT JOIN {file_managed} AS fm
    ON fm.fid = fi.field_image_target_id
LEFT JOIN {' . $prefix . '__field_banner_image} AS pfb
    ON fi.revision_id = pfb.revision_id
LEFT JOIN {paragraph_revision__field_banner_slides} AS fbs
    ON fi.revision_id = fbs.field_banner_slides_target_revision_id
LEFT JOIN {node_revision__field_banner} AS nfb
    ON nfb.field_banner_target_revision_id = fbs.revision_id
LEFT JOIN {group_relationship_field_data} gfd
    ON gfd.entity_id = nfb.entity_id
        AND gfd.type LIKE :group_type
WHERE pfb.revision_id IS NULL
        AND fi.bundle = :value
        AND gid IS NOT NULL
        LIMIT 500;', $replacements)
      ->fetchAll();

    foreach ($files as $file) {
      $banner_media = \Drupal::database()->query(
        'SELECT entity_id
          FROM media__field_media_image
          WHERE field_media_image_target_id = ' . $file->field_image_target_id . '
            AND bundle = :value;', [':value' => 'banner_image'])
        ->fetchCol();

      if (empty($banner_media)) {
        $image_media = Media::create([
          'bundle' => 'banner_image',
          'uid' => \Drupal::currentUser()->id(),
          'langcode' => \Drupal::languageManager()->getDefaultLanguage()->getId(),
          'field_media_image' => [
            'target_id' => $file->field_image_target_id,
            'alt' => $file->field_image_alt,
            'title' => $file->filename,
          ],
        ]);
        $image_media->save();
        $langcode = $image_media->language()->getId();
        $banner_image_target_id = $image_media->id();
        if (!empty($file->gid)) {
          $group = Group::load($file->gid);
          $group->addContent($image_media, 'group_media:' . $image_media->bundle());
        }
        $sandbox['images_created']++;
      }
      else {
        $banner_image_target_id = $banner_media[0];
        $langcode = $file->langcode;
        if (empty($langcode)) {
          $langcode = \Drupal::languageManager()->getDefaultLanguage()->getId();
        }
      }
      $connection = \Drupal::service('database');
      $result = $connection->insert($prefix . '__field_banner_image')
        ->fields([
          'bundle' => 'banner_slide',
          'deleted' => 0,
          'entity_id' => $file->entity_id,
          'revision_id' => $file->revision_id,
          'langcode' => $langcode,
          'delta' => 0,
          'field_banner_image_target_id' => $banner_image_target_id,
        ])
        ->execute();
      $sandbox['current']++;
    }
  }

  if ($sandbox['current'] >= $sandbox['total']) {
    $sandbox['#finished'] = 1;
    \Drupal::logger('epa_core')->notice('Banner slide image update complete');
  }
  else {
    $sandbox['#finished'] = ($sandbox['current'] / $sandbox['total']);
  }

  \Drupal::logger('epa_core')->notice($sandbox['current'] . ' images processed / ' . $sandbox['images_created'] . ' banner images created.');

}

/**
 * Backfills missing card defaults in current and historical field storage.
 */
function epa_core_deploy_0004_set_card_field_default_values(&$sandbox) {
  $database = \Drupal::database();
  $fields = [
    'field_image_style' => ['card_group', 'exdent'],
    'field_title_placement' => ['card_group', 'media-first'],
    'field_flag_card_alignment' => ['card', 'default'],
  ];
  $tables = [
    'paragraph__' => 'paragraphs_item_field_data',
    'paragraph_revision__' => 'paragraphs_item_revision_field_data',
  ];
  $batch_size = 250;
  $changed = [];
  $sandbox['#finished'] = 1;
  foreach ($tables as $prefix => $source) {
    $historical = $prefix === 'paragraph_revision__';
    $other = $historical ? 'paragraph__' : 'paragraph_revision__';
    foreach ($fields as $name => [$bundle, $default]) {
      $table = $prefix . $name;
      $column = $name . '_value';
      $query = $database->select($source, 'p');
      // Only the base table reliably identifies the bundle across revisions.
      $query->innerJoin('paragraphs_item', 'base', 'base.id = p.id');
      $query->condition('base.type', $bundle);
      if ($historical) {
        $query->innerJoin('paragraphs_item_revision', 'rev', 'rev.id = p.id AND rev.revision_id = p.revision_id');
      }
      else {
        $query->where('base.revision_id = p.revision_id');
      }
      // Core stores a shared field once, in the revision's original language.
      $definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions('paragraph', $bundle);
      if (!$definitions[$name]->isTranslatable()) {
        $query->condition('p.default_langcode', 1);
      }

      // Match the physical primary key. Current storage omits revision_id.
      // A stale or mismatched row occupying that key must be left untouched.
      $key = '%alias.entity_id = p.id AND %alias.langcode = p.langcode AND %alias.deleted = 0 AND %alias.delta = 0';
      $revision_key = $key . ' AND %alias.revision_id = p.revision_id';
      $query->leftJoin($table, 'f', $historical ? $revision_key : $key);
      $peer_key = $revision_key . ' AND %alias.bundle = base.type AND p.revision_id = base.revision_id';
      $query->leftJoin($other . $name, 'peer', $peer_key);
      $query->fields('p', ['id', 'revision_id', 'langcode']);
      $query->addField('f', 'entity_id', 'existing_id');
      $query->addField('peer', $column, 'saved_value');
      $query->where("f.entity_id IS NULL OR (f.bundle = base.type AND f.revision_id = p.revision_id AND (f.$column IS NULL OR LENGTH(f.$column) = 0))");
      $rows = $query->orderBy('p.revision_id')->orderBy('p.langcode')
        ->range(0, $batch_size)->execute()->fetchAll();

      foreach ($rows as $row) {
        $identity = [
          'bundle' => $bundle,
          'deleted' => 0,
          'entity_id' => $row->id,
          'revision_id' => $row->revision_id,
          'langcode' => $row->langcode,
          'delta' => 0,
        ];
        // Preserve the author's choice if only one copy of a revision exists.
        $value = (string) $row->saved_value !== '' ? $row->saved_value : $default;
        if ($row->existing_id === NULL) {
          $database->insert($table)->fields($identity + [$column => $value])->execute();
        }
        else {
          $update = $database->update($table)->fields([$column => $value]);
          foreach ($identity as $field => $key_value) {
            $update->condition($field, $key_value);
          }
          $update->where("$column IS NULL OR LENGTH($column) = 0")->execute();
        }
        $changed[$row->id] = $row->id;
      }
      if (count($rows) === $batch_size) {
        // Completed rows no longer match. Avoid skipping rows with an offset.
        $sandbox['#finished'] = 0.5;
        break 2;
      }
    }
  }
  if ($changed) {
    \Drupal::entityTypeManager()->getStorage('paragraph')->resetCache(array_values($changed));
  }
}

/**
 * Un-sets the release name so that it does not appear in the admin toolbar.
 * @return void
 */
function epa_core_deploy_0005_clear_environment_indicator_release() {
  \Drupal::state()->set('environment_indicator.current_release', null);
}
