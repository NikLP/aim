<?php

declare(strict_types=1);

namespace Drupal\aim;

use Drupal\aim\Service\AimSettings;

/**
 * The aim:status check that each threshold was measured on the model in use.
 *
 * A distance or probability from one model means something else on another,
 * and nothing fails when a model is swapped: recall just returns too much or
 * too little. An unmeasured threshold is not broken, so this only warns.
 */
final class AimTunedModelsCheck {

  /**
   * Compares each threshold's recorded model with the one it now runs on.
   *
   * @param \Drupal\aim\Service\AimSettings $settings
   *   The aim settings reader.
   *
   * @return array
   *   ['label' => string, 'ok' => true, 'warning' => bool, 'detail' =>
   *   string].
   */
  public static function check(AimSettings $settings): array {
    $problems = [];
    $models = $settings->thresholdModels();
    foreach ($models as $name => $model) {
      $tuned = $settings->getTunedFor($name);
      if ($tuned === '') {
        $problems[] = "$name has no record of being measured (now on $model)";
      }
      elseif (!self::sameModel($tuned, $model)) {
        $problems[] = "$name was measured on $tuned, now on $model";
      }
    }

    return [
      'label' => 'Thresholds measured on the models in use',
      'ok' => TRUE,
      'warning' => (bool) $problems,
      'detail' => $problems
        ? implode('; ', $problems) . ' - re-check each value (DEVELOPING.md "Changing a model"), then record it: drush cset aim.settings tuned_for.<name> <model>'
        : count($models) . ' threshold(s) checked',
    ];
  }

  /**
   * Whether two model IDs name the same model.
   *
   * Ollama's "nomic-embed-text:latest" is "nomic_embed_text_latest" as an AI
   * module option and "nomic-embed-text" in its own docs, so punctuation,
   * case and a trailing "latest" don't count.
   *
   * @param string $a
   *   A model ID.
   * @param string $b
   *   Another model ID.
   *
   * @return bool
   *   TRUE when they match.
   */
  private static function sameModel(string $a, string $b): bool {
    $normalize = static fn (string $id): string => (string) preg_replace('/-latest$/', '', trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($id)), '-'));
    return $normalize($a) === $normalize($b);
  }

}
