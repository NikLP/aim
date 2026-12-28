<?php

declare(strict_types=1);

namespace Drupal\Tests\aim\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\aim\AimTunedModelsCheck;
use Drupal\aim\Form\AimSettingsForm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the warning that a threshold was measured on another model.
 */
#[Group('aim')]
#[RunTestsInSeparateProcesses]
final class AimTunedModelsTest extends AimKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setEngine('ollama__nomic-embed-text:latest');
  }

  /**
   * Only thresholds in use are compared, and spelling doesn't count.
   */
  public function testCheck(): void {
    // Chat-only site on the model aim ships its distances for.
    $result = $this->check();
    $this->assertFalse($result['warning'], $result['detail']);
    $this->assertSame('2 threshold(s) checked', $result['detail']);
    $this->setEngine('ollama__nomic_embed_text_latest');
    $this->assertFalse($this->check()['warning']);

    // Another model warns, and never fails.
    $this->setEngine('openai__text-embedding-3-small');
    $result = $this->check();
    $this->assertTrue($result['ok']);
    $this->assertTrue($result['warning']);
    $this->assertStringContainsString('recall_max_distance was measured on nomic-embed-text, now on text-embedding-3-small', $result['detail']);

    // A verifier on a decision model brings its threshold in, unmeasured.
    $this->config('aim.settings')
      ->set('activities.verifier', [
        'backend' => 'decision',
        'provider' => 'fake',
        'model' => 'fake-model',
        'threshold' => 0.5,
      ])
      ->save();
    $this->assertStringContainsString('verifier_threshold has no record of being measured (now on fake-model)', $this->check()['detail']);
  }

  /**
   * With no embeddings model set there is nothing to compare.
   */
  public function testNoModel(): void {
    $this->setEngine('');
    $this->assertFalse($this->check()['warning']);
  }

  /**
   * The settings form records the model for a changed threshold only.
   */
  public function testFormRecordsChangedThreshold(): void {
    $this->setEngine('openai__text-embedding-3-small');
    $form_state = (new FormState())->setValues(['recall_max_distance' => 0.66]);
    $this->container->get('form_builder')->submitForm(AimSettingsForm::class, $form_state);
    $this->assertSame([], $form_state->getErrors());

    $config = $this->config('aim.settings');
    $this->assertSame(0.66, $config->get('recall_max_distance'));
    $this->assertSame('text-embedding-3-small', $config->get('tuned_for.recall_max_distance'));
    $this->assertSame('nomic-embed-text', $config->get('tuned_for.compare_distance'));
  }

  /**
   * Runs the check on today's config.
   */
  private function check(): array {
    return AimTunedModelsCheck::check($this->container->get('aim.settings_reader'));
  }

  /**
   * Sets the vector server's embeddings engine.
   */
  private function setEngine(string $engine): void {
    // Written raw: the server entity needs ai_search, which this test doesn't.
    $this->container->get('config.storage')->write('search_api.server.aim_vector', ['backend_config' => ['embeddings_engine' => $engine]]);
    $this->container->get('config.factory')->reset('search_api.server.aim_vector');
  }

}
