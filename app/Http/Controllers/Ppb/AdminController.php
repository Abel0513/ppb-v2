<?php

namespace App\Http\Controllers\Ppb;

use App\Http\Controllers\Controller;
use App\Http\Middleware\PpbRequireSecureHost;
use App\Http\Middleware\PpbCan;
use App\Models\PpbAccount;
use App\Services\Ppb\Line\LinePolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class AdminController extends Controller
{
    private const LEGACY_PREFIX = 'legacy_md5:';

    public function preview(): View
    {
        // Static sample only. Never query real accounts or other business data.
        return view('ppb.preview');
    }

    public function loginForm(Request $request): View|RedirectResponse
    {
        $canLogin = PpbRequireSecureHost::eligible($request);
        if ($canLogin && Auth::guard('ppb')->check()) {
            return redirect()->route($this->landing($request->user('ppb')));
        }

        return view('ppb.login', compact('canLogin'));
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'username' => ['required', 'string', 'regex:/\A[a-zA-Z0-9_.-]{3,64}\z/'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $guard = Auth::guard('ppb');
        $username = strtolower($credentials['username']);
        $remember = $request->boolean('remember');
        if (!$guard->attempt([
            'username' => $username,
            'password' => $credentials['password'],
            'is_active' => 1,
            // Laravel's strict bcrypt verifier throws on a prefixed hash.
            static fn ($query) => $query->where('password', 'not like', self::LEGACY_PREFIX.'%'),
        ], $remember)) {
            $upgraded = $this->upgradeLegacyPassword($username, $credentials['password']);
            if (!$upgraded) {
                return back()->withErrors(['username' => '帳號或密碼不正確，或帳號尚未啟用。'])->onlyInput('username');
            }
            $guard->login($upgraded, $remember);
        }

        $request->session()->regenerate();
        $account = $guard->user();
        $account->forceFill(['last_login_at' => now()])->save();
        DB::table('ppb_auth_audits')->insert([
            'account_id' => $account->id,
            'event' => 'login',
            'ip' => substr((string) $request->ip(), 0, 45),
            'user_agent' => substr((string) $request->userAgent(), 0, 255),
            'created_at' => now(),
        ]);

        $intended = $request->session()->pull('url.intended');
        if (is_string($intended) && $this->canVisit($request, $account, $intended)) {
            return redirect()->to($intended);
        }

        return redirect()->route($this->landing($account));
    }

    private function canVisit(Request $request, PpbAccount $account, string $url): bool
    {
        if (!str_starts_with($url, $request->getSchemeAndHttpHost().'/admin/')) {
            return false;
        }
        try {
            $route = app('router')->getRoutes()->match(Request::create($url));
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
            return false;
        }

        if ($route->named('ppb.accounts.*', 'ppb.roles.*', 'ppb.line-analysts.*')) {
            return $account->roles()->where('code', 'owner')->exists();
        }
        $guarded = false;
        foreach ($route->middleware() as $middleware) {
            if (str_starts_with($middleware, PpbCan::class.':')) {
                $guarded = true;
                if (!$account->hasPpbPermission(explode(':', $middleware, 2)[1])) {
                    return false;
                }
            }
        }

        return $guarded;
    }

    private function landing(PpbAccount $account): string
    {
        foreach ([
            'schedules.view' => 'ppb.games.index',
            'evaluations.view' => 'ppb.rating.index',
            'schedules.manage' => 'ppb.manuscripts.index',
        ] as $permission => $route) {
            if ($account->hasPpbPermission($permission)) {
                return $route;
            }
        }

        $policy = app(LinePolicy::class);
        return config('ppb_line.enabled') && $policy->ready() && $policy->liffId('analyst') !== ''
            ? 'ppb.line.liff.analyst' : 'ppb.dashboard';
    }

    private function upgradeLegacyPassword(string $username, #[\SensitiveParameter] string $plain): ?PpbAccount
    {
        $account = PpbAccount::where('username', $username)->where('is_active', true)->first();
        if (!$account || !str_starts_with($account->password, self::LEGACY_PREFIX)) {
            return null;
        }

        $wrapped = substr($account->password, strlen(self::LEGACY_PREFIX));
        if (Hash::info($wrapped)['algoName'] !== 'bcrypt' || !Hash::check(md5($plain), $wrapped)) {
            return null;
        }

        // Verify outside the lock, then recheck the exact credential before replacing it.
        $hash = Hash::make($plain);

        return DB::transaction(function () use ($account, $hash) {
            $current = PpbAccount::whereKey($account->id)->where('username', $account->username)
                ->where('is_active', true)->lockForUpdate()->first();
            if (!$current || !hash_equals($account->password, $current->password)) {
                return null;
            }

            $current->password = $hash;

            return $current->save() ? $current : null;
        });
    }

    public function dashboard(): View|RedirectResponse
    {
        $account = Auth::guard('ppb')->user();

        $route = $this->landing($account);
        if ($route !== 'ppb.dashboard') {
            return redirect()->route($route);
        }

        return view('ppb.dashboard', [
            'account' => $account,
            'roleNames' => $account->roles()->pluck('name')->all(),
        ]);
    }

    public function logout(Request $request): RedirectResponse
    {
        $id = Auth::guard('ppb')->id();
        if ($id) {
            DB::table('ppb_auth_audits')->insert([
                'account_id' => $id,
                'event' => 'logout',
                'ip' => substr((string) $request->ip(), 0, 45),
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
                'created_at' => now(),
            ]);
        }
        Auth::guard('ppb')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
