<?php

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\ShoppingListItem;
use App\Services\AI\Assistant\AssistantTools;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Each person's own shopping list (December 3 task, section 14): add, quantity and store, bought goes down,
 * Clear bought, edit and remove; nobody else sees it, the Owner included.
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->owner = memberOf($this->company, UserRole::Owner);
    $this->tech = memberOf($this->company, UserRole::Technician);
});

test('a person adds, ticks, edits, removes and clears bought items', function () {
    $this->actingAs($this->tech);
    $this->post(route('shopping-list.store'), ['title' => 'Milk'])->assertRedirect();
    $this->post(route('shopping-list.store'), ['title' => 'Screws', 'quantity' => '2 boxes', 'store' => 'Home Depot'])->assertRedirect();
    $this->post(route('shopping-list.store'), ['title' => ''])->assertSessionHasErrors('title');

    $milk = ShoppingListItem::query()->withoutGlobalScopes()->where('title', 'Milk')->sole();
    $this->patch(route('shopping-list.update', $milk), ['bought' => true])->assertRedirect();

    $this->get(route('shopping-list.index'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('shopping/index')
        ->where('items.0.title', 'Screws')->where('items.0.store', 'Home Depot')
        ->where('items.1.title', 'Milk')->where('items.1.bought', true));

    $screws = ShoppingListItem::query()->withoutGlobalScopes()->where('title', 'Screws')->sole();
    $this->patch(route('shopping-list.update', $screws), ['title' => 'Wood screws', 'quantity' => '3'])->assertRedirect();
    expect($screws->refresh()->title)->toBe('Wood screws')->and($screws->quantity)->toBe('3');

    $this->post(route('shopping-list.clear-bought'))->assertRedirect();
    expect(ShoppingListItem::query()->withoutGlobalScopes()->pluck('title')->all())->toBe(['Wood screws']);

    $this->delete(route('shopping-list.destroy', $screws))->assertRedirect();
    expect(ShoppingListItem::query()->withoutGlobalScopes()->count())->toBe(0);
});

test('the shopping list is not visible to other users, the owner included', function () {
    $stranger = memberOf(Company::factory()->create(), UserRole::Owner);
    $this->actingAs($this->tech)->post(route('shopping-list.store'), ['title' => 'Secret gift']);
    $item = ShoppingListItem::query()->withoutGlobalScopes()->sole();

    $this->actingAs($this->owner)->get(route('shopping-list.index'))->assertInertia(fn (Assert $page) => $page->has('items', 0));
    $this->patch(route('shopping-list.update', $item), ['title' => 'Changed'])->assertNotFound();
    $this->delete(route('shopping-list.destroy', $item))->assertNotFound();
    $this->post(route('shopping-list.clear-bought'));
    expect($item->refresh()->title)->toBe('Secret gift');

    $this->actingAs($stranger)->get(route('shopping-list.index'))->assertInertia(fn (Assert $page) => $page->has('items', 0));
    $this->patch(route('shopping-list.update', $item), ['bought' => true])->assertNotFound();
});

test('the assistant adds items to the person own list', function () {
    $this->actingAs($this->owner);
    inCompany($this->company, fn () => app(AssistantTools::class)->run('add_to_shopping_list', ['items' => [['title' => 'молоко'], ['title' => 'Bread', 'quantity' => '2']]], $this->owner, 'c-1'));

    $this->get(route('shopping-list.index'))->assertInertia(fn (Assert $page) => $page->has('items', 2));
    expect(ShoppingListItem::query()->withoutGlobalScopes()->where('user_id', $this->owner->id)->count())->toBe(2);
});
