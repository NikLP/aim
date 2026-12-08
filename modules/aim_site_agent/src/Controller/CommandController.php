<?php

declare(strict_types=1);

namespace Drupal\aim_site_agent\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\aim\AimScopeTypePluginManagerInterface;
use Drupal\aim\Entity\AimFact;
use Drupal\aim\Plugin\AimScopeType\AimScopeRole;
use Drupal\aim\Service\AimMemoryManager;
use Drupal\aim\Service\AimRecallService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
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
    $card = [
      '#theme' => 'aim_site_agent_facts_card',
      '#heading' => $this->t('Newest facts'),
      '#empty' => $this->t('No facts recorded yet.'),
      '#groups' => $groups,
    ];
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
    if (!$own && (string) $row['subject'] !== '') {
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
