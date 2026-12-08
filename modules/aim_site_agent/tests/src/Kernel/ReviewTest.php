<?php

declare(strict_types=1);

namespace Drupal\Tests\aim_site_agent\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Url;
use Drupal\Tests\aim\Kernel\AimKernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\aim\Entity\AimFact;
use Drupal\aim\Entity\AimScope;
use Drupal\aim_site_agent\Controller\CommandController;
use Drupal\aim_site_agent\Controller\FactController;
use Drupal\aim_site_agent\Hook\AimSiteAgentCommandHooks;
use Drupal\literals\Entity\Literal;
use Drupal\literals\Entity\LiteralType;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The /review command: who gets it, what it lists, and Trust and Retire.
 */
#[Group('aim')]
#[RunTestsInSeparateProcesses]
class ReviewTest extends AimKernelTestBase {

  use UserCreationTrait;

  /**
   * The permissions of someone who reviews site facts.
   */
  private const REVIEWER = ['review aim facts', 'view site aim facts', 'trust site aim facts'];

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
   * It takes the review permission and a scope one may view and trust.
   */
  public function testOffered(): void {
    $cases = [
      [self::REVIEWER, TRUE],
      [['review aim facts', 'administer aim'], TRUE],
      [['review aim facts'], FALSE],
      [['review aim facts', 'view site aim facts', 'trust role aim facts'], FALSE],
      [['view site aim facts', 'trust site aim facts'], FALSE],
    ];
    foreach ($cases as [$permissions, $offered]) {
      $account = $this->createUser($permissions);
      $this->setCurrentUser($account);
      $label = implode(', ', $permissions);
      $this->assertSame($offered, Url::fromRoute('aim_site_agent.command.review')->access($account), $label);
      $hooks = $this->container->get('class_resolver')->getInstanceFromDefinition(AimSiteAgentCommandHooks::class);
      $this->assertSame($offered, in_array('review', array_column($hooks->commands(), 'name'), TRUE), $label);
    }
  }

  /**
   * The card lists live untrusted facts in the scopes one may review.
   */
  public function testListed(): void {
    $writer = $this->createUser([], 'writer');
    $this->fact(['text' => 'Open <b>daily</b>', 'uid' => $writer->id(), 'grounding_score' => 0.4231]);
    $this->fact(['text' => 'Trusted fact', 'trusted' => TRUE]);
    $this->fact(['text' => 'Retired fact', 'retired' => 1]);
    $this->fact(['text' => 'Expired fact', 'expires' => 1]);
    $this->fact(['text' => 'Role fact', 'scope' => 'role', 'subject' => 'authenticated']);
    $this->fact(['text' => 'User fact', 'scope' => 'user', 'user' => $writer->id()]);

    $this->setCurrentUser($this->createUser([...self::REVIEWER, 'view role aim facts', 'trust user aim facts']));
    $html = $this->review();
    $this->assertStringContainsString('Open &lt;b&gt;daily&lt;/b&gt;', $html);
    $this->assertStringContainsString('saved by: writer', $html);
    $this->assertStringContainsString('grounding: 0.42', $html);
    $this->assertStringContainsString('data-aim-fact-trust', $html);
    $this->assertStringContainsString('data-aim-fact-retire', $html);
    $this->assertStringNotContainsString('data-aim-fact-edit', $html);
    foreach (['Trusted fact', 'Retired fact', 'Expired fact', 'Role fact', 'User fact', 'more fact'] as $hidden) {
      $this->assertStringNotContainsString($hidden, $html);
    }

    $this->setCurrentUser($this->createUser(['review aim facts', 'administer aim']));
    $html = $this->review();
    $this->assertStringContainsString('Role fact', $html);
    $this->assertStringContainsString('about: writer (uid ' . $writer->id() . ')', $html);
  }

  /**
   * The oldest come first, and a line says how many are not shown.
   */
  public function testLimit(): void {
    $this->setCurrentUser($this->createUser(self::REVIEWER));
    $this->assertStringContainsString('No facts are waiting for review.', $this->review());
    foreach (range(1, 7) as $number) {
      $this->fact(['text' => "Fact number $number."]);
    }
    $html = $this->review();
    $this->assertSame(5, substr_count($html, 'data-aim-fact-trust'));
    $this->assertLessThan(strpos($html, 'Fact number 2.'), strpos($html, 'Fact number 1.'));
    $this->assertStringNotContainsString('Fact number 6.', $html);
    $this->assertStringContainsString('2 more facts are waiting.', $html);
  }

  /**
   * A fact using a literal the reviewer can't read is counted, not shown.
   */
  public function testUnreadableLiteral(): void {
    LiteralType::create(['id' => 'text', 'label' => 'Text', 'resolver' => 'text'])->save();
    Literal::create([
      'type' => 'text',
      'id' => 'code',
      'name' => 'Code',
      'value' => '4711',
      'restricted' => TRUE,
      'status' => 1,
    ])->save();
    $this->fact(['text' => 'The door code is [literal:code].']);
    $this->config('aim.settings')->set('show_redacted_facts', FALSE)->save();
    $this->setCurrentUser($this->createUser([...self::REVIEWER, 'view literals']));
    $html = $this->review();
    $this->assertStringNotContainsString('door code', $html);
    $this->assertStringContainsString('1 more fact is waiting.', $html);
  }

  /**
   * The buttons' routes check the fact's own access and the CSRF token.
   */
  public function testActionAccess(): void {
    $site = $this->fact(['text' => 'Site fact']);
    $role = $this->fact(['text' => 'Role fact', 'scope' => 'role', 'subject' => 'authenticated']);
    $reviewer = $this->createUser([...self::REVIEWER, 'view role aim facts']);
    $this->setCurrentUser($reviewer);
    foreach (['trust', 'retire'] as $operation) {
      $route = $this->container->get('router.route_provider')->getRouteByName('aim_site_agent.fact.' . $operation);
      $this->assertSame(['POST'], $route->getMethods());
      $this->assertSame('TRUE', $route->getRequirement('_csrf_request_header_token'));
      $this->assertSame('aim_fact.' . $operation, $route->getRequirement('_entity_access'));
      $this->assertSame('/aim/site-agent/facts/' . $site->id() . '/' . $operation, FactController::reviewUrl($site, $operation));
      $this->assertNull(FactController::reviewUrl($role, $operation));
    }
  }

  /**
   * Trust and Retire change the fact; a second decision is refused.
   */
  public function testDecide(): void {
    $this->setCurrentUser($this->createUser(self::REVIEWER));
    $trusted = $this->fact(['text' => 'Good fact']);
    $response = $this->decide('trust', $trusted);
    $this->assertSame(['result' => 'Trusted'], Json::decode($response->getContent()));
    $this->assertTrue((bool) $this->reload($trusted)->get('trusted')->value);

    $retired = $this->fact(['text' => 'Bad fact']);
    $response = $this->decide('retire', $retired);
    $this->assertSame(['result' => 'Retired'], Json::decode($response->getContent()));
    $this->assertFalse($this->reload($retired)->get('retired')->isEmpty());
    $this->assertFalse((bool) $this->reload($retired)->get('trusted')->value);

    // An old card can't undo what another reviewer decided.
    $this->assertSame(409, $this->decide('retire', $trusted)->getStatusCode());
    $this->assertTrue($this->reload($trusted)->get('retired')->isEmpty());
    $this->assertSame(409, $this->decide('trust', $retired)->getStatusCode());
    $this->assertFalse((bool) $this->reload($retired)->get('trusted')->value);
  }

  /**
   * A decision on wording that has since changed is refused.
   */
  public function testChangedWording(): void {
    $this->setCurrentUser($this->createUser(self::REVIEWER));
    $fact = $this->fact(['text' => 'Open daily']);
    $read = (int) $fact->getRevisionId();
    $fact->set('text', 'Closed daily')->save();
    foreach (['trust', 'retire'] as $operation) {
      $this->assertSame(409, $this->decide($operation, $fact, $read)->getStatusCode());
      $bad = Request::create('/', 'POST', content: '{}');
      $this->assertSame(400, $this->controller()->$operation($this->reload($fact), $bad)->getStatusCode());
    }
    $this->assertFalse((bool) $this->reload($fact)->get('trusted')->value);
    $this->assertTrue($this->reload($fact)->get('retired')->isEmpty());
  }

  /**
   * Saves an untrusted site fact, unless the values say otherwise.
   */
  private function fact(array $values): AimFact {
    $fact = AimFact::create($values + ['scope' => 'site', 'trusted' => FALSE, 'uid' => 1]);
    $fact->save();
    return $fact;
  }

  /**
   * Loads a fact as stored.
   */
  private function reload(AimFact $fact): AimFact {
    $stored = $this->container->get('entity_type.manager')->getStorage('aim_fact')->loadUnchanged($fact->id());
    $this->assertInstanceOf(AimFact::class, $stored);
    return $stored;
  }

  /**
   * Posts a decision on a fact.
   */
  private function decide(string $operation, AimFact $fact, ?int $revision = NULL): JsonResponse {
    $content = Json::encode(['revision' => $revision ?? (int) $fact->getRevisionId()]);
    return $this->controller()->$operation($this->reload($fact), Request::create('/', 'POST', content: $content));
  }

  /**
   * Gets the fact controller.
   */
  private function controller(): FactController {
    return $this->container->get('class_resolver')->getInstanceFromDefinition(FactController::class);
  }

  /**
   * Gets the review card's HTML for the current user.
   */
  private function review(): string {
    $controller = $this->container->get('class_resolver')->getInstanceFromDefinition(CommandController::class);
    return Json::decode($controller->review()->getContent())['html'];
  }

}
