<?php

namespace Drupal\epa_workflow;

use Drupal\content_moderation_notifications\Notification;
use Drupal\content_moderation_notifications\NotificationInformationInterface;
use Drupal\content_moderation_notifications\NotificationInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Plugin\Context\ContextProviderInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\flag\FlagService;
use Drupal\token\TokenEntityMapperInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Extend Content Moderation Notifications service.
 */
class EPANotification extends Notification {

  /**
   * Original service object.
   *
   * @var \Drupal\content_moderation_notifications\NotificationInterface
   */
  protected $notificationService;

  /**
   * Creates a new ModerationInformation instance.
   *
   * @param \Drupal\content_moderation_notifications\NotificationInterface $notification
   *   The notification service.
   * @param \Drupal\Core\Session\AccountInterface $current_user
   *   The current user.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager service.
   * @param \Drupal\Core\Mail\MailManagerInterface $mail_manager
   *   The mail manager.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler service.
   * @param \Drupal\content_moderation_notifications\NotificationInformationInterface $notification_information
   *   The notification information service.
   * @param \Drupal\Core\Render\RendererInterface $renderer
   *   The renderer service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory interface
   * @param \Drupal\token\TokenEntityMapperInterface $token_entity_mappper
   *   The token entity mapper service.
   */
  public function __construct(NotificationInterface $notification, AccountInterface $current_user, EntityTypeManagerInterface $entity_type_manager, MailManagerInterface $mail_manager, ModuleHandlerInterface $module_handler, NotificationInformationInterface $notification_information, RendererInterface $renderer, ConfigFactoryInterface $config_factory, TokenEntityMapperInterface $token_entity_mapper = NULL) {
    $this->notificationService = $notification;
    parent::__construct($current_user, $entity_type_manager, $mail_manager, $module_handler, $notification_information, $renderer, $config_factory, $token_entity_mapper);
  }

  /**
   * {@inheritdoc}
   */
  public function processEntity(EntityInterface $entity) {
    // Skip processing entity if is syncing to avoid double notifications.
    if ($entity instanceof ContentEntityInterface && $entity->isSyncing()) {
      return;
    }

    // Skip processing entity if we're migrating.
    if (drupal_static('epa_node_migration', FALSE)) {
      return;
    }

    parent::processEntity($entity);
  }

}
