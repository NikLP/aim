<?php

declare(strict_types=1);

namespace Drupal\aim\Form;

use Drupal\Core\Action\ActionManager;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\Core\Url;
use Drupal\aim\Plugin\Action\RetireFactAction;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Asks before the Retire bulk action retires the selected facts.
 *
 * A reviewer may retire a fact but not un-retire it, so a slip would need
 * someone with "administer aim".
 */
final class AimFactRetireMultipleForm extends ConfirmFormBase {

  use AutowireTrait;

  /**
   * The selected facts the user may retire.
   *
   * @var \Drupal\aim\Entity\AimFact[]
   */
  protected array $facts = [];

  /**
   * Constructs the form.
   *
   * @param \Drupal\Core\TempStore\PrivateTempStoreFactory $tempStoreFactory
   *   The private tempstore, where the action leaves the selection.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Action\ActionManager $actionManager
   *   The action manager, for the Retire action.
   */
  public function __construct(
    #[Autowire(service: 'tempstore.private')]
    protected readonly PrivateTempStoreFactory $tempStoreFactory,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'plugin.manager.action')]
    protected readonly ActionManager $actionManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'aim_fact_retire_multiple_form';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->formatPlural(count($this->facts), 'Retire this fact?', 'Retire these @count facts?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('Recall never returns a retired fact. It is kept with its history, and only someone with the "Administer AIM" permission can bring it back.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Retire');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    // The listing sends itself as the destination, which wins over this.
    return Url::fromRoute('<front>');
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $ids = $this->tempStoreFactory->get(RetireFactAction::SELECTION)->get('ids') ?: [];
    $this->facts = array_filter(
      $this->entityTypeManager->getStorage('aim_fact')->loadMultiple($ids),
      fn ($fact): bool => $fact->get('retired')->isEmpty() && $fact->access('retire'),
    );
    if (!$this->facts) {
      $this->messenger()->addWarning($this->t('There are no facts to retire.'));
      return $this->redirect('<front>');
    }
    $form['facts'] = [
      '#theme' => 'item_list',
      '#items' => array_map(fn ($fact): array => ['#plain_text' => $fact->get('text')->value], array_values($this->facts)),
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $action = $this->actionManager->createInstance('aim_fact_retire');
    foreach ($this->facts as $fact) {
      $action->execute($fact);
    }
    $this->tempStoreFactory->get(RetireFactAction::SELECTION)->delete('ids');
    $this->messenger()->addStatus($this->formatPlural(count($this->facts), 'Retired 1 fact.', 'Retired @count facts.'));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
