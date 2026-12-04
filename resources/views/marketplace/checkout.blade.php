@extends('marketplace.layout')

@section('title', 'Finalizar pedido — Marketplace ebaemy')
@section('description', 'Completa tus datos de entrega. Cada tienda gestiona su propio envío y comprobante.')
@section('robots', 'noindex, follow')
@section('canonical', route('marketplace.checkout'))
@push('styles')
<link rel="stylesheet" href="{{ asset_v('css/mp-checkout.css') }}">
@endpush



@section('content')

<nav class="mp-breadcrumb" aria-label="breadcrumb">
    <a href="{{ route('marketplace.index') }}">Marketplace</a>
    <span class="sep">›</span>
    <a href="{{ route('marketplace.cart') }}">Carrito</a>
    <span class="sep">›</span>
    <span style="color:var(--mp-ink);font-weight:500">Finalizar pedido</span>
</nav>

<h1 style="margin:0 0 20px; font-size: clamp(22px, 3vw, 28px); color: var(--mp-ink, #111827);">
    Finalizar pedido
</h1>

@if($errors->any())
    <div class="mp-co-error">
        <strong>Revisa estos puntos:</strong>
        <ul style="margin: 6px 0 0 20px">
            @foreach($errors->all() as $err)
                <li>{{ $err }}</li>
            @endforeach
        </ul>
    </div>
@endif

<form method="POST" action="{{ route('marketplace.checkout.store') }}" id="mpCheckoutForm" novalidate>
    @csrf
    <input type="text" name="website" tabindex="-1" autocomplete="off"
           style="position:absolute;left:-9999px;width:1px;height:1px;opacity:0" aria-hidden="true">

    <div class="mp-co-grid">
        <div>
            {{-- Rediseño 2026-10-27: dos pasos en vez de cuatro tarjetas.
                 El documento va primero porque autocompleta el nombre; el
                 distrito es UN buscador (los tres <select> siguen ocultos como
                 almacen, con los mismos name= que espera el servidor). --}}
            <section class="mp-co-card mp-co-step">
                <h3><span class="mp-co-step__n">1</span> Tus datos</h3>
                <div class="mp-co-doc">
                    @php $selDoc = old('customer_doc_type', 'DNI'); @endphp
                    <div>
                        <label for="coDocType">Documento</label>
                        <select id="coDocType" name="customer_doc_type">
                            @foreach(['DNI','RUC','CE','Pasaporte'] as $t)
                                <option value="{{ $t }}" {{ $selDoc === $t ? 'selected' : '' }}>{{ $t }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="coDocNum">Número <span class="mp-co-opt">· completa tu nombre solo</span></label>
                        <input id="coDocNum" type="text" name="customer_doc_number" maxlength="20" inputmode="numeric" autocomplete="off" value="{{ old('customer_doc_number') }}">
                        <div class="mp-co-doc-status" data-doc-status aria-live="polite"></div>
                    </div>
                </div>

                <label for="coName">Nombre completo o razón social *</label>
                <input id="coName" type="text" name="customer_name" required maxlength="180" autocomplete="name" value="{{ old('customer_name') }}">

                <div class="mp-co-row">
                    <div>
                        <label for="coPhone">WhatsApp * <span class="mp-co-opt">· aquí te confirman</span></label>
                        <input id="coPhone" type="tel" name="customer_phone" required maxlength="40" inputmode="numeric" autocomplete="tel" placeholder="9XX XXX XXX" value="{{ old('customer_phone') }}">
                    </div>
                    <div>
                        <label for="coEmail">Email <span class="mp-co-opt">(opcional)</span></label>
                        <input id="coEmail" type="email" name="customer_email" maxlength="180" autocomplete="email" placeholder="Para tu comprobante" value="{{ old('customer_email') }}">
                    </div>
                </div>
            </section>

            <section class="mp-co-card mp-co-step">
                <h3><span class="mp-co-step__n">2</span> ¿Dónde lo entregamos?</h3>

                <label for="coPlace">Distrito *</label>
                <div class="mp-co-place">
                    <input id="coPlace" type="text" autocomplete="off" placeholder="Escribe tu distrito, p. ej. Miraflores o Talara"
                           role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="coPlaceList" data-place-input>
                    <ul id="coPlaceList" class="mp-co-place__list" role="listbox" hidden data-place-list></ul>
                </div>
                {{-- Almacen del ubigeo: ocultos pero vivos (los usa el envio por
                     zona y el autocompletado del RUC). --}}
                <div class="mp-co-ubigeo-store" aria-hidden="true">
                    <select name="delivery_department" data-ubigeo="dep" data-old="{{ old('delivery_department') }}" tabindex="-1"><option value="">—</option></select>
                    <select name="delivery_province" data-ubigeo="prov" data-old="{{ old('delivery_province') }}" tabindex="-1" disabled><option value="">—</option></select>
                    <select name="delivery_district" data-ubigeo="dist" data-old="{{ old('delivery_district') }}" tabindex="-1" disabled><option value="">—</option></select>
                </div>

                <label for="coAddr">Dirección *</label>
                <input id="coAddr" type="text" name="delivery_address" required maxlength="500" autocomplete="street-address"
                       placeholder="Ej. Av. Arequipa 123, dpto 4B"
                       value="{{ old('delivery_address') }}">

                <details class="mp-co-notes" {{ old('delivery_notes') ? 'open' : '' }}>
                    <summary>+ Agregar referencia o indicaciones</summary>
                    <textarea name="delivery_notes" rows="2" maxlength="1000" placeholder="Frente al parque, tocar el timbre 2, horario…">{{ old('delivery_notes') }}</textarea>
                </details>
            </section>

            <div class="mp-co-foot">
                <p class="mp-co-foot__pay"><span class="mp-co-paytag">✓ Sin pago adelantado</span> Pagas a cada tienda cuando te escribe (Yape, Plin, transferencia o contraentrega).</p>
                <label class="mp-co-optin">
                    <input type="checkbox" name="accepts_marketing" value="1" {{ old('accepts_marketing') ? 'checked' : '' }}>
                    <span>Quiero recibir ofertas de ebaemy y sus tiendas por WhatsApp o email. Puedo darme de baja cuando quiera.</span>
                </label>
            </div>
        </div>

        <aside class="mp-co-card mp-co-summary">
            <h3>📋 Resumen del pedido</h3>

            {{-- Paquetes, no «tiendas»: el comprador quiere saber como le llega.
                 Si hay mas de una tienda se dice desde el principio, porque
                 le escribiran, le enviaran y le facturaran por separado. --}}
            @if($stores->count() > 1)
                <p class="mp-co-pk-intro">📦 Tu pedido llega en <strong>{{ $stores->count() }} paquetes</strong>: cada tienda envía el suyo.</p>
            @endif

            @foreach($stores as $store)
                @php
                    $shipLima = \App\Services\Marketplace\ShippingSummaryText::forZone($store['shipping'] ?? null, 'lima', (float) $store['subtotal']);
                    $shipProv = \App\Services\Marketplace\ShippingSummaryText::forZone($store['shipping'] ?? null, 'province', (float) $store['subtotal']);
                @endphp
                <div class="mp-co-store-block" data-store-block data-hostname-id="{{ $store['hostname_id'] }}" data-subtotal="{{ $store['subtotal'] }}"
                     data-ship-lima='@json($shipLima)' data-ship-province='@json($shipProv)'>
                    <div class="mp-co-pk-head">
                        @if($stores->count() > 1)<span class="mp-co-pk-tag">Paquete {{ $loop->iteration }}</span>@endif
                        <span class="name">Lo envía {{ $store['tenant_name'] }}</span>
                    </div>
                    @php $coPay = \App\Services\Marketplace\PaymentSummaryText::short(\App\Services\Marketplace\PaymentSummaryText::from($store['shipping'] ?? null)); @endphp
                    <p class="mp-co-pk-pay">{{ $coPay ? 'Le pagas con ' . $coPay . '.' : 'Te indica cómo pagar al confirmar.' }}</p>
                    @foreach($store['items'] as $line)
                        <div class="mp-co-line">
                            <span>{{ $line['quantity'] }}× {{ \Illuminate\Support\Str::limit($line['title'] . (!empty($line['variant_name']) ? ' · ' . $line['variant_name'] : ''), 44) }}</span>
                            <span class="price">S/ {{ number_format($line['price'] * $line['quantity'], 2) }}</span>
                        </div>
                    @endforeach

                    {{-- Cupón por tienda: cada seller administra sus propios cupones
                         en el panel del tenant. AJAX valida y persiste en sesión
                         para sobrevivir navegación/recarga. --}}
                    @php
                        $appliedCoupon = $appliedCoupons[$store['hostname_id']] ?? null;
                    @endphp
                    <div class="mp-co-coupon" data-applied="{{ $appliedCoupon ? '1' : '0' }}">
                        <div class="mp-co-coupon__input-row">
                            <input type="text"
                                   class="mp-co-coupon__input"
                                   placeholder="Cupón de descuento"
                                   maxlength="60"
                                   data-coupon-input
                                   value="{{ $appliedCoupon['code'] ?? '' }}"
                                   {{ $appliedCoupon ? 'readonly' : '' }}
                                   autocomplete="off">
                            @if($appliedCoupon)
                                <button type="button" class="mp-co-coupon__btn is-applied" data-coupon-btn data-applied="1">
                                    Aplicado ✓
                                </button>
                                <button type="button" class="mp-co-coupon__remove" data-coupon-remove title="Quitar cupón">
                                    ✕
                                </button>
                            @else
                                <button type="button" class="mp-co-coupon__btn" data-coupon-btn>
                                    Aplicar
                                </button>
                            @endif
                        </div>
                        {{-- Sin espacios dentro: vacio tiene que ser :empty para que no deje hueco. --}}
                        <div class="mp-co-coupon__msg {{ $appliedCoupon ? 'is-ok' : '' }}" data-coupon-msg>{{ $appliedCoupon ? '✓ Cupón aplicado: -S/ ' . number_format($appliedCoupon['discount'], 2) : '' }}</div>
                        <input type="hidden" name="coupons[{{ $store['hostname_id'] }}]" data-coupon-hidden value="{{ $appliedCoupon['code'] ?? '' }}">
                        <input type="hidden" data-applied-discount value="{{ $appliedCoupon['discount'] ?? 0 }}">
                    </div>

                    {{-- Cupones disponibles para el comprador en esta tienda
                         (asignados al user en marketplace_user_coupons que
                         cumplan ventana de validez + scope + min_subtotal).
                         Click en cualquiera  autocompleta el input + dispara
                         Aplicar. As el comprador no tiene que recordar el
                         cdigo: ve sus cupones y elige el ms conveniente. --}}
                    @if(isset($platformCoupons) && ($plat = $platformCoupons->get($store['hostname_id'])) && $plat->isNotEmpty())
                        @php
                            $bestPlat = $plat->sortByDesc('discount')->first();
                        @endphp
                        <div class="mp-co-avail-coupons">
                            <p class="mp-co-avail-coupons__title">
                                🎟️ Tienes {{ $plat->count() }} {{ $plat->count() === 1 ? 'cupn disponible' : 'cupones disponibles' }} para esta tienda
                            </p>
                            <div class="mp-co-avail-coupons__list">
                                @foreach($plat->sortByDesc('discount') as $item)
                                    @php $c = $item['coupon']; @endphp
                                    <button type="button"
                                            class="mp-co-avail-coupon {{ $loop->first ? 'is-best' : '' }}"
                                            data-coupon-suggest="{{ $c->code }}"
                                            title="{{ $c->name }} - Aplicar"
                                    >
                                        <span class="mp-co-avail-coupon__code">{{ $c->code }}</span>
                                        <span class="mp-co-avail-coupon__value">
                                            {{ $c->type === 'percent' ? '-' . (int) $c->value . '%' : '-S/ ' . number_format($c->value, 0) }}
                                        </span>
                                        <span class="mp-co-avail-coupon__save">Ahorras S/ {{ number_format($item['discount'], 2) }}</span>
                                        @if($loop->first)<span class="mp-co-avail-coupon__badge">MEJOR</span>@endif
                                    </button>
                                @endforeach
                            </div>
                            <p class="mp-co-avail-coupons__hint">Toca uno para aplicarlo automticamente</p>
                        </div>
                    @endif
                    <div class="mp-co-pk-ship" data-ship-line>
                        <span>🚚 Envío</span>
                        <span class="mp-co-pk-ship__v" data-ship-text>Elige tu distrito</span>
                    </div>
                    <div class="mp-co-pk-ship__detail" data-ship-detail></div>
                </div>
            @endforeach

            @php
                $platDiscount = (float) ($platformDiscountTotal ?? 0);
                $totalAfterPlat = max(0, (float) $summary['total'] - $platDiscount);
            @endphp
            <div class="mp-co-totals">
                <div class="mp-co-line"><span>Productos ({{ $summary['count'] }})</span><span data-summary-subtotal>S/ {{ number_format($summary['total'], 2) }}</span></div>
                <div class="mp-co-line mp-co-line--discount" data-summary-discount-row style="display:none">
                    <span>Descuento (cupones)</span>
                    <span data-summary-discount style="color:#16a34a;font-weight:700">-S/ 0.00</span>
                </div>
                @if($platDiscount > 0)
                    <div class="mp-co-line mp-co-line--discount" data-plat-discount="{{ $platDiscount }}">
                        <span>Descuento (plataforma)</span>
                        <span style="color:#16a34a;font-weight:700">-S/ {{ number_format($platDiscount, 2) }}</span>
                    </div>
                @endif
                {{-- El envio no se cobra aqui: cada tienda lo cobra al coordinar.
                     Se calcula para el distrito elegido (ver forZone) para que
                     el total estimado no sorprenda. --}}
                <div class="mp-co-line"><span>Envío</span><span data-ship-total style="color:#6b7280">Elige tu distrito</span></div>
                <div class="total"><span><strong>Total estimado</strong></span><span class="v" data-summary-total>S/ {{ number_format($totalAfterPlat, 2) }}</span></div>
                <p class="mp-co-total-note" data-ship-note>Elige tu distrito arriba para sumar el envío.</p>
            </div>

            <button type="submit" class="mp-co-submit">Confirmar pedido →</button>

            {{-- Que pasa despues, en positivo: antes era un recuadro amarillo
                 de «advertencia» que asustaba justo al confirmar. --}}
            <div class="mp-co-next">
                <p class="mp-co-next__title">Después de confirmar</p>
                <ol>
                    <li>{{ $stores->count() > 1 ? 'Cada tienda te escribe' : 'La tienda te escribe' }} por WhatsApp para coordinar el pago y la entrega.</li>
                    <li>Pagas {{ $stores->count() > 1 ? 'a cada tienda' : 'a la tienda' }} con Yape, Plin, transferencia o contraentrega, según acepte.</li>
                    <li>Recibes tu boleta o factura{{ $stores->count() > 1 ? ' de cada tienda' : '' }} y tu {{ $stores->count() > 1 ? 'paquete' : 'pedido' }}.</li>
                </ol>
            </div>
        </aside>
    </div>

    {{-- Barra fija solo-móvil: total siempre visible + Confirmar sin tener que
         scrollear hasta el final. Vive dentro del <form> para que el botón
         submitee normalmente. El total se sincroniza desde [data-summary-total]. --}}
    <div class="mp-co-sticky" aria-hidden="false">
        <div class="mp-co-sticky__total">
            <span class="mp-co-sticky__label">Total</span>
            <span class="mp-co-sticky__value" data-summary-total-sticky>S/ {{ number_format($totalAfterPlat, 2) }}</span>
        </div>
        <button type="submit" class="mp-co-sticky__btn">Confirmar pedido →</button>
    </div>
</form>



@push('scripts')
<script>
(function(){
    const VALIDATE_URL = @json(route('marketplace.checkout.coupon'));
    const REMOVE_URL_BASE = @json(url('/marketplace/checkout/coupon'));

    // Trackea descuento por tienda. Se hidrata desde data-applied-discount al
    // cargar para que el resumen ya refleje los cupones persistidos.
    const appliedDiscounts = {};

    function recalcSummary() {
        const subtotalEl = document.querySelector('[data-summary-subtotal]');
        const totalEl    = document.querySelector('[data-summary-total]');
        const discRow    = document.querySelector('[data-summary-discount-row]');
        const discEl     = document.querySelector('[data-summary-discount]');
        if (!subtotalEl || !totalEl) return;

        let subtotal = 0;
        document.querySelectorAll('[data-store-block]').forEach(el => {
            subtotal += parseFloat(el.dataset.subtotal || 0);
        });
        const discount = Object.values(appliedDiscounts).reduce((a, b) => a + b, 0);
        // El descuento de plataforma ya venia restado en el total del servidor;
        // al recalcular hay que volver a restarlo o desaparecia del total.
        const platEl = document.querySelector('[data-plat-discount]');
        const plat = platEl ? parseFloat(platEl.dataset.platDiscount || 0) : 0;

        // Envio del distrito elegido (window.__mpShipZone lo pone el selector).
        const zone = window.__mpShipZone || null;
        const shipTotalEl = document.querySelector('[data-ship-total]');
        const shipNoteEl  = document.querySelector('[data-ship-note]');
        let ship = 0, pending = 0;
        document.querySelectorAll('[data-store-block]').forEach(el => {
            const txt = el.querySelector('[data-ship-text]');
            const det = el.querySelector('[data-ship-detail]');
            if (!zone) {
                if (txt) { txt.textContent = 'Elige tu distrito'; txt.className = 'mp-co-pk-ship__v'; }
                if (det) det.textContent = '';
                return;
            }
            let r = null;
            try { r = JSON.parse(el.dataset[zone === 'lima' ? 'shipLima' : 'shipProvince'] || 'null'); } catch (e) {}
            if (!r) return;
            if (txt) { txt.textContent = r.text; txt.className = 'mp-co-pk-ship__v' + (r.free ? ' is-free' : '') + (r.pending ? ' is-pending' : ''); }
            if (det) det.textContent = r.detail || '';
            if (r.amount !== null && r.amount !== undefined) ship += parseFloat(r.amount);
            if (r.pending) pending++;
        });

        const total = Math.max(0, subtotal - discount - plat) + (zone ? ship : 0);

        const fmt = n => 'S/ ' + n.toFixed(2);
        subtotalEl.textContent = fmt(subtotal);
        if (discount > 0) {
            discRow.style.display = '';
            discEl.textContent = '-' + fmt(discount);
        } else {
            discRow.style.display = 'none';
        }
        if (shipTotalEl) {
            shipTotalEl.textContent = !zone ? 'Elige tu distrito'
                : (ship > 0 ? fmt(ship) + (pending ? ' + por confirmar' : '') : (pending ? 'Por confirmar' : 'Gratis'));
        }
        if (shipNoteEl) {
            shipNoteEl.textContent = !zone ? 'Elige tu distrito arriba para sumar el envío.'
                : (pending ? 'Parte del envío te lo confirma la tienda por WhatsApp. Pagas a cada tienda al coordinar.'
                           : 'Pagas a cada tienda cuando te escriba para coordinar la entrega.');
        }
        totalEl.textContent = fmt(total);
    }
    window.mpRecalcSummary = recalcSummary;

    document.querySelectorAll('[data-store-block]').forEach(block => {
        const hostnameId = block.dataset.hostnameId;
        const input  = block.querySelector('[data-coupon-input]');
        const btn    = block.querySelector('[data-coupon-btn]');
        const msg    = block.querySelector('[data-coupon-msg]');
        const hidden = block.querySelector('[data-coupon-hidden]');
        const couponBox = block.querySelector('.mp-co-coupon');
        const removeBtn = block.querySelector('[data-coupon-remove]');
        const appliedDiscountEl = block.querySelector('[data-applied-discount]');

        // Hidratar descuento ya aplicado (cupón sobrevivió a recarga)
        const initialDiscount = parseFloat(appliedDiscountEl?.value || 0);
        if (initialDiscount > 0) {
            appliedDiscounts[hostnameId] = initialDiscount;
        }

        async function apply() {
            const code = (input.value || '').trim().toUpperCase();
            if (!code) {
                msg.textContent = 'Ingresa un código.';
                msg.className = 'mp-co-coupon__msg is-error';
                return;
            }
            btn.disabled = true;
            btn.textContent = 'Validando…';
            msg.textContent = '';
            try {
                const res = await fetch(VALIDATE_URL, {
                    method: 'POST',
                    headers: await window.mpCsrfHeaders({
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                    }),
                    credentials: 'same-origin',
                    body: JSON.stringify({ hostname_id: hostnameId, code }),
                });
                const data = await res.json();
                if (res.ok && data.success) {
                    // Recargamos para que el server-rendered state refleje
                    // todo (boton "Aplicado", X de remover, descuento). Es
                    // más simple que mutar el DOM y mantiene server como
                    // fuente de verdad.
                    window.location.reload();
                } else {
                    msg.textContent = data.message || 'No se pudo validar el cupón.';
                    msg.className = 'mp-co-coupon__msg is-error';
                    btn.textContent = 'Aplicar';
                    btn.disabled = false;
                }
            } catch (e) {
                msg.textContent = 'Error de red. Intenta de nuevo.';
                msg.className = 'mp-co-coupon__msg is-error';
                btn.textContent = 'Aplicar';
                btn.disabled = false;
            }
        }

        async function remove() {
            if (!confirm('¿Quitar el cupón aplicado en esta tienda?')) return;
            try {
                const res = await fetch(REMOVE_URL_BASE + '/' + hostnameId, {
                    method: 'DELETE',
                    headers: await window.mpCsrfHeaders({ 'Accept': 'application/json' }),
                    credentials: 'same-origin',
                });
                if (res.ok) window.location.reload();
                else alert('No se pudo quitar el cupón.');
            } catch (e) {
                alert('Error de red. Intenta de nuevo.');
            }
        }

        // Si ya está aplicado, el boton Aplicar no debería re-validar — el
        // usuario quita primero, luego aplica otro.
        if (couponBox?.dataset.applied !== '1') {
            btn.addEventListener('click', apply);
            input.addEventListener('keydown', e => {
                if (e.key === 'Enter') { e.preventDefault(); apply(); }
            });
        }
        if (removeBtn) removeBtn.addEventListener('click', remove);

        // Click en un cupn sugerido (item 3 del roadmap) → autocompleta el
        // input y dispara apply. Si ya hay un cupn aplicado, primero confirmar
        // que el user quiere reemplazarlo (remove + apply nuevo).
        block.querySelectorAll('[data-coupon-suggest]').forEach(chip => {
            chip.addEventListener('click', async (e) => {
                e.preventDefault();
                const suggestedCode = chip.dataset.couponSuggest;
                if (!suggestedCode) return;
                if (couponBox?.dataset.applied === '1') {
                    if (!confirm('Ya tienes un cupn aplicado en esta tienda. Quers reemplazarlo por ' + suggestedCode + '?')) return;
                    // Quitamos el actual y al cargar de nuevo el user podr aplicar el nuevo
                    try {
                        await fetch(REMOVE_URL_BASE + '/' + hostnameId, {
                            method: 'DELETE',
                            headers: await window.mpCsrfHeaders({ 'Accept': 'application/json' }),
                            credentials: 'same-origin',
                        });
                    } catch (e) {}
                }
                input.value = suggestedCode;
                input.readOnly = false;
                // Reusamos la lgica de apply (mismo endpoint, mismo flow)
                apply();
            });
        });
    });

    // Render inicial del resumen reflejando cupones persistidos
    recalcSummary();

    // ── Barra fija móvil: espejar el Total en tiempo real ──────────────────
    (function () {
        const src = document.querySelector('[data-summary-total]');
        const dst = document.querySelector('[data-summary-total-sticky]');
        if (!src || !dst) return;
        const sync = () => { dst.textContent = src.textContent; };
        sync();
        // El total cambia cuando se aplican/quitan cupones (recalcSummary edita
        // el texto). Un MutationObserver mantiene la barra sincronizada sin
        // acoplarnos a la lógica interna de cupones.
        new MutationObserver(sync).observe(src, { childList: true, characterData: true, subtree: true });
    })();

    // ── Autocompletado DNI/RUC → nombre + ubigeo ───────────────────────────
    (function () {
        const LOOKUP_URL = @json(route('marketplace.lookup.document'));
        const docType = document.querySelector('[name="customer_doc_type"]');
        const docNum  = document.querySelector('[name="customer_doc_number"]');
        const nameEl  = document.querySelector('[name="customer_name"]');
        const statusEl = document.querySelector('[data-doc-status]');
        const addrEl  = document.querySelector('[name="delivery_address"]');
        if (!docNum || !nameEl) return;

        // Marca si el nombre fue autocompletado para poder sobreescribirlo en
        // una nueva consulta, pero NO pisar lo que el usuario tipeó a mano.
        let autofilled = false;
        nameEl.addEventListener('input', () => { autofilled = false; });
        // Igual para la dirección: la rellenamos con la fiscal del RUC, pero si
        // el comprador la edita dejamos de pisarla (la entrega puede diferir).
        let addrAutofilled = false;
        if (addrEl) addrEl.addEventListener('input', () => { addrAutofilled = false; });

        function setStatus(text, cls) {
            statusEl.textContent = text || '';
            statusEl.className = 'mp-co-doc-status' + (cls ? ' ' + cls : '');
        }

        let lastQuery = '';
        let timer = null;

        async function lookup() {
            const raw = (docNum.value || '').replace(/\D+/g, '');
            let type = (docType && docType.value || '').toUpperCase();
            // Autodetecta tipo por longitud si no se eligió uno.
            if (!type) {
                if (raw.length === 8) type = 'DNI';
                else if (raw.length === 11) type = 'RUC';
            }
            const valid = (type === 'DNI' && raw.length === 8) || (type === 'RUC' && raw.length === 11);
            if (!valid) { setStatus(''); return; }

            const key = type + ':' + raw;
            if (key === lastQuery) return;
            lastQuery = key;

            // Auto-selecciona el tipo en el dropdown por comodidad.
            if (docType && !docType.value && (type === 'DNI' || type === 'RUC')) docType.value = type;

            setStatus('Buscando ' + type + '…', 'is-loading');
            try {
                const url = LOOKUP_URL + '?type=' + type + '&number=' + raw;
                const resp = await fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
                const data = await resp.json();
                if (data && data.ok && data.name) {
                    if (!nameEl.value.trim() || autofilled) {
                        nameEl.value = data.name;
                        autofilled = true;
                    }
                    if (type === 'RUC') {
                        // Dirección fiscal de SUNAT (editable: la entrega puede diferir).
                        if (addrEl && data.address && (!addrEl.value.trim() || addrAutofilled)) {
                            addrEl.value = data.address;
                            addrAutofilled = true;
                            addrEl.classList.remove('mp-co-invalid');
                        }
                        // Selecciona el ubigeo del RUC en los selects (best-effort:
                        // si el nombre SUNAT no matchea el INEI, se elige a mano).
                        if (window.__mpUbigeoSet) {
                            window.__mpUbigeoSet(data.department, data.province, data.district);
                        }
                    }
                    setStatus('✓ ' + data.name, 'is-ok');
                } else {
                    setStatus('No encontramos ese ' + type + '. Puedes escribir el nombre a mano.', 'is-warn');
                }
            } catch (e) {
                setStatus('', '');
            }
        }

        function schedule() {
            clearTimeout(timer);
            timer = setTimeout(lookup, 400);
        }
        docNum.addEventListener('input', schedule);
        docNum.addEventListener('blur', lookup);
        if (docType) docType.addEventListener('change', () => { lastQuery = ''; lookup(); });
    })();

    // ── Ubigeo dependiente: Departamento → Provincia → Distrito ─────────────
    (function () {
        const depSel  = document.querySelector('[data-ubigeo="dep"]');
        const provSel = document.querySelector('[data-ubigeo="prov"]');
        const distSel = document.querySelector('[data-ubigeo="dist"]');
        if (!depSel || !provSel || !distSel) return;

        const URL = @json(asset('static/ubigeo-pe.json'));
        let data = null;
        const norm = (s) => (s || '').toString().trim().toUpperCase();

        function opt(v) { const o = document.createElement('option'); o.value = v; o.textContent = v; return o; }
        function reset(sel) { sel.innerHTML = '<option value="">— Selecciona —</option>'; }

        function onDep() {
            reset(provSel); reset(distSel);
            distSel.disabled = true;
            const dep = data && data.find(d => d.n === depSel.value);
            provSel.disabled = !dep;
            if (dep) {
                dep.p.forEach(p => provSel.appendChild(opt(p.n)));
                if (provSel.dataset.old) { provSel.value = provSel.dataset.old; if (provSel.value) onProv(); }
            }
        }
        function onProv() {
            reset(distSel);
            const dep = data && data.find(d => d.n === depSel.value);
            const prov = dep && dep.p.find(p => p.n === provSel.value);
            distSel.disabled = !prov;
            if (prov) {
                prov.d.forEach(dd => distSel.appendChild(opt(dd)));
                if (distSel.dataset.old) distSel.value = distSel.dataset.old;
            }
        }

        // Zona de envio: Lima Metropolitana (provincia Lima) y Callao son
        // «Lima»; el resto, «provincias». Mismo criterio que StoreShipping.
        function zoneNow() {
            const d = norm(depSel.value), p = norm(provSel.value);
            if (!d || !p) return null;
            return (p === 'LIMA' || d === 'CALLAO' || p === 'CALLAO') ? 'lima' : 'province';
        }
        function onZone() {
            window.__mpShipZone = zoneNow();
            if (window.mpRecalcSummary) window.mpRecalcSummary();
        }

        depSel.addEventListener('change', onDep);
        provSel.addEventListener('change', onProv);
        depSel.addEventListener('change', onZone);
        provSel.addEventListener('change', onZone);

        // Selección por nombre (la usa el autocompletado de RUC).
        window.__mpUbigeoSet = function (dep, prov, dist) {
            if (!data || !dep) return;
            const depObj = data.find(d => norm(d.n) === norm(dep));
            if (!depObj) return;
            depSel.value = depObj.n; onDep();
            if (prov) {
                const pObj = depObj.p.find(p => norm(p.n) === norm(prov));
                if (pObj) {
                    provSel.value = pObj.n; onProv();
                    if (dist) {
                        const dObj = pObj.d.find(x => norm(x) === norm(dist));
                        if (dObj) distSel.value = dObj;
                    }
                }
            }
            onZone();
            syncPlace();
        };

        // ── Buscador de distrito: un solo campo en vez de tres desplegables ──
        const placeIn   = document.querySelector('[data-place-input]');
        const placeList = document.querySelector('[data-place-list]');
        const fold = (t) => (t || '').toString().normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
        const title = (t) => (t || '').toString().toLowerCase().replace(/(^|[\s(-])\S/g, c => c.toUpperCase());
        let index = [], hits = [], active = -1;
        // Algunos distritos vienen en MAYUSCULAS en el dataset: solo se muestran
        // en formato normal; el valor que se guarda no cambia.
        const pretty = (t) => (t && t === t.toUpperCase()) ? title(t).replace(/ (De|Del|La|Las|Los|Y) /g, m => m.toLowerCase()) : t;

        function syncPlace() {
            if (!placeIn || !distSel.value) return;
            placeIn.value = pretty(distSel.value) + ', ' + provSel.value
                + (norm(provSel.value) !== norm(depSel.value) ? ' (' + title(depSel.value) + ')' : '');
        }
        function closeList() {
            if (!placeList) return;
            placeList.hidden = true; placeIn.setAttribute('aria-expanded', 'false'); active = -1;
        }
        function render() {
            placeList.innerHTML = '';
            if (!hits.length) {
                placeList.innerHTML = '<li class="is-empty">No encontramos ese distrito. Revisa cómo se escribe.</li>';
            }
            hits.forEach((h, i) => {
                const li = document.createElement('li');
                li.setAttribute('role', 'option');
                li.setAttribute('aria-selected', i === active ? 'true' : 'false');
                li.innerHTML = '<strong></strong><small></small>';
                li.firstChild.textContent = pretty(h.dist);
                li.lastChild.textContent = h.prov + ', ' + title(h.dep);
                li.addEventListener('mousedown', (e) => { e.preventDefault(); pick(h); });
                placeList.appendChild(li);
            });
            placeList.hidden = false;
            placeIn.setAttribute('aria-expanded', 'true');
        }
        // Orden: nombre exacto, luego empieza por, luego provincia/departamento;
        // dentro de cada grupo, Lima y Callao primero (de donde vienen casi
        // todos los pedidos: «Miraflores» es el de Lima, no el de Arequipa).
        function search() {
            const q = fold(placeIn.value);
            if (q.length < 2) { closeList(); return; }
            if (!index.length) {
                placeList.innerHTML = '<li class="is-empty">Cargando distritos…</li>';
                placeList.hidden = false;
                return;
            }
            const found = [];
            for (const e of index) {
                const rank = e.d === q ? 0 : (e.d.startsWith(q) ? 1 : (e.d.includes(' ' + q) ? 2 : (e.all.includes(q) ? 3 : -1)));
                if (rank >= 0) found.push([rank * 2 + (e.lima ? 0 : 1), e]);
            }
            found.sort((a, b) => a[0] - b[0]);
            hits = found.slice(0, 8).map(x => x[1]);
            active = hits.length ? 0 : -1;
            render();
        }
        function pick(h) {
            window.__mpUbigeoSet(h.dep, h.prov, h.dist);
            closeList();
            if (window.__mpClearErr) window.__mpClearErr(placeIn);
        }
        if (placeIn && placeList) {
            placeIn.addEventListener('input', () => {
                // Escribir de nuevo anula la eleccion anterior.
                if (distSel.value) { depSel.value = ''; onDep(); onZone(); }
                search();
            });
            placeIn.addEventListener('keydown', (e) => {
                if (placeList.hidden || !hits.length) return;
                if (e.key === 'ArrowDown') { e.preventDefault(); active = (active + 1) % hits.length; render(); }
                else if (e.key === 'ArrowUp') { e.preventDefault(); active = (active - 1 + hits.length) % hits.length; render(); }
                else if (e.key === 'Enter') { e.preventDefault(); if (active >= 0) pick(hits[active]); }
                else if (e.key === 'Escape') { closeList(); }
            });
            placeIn.addEventListener('blur', () => setTimeout(closeList, 120));
        }

        fetch(URL, { credentials: 'same-origin' })
            .then(r => r.json())
            .then(d => {
                data = d;
                data.forEach(dep => dep.p.forEach(pr => pr.d.forEach(dist => {
                    const lima = norm(pr.n) === 'LIMA' || norm(dep.n) === 'CALLAO';
                    index.push({ dep: dep.n, prov: pr.n, dist: dist, lima: lima, d: fold(dist), all: fold(dist + ' ' + pr.n + ' ' + dep.n) });
                })));
                // Si el comprador ya estaba escribiendo mientras cargaba la lista.
                if (placeIn && document.activeElement === placeIn) search();
                data.forEach(dep => depSel.appendChild(opt(dep.n)));
                if (depSel.dataset.old) { depSel.value = depSel.dataset.old; if (depSel.value) onDep(); }
                onZone();
                syncPlace();
            })
            .catch(() => { /* sin ubigeo: el envío igual funciona (campos vacíos) */ });
    })();

    // ── Validación inline antes de enviar ──────────────────────────────────
    (function () {
        const form = document.getElementById('mpCheckoutForm');
        if (!form) return;
        const $ = (sel) => form.querySelector(sel);

        // Inserta el mensaje JUSTO después del input (no al final del card) y lo
        // recuerda por input para limpiarlo después.
        const boxes = new Map();
        function errBox(input) {
            if (boxes.has(input)) return boxes.get(input);
            const box = document.createElement('div');
            box.className = 'mp-co-field-err';
            input.insertAdjacentElement('afterend', box);
            boxes.set(input, box);
            return box;
        }
        function setErr(input, msg) {
            if (!input) return;
            input.classList.add('mp-co-invalid');
            errBox(input).textContent = msg;
        }
        function clearErr(input) {
            if (!input) return;
            input.classList.remove('mp-co-invalid');
            if (boxes.has(input)) boxes.get(input).textContent = '';
        }
        window.__mpClearErr = clearErr;

        function validate() {
            const errors = [];
            const name  = $('[name="customer_name"]');
            const dtype = $('[name="customer_doc_type"]');
            const dnum  = $('[name="customer_doc_number"]');
            const phone = $('[name="customer_phone"]');
            const email = $('[name="customer_email"]');
            const addr  = $('[name="delivery_address"]');

            [name, dnum, phone, email, addr].forEach(clearErr);

            if (!name.value.trim() || name.value.trim().length < 3) {
                setErr(name, 'Ingresa el nombre completo o razón social.');
                errors.push(name);
            }

            // Documento: opcional, pero si se llena debe cuadrar con el tipo.
            const dv = (dnum.value || '').replace(/\D+/g, '');
            const dt = (dtype && dtype.value || '').toUpperCase();
            if (dnum.value.trim()) {
                if (dt === 'DNI' && dv.length !== 8) { setErr(dnum, 'El DNI debe tener 8 dígitos.'); errors.push(dnum); }
                else if (dt === 'RUC' && dv.length !== 11) { setErr(dnum, 'El RUC debe tener 11 dígitos.'); errors.push(dnum); }
            }

            // Teléfono: requerido, celular peruano 9 dígitos (acepta prefijo 51).
            let pv = (phone.value || '').replace(/\D+/g, '');
            if (pv.length === 11 && pv.startsWith('51')) pv = pv.slice(2);
            if (!pv) { setErr(phone, 'Ingresa tu teléfono / WhatsApp.'); errors.push(phone); }
            else if (!/^9\d{8}$/.test(pv)) { setErr(phone, 'Debe ser un celular válido de 9 dígitos (empieza en 9).'); errors.push(phone); }

            // Email: opcional, pero válido si se llena.
            if (email.value.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim())) {
                setErr(email, 'Revisa el formato del correo.');
                errors.push(email);
            }

            // Distrito: hace falta para calcular el envio y para que la tienda
            // sepa a donde mandar. Se elige de la lista del buscador.
            const place = $('[data-place-input]');
            const dist  = $('[name="delivery_district"]');
            if (place) {
                clearErr(place);
                if (!dist || !dist.value) { setErr(place, 'Escribe tu distrito y elígelo de la lista.'); errors.push(place); }
            }

            if (!addr.value.trim() || addr.value.trim().length < 5) {
                setErr(addr, 'Ingresa la dirección de entrega.');
                errors.push(addr);
            }

            return errors;
        }

        // Limpia el error del campo apenas el usuario corrige.
        ['customer_name','customer_doc_number','customer_phone','customer_email','delivery_address'].forEach(n => {
            const el = $('[name="' + n + '"]');
            if (el) el.addEventListener('input', () => clearErr(el));
        });

        let submitting = false;
        form.addEventListener('submit', function (e) {
            if (submitting) return;
            const errors = validate();
            if (errors.length) {
                e.preventDefault();
                errors[0].focus();
                errors[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
                return;
            }
            // Evita doble submit (doble tap en móvil sobre la barra fija).
            submitting = true;
            form.querySelectorAll('.mp-co-submit, .mp-co-sticky__btn').forEach(b => { b.disabled = true; });
        });
    })();
})();

/* InitiateCheckout: el comprador llego al formulario con el carrito lleno.
   Es el evento que Meta y TikTok usan para optimizar hacia gente que de
   verdad empieza a comprar, no solo hacia quien mira. */
if (window.mpTrack) window.mpTrack({!! json_encode($adsCheckoutPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!});
</script>
@endpush

@endsection
