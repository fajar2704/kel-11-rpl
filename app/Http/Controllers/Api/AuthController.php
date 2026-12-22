<?php

namespace App\Http\Controllers\Api;

use App\Domain\Access\AccountService;
use App\Domain\Support\DomainError;
use App\Domain\Support\Format;
use App\Http\Controllers\Controller;
use App\Http\Controllers\PageController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function __construct(private AccountService $accounts) {}

    public function register(Request $request)
    {
        $request->merge(['phone' => Format::phone($request->input('phone'))]);
        $data = $request->validate($this->identityRules() + [
            'sex' => ['required', 'in:L,P'],
            'phone' => ['required', 'regex:/^0\d{8,13}$/', 'unique:users,login_phone'],
            'address' => ['required', 'string', 'min:5', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'max:72'],
            'consent' => ['accepted'],
        ]);
        $user = $this->accounts->register($data);
        $this->accounts->startSession($request, $user);

        return $this->signedIn($request, $user, 201);
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:30'],
            'password' => ['required', 'string', 'max:72'],
        ]);
        $user = $this->accounts->attempt($data['identifier'], $data['password']);
        $this->accounts->startSession($request, $user);

        return $this->signedIn($request, $user, 200);
    }

    private function signedIn(Request $request, User $user, int $status)
    {
        $next = $user->role === 'patient' ? PageController::safePath($request->input('next')) : null;

        return response()->json(['redirect' => $user->must_change_password ? '/ganti-sandi' : ($next ?? $user->homePath())], $status);
    }

    public function logout(Request $request)
    {
        $this->accounts->endSession($request);

        return response()->json(['redirect' => '/']);
    }

    public function changePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:72'],
            'password' => ['required', 'string', 'min:8', 'max:72', 'different:current_password'],
        ]);
        $user = $this->user();
        if (! Hash::check($data['current_password'], $user->password_hash)) {
            throw new DomainError('VALIDATION_FAILED', 'Kata sandi saat ini tidak sesuai.', 422, ['errors' => ['current_password' => ['Kata sandi saat ini tidak sesuai.']]]);
        }
        $this->accounts->changePassword($user, $data['password']);
        $this->accounts->startSession($request, $user);

        return response()->json(['redirect' => $user->homePath()]);
    }
}
