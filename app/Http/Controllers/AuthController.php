<?php

namespace App\Http\Controllers;

use App\Models\Applicant;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Api;
use App\Support\Requirements;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    private const EMAIL_RE = '/^[^\s@]+@[^\s@]+\.[^\s@]+$/';

    // Used when an email is unknown so the response time does not reveal which emails exist.
    private const DUMMY_HASH = '$2y$12$aZQ4YuyG1zc1RMdLJlJ4/OJoEpJxaYVwwUAATZBYL0FExYN5Hv8IO';

    public function register(Request $request)
    {
        $name = is_string($request->input('name')) ? trim($request->input('name')) : '';
        $email = is_string($request->input('email')) ? strtolower(trim($request->input('email'))) : '';
        $program = $request->input('program');
        $password = $request->input('password');

        if (mb_strlen($name) < 3 || mb_strlen($name) > 100) {
            return Api::fail(400, 'Enter your full name.');
        }
        if (!is_string($program) || !in_array($program, Requirements::PROGRAMS, true)) {
            return Api::fail(400, 'Choose your program.');
        }
        if (!preg_match(self::EMAIL_RE, $email) || strlen($email) > 150) {
            return Api::fail(400, 'Enter a valid email address.');
        }
        if (!is_string($password) || strlen($password) < 8 || strlen($password) > 200) {
            return Api::fail(400, 'Use a password of at least 8 characters.');
        }
        if (User::where('email', $email)->exists()) {
            return Api::fail(409, 'An account with that email already exists. Log in instead.');
        }

        [$user, $ref] = DB::transaction(function () use ($name, $email, $password, $program) {
            $user = User::create(['name' => $name, 'email' => $email, 'password' => $password, 'role' => 'student']);
            $ref = sprintf('PUPC-%s-%04d', date('y'), ((int) Applicant::max('id')) + 1);
            $a = Applicant::create(['user_id' => $user->id, 'ref' => $ref, 'program' => $program, 'touched_at' => now()]);
            foreach (Requirements::typeKeys() as $type) {
                $a->documents()->create(['type' => $type]);
            }
            AuditLog::record(['role' => 'student', 'name' => $name], $a, 'Registered and received a reference code');
            return [$user, $ref];
        });

        Auth::login($user);
        $request->session()->regenerate();
        return response()->json(['ref' => $ref], 201);
    }

    public function login(Request $request)
    {
        $email = $request->input('email');
        $password = $request->input('password');
        $user = is_string($email) ? User::where('email', strtolower(trim($email)))->first() : null;
        $ok = Hash::check(is_string($password) ? $password : '', $user ? $user->password : self::DUMMY_HASH);
        if (!$user || !$ok) {
            return Api::fail(401, 'Incorrect email or password.');
        }
        Auth::login($user);
        $request->session()->regenerate();
        return response()->json(['role' => $user->role]);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return response()->json(['ok' => true]);
    }

    public function me(Request $request)
    {
        $u = $request->user();
        if (!$u) {
            return response()->json(['user' => null]);
        }
        return response()->json(['user' => ['id' => $u->id, 'email' => $u->email, 'role' => $u->role, 'name' => $u->name]]);
    }
}
