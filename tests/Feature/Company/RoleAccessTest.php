<?php

use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\Company;
use App\Models\TaxRate;

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id]);
    $this->tax = TaxRate::factory()->create(['company_id' => $this->company->id]);
});

test('owners can open every company page', function () {
    $this->actingAs(memberOf($this->company, UserRole::Owner));

    $this->get(route('dashboard'))->assertOk();
    $this->get(route('brands.index'))->assertOk();
    $this->get(route('brands.create'))->assertOk();
    $this->get(route('team.index'))->assertOk();
    $this->get(route('taxes.index'))->assertOk();
    $this->get(route('company.settings.edit'))->assertOk();
});

test('admins can manage technicians but cannot change brands taxes or company settings', function () {
    $this->actingAs(memberOf($this->company, UserRole::Admin));

    $this->get(route('dashboard'))->assertOk();
    $this->get(route('brands.index'))->assertOk();
    $this->get(route('brands.edit', $this->brand))->assertOk();
    $this->get(route('taxes.index'))->assertOk();

    $this->get(route('brands.create'))->assertForbidden();
    $this->post(route('brands.store'), ['name' => 'X'])->assertForbidden();
    $this->put(route('brands.update', $this->brand), ['name' => 'X'])->assertForbidden();
    $this->delete(route('brands.destroy', $this->brand))->assertForbidden();
    $this->post(route('taxes.store'), ['name' => 'X', 'rate' => 1])->assertForbidden();
    $this->put(route('taxes.update', $this->tax), ['name' => 'X', 'rate' => 1])->assertForbidden();
    $this->get(route('team.index'))->assertOk();
    $this->post(route('team.store'), [])->assertSessionHasErrors(['name', 'email', 'role']);
    $this->get(route('company.settings.edit'))->assertForbidden();
    $this->put(route('company.settings.update'), [])->assertForbidden();
});

test('technicians only get the dashboard', function () {
    $this->actingAs(memberOf($this->company, UserRole::Technician));

    $this->get(route('dashboard'))->assertOk();

    $this->get(route('brands.index'))->assertForbidden();
    $this->get(route('brands.edit', $this->brand))->assertForbidden();
    $this->get(route('team.index'))->assertForbidden();
    $this->get(route('taxes.index'))->assertForbidden();
    $this->get(route('company.settings.edit'))->assertForbidden();
});

test('the shared permissions match the role', function (UserRole $role, array $can) {
    $this->actingAs(memberOf($this->company, $role))
        ->get(route('dashboard'))
        ->assertInertia(fn ($page) => $page->where('auth.can', $can));
})->with([
    'owner' => [UserRole::Owner, ['createInvoices' => true, 'createJobs' => true, 'bookJobs' => true, 'quickBooking' => true, 'useAssistant' => true, 'runAppReview' => true, 'createTasks' => true, 'takeCharges' => true, 'viewCustomers' => true, 'viewMessageInbox' => true, 'viewBusinessExpenses' => true, 'viewJobs' => true, 'viewInvoices' => true, 'viewMyJobs' => true, 'viewCalendar' => true, 'viewMap' => true, 'manageCatalog' => true, 'manageCompany' => true, 'viewBrands' => true, 'manageTeam' => true, 'viewTaxes' => true, 'viewTrash' => true, 'viewChangeLog' => true, 'viewCabinet' => false, 'managePayouts' => true, 'useShoppingList' => true, 'isSales' => false]],
    'admin' => [UserRole::Admin, ['createInvoices' => true, 'createJobs' => true, 'bookJobs' => true, 'quickBooking' => true, 'useAssistant' => false, 'runAppReview' => false, 'createTasks' => true, 'takeCharges' => true, 'viewCustomers' => true, 'viewMessageInbox' => true, 'viewBusinessExpenses' => true, 'viewJobs' => true, 'viewInvoices' => true, 'viewMyJobs' => true, 'viewCalendar' => true, 'viewMap' => true, 'manageCatalog' => true, 'manageCompany' => false, 'viewBrands' => true, 'manageTeam' => true, 'viewTaxes' => true, 'viewTrash' => true, 'viewChangeLog' => false, 'viewCabinet' => false, 'managePayouts' => false, 'useShoppingList' => true, 'isSales' => false]],
    'technician' => [UserRole::Technician, ['createInvoices' => true, 'createJobs' => false, 'bookJobs' => false, 'quickBooking' => false, 'useAssistant' => false, 'runAppReview' => false, 'createTasks' => true, 'takeCharges' => true, 'viewCustomers' => false, 'viewMessageInbox' => false, 'viewBusinessExpenses' => true, 'viewJobs' => false, 'viewInvoices' => false, 'viewMyJobs' => true, 'viewCalendar' => true, 'viewMap' => true, 'manageCatalog' => false, 'manageCompany' => false, 'viewBrands' => false, 'manageTeam' => false, 'viewTaxes' => false, 'viewTrash' => false, 'viewChangeLog' => false, 'viewCabinet' => true, 'managePayouts' => false, 'useShoppingList' => true, 'isSales' => false]],
]);

test('guests are sent to the login page', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
    $this->get(route('brands.index'))->assertRedirect(route('login'));
    $this->get(route('admin.companies.index'))->assertRedirect(route('login'));
});
