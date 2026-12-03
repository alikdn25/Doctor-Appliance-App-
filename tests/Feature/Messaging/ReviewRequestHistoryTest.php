<?php

use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Customer;
use App\Models\GoogleProfile;
use App\Models\Invoice;
use App\Models\Property;
use App\Models\ReviewRequestSend;
use App\Models\ServiceJob;
use App\Support\Tenancy\CurrentCompany;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * December 3 task, section 8: "Request review" on every closed job and every invoice, any number of times, with the
 * history of sends and link clicks.
 */
beforeEach(function () {
    Mail::fake();
    $this->company = Company::factory()->create();
    $this->owner = memberOf($this->company, UserRole::Owner);
    $this->brand = Brand::factory()->create(['company_id' => $this->company->id]);
    $this->profile = inCompany($this->company, fn () => GoogleProfile::create(['label' => 'Surrey', 'review_url' => 'https://g.page/r/surrey/review']));
    $customer = Customer::factory()->for($this->company)->withEmail('jane@example.com')->create(['first_name' => 'Jane']);
    $this->job = ServiceJob::factory()->for(Property::factory()->for($customer))->create(['brand_id' => $this->brand->id, 'status' => 'completed']);
    $this->actingAs($this->owner);
});

test('an invoice can request a review again and again; every send has its own tracked link', function () {
    $this->post(route('invoices.store', $this->job), documentPayload())->assertSessionHasNoErrors();
    $invoice = inCompany($this->company, fn () => Invoice::sole());
    $payload = ['google_profile_id' => $this->profile->id, 'email' => 'jane@example.com'];

    $this->post(route('invoices.review-request', $invoice), $payload)->assertSessionHasNoErrors();
    $this->post(route('invoices.review-request', $invoice), $payload)->assertSessionHasNoErrors();

    $sends = inCompany($this->company, fn () => ReviewRequestSend::query()->orderBy('id')->get());
    expect($sends)->toHaveCount(2)
        ->and($sends[0]->invoice_id)->toBe($invoice->id)
        ->and($sends[0]->token)->not->toBe($sends[1]->token);

    // The customer clicks the second link: only that send is marked.
    app(CurrentCompany::class)->forget();
    auth()->logout();
    $this->get(route('reviews.go', ['token' => $sends[1]->token, 'profile' => $this->profile->id]))
        ->assertRedirect('https://g.page/r/surrey/review');

    $this->actingAs($this->owner);
    $this->get(route('invoices.show', $invoice))->assertInertia(fn (Assert $page) => $page
        ->has('reviewPrompt.history', 2)
        ->where('reviewPrompt.history.0.clicked_at', fn ($v) => $v !== null)
        ->where('reviewPrompt.history.1.clicked_at', null));
    expect(inCompany($this->company, fn () => $this->job->fresh()->review_clicked_at))->not->toBeNull();
});

test('a closed job offers Request review and sends it without an invoice', function () {
    // Not closed yet: no button and no sending.
    $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page->where('reviewPrompt', null));
    $this->post(route('jobs.review-request', $this->job), ['google_profile_id' => $this->profile->id, 'email' => 'jane@example.com'])->assertStatus(422);

    inCompany($this->company, fn () => $this->job->forceFill(['closed_at' => now()])->save());
    $this->get(route('jobs.show', $this->job))->assertInertia(fn (Assert $page) => $page
        ->where('reviewPrompt.url', route('jobs.review-request', $this->job))
        ->where('reviewPrompt.email', 'jane@example.com'));

    $this->post(route('jobs.review-request', $this->job), ['google_profile_id' => $this->profile->id, 'email' => 'jane@example.com'])->assertSessionHasNoErrors();
    $this->post(route('jobs.review-request', $this->job), ['google_profile_id' => $this->profile->id, 'email' => 'jane@example.com'])->assertSessionHasNoErrors();

    expect(inCompany($this->company, fn () => ReviewRequestSend::query()->where('service_job_id', $this->job->id)->whereNull('invoice_id')->count()))->toBe(2);
});

test('a technician not on the job cannot request a review for it', function () {
    inCompany($this->company, fn () => $this->job->forceFill(['closed_at' => now()])->save());
    $this->actingAs(memberOf($this->company, UserRole::Technician));

    $this->post(route('jobs.review-request', $this->job), ['google_profile_id' => $this->profile->id, 'email' => 'jane@example.com'])->assertForbidden();
});
