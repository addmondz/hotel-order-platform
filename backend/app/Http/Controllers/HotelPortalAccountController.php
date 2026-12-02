<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\UsernameSlug;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class HotelPortalAccountController extends Controller
{
    public function show(int $id): JsonResponse
    {
        abort_unless(DB::table('customers')->where('id', $id)->exists(), 404);

        return $this->response(User::where('customer_id', $id)->first());
    }

    /** Username (letters, numbers, . _ -), optional password (12–72 bytes) and optional email. */
    public static function accountInput(array $input, bool $passwordRequired = false): array
    {
        $username = $input['username'] ?? null;
        if (! is_string($username) || mb_strlen(trim($username)) < 3 || mb_strlen(trim($username)) > 64) {
            throw ValidationException::withMessages(['username' => __('Enter a username of 3 to 64 characters.')]);
        }
        $username = Str::lower(trim($username));
        if (! preg_match(UsernameSlug::PATTERN, $username)) {
            throw ValidationException::withMessages(['username' => __('Use only letters, numbers, dots, underscores, or hyphens in the username.')]);
        }
        $password = $input['password'] ?? null;
        $password = $password === '' ? null : $password;
        if ($password !== null && (! is_string($password) || strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0"))) {
            throw ValidationException::withMessages(['password' => __('Use a password of 12 or more characters and at most 72 UTF-8 bytes.')]);
        }
        $email = $input['email'] ?? null;
        $email = is_string($email) ? Str::lower(trim($email)) : $email;
        if ($email === '') {
            $email = null;
        }
        if ($email !== null && (! is_string($email) || mb_strlen($email) > 190 || ! filter_var($email, FILTER_VALIDATE_EMAIL))) {
            throw ValidationException::withMessages(['email' => __('Enter a valid email address or leave it empty.')]);
        }

        return ['username' => $username, 'password' => $password, 'email' => $email];
    }

    public function save(Request $request, int $id): JsonResponse
    {
        $input = $request->json()->all();
        ['username' => $username, 'password' => $password, 'email' => $email] = self::accountInput($input);
        $emailGiven = array_key_exists('email', $input);

        try {
            $account = DB::transaction(function () use ($id, $username, $password, $email, $emailGiven) {
                abort_unless(DB::table('customers')->where('id', $id)->lockForUpdate()->first(), 404);
                $current = User::where('customer_id', $id)->first();
                if (! $current && $password === null) {
                    throw ValidationException::withMessages(['password' => __('Set a password of at least 12 characters for a new hotel account.')]);
                }

                $account = $current ?? new User;
                $account->customer_id = $id;
                $account->username = $username;
                if ($emailGiven) {
                    abort_if($email !== null && User::whereRaw('LOWER(email) = ?', [$email])->where('id', '!=', $account->id ?? 0)->exists(), 422, __('That email address is already in use.'));
                    $account->email = $email;
                }
                if ($password !== null) {
                    $account->password = $password;
                }
                $changed = $account->isDirty(['username', 'password']);
                $account->save();
                if ($current && $changed && config('session.driver') === 'database') {
                    DB::connection(config('session.connection'))
                        ->table(config('session.table'))
                        ->where('user_id', $account->id)->delete();
                }

                return $account;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['username' => __('That username is already in use.')]);
        }

        return $this->response($account);
    }

    private function response(?User $account): JsonResponse
    {
        return response()->json(['account' => $account ? ['username' => $account->username, 'email' => $account->email] : null]);
    }
}
