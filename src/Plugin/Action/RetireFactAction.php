<?php

declare(strict_types=1);

namespace Drupal\aim\Plugin\Action;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Action\Attribute\Action;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\aim\Entity\AimFact;
use Drupal\aim\Service\AimMemoryManager;

/**
 * Soft-retires facts by stamping retired, like consolidation does.
 *
 * Needs the same access as trusting: a reviewer accepts or rejects (ADR-0065).
 * As a bulk action (executeMultiple()) it only remembers the selection, as
 * core's delete action does, and AimFactRetireMultipleForm asks first.
 * execute() retires its one fact at once.
 */
#[Action(
  id: 'aim_fact_retire',
  action_label: new TranslatableMarkup('Retire'),
  type: 'aim_fact',
  confirm_form_route_name: 'aim.fact.retire_multiple',
)]
class RetireFactAction extends AimFactActionBase {

  /**
   * The private tempstore collection holding the selection, as "ids".
   */
  public const SELECTION = 'aim_fact_retire';

  /**
   * Constructs a RetireFactAction.
   *
   * @param array $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\aim\Service\AimMemoryManager $memoryManager
   *   The aim memory manager, used for audit logging.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user, recorded in the audit log.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\TempStore\PrivateTempStoreFactory $tempStoreFactory
   *   The private tempstore, for the confirmation form.
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, AimMemoryManager $memoryManager, AccountProxyInterface $currentUser, protected TimeInterface $time, protected PrivateTempStoreFactory $tempStoreFactory) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $memoryManager, $currentUser);
  }

  /**
   * {@inheritdoc}
   */
  protected function accessOperation(): string {
    return 'retire';
  }

  /**
   * {@inheritdoc}
   */
  public function executeMultiple(array $objects): void {
    $ids = array_map(fn (AimFact $fact): int => (int) $fact->id(), array_values($objects));
    $this->tempStoreFactory->get(self::SELECTION)->set('ids', $ids);
  }

  /**
   * {@inheritdoc}
   */
  protected function apply(AimFact $fact): bool {
    if (!$fact->get('retired')->isEmpty()) {
      return FALSE;
    }
    $fact->set('retired', $this->time->getRequestTime());
    return TRUE;
  }

}
