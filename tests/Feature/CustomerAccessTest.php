<?php

namespace Tests\Feature;

use App\Commerce\InvoiceReadiness;
use App\Models\User;
use App\Notifications\CustomerAccessMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Hash, Notification, Password, URL};
use Tests\TestCase;

class CustomerAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commerce.enabled' => true, 'commerce.mode' => 'invoice', 'commerce.mailer' => 'sendmail',
            'storefront.inertia' => true, 'inertia.ssr.enabled' => false]);
        $this->withoutVite();
        Notification::fake();
    }

    public function test_invoice_setup_and_readiness_fail_closed_and_preserve_data(): void
    {
        $user = User::factory()->create();
        $this->assertFalse(InvoiceReadiness::ready());
        $this->artisan('commerce:setup-invoice')->assertSuccessful();
        $this->artisan('commerce:setup-invoice')->assertSuccessful();
        $this->assertTrue(InvoiceReadiness::ready());
        $this->assertSame(1, \Lunar\Models\Currency::count());
        $this->assertSame(0, \Lunar\Models\Order::count());
        $this->assertTrue(User::whereKey($user->id)->exists());
        config(['commerce.mailer' => 'log']);
        $this->assertFalse(InvoiceReadiness::ready());
        config(['commerce.mailer' => 'sendmail', 'commerce.mode' => 'prototype']);
        $this->assertFalse(InvoiceReadiness::ready());
        $this->artisan('commerce:setup-invoice')->assertFailed();
    }

    public function test_recovery_is_private_and_does_not_disclose_accounts_or_reset_staff(): void
    {
        $buyer = User::factory()->create();
        $staff = User::factory()->create(['is_admin' => true]);
        $this->get('/forgot-password')->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        foreach ([$buyer->email, $staff->email, 'unknown@example.test'] as $email) {
            $this->from('/forgot-password')->post('/forgot-password', compact('email'))
                ->assertRedirect('/forgot-password')->assertSessionHas('customerAccessStatus');
        }
        Notification::assertSentTo($buyer, CustomerAccessMail::class, function ($notice) use ($buyer) {
            $url = $notice->toMail($buyer)->actionUrl;
            $this->assertSame('/reset-password', parse_url($url, PHP_URL_PATH));
            $this->assertNull(parse_url($url, PHP_URL_QUERY));
            $this->assertStringContainsString('token=', parse_url($url, PHP_URL_FRAGMENT));
            return true;
        });
        Notification::assertNotSentTo($staff, CustomerAccessMail::class);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $staff->email]);
        $this->post('/forgot-password', ['email' => $buyer->email])->assertTooManyRequests();
    }

    private function credentials(User $user, string $token): array
    {
        return ['email' => $user->email, 'token' => $token, 'password' => 'new-long-password-2026',
            'password_confirmation' => 'new-long-password-2026'];
    }

    public function test_reset_is_single_use_never_autologins_and_does_not_flash_token(): void
    {
        $buyer = User::factory()->create();
        $token = Password::broker('customers')->createToken($buyer);
        $this->post('/reset-password', $this->credentials($buyer, $token))->assertRedirect('/login');
        $this->assertGuest();
        $this->assertTrue(Hash::check('new-long-password-2026', $buyer->fresh()->password));
        $this->post('/reset-password', $this->credentials($buyer, $token))->assertSessionHasErrors('token');
        $this->assertNull(session()->getOldInput('token'));
        $this->assertNull(session()->getOldInput('password'));
    }

    public function test_expired_or_staff_token_never_changes_password(): void
    {
        $buyer = User::factory()->create();
        $before = $buyer->password;
        $token = Password::broker('customers')->createToken($buyer);
        $this->travel(31)->minutes();
        $this->post('/reset-password', $this->credentials($buyer, $token))->assertSessionHasErrors('token');
        $this->assertSame($before, $buyer->fresh()->password);
        $this->travelBack();
        $staff = User::factory()->create(['is_admin' => true]);
        $before = $staff->password;
        $token = Password::broker('customers')->createToken($staff);
        $this->post('/reset-password', $this->credentials($staff, $token))->assertSessionHasErrors('token');
        $this->assertSame($before, $staff->fresh()->password);
    }

    public function test_verification_is_signed_and_bound_to_logged_in_owner(): void
    {
        $buyer = User::factory()->unverified()->create();
        $other = User::factory()->unverified()->create();
        $url = URL::temporarySignedRoute('customer.verify', now()->addHour(), ['id' => $buyer->id, 'hash' => sha1($buyer->email)]);
        $this->actingAs($other)->get($url)->assertForbidden();
        $this->assertNull($buyer->fresh()->email_verified_at);
        $this->actingAs($buyer)->get($url)->assertRedirect('/account');
        $this->assertNotNull($buyer->fresh()->email_verified_at);
        $this->get(str_replace('signature=', 'signature=bad', $url))->assertForbidden();
    }

    public function test_shared_cart_preview_and_account_destination_are_usable(): void
    {
        $this->artisan('commerce:setup-invoice')->assertSuccessful();
        $buyer = User::factory()->create();
        $this->actingAs($buyer)->get('/account')->assertOk()->assertInertia(fn ($page) => $page
            ->component('account/index')->where('checkoutUrl', url('/checkout'))
            ->where('cartPreview.lines', [])->where('buyer.email', $buyer->email));
        $product = \App\Models\Product::create(['name' => 'Тест', 'sku' => 'PREVIEW', 'price' => '1234.56',
            'currency' => 'RUB', 'availability' => '10', 'is_active' => true]);
        // Use the actual named route, so the assertion covers the same shared props as the header.
        $this->post(route('cart.add', $product), ['quantity' => 2])->assertRedirect();
        $this->get('/cart')->assertInertia(fn ($page) => $page->has('cartPreview.lines', 1)
            ->where('cartPreview.lines.0.quantity', 2)->where('cartPreview.total', '2 469,12 ₽'));
    }
}
