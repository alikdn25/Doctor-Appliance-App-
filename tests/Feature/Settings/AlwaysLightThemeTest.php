<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** The app is always light (owner's task of December 16): no theme switch, never a `.dark` class on <html>. */
class AlwaysLightThemeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_appearance_settings_page_is_gone()
    {
        $user = User::factory()->create();

        $this->assertFalse(Route::has('appearance.edit'));
        $this->actingAs($user)->get('/settings/appearance')->assertNotFound();
    }

    public function test_an_old_dark_cookie_never_puts_dark_on_the_page()
    {
        $response = $this->withUnencryptedCookie('appearance', 'dark')->get(route('login'));

        $response->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString('<meta name="color-scheme" content="light">', $html);
        $this->assertDoesNotMatchRegularExpression('/<html[^>]*class="[^"]*dark/', $html);
        $this->assertStringNotContainsString('prefers-color-scheme', $html);
        $this->assertStringNotContainsString("classList.add('dark')", $html);
    }
}
