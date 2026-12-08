<?php

declare(strict_types=1);

namespace Drupal\Tests\aim_tool_oauth\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\aim\Entity\AimFact;
use Drupal\aim\Entity\AimScope;
use Drupal\consumers\Entity\Consumer;
use Drupal\simple_oauth\Authentication\TokenAuthUser;
use Drupal\simple_oauth\Entities\ClientEntity;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Entity\Oauth2Token;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * What a token with the shipped aim:recall and aim:remember scopes can do.
 */
#[Group('aim')]
#[RunTestsInSeparateProcesses]
class AimGranularityTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'file',
    'image',
    'options',
    'path_alias',
    'key',
    'taxonomy',
    'views',
    'serialization',
    'ai',
    'search_api',
    'literals',
    'tool',
    'consumers',
    'simple_oauth',
    'mcp_server',
    'aim',
    'aim_tool',
    'aim_tool_oauth',
  ];

  /**
   * The OAuth client the tokens are issued to.
   */
  protected Consumer $client;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('aim_fact');
    $this->installEntitySchema('consumer');
    $this->installEntitySchema('oauth2_token');
    $this->installConfig(['simple_oauth']);
    $module_path = $this->container->get('extension.list.module')->getPath('aim_tool_oauth');
    foreach (['aim_recall', 'aim_remember'] as $id) {
      Oauth2Scope::create(Yaml::decode(file_get_contents("$module_path/config/install/simple_oauth.oauth2_scope.$id.yml")))->save();
    }
    AimScope::create(['id' => 'site', 'label' => 'Site'])->save();
    AimScope::create([
      'id' => 'user',
      'label' => 'User',
      'plugin' => 'user',
      'settings' => ['requires_account' => TRUE],
    ])->save();
    $this->client = Consumer::create(['client_id' => 'test', 'label' => 'test']);
    $this->client->save();
    // Uid 1 keeps every permission on a token; keep it out of the way.
    $this->createUser([], 'root');
  }

  /**
   * A token has its user's AIM permissions, and nothing else of theirs.
   */
  public function testTokenIsLimitedToTheUsersAimPermissions(): void {
    $user = $this->createUser([
      'access mcp server',
      'recall aim facts',
      'remember aim facts',
      'view site aim facts',
      'create site aim facts',
      'trust site aim facts',
      'administer users',
    ]);
    $token = $this->tokenAccount($user, ['aim_recall', 'aim_remember']);

    $this->assertTrue($token->hasPermission('access mcp server'));
    $this->assertTrue($token->hasPermission('recall aim facts'));
    $this->assertTrue($token->hasPermission('remember aim facts'));
    $this->assertTrue($token->hasPermission('view site aim facts'));
    $this->assertTrue($token->hasPermission('create site aim facts'));
    $this->assertTrue($token->hasPermission('trust site aim facts'));
    // The scopes name these, but the user does not hold them.
    $this->assertFalse($token->hasPermission('create user aim facts'));
    $this->assertFalse($token->hasPermission('trust user aim facts'));
    // The user holds this, but it is not AIM's.
    $this->assertFalse($token->hasPermission('administer users'));
  }

  /**
   * The recall scope alone opens no write, and remember alone no read.
   */
  public function testRecallAndRememberStaySeparate(): void {
    $user = $this->createUser([
      'access mcp server',
      'recall aim facts',
      'remember aim facts',
      'view site aim facts',
      'create site aim facts',
    ]);

    $recall = $this->tokenAccount($user, ['aim_recall']);
    $this->assertTrue($recall->hasPermission('access mcp server'));
    $this->assertTrue($recall->hasPermission('view site aim facts'));
    $this->assertFalse($recall->hasPermission('remember aim facts'));
    $this->assertFalse($recall->hasPermission('create site aim facts'));

    $remember = $this->tokenAccount($user, ['aim_remember']);
    $this->assertTrue($remember->hasPermission('access mcp server'));
    $this->assertTrue($remember->hasPermission('create site aim facts'));
    $this->assertFalse($remember->hasPermission('recall aim facts'));
    $this->assertFalse($remember->hasPermission('view site aim facts'));
  }

  /**
   * An administrator's token works in AIM but is not an admin token.
   */
  public function testAdministratorTokenIsLimitedToAim(): void {
    $admin = $this->createUser([], NULL, TRUE);
    $token = $this->tokenAccount($admin, ['aim_recall', 'aim_remember']);

    $this->assertTrue($token->hasPermission('access mcp server'));
    $this->assertTrue($token->hasPermission('create site aim facts'));
    $this->assertFalse($token->hasPermission('administer users'));
    $this->assertFalse($token->hasPermission('administer aim'));

    // A scope added later is covered without a cache rebuild.
    $this->assertFalse($token->hasPermission('create project aim facts'));
    AimScope::create(['id' => 'project', 'label' => 'Project'])->save();
    $this->assertTrue($token->hasPermission('create project aim facts'));
  }

  /**
   * The user scope's role visibility sees the token user's real roles.
   */
  public function testRoleVisibilityWorksOverToken(): void {
    $this->createRole([], 'staff');
    $this->createRole(['access mcp server', 'recall aim facts'], 'manager');
    AimScope::load('user')
      ->set('settings', ['requires_account' => TRUE, 'role_visibility' => ['manager' => ['staff']]])
      ->save();
    $staff = $this->createUser([], NULL, FALSE, ['roles' => ['staff']]);
    $manager = $this->createUser([], NULL, FALSE, ['roles' => ['manager']]);
    $outsider = $this->createUser(['access mcp server', 'recall aim facts']);
    $fact = AimFact::create(['scope' => 'user', 'user' => $staff->id(), 'text' => 'Works on Mondays.']);
    $fact->save();

    $this->assertContains('manager', $this->tokenAccount($manager, ['aim_recall'])->getRoles());
    $this->assertTrue($fact->access('view', $this->tokenAccount($manager, ['aim_recall'])));
    $this->assertNotContains('manager', $this->tokenAccount($outsider, ['aim_recall'])->getRoles());
    $this->assertFalse($fact->access('view', $this->tokenAccount($outsider, ['aim_recall'])));
  }

  /**
   * Issues a token and makes its account the current user.
   *
   * @param \Drupal\user\UserInterface $user
   *   The user who authorized it.
   * @param string[] $scopes
   *   The OAuth scope IDs.
   *
   * @return \Drupal\simple_oauth\Authentication\TokenAuthUser
   *   The token account.
   */
  protected function tokenAccount(UserInterface $user, array $scopes): TokenAuthUser {
    $token = Oauth2Token::create([
      'bundle' => 'access_token',
      'value' => $this->randomMachineName(),
      'client' => $this->client,
      'client_id' => $this->client->getClientId(),
      'auth_user_id' => $user->id(),
      'scopes' => array_map(static fn (string $id): array => ['scope_id' => $id], $scopes),
      'expire' => $this->container->get('datetime.time')->getRequestTime() + 300,
    ]);
    $token->save();
    $account = new TokenAuthUser(
      $this->container->get('permission_checker'),
      $token,
      $this->container->get('psr7.http_message_factory'),
      $this->container->get('request_stack'),
      new ClientEntity($this->client),
    );
    $this->container->get('current_user')->setAccount($account);
    return $account;
  }

}
