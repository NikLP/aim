<?php

declare(strict_types=1);

namespace Drupal\aim_tool_oauth\Hook;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\aim_tool\AimScopeGuide;

/**
 * Hook implementations for the aim_tool_oauth module.
 */
class AimToolOauthHooks {

  /**
   * Constructs the hook implementations.
   *
   * @param \Drupal\aim_tool\AimScopeGuide $scopeGuide
   *   The scope guide.
   * @param \Drupal\Core\Cache\CacheTagsInvalidatorInterface $cacheTagsInvalidator
   *   The cache tags invalidator.
   */
  public function __construct(
    private readonly AimScopeGuide $scopeGuide,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * Implements hook_mcp_server_instructions_alter().
   *
   * Appends how to use aim's tools to the instructions an MCP client gets
   * at the handshake, after any text the site sets in
   * mcp_server.settings:server_instructions. Built here rather than shipped
   * as that config, which is mcp_server's and per site, so a rebuild keeps
   * it and a site's own text is never overwritten.
   *
   * @param string|null $instructions
   *   The instructions so far, or NULL when the site sets none.
   */
  #[Hook('mcp_server_instructions_alter')]
  public function mcpServerInstructionsAlter(?string &$instructions): void {
    $aim = <<<TEXT
    This server is AIM, the site's long-term memory: short facts, not conversation transcripts. Recall returns only trusted facts: written by someone permitted to trust them, or accepted by a reviewer.

    - At the start of work, call aim_brief once for the newest facts about the site, your roles and you, and today's date.
    - Call aim_recall before answering anything a stored fact could change, rather than relying on what is already in the conversation. Results are the nearest facts and may not answer the question: use only those that do. If none do, or the reply says nothing relevant was found, nothing is recorded; say so rather than guessing.
    - Recall also returns exact values such as phone numbers, web addresses and names in its literals list. Give a value exactly as returned, and only when its gist fits what was asked. Each recall finds at most one exact value: when several are wanted, make one recall for each, worded for that value alone.
    - Save with aim_remember only what is worth keeping long term, as short statements. Put a date in the text only when it differs from the save date or is the point of the fact, as a calendar date ("closed until 16 October 2026", not "until Friday"). Set expires (YYYY-MM-DD, the last day it is true) for a fact that holds only for a date or period, or "open-ended" if it has no end; a save can be refused until you do. Pass source_text with the words they came from. Put everything worth keeping from one exchange in one call's facts list.
    - A saved fact may wait for staff review before recall returns it; the reply says so. Tell the person it is noted for review, not that it is now known.

    Facts have a scope. Ask before saving if none clearly fits, or if the role or case is unclear:
    TEXT;
    $aim .= "\n" . $this->scopeGuide->guide();
    $instructions = ($instructions !== NULL && trim($instructions) !== '') ? $instructions . "\n\n" . $aim : $aim;
  }

  /**
   * Implements hook_ENTITY_TYPE_insert() for aim_scope.
   *
   * The aim OAuth granularity lists permissions from the AIM scopes, but
   * Simple OAuth caches a token's permissions without depending on them. An
   * administrator's token would miss a new scope's permissions; for other
   * users the role grant clears the cache.
   */
  #[Hook('aim_scope_insert')]
  public function aimScopeInsert(): void {
    $this->cacheTagsInvalidator->invalidateTags(['access_policies']);
  }

}
