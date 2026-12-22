<?php

namespace Drupal\epa_visualizations_migrate\Drush\Commands;

use Drupal\Component\Utility\Html;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\layout_builder\Entity\LayoutBuilderEntityViewDisplay;
use Drupal\layout_builder\Field\LayoutSectionItemList;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\node\NodeInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Provides reviewable migration commands; enabling changes no content.
 */
final class LegacyCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * Constructs the migration commands.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly UuidInterface $uuid,
  ) {
    parent::__construct();
  }

  /**
   * Reports executable markup without printing the stored code.
   */
  #[CLI\Command(name: 'epa-visualizations:audit')]
  #[CLI\Option(name: 'current-only', description: 'Inspect default revisions only.')]
  public function audit(array $options = ['current-only' => FALSE]): void {
    $manager = $this->entityTypeManager;
    foreach (['node', 'block_content', 'paragraph'] as $type) {
      if (!$manager->hasDefinition($type)) {
        continue;
      }
      $storage = $manager->getStorage($type);
      $definition = $manager->getDefinition($type);
      $offset = 0;
      do {
        $query = $storage->getQuery()->accessCheck(FALSE)->sort($definition->getKey('id'))->range($offset, 50);
        if (!$options['current-only']) {
          $query->allRevisions();
        }
        $ids = $query->execute();
        foreach ($ids as $revision => $id) {
          $entity = $options['current-only'] ? $storage->load($id) : $storage->loadRevision($revision);
          if (!$entity instanceof ContentEntityInterface) {
            continue;
          }
          foreach ($entity->getTranslationLanguages() as $langcode => $language) {
            $translation = $entity->getTranslation($langcode);
            foreach ($translation->getFields() as $field => $items) {
              $types = ['text', 'text_long', 'text_with_summary', 'string_long'];
              if (!in_array($items->getFieldDefinition()->getType(), $types, TRUE)) {
                continue;
              }
              foreach ($items as $delta => $item) {
                foreach (['value', 'summary'] as $property) {
                  $value = $item->getValue()[$property] ?? '';
                  if ($value !== '' && ($field === 'field_page_head' || self::hasCode($value))) {
                    $this->output()->writeln(json_encode([
                      'entity_type' => $type,
                      'id' => $id,
                      'revision' => $entity->getRevisionId(),
                      'language' => $langcode,
                      'field' => $field,
                      'delta' => $delta,
                      'property' => $property,
                      'sha256' => hash('sha256', $value),
                    ], JSON_THROW_ON_ERROR));
                  }
                }
              }
            }
          }
          $storage->resetCache([$id]);
        }
        $offset += 50;
      } while (count($ids) === 50);
    }
  }

  /**
   * Replaces reviewed Page fields and appends the respiratory Layout block.
   */
  #[CLI\Command(name: 'epa-visualizations:migrate')]
  #[CLI\Argument(name: 'manifest', description: 'Path to reviewed JSON replacement records.')]
  #[CLI\Option(name: 'apply', description: 'Save new revisions; otherwise only validate.')]
  public function migrate(string $manifest, array $options = ['apply' => FALSE]): void {
    $records = json_decode(file_get_contents($manifest), TRUE, 32, JSON_THROW_ON_ERROR);
    if (!is_array($records) || !$records || !array_is_list($records)) {
      throw new \InvalidArgumentException('The manifest must contain a nonempty list.');
    }
    $nodes = [];
    foreach ($records as $record) {
      $node = $this->entityTypeManager->getStorage('node')->load($record['nid'] ?? 0);
      if (!$node instanceof NodeInterface || $node->bundle() !== 'page' || !$node->hasTranslation($record['langcode'] ?? '')) {
        throw new \InvalidArgumentException('Each record must identify an existing Page translation.');
      }
      // Layout overrides are shared by translations: require one reviewed Page.
      if (isset($nodes[$node->id()]) || count($node->getTranslationLanguages()) > 1) {
        throw new \InvalidArgumentException('Duplicate and translated Pages require individual review.');
      }
      $node = $node->getTranslation($record['langcode']);
      if (!$node->isDefaultRevision() || $node->getRevisionId() != $this->entityTypeManager->getStorage('node')->getLatestRevisionId($node->id())) {
        throw new \InvalidArgumentException('A Page with a pending revision requires individual review.');
      }
      $replacements = $record['fields'] ?? [];
      if (!is_array($replacements) || !$replacements) {
        throw new \InvalidArgumentException('Each record needs reviewed field replacements.');
      }
      foreach ($replacements as $replacement) {
        $name = $replacement['name'] ?? '';
        $clean = $replacement['value'] ?? NULL;
        if (!$node->hasField($name)) {
          throw new \InvalidArgumentException('Unknown Page field.');
        }
        $field = $node->get($name);
        $types = ['text', 'text_long', 'text_with_summary', 'string_long'];
        if (!in_array($field->getFieldDefinition()->getType(), $types, TRUE) || count($field) !== 1) {
          throw new \InvalidArgumentException('Only populated, single-value text fields are supported.');
        }
        $item = $field->first()->getValue();
        if (!is_string($clean) || self::hasCode($clean) || !hash_equals(hash('sha256', $item['value']), $replacement['sha256'] ?? '')) {
          throw new \InvalidArgumentException('Field changed, hash missing, or replacement contains executable markup.');
        }
        if (($name === 'field_page_head' && $clean !== '') || self::hasCode($item['summary'] ?? '')) {
          throw new \InvalidArgumentException('Page Javascript must be cleared; summaries must be reviewed.');
        }
        $item['value'] = $clean;
        $node->set($name, $item);
      }
      $display = LayoutBuilderEntityViewDisplay::collectRenderDisplay($node, 'default');
      if (!$display instanceof LayoutBuilderEntityViewDisplay || !$display->isOverridable() || !$node->hasField('layout_builder__layout')) {
        throw new \InvalidArgumentException('Page layout overrides must be enabled.');
      }
      $layout = $node->get('layout_builder__layout');
      if (!$layout instanceof LayoutSectionItemList) {
        throw new \InvalidArgumentException('Unsupported layout field.');
      }
      $sections = $layout->getSections();
      if (!$sections) {
        $sections = array_map(static fn(Section $section): Section => Section::fromArray($section->toArray()), $display->getSections());
      }
      foreach ($sections as $section) {
        foreach ($section->getComponents() as $component) {
          if ($component->getPluginId() === 'epa_visualizations_respiratory') {
            throw new \InvalidArgumentException('The Page already contains a respiratory block.');
          }
        }
      }
      $section = new Section('epa_one_column');
      $section->appendComponent(new SectionComponent($this->uuid->generate(), 'main', [
        'id' => 'epa_visualizations_respiratory',
        'label' => 'Human Respiratory System Model',
        'label_display' => FALSE,
        'provider' => 'epa_visualizations',
        'context_mapping' => [],
      ]));
      $sections[] = $section;
      $node->set('layout_builder__layout', array_map(static fn(Section $section): array => ['section' => $section], $sections));
      $nodes[$node->id()] = $node;
    }
    $transaction = $this->database->startTransaction();
    try {
      foreach ($nodes as $node) {
        if ($options['apply']) {
          $node->setNewRevision(TRUE);
          $node->setRevisionLogMessage('Replace reviewed respiratory embed with the EPA Visualizations block.');
          $node->save();
        }
        $this->output()->writeln(($options['apply'] ? 'Migrated' : 'Validated') . ' Page ' . $node->id());
      }
    }
    catch (\Throwable $error) {
      $transaction->rollBack();
      throw $error;
    }
  }

  /**
   * Detects active markup, including entity-encoded event attributes and URLs.
   */
  private static function hasCode(string $markup): bool {
    if (str_contains($markup, '<?')) {
      return TRUE;
    }
    $document = Html::load($markup);
    foreach ($document->getElementsByTagName('*') as $element) {
      if (in_array(strtolower($element->tagName), ['script', 'style', 'object', 'embed', 'iframe'], TRUE)) {
        return TRUE;
      }
      foreach ($element->attributes as $attribute) {
        $name = strtolower($attribute->name);
        $value = preg_replace('/[\x00-\x20]+/', '', $attribute->value);
        if (str_starts_with($name, 'on') || in_array($name, ['style', 'srcdoc'], TRUE) || preg_match('/^(javascript|vbscript|data):/i', $value)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

}
