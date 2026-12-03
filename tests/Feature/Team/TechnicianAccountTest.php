<?php

use App\Enums\JobStatus;
use App\Enums\UserRole;
use App\Enums\VisitStatus;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\JobVisit;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\User;
use App\Notifications\AppAlert;
use App\Notifications\MemberInvited;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

/*
 * New technician (December 3 task, section 1): the Owner adds a technician with name, phone, email and password;
 * the technician never changes the password (no Change password, no Forgot password); the Owner resets it in Team;
 * a technician closing their job sends the Owner a push.
 */

beforeEach(function () {
    Notification::fake();
    $this->company = Company::factory()->create(['country' => 'CA', 'currency' => 'CAD', 'works_alone' => true]);
    $this->owner = memberOf($this->company, UserRole::Owner);
});

function addTechnician(array $data = [])
{
    return test()->actingAs(test()->owner)->post(route('team.store'), [
        'name' => 'Tom Tech', 'email' => 'tom@example.com', 'phone' => '(604) 555-1234', 'role' => 'technician',
        'password' => 'Technician-password-123!', 'password_confirmation' => 'Technician-password-123!',
        ...$data,
    ]);
}

test('the owner adds a technician with phone and password, no invitation, and the company stops working alone', function () {
    addTechnician()->assertRedirect(route('team.index'));

    $tom = User::where('email', 'tom@example.com')->sole();
    expect($tom->phone)->toBe('+16045551234')
        ->and(Hash::check('Technician-password-123!', $tom->password))->toBeTrue()
        ->and($tom->email_verified_at)->not->toBeNull()
        ->and($this->company->refresh()->works_alone)->toBeFalse();
    Notification::assertNotSentTo($tom, MemberInvited::class);
});

test('a new technician needs a password and only the owner adds one', function () {
    addTechnician(['password' => '', 'password_confirmation' => ''])->assertSessionHasErrors('password');

    $admin = memberOf($this->company, UserRole::Admin);
    $this->actingAs($admin)->post(route('team.store'), [
        'name' => 'X', 'email' => 'x@example.com', 'role' => 'technician',
        'password' => 'Technician-password-123!', 'password_confirmation' => 'Technician-password-123!',
    ])->assertSessionHasErrors('role');
    expect(User::where('email', 'x@example.com')->exists())->toBeFalse();
});

test('a technician cannot change the password in settings', function () {
    $tech = memberOf($this->company, UserRole::Technician, ['password' => 'Old-password-123!']);

    $this->actingAs($tech)->put(route('user-password.update'), [
        'current_password' => 'Old-password-123!', 'password' => 'New-password-456!', 'password_confirmation' => 'New-password-456!',
    ])->assertForbidden();

    expect(Hash::check('Old-password-123!', $tech->refresh()->password))->toBeTrue();
});

test('a technician gets no reset link and cannot use a reset token', function () {
    $tech = memberOf($this->company, UserRole::Technician, ['password' => 'Old-password-123!']);

    $this->post(route('password.email'), ['email' => $tech->email]);
    Notification::assertNotSentTo($tech, ResetPassword::class);

    $token = Password::broker()->createToken($tech);
    $this->post(route('password.update'), [
        'token' => $token, 'email' => $tech->email, 'password' => 'New-password-456!', 'password_confirmation' => 'New-password-456!',
    ])->assertSessionHasErrors('email');

    expect(Hash::check('Old-password-123!', $tech->refresh()->password))->toBeTrue();
});

test('an owner still gets a reset link', function () {
    $this->post(route('password.email'), ['email' => $this->owner->email]);
    Notification::assertSentTo($this->owner, ResetPassword::class);
});

test('the owner resets a technician password in team; an admin cannot', function () {
    $tech = memberOf($this->company, UserRole::Technician, ['password' => 'Old-password-123!']);
    $membership = $tech->membershipFor($this->company);

    $admin = memberOf($this->company, UserRole::Admin);
    $this->actingAs($admin)->put(route('team.reset-password', $membership), [
        'password' => 'New-password-456!', 'password_confirmation' => 'New-password-456!',
    ])->assertForbidden();

    $this->actingAs($this->owner)->put(route('team.reset-password', $membership), [
        'password' => 'New-password-456!', 'password_confirmation' => 'New-password-456!',
    ])->assertRedirect(route('team.index'));

    expect(Hash::check('New-password-456!', $tech->refresh()->password))->toBeTrue();
});

test('the owner cannot reset the password of another company technician', function () {
    $other = Company::factory()->create();
    $tech = memberOf($other, UserRole::Technician);

    $this->actingAs($this->owner)->put(route('team.reset-password', $tech->membershipFor($other)), [
        'password' => 'New-password-456!', 'password_confirmation' => 'New-password-456!',
    ])->assertNotFound();
});

test('a technician closing their job sends the owner a push with the amount', function () {
    $tech = memberOf($this->company, UserRole::Technician, ['name' => 'Tom']);
    $brand = Brand::factory()->create(['company_id' => $this->company->id]);
    $customer = Customer::factory()->for($this->company)->create();
    $job = ServiceJob::factory()->for(Property::factory()->for($customer))->create(['brand_id' => $brand->id, 'status' => JobStatus::InProgress]);
    JobVisit::factory()->for($job, 'job')->assignedTo($tech)->create([
        'scheduled_start' => now()->subHour(), 'scheduled_end' => now()->addHour(),
        'status' => VisitStatus::InProgress, 'started_at' => now()->subHour(),
    ]);

    $this->actingAs($tech)->post(route('jobs.close-out', $job), [
        'token' => 't-1', 'method' => 'cash', 'lines' => [['description' => 'Repair', 'amount' => 250]],
        'send_receipt' => false, 'request_review' => false,
    ])->assertRedirect(route('jobs.mine'));

    Notification::assertSentTo($this->owner, AppAlert::class, fn (AppAlert $alert) => $alert->kind === 'job_closed_by_technician'
        && str_contains($alert->title, "#{$job->number} closed by Tom")
        && str_contains($alert->title, '250'));
    Notification::assertNotSentTo($tech, AppAlert::class);
});

test('the owner closing a job sends no such push', function () {
    $brand = Brand::factory()->create(['company_id' => $this->company->id]);
    $customer = Customer::factory()->for($this->company)->create();
    $job = ServiceJob::factory()->for(Property::factory()->for($customer))->create(['brand_id' => $brand->id, 'status' => JobStatus::InProgress]);
    JobVisit::factory()->for($job, 'job')->assignedTo($this->owner)->create([
        'scheduled_start' => now()->subHour(), 'scheduled_end' => now()->addHour(),
        'status' => VisitStatus::InProgress, 'started_at' => now()->subHour(),
    ]);

    $this->actingAs($this->owner)->post(route('jobs.close-out', $job), ['token' => 't-1', 'method' => 'no_charge'])->assertRedirect();

    Notification::assertNothingSentTo($this->owner);
});
