<?php

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Property;
use App\Models\ServiceJob;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * December 3 task, section 4: every job note shows its author and time, and the customer's history lists all notes of
 * their jobs (date, author, job #, text).
 */
test('the customer history lists the notes of all their jobs with author, time and job number', function () {
    $company = Company::factory()->create();
    $owner = memberOf($company, UserRole::Owner, ['name' => 'Alex Smith']);
    $customer = Customer::factory()->for($company)->create(['first_name' => 'Jane']);
    $first = ServiceJob::factory()->for(Property::factory()->for($customer))->create();
    $second = ServiceJob::factory()->for(Property::factory()->for($customer))->create();
    $this->actingAs($owner);

    $this->post(route('jobs.notes.store', $first), ['body' => 'Gate code changed'])->assertSessionHasNoErrors();
    $this->post(route('jobs.notes.store', $second), ['body' => 'Dog in the yard'])->assertSessionHasNoErrors();

    $this->get(route('jobs.show', $first))->assertInertia(fn (Assert $page) => $page
        ->where('job.team_notes.0.author', 'Alex Smith')
        ->where('job.team_notes.0.at', fn ($at) => $at !== null));

    $this->get(route('customers.show', $customer))->assertInertia(fn (Assert $page) => $page
        ->has('teamNotes', 2)
        ->where('teamNotes.0.body', 'Dog in the yard')
        ->where('teamNotes.0.number', $second->number)
        ->where('teamNotes.0.author', 'Alex Smith')
        ->where('teamNotes.1.number', $first->number));
});
