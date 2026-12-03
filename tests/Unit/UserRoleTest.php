<?php

use App\Enums\UserRole;

test('Owner, Admin, Technician and Sales are assignable', function () {
    expect(UserRole::assignable())->toBe([UserRole::Owner, UserRole::Admin, UserRole::Technician, UserRole::Sales]);
});

test('Owner and Admin require two-factor authentication', function (UserRole $role, bool $required) {
    expect($role->requiresTwoFactor())->toBe($required);
})->with([
    [UserRole::Owner, true],
    [UserRole::Admin, true],
    [UserRole::Technician, false],
    [UserRole::Subcontractor, false],
    [UserRole::Collector, false],
]);
