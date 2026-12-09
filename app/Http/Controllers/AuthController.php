<?php

namespace App\Http\Controllers;

use App\Models\Barangay;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    public function showLogin()
    {
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|string|email|max:150',
            'password' => 'required|string|max:255',
        ], [
            'email.string' => 'The email must be plain text.',
            'password.string' => 'The password must be plain text.',
        ]);

        // Limit login attempts to 5 per minute per email and IP.
        $limitKey = strtolower($data['email']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($limitKey, 5)) {
            $seconds = RateLimiter::availableIn($limitKey);
            $waitMessage = 'Too many login attempts. Please try again in '.$seconds.' seconds.';

            return back()->withErrors(['email' => $waitMessage])->onlyInput('email');
        }

        // Only active accounts can log in.
        $credentials = ['email' => $data['email'], 'password' => $data['password'], 'is_active' => true];
        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::hit($limitKey, 60);

            // Show deactivated notice only if the password matches.
            $user = User::where('email', $data['email'])->first();
            if ($user && ! $user->is_active && Hash::check($data['password'], $user->password)) {
                $inactiveMessage = 'This account is deactivated. Please contact the CGSO.';

                return back()->withErrors(['email' => $inactiveMessage])->onlyInput('email');
            }

            $invalidMessage = 'These credentials do not match our records.';

            return back()->withErrors(['email' => $invalidMessage])->onlyInput('email');
        }

        RateLimiter::clear($limitKey);
        $request->session()->regenerate();

        /** @var User $user */
        $user = Auth::user();

        return redirect($this->landingUrl($request, $user));
    }

    /** Redirect to the intended URL only if the user's role can access it. */
    private function landingUrl(Request $request, User $user)
    {
        $intended = $request->session()->pull('url.intended');
        if (! is_string($intended) || $intended === '') {
            return $user->homeRoute();
        }

        $intendedHost = parse_url($intended, PHP_URL_HOST);
        if ($intendedHost && strtolower($intendedHost) !== strtolower($request->getHost())) {
            return $user->homeRoute();
        }

        try {
            $matched = app('router')->getRoutes()->match(Request::create($intended, 'GET'));
        } catch (\Exception $error) {
            return $user->homeRoute();
        }

        // Look at the "role:..." middleware of that page.
        foreach ($matched->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'role:')) {
                $allowedRoles = explode(',', substr($middleware, 5));
                if (! in_array($user->role, $allowedRoles, true)) {
                    return $user->homeRoute();
                }
            }
        }

        return $intended;
    }

    public function showRegister()
    {
        return view('auth.register', ['barangays' => Barangay::orderBy('name')->get()]);
    }

    public function register(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'email' => 'required|email|max:150|unique:users,email',
            'password' => 'required|string|min:8|max:255|confirmed',
            'barangay_id' => 'required|exists:barangays,id',
            'phone' => 'nullable|string|max:30',
        ]);
        $data['role'] = 'resident';
        $user = User::create($data);

        Auth::login($user);
        $request->session()->regenerate();

        return redirect($user->homeRoute())->with('success', 'Welcome to EcoWatch!');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }

    // Forgot password

    public function showForgotPassword()
    {
        return view('auth.forgot-password');
    }

    public function sendResetLink(Request $request)
    {
        $data = $request->validate(
            ['email' => 'required|string|email|max:150'],
            ['email.string' => 'The email must be plain text.']
        );

        // Return a generic message to avoid exposing registered emails.
        Password::sendResetLink(['email' => $data['email'], 'is_active' => true]);

        return back()->with('success', 'If that email is registered, a password reset link has been sent.');
    }

    public function showResetPassword(Request $request, string $token)
    {
        // Ensure the query email is a plain string.
        $email = $request->query('email');
        if (! is_string($email)) {
            $email = '';
        }

        return view('auth.reset-password', ['token' => $token, 'email' => $email]);
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|string',
            'email' => 'required|string|email|max:150',
            'password' => 'required|string|min:8|max:255|confirmed',
        ], ['email.string' => 'The email must be plain text.']);

        $resetCredentials = [
            'email' => $data['email'],
            'password' => $data['password'],
            'password_confirmation' => $request->input('password_confirmation'),
            'token' => $data['token'],
            'is_active' => true,
        ];

        $status = Password::reset(
            $resetCredentials,
            function (User $user, string $password) {
                $user->password = $password;
                $user->must_change_password = false;
                $user->setRememberToken(Str::random(60));
                $user->save();
                event(new PasswordReset($user));
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return redirect()
                ->route('login')
                ->with('success', 'Your password was changed. You can log in now.');
        }

        $invalidResetMessage = 'This reset link is invalid or has expired. Please request a new one.';

        return back()->withErrors(['email' => $invalidResetMessage])->onlyInput('email');
    }
}
