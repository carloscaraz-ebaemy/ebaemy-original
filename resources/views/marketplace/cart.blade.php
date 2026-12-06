@extends('marketplace.layout')

@section('title', 'Tu carrito — Marketplace ebaemy')
@section('description', 'Revisa los productos de tu carrito agrupados por tienda. Cada tienda gestiona su propia entrega y comprobante.')
@section('robots', 'noindex, follow')
@section('canonical', route('marketplace.cart'))
@push('styles')
<link rel="stylesheet" href="{{ asset_v('css/mp-cart.css') }}">
@endpush



@section('content')

@if(session('mp_message'))
    <div role="status" style="margin:0 0 14px;padding:12px 14px;border:1px solid #fcd34d;background:#fffbeb;border-radius:12px;font-size:14px">{{ session('mp_message') }}</div>
@endif

<nav class="mp-breadcrumb" aria-label="breadcrumb">
    <a href="{{ route('marketplace.index') }}">Marketplace</a>
    <span class="sep">›</span>
    <span style="color:var(--mp-ink);font-weight:500">Mi carrito</span>
</nav>

<h1 style="margin:0 0 20px; font-size: clamp(22px, 3vw, 28px); color: var(--mp-ink, #111827);">
    🛒 Tu carrito ({{ $summary['count'] }} {{ $summary['count'] === 1 ? 'producto' : 'productos' }})
</h1>

@if($stores->isEmpty())
    <div class="mp-cart-empty">
        <div style="font-size: 56px; margin-bottom: 12px">🛒</div>
        <h3>Tu carrito está vacío</h3>
        <p style="color: #6b7280">Explora el marketplace y añade productos de cualquiera de nuestras tiendas verificadas.</p>
        <a href="{{ route('marketplace.index') }}" class="btn-cta">Explorar marketplace →</a>
    </div>
    @include('marketplace.partials.recently-viewed', ['recentlyViewed' => $recentlyViewed ?? collect()])
@else
    <div class="mp-cart-wrapper">
        <div>
            {{-- Se avisa aqui y no recien al pagar: con dos tiendas llegan dos
                 paquetes por separado. Mismo lenguaje que el checkout. --}}
            @if($stores->count() > 1)
                <p class="mp-cart-pk-intro">📦 Tus productos llegan en <strong>{{ $stores->count() }} paquetes</strong>: cada tienda envía el suyo y te escribe para coordinar.</p>
            @endif
            @foreach($stores as $store)
                <section class="mp-cart-store" data-hostname="{{ $store['hostname_id'] }}">
                    @if($stores->count() > 1)<div class="mp-cart-pk-tag">Paquete {{ $loop->iteration }}</div>@endif
                    <div class="mp-cart-store-header">
                        @if($store['tenant_logo_url'])
                            <img src="{{ \App\Services\Marketplace\ImageVariantUrl::smallLogo($store['tenant_logo_url']) }}" alt="{{ $store['tenant_name'] }}" class="mp-cart-store-logo">
                        @endif
                        <div class="mp-cart-store-name">
                            @if($store['tenant_subdomain'])
                                <a href="{{ route('marketplace.tenant', ['subdomain' => $store['tenant_subdomain']]) }}">
                                    {{ $store['tenant_name'] }}
                                </a>
                            @else
                                {{ $store['tenant_name'] }}
                            @endif
                            <div style="font-weight:400;font-size:12px;color:#6b7280;margin-top:2px">
                                <span data-store-count>{{ $store['item_count'] }}</span> <span data-store-count-word>{{ $store['item_count'] === 1 ? 'unidad' : 'unidades' }}</span>
                                · Envío: se calcula con tu destino
                            </div>
                        </div>
                        <div class="mp-cart-store-subtotal" data-store-subtotal>S/ {{ number_format($store['subtotal'], 2) }}</div>
                    </div>

                    @foreach($store['items'] as $line)
                        <div class="mp-cart-line"
                             data-listing="{{ $line['line_key'] ?? $line['listing_id'] }}"
                             data-unit-price="{{ $line['price'] }}">
                            <a href="{{ route('marketplace.item', $line['slug']) }}" class="mp-cart-line-img">
                                @if($line['image_url'])
                                    <img src="{{ $line['image_url'] }}" alt="{{ $line['title'] }}" loading="lazy">
                                @endif
                            </a>
                            <div class="mp-cart-line-body">
                                <a href="{{ route('marketplace.item', $line['slug']) }}" class="mp-cart-line-title">
                                    {{ $line['title'] }}
                                    @if(!empty($line['is_pack']))
                                        <span style="display:inline-block;margin-left:6px;background:#ede9fe;color:#5b21b6;border:1px solid #c4b5fd;font-size:10.5px;font-weight:700;padding:1px 7px;border-radius:999px;vertical-align:middle">
                                            📦 Pack{{ !empty($line['pack_count']) ? ' ×' . $line['pack_count'] : '' }}
                                        </span>
                                    @endif
                                </a>
                                @if(!empty($line['variant_name']))
                                    <div style="font-size:12.5px;color:#4b5563;margin-top:2px">{{ $line['variant_name'] }}</div>
                                @endif
                                {{-- Precio unitario, el anterior y lo que ahorra (2026-12-05). --}}
                                <div class="mp-cart-line-unit">
                                    <strong>S/ {{ number_format($line['price'], 2) }}</strong>
                                    @if(!empty($line['original_price']))
                                        <s>S/ {{ number_format($line['original_price'], 2) }}</s>
                                        <span class="mp-cart-line-save" data-save-unit="{{ $line['original_price'] - $line['price'] }}">Ahorras S/ {{ number_format(($line['original_price'] - $line['price']) * $line['quantity'], 2) }}</span>
                                    @endif
                                </div>
                                <div class="mp-cart-line-controls">
                                    <div class="mp-cart-qty">
                                        <button type="button" class="mp-cart-qty-dec" aria-label="Disminuir">−</button>
                                        <input type="number" value="{{ $line['quantity'] }}" min="1" max="99" class="mp-cart-qty-input" aria-label="Cantidad">
                                        <button type="button" class="mp-cart-qty-inc" aria-label="Aumentar">+</button>
                                    </div>
                                    <span class="mp-cart-line-price">S/ {{ number_format($line['price'] * $line['quantity'], 2) }}</span>
                                </div>
                                <div class="mp-cart-line-actions">
                                    <button type="button" class="mp-cart-line-save-later" data-listing-id="{{ $line['listing_id'] }}">Guardar para después</button>
                                    <button type="button" class="mp-cart-line-remove">Eliminar</button>
                                </div>
                            </div>
                        </div>
                    @endforeach

                    {{-- «Suma al mismo paquete»: productos de esta tienda, que
                         viajan en el mismo envío. --}}
                    @if(!empty($store['suggestions']))
                        <div class="mp-cart-more">
                            <p class="mp-cart-more__title">Suma al mismo paquete <span>· sin otro envío</span></p>
                            <div class="mp-cart-more__grid">
                                @foreach($store['suggestions'] as $sg)
                                    <div class="mp-cart-more__item">
                                        <a href="{{ $sg['url'] }}" class="mp-cart-more__img">
                                            @if($sg['image'])<img src="{{ $sg['image'] }}" alt="{{ $sg['title'] }}" loading="lazy" decoding="async">@endif
                                        </a>
                                        <a href="{{ $sg['url'] }}" class="mp-cart-more__name">{{ $sg['title'] }}</a>
                                        <div class="mp-cart-more__row">
                                            <span><strong>S/ {{ number_format($sg['price'], 2) }}</strong>@if($sg['old'])<s>S/ {{ number_format($sg['old'], 2) }}</s>@endif</span>
                                            <button type="button" class="mp-cart-more__add" data-add-slug="{{ $sg['slug'] }}" aria-label="Agregar {{ $sg['title'] }}">+</button>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </section>
            @endforeach
        </div>

        <aside class="mp-cart-summary">
            <h3>Resumen</h3>
            <div class="mp-cart-summary-row"><span>Productos</span><span data-summary-count>{{ $summary['count'] }}</span></div>
            <div class="mp-cart-summary-row"><span>Subtotal</span><span data-summary-subtotal>S/ {{ number_format($summary['subtotal'], 2) }}</span></div>
            @if(($summary['savings'] ?? 0) > 0)
                <div class="mp-cart-summary-row mp-cart-summary-row--save"><span>Ahorras</span><span data-summary-savings>S/ {{ number_format($summary['savings'], 2) }}</span></div>
            @endif
            {{-- El marketplace no cobra el envío: lo paga el comprador a cada tienda
                 al coordinar. Por eso no se suma al total, y se dice. --}}
            <div class="mp-cart-summary-row" style="color:#6b7280"><span>Envío</span><span>Se calcula en el siguiente paso</span></div>
            <div class="mp-cart-summary-total" style="display:flex;justify-content:space-between;align-items:center">
                <span class="label">Total</span>
                <span class="value" data-summary-total>S/ {{ number_format($summary['total'], 2) }}</span>
            </div>

            <a href="{{ route('marketplace.checkout') }}" class="mp-cart-checkout-btn">
                Continuar al pedido →
            </a>

            <div class="mp-cart-info-box">
                {{ $stores->count() > 1 ? 'Cada tienda te escribe' : 'La tienda te escribe' }} por WhatsApp para coordinar el pago y la entrega, y te da tu boleta o factura.
            </div>
        </aside>
    </div>

    {{-- Barra fija del celular: total, ahorro y «Continuar» siempre a la vista. --}}
    <div class="mp-cart-bar" role="region" aria-label="Total del carrito">
        <div class="mp-cart-bar__total">
            <small>TOTAL</small>
            <strong data-summary-total>S/ {{ number_format($summary['total'], 2) }}</strong>
            @if(($summary['savings'] ?? 0) > 0)
                <em>Ahorras <span data-summary-savings>S/ {{ number_format($summary['savings'], 2) }}</span></em>
            @endif
        </div>
        <a href="{{ route('marketplace.checkout') }}" class="mp-cart-bar__go">Continuar (<span data-summary-count>{{ $summary['count'] }}</span>) →</a>
    </div>
    <p class="mp-cart-legal"><a href="{{ route('marketplace.terms') }}">Términos</a> · <a href="{{ route('marketplace.privacy') }}">Privacidad</a> · <a href="{{ route('marketplace.shipping_returns') }}">Envíos y devoluciones</a></p>
@endif

<script>
(function() {
    function patchLine(listingId, quantity) {
        return window.mpCsrfHeaders({
            'Content-Type': 'application/json',
            'Accept': 'application/json',
        })
        .then(h => fetch(@json(url('/marketplace/cart')) + '/' + listingId, {
            method: 'PATCH',
            headers: h,
            credentials: 'same-origin',
            body: JSON.stringify({ quantity })
        }))
        .then(r => r.json());
    }

    function deleteLine(listingId) {
        return window.mpCsrfHeaders({ 'Accept': 'application/json' })
            .then(h => fetch(@json(url('/marketplace/cart')) + '/' + listingId, {
                method: 'DELETE',
                headers: h,
                credentials: 'same-origin',
            }))
            .then(r => r.json());
    }

    // Mismo formato que `number_format($x, 2)` de PHP: separador de miles y
    // dos decimales. Con `toFixed()` a secas, tocar una cantidad convertia
    // «S/ 1,234.50» en «S/ 1234.50» y todos los importes del carrito cambiaban
    // de aspecto a mitad de la compra.
    const nfMoney = new Intl.NumberFormat('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
    const fmtMoney = n => 'S/ ' + nfMoney.format(Number(n) || 0);

    /**
     * Pinta los totales que manda el SERVER. `update` y `destroy` ya devuelven
     * `summary` y antes se descartaba entero para recalcularlo a mano en el
     * navegador: dos fuentes de verdad para el mismo numero, y la de adorno
     * ganaba. Cualquier cosa que el server sume y el cliente no —un descuento,
     * un cupon— desaparecia de la pantalla al tocar una cantidad.
     */
    function applySummary(summary) {
        if (!summary) return;
        if (summary.count != null) {
            document.querySelectorAll('[data-summary-count]').forEach(el => el.textContent = summary.count);
        }
        if (summary.subtotal != null) {
            document.querySelectorAll('[data-summary-subtotal]').forEach(el => el.textContent = fmtMoney(summary.subtotal));
        }
        // `total` y no `subtotal`: hoy valen lo mismo, pero el dia que dejen de
        // hacerlo el total tiene que seguir al server, no al subtotal.
        const total = summary.total != null ? summary.total : summary.subtotal;
        if (total != null) {
            document.querySelectorAll('[data-summary-total]').forEach(el => el.textContent = fmtMoney(total));
        }
        // El badge del navbar y la barra de accion movil. Las tres vistas que
        // AGREGAN al carrito ya lo llamaban; esta, que es la que mas lo cambia,
        // no lo hacia: subias de 1 a 5 unidades y el navbar seguia diciendo 1
        // hasta recargar.
        if (window.mpCartBadgeUpdate) window.mpCartBadgeUpdate(summary);
    }

    // Recalcula los totales en el DOM sin recargar. Es solo la pintura
    // OPTIMISTA —lo que se ve mientras el server responde—; en cuanto llega la
    // respuesta, applySummary() pisa los totales con los suyos.
    function recalcTotals() {
        let grandSubtotal = 0;
        let grandCount = 0;
        let grandSave = 0;

        document.querySelectorAll('.mp-cart-store').forEach(store => {
            let storeSubtotal = 0;
            let storeCount = 0;
            store.querySelectorAll('.mp-cart-line').forEach(line => {
                const qty = parseInt(line.querySelector('.mp-cart-qty-input')?.value, 10) || 0;
                const unit = parseFloat(line.dataset.unitPrice) || 0;
                const lineTotal = qty * unit;
                storeSubtotal += lineTotal;
                storeCount += qty;
                const priceEl = line.querySelector('.mp-cart-line-price');
                if (priceEl) priceEl.textContent = fmtMoney(lineTotal);
                const saveEl = line.querySelector('[data-save-unit]');
                if (saveEl) { const su = parseFloat(saveEl.dataset.saveUnit) || 0; grandSave += su * qty; saveEl.textContent = 'Ahorras ' + fmtMoney(su * qty); }
            });
            grandSubtotal += storeSubtotal;
            grandCount += storeCount;
            const sub = store.querySelector('[data-store-subtotal]');
            if (sub) sub.textContent = fmtMoney(storeSubtotal);
            const c1 = store.querySelector('[data-store-count]');
            const c2 = store.querySelector('[data-store-count-word]');
            if (c1) c1.textContent = storeCount;
            if (c2) c2.textContent = storeCount === 1 ? 'unidad' : 'unidades';
        });

        document.querySelectorAll('[data-summary-count]').forEach(el => el.textContent = grandCount);
        document.querySelectorAll('[data-summary-subtotal]').forEach(el => el.textContent = fmtMoney(grandSubtotal));
        document.querySelectorAll('[data-summary-total]').forEach(el => el.textContent = fmtMoney(grandSubtotal));
        document.querySelectorAll('[data-summary-savings]').forEach(el => el.textContent = fmtMoney(grandSave));

        // Si el cart quedo vacio, recargamos para que el server muestre el
        // empty state ("Tu carrito esta vacio") — seria raro mantener el
        // sidebar visible con 0 items.
        if (grandCount === 0) window.location.reload();
    }

    document.querySelectorAll('.mp-cart-line').forEach(function (line) {
        const listingId = line.dataset.listing;
        const input = line.querySelector('.mp-cart-qty-input');
        const dec = line.querySelector('.mp-cart-qty-dec');
        const inc = line.querySelector('.mp-cart-qty-inc');
        const rm  = line.querySelector('.mp-cart-line-remove');

        // La ultima cantidad CONFIRMADA por el server. Vive FUERA del input a
        // proposito: leer el valor anterior del propio input era el bug. El
        // evento `change` se dispara DESPUES de que el navegador escribio el
        // valor nuevo, asi que el valor anterior salia igual al nuevo, el guard
        // `safe === previous` cortaba antes del PATCH y el server no se
        // enteraba nunca. Con los botones +/- no se notaba —ahi el valor se lee
        // antes de mutarse— pero quien TECLEABA la cantidad veia «50» en la
        // pantalla y compraba 1.
        let committed = parseInt(input?.value, 10) || 1;

        // Un solo PATCH en vuelo por linea, y gana el ultimo valor pedido.
        // Antes cada click lanzaba su propio fetch sin cancelar el anterior:
        // tres clicks rapidos eran tres PATCH (4, 3, 2) y HTTP no garantiza el
        // orden de llegada, asi que el server podia quedarse en 4 con la
        // pantalla mostrando 2.
        let pending  = null;
        let inFlight = false;

        // El rollback vuelve a lo ULTIMO CONFIRMADO, no a un valor intermedio:
        // con varios clicks encadenados, cada fetch recordaba su propio valor
        // anterior y un fallo a mitad restauraba una cantidad ya obsoleta.
        function rollback() {
            input.value = committed;
            pending = null;
            recalcTotals();
        }

        function flush() {
            if (inFlight || pending === null) return;
            const target = pending;
            pending = null;
            if (target === committed) return;

            inFlight = true;
            patchLine(listingId, target).then(function (resp) {
                inFlight = false;
                if (resp && resp.success) {
                    committed = target;
                    applySummary(resp.summary);
                    flush();                 // por si el usuario siguio pulsando
                } else {
                    rollback();
                    alert((resp && resp.message) || 'No se pudo actualizar la cantidad.');
                }
            }).catch(function () {
                inFlight = false;
                rollback();
            });
        }

        function commit(newQty) {
            const safe = Math.max(1, Math.min(99, newQty));
            // Pintura optimista: se ve ya, se confirma despues.
            input.value = safe;
            recalcTotals();
            pending = safe;
            flush();
        }

        dec?.addEventListener('click', () => commit(parseInt(input.value, 10) - 1));
        inc?.addEventListener('click', () => commit(parseInt(input.value, 10) + 1));
        input?.addEventListener('change', () => commit(parseInt(input.value, 10) || 1));
        // «Guardar para después»: pasa a favoritos y sale del carrito.
        const later = line.querySelector('.mp-cart-line-save-later');
        later?.addEventListener('click', function () {
            later.disabled = true;
            const favUrl = window.MP && window.MP.routes && window.MP.routes['marketplace.favorites.toggle'];
            const toggleFav = () => window.mpCsrfHeaders({ 'Content-Type': 'application/json', 'Accept': 'application/json' })
                .then(h => fetch(favUrl, { method: 'POST', headers: h, credentials: 'same-origin', body: JSON.stringify({ listing_id: parseInt(later.dataset.listingId, 10) }) }))
                .then(r => r.json());
            (favUrl ? toggleFav().then(r => (r && r.success && !r.is_favorited) ? toggleFav() : r) : Promise.resolve())
                .then(() => deleteLine(listingId))
                .then(function (resp) {
                    if (resp && resp.success) {
                        line.remove();
                        document.querySelectorAll('.mp-cart-store').forEach(store => { if (!store.querySelector('.mp-cart-line')) store.remove(); });
                        recalcTotals();
                        applySummary(resp.summary);
                        if (window.mpAnnounce) window.mpAnnounce('Guardado en tus favoritos', { toast: true });
                    } else { later.disabled = false; }
                })
                .catch(() => { later.disabled = false; });
        });
        rm?.addEventListener('click', function () {
            if (!confirm('¿Quitar este producto del carrito?')) return;
            // Quitamos el line visual antes del DELETE para feedback inmediato
            const lineEl = line;
            lineEl.style.opacity = '0.4';
            deleteLine(listingId).then(function (resp) {
                if (resp && resp.success) {
                    lineEl.remove();
                    // Si la tienda se quedo sin lines, tambien la quitamos
                    document.querySelectorAll('.mp-cart-store').forEach(store => {
                        if (!store.querySelector('.mp-cart-line')) store.remove();
                    });
                    recalcTotals();
                    applySummary(resp.summary);
                } else {
                    lineEl.style.opacity = '1';
                    alert('No se pudo eliminar el producto.');
                }
            }).catch(() => { lineEl.style.opacity = '1'; });
        });
    });

    // «Suma al mismo paquete»: agrega y recarga para ver el paquete al día.
    document.querySelectorAll('[data-add-slug]').forEach(function (b) {
        b.addEventListener('click', function () {
            b.disabled = true; b.textContent = '…';
            window.mpCsrfHeaders({ 'Content-Type': 'application/json', 'Accept': 'application/json' })
                .then(h => fetch(@json(route('marketplace.cart.add')), { method: 'POST', headers: h, credentials: 'same-origin', body: JSON.stringify({ slug: b.dataset.addSlug, quantity: 1 }) }))
                .then(r => r.json())
                .then(function (resp) { if (resp && resp.success) window.location.reload(); else { b.disabled = false; b.textContent = '+'; alert((resp && resp.message) || 'No se pudo agregar.'); } })
                .catch(() => { b.disabled = false; b.textContent = '+'; });
        });
    });
})();
</script>
@endsection
