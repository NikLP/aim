<?php

declare(strict_types=1);

namespace Drupal\Tests\aim_site_agent\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\Tests\aim\Kernel\AimKernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\aim\Entity\AimFact;
use Drupal\aim\Entity\AimScope;
use Drupal\aim_site_agent\Controller\CommandController;
use Drupal\aim_site_agent\Hook\AimSiteAgentCommandHooks;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The chat's slash commands: who is offered them and what /brief shows.
 */
#[Group('aim')]
#[RunTestsInSeparateProcesses]
class CommandsTest extends AimKernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'serialization',
    'options',
    'node',
    'image',
    'media',
    'tool',
    'tool_ai_connector',
    'tool_belt',
    'tool_belt_content',
    'site_agent',
    'aim_tool',
    'aim_site_agent',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    AimScope::create(['id' => 'site', 'label' => 'Site', 'weight' => 0])->save();
    AimScope::create(['id' => 'role', 'label' => 'Role', 'weight' => 1, 'plugin' => 'role'])->save();
    AimScope::create([
      'id' => 'user',
      'label' => 'User',
      'weight' => 2,
      'plugin' => 'user',
      'settings' => ['requires_account' => TRUE],
    ])->save();
    // Uid 1 bypasses every access check; keep it out of the way.
    $this->createUser([], 'root');
  }

  /**
   * The route and the menu ask for the same permission.
   */
  public function testAccess(): void {
    $reader = $this->createUser(['recall aim facts']);
    $nobody = $this->createUser([]);
    $url = Url::fromRoute('aim_site_agent.command.brief');
    $this->assertTrue($url->access($reader));
    $this->assertFalse($url->access($nobody));

    $this->assertSame(['brief', 'clear'], $this->commandNames($reader));
    $this->assertSame(['clear'], $this->commandNames($nobody));
  }

  /**
   * The brief shows trusted, live facts the person may see, text escaped.
   */
  public function testBrief(): void {
    $viewer = $this->createUser([
      'recall aim facts',
      'view site aim facts',
      'view user aim facts',
      'view role aim facts',
    ]);
    $other = $this->createUser([]);
    $this->fact(['scope' => 'site', 'text' => 'Open <b>daily</b>']);
    $this->fact(['scope' => 'site', 'text' => 'Untrusted fact', 'trusted' => FALSE]);
    $this->fact(['scope' => 'site', 'text' => 'Retired fact', 'retired' => 1]);
    $this->fact(['scope' => 'user', 'text' => 'Viewer fact', 'user' => $viewer->id()]);
    $this->fact(['scope' => 'user', 'text' => 'Other person fact', 'user' => $other->id()]);
    $this->fact(['scope' => 'role', 'text' => 'Own role fact', 'subject' => 'authenticated']);
    $this->fact(['scope' => 'role', 'text' => 'Other role fact', 'subject' => 'anonymous']);

    $html = $this->brief($viewer);
    $this->assertStringContainsString('Open &lt;b&gt;daily&lt;/b&gt;', $html);
    $this->assertStringContainsString('Viewer fact', $html);
    $this->assertStringContainsString('Own role fact', $html);
    foreach (['Untrusted fact', 'Retired fact', 'Other person fact', 'Other role fact'] as $hidden) {
      $this->assertStringNotContainsString($hidden, $html);
    }

    // The ID and day, and no Edit button even for someone who may edit.
    $this->fact(['scope' => 'site', 'text' => 'Dated fact', 'asserted' => strtotime('2026-03-04 12:00 UTC')]);
    $html = $this->brief($this->createUser(['recall aim facts', 'administer aim']));
    $this->assertMatchesRegularExpression('/#\d+ 2026-03-04/', $html);
    $this->assertStringNotContainsString('data-aim-fact-edit', $html);

    // Recall alone opens the command but shows no scope's facts.
    $html = $this->brief($this->createUser(['recall aim facts']));
    $this->assertStringNotContainsString('daily', $html);
    $this->assertStringContainsString('No facts recorded yet.', $html);
  }

  /**
   * Saves a trusted fact, unless the values say otherwise.
   */
  private function fact(array $values): void {
    AimFact::create($values + ['trusted' => TRUE, 'uid' => 1])->save();
  }

  /**
   * Gets the brief card's HTML for an account.
   */
  private function brief(AccountInterface $account): string {
    $this->setCurrentUser($account);
    $controller = $this->container->get('class_resolver')->getInstanceFromDefinition(CommandController::class);
    return Json::decode($controller->brief()->getContent())['html'];
  }

  /**
   * Lists the names of the commands an account is offered.
   */
  private function commandNames(AccountInterface $account): array {
    $this->setCurrentUser($account);
    $hooks = $this->container->get('class_resolver')->getInstanceFromDefinition(AimSiteAgentCommandHooks::class);
    return array_column($hooks->commands(), 'name');
  }

}
