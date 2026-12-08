<?php

declare(strict_types=1);

namespace Drupal\aim_site_agent\Controller;

use Drupal\Component\Render\PlainTextOutput;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\aim\Entity\AimFact;
use Drupal\aim\Service\AimMemoryManager;
use Drupal\literals\LiteralReader;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Edits a fact's wording from a card in the chat, without a model.
 *
 * For the wording of the same fact only: a text change saves a new revision
 * (ADR-0064). The routes check the fact's update access.
 */
final class FactController extends ControllerBase {

  /**
   * Constructs the controller.
   *
   * @param \Drupal\aim\Service\AimMemoryManager $memoryManager
   *   The memory manager, to validate, save and log the edit.
   * @param \Drupal\literals\LiteralReader $literalReader
   *   The literal reader, for the text a card shows.
   */
  public function __construct(
    private readonly AimMemoryManager $memoryManager,
    #[Autowire(service: 'literals.reader')]
    private readonly LiteralReader $literalReader,
  ) {}

  /**
   * Gets the URL a fact's Edit button uses.
   *
   * @param \Drupal\aim\Entity\AimFact $fact
   *   The fact.
   *
   * @return string|null
   *   The URL, or NULL when the current user may not edit the fact or it is
   *   retired.
   */
  public static function editUrl(AimFact $fact): ?string {
    if (!$fact->get('retired')->isEmpty() || !$fact->access('update')) {
      return NULL;
    }
    return Url::fromRoute('aim_site_agent.fact.text', ['aim_fact' => $fact->id()])->toString();
  }

  /**
   * Returns a fact's stored text, for the edit box.
   *
   * Not the text a card shows: that has its [literal:key] tokens replaced,
   * and saving it would write the values into the fact.
   *
   * @param \Drupal\aim\Entity\AimFact $aim_fact
   *   The fact.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The "text" and the "revision" it belongs to, or an "error".
   */
  public function text(AimFact $aim_fact): JsonResponse {
    if (!$aim_fact->get('retired')->isEmpty()) {
      return $this->retired();
    }
    return $this->respond([
      'text' => (string) $aim_fact->get('text')->value,
      'revision' => (int) $aim_fact->getRevisionId(),
    ]);
  }

  /**
   * Saves a fact's new wording.
   *
   * @param \Drupal\aim\Entity\AimFact $aim_fact
   *   The fact.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request: JSON with the new "text" and the "revision" it was
   *   edited from.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The "text" to show on cards, tokens replaced, or an "error".
   */
  public function saveText(AimFact $aim_fact, Request $request): JsonResponse {
    $data = Json::decode((string) $request->getContent());
    if (!is_array($data) || !is_string($data['text'] ?? NULL) || !is_int($data['revision'] ?? NULL)) {
      return $this->respond(['error' => $this->t('The request could not be read.')], 400);
    }
    if (!$aim_fact->get('retired')->isEmpty()) {
      return $this->retired();
    }
    if ($data['revision'] !== (int) $aim_fact->getRevisionId()) {
      return $this->respond(['error' => $this->t('This fact has changed since you opened it. Cancel and edit it again to see the new wording.')], 409);
    }
    $text = trim($data['text']);
    if ($text === '') {
      return $this->respond(['error' => $this->t('A fact needs some text.')], 422);
    }

    if ($text !== (string) $aim_fact->get('text')->value) {
      $context = [
        '@id' => $aim_fact->id(),
        '@scope' => $aim_fact->bundle(),
        '@uid' => $this->currentUser()->id(),
      ];
      $aim_fact->set('text', $text);
      try {
        // Validates first: the guardrails are a constraint on the text.
        $this->memoryManager->saveFact($aim_fact);
      }
      catch (\InvalidArgumentException $e) {
        // The message can quote the rejected text, so it is not logged.
        $this->getLogger('aim')->warning('Edit of fact @id rejected (scope @scope, uid @uid): failed validation or a guardrail.', $context);
        return $this->respond(['error' => PlainTextOutput::renderFromHtml($e->getMessage())], 422);
      }
      $this->memoryManager->logAudit('Fact @id text edited in the chat (scope @scope, uid @uid, revision @revision).', $context + [
        '@revision' => $aim_fact->getRevisionId(),
      ]);
    }
    return $this->respond([
      'text' => $this->literalReader->replaceTokens((string) $aim_fact->get('text')->value, $this->currentUser()),
    ]);
  }

  /**
   * Refuses an edit of a retired fact, which recall no longer returns.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The response.
   */
  private function retired(): JsonResponse {
    return $this->respond(['error' => $this->t('This fact has been retired, so it can no longer be edited here.')], 409);
  }

  /**
   * Builds a response nothing may cache.
   *
   * @param array $data
   *   The data.
   * @param int $status
   *   The HTTP status.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The response.
   */
  private function respond(array $data, int $status = 200): JsonResponse {
    $response = new JsonResponse(array_map(fn (mixed $value): mixed => $value instanceof \Stringable ? (string) $value : $value, $data), $status);
    $response->setPrivate();
    $response->headers->addCacheControlDirective('no-store');
    return $response;
  }

}
