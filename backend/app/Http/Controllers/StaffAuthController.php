<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class StaffAuthController extends Controller
{
    public function csrf(): JsonResponse
    {
        return response()->json(['token' => csrf_token()])->header('Cache-Control', 'no-store');
    }

    public function login(Request $request): JsonResponse
    {
        return $this->authenticate($request);
    }

    public function hotelLogin(Request $request): JsonResponse
    {
        return $this->authenticate($request, hotel: true);
    }

    private function authenticate(Request $request, ?bool $hotel = null): JsonResponse
    {
        if ($request->user()) {
            if ($hotel !== null && $request->user()->isHotel() !== $hotel) {
                return response()->json(['error' => __('Sign out of your current account before switching login screens.')], 409);
            }

            return response()->json($this->summary($request))->header('Cache-Control', 'no-store');
        }

        $input = $request->validate([
            'username' => ['required', 'string', 'max:64'],
            'password' => ['required', 'string', 'max:72'],
        ]);
        $username = Str::lower(trim($input['username']));
        if (strlen($input['password']) > 72 || str_contains($input['password'], "\0")) {
            return response()->json(['error' => __('Invalid username or password.')], 401);
        }

        $account = 'orderdesk.login.account:'.hash('sha256', $username.'|'.$request->ip());
        $network = 'orderdesk.login.network:'.hash('sha256', (string) $request->ip());

        if (RateLimiter::tooManyAttempts($account, 5) || RateLimiter::tooManyAttempts($network, 30)) {
            $retryAfter = max(RateLimiter::availableIn($account), RateLimiter::availableIn($network));

            return response()->json(['error' => __('Too many sign-in attempts. Try again later.')], 429)
                ->header('Retry-After', (string) $retryAfter);
        }

        $allowed = fn (User $user): bool => $hotel === null || $user->isHotel() === $hotel;
        // Username first; an email address still works for accounts that have one on file.
        $signedIn = Auth::attemptWhen(['username' => $username, 'password' => $input['password']], $allowed)
            || (str_contains($username, '@') && ! User::where('username', $username)->exists()
                && Auth::attemptWhen(['email' => $username, 'password' => $input['password']], $allowed));
        if (! $signedIn) {
            // Only failures count: a busy office or hotel NAT signing in correctly is never locked out.
            RateLimiter::hit($account, 900);
            RateLimiter::hit($network, 900);

            return response()->json(['error' => __('Invalid username or password.')], 401);
        }

        RateLimiter::clear($account);
        $request->session()->regenerate();

        return response()->json($this->summary($request))->header('Cache-Control', 'no-store');
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->summary($request))->header('Cache-Control', 'no-store');
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['ok' => true])->header('Cache-Control', 'no-store');
    }

    private function summary(Request $request): array
    {
        $user = $request->user();
        $summary = ['id' => $user->id, 'username' => $user->username];
        if ($user->isHotel()) {
            $summary += ['role' => 'hotel', 'customerId' => $user->customer_id];
        }

        return $summary;
    }
}
