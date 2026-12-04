@extends('marketplace.layout')

@section('title', 'Entra a ebaemy')
@section('robots', 'noindex, follow')

@section('content')
<div class="mp-auth-wrap">
    <div class="mp-auth-card">
        <h1 class="mp-auth-title">Entra a ebaemy</h1>
        <p class="mp-auth-subtitle">Ingresa con tu contraseña o pidemos un codigo de un solo uso a tu email.</p>

        @if($errors->any())
            <div class="mp-auth-error">{{ $errors->first() }}</div>
        @endif

        {{-- Login social: Google (1 click). Arriba del form porque
             es el camino mas corto para el comprador que ya tiene
             cuenta Google (la mayoria). --}}
        <a href="{{ route('marketplace.auth.google', ['next' => $next]) }}" class="mp-auth-social mp-auth-social--google">
            <svg width="18" height="18" viewBox="0 0 48 48" aria-hidden="true">
                <path fill="#4285f4" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/>
                <path fill="#34a853" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/>
                <path fill="#fbbc05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/>
                <path fill="#ea4335" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/>
            </svg>
            <span>Continuar con Google</span>
        </a>

        <div class="mp-auth-divider"><span>o</span></div>

        {{-- Toggle entre password y magic link --}}
        <div class="mp-auth-tabs" role="tablist">
            <button type="button" class="mp-auth-tab is-active" data-tab="pwd" role="tab">Con contraseña</button>
            <button type="button" class="mp-auth-tab" data-tab="magic" role="tab">Codigo por email</button>
        </div>

        {{-- Tab 1: email + password --}}
        <form id="mp-auth-pwd-form" method="POST" action="{{ route('marketplace.auth.login_password') }}" novalidate>
            @csrf
            @if(!empty($next))<input type="hidden" name="next" value="{{ $next }}">@endif

            <label class="mp-auth-label" for="mpAuthPwdEmail">Email</label>
            <input id="mpAuthPwdEmail" type="email" name="email" required value="{{ old('email') }}"
                   placeholder="tu@email.com" autocomplete="email" class="mp-auth-input">

            <label class="mp-auth-label" for="mpAuthPwd">Contraseña</label>
            <input id="mpAuthPwd" type="password" name="password" required minlength="1"
                   autocomplete="current-password" class="mp-auth-input">

            <label class="mp-auth-check">
                <input type="checkbox" name="remember" value="1" checked>
                <span>Recordarme en este dispositivo</span>
            </label>

            <button type="submit" class="mp-auth-submit">Entrar</button>

            <p class="mp-auth-helper">
                ¿No tienes cuenta? <a href="{{ route('marketplace.register', ['next' => $next]) }}">Crear cuenta gratis</a>
            </p>
            <p class="mp-auth-helper">
                ¿Olvidaste tu contraseña? <a href="#" data-switch-tab="magic">Recibe un codigo por email</a>
            </p>
        </form>

        {{-- Tab 2: magic link (passwordless) --}}
        <form id="mp-auth-magic-form" method="POST" action="{{ route('marketplace.auth.request') }}" style="display:none" novalidate>
            @csrf
            @if(!empty($next))<input type="hidden" name="next" value="{{ $next }}">@endif

            <label class="mp-auth-label" for="mpAuthMagicEmail">Tu email</label>
            <input id="mpAuthMagicEmail" type="email" name="email" required value="{{ old('email') }}"
                   placeholder="tu@email.com" autocomplete="email" class="mp-auth-input">

            <label class="mp-auth-check">
                <input type="checkbox" name="marketing" value="1" {{ old('marketing') ? 'checked' : '' }}>
                <span>Quiero recibir ofertas y avisos de descuento</span>
            </label>

            <button type="submit" class="mp-auth-submit">Enviarme el codigo</button>

            <p class="mp-auth-helper">
                Tambien creamos tu cuenta automaticamente si es la primera vez.
            </p>
        </form>
    </div>
</div>



<script>
(function () {
    const tabs = document.querySelectorAll('.mp-auth-tab');
    const pwdForm = document.getElementById('mp-auth-pwd-form');
    const magicForm = document.getElementById('mp-auth-magic-form');
    function show(which) {
        tabs.forEach(t => t.classList.toggle('is-active', t.dataset.tab === which));
        pwdForm.style.display   = which === 'pwd'   ? '' : 'none';
        magicForm.style.display = which === 'magic' ? '' : 'none';
        // Copiar email entre forms para no perderlo al cambiar tab.
        const fromEmail = (which === 'pwd' ? magicForm : pwdForm).querySelector('input[type=email]').value;
        if (fromEmail) (which === 'pwd' ? pwdForm : magicForm).querySelector('input[type=email]').value = fromEmail;
    }
    tabs.forEach(t => t.addEventListener('click', () => show(t.dataset.tab)));
    document.querySelectorAll('[data-switch-tab]').forEach(a => {
        a.addEventListener('click', (e) => { e.preventDefault(); show(a.dataset.switchTab); });
    });
})();
</script>
@endsection
