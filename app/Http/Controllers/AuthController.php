<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\GetAvatarsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;

use function Illuminate\Log\log;

class AuthController extends Controller
{
    public function __construct(private GetAvatarsService $getAvatars)
    {
    }

    public function login()
    {
        if (Auth::check()) {
            return redirect('/dashboard');
        }

        $centralUrl = rtrim((string) env('CENTRAL_HOST_URL'), '/');
        $centralAuth = ltrim((string) env('CENTRAL_HOST_AUTH'), '/');

        return redirect($centralUrl.'/'.$centralAuth);
    }

    public function loginCallback(string $code): ?RedirectResponse
    {
        try {
            $token = Http::withHeaders([
                'x-api-key' => env('CLIENT_SECRET'),
                'code' => $code,
            ])->get(rtrim((string) env('CENTRAL_HOST_URL'), '/').'/'.ltrim((string) env('CENTRAL_HOST_TOKEN'), '/'));
            $token->throw();
        } catch (\Throwable $th) {
            log($th->getCode().' : '.$th->getMessage());

            return redirect()->intended();
        }

        $centralId = $token['central_id'] ?? null;

        if (! $centralId) {
            return redirect('/');
        }

        $user = User::query()->find($centralId);

        if (! $user) {
            return redirect('/');
        }

        abort_if($user->isSuspended(), 403, User::SUSPENDED_MESSAGE);

        $this->getAvatars->get($user->avatar);

        Auth::login($user);

        return redirect()->intended('dashboard');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
