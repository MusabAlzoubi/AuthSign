<?php

declare(strict_types=1);

use AuthSign\Admin\AdminRoles;
use AuthSign\Admin\ArrayAdminStore;
use AuthSign\Admin\FileAdminStore;

test('roles: an account without a stored role is an admin; viewer can be set and read back', function () {
    $store = new ArrayAdminStore();
    $store->upsertAdmin('root', password_hash('pw-123456', PASSWORD_DEFAULT), true);
    assertSame(AdminRoles::ADMIN, $store->roleOf('root'));
    $store->setRole('root', AdminRoles::VIEWER);
    assertSame(AdminRoles::VIEWER, $store->roleOf('root'));
    // re-saving the password keeps the role
    $store->upsertAdmin('root', password_hash('pw-654321', PASSWORD_DEFAULT), true);
    assertSame(AdminRoles::VIEWER, $store->roleOf('root'));
});

test('roles: unknown role or unknown account is refused', function () {
    $store = new ArrayAdminStore();
    $store->upsertAdmin('root', password_hash('pw-123456', PASSWORD_DEFAULT), true);
    assertThrows(\InvalidArgumentException::class, function () use ($store) { $store->setRole('root', 'superuser'); });
    assertThrows(\InvalidArgumentException::class, function () use ($store) { $store->setRole('ghost', AdminRoles::VIEWER); });
    assertSame(AdminRoles::ADMIN, $store->roleOf('root'));
});

test('roles: the file store persists the role; old files without roles load as admin', function () {
    $dir = sys_get_temp_dir() . '/authsign-roles-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700);
    $file = $dir . '/admin.json';
    try {
        $store = new FileAdminStore($file);
        $store->upsertAdmin('alice', password_hash('pw-123456', PASSWORD_DEFAULT), true);
        $store->upsertAdmin('bob', password_hash('pw-123456', PASSWORD_DEFAULT), true);
        $store->setRole('bob', AdminRoles::VIEWER);

        $again = new FileAdminStore($file);
        assertSame(AdminRoles::ADMIN, $again->roleOf('alice'));
        assertSame(AdminRoles::VIEWER, $again->roleOf('bob'));

        // A file written by an older version has no 'role' key.
        $data = json_decode((string) file_get_contents($file), true);
        unset($data['admins']['bob']['role']);
        file_put_contents($file, json_encode($data));
        assertSame(AdminRoles::ADMIN, (new FileAdminStore($file))->roleOf('bob'));
    } finally {
        array_map('unlink', glob($dir . '/*') ?: []);
        rmdir($dir);
    }
});
