@extends('marketplace.layout')

@section('title', 'Ingresa el codigo')
@section('robots', 'noindex, follow')

@section('content')
<div class="mp-auth-wrap">
    <div class="mp-auth-card">
        <h1 class="mp-auth-title">Revisa tu correo</h1>
        <p class="mp-auth-subtitle">
            Te enviamos un codigo de 6 digitos a <strong>{{ $email }}</strong>.
            Ingresalo aqui o haz click en el link del correo.
        </p>

        @if($errors->any())
            <div class="mp-auth-error">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('marketplace.auth.verify_code') }}" novalidate>
            @csrf
            <input type="hidden" name="email" value="{{ $email }}">
            @if(!empty($next))
                <input type="hidden" name="next" value="{{ $next }}">
            @endif

            <label class="mp-auth-label" for="mpAuthCode">Codigo de 6 digitos</label>
            <input id="mpAuthCode" type="text" name="code" required
                   inputmode="numeric" pattern="[0-9]*" maxlength="6"
                   autocomplete="one-time-code"
                   placeholder="123456"
                   class="mp-auth-input mp-auth-input--code"
                   autofocus>

            <button type="submit" class="mp-auth-submit">Entrar</button>
        </form>

        <p class="mp-auth-footer">
            ¿No te llego el correo? Revisa tu carpeta de spam o
            <a href="{{ route('marketplace.login') }}" style="color:#0c6b65">solicitalo de nuevo</a>.
            El codigo expira en 15 minutos.
        </p>
    </div>
</div>


@endsection
