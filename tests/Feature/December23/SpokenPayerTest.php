<?php

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\Customer;
use App\Support\Ai\SpokenPayer;
use Tests\Fakes\FakeAiTransport;

/**
 * December 23 task, section 5.6: who called, who pays and who goes together, from what was said or typed.
 */
beforeEach(function () {
    $this->company = Company::factory()->create(['country' => 'CA', 'works_alone' => false]);
    $this->owner = memberOf($this->company, UserRole::Owner, ['name' => 'Olga Owner']);
    $this->alex = memberOf($this->company, UserRole::Technician, ['name' => 'Alex Tech']);
    config(['ai.key' => null]);
    $this->actingAs($this->owner);
});

function spoken23(string $text, array $raw = []): array
{
    return inCompany(test()->company, fn () => SpokenPayer::read($raw, $text, test()->company, test()->owner));
}

test('the role is read from the words', function (string $text, ?string $role) {
    expect(spoken23($text)['customer_role'])->toBe($role);
})->with([
    ['Tenant Maria called, washer leaks', 'tenant'],
    ['Landlord Leo, dryer', 'owner'],
    ['Owner Leo, dryer', 'owner'],
    ['Звонил тенант Мария', 'tenant'],
    ['Звонил жилец, течёт стиралка', 'tenant'],
    ['Лендлорд Лев, сушилка', 'owner'],
    ['Звонил хозяин квартиры', 'owner'],
    ['My tenant Anna lives there', 'owner'],
    ['Maria, washer leaks', null],
]);

test('"bill to", the manager and the company in two languages', function (string $text, string $company, string $manager) {
    $bill = spoken23($text)['bill_to'];
    expect($bill['kind'])->toBe('company')->and($bill['company_name'])->toBe($company)->and($bill['manager'])->toBe($manager);
})->with([
    ['Tenant Maria, bill to Harbour Strata, manager Linda Park', 'Harbour Strata', 'Linda Park'],
    ['Жилец Мария, счёт на компанию Harbour Strata, менеджер Линда', 'Harbour Strata', 'Линда'],
]);

test('a saved company is found by its name', function () {
    $saved = inCompany($this->company, fn () => Customer::factory()->for($this->company)->create(['company_name' => 'Harbour Strata']));

    expect(spoken23('bill to harbour strata')['bill_to']['customer_id'])->toBe($saved->id);
});

test('two addresses: the work goes to the job site, the invoice to the billing address', function () {
    $blank = ['line1' => '', 'unit' => '', 'city' => '', 'region' => '', 'postal_code' => ''];
    FakeAiTransport::install(fn () => [
        'first_name' => 'Maria', 'last_name' => 'Garcia', 'company_name' => null, 'phone' => '604 555 0142', 'email' => null,
        'job_address' => [...$blank, 'line1' => '295 Guildford Way', 'city' => 'Port Moody'], 'billing_address' => $blank,
        'occupant_name' => null, 'occupant_phone' => null, 'access_notes' => null, 'appliance_type' => 'washer', 'appliance_brand' => null, 'problem' => 'Leaks',
        'customer_role' => 'tenant', 'bill_to_kind' => 'company', 'bill_to_name' => 'Harbour Strata', 'bill_to_manager' => 'Linda Park', 'bill_to_phone' => '604 555 0199', 'bill_to_email' => '',
        'bill_to_address' => [...$blank, 'line1' => '700 W Georgia St', 'city' => 'Vancouver'], 'together_with' => ['Alex Tech'],
    ]);

    $this->postJson(route('jobs.parse-message'), ['text' => 'Tenant Maria, 295 Guildford Way, washer leaks, bill to Harbour Strata, billing address 700 W Georgia St, manager Linda Park'])
        ->assertOk()
        ->assertJsonPath('fields.job_address.line1', '295 Guildford Way')
        ->assertJsonPath('fields.customer_role', 'tenant')
        ->assertJsonPath('fields.bill_to.billing.line1', '700 W Georgia St')
        ->assertJsonPath('fields.bill_to.manager', 'Linda Park')
        ->assertJsonPath('fields.bill_to.phone', '+16045550199')
        ->assertJsonPath('fields.bill_to.same_as_site', false)
        ->assertJsonPath('fields.together_ids', [$this->owner->id, $this->alex->id]);
});

test('"we go together with {name}" names me and the other person', function (string $text) {
    expect(spoken23($text)['together_ids'])->toBe([$this->owner->id, $this->alex->id]);
})->with(['Tomorrow at 9, we go together with Alex', 'Завтра в 9, едем вместе с Alex']);

test('a name nobody has puts nobody on the job', function () {
    expect(spoken23('we go together with Boris')['together_ids'])->toBe([]);
});
