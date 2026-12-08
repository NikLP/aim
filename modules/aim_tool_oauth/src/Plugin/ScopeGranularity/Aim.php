<?php

declare(strict_types=1);

namespace Drupal\aim_tool_oauth\Plugin\ScopeGranularity;

use Drupal\Component\Plugin\Exception\PluginException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\simple_oauth\Attribute\ScopeGranularity;
use Drupal\simple_oauth\Plugin\ScopeGranularityBase;
use Drupal\simple_oauth\Plugin\ScopeGranularityRoleInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lets a token do in AIM what its user can, and nothing else on the site.
 *
 * Names every permission the recall or remember tools check, and every
 * non-admin role. Simple OAuth keeps only those the user holds, so one scope
 * serves every user. The permissions are a fixed list, not all of the user's,
 * because a token is accepted on every route, not only the MCP endpoint.
 */
#[ScopeGranularity(
  'aim',
  new TranslatableMarkup('AIM memory'),
)]
class Aim extends ScopeGranularityBase implements ScopeGranularityRoleInterface, ContainerFactoryPluginInterface {

  use StringTranslationTrait;

  /**
   * Constructs the plugin.
   *
   * @param array $configuration
   *   The plugin configuration.
   * @param string $pluginId
   *   The plugin ID.
   * @param array $pluginDefinition
   *   The plugin definition.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    array $configuration,
    string $pluginId,
    array $pluginDefinition,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($configuration, $pluginId, $pluginDefinition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new self(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration() {
    return ['access' => NULL];
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfiguration(array $configuration): void {
    if (!in_array($configuration['access'] ?? NULL, ['recall', 'remember'], TRUE)) {
      throw new PluginException('The "access" configuration value must be "recall" or "remember".');
    }
  }

  /**
   * {@inheritdoc}
   */
  public function hasPermission(string $permission): bool {
    return in_array($permission, $this->getPermissions(), TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function getPermissions(): array {
    $access = $this->getConfiguration()['access'];
    /** @var \Drupal\aim\Entity\AimScope[] $scopes */
    $scopes = $this->entityTypeManager->getStorage('aim_scope')->loadMultiple();
    $permissions = [];

    if ($access === 'recall') {
      // "access content" is for entity-scope facts, which can be seen by
      // whoever can see the content they are about.
      $permissions = [
        'access mcp server',
        'recall aim facts',
        'access content',
        'view literals',
        'view restricted literals',
      ];
      foreach ($scopes as $scope) {
        $permissions[] = $scope->getViewPermission();
      }
    }
    elseif ($access === 'remember') {
      $permissions = [
        'access mcp server',
        'remember aim facts',
        'review aim facts',
      ];
      foreach ($scopes as $scope) {
        $permissions[] = $scope->getCreatePermission();
        $permissions[] = $scope->getTrustPermission();
      }
    }

    return $permissions;
  }

  /**
   * {@inheritdoc}
   *
   * The user scope's role visibility and aim_brief's role facts read the
   * account's roles. Admin roles are left out: Simple OAuth gives a token
   * that carries one every permission on the site.
   */
  public function getRoles(bool $exclude_locked_roles = FALSE): array {
    $roles = [];
    /** @var \Drupal\user\RoleInterface $role */
    foreach ($this->entityTypeManager->getStorage('user_role')->loadMultiple() as $id => $role) {
      $locked = in_array($id, [AccountInterface::ANONYMOUS_ROLE, AccountInterface::AUTHENTICATED_ROLE], TRUE);
      if (!$role->isAdmin() && !($locked && $exclude_locked_roles)) {
        $roles[] = $id;
      }
    }
    return $roles;
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state) {
    $form['access'] = [
      '#type' => 'select',
      '#title' => $this->t('Access'),
      '#description' => $this->t('A token gets the AIM permissions its user already has for this, and no others.'),
      '#options' => [
        'recall' => $this->t('Recall: read facts and literals'),
        'remember' => $this->t('Remember: save facts'),
      ],
      '#default_value' => $this->getConfiguration()['access'],
      '#required' => TRUE,
    ];
    return $form;
  }

}
