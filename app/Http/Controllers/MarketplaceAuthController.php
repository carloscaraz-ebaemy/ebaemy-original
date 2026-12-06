<?php

namespace App\Http\Controllers;

use App\Services\Marketplace\MarketplaceAuthService;
use App\Services\Marketplace\MarketplaceUserMergeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;

class MarketplaceAuthController extends Controller
{
    public function __construct(
        private MarketplaceAuthService $auth,
        private MarketplaceUserMergeService $merge,
    ) {}

    /**
     * Destino tras entrar: solo rutas INTERNAS («/marketplace/…»). Antes
     * `?next=https://otro-sitio` redirigía a cualquier dominio desde un enlace
     * legítimo de ebaemy (phishing).
     */
    private static function safeNext(?string $next): string
    {
        $next = trim((string) $next);
        // Dirección completa del PROPIO dominio (enlaces viejos): se queda la ruta.
        if (preg_match('#^https?://#i', $next)) {
            $p = parse_url($next);
            $next = (($p['host'] ?? '') === request()->getHost())
                ? (($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : ''))
                : '';
        }
        if ($next === '' || $next[0] !== '/' || str_starts_with($next, '//') || str_starts_with($next, '/\\')
            || preg_match('/[\r\n]/', $next)) {
            return route('marketplace.account');
        }

        return $next;
    }

    /** GET /marketplace/login — form de email. */
    public function showLogin(Request $request)
    {
        if (Auth::guard('marketplace')->check()) {
            return redirect(self::safeNext($request->input('next')));
        }
        return view('marketplace.auth.login', [
            'next' => $request->input('next'),
        ]);
    }

    /** POST /marketplace/auth/request — envia magic link. */
    public function requestLink(Request $request)
    {
        $data = $request->validate([
            'email'       => 'required|email:rfc|max:190',
            'marketing'   => 'sometimes|boolean',
            'next'        => 'nullable|string|max:300',
        ]);

        try {
            $this->auth->requestMagicLink(
                $data['email'],
                $request,
                (bool) ($data['marketing'] ?? false),
            );
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['email' => $e->getMessage()]);
        }

        // POST-redirect-GET: redirigimos a /code para que el browser
        // tenga una URL legitima en GET (sobrevive refresh sin tirar 405).
        // Pasamos email y next via flash session (no en URL: evita
        // enumerar emails desde history).
        return redirect()->route('marketplace.auth.code_form')
            ->with('mkt_login_email', $data['email'])
            ->with('mkt_login_next', $data['next'] ?? null);
    }

    /** GET /marketplace/auth/code — pantalla para ingresar el codigo. */
    public function showCodeForm(Request $request)
    {
        $email = session('mkt_login_email');
        $next  = session('mkt_login_next');
        // Si llega aqui sin haber pedido magic link → mandamos a login.
        if (!$email) {
            return redirect()->route('marketplace.login');
        }
        // Re-flashear para que sobreviva el primer refresh.
        $request->session()->reflash();
        return view('marketplace.auth.code', [
            'email' => $email,
            'next'  => $next,
        ]);
    }

    /** POST /marketplace/auth/verify-code — entrada manual del codigo. */
    public function verifyCode(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|email:rfc|max:190',
            'code'  => 'required|digits:6',
            'next'  => 'nullable|string|max:300',
        ]);

        try {
            $user = $this->auth->verify($data['email'], null, $data['code'], $request);
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['code' => $e->getMessage()]);
        }

        // Merge ANTES del regenerate: necesitamos el session_id anonimo.
        $anonSessionId = $request->session()->getId();
        Auth::guard('marketplace')->login($user, true);
        $this->merge->mergeFromSession($user, $anonSessionId);
        $request->session()->regenerate();
        $this->flashCouponsAvailable($user, $request);

        return redirect(self::safeNext($data['next'] ?? null))
            ->with('mkt_login_ok', 'Bienvenido a ebaemy.');
    }

    /**
     * Helper: si el user logueado tiene cupones disponibles, flashea
     * un toast que el layout renderiza tras el login. Item 5 del roadmap
     * visibilidad de cupones — push proactivo al regresar al sitio.
     */
    private function flashCouponsAvailable($user, $request)
    {
        if (!$user) return;
        $count = \DB::connection('system')->table('marketplace_user_coupons as uc')
            ->join('marketplace_coupons as c', 'c.id', '=', 'uc.coupon_id')
            ->where('uc.user_id', $user->id)
            ->where('c.is_active', true)
            ->whereNull('uc.used_at')
            ->where(function ($q) {
                $q->whereNull('uc.expires_at')->orWhere('uc.expires_at', '>=', now());
            })
            ->where(function ($q) {
                $q->whereNull('c.valid_until')->orWhere('c.valid_until', '>=', now());
            })
            ->count();
        if ($count > 0) {
            $request->session()->flash('mkt_coupons_toast', $count);
        }
    }

    /** GET /marketplace/auth/verify?token=... — consume magic link directo. */
    public function verifyToken(Request $request)
    {
        $token = (string) $request->query('token');
        if ($token === '') {
            return redirect()->route('marketplace.login')->withErrors(['email' => 'Link invalido.']);
        }

        try {
            $user = $this->auth->verify(null, $token, null, $request);
        } catch (\RuntimeException $e) {
            return redirect()->route('marketplace.login')->withErrors(['email' => $e->getMessage()]);
        }

        $anonSessionId = $request->session()->getId();
        Auth::guard('marketplace')->login($user, true);
        $this->merge->mergeFromSession($user, $anonSessionId);
        $request->session()->regenerate();
        $this->flashCouponsAvailable($user, $request);

        return redirect()->route('marketplace.account')
            ->with('mkt_login_ok', 'Bienvenido a ebaemy.');
    }

    /** POST /marketplace/auth/logout — cierra sesion global. */
    public function logout(Request $request)
    {
        Auth::guard('marketplace')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('marketplace.index')
            ->with('mkt_logout_ok', 'Sesion cerrada.');
    }

    /** POST /marketplace/auth/login — email + password clasico. */
    public function loginPassword(Request $request)
    {
        $data = $request->validate([
            'email'    => 'required|email:rfc|max:190',
            'password' => 'required|string|min:1|max:200',
            'remember' => 'sometimes|boolean',
            'next'     => 'nullable|string|max:300',
        ]);
        try {
            $user = $this->auth->loginWithPassword($data['email'], $data['password'], $request);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }
        $anonSessionId = $request->session()->getId();
        Auth::guard('marketplace')->login($user, !empty($data['remember']));
        $this->merge->mergeFromSession($user, $anonSessionId);
        $request->session()->regenerate();
        $this->flashCouponsAvailable($user, $request);
        return redirect(self::safeNext($data['next'] ?? null))
            ->with('mkt_login_ok', 'Bienvenido de vuelta, ' . $user->name . '.');
    }

    /** GET /marketplace/register — form de registro completo. */
    public function showRegister(Request $request)
    {
        if (Auth::guard('marketplace')->check()) {
            return redirect()->route('marketplace.account');
        }
        return view('marketplace.auth.register', [
            'next' => $request->input('next'),
        ]);
    }

    /** POST /marketplace/register — crear cuenta con password. */
    public function register(Request $request)
    {
        $data = $request->validate([
            'name'      => 'required|string|max:120',
            'email'     => 'required|email:rfc|max:190',
            'phone'     => 'nullable|string|max:20',
            'password'  => 'required|string|min:8|max:200|confirmed',
            'marketing' => 'sometimes|boolean',
            'next'      => 'nullable|string|max:300',
        ]);
        try {
            $user = $this->auth->register($data, $request);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }
        $anonSessionId = $request->session()->getId();
        Auth::guard('marketplace')->login($user, true);
        $this->merge->mergeFromSession($user, $anonSessionId);
        $request->session()->regenerate();
        return redirect(self::safeNext($data['next'] ?? null))
            ->with('mkt_login_ok', 'Cuenta creada. Bienvenido a ebaemy, ' . $user->name . '.');
    }

    /** GET /marketplace/account/settings — perfil + password + preferencias. */
    public function settings(Request $request)
    {
        $user = Auth::guard('marketplace')->user();
        if (!$user) return redirect()->route('marketplace.login');
        $pref = \App\Models\System\MarketplaceUserPreference::firstOrCreate(
            ['user_id' => $user->id],
            ['email_frequency' => 'weekly', 'whatsapp_frequency' => 'off']
        );
        return view('marketplace.auth.settings', [
            'user' => $user,
            'pref' => $pref,
            'hasMarketingConsent' => $user->hasActiveConsent('email', 'marketing'),
            'hasPriceAlertConsent' => $user->hasActiveConsent('email', 'price_alerts'),
            'hasWaMarketingConsent' => $user->hasActiveConsent('whatsapp', 'marketing'),
        ]);
    }

    /** POST /marketplace/account/settings — guarda cambios. */
    public function saveSettings(Request $request)
    {
        $user = Auth::guard('marketplace')->user();
        if (!$user) return redirect()->route('marketplace.login');

        $data = $request->validate([
            'name'                => 'required|string|max:120',
            'phone'               => 'nullable|string|max:20',
            'current_password'    => 'nullable|string|max:200',
            'password'            => 'nullable|string|min:8|max:200|confirmed',
            'email_frequency'     => 'required|in:off,daily,weekly,monthly',
            'whatsapp_frequency'  => 'required|in:off,critical_only,weekly',
            'opt_email_marketing'   => 'sometimes|boolean',
            'opt_email_price_alerts'=> 'sometimes|boolean',
            'opt_wa_marketing'      => 'sometimes|boolean',
        ]);

        // Profile
        $user->fill([
            'name'  => trim($data['name']),
            'phone' => !empty($data['phone']) ? preg_replace('/[^\d+]/', '', $data['phone']) : null,
        ])->save();

        // Password (opcional)
        if (!empty($data['password'])) {
            try {
                $this->auth->setPassword($user, $data['current_password'] ?? null, $data['password']);
            } catch (\Illuminate\Validation\ValidationException $e) {
                return back()->withInput()->withErrors($e->errors());
            }
        }

        // Preferences
        \App\Models\System\MarketplaceUserPreference::updateOrCreate(
            ['user_id' => $user->id],
            [
                'email_frequency'    => $data['email_frequency'],
                'whatsapp_frequency' => $data['whatsapp_frequency'],
            ]
        );

        // Consents: comparar estado actual vs flag del form. Si cambia,
        // crear fila de grant o revoke (append-only).
        $this->syncConsent($user, $request, 'email',    'marketing',     !empty($data['opt_email_marketing']));
        $this->syncConsent($user, $request, 'email',    'price_alerts',  !empty($data['opt_email_price_alerts']));
        $this->syncConsent($user, $request, 'whatsapp', 'marketing',     !empty($data['opt_wa_marketing']));

        return redirect()->route('marketplace.account.settings')
            ->with('mkt_settings_ok', 'Cambios guardados.');
    }

    private function syncConsent($user, Request $request, string $channel, string $purpose, bool $wanted): void
    {
        $has = $user->hasActiveConsent($channel, $purpose);
        if ($wanted && !$has) {
            $this->auth->grantConsent($user, $channel, $purpose, 'mi_cuenta', $request);
        } elseif (!$wanted && $has) {
            $this->auth->revokeConsent($user, $channel, $purpose, 'mi_cuenta', $request);
        }
    }

    /** GET /marketplace/account/coupons — cupones de plataforma del user. */
    /**
     * Endpoint AJAX: conteo de cupones disponibles del usuario logueado +
     * lista de hostname_ids donde tiene cupones aplicables.
     *
     * Lo consume:
     *   - badge navbar (mpCouponBadge en layout.blade.php) usa `count`
     *   - card del producto (listing-card-script) usa `tenant_ids` para
     *     mostrar badge "Cupn disponible" en cards de tiendas con cupones
     *
     * Anonimous = count 0 + tenant_ids vaco.
     * Disponible = is_active + no usado + no vencido.
     */
    public function accountCouponsCount(Request $request)
    {
        $user = Auth::guard('marketplace')->user();
        if (!$user) {
            return response()->json(['count' => 0, 'tenant_ids' => []]);
        }

        $rows = \DB::connection('system')->table('marketplace_user_coupons as uc')
            ->join('marketplace_coupons as c', 'c.id', '=', 'uc.coupon_id')
            ->where('uc.user_id', $user->id)
            ->where('c.is_active', true)
            ->whereNull('uc.used_at')
            ->where(function ($q) {
                $q->whereNull('uc.expires_at')->orWhere('uc.expires_at', '>=', now());
            })
            ->where(function ($q) {
                $q->whereNull('c.valid_until')->orWhere('c.valid_until', '>=', now());
            })
            ->select('c.tenant_id', 'c.scope')
            ->get();

        // tenant_ids: dnde el user tiene cupones aplicables. Si scope=tenant,
        // el tenant_id es especfico; si scope=platform sin tenant_id, marcamos
        // 'all' (aplica a cualquier tienda  hoy no implementado pero
        // futuro-proof).
        $tenantIds = $rows->pluck('tenant_id')->filter()->unique()->values()->all();

        return response()->json([
            'count'      => $rows->count(),
            'tenant_ids' => array_map('intval', $tenantIds),
        ]);
    }

    public function accountCoupons(Request $request)
    {
        $user = Auth::guard('marketplace')->user();
        if (!$user) return redirect()->route('marketplace.login');
        $rows = \DB::connection('system')->table('marketplace_user_coupons as uc')
            ->join('marketplace_coupons as c', 'c.id', '=', 'uc.coupon_id')
            ->where('uc.user_id', $user->id)
            ->where('c.is_active', true)
            ->orderByDesc('uc.id')
            ->limit(100)
            ->select(
                'uc.id', 'uc.assigned_at', 'uc.used_at', 'uc.expires_at',
                'uc.redeemed_hostname_id', 'uc.redeemed_order_id',
                'c.code', 'c.name', 'c.description', 'c.type', 'c.value',
                'c.min_subtotal', 'c.scope', 'c.tenant_id', 'c.valid_until'
            )
            ->get();
        return view('marketplace.auth.coupons', [
            'user'    => $user,
            'coupons' => $rows,
        ]);
    }

    /** GET /marketplace/auth/google — redirige a Google OAuth. */
    public function googleRedirect(Request $request)
    {
        // Guardamos 'next' en session para usarlo al volver del callback.
        $request->session()->put('mkt_google_next', $request->input('next'));
        if (!config('services.google.client_id') || !config('services.google.client_secret')) {
            return redirect()->route('marketplace.login')
                ->withErrors(['email' => 'Google login no esta configurado en este server.']);
        }
        return Socialite::driver('google')
            ->scopes(['openid', 'profile', 'email'])
            ->redirectUrl(url('/marketplace/auth/google/callback'))
            ->redirect();
    }

    /** GET /marketplace/auth/google/callback — recibe el code de Google. */
    public function googleCallback(Request $request)
    {
        if ($request->filled('error')) {
            return redirect()->route('marketplace.login')
                ->withErrors(['email' => 'Cancelaste el acceso con Google.']);
        }
        try {
            $googleUser = Socialite::driver('google')
                ->redirectUrl(url('/marketplace/auth/google/callback'))
                ->user();
        } catch (\Throwable $e) {
            logger()->warning('Google OAuth failed', ['err' => $e->getMessage()]);
            return redirect()->route('marketplace.login')
                ->withErrors(['email' => 'No pudimos completar el login con Google. Intenta de nuevo.']);
        }

        try {
            $user = $this->auth->loginOrRegisterGoogle($googleUser, $request);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return redirect()->route('marketplace.login')->withErrors($e->errors());
        }

        $anonSessionId = $request->session()->getId();
        Auth::guard('marketplace')->login($user, true);
        $this->merge->mergeFromSession($user, $anonSessionId);
        $next = $request->session()->pull('mkt_google_next');
        $request->session()->regenerate();

        return redirect(self::safeNext($next))
            ->with('mkt_login_ok', 'Bienvenido, ' . $user->name . '.');
    }

    /** GET /marketplace/account/orders — historial cross-tenant. */
    public function accountOrders(Request $request)
    {
        $user = Auth::guard('marketplace')->user();
        if (!$user) {
            return redirect()->route('marketplace.login');
        }
        $orders = \DB::connection('system')->table('marketplace_user_orders as o')
            ->leftJoin('hostnames as h', 'h.id', '=', 'o.hostname_id')
            ->where('o.user_id', $user->id)
            ->orderByDesc('o.confirmed_at')
            ->orderByDesc('o.id')
            ->limit(50)
            ->select('o.*', 'h.fqdn as tenant_fqdn')
            ->get();

        // Lo que la tienda hizo con cada paquete, el enlace con token al pedido
        // y el WhatsApp de la tienda: antes esta pantalla no tenía ninguna
        // salida (ni detalle, ni escribir, ni «tuve un problema»).
        $subs = \App\Models\System\TenantMarketplaceOrder::query()
            ->whereIn('tenant_order_id', $orders->pluck('order_id')->filter()->all())
            ->whereIn('hostname_id', $orders->pluck('hostname_id')->filter()->all())
            ->with('marketplaceOrder')
            ->get()
            ->keyBy(fn ($s) => $s->hostname_id . ':' . $s->tenant_order_id);
        $whatsapp = \DB::connection('system')->table('marketplace_listings')
            ->whereIn('hostname_id', $orders->pluck('hostname_id')->filter()->unique()->all())
            ->whereNotNull('seller_whatsapp')
            ->orderByDesc('updated_at')
            ->get(['hostname_id', 'seller_whatsapp'])
            ->unique('hostname_id')
            ->mapWithKeys(function ($r) {
                $d = preg_replace('/\D+/', '', (string) $r->seller_whatsapp);
                if (strlen($d) === 9) $d = '51' . $d;
                return [$r->hostname_id => strlen($d) >= 11 ? $d : null];
            });

        return view('marketplace.auth.orders', [
            'user'     => $user,
            'orders'   => $orders,
            'subs'     => $subs,
            'whatsapp' => $whatsapp,
        ]);
    }

    /** GET /marketplace/account — resumen de actividad del comprador. */
    public function account(Request $request)
    {
        $user = Auth::guard('marketplace')->user();
        if (!$user) {
            return redirect()->route('marketplace.login');
        }

        // Counts en una sola tanda — todas son queries indexadas baratas.
        $favCount    = \DB::connection('system')->table('marketplace_favorites')
                          ->where('user_id', $user->id)->count();
        $ordersCount = \DB::connection('system')->table('marketplace_user_orders')
                          ->where('user_id', $user->id)
                          ->whereNotNull('confirmed_at')
                          ->count();
        // Ultimas 4 vistas para mostrar como "Sigue donde lo dejaste".
        $recentViews = \DB::connection('system')->table('marketplace_user_views as v')
            ->join('marketplace_listings as l', 'l.id', '=', 'v.listing_id')
            ->where('v.user_id', $user->id)
            ->where('l.is_active', true)
            ->where('l.status', 'active')
            ->orderByDesc('v.viewed_at')
            ->limit(4)
            ->select('l.id', 'l.title', 'l.slug', 'l.image_url', 'l.price', 'l.mp_price', 'v.viewed_at')
            ->get();
        // Top 3 categorias de interes (si el job ya corrio).
        $interests = \DB::connection('system')->table('marketplace_user_interests as i')
            ->leftJoin('marketplace_categories as c', 'c.id', '=', 'i.category_id')
            ->where('i.user_id', $user->id)
            ->orderByDesc('i.score')
            ->limit(3)
            ->select('c.name', 'c.full_slug', 'i.score')
            ->get();

        return view('marketplace.auth.account', [
            'user'         => $user,
            'favCount'     => $favCount,
            'ordersCount'  => $ordersCount,
            'recentViews'  => $recentViews,
            'interests'    => $interests,
        ]);
    }
}
