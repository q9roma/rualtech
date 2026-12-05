<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\CustomerAccessMail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Password};
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class CustomerAccessController extends Controller
{
    public function forgot()
    {
        return Inertia::render('account/recovery', ['title' => 'Восстановление доступа', 'reset' => false]);
    }

    public function form()
    {
        return Inertia::render('account/recovery', ['title' => 'Новый пароль', 'reset' => true]);
    }

    public function send(Request $request)
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        // An account's existence, staff role or broker throttle is never disclosed.
        if (!in_array(config('commerce.mailer'), ['log', 'array'], true) || app()->environment('testing')) {
            try {
                Password::broker('customers')->sendResetLink([...$data, 'is_admin' => false],
                    fn ($user, $token) => $user->notify(new CustomerAccessMail($token)));
            } catch (\Throwable) {
                // Never log the message, exception payload or reset URL.
                \Illuminate\Support\Facades\Log::warning('Customer recovery delivery failed');
            }
        }
        return back()->with('customerAccessStatus', 'Если аккаунт покупателя существует, письмо со ссылкой отправлено. Проверьте также папку «Спам».');
    }

    public function reset(Request $request)
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'], 'token' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'password' => ['required', 'confirmed', 'max:128', PasswordRule::min(12)],
        ]);
        $status = DB::transaction(function () use ($data, $request) {
            $user = User::where('email', $data['email'])->where('is_admin', false)->lockForUpdate()->first();
            if (!$user) return Password::INVALID_TOKEN;
            return Password::broker('customers')->reset([...$data, 'is_admin' => false,
                'password_confirmation' => $request->input('password_confirmation')], function ($user, $password) {
                $user->forceFill(['password' => $password, 'remember_token' => null])->save();
                event(new \Illuminate\Auth\Events\PasswordReset($user));
            });
        });
        if ($status !== Password::PASSWORD_RESET) throw ValidationException::withMessages(['token' => 'Ссылка недействительна или истекла. Запросите новую.']);
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect('/login')->with('customerAccessStatus', 'Пароль изменён. Войдите с новым паролем.');
    }

    public static function notifyVerification(User $user): void
    {
        if ($user->is_admin || $user->email_verified_at || config('commerce.mode') !== 'invoice') return;
        try { $user->notify(new CustomerAccessMail); }
        catch (\Throwable) { \Illuminate\Support\Facades\Log::warning('Customer verification delivery failed'); }
    }

    public function sendVerification(Request $request)
    {
        self::notifyVerification($request->user());
        return back()->with('customerAccessStatus', 'Письмо для подтверждения email запрошено.');
    }

    public function verify(Request $request, int $id, string $hash)
    {
        $user = $request->user();
        abort_unless($user->id === $id && !$user->is_admin && hash_equals(sha1($user->email), $hash), 403);
        $user->markEmailAsVerified();
        return redirect('/account')->with('customerAccessStatus', 'Email подтверждён.');
    }
}
