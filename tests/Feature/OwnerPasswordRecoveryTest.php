<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class OwnerPasswordRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        return User::factory()->create(['id' => 1, 'is_admin' => true]);
    }

    private function issue(User $user): string
    {
        $response = $this->actingAs($user)->postJson('/admin/security/password/link')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $url = $response->json('resetUrl');
        $this->assertNull(parse_url($url, PHP_URL_QUERY));
        parse_str(parse_url($url, PHP_URL_FRAGMENT), $fragment);
        return $fragment['token'];
    }

    public function test_guest_other_account_and_non_admin_cannot_issue_a_link(): void
    {
        $this->get('/admin/security/password')->assertRedirect('/admin/login');
        $this->postJson('/admin/security/password/link')->assertForbidden();
        $other = User::factory()->create(['id' => 2, 'is_admin' => true]);
        $this->actingAs($other)->postJson('/admin/security/password/link')->assertForbidden();
        $owner = User::factory()->create(['id' => 1, 'is_admin' => false]);
        $this->actingAs($owner)->postJson('/admin/security/password/link')->assertForbidden();
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_show_has_no_token_and_issuing_does_not_change_password(): void
    {
        $owner = $this->owner(); $before = $owner->getAuthPassword();
        $this->actingAs($owner)->get('/admin/security/password')->assertOk()->assertSee('Новый пароль администратора');
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $token = $this->issue($owner);
        $this->assertSame($before, $owner->fresh()->getAuthPassword());
        $this->assertTrue(Hash::check($token, DB::table('password_reset_tokens')->value('token')));
    }

    public function test_reset_is_single_use_and_logs_out_without_automatic_login(): void
    {
        $owner = $this->owner(); $previousRememberToken = $owner->remember_token; $token = $this->issue($owner); $password = Str::random(28).'aA1!';
        $payload = ['token' => $token, 'password' => $password, 'password_confirmation' => $password];
        $this->postJson('/admin/security/password/reset', $payload)->assertOk();
        $this->assertGuest();
        $this->assertTrue(Hash::check($password, $owner->fresh()->getAuthPassword()));
        $this->assertTrue($owner->fresh()->remember_token !== $previousRememberToken);
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->actingAs($owner->fresh())->postJson('/admin/security/password/reset', $payload)->assertStatus(422);
    }

    public function test_expired_token_and_mismatched_confirmation_preserve_password(): void
    {
        $owner = $this->owner(); $before = $owner->getAuthPassword(); $token = $this->issue($owner);
        $password = Str::random(28).'aA1!';
        $payload = ['token' => $token, 'password' => $password, 'password_confirmation' => $password];
        $this->postJson('/admin/security/password/reset', [...$payload, 'password_confirmation' => 'mismatch'])->assertStatus(422);
        $this->assertSame($before, $owner->fresh()->getAuthPassword());
        $this->travel(11)->minutes();
        $this->postJson('/admin/security/password/reset', $payload)->assertStatus(422);
        $this->assertSame($before, $owner->fresh()->getAuthPassword());
    }

    public function test_email_recovery_works_without_login_only_with_valid_single_use_token(): void
    {
        $owner = $this->owner(); $before = $owner->getAuthPassword(); $token = $this->issue($owner);
        auth()->logout();
        $this->get('/admin/recover-password')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $password = Str::random(28).'aA1!';
        $payload = ['token' => str_repeat('0', 64), 'password' => $password, 'password_confirmation' => $password];
        $this->postJson('/admin/recover-password/reset', $payload)->assertStatus(422);
        $this->assertSame($before, $owner->fresh()->getAuthPassword());
        $payload['token'] = $token;
        $this->postJson('/admin/recover-password/reset', $payload)->assertOk();
        $this->assertGuest();
        $this->assertTrue(Hash::check($password, $owner->fresh()->getAuthPassword()));
        $this->postJson('/admin/recover-password/reset', $payload)->assertStatus(422);
    }

    public function test_expired_email_token_does_not_change_password(): void
    {
        $owner = $this->owner(); $before = $owner->getAuthPassword(); $token = $this->issue($owner);
        auth()->logout(); $this->travel(11)->minutes();
        $password = Str::random(28).'aA1!';
        $this->postJson('/admin/recover-password/reset', ['token' => $token, 'password' => $password, 'password_confirmation' => $password])->assertStatus(422);
        $this->assertSame($before, $owner->fresh()->getAuthPassword());
    }
}
