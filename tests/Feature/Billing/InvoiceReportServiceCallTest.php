<?php

use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JobPhoto;
use App\Models\Membership;
use App\Models\Property;
use App\Models\ServiceJob;
use App\Models\TaxRate;
use App\Support\Billing\DocumentPdf;
use App\Support\Billing\DocumentPrint;
use App\Support\Billing\PublicDocument;
use App\Support\PrivateMedia;
use App\Support\Reports\ServiceReport;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * December 3 task: "+ Add report" on Invoice for … / Take payment (sections 7), the "Service call" chip and its
 * setting (section 8), and a technician always going on calls (section 6).
 */

beforeEach(function () {
    Storage::fake(PrivateMedia::diskName());
    $this->company = Company::factory()->create([
        'name' => 'Doctor Appliance', 'country' => 'CA', 'timezone' => 'America/Vancouver', 'currency' => 'CAD',
    ]);
    $this->owner = memberOf($this->company, UserRole::Owner);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id]);
    $this->gst = TaxRate::factory()->create(['company_id' => $this->company->id, 'name' => 'GST', 'rate' => 5, 'is_default' => true])->id;
    $this->pst = TaxRate::factory()->create(['company_id' => $this->company->id, 'name' => 'PST', 'rate' => 7, 'is_default' => true, 'sort_order' => 1])->id;
    $customer = Customer::factory()->for($this->company)->create();
    $property = Property::factory()->for($customer)->create();
    $this->job = ServiceJob::factory()->for($property)->withVisit($this->owner)->create(['brand_id' => $this->brand->id, 'status' => 'in_progress']);
    $this->actingAs($this->owner);
});

function jobPhotoOf(ServiceJob $job, int $userId): JobPhoto
{
    return inCompany($job->company, function () use ($job, $userId) {
        $photo = new JobPhoto(['kind' => 'before', 'client_uuid' => (string) Str::uuid(), 'taken_at' => now()]);
        $photo->service_job_id = $job->id;
        $photo->user_id = $userId;
        $photo->path = "companies/{$job->company_id}/jobs/{$job->id}/photos/before.jpg";
        $photo->size = 10;
        $photo->save();

        return $photo;
    });
}

test('Invoice for … offers the job\'s photos and saves the report on the invoice and the job, into the PDF', function () {
    $before = jobPhotoOf($this->job, $this->owner->id);

    $this->get(route('jobs.take-payment', $this->job))->assertInertia(fn (Assert $page) => $page
        ->component('charges/new')
        ->where('job.photos.0.id', $before->id)
        ->where('service_call.description', 'Service call / Diagnostic')
        ->where('service_call.amount', '85.00'));

    $this->post(route('jobs.quick-invoice', $this->job), [
        'lines' => [['description' => 'Service call / Diagnostic', 'amount' => '85', 'tax_rate_ids' => [$this->gst]]],
        'amounts_include_tax' => false,
        'report_text' => 'Replaced the drain pump.',
        'report_photos' => [UploadedFile::fake()->image('after.jpg', 400, 300)],
        'report_job_photo_ids' => [$before->id],
    ])->assertRedirect();

    $invoice = inCompany($this->company, fn () => Invoice::query()->where('service_job_id', $this->job->id)->sole());
    expect($invoice->has_report)->toBeTrue()
        ->and($invoice->report_text)->toBe('Replaced the drain pump.')
        // The ticked photo and the new one; the new one is saved among the job's photos too.
        ->and(inCompany($this->company, fn () => $invoice->reportPhotos()->count()))->toBe(2)
        ->and(inCompany($this->company, fn () => JobPhoto::query()->where('service_job_id', $this->job->id)->count()))->toBe(2)
        // $85 + GST 5%, no PST.
        ->and($invoice->total)->toBe(8925);

    $html = inCompany($this->company, fn () => view('pdf.document', [
        'doc' => DocumentPrint::data($invoice, embedLogo: true),
        'url' => PublicDocument::url($invoice),
        'report' => ['text' => $invoice->report_text, 'photos' => []],
    ])->render());
    expect($html)->toContain('Replaced the drain pump.')
        ->and(inCompany($this->company, fn () => DocumentPdf::render($invoice->fresh())))->toStartWith('%PDF');
});

test('another job\'s or company\'s photo cannot be put in the report', function () {
    $other = Company::factory()->create();
    $otherOwner = memberOf($other);
    $foreignJob = ServiceJob::factory()->for(Property::factory()->for(Customer::factory()->for($other)))->create();
    $foreign = jobPhotoOf($foreignJob, $otherOwner->id);
    app(CurrentCompany::class)->forget();
    $this->actingAs($this->owner);

    $this->post(route('jobs.quick-invoice', $this->job), [
        'lines' => [['description' => 'Repair', 'amount' => '100', 'tax_rate_ids' => []]],
        'report_text' => 'Done',
        'report_job_photo_ids' => [$foreign->id],
    ])->assertRedirect();

    $invoice = inCompany($this->company, fn () => Invoice::query()->where('service_job_id', $this->job->id)->sole());
    expect(inCompany($this->company, fn () => $invoice->reportPhotos()->count()))->toBe(0)
        ->and($invoice->report_text)->toBe('Done');
});

test('Take payment of a job\'s invoice offers the report with the job\'s photos', function () {
    $photo = jobPhotoOf($this->job, $this->owner->id);
    $this->post(route('jobs.quick-invoice', $this->job), [
        'lines' => [['description' => 'Repair', 'amount' => '100', 'tax_rate_ids' => []]],
    ])->assertRedirect();
    $invoice = inCompany($this->company, fn () => Invoice::query()->where('service_job_id', $this->job->id)->sole());
    expect($invoice->has_report)->toBeFalse();

    $this->get(route('invoices.take-payment', $invoice))->assertInertia(fn (Assert $page) => $page
        ->component('payments/take')
        ->where('invoice.job_photos.0.id', $photo->id)
        ->has('service_call'));

    // The report sent after the payment keeps the ticked job photo.
    expect(inCompany($this->company, fn () => ServiceReport::addToInvoice($invoice, $this->job, 'Belt replaced', [], [$photo->id], $this->owner)))->toBeTrue()
        ->and(inCompany($this->company, fn () => $invoice->fresh()->reportPhotos()->count()))->toBe(1);
});

test('the Service call price and text are set in Company → Invoices and shown on New invoice', function () {
    $this->get(route('invoices.create', $this->job))->assertInertia(fn (Assert $page) => $page
        ->where('serviceCall', ['description' => 'Service call / Diagnostic', 'amount' => '85.00']));

    $this->put(route('company.settings.update'), [
        ...$this->get(route('company.settings.edit'))->viewData('page')['props']['company'],
        'service_call_price' => '95.50',
        'service_call_description' => 'Diagnostic visit',
    ])->assertSessionHasNoErrors();

    expect($this->company->fresh()->service_call_price)->toBe(9550);
    $this->get(route('invoices.create', $this->job))->assertInertia(fn (Assert $page) => $page
        ->where('serviceCall', ['description' => 'Diagnostic visit', 'amount' => '95.50']));
    $this->get(route('charges.create'))->assertInertia(fn (Assert $page) => $page
        ->where('service_call.amount', '95.50'));

    // Empty = back to the defaults; another company keeps its own.
    $this->put(route('company.settings.update'), [
        ...$this->get(route('company.settings.edit'))->viewData('page')['props']['company'],
        'service_call_price' => '',
        'service_call_description' => '',
    ])->assertSessionHasNoErrors();
    expect($this->company->fresh()->serviceCall())->toBe(['description' => 'Service call / Diagnostic', 'amount' => 8500]);
});

test('a technician always goes on calls, even when the flag is sent off; owners and admins can choose', function () {
    $tech = memberOf($this->company, UserRole::Technician, ['name' => 'New Tech']);
    $membership = Membership::withoutCompanyScope()->where('user_id', $tech->id)->where('company_id', $this->company->id)->sole();
    expect($membership->shows_in_calendar)->toBeTrue();

    $this->put(route('team.update', $membership), ['role' => 'technician', 'is_active' => true, 'shows_in_calendar' => false])
        ->assertSessionHasNoErrors();
    expect($membership->fresh()->shows_in_calendar)->toBeTrue();

    // Seen when booking and in the calendar.
    $this->get(route('jobs.create', ['book' => 1]))->assertInertia(fn (Assert $page) => $page
        ->where('bookingTechnicians', fn ($people) => collect($people)->pluck('name')->contains('New Tech')));

    $admin = memberOf($this->company, UserRole::Admin);
    $adminMembership = Membership::withoutCompanyScope()->where('user_id', $admin->id)->where('company_id', $this->company->id)->sole();
    $this->put(route('team.update', $adminMembership), ['role' => 'admin', 'is_active' => true, 'shows_in_calendar' => true])
        ->assertSessionHasNoErrors();
    expect($adminMembership->fresh()->shows_in_calendar)->toBeTrue();
});

test('"Add part" carries one plus: the icon, not the text', function () {
    expect(__('jobs.parts_booking.add'))->toBe('Add part');
});
