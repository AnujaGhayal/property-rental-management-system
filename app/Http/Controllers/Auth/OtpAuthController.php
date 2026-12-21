<?php

namespace App\Http\Controllers\Auth;

use App\Enums\Role;
use App\Exceptions\OtpException;
use App\Http\Controllers\Controller;
use App\Models\LandlordDetail;
use App\Models\TenantDetail;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\OtpService;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** OTP-only authentication: registration, login, verification, resend and logout. */
class OtpAuthController extends Controller
{
    public function __construct(private OtpService $otp) {}

    // ---------- Login ----------
    public function showLogin() { return view('auth.login'); }

    public function sendLoginCode(Request $request): RedirectResponse
    {
        $data = $request->validate(['identifier' => ['required', 'string', 'max:190'], 'login_as' => ['nullable', Rule::in(['tenant', 'landlord', 'admin', 'superadmin'])]],
            ['identifier.required' => 'Enter your email address or mobile number.', 'login_as.in' => 'Choose how you are signing in.']);
        $id = $this->identifier($data['identifier'], 'identifier');
        $request->session()->put('otp.login_as', $data['login_as'] ?? null);

        $user = $this->findUser($id);
        if ($user && $user->status !== 'active') {
            throw ValidationException::withMessages(['identifier' => 'This account is suspended. Please contact support.']);
        }
        if ($user && ($as = $data['login_as'] ?? null) && ! $this->matchesLoginRole($user, $as)) {
            // refuse before any code is sent; generic wording so the account's actual role is not revealed
            throw ValidationException::withMessages(['identifier' => "This account can't sign in as ".$this->loginRoleLabel($as).'. Please choose the correct sign-in type and try again.']);
        }
        if ($user) { // unknown identifiers get the same response so accounts cannot be enumerated
            try { $this->otp->issue($id, 'login', $user); }
            catch (OtpException $e) { throw ValidationException::withMessages(['identifier' => $e->getMessage()]); }
        }
        $request->session()->put('otp.login', $id);
        return redirect()->route('login.verify')->with('status', 'If an account exists for that contact, a verification code has been sent.');
    }

    public function showLoginVerify(Request $request)
    {
        abort_unless($request->session()->has('otp.login'), 302, '', ['Location' => route('login')]);
        return view('auth.verify', ['mode' => 'login', 'identifier' => $request->session()->get('otp.login'), 'action' => route('login.verify.submit'), 'resend' => route('login.resend')]);
    }

    public function verifyLogin(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'digits:6']], ['code.required' => 'Enter the 6-digit code.', 'code.digits' => 'The code must be 6 digits.']);
        $id = $request->session()->get('otp.login') ?? throw ValidationException::withMessages(['code' => 'Your session expired. Please start again.']);
        try {
            $record = $this->otp->verify($id, 'login', $request->code);
        } catch (OtpException $e) {
            throw ValidationException::withMessages(['code' => $e->reason === 'missing' ? 'Invalid or expired code.' : $e->getMessage()]);
        }
        $user = $this->findUser($id);
        if (! $user || $user->status !== 'active') throw ValidationException::withMessages(['code' => 'Invalid or expired code.']);
        // The account's real role always decides access; the picker only makes the sign-in page clear and catches mix-ups.
        $as = $request->session()->get('otp.login_as');
        if ($as && ! $this->matchesLoginRole($user, $as)) {
            $held = array_map(fn ($r) => $r->getLabel(), $user->heldRoles());
            $request->session()->forget(['otp.login', 'otp.login_as']);
            $msg = count($held) === 1
                ? "That is {$this->article($held[0])} {$held[0]} account, not {$this->loginRoleLabel($as)}. Please choose “{$held[0]}” and sign in again."
                : 'That account does not have the '.$this->loginRoleLabel($as).' role. Its roles are: '.implode(', ', $held).'. Please choose one of them and sign in again.';
            return redirect()->route('login')->withInput(['identifier' => $user->email ?? $id])->withErrors(['identifier' => $msg]);
        }
        $this->markVerified($user, $record->channel);
        $request->session()->forget('otp.login_as');
        return $this->loginAndRedirect($request, $user, $as);
    }

    public function resendLogin(Request $request): RedirectResponse
    {
        $id = $request->session()->get('otp.login') ?? throw ValidationException::withMessages(['code' => 'Your session expired. Please start again.']);
        if ($user = $this->findUser($id)) {
            try { $this->otp->issue($id, 'login', $user); }
            catch (OtpException $e) { throw ValidationException::withMessages(['code' => $e->getMessage()]); }
        }
        return back()->with('status', 'A new code has been sent if the account exists.');
    }

    // ---------- Registration ----------
    public function showRegister(Request $request)
    {
        if (Auth::check()) return view('auth.signed-in-notice', ['email' => $request->query('email')]);
        return view('auth.register', ['type' => $request->query('type', 'tenant')]);
    }

    public function register(Request $request): RedirectResponse
    {
        $rawEmail = $request->input('email');
        $rawPhone = $request->input('phone');
        $rawName = $request->input('name');
        $email = is_string($rawEmail) ? (trim($rawEmail) !== '' ? OtpService::normalise($rawEmail) : null) : $rawEmail;
        $phone = is_string($rawPhone) ? (trim($rawPhone) !== '' ? OtpService::normalise($rawPhone) : null) : $rawPhone;
        $name = is_string($rawName) ? trim($rawName) : $rawName;
        $smsOn = (bool) config('prms.sms_enabled');
        $request->merge(['name' => $name, 'email' => $email, 'phone' => $phone] + ($smsOn ? [] : ['verify_via' => 'email']));   // SMS off: e-mail is the only way to verify

        $emailFormat = '/^[^@\s]+@[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)+$/';
        $data = $request->validate([
            'account_type' => ['required', Rule::in([Role::Landlord->value, Role::Tenant->value])],
            'name' => ['bail', 'required', 'string', 'min:3', 'max:120', "regex:/^[\pL\pM .’'\-]+$/u"],
            'email' => array_merge($smsOn ? ['nullable'] : ['required'], ['bail', 'string', 'email:rfc', 'regex:'.$emailFormat, 'max:255', Rule::unique('users', 'email')->whereNull('deleted_at')], $smsOn ? ['required_without:phone'] : []),
            'phone' => array_merge(['nullable', 'bail', 'string', function ($attribute, $value, $fail) use ($rawPhone) {
                if ($rawPhone !== null && $rawPhone !== '' && (! is_string($rawPhone) || ! preg_match('/^[+0-9().\s-]+$/', $rawPhone))) {
                    $fail('Enter a valid mobile number with country code, e.g. +971501234567.');
                }
            }, 'regex:/^\+[1-9]\d{7,14}$/', Rule::unique('users', 'phone')->whereNull('deleted_at')], $smsOn ? ['required_without:email'] : []),
            'verify_via' => ['required', Rule::in(['email', 'sms'])],
            'terms' => ['accepted'],
        ], [
            'account_type.required' => 'Choose whether you are a landlord or a tenant.',
            'name.regex' => 'Name may contain letters, spaces, apostrophes, dots and hyphens only.',
            'name.min' => 'Enter your full name (at least 3 characters).',
            'name.max' => 'Your name may not be longer than 120 characters.',
            'email.email' => 'Enter a valid email address, including a complete domain (for example, name@example.com).',
            'email.regex' => 'Enter a valid email address, including a complete domain (for example, name@example.com).',
            'email.max' => 'Your email address may not be longer than 255 characters.',
            'email.unique' => 'An account already exists with this email address. Please sign in instead.',
            'email.required_without' => 'Enter an email address or a mobile number.',
            'email.required' => 'Enter your email address — verification codes are sent by e-mail.',
            'phone.unique' => 'This mobile number is already used by another account.',
            'phone.required_without' => 'Enter a mobile number or an email address.',
            'phone.regex' => 'Enter a valid mobile number with country code, e.g. +971501234567.',
            'terms.accepted' => 'You must accept the terms to create an account.',
        ]);
        if ($data['verify_via'] === 'email' && ! $email) throw ValidationException::withMessages(['verify_via' => 'Provide an email address to verify by email.']);
        if ($data['verify_via'] === 'sms' && ! $phone) throw ValidationException::withMessages(['verify_via' => 'Provide a mobile number to verify by SMS.']);

        // Existing, still-unverified registration with the same contact may resume; anything else is a duplicate.
        $existing = collect([$email ? User::where('email', $email)->first() : null, $smsOn && $phone ? User::where('phone', $phone)->first() : null])->filter()->unique('id');
        $user = null;
        if ($existing->count() > 1) throw ValidationException::withMessages(['email' => 'These contact details belong to different accounts.']);
        if ($existing->count() === 1) {
            $u = $existing->first();
            if ($u->isVerified()) throw ValidationException::withMessages([$email && $u->email === $email ? 'email' : 'phone' => 'An account already exists with these details. Please sign in instead.']);
            $user = $u;
        }

        $user ??= DB::transaction(function () use ($data, $email, $phone) {
            $u = User::create(['name' => $data['name'], 'email' => $email, 'phone' => $phone, 'notification_preference' => $data['verify_via'] === 'sms' ? 'sms' : 'email']);
            $u->assignRole($data['account_type']);
            UserProfile::create(['user_id' => $u->id]);
            $data['account_type'] === Role::Landlord->value ? LandlordDetail::create(['user_id' => $u->id]) : TenantDetail::create(['user_id' => $u->id]);
            Audit::log('user.registered', $u, null, ['role' => $data['account_type']], null, $u);
            return $u;
        });

        $id = $data['verify_via'] === 'email' ? $email : $phone;
        try { $this->otp->issue($id, 'register', $user); }
        catch (OtpException $e) { throw ValidationException::withMessages(['verify_via' => $e->getMessage()]); }
        $request->session()->put('otp.register', $id);
        return redirect()->route('register.verify')->with('status', 'We sent a 6-digit code to '.$this->mask($id).'.');
    }

    public function showRegisterVerify(Request $request)
    {
        abort_unless($request->session()->has('otp.register'), 302, '', ['Location' => route('register')]);
        return view('auth.verify', ['mode' => 'register', 'identifier' => $request->session()->get('otp.register'), 'action' => route('register.verify.submit'), 'resend' => route('register.resend')]);
    }

    public function verifyRegister(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'digits:6']], ['code.required' => 'Enter the 6-digit code.', 'code.digits' => 'The code must be 6 digits.']);
        $id = $request->session()->get('otp.register') ?? throw ValidationException::withMessages(['code' => 'Your session expired. Please register again.']);
        try { $record = $this->otp->verify($id, 'register', $request->code); }
        catch (OtpException $e) { throw ValidationException::withMessages(['code' => $e->getMessage()]); }
        $user = $this->findUser($id) ?? throw ValidationException::withMessages(['code' => 'Account not found.']);
        $this->markVerified($user, $record->channel);
        app(\App\Services\PropertySubmissionService::class)->linkInvitations($user->fresh());
        $request->session()->forget('otp.register');
        Audit::log('user.verified', $user, null, ['channel' => $record->channel], null, $user);
        return $this->loginAndRedirect($request, $user);
    }

    public function resendRegister(Request $request): RedirectResponse
    {
        $id = $request->session()->get('otp.register') ?? throw ValidationException::withMessages(['code' => 'Your session expired. Please register again.']);
        $user = $this->findUser($id);
        try { $this->otp->issue($id, 'register', $user); }
        catch (OtpException $e) { throw ValidationException::withMessages(['code' => $e->getMessage()]); }
        return back()->with('status', 'A new code has been sent.');
    }

    // ---------- Logout ----------
    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $next = (string) $request->input('next', '');
        if (str_starts_with($next, '/register?')) return redirect($next); // only our own registration invitation links
        return redirect()->route('login')->with('status', 'You have been signed out.');
    }

    // ---------- helpers ----------
    private function matchesLoginRole(User $u, string $as): bool
    {
        return match ($as) {
            'superadmin' => $u->isSuperadmin(),
            'admin' => $u->isAdmin(),
            'landlord' => $u->isLandlord(),
            'tenant' => $u->isTenant(),
            default => true,
        };
    }

    private function article(string $w): string { return in_array(strtolower($w[0]), ['a', 'e', 'i', 'o', 'u'], true) ? 'an' : 'a'; }

    private function loginRoleLabel(string $as): string { return ['superadmin' => 'Superadmin', 'admin' => 'Admin', 'landlord' => 'Landlord', 'tenant' => 'Tenant'][$as] ?? $as; }

    private function identifier(string $raw, string $field): string
    {
        $id = OtpService::normalise($raw);
        if (str_contains($id, '@')) {
            if (! filter_var($id, FILTER_VALIDATE_EMAIL)) throw ValidationException::withMessages([$field => 'Enter a valid email address.']);
        } elseif (! config('prms.sms_enabled')) {
            throw ValidationException::withMessages([$field => 'Please enter your email address — verification codes are sent by e-mail.']);
        } elseif (! OtpService::isValidPhone($id)) {
            throw ValidationException::withMessages([$field => 'Enter a valid email address or a mobile number with country code (e.g. +971501234567).']);
        }
        return $id;
    }

    private function findUser(string $id): ?User
    {
        return str_contains($id, '@') ? User::where('email', $id)->first() : User::where('phone', $id)->first();
    }

    private function markVerified(User $user, string $channel): void
    {
        $user->forceFill($channel === 'email' ? ['email_verified_at' => $user->email_verified_at ?? now()] : ['phone_verified_at' => $user->phone_verified_at ?? now()])->save();
    }

    private function loginAndRedirect(Request $request, User $user, ?string $as = null): RedirectResponse
    {
        Auth::guard('web')->login($user);
        $request->session()->regenerate(); // prevents session fixation
        // a person with several roles acts as the one they chose on the sign-in page (default: their highest role)
        $request->session()->put('active_role', ($as && $user->hasRole($as) ? Role::from($as) : $user->heldRoles()[0] ?? null)?->value);
        $request->session()->forget(['otp.login']);
        $user->forceFill(['last_login_at' => now()])->save();
        Audit::log('user.login', $user, null, null, null, $user);
        return redirect()->intended('/portal');
    }

    private function mask(string $id): string
    {
        return str_contains($id, '@') ? preg_replace('/(?<=.).(?=[^@]*@)/', '*', $id) : substr($id, 0, 4).str_repeat('*', max(0, strlen($id) - 7)).substr($id, -3);
    }
}
