<?php

declare(strict_types=1);

/**
 * @file
 * Script to fix roles in Drupal
 */

$entity_type_manager = Drupal::entityTypeManager();
$role_storage = $entity_type_manager->getStorage('user_role');

/**
 * @var \Drupal\user\RoleInterface[] $roles
 */
$roles = $role_storage->loadMultiple();

foreach ($roles as $role) {
    if ($role->get('is_admin') === null) {
        $role->set('is_admin', false);
        $role->save();
        print "Updated {$role->id()}\n";
    }
}
