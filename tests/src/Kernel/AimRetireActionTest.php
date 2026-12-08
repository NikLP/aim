<?php

declare(strict_types=1);

namespace Drupal\Tests\aim\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\aim\Entity\AimFact;
use Drupal\aim\Entity\AimScope;
use Drupal\aim\Form\AimFactRetireMultipleForm;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The Retire and Unretire bulk actions and who may run them.
 */
#[Group('aim')]
#[RunTestsInSeparateProcesses]
class AimRetireActionTest extends AimKernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    AimScope::create(['id' => 'site', 'label' => 'Site'])->save();
    // Uid 1 bypasses every access check; keep it out of the way.
    $this->createUser([], 'root');
  }

  /**
   * Retire stamps the time once; Unretire clears it; repeats are no-ops.
   */
  public function testRetireAndUnretire(): void {
    $fact = AimFact::create(['scope' => 'site', 'text' => 'A fact.', 'uid' => 1]);
    $fact->save();

    $this->apply('aim_fact_retire', $fact);
    $stamp = $this->reload($fact)->get('retired')->value;
    $this->assertNotEmpty($stamp);

    $this->apply('aim_fact_retire', $this->reload($fact));
    $this->assertSame($stamp, $this->reload($fact)->get('retired')->value, 'retiring again keeps the original time');

    $this->apply('aim_fact_unretire', $this->reload($fact));
    $this->assertEmpty($this->reload($fact)->get('retired')->value);
  }

  /**
   * A reviewer may retire what they may trust, but not un-retire it.
   */
  public function testAccess(): void {
    $fact = AimFact::create(['scope' => 'site', 'text' => 'A fact.', 'uid' => 1]);
    $fact->save();
    $retire = $this->action('aim_fact_retire');
    $unretire = $this->action('aim_fact_unretire');

    $reviewer = $this->createUser(['view site aim facts', 'trust site aim facts']);
    $this->assertTrue($retire->access($fact, $reviewer));
    $this->assertFalse($unretire->access($fact, $reviewer));
    foreach (['view site aim facts', 'trust site aim facts', 'review aim facts'] as $permission) {
      $this->assertFalse($retire->access($fact, $this->createUser([$permission])), $permission . ' alone');
    }
    $admin = $this->createUser(['administer aim']);
    $this->assertTrue($retire->access($fact, $admin));
    $this->assertTrue($unretire->access($fact, $admin));
  }

  /**
   * As a bulk action, Retire asks first and checks each fact again.
   */
  public function testBulkRetireAsksFirst(): void {
    AimScope::create(['id' => 'role', 'label' => 'Role'])->save();
    $site = AimFact::create(['scope' => 'site', 'text' => 'Site fact.', 'uid' => 1]);
    $site->save();
    $role = AimFact::create(['scope' => 'role', 'text' => 'Role fact.', 'uid' => 1]);
    $role->save();
    $this->setCurrentUser($this->createUser(['review aim facts', 'view site aim facts', 'trust site aim facts']));

    $action = $this->action('aim_fact_retire');
    $this->assertSame('aim.fact.retire_multiple', $action->getPluginDefinition()['confirm_form_route_name']);
    $action->executeMultiple([$site, $role]);
    $this->assertTrue($this->reload($site)->get('retired')->isEmpty(), 'not before the confirmation');

    $form_state = new FormState();
    $this->container->get('form_builder')->submitForm(AimFactRetireMultipleForm::class, $form_state);
    $this->assertSame([], $form_state->getErrors());
    $this->assertFalse($this->reload($site)->get('retired')->isEmpty());
    $this->assertTrue($this->reload($role)->get('retired')->isEmpty(), 'no access to this one');
  }

  /**
   * Creates an action plugin instance.
   *
   * @return \Drupal\Core\Action\ActionInterface
   *   The action.
   */
  protected function action(string $id) {
    return $this->container->get('plugin.manager.action')->createInstance($id);
  }

  /**
   * Runs an action on a fact.
   */
  protected function apply(string $id, AimFact $fact): void {
    $this->action($id)->execute($fact);
  }

  /**
   * Reloads a fact from storage.
   */
  protected function reload(AimFact $fact): AimFact {
    $this->container->get('entity_type.manager')->getStorage('aim_fact')->resetCache([$fact->id()]);
    return AimFact::load($fact->id());
  }

}
