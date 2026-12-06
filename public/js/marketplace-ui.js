/* Generado desde las vistas del marketplace (2026-12-03): scripts que iban inline.
   Se carga con defer; cada bloque va en su try para que un fallo no pare a los demás.
   Rutas en window.MP (layout). */
/* ── layout (línea 259) ── */
try {
(function () {
        var pedido = null;   // promesa en vuelo, para no pedirlo dos veces
        var token  = null;   // token ya resuelto por el endpoint

        function deCookie() {
            var m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);
            return m ? decodeURIComponent(m[1]) : null;
        }

        /**
         * Cabeceras para un fetch que necesita CSRF.
         * @param  {Object} base  cabeceras propias de la llamada
         * @return {Promise<Object>}
         */
        window.mpCsrfHeaders = function (base) {
            var h = Object.assign({}, base || {});

            var c = deCookie();
            if (c) { h['X-XSRF-TOKEN'] = c; return Promise.resolve(h); }
            if (token) { h['X-CSRF-TOKEN'] = token; return Promise.resolve(h); }

            if (!pedido) {
                pedido = fetch(window.MP.routes["marketplace.csrf"], {
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json' },
                }).then(function (r) { return r.json(); })
                  .then(function (d) { token = (d && d.token) || null; })
                  .catch(function () { /* se reintenta en la llamada siguiente */ })
                  .then(function () { pedido = null; });
            }

            return pedido.then(function () {
                var c2 = deCookie();
                if (c2) h['X-XSRF-TOKEN'] = c2;
                else if (token) h['X-CSRF-TOKEN'] = token;
                return h;
            });
        };

        /**
         * El token EN CLARO, para el campo `_token` de un formulario normal:
         * un POST de formulario no puede mandar cabeceras, asi que la cookie
         * cifrada no sirve ahi.
         * @return {Promise<string>}
         */
        window.mpCsrfToken = function () {
            if (token) return Promise.resolve(token);
            if (!pedido) window.mpCsrfHeaders();   // dispara la peticion

            return (pedido || Promise.resolve()).then(function () { return token || ''; });
        };

        // Se pide por adelantado si no hay cookie, para que el token ya este
        // listo cuando el visitante pulse algo y no espere a la ida y vuelta.
        if (!deCookie()) window.mpCsrfHeaders();

        // Formularios de paginas cacheables: su campo `_token` sale vacio del
        // servidor (ver partials/csrf-field) y se rellena aqui. Se pide al
        // cargar, y si aun no ha llegado cuando alguien envia, se retiene el
        // envio y se reanuda — mejor esperar medio segundo que comerse un 419.
        var campos = document.querySelectorAll('input[name="_token"][data-mp-token]');
        if (campos.length) {
            window.mpCsrfToken().then(function (t) {
                campos.forEach(function (c) { if (!c.value) c.value = t; });
            });

            document.addEventListener('submit', function (e) {
                var form = e.target;
                if (!form || !form.querySelector) return;
                var campo = form.querySelector('input[name="_token"][data-mp-token]');
                if (!campo || campo.value) return;   // ya tiene token: adelante

                e.preventDefault();
                window.mpCsrfToken().then(function (t) {
                    campo.value = t;
                    form.submit();
                });
            }, true);
        }
    })();
} catch (e) { console.error('[mp-ui] layout@259', e); }

/* ── layout (línea 358) ── */
try {
(function () {
    var timer = null;
    window.mpAnnounce = function (texto, opts) {
        var live = document.getElementById('mpLiveRegion');
        if (live) {
            // Vaciar y volver a escribir: un mismo texto dos veces seguidas
            // (añadir dos productos) se anuncia las dos veces.
            live.textContent = '';
            setTimeout(function () { live.textContent = texto; }, 60);
        }
        if (opts && opts.toast) {
            var t = document.getElementById('mpActionToast');
            if (!t) return;
            t.textContent = texto;
            t.classList.add('is-visible');
            clearTimeout(timer);
            timer = setTimeout(function () { t.classList.remove('is-visible'); }, 2600);
        }
    };
})();
} catch (e) { console.error('[mp-ui] layout@358', e); }

/* ── layout (línea 475) ── */
try {
(function () {
                var btn = document.getElementById('mpMegaToggle');
                var tpl = document.getElementById('mpMegaTpl');
                if (!btn || !tpl) return;

                var drawer, panes, backBtn, titleEl, rootBtns, childPanes;

                // El drawer vive en un <template> hasta que hace falta. Se
                // instancia directamente en el <body>: dentro del <header>
                // sticky, position:fixed podria calcularse contra el header si
                // algun ancestor (sticky, transform, filter, contain) crea un
                // containing block.
                // Fuera de la página de una tienda, el contenido se pide a
                // marketplace.category_menu (cache pública 10 min). Se
                // adelanta SOLO la descarga (texto, sin analizarlo) 3 s después
                // de `load`, para que el primer toque no espere a la red; se
                // analiza y construye al abrir.
                var src = tpl.getAttribute('data-src');
                var htmlP = null;
                function fetchHtml() {
                    if (!htmlP) {
                        htmlP = fetch(src, { credentials: 'same-origin' })
                            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
                            .catch(function (e) { htmlP = null; throw e; });   // se reintenta al siguiente toque
                    }
                    return htmlP;
                }
                if (src) {
                    var prefetch = function () { setTimeout(function () { fetchHtml().catch(function () {}); }, 3000); };
                    if (document.readyState === 'complete') prefetch();
                    else window.addEventListener('load', prefetch, { once: true });
                }
                function ensure() {
                    if (drawer) return Promise.resolve();
                    if (!src || tpl.content.firstElementChild) { build(); return Promise.resolve(); }
                    return fetchHtml().then(function (html) {
                        if (!drawer) { tpl.innerHTML = html; build(); }
                    }).catch(function () {});
                }
                function build() {
                    if (drawer) return;
                    document.body.appendChild(tpl.content.cloneNode(true));
                    drawer     = document.getElementById('mpMegaPanel');
                    panes      = document.getElementById('mpCatPanes');
                    backBtn    = document.getElementById('mpCatBack');
                    titleEl    = document.getElementById('mpCatTitle');
                    rootBtns   = drawer.querySelectorAll('.mp-cat-drawer__root');
                    childPanes = drawer.querySelectorAll('.mp-cat-drawer__child-pane');
                    bind();
                }

                function isMobile() { return window.matchMedia('(max-width: 700px)').matches; }

                function open() {
                    // Quitar 'hidden' nativo PRIMERO (presente al cargar para
                    // evitar FOUC con la lista de categorias visible un
                    // instante antes del CSS). El doble RAF asegura que el
                    // navegador procesa el cambio de display antes del
                    // transition del slide-in.
                    drawer.hidden = false;
                    // El modal de Ofertas del día podía quedar abierto encima
                    // (se abre solo al cargar) y su fondo tapaba las categorías.
                    if (window.mpOffersClose) window.mpOffersClose();
                    requestAnimationFrame(function () {
                        requestAnimationFrame(function () {
                            drawer.classList.add('is-open');
                            drawer.setAttribute('aria-hidden', 'false');
                            btn.setAttribute('aria-expanded', 'true');
                            document.body.style.overflow = 'hidden';
                            if (isMobile()) {
                                panes.classList.remove('is-children-view');
                                backBtn.style.display = 'none';
                                titleEl.textContent = 'Categorías';
                            }
                        });
                    });
                }
                function close() {
                    drawer.classList.remove('is-open');
                    drawer.setAttribute('aria-hidden', 'true');
                    btn.setAttribute('aria-expanded', 'false');
                    document.body.style.overflow = '';
                    // Re-aplicar hidden DESPUES de la animacion de salida
                    // (280ms del slide-out) para evitar que el contenido
                    // reaparezca visualmente al cerrar.
                    setTimeout(function () {
                        if (!drawer.classList.contains('is-open')) {
                            drawer.hidden = true;
                        }
                    }, 320);
                }
                function selectRoot(id, name) {
                    rootBtns.forEach(function (b) {
                        b.classList.toggle('is-active', String(b.dataset.catId) === String(id));
                    });
                    childPanes.forEach(function (p) {
                        p.classList.toggle('is-active', String(p.dataset.catId) === String(id));
                    });
                    if (isMobile()) {
                        panes.classList.add('is-children-view');
                        backBtn.style.display = 'inline-flex';
                        titleEl.textContent = name;
                    }
                }

                btn.addEventListener('click', function (e) {
                    e.preventDefault();
                    ensure().then(function () {
                        if (!drawer) return;
                        drawer.classList.contains('is-open') ? close() : open();
                    });
                });
                // Se prepara en cuanto el dedo o el raton se acercan al boton,
                // asi el primer toque no espera a construirlo.
                ['pointerenter', 'touchstart', 'focus'].forEach(function (ev) {
                    btn.addEventListener(ev, ensure, { once: true, passive: true });
                });

                function bind() {
                rootBtns.forEach(function (b) {
                    b.addEventListener('click', function (e) {
                        e.preventDefault();
                        var id   = b.dataset.catId;
                        var name = b.dataset.catName;
                        // Mobile: solo cambiar vista. Desktop: el click revela children
                        // pero si volvemos a clickear el mismo root activo, navegamos a
                        // la categoria.
                        if (!isMobile() && b.classList.contains('is-active')) {
                            window.location.href = b.dataset.catHref;
                            return;
                        }
                        selectRoot(id, name);
                    });
                });

                backBtn.addEventListener('click', function () {
                    panes.classList.remove('is-children-view');
                    backBtn.style.display = 'none';
                    titleEl.textContent = 'Categorías';
                });

                // Backdrop + boton X cierran
                drawer.addEventListener('click', function (e) {
                    if (e.target.closest('[data-mega-close]')) close();
                });
                document.addEventListener('keydown', function (e) {
                    if (e.key === 'Escape' && drawer.classList.contains('is-open')) close();
                });
                }
            })();
} catch (e) { console.error('[mp-ui] layout@475', e); }

/* ── layout (línea 936) ── */
try {
(function(){
    const form = document.getElementById('mpNewsletterForm');
    const msg  = document.getElementById('mpNewsletterMsg');
    if (!form || !msg) return;
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const input = form.querySelector('input[name=email]');
        const btn   = form.querySelector('button');
        const email = (input.value || '').trim();
        if (!email) {
            msg.textContent = 'Ingresa un email válido.';
            msg.className = 'mp-footer-newsletter__msg is-error';
            return;
        }
        btn.disabled = true;
        const originalBtn = btn.textContent;
        btn.textContent = '…';
        msg.textContent = '';
        try {
            const res = await fetch(window.MP.routes["marketplace.newsletter"], {
                method: 'POST',
                headers: await window.mpCsrfHeaders({
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                }),
                credentials: 'same-origin',
                body: JSON.stringify({ email }),
            });
            const data = await res.json();
            msg.textContent = data.message || (res.ok ? '✓ Listo' : '✕ Error');
            msg.className = 'mp-footer-newsletter__msg ' + (res.ok && data.success ? 'is-ok' : 'is-error');
            if (res.ok && data.success) {
                input.value = '';
                btn.textContent = '✓';
            } else {
                btn.disabled = false;
                btn.textContent = originalBtn;
            }
        } catch (err) {
            msg.textContent = 'No se pudo conectar. Intenta de nuevo.';
            msg.className = 'mp-footer-newsletter__msg is-error';
            btn.disabled = false;
            btn.textContent = originalBtn;
        }
    });
})();
} catch (e) { console.error('[mp-ui] layout@936', e); }

/* ── layout (línea 985) ── */
try {
/**
 * Formato de importes del marketplace. Mismo resultado que `number_format($x, 2)`
 * de PHP: separador de miles y dos decimales.
 *
 * Con `toFixed(2)` a secas —que es lo que habia repetido en ocho sitios— el
 * server pintaba «S/ 1,234.50» y el navegador «S/ 1234.50», asi que cualquier
 * repintado en vivo (mini-cart, badge, buscador) cambiaba el aspecto de los
 * importes a mitad de la compra. Se define aqui, una vez, y lo usan todos.
 */
window.mpMoney = (function () {
    const nf = new Intl.NumberFormat('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
    return n => 'S/ ' + nf.format(Number(n) || 0);
})();
} catch (e) { console.error('[mp-ui] layout@985', e); }

/* ── layout (línea 1004) ── */
try {
(function(){
    const badge = document.getElementById('mpCartBadge');
    if (!badge) return;
    function paint(summary) {
        const count = (summary && summary.count) || 0;
        if (count > 0) {
            badge.textContent = count > 99 ? '99+' : String(count);
            badge.style.display = 'inline-block';
        } else {
            badge.style.display = 'none';
        }

        // Barra inferior móvil "Ver carrito" (solo existe en el home/listado):
        // se muestra SOLO cuando hay productos, con cantidad + total. Antes
        // estaba siempre visible y se veía poco profesional.
        const bar = document.querySelector('.mp-mobile-actionbar');
        if (bar) {
            if (count > 0) {
                bar.classList.add('is-visible');
                bar.setAttribute('aria-hidden', 'false');
                document.body.classList.add('mp-cartbar-on');
                const c = document.getElementById('mpMabCount');
                if (c) c.textContent = '(' + count + ')';
                const t = document.getElementById('mpMabTotal');
                if (t && summary && summary.subtotal != null) t.textContent = window.mpMoney(summary.subtotal);
            } else {
                bar.classList.remove('is-visible');
                bar.setAttribute('aria-hidden', 'true');
                document.body.classList.remove('mp-cartbar-on');
            }
        }
    }
    window.mpCartBadgeUpdate = paint;
    fetch(window.MP.routes["marketplace.cart.json"], { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
        .then(r => r.json()).then(paint).catch(function(){ /* silent */ });
})();

// Badge del navbar para cupones (solo usuarios logueados). Carga el
// conteo al inicio + expone mpCouponBadgeUpdate(n) para refrescar
// despus de aplicar un cupn en checkout o asignar uno nuevo. Adems
// trackea el conteo en window.mpCouponCount + window.mpCouponTenantIds
// para que otros touchpoints (mini-cart hint, badge en cards, banner
// home) los lean sin re-fetchear.
window.mpCouponCount = 0;
window.mpCouponTenantIds = []; // hostname_ids donde el user tiene cupn
(function(){
    const cbadge = document.getElementById('mpCouponBadge');
    const hint   = document.getElementById('mpMiniCartCouponHint');
    const hintN  = document.getElementById('mpMiniCartCouponHintCount');
    function paint(n) {
        const count = parseInt(n, 10) || 0;
        window.mpCouponCount = count;
        // Badge navbar
        if (cbadge) {
            if (count > 0) {
                cbadge.textContent = count > 99 ? '99+' : String(count);
                cbadge.style.display = 'inline-block';
            } else {
                cbadge.style.display = 'none';
            }
        }
        // Hint en mini-cart drawer
        if (hint && hintN) {
            if (count > 0) {
                hintN.textContent = count;
                hint.style.display = 'flex';
            } else {
                hint.style.display = 'none';
            }
        }
    }
    window.mpCouponBadgeUpdate = paint;
    // Solo fetcheamos si hay endpoint disponible (user logueado tiene navbar
    // con icono; anonimous no, evitamos pegada innecesaria).
    if (cbadge) {
        fetch(window.MP.routes["marketplace.account.coupons.count"], {
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin',
        })
        .then(r => r.json())
        .then(d => {
            window.mpCouponTenantIds = Array.isArray(d.tenant_ids) ? d.tenant_ids : [];
            paint(d.count);
            // Disparar evento para que las cards ya renderizadas pinten su badge
            window.dispatchEvent(new CustomEvent('mp:coupons-loaded', {
                detail: { count: d.count, tenant_ids: window.mpCouponTenantIds }
            }));
        })
        .catch(function(){ /* silent */ });
    }
})();

// Badge del navbar para favoritos. El conteo inicial lo carga el script
// de listing-card; aquí solo exponemos la función paint.
(function(){
    const fbadge = document.getElementById('mpFavBadge');
    if (!fbadge) return;
    window.mpFavBadgeUpdate = function (count) {
        const n = parseInt(count, 10) || 0;
        if (n > 0) {
            fbadge.textContent = n > 99 ? '99+' : String(n);
            fbadge.style.display = 'inline-block';
        } else {
            fbadge.style.display = 'none';
        }
    };
})();
} catch (e) { console.error('[mp-ui] layout@1004', e); }

/* ── layout (línea 1170) ── */
try {
(function(){
    const input   = document.getElementById('mpSearchInput');
    const dropdown= document.getElementById('mpSearchSuggest');
    const form    = document.getElementById('mpSearchForm');
    if (!input || !dropdown || !form) return;

    const SUGGEST_URL = window.MP.routes["marketplace.search.suggest"];
    const SEARCH_BASE = window.MP.routes["marketplace.index"];
    const HISTORY_KEY = 'mp_recent_searches';
    const HISTORY_MAX = 6;
    let timer = null;
    let lastQ = '';
    let activeIdx = -1;
    let items = [];

    const esc = s => String(s).replace(/[&<>"']/g, c => ({
        '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'
    }[c]));

    /* Historial local: no sale de este navegador. */
    function historyRead() {
        try {
            const raw = localStorage.getItem(HISTORY_KEY);
            if (!raw) return [];
            const arr = JSON.parse(raw);
            return Array.isArray(arr)
                ? arr.filter(t => typeof t === 'string' && t.trim()).slice(0, HISTORY_MAX)
                : [];
        } catch (e) { return []; } /* modo privado o storage bloqueado */
    }
    function historyPush(q) {
        q = String(q || '').trim().replace(/\s+/g, ' ').slice(0, 60);
        if (q.length < 2) return;
        try {
            const low = q.toLowerCase();
            const next = [q, ...historyRead().filter(t => t.toLowerCase() !== low)].slice(0, HISTORY_MAX);
            localStorage.setItem(HISTORY_KEY, JSON.stringify(next));
        } catch (e) { /* sin storage el buscador sigue funcionando */ }
    }
    function historyClear() {
        try { localStorage.removeItem(HISTORY_KEY); } catch (e) {}
    }

    function close() {
        dropdown.classList.remove('is-open');
        dropdown.setAttribute('aria-hidden','true');
        activeIdx = -1;
    }
    function open() {
        dropdown.classList.add('is-open');
        dropdown.setAttribute('aria-hidden','false');
    }

    function productItemHtml(s, i) {
        const url = SEARCH_BASE.replace(/\/$/,'') + '/item/' + s.slug;
        const badges = [];
        if (s.is_pack) badges.push('<span class="mp-search-suggest__badge mp-search-suggest__badge--pack">📦 Pack</span>');
        if (s.is_on_offer && s.discount_pct) badges.push(`<span class="mp-search-suggest__badge mp-search-suggest__badge--offer">-${s.discount_pct}%</span>`);
        if (s.out_of_stock) badges.push('<span class="mp-search-suggest__badge mp-search-suggest__badge--out">Agotado</span>');
        return `
            <a class="mp-search-suggest__item" data-idx="${i}" href="${url}">
                ${s.image_url ? `<img class="mp-search-suggest__thumb" src="${esc(s.image_url)}" alt="" loading="lazy">` : '<div class="mp-search-suggest__thumb"></div>'}
                <div class="mp-search-suggest__info">
                    <span class="mp-search-suggest__title">${esc(s.title)}</span>
                    <span class="mp-search-suggest__meta">
                        ${badges.join('')}
                        ${s.tenant_name ? '<span>· ' + esc(s.tenant_name) + '</span>' : ''}
                    </span>
                </div>
                <span class="mp-search-suggest__price">${window.mpMoney(s.price || 0)}</span>
            </a>`;
    }

    /* Input vacío: sólo el historial. Sin historial el desplegable no se abre. */
    function renderHistory() {
        const hist = historyRead();
        if (!hist.length) { close(); return false; }
        let html = '<div class="mp-search-suggest__section">';
        html += '<div class="mp-search-suggest__header mp-search-suggest__header--row">'
             +  '<span>Tus búsquedas recientes</span>'
             +  '<button type="button" class="mp-search-suggest__clear" data-clear="1">Borrar</button>'
             +  '</div>';
        hist.forEach((t, i) => {
            html += `
                <a class="mp-search-suggest__item mp-search-suggest__item--recent" data-idx="${i}" data-q="${esc(t)}" href="${SEARCH_BASE}?q=${encodeURIComponent(t)}">
                    <svg class="mp-search-suggest__recent-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15 14"/></svg>
                    <span class="mp-search-suggest__title">${esc(t)}</span>
                </a>`;
        });
        html += '</div>';
        dropdown.innerHTML = html;
        items = Array.from(dropdown.querySelectorAll('.mp-search-suggest__item'));
        activeIdx = -1;
        open();
        return true;
    }

    function render(data, q) {
        const sug = data.suggestions || [];
        const shops = data.shops || [];
        let html = '';

        /* Lo tecleado no daba nada y se corrigio la errata: hay que DECIRLO.
           Mostrar resultados de otra palabra sin avisar confunde mas que el
           vacio, porque parece que el buscador ignora lo que se escribio. */
        if (data.corrected_to) {
            html += `<div class="mp-search-suggest__corrected">`
                 +  `Mostrando resultados para <strong>${esc(data.corrected_to)}</strong>`
                 +  `</div>`;
        }
        /* Busqueda flexible: ningun producto tiene TODAS las palabras. Igual
           que la correccion, se dice: son parecidos, no lo que se escribio. */
        if (data.loose) {
            html += `<div class="mp-search-suggest__corrected">`
                 +  `No encontramos "<strong>${esc(q)}</strong>" exacto; te mostramos productos parecidos`
                 +  `</div>`;
        }

        if (sug.length) {
            html += '<div class="mp-search-suggest__section">';
            html += '<div class="mp-search-suggest__header">Productos</div>';
            sug.forEach((s, i) => { html += productItemHtml(s, i); });
            html += '</div>';
        }
        if (shops.length) {
            html += '<div class="mp-search-suggest__section">';
            html += '<div class="mp-search-suggest__header">Tiendas</div>';
            shops.forEach(sh => {
                const url = SEARCH_BASE + '/tienda/' + encodeURIComponent(sh.subdomain || '');
                html += `
                    <a class="mp-search-suggest__item" href="${url}">
                        <div class="mp-search-suggest__thumb" style="display:flex;align-items:center;justify-content:center;font-size:18px">🏪</div>
                        <div class="mp-search-suggest__info">
                            <span class="mp-search-suggest__title">${esc(sh.name)}</span>
                            <span class="mp-search-suggest__meta">${sh.products_count} productos</span>
                        </div>
                    </a>`;
            });
            html += '</div>';
        }

        if (html) {
            /* Si se corrigio, "ver todos" tiene que llevar al termino corregido:
               con el original la pagina saldria vacia. */
            const qVer = data.corrected_to || q;
            html += `<a class="mp-search-suggest__seemore" href="${SEARCH_BASE}?q=${encodeURIComponent(qVer)}">Ver todos los resultados →</a>`;
        } else {
            /* Sin resultados se dice y nada más: no se rellena con populares. */
            html = `<div class="mp-search-suggest__empty">Sin resultados para "${esc(q)}"</div>`;
        }

        dropdown.innerHTML = html;
        items = Array.from(dropdown.querySelectorAll('.mp-search-suggest__item'));
        activeIdx = -1;
        open();
    }

    async function fetchSuggest(q) {
        try {
            const res = await fetch(`${SUGGEST_URL}?q=${encodeURIComponent(q)}`, {
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            });
            const data = await res.json();
            if (q !== lastQ) return; /* descartar respuestas viejas */
            render(data, q);
        } catch (e) { /* silencio: red caída no debe romper UI */ }
    }

    input.addEventListener('input', () => {
        const q = input.value.trim();
        lastQ = q;
        clearTimeout(timer);
        if (q.length < 2) { renderHistory(); return; }
        timer = setTimeout(() => fetchSuggest(q), 250);
    });

    input.addEventListener('keydown', (e) => {
        if (!dropdown.classList.contains('is-open')) return;
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            if (items.length === 0) return;
            activeIdx = (activeIdx + 1) % items.length;
            items.forEach((el, i) => el.classList.toggle('is-active', i === activeIdx));
            items[activeIdx]?.scrollIntoView({ block: 'nearest' });
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            if (items.length === 0) return;
            activeIdx = activeIdx <= 0 ? items.length - 1 : activeIdx - 1;
            items.forEach((el, i) => el.classList.toggle('is-active', i === activeIdx));
            items[activeIdx]?.scrollIntoView({ block: 'nearest' });
        } else if (e.key === 'Enter') {
            if (activeIdx >= 0 && items[activeIdx]) {
                e.preventDefault();
                const el = items[activeIdx];
                historyPush(el.dataset.q || input.value);
                window.location.href = el.href;
            }
        } else if (e.key === 'Escape') {
            close();
        }
    });

    /* Lo que se busca se guarda; lo que se elige del desplegable también. */
    form.addEventListener('submit', () => historyPush(input.value));
    dropdown.addEventListener('click', (e) => {
        if (e.target.closest('[data-clear]')) {
            e.preventDefault();
            historyClear();
            close();
            input.focus();
            return;
        }
        const recent = e.target.closest('.mp-search-suggest__item--recent');
        if (recent) { historyPush(recent.dataset.q || ''); return; }
        if (e.target.closest('.mp-search-suggest__item, .mp-search-suggest__seemore')) historyPush(input.value);
    });

    /* Cerrar al click fuera */
    document.addEventListener('click', (e) => {
        if (!form.contains(e.target)) close();
    });
    input.addEventListener('focus', () => {
        const q = input.value.trim();
        if (q.length >= 2 && dropdown.innerHTML) { open(); return; }
        /* Foco con el input vacío: historial o nada, y cero peticiones. */
        if (q.length < 2) { lastQ = q; renderHistory(); }
    });
})();
} catch (e) { console.error('[mp-ui] layout@1170', e); }

/* ── layout (línea 1452) ── */
try {
(function () {
    const drawer   = document.getElementById('mpMiniCart');
    const navLink  = document.getElementById('mpCartNavLink');
    const closeBtn = document.getElementById('mpMiniCartClose');
    const backdrop = document.getElementById('mpMiniCartBackdrop');
    const body     = document.getElementById('mpMiniCartBody');
    const foot     = document.getElementById('mpMiniCartFoot');
    const totalEl  = document.getElementById('mpMiniCartTotal');
    const countEl  = document.getElementById('mpMiniCartCount');

    if (!drawer || !navLink) return;

    const miniUrl = window.MP.routes["marketplace.cart.mini"];
    const cartUrl = window.MP.routes["marketplace.cart"];
    const idxUrl  = window.MP.routes["marketplace.index"];

    function escapeHtml(s) {
        return String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    }

    function renderEmpty() {
        body.innerHTML = `
            <div class="mp-mini-cart__empty">
                <div class="mp-mini-cart__empty-icon">🛒</div>
                <h4>Tu carrito está vacío</h4>
                <p>Agrega productos del marketplace para verlos aquí.</p>
                <a href="${idxUrl}" class="mp-mini-cart__btn mp-mini-cart__btn--primary" style="display:inline-block">Explorar productos</a>
            </div>`;
        foot.style.display = 'none';
        countEl.style.display = 'none';
    }

    function renderData(data) {
        const stores = data.stores || [];
        const summary = data.summary || { count: 0, subtotal: 0 };

        if (!stores.length || summary.count === 0) {
            renderEmpty();
            return;
        }

        countEl.textContent = summary.count;
        countEl.style.display = '';

        let html = '';
        stores.forEach(store => {
            html += `<div class="mp-mini-cart__store">
                <div class="mp-mini-cart__store-head">`;
            if (store.tenant_logo) {
                html += `<img class="mp-mini-cart__store-logo" src="${escapeHtml(store.tenant_logo)}" alt="">`;
            } else {
                html += `<span class="mp-mini-cart__store-logo" style="display:inline-flex;align-items:center;justify-content:center;font-size:11px;font-weight:700">🏪</span>`;
            }
            html += `<span class="mp-mini-cart__store-name">${escapeHtml(store.tenant_name || store.tenant_fqdn || 'Tienda')}</span>
                <span style="font-weight:700;color:#0c6b65">${window.mpMoney(store.subtotal || 0)}</span>
            </div>`;

            (store.items || []).forEach(line => {
                html += `<div class="mp-mini-cart__line" data-line-id="${line.listing_id ?? ''}">`;
                if (line.image) {
                    html += `<img class="mp-mini-cart__line-img" src="${escapeHtml(line.image)}" alt="" loading="lazy">`;
                } else {
                    html += `<div class="mp-mini-cart__line-img"></div>`;
                }
                html += `<div class="mp-mini-cart__line-info">
                    <div class="mp-mini-cart__line-title">${escapeHtml(line.title)}</div>
                    <div class="mp-mini-cart__line-meta">${line.quantity} × ${window.mpMoney(line.price)}</div>
                </div>
                <div class="mp-mini-cart__line-actions">
                    <div class="mp-mini-cart__line-total">${window.mpMoney(line.line_total)}</div>
                    ${line.listing_id ? `
                        <button type="button" class="mp-mini-cart__line-remove js-mini-cart-remove"
                                data-listing-id="${line.line_key || line.listing_id}"
                                aria-label="Eliminar del carrito" title="Eliminar">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M3 6h18"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/></svg>
                        </button>
                    ` : ''}
                </div>
                </div>`;
            });
            html += `</div>`;
        });

        body.innerHTML = html;
        totalEl.textContent = window.mpMoney(summary.subtotal || 0);
        foot.style.display = '';
    }

    function open() {
        drawer.classList.add('is-open');
        drawer.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
        body.innerHTML = '<div class="mp-mini-cart__loading">Cargando…</div>';
        foot.style.display = 'none';

        fetch(miniUrl, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(r => r.json())
            .then(renderData)
            .catch(() => {
                body.innerHTML = '<div class="mp-mini-cart__loading" style="color:#dc2626">No se pudo cargar el carrito</div>';
            });
    }

    function close() {
        drawer.classList.remove('is-open');
        drawer.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
    }

    navLink.addEventListener('click', function (e) {
        e.preventDefault();
        open();
    });
    closeBtn.addEventListener('click', close);
    backdrop.addEventListener('click', close);
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && drawer.classList.contains('is-open')) close();
    });

    // Si otro componente añadió al carrito (quick-add de cards), abrir
    // el drawer para feedback inmediato. Lo controlamos via un custom event.
    window.addEventListener('mpCartChanged', function () {
        if (drawer.classList.contains('is-open')) open(); // refresh
    });

    // Eliminar item del mini-cart con remocion local animada — SIN
    // re-fetch ni spinner ("Cargando..."). El endpoint devuelve summary
    // actualizado; con eso ajustamos total general y badge.
    const updateBase = window.MP.routes["marketplace.cart"]; // PATCH /marketplace/cart/{listing}
    body.addEventListener('click', function (e) {
        const btn = e.target.closest && e.target.closest('.js-mini-cart-remove');
        if (!btn) return;
        e.preventDefault();
        e.stopPropagation();
        // Clave de línea: "123" o "123-45" (producto + variante).
        const listingId = String(btn.dataset.listingId || '');
        if (!/^\d+(-\d+)?$/.test(listingId) || btn.disabled) return;
        const lineEl  = btn.closest('.mp-mini-cart__line');
        const storeEl = btn.closest('.mp-mini-cart__store');
        btn.disabled = true;
        if (lineEl) lineEl.classList.add('is-removing');

        window.mpCsrfHeaders({
            'Content-Type': 'application/json',
            'Accept': 'application/json',
        })
        .then(h => fetch(`${updateBase}/${listingId}`, {
            method: 'PATCH',
            headers: h,
            credentials: 'same-origin',
            body: JSON.stringify({ quantity: 0 }),
        }))
        .then(r => r.json())
        .then(j => {
            if (!j.success) {
                btn.disabled = false;
                if (lineEl) lineEl.classList.remove('is-removing');
                return;
            }
            // Espera el fadeout del CSS (180ms) y elimina la linea.
            setTimeout(() => {
                if (lineEl) lineEl.remove();
                // ¿Quedo el store sin lineas? Ocultarlo.
                if (storeEl && !storeEl.querySelector('.mp-mini-cart__line')) {
                    storeEl.remove();
                }
                // ¿Carrito vacio? Render empty.
                const sum = j.summary || { count: 0, subtotal: 0 };
                if ((sum.count || 0) === 0) {
                    renderEmpty();
                } else {
                    // Actualiza total y count sin re-renderear todo.
                    totalEl.textContent = window.mpMoney(sum.subtotal || 0);
                    countEl.textContent = sum.count;
                    // Recalcular subtotal del store (sumar lineas restantes).
                    if (storeEl && storeEl.isConnected) {
                        let storeSubtotal = 0;
                        storeEl.querySelectorAll('.mp-mini-cart__line-total').forEach(el => {
                            const v = parseFloat(el.textContent.replace(/[^\d.]/g, '')) || 0;
                            storeSubtotal += v;
                        });
                        const head = storeEl.querySelector('.mp-mini-cart__store-head span:last-child');
                        if (head) head.textContent = window.mpMoney(storeSubtotal);
                    }
                }
                // Badge global del navbar.
                if (window.mpCartBadgeUpdate) window.mpCartBadgeUpdate(sum);
            }, 180);
        })
        .catch(() => {
            btn.disabled = false;
            if (lineEl) lineEl.classList.remove('is-removing');
        });
    });
})();
} catch (e) { console.error('[mp-ui] layout@1452', e); }

/* ── layout (línea 1655) ── */
try {
(function () {
    const menu = document.getElementById('mpAccountMenu');
    if (!menu) return;
    const btn = document.getElementById('mpAccountMenuBtn');
    const panel = menu.querySelector('.mp-acc-menu__panel');
    function open()  { menu.classList.add('is-open');    btn.setAttribute('aria-expanded', 'true');  panel.setAttribute('aria-hidden', 'false'); }
    function close() { menu.classList.remove('is-open'); btn.setAttribute('aria-expanded', 'false'); panel.setAttribute('aria-hidden', 'true');  }
    btn.addEventListener('click', function (e) {
        e.stopPropagation();
        menu.classList.contains('is-open') ? close() : open();
    });
    document.addEventListener('click', function (e) {
        if (!menu.contains(e.target)) close();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') close();
    });
})();
} catch (e) { console.error('[mp-ui] layout@1655', e); }

/* ── layout (línea 1678) ── */
try {
if (!(window.MP && window.MP.embed)) {

// PWA — registrar service worker del marketplace. Scope acotado a
// /marketplace para no pisar el SW del ecommerce del tenant (/sw.js).
if ('serviceWorker' in navigator) {
    window.addEventListener('load', function () {
        navigator.serviceWorker.register(window.MP.assets.sw, { scope: '/marketplace' })
            .catch(function (err) { console.warn('[PWA] SW registro fallo:', err); });
    });
}

}
} catch (e) { console.error('[mp-ui] layout@1678', e); }

/* ── index (línea 244) ── */
try {
(function () {
        var banner = document.querySelector('.mp-offers-urgency-banner');
        if (!banner) return;
        var ends = new Date(banner.getAttribute('data-ends-at')).getTime();
        var span = banner.querySelector('[data-countdown]');
        function fmt(ms) {
            if (ms <= 0) return 'Expirada';
            var d = Math.floor(ms / 86400000);
            var h = Math.floor((ms % 86400000) / 3600000);
            var m = Math.floor((ms % 3600000) / 60000);
            var s = Math.floor((ms % 60000) / 1000);
            if (d > 0) return d + 'd ' + h + 'h ' + m + 'm';
            if (h > 0) return h + 'h ' + m + 'm ' + s + 's';
            return m + 'm ' + s + 's';
        }
        function tick() {
            span.textContent = fmt(ends - Date.now());
        }
        tick();
        setInterval(tick, 1000);
    })();
} catch (e) { console.error('[mp-ui] index@244', e); }

/* ── index (línea 400) ── */
try {
(function () {
        var toggle  = document.getElementById('mpBulkToggle');
        var bar     = document.getElementById('mpBulkBar');
        if (!toggle || !bar) return;
        var countEl   = document.getElementById('mpBulkCount');
        var savingsEl = document.getElementById('mpBulkSavings');
        var totalEl   = document.getElementById('mpBulkAddTotal');
        var clearBtn  = document.getElementById('mpBulkClear');
        var addBtn    = document.getElementById('mpBulkAdd');
        var label     = toggle.querySelector('[data-bulk-label]');

        var selected = new Map(); // id -> {price, originalPrice, title}
        var mode = false;

        function applyMode(on) {
            mode = on;
            document.body.classList.toggle('mp-bulk-mode', on);
            toggle.setAttribute('aria-pressed', on ? 'true' : 'false');
            label.textContent = on ? 'Salir del modo selección' : 'Comprar varias a la vez';
            if (!on) {
                clear();
            }
        }

        function refreshBar() {
            var n = selected.size;
            countEl.textContent = n;
            var total = 0, savings = 0;
            selected.forEach(function (v) {
                total   += v.price;
                savings += Math.max(0, (v.originalPrice || 0) - v.price);
            });
            savingsEl.textContent = 'S/ ' + savings.toFixed(2);
            totalEl.textContent   = '(S/ ' + total.toFixed(2) + ')';
            bar.hidden = n === 0;
        }

        function clear() {
            selected.clear();
            document.querySelectorAll('.mp-card.is-bulk-selected').forEach(function (c) {
                c.classList.remove('is-bulk-selected');
            });
            refreshBar();
        }

        toggle.addEventListener('click', function () { applyMode(!mode); });
        clearBtn.addEventListener('click', clear);

        // Delegate clicks: en modo seleccion, click en card → toggle. Sin
        // modo seleccion, navegacion normal del <a class="mp-card">.
        document.addEventListener('click', function (e) {
            if (!mode) return;
            var card = e.target.closest('.mp-card');
            if (!card) return;
            e.preventDefault();
            // Solo agregamos a la seleccion los productos que se pueden
            // bulk-add (sin variantes/pack). El backend tambien valida.
            var quickAdd = card.querySelector('.mp-card-quickadd');
            var isDetailOnly = quickAdd && quickAdd.classList.contains('is-detail');
            if (isDetailOnly) {
                // tiene variantes — no se puede agregar masivo, navegar al detalle
                window.location.href = card.getAttribute('data-href') || card.getAttribute('href');
                return;
            }
            var id = quickAdd ? parseInt(quickAdd.getAttribute('data-listing-id'), 10) : null;
            if (!id) return;
            // Capturar precios desde el DOM
            var priceEl = card.querySelector('.mp-card-price');
            var oldEl   = card.querySelector('.mp-card-price-old');
            var price   = priceEl ? parseFloat(priceEl.textContent.replace(/[^0-9.]/g, '')) || 0 : 0;
            var oldP    = oldEl   ? parseFloat(oldEl.textContent.replace(/[^0-9.]/g, '')) || 0 : 0;

            if (selected.has(id)) {
                selected.delete(id);
                card.classList.remove('is-bulk-selected');
            } else {
                selected.set(id, { price: price, originalPrice: oldP, title: '' });
                card.classList.add('is-bulk-selected');
            }
            refreshBar();
        });

        addBtn.addEventListener('click', function () {
            if (selected.size === 0) return;
            addBtn.disabled = true;
            var oldHtml = addBtn.innerHTML;
            addBtn.innerHTML = 'Agregando…';

            window.mpCsrfHeaders({
                'Content-Type': 'application/json',
                'Accept': 'application/json',
            })
            .then(function (h) {
                return fetch(window.MP.routes["marketplace.cart.bulk_add"], {
                    method: 'POST',
                    headers: h,
                    credentials: 'same-origin',
                    body: JSON.stringify({ listing_ids: Array.from(selected.keys()) })
                });
            })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data.success) throw new Error('failed');
                if (window.mpCartBadgeUpdate) window.mpCartBadgeUpdate(data.summary);
                var addedN  = data.added_count || 0;
                var skipped = (data.skipped || []).length;
                var msg = '✓ ' + addedN + ' agregado(s) al carrito';
                if (skipped > 0) msg += ' (' + skipped + ' requieren elegir opciones)';
                addBtn.innerHTML = msg;
                setTimeout(function () {
                    clear();
                    applyMode(false);
                    addBtn.innerHTML = oldHtml;
                    addBtn.disabled = false;
                }, 1800);
            })
            .catch(function () {
                addBtn.innerHTML = oldHtml;
                addBtn.disabled = false;
                alert('No se pudo agregar — recarga e intenta otra vez.');
            });
        });
    })();
} catch (e) { console.error('[mp-ui] index@400', e); }

/* ── index (línea 626) ── */
try {
// Barra Ordenar+Filtros sticky-on-scroll (solo móvil). Se mantiene fuera
    // del flujo y solo aparece, pegada bajo el header sticky, al bajar pasado
    // un umbral. Reclama el espacio fijo que antes ocupaba arriba.
    (function () {
        var bar = document.querySelector('.mp-mobile-topbar');
        if (!bar) return;
        var nav = document.querySelector('.mp-nav');
        var mq  = window.matchMedia('(max-width: 768px)');
        var ticking = false;
        function apply() {
            ticking = false;
            if (!mq.matches) { bar.classList.remove('is-stuck'); return; }
            // Pegar justo debajo del header sticky usando su altura real.
            bar.style.top = (nav ? nav.offsetHeight : 0) + 'px';
            if (window.scrollY > 320) bar.classList.add('is-stuck');
            else bar.classList.remove('is-stuck');
        }
        function onScroll() {
            if (!ticking) { ticking = true; requestAnimationFrame(apply); }
        }
        window.addEventListener('scroll', onScroll, { passive: true });
        window.addEventListener('resize', apply);
        apply();
    })();
} catch (e) { console.error('[mp-ui] index@626', e); }

/* ── index (línea 1018) ── */
try {
(function () {
                        var b = document.getElementById('mpEmptyAi');
                        if (!b) return;
                        var intentos = 0;
                        var t = setInterval(function () {
                            if (window.mpAiAsk) { b.hidden = false; clearInterval(t); }
                            else if (++intentos > 40) clearInterval(t);
                        }, 250);
                        b.addEventListener('click', function () { if (window.mpAiAsk) window.mpAiAsk(b.getAttribute('data-q')); });
                    })();
} catch (e) { console.error('[mp-ui] index@1018', e); }

/* ── index (línea 1302) ── */
try {
if (window.matchMedia('(max-width: 899px)').matches) {
    var btn = document.getElementById('mpFiltersClose');
    if (btn) btn.style.display = 'inline-block';
}



// El JS del bottom sheet del producto vive en
// marketplace.partials.product-sheet (incluido por layout.blade.php)
// para que funcione en todas las vistas con cards sin duplicacin.
} catch (e) { console.error('[mp-ui] index@1302', e); }

/* ── index (línea 1500) ── */
try {
(function(){
    const input = document.getElementById('mpShopFilterInput');
    if (!input) return;
    const list = input.parentElement.querySelector('.mp-shop-list');
    if (!list) return;
    const items = list.querySelectorAll('li[data-shop-name]');

    input.addEventListener('input', () => {
        const q = (input.value || '').trim().toLowerCase();
        let visible = 0;
        items.forEach(li => {
            const name = li.dataset.shopName || '';
            const match = !q || name.includes(q);
            li.style.display = match ? '' : 'none';
            if (match) visible++;
        });
        // Mensaje "sin resultados" si no quedó ninguno (solo "Todas" no cuenta)
        const empty = list.querySelector('.mp-shop-empty');
        if (visible === 0 && q) {
            if (!empty) {
                const el = document.createElement('li');
                el.className = 'mp-shop-empty';
                el.textContent = 'Sin coincidencias';
                list.appendChild(el);
            }
        } else if (empty) {
            empty.remove();
        }
    });
})();
} catch (e) { console.error('[mp-ui] index@1500', e); }

/* ── partials/listing-card-script (línea 1) ── */
try {
// La imagen principal de la card lleva srcset (512w / 1080w). Cambiar solo
// `src` NO se ve: con srcset presente el navegador sigue eligiendo su
// candidato e ignora el src. Todo lo que cambie la foto de una card (dots de
// color/variante, galeria al hover) tiene que pasar por estos dos helpers.
function mpSetCardImage(img, url) {
    if (!img || !url) return;
    if (img.__mpSrcset === undefined) {
        img.__mpSrcset = img.getAttribute('srcset') || '';
        img.__mpSizes  = img.getAttribute('sizes')  || '';
    }
    img.removeAttribute('srcset');
    img.removeAttribute('sizes');
    img.setAttribute('src', url);
}
function mpRestoreCardImage(img, url) {
    if (!img) return;
    img.setAttribute('src', url);
    if (img.__mpSrcset) {
        img.setAttribute('srcset', img.__mpSrcset);
        if (img.__mpSizes) img.setAttribute('sizes', img.__mpSizes);
    }
}

// La segunda foto (la del hover) se descarga al primer acercamiento, no al
// pintar la pagina: son 24 originales a tamano completo que la mayoria de
// visitantes no llega a ver nunca. Va DELEGADO en document para que las cards
// que mete el scroll infinito funcionen sin re-bindear (ver
// feedback_vue_mainwrapper_rerender: aqui el motivo es el mismo).
(function () {
    function hydrate(e) {
        var card = e.target.closest && e.target.closest('.mp-card');
        if (!card) return;
        var img = card.querySelector('.mp-card-img-secondary[data-src]');
        if (!img) return;
        var box = card.querySelector('.mp-card-img');
        // El intercambio de fotos del hover espera a que la segunda este
        // descargada (data-secondary-ready): si no, el primer hover apaga la
        // principal contra un hueco en blanco mientras baja la otra.
        img.addEventListener('load', function () {
            if (box) box.setAttribute('data-secondary-ready', '1');
        }, { once: true });
        img.setAttribute('src', img.getAttribute('data-src'));
        img.removeAttribute('data-src');
    }
    document.addEventListener('mouseover',  hydrate, { passive: true });
    document.addEventListener('touchstart', hydrate, { passive: true });
    document.addEventListener('focusin',    hydrate);
})();

// La card ahora es <div> (no <a>): los dots pueden recibir click sin
// competir con un link padre. Un selector ampliado define que es
// "elemento interactivo" — todo lo que NO lo sea, navega al detalle.
//
// NOTA: todos los handlers de click son DELEGADOS en document para que las
// cards añadidas dinámicamente por el scroll infinito funcionen sin
// re-bindear. Lo no-delegable (galería hover, estado inicial de favoritos,
// badges de cupón) se re-aplica al recibir el evento 'mp:cards-appended'.
(function () {
    var INTERACTIVE_SEL = 'a, button, input, select, textarea, [role="link"], [role="button"], .js-shop-link, .js-alsoin-link';

    // Click en cualquier card → navegar al detalle, EXCEPTO si el click
    // se origina en un elemento interactivo interno (dots, fav, quickadd,
    // pills "tambien en N tiendas", nombre de tienda, etc).
    document.addEventListener('click', function (e) {
        var card = e.target.closest && e.target.closest('.mp-card');
        if (!card || !card.dataset.href) return;
        // Modo «Comprar varias a la vez»: el clic ELIGE la tarjeta (lo maneja
        // el bloque de selección múltiple), no abre la ficha.
        if (document.body.classList.contains('mp-bulk-mode')) return;
        // Si el target esta dentro de un elemento interactivo dentro
        // de la card (pero NO el seo-link invisible), no navegamos.
        var inner = e.target.closest(INTERACTIVE_SEL);
        if (inner && inner !== card && !inner.classList.contains('mp-card__seo-link')) {
            return;
        }
        window.location.href = card.dataset.href;
    });
    // Accesibilidad: Enter/Space en la card focuseada navega.
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        var card = e.target.classList && e.target.classList.contains('mp-card') ? e.target : null;
        if (!card || !card.dataset.href) return;
        e.preventDefault();
        window.location.href = card.dataset.href;
    });

    // Cambio de imagen al click/hover sobre dots de variante. Ahora
    // que la card es <div>, el patron simple del detalle del producto
    // (que SI funciona en mobile) basta: addEventListener('click')
    // sin capture phase ni gimnasia adicional.
    function activate(dot) {
        var card = dot.closest('.mp-card');
        if (!card) return;
        var primary = card.querySelector('.mp-card-img-primary');
        if (!primary) return;
        var url = dot.getAttribute('data-img');
        if (url && primary.getAttribute('src') !== url) {
            mpSetCardImage(primary, url);
        }
        if (dot.classList.contains('mp-card-color-dot')) {
            card.querySelectorAll('.mp-card-color-dot').forEach(function (d) {
                d.classList.remove('is-active');
            });
            dot.classList.add('is-active');
        }
    }
    document.addEventListener('click', function (e) {
        var dot = e.target.closest && e.target.closest(
            '.mp-card-color-dot[data-img], .mp-card-variant-dot'
        );
        if (dot) activate(dot);
    });
    document.addEventListener('mouseover', function (e) {
        var dot = e.target.closest && e.target.closest(
            '.mp-card-color-dot[data-img], .mp-card-variant-dot'
        );
        if (dot) activate(dot);
    });
})();

// Galería rotativa al hover sobre la card (estilo AliExpress / TikTok Shop).
// Si la card tiene data-gallery con un array JSON de URLs, al hover ciclamos
// cada 1.2s. Al salir, volvemos a la imagen original. NO interfiere con
// el hover-image específico de los dots (data-img individual prevalece).
// Se enlaza por-card (mouseenter/leave no se delegan), con guard para no
// duplicar bindeo cuando el scroll infinito añade cards.
function mpBindGallery(scope) {
    (scope || document).querySelectorAll('.mp-card[data-gallery]').forEach(function (card) {
        if (card.__mpGalleryBound) return;
        card.__mpGalleryBound = true;
        var primary = card.querySelector('.mp-card-img-primary');
        if (!primary) return;
        var gallery;
        try { gallery = JSON.parse(card.getAttribute('data-gallery') || '[]'); } catch (_) { return; }
        if (!Array.isArray(gallery) || gallery.length < 2) return;

        var originalSrc = primary.getAttribute('src');
        var timer = null;
        var idx = 0;
        var hoveringDot = false;  // si está hovering un dot, dejamos que el dot mande

        card.addEventListener('mouseenter', function () {
            if (timer || hoveringDot) return;
            idx = 0;
            timer = setInterval(function () {
                if (hoveringDot) return;
                idx = (idx + 1) % gallery.length;
                mpSetCardImage(primary, gallery[idx]);
            }, 1200);
        });
        card.addEventListener('mouseleave', function () {
            if (timer) { clearInterval(timer); timer = null; }
            mpRestoreCardImage(primary, originalSrc);
        });

        // Bloquear el slideshow mientras el cursor esté sobre un dot con data-img
        // (la imagen del dot prevalece sobre el slideshow).
        card.querySelectorAll('.mp-card-color-dot[data-img], .mp-card-variant-dot').forEach(function (d) {
            d.addEventListener('mouseenter', function () { hoveringDot = true; });
            d.addEventListener('mouseleave', function () { hoveringDot = false; });
        });
    });
}
mpBindGallery(document);
// Expuesta en window para los bloques que meten cards despues (vistos
// recientemente via partials/personalization): el hover de la galeria se
// engancha por card y no se delega, asi que hay que llamarla con el contenedor
// nuevo o esas cards se quedan sin carrusel al pasar el raton.
window.mpBindGallery = mpBindGallery;

// Sub-links dentro de la card: nombre de tienda + pill "Tambien en N
// tiendas". El tap en el span propaga a la card. Solucion: delegacion en
// document en capture phase + touchstart con preventDefault para abortar la
// navegacion de la card. Al ser delegado, funciona con cards dinamicas.
(function () {
    var SUB_SEL = '.js-shop-link, .js-alsoin-link';
    document.addEventListener('click', function (e) {
        var link = e.target.closest && e.target.closest(SUB_SEL);
        if (!link) return;
        e.preventDefault();
        e.stopPropagation();
        if (typeof e.stopImmediatePropagation === 'function') e.stopImmediatePropagation();
        var href = link.getAttribute('data-href');
        if (href) window.location.href = href;
    }, true);
    document.addEventListener('touchstart', function (e) {
        if (e.target.closest && e.target.closest(SUB_SEL)) e.preventDefault();
    }, { capture: true, passive: false });
    // Accesibilidad: Enter/Space en sub-links activa la navegacion.
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        var link = e.target.closest && e.target.closest(SUB_SEL);
        if (!link) return;
        e.preventDefault();
        var href = link.getAttribute('data-href');
        if (href) window.location.href = href;
    });
})();

// Wishlist: hidratar cards con estado de favoritos del visitante y
// manejar el toggle del corazón. Session-based; no requiere login.
// Toggle delegado en document; hidratacion re-aplicable a cards nuevas.
(function () {
    var toggleUrl = window.MP.routes["marketplace.favorites.toggle"];
    var jsonUrl   = window.MP.routes["marketplace.favorites.json"];

    var favSet = new Set();

    // Marca las cards (existentes y nuevas) segun favSet. Idempotente.
    function hydrateFavs() {
        document.querySelectorAll('.mp-card-fav').forEach(function (btn) {
            var id = parseInt(btn.getAttribute('data-listing-id'), 10);
            if (favSet.has(id)) btn.setAttribute('aria-pressed', 'true');
        });
    }
    window.addEventListener('mp:cards-appended', hydrateFavs);

    // 1) Sync inicial: pedir los IDs ya guardados y marcar las cards.
    fetch(jsonUrl, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            (data.ids || []).forEach(function (id) { favSet.add(id); });
            hydrateFavs();
            if (window.mpFavBadgeUpdate) window.mpFavBadgeUpdate(data.count || 0);
        })
        .catch(function () { /* silent */ });

    // 2) Toggle delegado: funciona para cualquier .mp-card-fav, incluidas
    //    las que añade el scroll infinito.
    document.addEventListener('click', function (e) {
        var btn = e.target.closest && e.target.closest('.mp-card-fav');
        if (!btn) return;
        e.preventDefault();
        e.stopPropagation();

        var id = parseInt(btn.getAttribute('data-listing-id'), 10);
        if (!id) return;

        btn.classList.add('is-pulsing');
        setTimeout(function () { btn.classList.remove('is-pulsing'); }, 350);

        window.mpCsrfHeaders({
            'Content-Type': 'application/json',
            'Accept': 'application/json',
        })
        .then(function (h) {
            return fetch(toggleUrl, {
                method: 'POST',
                headers: h,
                credentials: 'same-origin',
                body: JSON.stringify({ listing_id: id })
            });
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.success) return;
            if (data.is_favorited) favSet.add(id); else favSet.delete(id);
            btn.setAttribute('aria-pressed', data.is_favorited ? 'true' : 'false');
            if (window.mpFavBadgeUpdate) window.mpFavBadgeUpdate(data.count || 0);
        })
        .catch(function () { /* silent */ });
    });
})();

// Botón quick-add del card: añade 1 unidad al carrito sin entrar al
// detalle. Si el listing tiene variantes/sin precio, navega al detalle
// (donde el comprador elige opciones). Delegado en document.
(function () {
    var addUrl  = window.MP.routes["marketplace.cart.add"];
    var detailBase = window.MP.routes["marketplace.index"] + '/item/'; // marketplace.item route

    document.addEventListener('click', function (e) {
        var btn = e.target.closest && e.target.closest('.mp-card-quickadd');
        if (!btn) return;
        e.preventDefault();
        e.stopPropagation();

        // Si no se puede quick-add (variantes/sin stock) → ir a detalle.
        if (btn.classList.contains('is-detail')) {
            // data-detail-url lleva ?variant=<id> en las cards de variante.
            var urlD = btn.getAttribute('data-detail-url');
            var slugD = btn.getAttribute('data-listing-slug');
            if (urlD) window.location.href = urlD;
            else if (slugD) window.location.href = detailBase + slugD;
            return;
        }

        if (btn.classList.contains('is-loading') || btn.classList.contains('is-added')) return;

        var slug = btn.getAttribute('data-listing-slug');
        if (!slug) return;

        btn.classList.add('is-loading');

        // El endpoint valida { slug, quantity } — no listing_id.
        window.mpCsrfHeaders({
            'Content-Type': 'application/json',
            'Accept': 'application/json',
        })
        .then(function (h) {
            return fetch(addUrl, {
                method: 'POST',
                headers: h,
                credentials: 'same-origin',
                body: JSON.stringify({ slug: slug, quantity: 1 })
            });
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            btn.classList.remove('is-loading');
            if (!data.success) {
                // Si falla (p.ej. stock cambió), llevamos al detalle para
                // que el usuario vea el motivo y reintente con contexto.
                if (slug) window.location.href = detailBase + slug;
                return;
            }
            btn.classList.add('is-added');
            btn.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>';
            if (window.mpCartBadgeUpdate) window.mpCartBadgeUpdate(data.summary);
            // Hoja «✓ Agregado» del celular (partials/cart-added-sheet).
            window.dispatchEvent(new CustomEvent('mp:cart-added', { detail: data }));
            // Aviso para lector de pantalla (aria-live) y visual breve: el
            // '+' solo cambiaba a un check, sin texto (2026-11-19).
            if (window.mpAnnounce) {
                var tituloA = (data.line && data.line.title) || '';
                window.mpAnnounce('Añadido al carrito' + (tituloA ? ': ' + tituloA : ''), { toast: true });
            }

            /* AddToCart del quick-add. El payload sale de data.line, que es la
               linea que acaba de confirmar el servidor: asi el precio medido es
               el que se cobro y no el que la card tenia pintado. El content_id
               es mp_{listing_id}, el mismo <g:id> del feed. */
            if (window.mpTrack && data.line) {
                window.mpTrack({
                    event: 'add_to_cart',
                    currency: 'PEN',
                    value: Math.round((data.line.price || 0) * (data.line.quantity || 1) * 100) / 100,
                    items: [{
                        content_id: data.line.content_id || ('mp_' + data.line.listing_id),
                        content_name: data.line.title || '',
                        quantity: data.line.quantity || 1,
                        price: data.line.price || 0
                    }]
                });
            }
            setTimeout(function () {
                btn.classList.remove('is-added');
                btn.innerHTML = '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>';
            }, 1500);
        })
        .catch(function () {
            btn.classList.remove('is-loading');
        });
    });
})();

// ════════ Badge "Cupn disponible" en cards ════════
// Cuando layout.blade.php termina de fetchear /account/coupons/count,
// dispara mp:coupons-loaded con la lista de hostname_ids donde el user
// tiene cupones aplicables. Recorremos las cards y pintamos un badge
// dorado a las que pertenecen a esos tenants. Tambien re-pintamos cuando
// el scroll infinito añade cards.
(function () {
    function paintBadges(tenantIds) {
        if (!Array.isArray(tenantIds) || !tenantIds.length) return;
        var set = new Set(tenantIds.map(function (id) { return String(id); }));
        document.querySelectorAll('.mp-card[data-hostname-id]').forEach(function (card) {
            var hostId = card.getAttribute('data-hostname-id');
            if (!set.has(hostId)) return;
            if (card.querySelector('.mp-card-coupon-badge')) return; // ya pintado
            var badge = document.createElement('div');
            badge.className = 'mp-card-coupon-badge';
            badge.setAttribute('aria-label', 'Tienes cupn disponible para esta tienda');
            badge.innerHTML = '🎟️ <span>Cupn disponible</span>';
            // Lo insertamos al inicio de .mp-card-img para que quede sobre la imagen
            var imgEl = card.querySelector('.mp-card-img');
            if (imgEl) imgEl.appendChild(badge);
        });
    }
    window.addEventListener('mp:coupons-loaded', function (e) {
        window.mpCouponTenantIds = (e.detail && e.detail.tenant_ids) || window.mpCouponTenantIds;
        paintBadges(window.mpCouponTenantIds);
    });
    // Re-pintar cuando el scroll infinito añade cards.
    window.addEventListener('mp:cards-appended', function () {
        paintBadges(window.mpCouponTenantIds);
    });
    // Si el evento ya pas (race: el layout fetche antes que este script
    // se evale), revisar la variable global.
    if (Array.isArray(window.mpCouponTenantIds) && window.mpCouponTenantIds.length) {
        paintBadges(window.mpCouponTenantIds);
    }
})();
} catch (e) { console.error('[mp-ui] partials/listing-card-script@1', e); }

/* ── partials/load-more (línea 67) ── */
try {
// «Ver más productos»: trae la página siguiente, anexa sus tarjetas a la
// rejilla y actualiza contador, botón y paginador con lo que trae la
// respuesta. La URL pasa a ?page=N (replaceState) para que, al volver de una
// ficha, se abra en esa tanda. Las tarjetas usan handlers delegados; lo
// demás se re-hidrata con 'mp:cards-appended'.
(function () {
    document.addEventListener('click', async function (e) {
        var btn = e.target.closest && e.target.closest('#mpMoreBtn');
        if (!btn || e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) return;
        var box  = document.getElementById('mpMore');
        var grid = document.querySelector('.mp-grid');
        if (!box || !grid || !window.fetch || !window.DOMParser) return;
        e.preventDefault();
        if (btn.classList.contains('is-loading')) return;

        var url = box.dataset.nextUrl;
        btn.classList.add('is-loading');
        btn.setAttribute('aria-busy', 'true');
        try {
            var resp = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            if (!resp.ok) throw new Error('HTTP ' + resp.status);
            var doc = new DOMParser().parseFromString(await resp.text(), 'text/html');
            var newGrid = doc.querySelector('.mp-grid');
            if (!newGrid) throw new Error('sin rejilla');

            var before = grid.children.length;
            grid.insertAdjacentHTML('beforeend', newGrid.innerHTML);
            window.dispatchEvent(new CustomEvent('mp:cards-appended', { detail: { grid: grid } }));

            // Foco en la primera tarjeta nueva (teclado / lector de pantalla),
            // sin mover la pantalla.
            var first = grid.children[before];
            var link = first && first.querySelector('a[href]');
            if (link) link.focus({ preventScroll: true });

            var pag = document.querySelector('.mp-pag'), newPag = doc.querySelector('.mp-pag');
            if (pag && newPag) pag.innerHTML = newPag.innerHTML;

            var newBox = doc.getElementById('mpMore');
            if (newBox) {
                box.dataset.nextUrl = newBox.dataset.nextUrl;
                btn.href = newBox.dataset.nextUrl;
                var c = document.getElementById('mpMoreCount'), nc = newBox.querySelector('#mpMoreCount');
                if (c && nc) c.innerHTML = nc.innerHTML;
                var bar = box.querySelector('.mp-more__bar'), nbar = newBox.querySelector('.mp-more__bar');
                if (bar && nbar) bar.innerHTML = nbar.innerHTML;
            } else {
                box.remove();
            }

            if (box.dataset.keepUrl !== '1' && window.history && history.replaceState) {
                history.replaceState(history.state, '', url);
            }
        } catch (err) {
            // Sin red o respuesta rara: navegación normal a la página siguiente.
            window.location.href = url;
            return;
        } finally {
            btn.classList.remove('is-loading');
            btn.removeAttribute('aria-busy');
        }
    });
})();
} catch (e) { console.error('[mp-ui] partials/load-more@67', e); }

/* ── partials/video-embed-script (línea 16) ── */
try {
(function () {
    if (window.mpVideoPlayer) return;

    var EMBEDS = [
        /^https:\/\/www\.youtube-nocookie\.com\/embed\/[A-Za-z0-9_-]{11}$/,
        /^https:\/\/www\.tiktok\.com\/player\/v1\/\d{8,25}$/,
        /^https:\/\/www\.instagram\.com\/reel\/[A-Za-z0-9_-]{5,40}\/embed$/
    ];

    function allowedEmbed(src) {
        for (var i = 0; i < EMBEDS.length; i++) if (EMBEDS[i].test(src)) return true;
        return false;
    }

    window.mpVideoPlayer = function (src, opts) {
        opts = opts || {};
        src = String(src || '');
        if (opts.kind === 'file') {
            if (!/^https:\/\//.test(src)) return null;
            var v = document.createElement('video');
            v.src = src;
            v.controls = true;
            v.autoplay = true;
            // Galería de la ficha: silenciado y en bucle (como una foto que
            // se mueve); el comprador sube el volumen desde los controles.
            if (opts.muted) { v.muted = true; v.setAttribute('muted', ''); }
            if (opts.loop) v.loop = true;
            v.setAttribute('playsinline', '');
            v.className = 'mp-vplayer';
            return v;
        }
        if (!allowedEmbed(src)) return null;
        // Autoplay solo donde el proveedor lo admite (YouTube); en TikTok e
        // Instagram el comprador toca play dentro del reproductor.
        if (src.indexOf('youtube-nocookie.com') !== -1) src += '?autoplay=1&playsinline=1&rel=0';
        // TikTok: sin la fila de «más videos» (otros productos) al terminar.
        else if (src.indexOf('tiktok.com/player') !== -1) src += '?rel=0&description=0&music_info=0&autoplay=1';
        var f = document.createElement('iframe');
        f.src = src;
        f.className = 'mp-vplayer';
        f.title = opts.title ? ('Video: ' + opts.title) : 'Video del producto';
        f.setAttribute('allow', 'autoplay; encrypted-media; picture-in-picture; fullscreen');
        f.setAttribute('allowfullscreen', '');
        f.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
        f.setAttribute('loading', 'eager');
        return f;
    };

    // Ficha (y ficha dentro del bottom sheet): la miniatura se cambia por el
    // reproductor en su sitio.
    document.addEventListener('click', function (e) {
        var btn = e.target.closest && e.target.closest('[data-mp-video]');
        if (!btn) return;
        e.preventDefault();
        var box = btn.closest('.mp-pvideo');
        var player = window.mpVideoPlayer(btn.getAttribute('data-mp-video'), {
            kind: btn.getAttribute('data-mp-video-kind'),
            title: btn.getAttribute('data-mp-video-title')
        });
        if (!player || !box) return;
        var stage = document.createElement('div');
        stage.className = 'mp-pvideo__stage mp-pvideo__stage--' + (btn.getAttribute('data-mp-video-orientation') === 'horizontal' ? 'horizontal' : 'vertical')
            + ' mp-pvideo__stage--' + (btn.getAttribute('data-mp-video-provider') || 'file');
        stage.appendChild(player);
        box.innerHTML = '';
        box.appendChild(stage);
        box.classList.add('is-playing');
    });
})();
} catch (e) { console.error('[mp-ui] partials/video-embed-script@16', e); }

/* ── partials/product-sheet (línea 164) ── */
try {
// Bottom sheet: click en .mp-card en mobile  fetch del HTML del detalle,
// parseamos con DOMParser, inyectamos el <main> en el sheet y
// re-ejecutamos los <script> embebidos para que galera, selector
// de variantes, agregar al carrito, etc. funcionen.
//
// Mismo patrn que usa mpMiniCart pero con HTML server-rendered en vez
// de JSON renderizado en JS. No usamos iframe  todo es nativo del DOM
// padre, sin doble carga de CSS ni overhead.
(function () {
    var sheet  = document.getElementById('mpProductSheet');
    if (!sheet) return;

    var content = document.getElementById('mpSheetContent');
    var loader  = document.getElementById('mpSheetLoader');
    var title   = document.getElementById('mpSheetTitle');
    var expand  = document.getElementById('mpSheetExpand');
    var mqMobile = window.matchMedia('(max-width: 768px)');

    function executeScripts(container) {
        var scripts = container.querySelectorAll('script');
        scripts.forEach(function (oldScript) {
            var newScript = document.createElement('script');
            Array.from(oldScript.attributes).forEach(function (attr) {
                newScript.setAttribute(attr.name, attr.value);
            });
            newScript.textContent = oldScript.textContent;
            oldScript.parentNode.replaceChild(newScript, oldScript);
        });
    }

    function showLoader() {
        loader.classList.remove('is-hidden');
        content.innerHTML = '';
    }
    function hideLoader() {
        loader.classList.add('is-hidden');
    }

    async function loadProduct(url) {
        showLoader();
        try {
            var sep = url.indexOf('?') >= 0 ? '&' : '?';
            var resp = await fetch(url + sep + 'embed=1', {
                headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (!resp.ok) throw new Error('HTTP ' + resp.status);
            var html = await resp.text();
            var doc = new DOMParser().parseFromString(html, 'text/html');
            var main = doc.querySelector('main.mp-container') || doc.querySelector('main') || doc.body;
            if (!main) throw new Error('No se encontr el contenido');
            // show.blade empuja sus estilos con push(styles) de Blade y
            // terminan en el <head> vía stack(styles), NO dentro de <main>.
            // Como solo inyectamos main.innerHTML, esos <style> (precio,
            // galería, carrusel "También te puede interesar", etc.) se perdían
            // y esas secciones salían sin CSS. Copiamos los <style> inline del
            // doc parseado al inicio del contenido. Son reglas scoped .mp-*
            // así que duplicar las que ya existen en el padre es inocuo, y al
            // estar dentro de #mpSheetContent se limpian al cerrar el sheet.
            var stylesHtml = '';
            doc.querySelectorAll('style').forEach(function (s) {
                stylesHtml += '<style>' + s.textContent + '</style>';
            });
            // Desde 2026-12-03 los estilos de la ficha van en css/mp-show.css
            // (enlazado en su <head>): se añade al documento una sola vez.
            doc.querySelectorAll('link[rel="stylesheet"]').forEach(function (l) {
                var href = l.getAttribute('href');
                if (!href || document.querySelector('link[rel="stylesheet"][href="' + href + '"]')) return;
                var n = document.createElement('link'); n.rel = 'stylesheet'; n.href = href;
                document.head.appendChild(n);
            });
            content.innerHTML = stylesHtml + main.innerHTML;
            executeScripts(content);
            hideLoader();
            content.scrollTop = 0;
        } catch (err) {
            content.innerHTML = '<div style="padding:40px 20px;text-align:center;color:#64748b">' +
                '<div style="font-size:32px;margin-bottom:10px"></div>' +
                'No se pudo cargar el producto.<br>' +
                '<a href="' + url + '" style="color:#0c7c75;text-decoration:underline">Abrir en pgina completa</a></div>';
            hideLoader();
        }
    }

    function openSheet(url, productName) {
        if (!url) return;
        title.textContent = productName || 'Producto';
        expand.href = url;
        sheet.classList.add('is-open');
        sheet.setAttribute('aria-hidden', 'false');
        document.body.classList.add('mp-sheet-open');
        loadProduct(url);
        try { history.pushState({ mpSheet: true }, '', url); } catch (e) {}
    }

    function closeSheet(skipHistory) {
        if (!sheet.classList.contains('is-open')) return;
        sheet.classList.remove('is-open');
        sheet.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('mp-sheet-open');
        setTimeout(function () { content.innerHTML = ''; }, 320);
        if (!skipHistory && history.state && history.state.mpSheet) {
            try { history.back(); } catch (e) {}
        }
    }

    sheet.addEventListener('click', function (e) {
        if (e.target.closest('[data-mpsheet-close]')) closeSheet();
    });

    window.addEventListener('popstate', function () { closeSheet(true); });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeSheet();
    });

    // Interceptar click en las cards de productos. Solo en mobile.
    // La card es <div class="mp-card" data-href="..."> (no <a>) y el
    // navigate lo hace listing-card-script via window.location.href en
    // bubble phase. Para interceptar antes:
    //   - capture: true  corremos en capture (antes de bubble)
    //   - stopImmediatePropagation  evitamos que el handler bubble del
    //     listing-card-script ejecute window.location.href
    document.addEventListener('click', function (e) {
        if (!mqMobile.matches) return;
        // «Comprar varias a la vez»: el toque elige la tarjeta, no abre nada.
        if (document.body.classList.contains('mp-bulk-mode')) return;
        var card = e.target.closest('.mp-card[data-href]');
        if (!card) return;
        if (e.target.closest('.js-shop-link, .js-alsoin-link, .mp-card-dot, .mp-card-thumb, .mp-card-fav, button, input, select')) return;
        e.preventDefault();
        e.stopImmediatePropagation();
        var href = card.dataset.href;
        var name = (card.querySelector('.mp-card-title') || {}).textContent || '';
        openSheet(href, name.trim());
    }, true);
})();
} catch (e) { console.error('[mp-ui] product-sheet', e); }
