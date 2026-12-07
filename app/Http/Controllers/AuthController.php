<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AuthController extends Controller
{
    /**
     * Show the login view.
     */
    public function showLogin(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('dashboard');
        }

        return view('auth.login');
    }

    protected function redirectForUser(User $user): RedirectResponse
    {
        if ($user->hasRole('kitchen')) {
            return redirect()->route('kitchen.view')
                ->with('success', 'Logged in to Kitchen Display System (KDS).');
        }
        if ($user->hasRole('customer_display')) {
            return redirect()->route('kiosk.view');
        }

        return redirect()->intended(route('dashboard'))
            ->with('success', 'Welcome back, '.$user->name.'!');
    }

    /**
     * Handle regular login request.
     */
    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        $remember = $request->boolean('remember');

        try {
            return Cache::store('database')->lock('active-cashier-login', 10)->block(5, function () use ($credentials, $remember, $request): RedirectResponse {
                if (Auth::attempt([...$credentials, 'is_active' => true], $remember)) {
                    $user = Auth::user();
                    $request->session()->regenerate();

                    if ($user->hasAnyRole('cashier', 'front_desk')) {
                        $cashierIds = User::whereHas('roles', fn ($query) => $query->whereIn('name', ['cashier', 'front_desk']))->pluck('users.id');
                        $anotherCashierIsActive = DB::table('sessions')
                            ->whereIn('user_id', $cashierIds)
                            ->where('id', '!=', $request->session()->getId())
                            ->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime'))->timestamp)
                            ->exists();

                        if ($anotherCashierIsActive) {
                            Auth::logout();
                            $request->session()->invalidate();
                            $request->session()->regenerateToken();

                            return back()->withErrors(['email' => 'Another cashier is signed in. Ask them to sign out before you sign in.'])->onlyInput('email');
                        }
                    }

                    $request->session()->put('password_hash_'.Auth::getDefaultDriver(), Auth::guard()->hashPasswordForCookie($user->getAuthPassword()));
                    $request->session()->save();

                    return $this->redirectForUser($user);
                }

                return back()->withErrors([
                    'email' => 'The provided credentials do not match our records.',
                ])->onlyInput('email');
            });
        } catch (LockTimeoutException) {
            return back()->withErrors(['email' => 'Cashier sign-in is busy. Please try again.'])->onlyInput('email');
        }
    }

    /**
     * Log the user out.
     */
    public function logout(Request $request): RedirectResponse
    {
        if ($request->user()?->hasAnyRole('cashier', 'front_desk')) {
            DB::table('sessions')->where('user_id', $request->user()->id)->delete();
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('info', 'You have been logged out.');
    }
}
