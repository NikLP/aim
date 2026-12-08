<?php

declare(strict_types=1);

namespace Drupal\aim_site_agent\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\aim\AimFactAccessControlHandler;
use Drupal\aim\AimScopeTypePluginManagerInterface;
use Drupal\aim\Entity\AimFact;
use Drupal\aim\Plugin\AimScopeType\AimScopeRole;
use Drupal\aim\Service\AimMemoryManager;
use Drupal\aim\Service\AimRecallService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Drupal\user\UserInterface;
use Drupal\views\ViewEntityInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Answers the chat's slash commands with cards, without a model.
 */
final class CommandController extends ControllerBase {

  /**
   * The most facts the brief lists per scope.
   */
  private const BRIEF_LIMIT = 5;

  /**
   * The most facts the review card lists per scope.
   */
  private const REVIEW_LIMIT = 5;

  /**
   * Constructs the controller.
   *
   * @param \Drupal\aim\Service\AimRecallService $recallService
   *   The recall service, for the newest facts.
   * @param \Drupal\aim\Service\AimMemoryManager $memoryManager
   *   The memory manager, for the enabled scopes.
   * @param \Drupal\aim\AimScopeTypePluginManagerInterface $scopeTypeManager
   *   The scope type manager, to tell a scope about roles.
   * @param \Drupal\Core\Render\RendererInterface $renderer
   *   The renderer.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $dateFormatter
   *   The date formatter.
   */
  public function __construct(
    private readonly AimRecallService $recallService,
    private readonly AimMemoryManager $memoryManager,
    #[Autowire(service: 'plugin.manager.aim_scope_type')]
    private readonly AimScopeTypePluginManagerInterface $scopeTypeManager,
    private readonly RendererInterface $renderer,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * Builds the card of the newest facts about the site, the person and work.
   *
   * Covers what aim_brief does (in the role and user scopes, only the
   * person's own roles and account) but doesn't use its output, which is
   * written for the model.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The card, as "html".
   */
  public function brief(): JsonResponse {
    $account = $this->currentUser();
    $groups = [];
    $scopes = $this->entityTypeManager()->getStorage('aim_scope')->loadMultiple($this->memoryManager->allowedScopes());
    foreach ($scopes as $id => $scope) {
      $user = $this->memoryManager->scopeRequiresAccount($id) ? $account : NULL;
      $subjects = $this->scopeTypeManager->getTypePlugin($id) instanceof AimScopeRole ? $account->getRoles() : NULL;
      $rows = $this->recallService->recent($id, $subjects, $user, self::BRIEF_LIMIT);
      if ($rows !== []) {
        $groups[] = [
          'label' => $scope->label(),
          'facts' => array_map(fn (array $row): array => $this->fact($row, $user !== NULL), $rows),
        ];
      }
    }
    return $this->card([
      '#heading' => $this->t('Newest facts'),
      '#empty' => $this->t('No facts recorded yet.'),
      '#groups' => $groups,
    ]);
  }

  /**
   * Builds the card of facts waiting for review, with Trust and Retire.
   *
   * Lists the same scopes as the review page, oldest fact first, so nothing
   * gets stuck behind newer facts. A fact using a literal the person can't
   * read is left out, but counts in the line saying how many more there are.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The card, as "html".
   */
  public function review(): JsonResponse {
    $groups = [];
    $more = 0;
    $scopes = $this->entityTypeManager()->getStorage('aim_scope')->loadMultiple($this->reviewableScopes($this->currentUser()));
    foreach ($scopes as $id => $scope) {
      ['rows' => $rows, 'total' => $total] = $this->recallService->waiting($id, self::REVIEW_LIMIT);
      $more += $total - count($rows);
      if ($rows !== []) {
        $groups[] = [
          'label' => $scope->label(),
          'facts' => array_map($this->waitingFact(...), $rows),
        ];
      }
    }
    $view = $this->entityTypeManager()->getStorage('view')->load('aim_review');
    return $this->card([
      '#heading' => $this->t('Facts waiting for review'),
      '#empty' => $more > 0 ? $this->t('No facts to show here.') : $this->t('No facts are waiting for review.'),
      '#groups' => $groups,
      '#more' => $more > 0 ? $this->formatPlural($more, '1 more fact is waiting.', '@count more facts are waiting.') : '',
      '#more_url' => $more > 0 && $view instanceof ViewEntityInterface && $view->status() ? Url::fromRoute('view.aim_review.page_1')->toString() : NULL,
    ]);
  }

  /**
   * Checks that an account may review at least one scope.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The access result.
   */
  public function reviewAccess(AccountInterface $account): AccessResultInterface {
    return AccessResult::allowedIf($this->reviewableScopes($account) !== [])
      ->cachePerPermissions()
      ->addCacheTags(['config:aim_scope_list']);
  }

  /**
   * Lists the scopes an account may review.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   *
   * @return string[]
   *   The scope IDs, in the order scopes are listed.
   */
  private function reviewableScopes(AccountInterface $account): array {
    $handler = $this->entityTypeManager()->getAccessControlHandler('aim_fact');
    assert($handler instanceof AimFactAccessControlHandler);
    return array_values(array_filter(
      $this->memoryManager->allowedScopes(),
      fn (string $scope): bool => $handler->canReview($account, $scope),
    ));
  }

  /**
   * Renders a card of facts for the chat.
   *
   * @param array $variables
   *   The variables of aim-site-agent-facts-card.html.twig.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The card, as "html", which nothing may cache.
   */
  private function card(array $variables): JsonResponse {
    $card = ['#theme' => 'aim_site_agent_facts_card'] + $variables;
    $response = new JsonResponse(['html' => (string) $this->renderer->renderInIsolation($card)]);
    $response->setPrivate();
    $response->headers->addCacheControlDirective('no-store');
    return $response;
  }

  /**
   * Builds a fact as the card's template takes it.
   *
   * @param array $row
   *   A row from AimRecallService::recent().
   * @param bool $own
   *   Whether the fact is about the person.
   *
   * @return array
   *   The fact's id, text and details. No edit_url: the brief is for reading.
   */
  private function fact(array $row, bool $own): array {
    $fact = $this->entityTypeManager()->getStorage('aim_fact')->load($row['id']);
    assert($fact instanceof AimFact);
    return [
      'id' => $row['id'],
      'text' => $row['text'],
      'details' => implode(' - ', $this->details($row, $fact, $own)),
    ];
  }

  /**
   * Builds a fact waiting for review as the card's template takes it.
   *
   * @param array $row
   *   A row from AimRecallService::waiting().
   *
   * @return array
   *   The fact's id, text, details and revision, and where Trust and Retire
   *   post to.
   */
  private function waitingFact(array $row): array {
    $fact = $this->entityTypeManager()->getStorage('aim_fact')->load($row['id']);
    assert($fact instanceof AimFact);
    $details = $this->details($row, $fact, FALSE);
    $details[] = $this->t('saved by: @name', ['@name' => $fact->getOwner()?->getDisplayName() ?? $this->t('unknown')]);
    if (!$fact->get('grounding_score')->isEmpty()) {
      $details[] = $this->t('grounding: @score', ['@score' => number_format((float) $fact->get('grounding_score')->getString(), 2)]);
    }
    return [
      'id' => $row['id'],
      'text' => $row['text'],
      'details' => implode(' - ', $details),
      'revision' => $fact->getRevisionId(),
      'trust_url' => FactController::reviewUrl($fact, 'trust'),
      'retire_url' => FactController::reviewUrl($fact, 'retire'),
    ];
  }

  /**
   * Lists a fact's details: its ID and date, subject and end date.
   *
   * @param array $row
   *   A row from AimRecallService::recent().
   * @param \Drupal\aim\Entity\AimFact $fact
   *   The fact.
   * @param bool $own
   *   Whether the fact is about the person, so its subject goes unsaid.
   *
   * @return string[]
   *   The details.
   */
  private function details(array $row, AimFact $fact, bool $own): array {
    // The day it became true, or else the day it was recorded.
    $details = ['#' . $row['id'] . ' ' . $this->day($row['asserted'] ?? $row['created'])];
    $about = $fact->get('user')->entity;
    if (!$own && $about instanceof UserInterface) {
      $details[] = $this->t('about: @name (uid @uid)', ['@name' => $about->getDisplayName(), '@uid' => $about->id()]);
    }
    elseif (!$own && (string) $row['subject'] !== '') {
      $details[] = $this->t('subject: @subject', ['@subject' => $row['subject']]);
    }
    if (!$fact->get('target_id')->isEmpty()) {
      $details[] = $this->t('about: @type @id', [
        '@type' => $fact->get('target_type')->getString(),
        '@id' => $fact->get('target_id')->getString(),
      ]);
    }
    if ($row['expires_day'] !== NULL) {
      $details[] = $this->t('expires: @date', ['@date' => $row['expires_day']]);
    }
    return array_map('strval', $details);
  }

  /**
   * Formats a timestamp as a day.
   *
   * @param int $timestamp
   *   The timestamp.
   *
   * @return string
   *   The day, YYYY-MM-DD.
   */
  private function day(int $timestamp): string {
    return $this->dateFormatter->format($timestamp, 'custom', 'Y-m-d');
  }

}
