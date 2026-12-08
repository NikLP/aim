<?php

declare(strict_types=1);

namespace Drupal\aim_site_agent\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Adds aim's slash commands to Site Agent's chat.
 *
 * The browser runs a command itself, so nothing reaches the model:
 * js/commands.js catches it before the chat sends it. A command with a URL
 * adds the card that URL returns; one without is done in the script.
 */
class AimSiteAgentCommandHooks {

  use StringTranslationTrait;

  /**
   * Implements hook_preprocess_HOOK() for site_agent_chat.
   *
   * @param array $variables
   *   The chat's template variables.
   */
  #[Hook('preprocess_site_agent_chat')]
  public function preprocessSiteAgentChat(array &$variables): void {
    $variables['#attached']['library'][] = 'aim_site_agent/commands';
    $variables['#attached']['drupalSettings']['aimSiteAgent']['commands'] = $this->commands();
  }

  /**
   * Lists the commands the current user may run, in menu order.
   *
   * @return array<int, array{name: string, description: string, url: string|null}>
   *   Each command's name without the slash, what it does, and where its
   *   card comes from, or NULL for a command the script does itself.
   */
  public function commands(): array {
    $commands = [];
    $brief = Url::fromRoute('aim_site_agent.command.brief');
    if ($brief->access()) {
      $commands[] = [
        'name' => 'brief',
        'description' => (string) $this->t('Show the newest facts'),
        'url' => $brief->toString(),
      ];
    }
    $review = Url::fromRoute('aim_site_agent.command.review');
    if ($review->access()) {
      $commands[] = [
        'name' => 'review',
        'description' => (string) $this->t('Review facts waiting to be trusted'),
        'url' => $review->toString(),
      ];
    }
    $commands[] = [
      'name' => 'clear',
      'description' => (string) $this->t('Start a new chat'),
      'url' => NULL,
    ];
    return $commands;
  }

}
