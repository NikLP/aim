<?php

/**
 * @file
 * Makes or removes the throwaway user for mcp-retest.mjs.
 *
 * Make: drush php:script mcp-retest-user.php -- <role id>
 * Remove, with its facts, tokens and client:
 * drush php:script mcp-retest-user.php -- --remove.
 */

use Drupal\user\Entity\User;

// Drush sets $extra to the arguments after "--".
$arg = $extra[0] ?? NULL;
if ($arg === NULL) {
  throw new \InvalidArgumentException('Give a role ID, or --remove.');
}
$manager = \Drupal::entityTypeManager();
if ($arg !== '--remove') {
  $password = \Drupal::service('password_generator')->generate(20);
  User::create([
    'name' => 't_mcp_retest',
    'mail' => 't_mcp_retest@example.invalid',
    'pass' => $password,
    'status' => 1,
    'roles' => [$arg],
  ])->save();
  echo "t_mcp_retest $password\n";
  return;
}
$accounts = $manager->getStorage('user')->loadByProperties(['name' => 't_mcp_retest']);
foreach ($accounts as $account) {
  foreach (['aim_fact' => 'uid', 'oauth2_token' => 'auth_user_id'] as $type => $field) {
    $storage = $manager->getStorage($type);
    $entities = $storage->loadByProperties([$field => $account->id()]);
    $storage->delete($entities);
    echo $type . ': ' . count($entities) . " removed\n";
  }
  $account->delete();
}
$clients = $manager->getStorage('consumer')->loadByProperties(['label' => 't_client']);
$manager->getStorage('consumer')->delete($clients);
echo 'users: ' . count($accounts) . ', clients: ' . count($clients) . " removed\n";
