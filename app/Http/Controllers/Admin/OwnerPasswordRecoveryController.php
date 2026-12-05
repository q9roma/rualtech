<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;

class OwnerPasswordRecoveryController extends Controller
{
    // The sole existing production administrator; this bridge cannot target another account.
    private const OWNER_ID = 1;

    private function owner(Request $request)
    {
        abort_unless($request->user() && (int) $request->user()->getAuthIdentifier() === self::OWNER_ID, 403);
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'is_admin')) abort_unless($request->user()->is_admin, 403);
        return $request->user();
    }

    private function broker()
    {
        config(['auth.passwords.owner_recovery' => [
            'provider' => 'users', 'table' => 'password_reset_tokens', 'expire' => 10, 'throttle' => 60,
        ]]);
        return Password::broker('owner_recovery');
    }

    private function privateResponse($response)
    {
        return $response->withHeaders([
            'Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow', 'X-Frame-Options' => 'DENY',
        ]);
    }

    public function show(Request $request)
    {
        if (! $request->user()) return redirect('/admin/login');
        $this->owner($request);
        return $this->privateResponse(response()->view('admin.owner-password-recovery'));
    }

    public function issue(Request $request)
    {
        $user = $this->owner($request);
        $token = $this->broker()->createToken($user);
        Log::notice('Owner password recovery link requested', ['user_id' => $user->id]);
        // Fragments are not sent in HTTP requests or access logs. Never redirect with this token.
        return $this->privateResponse(response()->json([
            'resetUrl' => url('/admin/security/password').'#token='.rawurlencode($token),
        ]));
    }

    public function reset(Request $request)
    {
        $user = $this->owner($request);
        return $this->completeReset($request, $user);
    }

    public function showRecovery(Request $request)
    {
        return $this->privateResponse(response()->view('admin.owner-password-recovery', ['guestRecovery' => true]));
    }

    public function recover(Request $request)
    {
        // Possession of the short-lived broker token authorizes this reset, never a submitted account ID.
        $user = \App\Models\User::findOrFail(self::OWNER_ID);
        return $this->completeReset($request, $user);
    }

    private function completeReset(Request $request, $user)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'password' => ['required', 'confirmed', PasswordRule::min(12)->mixedCase()->numbers()->symbols()],
        ]);
        $status = \Illuminate\Support\Facades\DB::transaction(function () use ($request, $user, $data) {
            \App\Models\User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            return $this->broker()->reset([
            'email' => $user->email, 'token' => $data['token'],
            'password' => $data['password'], 'password_confirmation' => $request->input('password_confirmation'),
        ], function ($account, $password) {
            $account->forceFill(['password' => Hash::make($password), 'remember_token' => null])->save();
        });
        });
        if ($status !== Password::PASSWORD_RESET) {
            return $this->privateResponse(response()->json(['message' => 'Ссылка недействительна или истекла. Получите новую ссылку.'], 422));
        }
        Log::notice('Owner password changed through token recovery', ['user_id' => $user->id]);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return $this->privateResponse(response()->json(['loginUrl' => url('/admin/login')]));
    }
}
