<?php

declare(strict_types=1);

namespace Drupal\aim\Plugin\views\filter;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\aim\AimFactAccessControlHandler;
use Drupal\views\Attribute\ViewsFilter;
use Drupal\views\Plugin\views\filter\FilterPluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Limits facts to the scopes the current user may review.
 *
 * Views does not check access to each row, so without this the review page
 * would list every fact to anyone who can open it.
 *
 * @ingroup views_filter_handlers
 */
#[ViewsFilter('aim_reviewable_scope')]
class ReviewableScope extends FilterPluginBase {

  /**
   * Constructs the filter.
   *
   * @param array $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The current user.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('current_user'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function canExpose() {
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function adminSummary() {
    return '';
  }

  /**
   * {@inheritdoc}
   */
  public function query() {
    $handler = $this->entityTypeManager->getAccessControlHandler('aim_fact');
    assert($handler instanceof AimFactAccessControlHandler);
    $scopes = array_filter(
      array_keys($this->entityTypeManager->getStorage('aim_scope')->loadMultiple()),
      fn (string $scope): bool => $handler->canReview($this->currentUser, $scope),
    );
    $this->ensureMyTable();
    if ($scopes) {
      $this->query->addWhere($this->options['group'], "$this->tableAlias.scope", array_values($scopes), 'IN');
    }
    else {
      $this->query->addWhereExpression($this->options['group'], '1 = 0');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts() {
    return Cache::mergeContexts(parent::getCacheContexts(), ['user.permissions']);
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags() {
    return Cache::mergeTags(parent::getCacheTags(), ['config:aim_scope_list']);
  }

}
