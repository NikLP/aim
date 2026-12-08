<?php

declare(strict_types=1);

namespace Drupal\Tests\aim\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\aim\Entity\AimFact;
use Drupal\aim\Entity\AimScope;
use Drupal\views\Entity\View;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The Trust and Untrust bulk actions and the permission that gates them.
 */
#[Group('aim')]
#[RunTestsInSeparateProcesses]
class AimTrustActionTest extends AimKernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    AimScope::create(['id' => 'site', 'label' => 'Site'])->save();
    AimScope::create(['id' => 'role', 'label' => 'Role'])->save();
    // Uid 1 bypasses every access check; keep it out of the way.
    $this->createUser([], 'root');
  }

  /**
   * Trust and Untrust flip the flag and are no-ops when already there.
   */
  public function testFlipsTheFlag(): void {
    $fact = $this->fact('site', FALSE);

    $this->apply('aim_fact_trust', $fact);
    $this->assertTrue((bool) $this->reload($fact)->get('trusted')->value);

    $changed = $this->reload($fact)->get('changed')->value;
    $this->apply('aim_fact_trust', $this->reload($fact));
    $this->assertSame($changed, $this->reload($fact)->get('changed')->value, 'already trusted: not saved again');

    $this->apply('aim_fact_untrust', $this->reload($fact));
    $this->assertFalse((bool) $this->reload($fact)->get('trusted')->value);
  }

  /**
   * The trust permission is per scope and separate from update access.
   */
  public function testTrustPermissionIsPerScope(): void {
    $site = $this->fact('site', FALSE);
    $role = $this->fact('role', FALSE);
    $reviewer = $this->createUser(['view site aim facts', 'view role aim facts', 'trust site aim facts']);

    foreach (['aim_fact_trust', 'aim_fact_untrust'] as $id) {
      $action = $this->action($id);
      $this->assertTrue($action->access($site, $reviewer), $id . ': own scope');
      $this->assertFalse($action->access($role, $reviewer), $id . ': other scope');
    }
    $this->assertFalse($site->access('update', $reviewer), 'trusting does not grant editing');

    $viewer = $this->createUser(['view site aim facts', 'review aim facts']);
    $this->assertFalse($this->action('aim_fact_trust')->access($site, $viewer));
    $this->assertTrue($this->action('aim_fact_trust')->access($site, $this->createUser(['administer aim'])));
  }

  /**
   * A fact can be trusted only by someone who can read it.
   */
  public function testTrustNeedsViewAccess(): void {
    AimScope::create([
      'id' => 'user',
      'label' => 'User',
      'plugin' => 'user',
      'settings' => [
        'requires_account' => TRUE,
        'role_visibility' => ['manager' => ['staff']],
      ],
    ])->save();
    $this->createRole([], 'staff');
    $this->createRole(['trust user aim facts'], 'manager');
    $staff = $this->createUser([], NULL, FALSE, ['roles' => ['staff']]);
    $manager = $this->createUser([], NULL, FALSE, ['roles' => ['manager']]);
    $about = function (int $uid): AimFact {
      $fact = AimFact::create([
        'scope' => 'user',
        'user' => $uid,
        'text' => 'A fact.',
        'trusted' => FALSE,
        'uid' => 1,
      ]);
      $fact->save();
      return $fact;
    };

    $action = $this->action('aim_fact_trust');
    $this->assertTrue($action->access($about((int) $staff->id()), $manager), 'visible through role visibility');
    $this->assertFalse($action->access($about(1), $manager), 'not visible');
    // Their own new fact is theirs to trust, as on every save.
    $new = AimFact::create(['scope' => 'user', 'user' => 1, 'text' => 'New.']);
    $this->assertTrue($new->get('trusted')->access('edit', $manager));
  }

  /**
   * The review page lists live facts in scopes one may view and trust.
   */
  public function testReviewPage(): void {
    $path = $this->container->get('extension.list.module')->getPath('aim');
    View::create(Yaml::decode(file_get_contents($path . '/config/install/views.view.aim_review.yml')))->save();
    $waiting = $this->fact('site', FALSE);
    $trusted = $this->fact('site', TRUE);
    $role = $this->fact('role', FALSE);
    $this->fact('site', FALSE)->set('retired', 1)->save();

    $reviewer = ['review aim facts', 'view site aim facts', 'trust site aim facts'];
    $this->assertSame([$waiting->id()], $this->reviewed($reviewer));
    $this->assertSame([$trusted->id()], $this->reviewed($reviewer, ['status' => '2']));
    // One of view and trust is not enough.
    $this->assertSame([$waiting->id()], $this->reviewed([...$reviewer, 'view role aim facts']));
    $this->assertSame([$waiting->id()], $this->reviewed([...$reviewer, 'trust role aim facts']));
    $both = [...$reviewer, 'view role aim facts', 'trust role aim facts'];
    $this->assertSame([$waiting->id(), $role->id()], $this->reviewed($both));
    $this->assertSame([], $this->reviewed(['review aim facts']));
    $this->assertSame([$waiting->id(), $role->id()], $this->reviewed(['review aim facts', 'administer aim']));

    // Opening the page is the review permission alone.
    $view = Views::getView('aim_review');
    $this->assertTrue($view->access('page_1', $this->createUser(['review aim facts'])));
    $this->assertFalse($view->access('page_1', $this->createUser(['view site aim facts', 'trust site aim facts'])));

    // The Scope column needs the label, which is not admin only.
    $scope = AimScope::load('site');
    $this->assertTrue($scope->access('view label', $this->createUser([])));
    $this->assertFalse($scope->access('view', $this->createUser([])));
  }

  /**
   * The IDs the review page lists for a user with the given permissions.
   *
   * @param string[] $permissions
   *   The user's permissions.
   * @param array $input
   *   The exposed filter input.
   *
   * @return string[]
   *   The fact IDs, in order.
   */
  protected function reviewed(array $permissions, array $input = []): array {
    $this->setCurrentUser($this->createUser($permissions));
    $view = Views::getView('aim_review');
    $view->setDisplay('page_1');
    $view->setExposedInput($input);
    $view->execute();
    return array_map(static fn ($row) => $row->_entity->id(), $view->result);
  }

  /**
   * Saves a fact in a scope with the given trusted flag.
   */
  protected function fact(string $scope, bool $trusted): AimFact {
    $fact = AimFact::create(['scope' => $scope, 'text' => 'A fact.', 'trusted' => $trusted, 'uid' => 1]);
    $fact->save();
    return $fact;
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
