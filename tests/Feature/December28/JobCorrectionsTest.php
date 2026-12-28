<?php

use App\Enums\UserRole;
use App\Models\Appliance;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerPhone;
use App\Models\JobVisit;
use App\Models\Message;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\User;
use App\Notifications\AppAlert;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * "Can edit jobs" (December 28 task): a technician corrects the jobs they are on, everybody on the job reads what was
 * changed, and the Owner gets one notice.
 */

beforeEach(function () {
    $this->travelTo('2026-12-02 20:00:00');
    $this->company = Company::factory()->create(['timezone' => 'America/Vancouver', 'country' => 'CA', 'currency' => 'CAD', 'locale' => 'en-CA', 'works_alone' => false]);
    $this->owner = memberOf($this->company, UserRole::Owner, ['name' => 'Olga']);
    $this->admin = memberOf($this->company, UserRole::Admin, ['name' => 'Ada']);
    $this->anton = memberOf($this->company, UserRole::Technician, ['name' => 'Anton']);
    $this->sam = memberOf($this->company, UserRole::Technician, ['name' => 'Sam']);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id]);
    $this->customer = Customer::factory()->for($this->company)->withPhone('604-555-0101')->withEmail('shez@example.com')->create(['first_name' => 'Shez', 'last_name' => null]);
    $this->property = Property::factory()->for($this->customer)->create(['line1' => '12 Main St', 'city' => 'Surrey', 'unit' => '1', 'gate_code' => null, 'country' => 'CA']);
    $this->appliance = Appliance::factory()->for($this->property)->create(['type' => 'dryer', 'manufacturer' => 'LG', 'model_number' => 'OLD1', 'serial_number' => null]);
    $this->job = ServiceJob::factory()->for($this->property)->withAppliances([$this->appliance])->withVisit($this->anton)
        ->create(['brand_id' => $this->brand->id, 'number' => 1107, 'description' => 'No heat']);
    $this->sams = ServiceJob::factory()->for($this->property)->withVisit($this->sam)->create(['brand_id' => $this->brand->id]);
    $other = Company::factory()->create();
    $this->stranger = inCompany($other, fn () => memberOf($other, UserRole::Owner));
    $this->actingAs($this->anton);
});

function history(User $user, ServiceJob $job): array
{
    return test()->actingAs($user)->getJson(route('history.show', ['type' => 'job', 'id' => $job->id]))->assertOk()->json('entries');
}

/** "field: old → new" of every entry. */
function changesOf(array $entries): array
{
    return collect($entries)->flatMap(fn ($e) => collect($e['fields'])->map(fn ($f) => "{$e['who']}|{$f['field']}: {$f['old']} → {$f['new']}"))->all();
}

function phoneOf(Customer $customer): CustomerPhone
{
    return CustomerPhone::withoutCompanyScope()->where('customer_id', $customer->id)->sole();
}

test('a technician corrects everything written in their job', function () {
    $visit = JobVisit::withoutCompanyScope()->where('service_job_id', $this->job->id)->sole();
    $this->put(route('jobs.details', $this->job), [
        'first_name' => 'Shezad', 'last_name' => 'Khan', 'email' => 'new@example.com',
        'phones' => [['id' => phoneOf($this->customer)->id, 'number' => '604-555-0199'], ['id' => null, 'number' => '604-555-0777']],
        'address' => 'current', 'line1' => '14 Main St', 'unit' => '5', 'city' => 'Surrey', 'country' => 'CA', 'gate_code' => '#42',
        'property_id' => $this->property->id,
        'occupant' => ['enabled' => true, 'name' => 'Tina', 'phone' => '604-555-0202'],
        'description' => 'Drum does not turn', 'notes' => 'Ring twice',
        'date' => '2026-12-05', 'start_time' => '09:00', 'end_time' => '11:00',
    ])->assertSessionHasNoErrors()->assertRedirect();
    $this->put(route('jobs.appliances.update', [$this->job, $this->appliance]), ['type' => 'washer', 'manufacturer' => 'Blomberg', 'model_number' => 'NEW2', 'serial_number' => 'S1'])->assertSessionHasNoErrors();
    $this->putJson(route('jobs.instructions', $this->job), ['notes' => 'Ring once'])->assertOk();

    expect($this->customer->fresh())->first_name->toBe('Shezad')->last_name->toBe('Khan')
        ->and(CustomerPhone::withoutCompanyScope()->where('customer_id', $this->customer->id)->orderBy('id')->pluck('number')->all())->toBe(['+16045550199', '+16045550777'])
        ->and($this->property->fresh())->line1->toBe('14 Main St')->unit->toBe('5')->gate_code->toBe('#42')->site_contact_name->toBe('Tina')
        ->and($this->job->fresh())->property_id->toBe($this->property->id)->notes->toBe('Ring once')
        ->and($this->appliance->fresh())->manufacturer->toBe('Blomberg')->model_number->toBe('NEW2')
        ->and($visit->fresh()->scheduled_start->timezone('America/Vancouver')->format('Y-m-d H:i'))->toBe('2026-12-05 09:00')
        // Still the same person on it.
        ->and($visit->assignees()->pluck('users.id')->all())->toBe([$this->anton->id]);
});

test('a closed job is corrected too: the last visit gets the time, no new one is booked', function () {
    $visit = JobVisit::withoutCompanyScope()->where('service_job_id', $this->job->id)->sole();
    $visit->forceFill(['status' => 'completed'])->save();
    $this->job->forceFill(['status' => 'completed', 'completed_at' => now(), 'closed_at' => now()])->save();

    $this->put(route('jobs.details', $this->job), ['first_name' => 'Zed', 'date' => '2026-12-01', 'start_time' => '13:00', 'end_time' => '15:00'])->assertSessionHasNoErrors();

    expect(JobVisit::withoutCompanyScope()->where('service_job_id', $this->job->id)->count())->toBe(1)
        ->and($visit->fresh()->scheduled_start->timezone('America/Vancouver')->format('Y-m-d H:i'))->toBe('2026-12-01 13:00')
        ->and($this->job->fresh()->status->value)->toBe('completed');
});

test('nothing goes to the customer without the box', function () {
    Mail::fake();
    $this->put(route('jobs.details', $this->job), ['first_name' => 'Zed', 'date' => '2026-12-05', 'start_time' => '09:00', 'end_time' => '11:00'])->assertSessionHasNoErrors();

    Mail::assertNothingOutgoing();
    expect(Message::withoutCompanyScope()->where('customer_id', $this->customer->id)->where('direction', 'outbound')->exists())->toBeFalse();
});

test('not somebody else\'s job, and not with the switch off', function () {
    $this->put(route('jobs.details', $this->sams), ['first_name' => 'X'])->assertForbidden();
    $this->putJson(route('jobs.instructions', $this->sams), ['notes' => 'X'])->assertForbidden();

    $this->actingAs($this->owner)->put(route('technicians.edit-jobs', $this->anton->membershipFor($this->company)), ['can_edit_jobs' => false])->assertRedirect();
    $this->actingAs($this->anton->fresh());
    $this->put(route('jobs.details', $this->job), ['first_name' => 'X'])->assertForbidden();
    $this->putJson(route('jobs.instructions', $this->job), ['notes' => 'X'])->assertForbidden();
    $this->put(route('jobs.address', $this->job), ['line1' => '1 X', 'city' => 'Y', 'country' => 'CA'])->assertForbidden();
    $this->put(route('jobs.appliances.update', [$this->job, $this->appliance]), ['manufacturer' => 'Miele', 'model_number' => 'OLD1'])->assertForbidden();
    // Reading the plate on site still fills what is empty.
    $this->put(route('jobs.appliances.update', [$this->job, $this->appliance]), ['manufacturer' => 'LG', 'model_number' => 'OLD1', 'serial_number' => 'S9'])->assertRedirect();
    expect($this->appliance->fresh()->serial_number)->toBe('S9')->and($this->customer->fresh()->first_name)->toBe('Shez');
    $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page->where('can.correct', false)->where('can.renameCustomer', false)->where('can.update', false));
});

test('only the Owner sets the switch; it is on for everybody at first', function () {
    $membership = $this->sam->membershipFor($this->company);
    expect($membership->can_edit_jobs)->toBeTrue();
    foreach ([$this->admin, $this->anton] as $person) {
        $this->actingAs($person)->put(route('technicians.edit-jobs', $membership), ['can_edit_jobs' => false])->assertForbidden();
    }
    // A stranger's company does not find the person at all.
    $this->actingAs($this->stranger)->put(route('technicians.edit-jobs', $membership), ['can_edit_jobs' => false])->assertNotFound();
    expect(DB::table('company_user')->where('id', $membership->id)->value('can_edit_jobs'))->toBeTrue();
});

test('the right gives nothing else: no deleting, handing over, assigning, shares or payouts', function () {
    $membership = $this->anton->membershipFor($this->company);
    $other = Property::factory()->for($this->customer)->create(['is_primary' => false]);

    $this->delete(route('jobs.destroy', $this->job))->assertForbidden();
    $this->post(route('jobs.restore', $this->job))->assertForbidden();
    $this->put(route('jobs.technician', $this->job), ['user_ids' => [$this->sam->id]])->assertForbidden();
    $this->put(route('jobs.details', $this->job), ['technician_ids' => [$this->sam->id]])->assertForbidden();
    $this->put(route('jobs.details', $this->job), ['property_id' => $other->id])->assertForbidden();
    $this->put(route('team.payouts.share', [$membership, $this->job]), ['share_type' => 'percent', 'share_value' => 90])->assertForbidden();
    $this->post(route('team.payouts.store', $membership), [])->assertForbidden();
    expect($this->job->fresh()->trashed())->toBeFalse()->and($this->job->fresh()->isAssigned($this->anton))->toBeTrue();
});

test('another company sees nothing', function () {
    $this->actingAs($this->stranger);
    $this->put(route('jobs.details', $this->job), ['first_name' => 'X'])->assertNotFound();
    $this->getJson(route('history.show', ['type' => 'job', 'id' => $this->job->id]))->assertNotFound();
});

test('a phone corrected from the job is in the history of everyone who opens it', function () {
    $sales = memberOf($this->company, UserRole::Sales, ['name' => 'Sally']);
    $this->job->forceFill(['created_by' => $sales->id])->save();
    $this->put(route('jobs.details', $this->job), ['phone' => '604-555-0199'])->assertSessionHasNoErrors();

    foreach ([$this->owner, $this->admin, $this->anton, $sales] as $person) {
        $entry = collect(history($person, $this->job))->firstWhere('type', 'phone');
        expect($entry)->who->toBe('Anton')->at->not->toBeNull()
            ->and($entry['fields'][0])->toMatchArray(['field' => 'Number', 'old' => '+1 (604) 555-0101', 'new' => '+1 (604) 555-0199']);
    }
    // Sam is not on this job; the same customer's other job says nothing of it.
    $this->actingAs($this->sam)->getJson(route('history.show', ['type' => 'job', 'id' => $this->job->id]))->assertForbidden();
    expect(collect(history($this->sam, $this->sams))->firstWhere('type', 'phone'))->toBeNull();
});

test('only the Owner reads costs, shares and the company\'s expenses; a technician their own expense', function () {
    $this->actingAs($this->owner)->post(route('jobs.my-expenses.store', $this->job), ['lines' => [['description' => 'Company pump', 'amount' => '77.00']]])->assertSessionHasNoErrors();
    $this->actingAs($this->anton)->post(route('jobs.my-expenses.store', $this->job), ['lines' => [['description' => 'Antons hose', 'amount' => '11.00']]])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post(route('jobs.costs.store', $this->job), ['description' => 'Secret coil', 'quantity' => '1', 'unit_cost' => '33.00'])->assertSessionHasNoErrors();

    $all = fn (User $user) => json_encode(history($user, $this->job));
    expect($all($this->owner))->toContain('Company pump', 'Antons hose', 'Secret coil')
        ->and($all($this->anton))->toContain('Antons hose')->not->toContain('Company pump')->not->toContain('Secret coil')
        ->and($all($this->admin))->not->toContain('Company pump')->not->toContain('Antons hose')->not->toContain('Secret coil');
});

test('the company log and other records stay the Owner\'s, and an entry is never changed or removed', function () {
    $this->getJson(route('history.show', ['type' => 'customer', 'id' => $this->customer->id]))->assertForbidden();
    $this->actingAs($this->admin)->getJson(route('history.show', ['type' => 'customer', 'id' => $this->customer->id]))->assertForbidden();
    $this->actingAs($this->owner)->put(route('jobs.details', $this->job), ['first_name' => 'Zed'])->assertSessionHasNoErrors();

    $log = AuditLog::query()->latest('id')->first();
    expect(fn () => $log->update(['action' => 'x']))->toThrow(LogicException::class)
        ->and(fn () => $log->delete())->toThrow(LogicException::class);
});

test('the Owner gets one notice for the corrections of five minutes, opening the history', function () {
    Notification::fake();
    $this->put(route('jobs.details', $this->job), ['phone' => '604-555-0199'])->assertSessionHasNoErrors();
    $this->artisan('jobs:correction-alerts');
    Notification::assertNothingSentTo($this->owner);

    $this->travel(2)->minutes();
    $this->put(route('jobs.address', $this->job), ['line1' => '99 Oak Ave', 'city' => 'Surrey', 'country' => 'CA'])->assertSessionHasNoErrors();
    $this->put(route('jobs.details', $this->job), ['phone' => '604-555-0188'])->assertSessionHasNoErrors();
    $this->travel(3)->minutes();
    $this->artisan('jobs:correction-alerts');
    $this->artisan('jobs:correction-alerts');

    Notification::assertSentToTimes($this->owner, AppAlert::class, 1);
    Notification::assertSentTo($this->owner, AppAlert::class, fn (AppAlert $alert) => $alert->body === 'Anton changed job #1107 (Shez): phone, address'
        && $alert->url === route('jobs.show', ['job' => $this->job, 'tab' => 'history']));

    // Later corrections are a new notice.
    $this->put(route('jobs.details', $this->job), ['first_name' => 'Zed'])->assertSessionHasNoErrors();
    $this->travel(5)->minutes();
    $this->artisan('jobs:correction-alerts');
    Notification::assertSentToTimes($this->owner, AppAlert::class, 2);
});

test('the Owner\'s own corrections and usual field work send nothing', function () {
    Notification::fake();
    $this->put(route('jobs.appliances.update', [$this->job, $this->appliance]), ['manufacturer' => 'LG', 'model_number' => 'OLD1', 'serial_number' => 'S9'])->assertRedirect();
    $this->actingAs($this->owner)->put(route('jobs.details', $this->job), ['first_name' => 'Zed', 'phone' => '604-555-0199'])->assertSessionHasNoErrors();
    $this->travel(6)->minutes();
    $this->artisan('jobs:correction-alerts');

    Notification::assertNothingSentTo($this->owner);
});
