<?php

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Customer;
use App\Support\PhoneNumber;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * December 3 task, section 11: phones are shown as (604) 555-1234 without "+1"; stored in E.164 for SMS; the last 4
 * digits still find the customer.
 */
test('a phone of the company country is shown in the national format, stored in E.164 and found by its last digits', function () {
    $company = Company::factory()->create(['country' => 'CA']);
    $owner = memberOf($company, UserRole::Owner);
    $customer = Customer::factory()->for($company)->withPhone('+1 604 555 1234')->create(['first_name' => 'Anna']);

    expect(PhoneNumber::display('+16045551234', 'CA'))->toBe('(604) 555-1234')
        ->and(PhoneNumber::display('+16045551234', 'US'))->toBe('(604) 555-1234')
        ->and(inCompany($company, fn () => $customer->primaryPhone()->value('number')))->toBe('+16045551234');

    $this->actingAs($owner)->get(route('customers.index', ['search' => '1234']))->assertInertia(fn (Assert $page) => $page
        ->where('customers.data.0.id', $customer->id));
});
