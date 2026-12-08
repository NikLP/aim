<?php

declare(strict_types=1);

namespace Drupal\Tests\aim_site_agent\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Url;
use Drupal\Tests\aim\Kernel\AimKernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\aim\Entity\AimFact;
use Drupal\aim\Entity\AimScope;
use Drupal\aim_site_agent\Controller\CommandController;
use Drupal\aim_site_agent\Controller\FactController;
use Drupal\literals\Entity\Literal;
use Drupal\literals\Entity\LiteralType;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The Edit button on a fact card: who gets it and what a save does.
 */
#[Group('aim')]
#[RunTestsInSeparateProcesses]
class FactEditTest extends AimKernelTestBase {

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
   * An account that may edit facts.
   */
  private UserInterface $editor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    AimScope::create(['id' => 'site', 'label' => 'Site'])->save();
    // The shipped guardrails, which validate() runs.
    $path = $this->container->get('extension.list.module')->getPath('aim') . '/config/install/';
    foreach (['ai_guardrail.aim_max_length', 'ai_guardrail.aim_no_markup', 'ai_guardrail_set.aim_write_guardrails'] as $name) {
      $values = Yaml::decode(file_get_contents($path . 'ai.' . $name . '.yml'));
      $this->container->get('entity_type.manager')->getStorage(explode('.', $name)[0])->create($values)->save();
    }
    // Uid 1 bypasses every access check; keep it out of the way.
    $this->createUser([], 'root');
    $this->editor = $this->createUser(['administer aim', 'recall aim facts', 'view literals']);
    $this->setCurrentUser($this->editor);
  }

  /**
   * Edit needs update access to the fact, on the routes and for the button.
   */
  public function testAccess(): void {
    $fact = $this->fact('Open daily');
    $trusting = $this->createUser([
      'recall aim facts',
      'view site aim facts',
      'review aim facts',
      'trust site aim facts',
    ]);
    foreach (['aim_site_agent.fact.text', 'aim_site_agent.fact.save_text'] as $route) {
      $url = Url::fromRoute($route, ['aim_fact' => $fact->id()]);
      $this->assertFalse($url->access($trusting), $route);
    }
    $this->assertTrue(Url::fromRoute('aim_site_agent.fact.text', ['aim_fact' => $fact->id()])->access($this->editor));
    $route = $this->container->get('router.route_provider')->getRouteByName('aim_site_agent.fact.save_text');
    $this->assertSame(['POST'], $route->getMethods());
    $this->assertSame('TRUE', $route->getRequirement('_csrf_request_header_token'));

    $this->assertSame('/aim/site-agent/facts/' . $fact->id() . '/text', FactController::editUrl($fact));
    $this->setCurrentUser($trusting);
    $this->assertNull(FactController::editUrl($fact));
  }

  /**
   * The box gets the stored text, the card the text with its values.
   */
  public function testLiteralTokensAreKept(): void {
    LiteralType::create(['id' => 'text', 'label' => 'Text', 'resolver' => 'text'])->save();
    $this->createLiteral('phone', '0113 496 0000');
    $fact = $this->fact('Cal us on [literal:phone].');
    $this->assertStringContainsString('Cal us on 0113 496 0000.', $this->brief());

    $stored = Json::decode($this->controller()->text($fact)->getContent());
    $this->assertSame('Cal us on [literal:phone].', $stored['text']);

    $response = $this->save($fact, 'Call us on [literal:phone].', $stored['revision']);
    $this->assertSame(['text' => 'Call us on 0113 496 0000.'], Json::decode($response->getContent()));
    $this->assertSame('Call us on [literal:phone].', $this->reload($fact)->get('text')->value);
  }

  /**
   * A save makes one revision by the editor and leaves the rest alone.
   */
  public function testSave(): void {
    $fact = $this->fact('Open dally');
    $revision = (int) $fact->getRevisionId();
    $this->assertSame(200, $this->save($fact, " Open daily\n", $revision)->getStatusCode());

    $saved = $this->reload($fact);
    $this->assertSame('Open daily', $saved->get('text')->value);
    $this->assertGreaterThan($revision, (int) $saved->getRevisionId());
    $this->assertSame((int) $this->editor->id(), (int) $saved->getRevisionUserId());
    $this->assertSame(1, (int) $saved->getOwnerId());
    $this->assertTrue((bool) $saved->get('trusted')->value);

    // The same text again saves nothing.
    $revision = (int) $saved->getRevisionId();
    $this->assertSame(200, $this->save($saved, 'Open daily', $revision)->getStatusCode());
    $this->assertSame($revision, (int) $this->reload($fact)->getRevisionId());
  }

  /**
   * A refused save says why and changes nothing.
   */
  public function testRefused(): void {
    $fact = $this->fact('Open daily');
    $revision = (int) $fact->getRevisionId();

    $markup = $this->save($fact, 'Open <b>daily</b>', $revision);
    $this->assertSame(422, $markup->getStatusCode());
    $this->assertStringContainsString('HTML markup', Json::decode($markup->getContent())['error']);
    $this->assertSame(422, $this->save($fact, '  ', $revision)->getStatusCode());
    $this->assertSame(409, $this->save($fact, 'Open at 9', $revision - 1)->getStatusCode());
    $bad = Request::create('/', 'POST', content: '{"text": "No revision"}');
    $this->assertSame(400, $this->controller()->saveText($this->reload($fact), $bad)->getStatusCode());
    $this->assertSame('Open daily', $this->reload($fact)->get('text')->value);
    $this->assertSame($revision, (int) $this->reload($fact)->getRevisionId());

    $fact = $this->reload($fact);
    $fact->set('retired', 1)->save();
    $this->assertNull(FactController::editUrl($fact));
    $this->assertSame(409, $this->controller()->text($fact)->getStatusCode());
    $this->assertSame(409, $this->save($fact, 'Open at 9', $revision)->getStatusCode());
    $this->assertSame('Open daily', $this->reload($fact)->get('text')->value);
  }

  /**
   * Creates a trusted site fact by another account.
   */
  private function fact(string $text): AimFact {
    $fact = AimFact::create(['scope' => 'site', 'text' => $text, 'trusted' => TRUE, 'uid' => 1]);
    $fact->save();
    return $fact;
  }

  /**
   * Creates a text literal anyone with "view literals" can read.
   */
  private function createLiteral(string $key, string $value): void {
    Literal::create([
      'type' => 'text',
      'id' => $key,
      'name' => ucfirst($key),
      'value' => $value,
      'restricted' => FALSE,
      'status' => 1,
    ])->save();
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
   * Posts new text for a fact.
   */
  private function save(AimFact $fact, string $text, int $revision): JsonResponse {
    $request = Request::create('/', 'POST', content: Json::encode(['text' => $text, 'revision' => $revision]));
    return $this->controller()->saveText($this->reload($fact), $request);
  }

  /**
   * Gets the controller.
   */
  private function controller(): FactController {
    return $this->container->get('class_resolver')->getInstanceFromDefinition(FactController::class);
  }

  /**
   * Gets the brief card's HTML for the current user.
   */
  private function brief(): string {
    $controller = $this->container->get('class_resolver')->getInstanceFromDefinition(CommandController::class);
    return Json::decode($controller->brief()->getContent())['html'];
  }

}
