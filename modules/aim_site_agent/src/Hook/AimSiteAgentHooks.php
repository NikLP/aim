<?php

declare(strict_types=1);

namespace Drupal\aim_site_agent\Hook;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\aim\Entity\AimFact;
use Drupal\aim\Entity\AimScope;
use Drupal\aim\Service\AimRememberService;
use Drupal\aim_site_agent\Controller\FactController;
use Drupal\literals\LiteralReader;
use Drupal\site_agent\Entity\ToolCallInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Shows aim_remember's facts as a list on Site Agent's approval cards.
 *
 * Site Agent lists a call's arguments as they come, so a remember call's
 * facts would show as one raw value. An aim_remember card gets its own
 * template (a suggestion of site_agent_card) showing each fact's text as a
 * heading with one line of its scope, subject and end date under it, an
 * end date already past flagged so the person rejects a save that would
 * fail (the model has no clock and can guess a year wrong). It
 * changes only how the card looks: the decision still covers the whole call
 * and the stored payload runs as is. Its result card lists only the facts
 * saved, as trusted or waiting for review, each with an Edit button for
 * someone who may edit it.
 */
class AimSiteAgentHooks {

  use StringTranslationTrait;

  /**
   * The suggestion an aim_remember card renders with.
   */
  public const SUGGESTION = 'site_agent_card__aim_remember';

  /**
   * The suggestion an aim_remember result card renders with.
   */
  public const RESULT_SUGGESTION = 'site_agent_items_result_card__aim_remember';

  /**
   * Constructs the hook implementations.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager, for the call record, scopes and accounts.
   * @param \Drupal\aim\Service\AimRememberService $rememberService
   *   The remember service, to read an end date as aim_remember will.
   * @param \Drupal\Core\Session\AccountInterface $currentUser
   *   The account viewing a card, for the facts' View links and text.
   * @param \Drupal\literals\LiteralReader $literalReader
   *   The literal reader, for the text a result card shows.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AimRememberService $rememberService,
    private readonly AccountInterface $currentUser,
    #[Autowire(service: 'literals.reader')]
    private readonly LiteralReader $literalReader,
  ) {}

  /**
   * Implements hook_theme().
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      self::SUGGESTION => [
        'base hook' => 'site_agent_card',
        'template' => 'site-agent-card--aim-remember',
      ],
      self::RESULT_SUGGESTION => [
        'base hook' => 'site_agent_items_result_card',
        'template' => 'site-agent-items-result-card--aim-remember',
      ],
      'aim_site_agent_facts_card' => [
        'variables' => ['heading' => '', 'empty' => '', 'groups' => [], 'more' => '', 'more_url' => NULL],
      ],
    ];
  }

  /**
   * Implements hook_theme_suggestions_HOOK_alter() for site_agent_card.
   *
   * @param array $suggestions
   *   The suggestions so far.
   * @param array $variables
   *   The card's variables.
   */
  #[Hook('theme_suggestions_site_agent_card_alter')]
  public function themeSuggestionsSiteAgentCardAlter(array &$suggestions, array $variables): void {
    if (($variables['tool_id'] ?? '') === 'aim_remember') {
      $suggestions[] = self::SUGGESTION;
    }
  }

  /**
   * Implements hook_theme_suggestions_HOOK_alter() for the items result card.
   *
   * @param array $suggestions
   *   The suggestions so far.
   * @param array $variables
   *   The card's variables.
   */
  #[Hook('theme_suggestions_site_agent_items_result_card_alter')]
  public function themeSuggestionsSiteAgentItemsResultCardAlter(array &$suggestions, array $variables): void {
    if ($this->isRemember($variables['record'] ?? NULL)) {
      $suggestions[] = self::RESULT_SUGGESTION;
    }
  }

  /**
   * Implements hook_preprocess_HOOK() for site_agent_card.
   *
   * Gives an aim_remember card facts (each with text and a line of its
   * scope, subject and end date) and, when the call quotes one, its source
   * text in place of the tool description written for the model.
   *
   * @param array $variables
   *   The card's template variables.
   */
  #[Hook('preprocess_site_agent_card')]
  public function preprocessSiteAgentCard(array &$variables): void {
    if (($variables['tool_id'] ?? '') !== 'aim_remember' || empty($variables['record'])) {
      return;
    }
    $record = $this->entityTypeManager->getStorage('site_agent_tool_call')->load($variables['record']);
    if (!$record instanceof ToolCallInterface) {
      return;
    }
    $arguments = $record->getArguments();
    $facts = $arguments['facts'] ?? NULL;
    if (!is_array($facts) || $facts === []) {
      return;
    }

    $variables['facts'] = [];
    foreach ($facts as $fact) {
      $fact = is_array($fact) ? $fact : [];
      $variables['facts'][] = [
        'text' => (string) ($fact['text'] ?? $this->t('No text given')),
        'details' => implode(' - ', $this->details($fact)),
      ];
    }

    // The tool's own description is written for the model; the words the
    // facts came from tell the person more.
    $source = $arguments['source_text'] ?? '';
    if (is_string($source) && $source !== '') {
      $variables['description'] = $this->t('From: "@source"', ['@source' => $source]);
    }
  }

  /**
   * Implements hook_preprocess_HOOK() for site_agent_items_result_card.
   *
   * Site Agent lists every content entity saved while a call runs, which
   * for aim_remember includes the ai_log rows ai_logging writes for the
   * grounding and time checks, and it calls an entity with no published
   * state "Published". An aim_remember card lists only its facts, each as
   * trusted or waiting for review, with nothing to publish. A fact's View
   * link (its page is its edit form) stays only for an aim administrator.
   *
   * @param array $variables
   *   The card's template variables.
   */
  #[Hook('preprocess_site_agent_items_result_card')]
  public function preprocessSiteAgentItemsResultCard(array &$variables): void {
    if (!$this->isRemember($variables['record'] ?? NULL)) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('aim_fact');
    $admin = $this->currentUser->hasPermission('administer aim');
    $items = [];
    $waiting = 0;
    foreach ($variables['items'] ?? [] as $item) {
      [$entity_type_id, $id] = explode(':', (string) ($item['target'] ?? ''), 2) + [1 => ''];
      $fact = $entity_type_id === 'aim_fact' ? $storage->load($id) : NULL;
      if (!$fact instanceof AimFact) {
        continue;
      }
      $trusted = (bool) $fact->get('trusted')->getString();
      $waiting += $trusted ? 0 : 1;
      $scope = $this->entityTypeManager->getStorage('aim_scope')->load($fact->bundle());
      $items[] = [
        'target' => $item['target'],
        'fact' => [
          'id' => $fact->id(),
          'text' => $this->literalReader->replaceTokens((string) $fact->get('text')->getString(), $this->currentUser),
          'details' => implode(' - ', [
            '#' . $fact->id(),
            $this->t('scope: @scope', ['@scope' => $scope?->label() ?? $fact->bundle()]),
            $trusted ? $this->t('Trusted') : $this->t('Waiting for review'),
          ]),
          'edit_url' => FactController::editUrl($fact),
          'view_url' => $admin ? $item['view_url'] ?? NULL : NULL,
        ],
      ];
    }
    $variables['items'] = $items;
    $variables['heading'] = $items === [] ? $this->t('No facts saved') : $this->formatPlural(count($items), 'One fact saved', '@count facts saved');
    $variables['status'] = $waiting > 0 ? $this->t('Recall finds a fact waiting for review only once a reviewer trusts it.') : '';
    $variables['more'] = '';
    $variables['publish_url'] = NULL;
  }

  /**
   * Whether a card's call record is an aim_remember call.
   *
   * @param int|string|null $id
   *   The record's ID.
   *
   * @return bool
   *   TRUE if it is.
   */
  private function isRemember(int|string|null $id): bool {
    $record = $id ? $this->entityTypeManager->getStorage('site_agent_tool_call')->load($id) : NULL;
    return $record instanceof ToolCallInterface && $record->getToolId() === 'aim_remember';
  }

  /**
   * Lists a fact's details: its scope, subject, extra fields and end date.
   *
   * @param array $fact
   *   One entry of the call's facts.
   *
   * @return string[]
   *   Each detail as "label: value".
   */
  private function details(array $fact): array {
    $details = [];
    $scope_id = (string) ($fact['scope'] ?? '');
    $scope = $scope_id === '' ? NULL : $this->entityTypeManager->getStorage('aim_scope')->load($scope_id);
    $details[] = $this->t('scope: @scope', ['@scope' => $scope instanceof AimScope ? $scope->label() : ($scope_id ?: $this->t('none given'))]);

    $subject = (string) ($fact['subject'] ?? '');
    if ($scope instanceof AimScope && $scope->get('plugin') === 'user') {
      $details[] = $this->t('about: @who', ['@who' => $subject === '' ? $this->t('the account saving it') : $this->accountLabel($subject)]);
    }
    elseif ($subject !== '') {
      $details[] = $this->t('subject: @subject', ['@subject' => $subject]);
    }

    $fields = $fact['scope_fields'] ?? [];
    if (is_array($fields)) {
      foreach ($fields as $name => $value) {
        if ($value !== NULL && $value !== '') {
          $details[] = $name . ': ' . (is_scalar($value) ? (string) $value : json_encode($value));
        }
      }
    }

    $expires = (string) ($fact['expires'] ?? '');
    if ($expires !== '') {
      $details[] = $this->expiresDetail($fact);
    }
    return array_map('strval', $details);
  }

  /**
   * Describes a fact's end date, flagging one aim_remember would refuse.
   *
   * @param array $fact
   *   One entry of the call's facts, with an expires value.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The "expires: ..." detail.
   */
  private function expiresDetail(array $fact): TranslatableMarkup {
    if ($this->rememberService->isOpenEnded($fact)) {
      return $this->t('expires: open-ended');
    }
    $expires = (string) $fact['expires'];
    try {
      $timestamp = $this->rememberService->parseExpires($fact);
    }
    catch (\InvalidArgumentException) {
      return $this->t('expires: @expires (not a date, the save will fail)', ['@expires' => $expires]);
    }
    if ($timestamp !== NULL && $this->rememberService->isPast($timestamp)) {
      return $this->t('expires: @expires (already past, today is @today; the save will fail)', [
        '@expires' => $expires,
        '@today' => $this->rememberService->today(),
      ]);
    }
    return $this->t('expires: @expires', ['@expires' => $expires]);
  }

  /**
   * Names the account a user fact is about.
   *
   * @param string $uid
   *   The subject as given: a uid.
   *
   * @return string
   *   The account's display name and uid, or the uid alone when no such
   *   account exists.
   */
  private function accountLabel(string $uid): string {
    $account = ctype_digit($uid) ? $this->entityTypeManager->getStorage('user')->load($uid) : NULL;
    if (!$account instanceof UserInterface) {
      return (string) $this->t('@uid (no such account)', ['@uid' => $uid]);
    }
    return (string) $this->t('@name (uid @uid)', ['@name' => $account->getDisplayName(), '@uid' => $uid]);
  }

}
