{{-- Distribuir catálogo: esta tienda (padre) envía sus productos a tiendas hijas (PRO 9) con el token que ellas generaron. --}}
@extends('tenant.layouts.app')

@section('content')
<div class="container-fluid py-3" id="cdPage">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap" style="gap:8px">
        <div>
            <h3 class="mb-0">Distribuir catálogo</h3>
            <small class="text-muted">Cada producto que guardas aquí se envía automáticamente a las tiendas de abajo (nombre, códigos, precio, stock, variantes y fotos).</small>
        </div>
        <button class="btn btn-primary btn-sm" onclick="cd.openForm()">+ Nueva tienda destino</button>
    </div>

    <div class="alert alert-light border small mb-3">
        <strong>¿Cómo se conecta?</strong> En la tienda destino (PRO 9) entra a <em>Tienda Virtual → Catálogo recibido</em>, crea un acceso y copia el token.
        Pégalo aquí junto con la dirección de esa tienda (ej. <code>https://kalu.devaemy.com</code>). Luego usa <strong>Enviar todo</strong> para la carga inicial.
        Esta tienda se identifica ante el destino como <code id="cdHost">…</code>. Productos activos: <strong id="cdTotal">0</strong>.
    </div>

    <div id="cdTargets"><div class="text-muted text-center py-4">Cargando…</div></div>

    {{-- registro de envíos --}}
    <div class="card mt-3" id="cdLogCard" style="display:none">
        <div class="card-header py-2 d-flex justify-content-between align-items-center flex-wrap" style="gap:6px">
            <strong>Envíos a <span id="cdLogName"></span></strong>
            <div>
                <select id="cdLogStatus" class="form-control form-control-sm d-inline-block" style="width:auto" onchange="cd.loadLogs(cd.logTarget, 1)">
                    <option value="">Todos</option><option value="sent">Enviados</option><option value="error">Con error</option><option value="pending">Pendientes</option>
                </select>
                <button class="btn btn-light btn-sm" onclick="cd.loadLogs(cd.logTarget, cd.logPage)">Actualizar</button>
                <button class="btn btn-light btn-sm" onclick="document.getElementById('cdLogCard').style.display='none'">Cerrar</button>
            </div>
        </div>
        <div class="card-body py-2 small" id="cdLogCounts"></div>
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead><tr><th>Código</th><th>Producto</th><th>Acción</th><th>Estado</th><th>Detalle</th><th>Intentos</th><th>Fecha</th><th></th></tr></thead>
                <tbody id="cdLogs"></tbody>
            </table>
        </div>
        <div class="card-footer py-2 small d-flex justify-content-between" id="cdLogPager"></div>
    </div>

    {{-- ventas avisadas por la hija --}}
    <div class="card mt-3" id="cdSalesCard" style="display:none">
        <div class="card-header py-2 d-flex justify-content-between align-items-center">
            <strong>Ventas avisadas por <span id="cdSalesName"></span></strong>
            <div><button class="btn btn-light btn-sm" onclick="cd.loadSales(cd.salesTarget, cd.salesPage)">Actualizar</button>
            <button class="btn btn-light btn-sm" onclick="document.getElementById('cdSalesCard').style.display='none'">Cerrar</button></div>
        </div>
        <div class="card-body py-2 small text-muted">Cada boleta, factura o nota de venta de la tienda hija descuenta aquí el stock con un movimiento de inventario (queda en el kardex) y el stock actualizado se le reenvía. Las anulaciones lo reingresan.</div>
        <div class="table-responsive"><table class="table table-sm mb-0">
            <thead><tr><th>Comprobante</th><th>Fecha</th><th>Tipo</th><th>Productos</th><th>Estado</th><th>Recibido</th></tr></thead>
            <tbody id="cdSales"></tbody></table></div>
        <div class="card-footer py-2 small d-flex justify-content-between" id="cdSalesPager"></div>
    </div>

    {{-- formulario --}}
    <div id="cdModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.4);z-index:1050;align-items:center;justify-content:center">
        <div class="card" style="width:min(520px,95vw)">
            <div class="card-header py-2"><strong id="cdFormTitle">Nueva tienda destino</strong></div>
            <div class="card-body">
                <input type="hidden" id="cdId">
                <label class="small mb-1">Nombre</label>
                <input id="cdName" class="form-control form-control-sm mb-2" placeholder="Ej. Kalu (Saga)">
                <label class="small mb-1">Dirección de la tienda destino</label>
                <input id="cdUrl" class="form-control form-control-sm mb-2" placeholder="https://kalu.devaemy.com">
                <label class="small mb-1">Token (lo genera la tienda destino)</label>
                <input id="cdToken" class="form-control form-control-sm mb-2" placeholder="cf_…">
                <label class="small mb-1 text-muted">IP del servidor destino (opcional, solo si el dominio aún no apunta)</label>
                <input id="cdIp" class="form-control form-control-sm mb-2" placeholder="dejar vacío normalmente">
                <label class="small mb-1">Reserva de seguridad (unidades que NO se envían, para no vender dos veces la última)</label>
                <input id="cdReserve" type="number" min="0" step="1" class="form-control form-control-sm mb-3" value="0">
                <div class="custom-control custom-checkbox mb-1"><input type="checkbox" class="custom-control-input" id="cdStock" checked><label class="custom-control-label" for="cdStock">Enviar stock</label></div>
                <div class="custom-control custom-checkbox mb-1"><input type="checkbox" class="custom-control-input" id="cdPrice" checked><label class="custom-control-label" for="cdPrice">Enviar precios</label></div>
                <div class="custom-control custom-checkbox mb-1"><input type="checkbox" class="custom-control-input" id="cdOnlyStore"><label class="custom-control-label" for="cdOnlyStore">Solo productos visibles en mi tienda online</label></div>
            </div>
            <div class="card-footer py-2 text-right">
                <button class="btn btn-light btn-sm" onclick="cd.closeForm()">Cancelar</button>
                <button class="btn btn-primary btn-sm" onclick="cd.save()">Guardar</button>
            </div>
        </div>
    </div>

    {{-- enviar uno --}}
    <div id="cdOneModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.4);z-index:1050;align-items:center;justify-content:center">
        <div class="card" style="width:min(520px,95vw)">
            <div class="card-header py-2"><strong>Enviar un producto ahora</strong></div>
            <div class="card-body">
                <input id="cdOneSearch" class="form-control form-control-sm mb-2" placeholder="Busca por código o nombre…" oninput="cd.searchItems(this.value)">
                <div id="cdOneList" class="list-group small" style="max-height:260px;overflow:auto"></div>
            </div>
            <div class="card-footer py-2 text-right"><button class="btn btn-light btn-sm" onclick="document.getElementById('cdOneModal').style.display='none'">Cerrar</button></div>
        </div>
    </div>
</div>

<script>
(function () {
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const root = document.getElementById('cdPage');
    const inflight = new Set();
    const setBusy = (on) => { root.querySelectorAll('button').forEach(b => { if (on) { if (!b.disabled) { b.dataset.wasEnabled = '1'; b.disabled = true; } } else if (b.dataset.wasEnabled) { b.disabled = false; delete b.dataset.wasEnabled; } }); root.style.cursor = on ? 'progress' : ''; };
    const api = async (url, method = 'GET', body = null) => {
        const key = method + ' ' + url;
        if (method !== 'GET' && inflight.has(key)) throw new Error('Espera, la acción anterior todavía se está ejecutando.');
        inflight.add(key); if (method !== 'GET') setBusy(true);
        try {
            const r = await fetch(url, {method, credentials: 'same-origin',
                headers: {'X-CSRF-TOKEN': csrf, 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                body: body ? JSON.stringify(body) : null});
            const j = await r.json().catch(() => ({}));
            if (!r.ok) throw new Error(j.message || (j.errors ? Object.values(j.errors).flat().join(' ') : 'Error ' + r.status));
            return j;
        } finally { inflight.delete(key); if (method !== 'GET') setBusy(false); }
    };
    // Avisos: una sola caja flotante, sin bloquear la página, sin repetir el mismo mensaje seguido
    let toastBox = document.getElementById('cfToasts');
    if (!toastBox) { toastBox = document.createElement('div'); toastBox.id = 'cfToasts'; toastBox.style.cssText = 'position:fixed;top:70px;right:16px;z-index:2000;display:flex;flex-direction:column;gap:6px;max-width:380px'; document.body.appendChild(toastBox); }
    let lastToast = {msg: '', at: 0};
    const notify = (msg, ok = true) => {
        const now = Date.now();
        if (msg === lastToast.msg && now - lastToast.at < 4000) return;
        lastToast = {msg, at: now};
        const el = document.createElement('div');
        el.className = 'alert alert-' + (ok ? 'success' : 'danger') + ' py-2 px-3 mb-0 shadow-sm';
        el.style.cssText = 'font-size:13px;cursor:pointer'; el.textContent = msg; el.onclick = () => el.remove();
        toastBox.appendChild(el); setTimeout(() => el.remove(), ok ? 4000 : 8000);
    };
    const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
    const badge = (s) => ({sent: 'success', error: 'danger', pending: 'warning'}[s] || 'secondary');
    const flag = (t, f, label) => `<label class="mr-3 mb-0"><input type="checkbox" ${t[f] ? 'checked' : ''} onchange="cd.toggle(${t.id}, '${f}', this.checked)"> ${label}</label>`;

    window.cd = {
        targets: [], logTarget: null, logPage: 1, oneTarget: null, salesTarget: null, salesPage: 1,
        async load() {
            const d = await api('/catalog-distribution/records');
            this.targets = d.targets;
            document.getElementById('cdHost').textContent = d.hostname;
            document.getElementById('cdTotal').textContent = d.total_items;
            const box = document.getElementById('cdTargets');
            if (!d.targets.length) { box.innerHTML = '<div class="card"><div class="card-body text-muted text-center py-4">Todavía no hay tiendas destino. Agrega una con el token que te dio la tienda hija.</div></div>'; return; }
            box.innerHTML = d.targets.map(t => `<div class="card mb-2">
                <div class="card-body py-2">
                    <div class="d-flex justify-content-between align-items-start flex-wrap" style="gap:8px">
                        <div>
                            <strong>${esc(t.name)}</strong> ${t.is_active ? '<span class="badge badge-success">activo</span>' : '<span class="badge badge-secondary">pausado</span>'}
                            <div class="small"><a href="${esc(t.url)}" target="_blank" rel="noopener">${esc(t.url)}</a> · token <code>${esc(t.token_hint)}</code>${t.ip_override ? ' · IP ' + esc(t.ip_override) : ''}</div>
                            <div class="small text-muted">Enviados: <strong>${t.counts.sent}</strong> · Con error: <strong class="${t.counts.error ? 'text-danger' : ''}">${t.counts.error}</strong> · Pendientes: <strong>${t.counts.pending}</strong> · Último OK: ${esc(t.last_ok_at || '—')}${t.stock_reserve ? ` · Reserva: <strong>${t.stock_reserve}</strong> u.` : ''}</div>
                            ${t.last_error ? `<div class="small text-danger">Último error: ${esc(t.last_error)}</div>` : ''}
                            <div class="small mt-1">${flag(t, 'is_active', 'Activo')}${flag(t, 'send_stock', 'Stock')}${flag(t, 'send_price', 'Precios')}${flag(t, 'only_store_items', 'Solo tienda online')}</div>
                        </div>
                        <div class="text-nowrap">
                            <button class="btn btn-light btn-sm" onclick="cd.test(${t.id})">Probar conexión</button>
                            <button class="btn btn-outline-primary btn-sm" onclick="cd.resendAll(${t.id}, false)">Enviar todo</button>
                            <button class="btn btn-light btn-sm" onclick="cd.resendAll(${t.id}, true)" ${t.counts.error ? '' : 'disabled'}>Reintentar errores</button>
                            <button class="btn btn-light btn-sm" onclick="cd.openOne(${t.id})">Enviar uno</button>
                            <button class="btn btn-light btn-sm" onclick="cd.loadLogs(${t.id}, 1)">Ver envíos</button>
                            <button class="btn btn-light btn-sm" onclick="cd.loadSales(${t.id}, 1)">Ventas avisadas</button>
                            <button class="btn btn-light btn-sm" onclick="cd.openForm(${t.id})">Editar</button>
                            <button class="btn btn-light btn-sm text-danger" onclick="cd.remove(${t.id})">Eliminar</button>
                        </div>
                    </div>
                </div></div>`).join('');
        },
        openForm(id) {
            const t = id ? this.targets.find(x => x.id === id) : null;
            document.getElementById('cdFormTitle').textContent = t ? 'Editar tienda destino' : 'Nueva tienda destino';
            document.getElementById('cdId').value = t ? t.id : '';
            document.getElementById('cdName').value = t ? t.name : '';
            document.getElementById('cdUrl').value = t ? t.url : '';
            document.getElementById('cdToken').value = ''; document.getElementById('cdToken').placeholder = t ? 'dejar vacío para conservar el actual' : 'cf_…';
            document.getElementById('cdIp').value = t ? (t.ip_override || '') : '';
            document.getElementById('cdReserve').value = t ? (t.stock_reserve || 0) : 0;
            document.getElementById('cdStock').checked = t ? t.send_stock : true;
            document.getElementById('cdPrice').checked = t ? t.send_price : true;
            document.getElementById('cdOnlyStore').checked = t ? t.only_store_items : false;
            document.getElementById('cdModal').style.display = 'flex';
        },
        closeForm() { document.getElementById('cdModal').style.display = 'none'; },
        async save() {
            const id = document.getElementById('cdId').value;
            const body = {name: document.getElementById('cdName').value.trim(), url: document.getElementById('cdUrl').value.trim(),
                token: document.getElementById('cdToken').value.trim(), ip_override: document.getElementById('cdIp').value.trim(),
                stock_reserve: Number(document.getElementById('cdReserve').value || 0),
                send_stock: document.getElementById('cdStock').checked, send_price: document.getElementById('cdPrice').checked,
                only_store_items: document.getElementById('cdOnlyStore').checked};
            try {
                if (id) { if (!body.token) delete body.token; await api('/catalog-distribution/targets/' + id, 'PUT', body); notify('Guardado'); await this.load(); this.closeForm(); return this.test(Number(id)); }
                const r = await api('/catalog-distribution/targets', 'POST', body);
                notify(r.message); this.closeForm(); await this.load(); this.test(r.data.id);
            } catch (e) { notify(e.message, false); }
        },
        async toggle(id, f, v) { try { await api('/catalog-distribution/targets/' + id, 'PUT', {[f]: v}); this.load(); } catch (e) { notify(e.message, false); this.load(); } },
        async test(id) { try { const r = await api('/catalog-distribution/targets/' + id + '/test', 'POST'); notify(r.message, r.success); this.load(); } catch (e) { notify(e.message, false); } },
        async resendAll(id, errors) {
            const t = this.targets.find(x => x.id === id);
            if (!confirm(errors ? '¿Reintentar los productos con error?' : `¿Enviar TODO el catálogo activo a ${t.name}? Se procesa en segundo plano.`)) return;
            try { const r = await api('/catalog-distribution/targets/' + id + '/resend-all', 'POST', {errors}); notify(r.message); this.load(); } catch (e) { notify(e.message, false); }
        },
        async remove(id) {
            if (!confirm('¿Eliminar esta tienda destino? Dejará de recibir productos; los ya enviados se conservan allá.')) return;
            try { const r = await api('/catalog-distribution/targets/' + id, 'DELETE'); notify(r.message); this.load(); } catch (e) { notify(e.message, false); }
        },
        openOne(id) { this.oneTarget = id; document.getElementById('cdOneList').innerHTML = ''; document.getElementById('cdOneSearch').value = ''; document.getElementById('cdOneModal').style.display = 'flex'; document.getElementById('cdOneSearch').focus(); this.searchItems(''); },
        async searchItems(q) {
            try { const items = await api('/catalog-distribution/search-items?q=' + encodeURIComponent(q));
                document.getElementById('cdOneList').innerHTML = items.map(i => `<button type="button" class="list-group-item list-group-item-action py-1" onclick="cd.sendOne(${i.id})">${esc(i.label)}</button>`).join('') || '<div class="text-muted p-2">Sin resultados</div>';
            } catch (e) { notify(e.message, false); }
        },
        async sendOne(itemId) {
            try { const r = await api('/catalog-distribution/targets/' + this.oneTarget + '/send-one', 'POST', {item_id: itemId}); notify(r.message, r.success); this.load(); if (this.logTarget === this.oneTarget) this.loadLogs(this.logTarget, this.logPage); }
            catch (e) { notify(e.message, false); }
        },
        async loadSales(id, page) {
            this.salesTarget = id; this.salesPage = page;
            const t = this.targets.find(x => x.id === id);
            try {
                const d = await api(`/catalog-distribution/targets/${id}/sales?page=${page}`);
                document.getElementById('cdSalesName').textContent = t ? t.name : '';
                document.getElementById('cdSales').innerHTML = d.data.length ? d.data.map(s => `<tr>
                    <td><code>${esc(s.reference)}</code></td><td class="small">${esc(s.date || '—')}</td>
                    <td>${s.direction === 'reversal' ? '<span class="badge badge-info">anulación</span>' : '<span class="badge badge-light">venta</span>'}</td>
                    <td class="small">${esc(s.lines)}</td><td><span class="badge badge-${({applied: 'success', partial: 'warning', error: 'danger'}[s.status] || 'secondary')}">${esc(s.status)}</span> <small class="text-muted">${esc(s.message || '')}</small></td>
                    <td class="small">${esc(s.received_at)}</td></tr>`).join('') : '<tr><td colspan="6" class="text-muted text-center py-3">Sin ventas avisadas todavía.</td></tr>';
                document.getElementById('cdSalesPager').innerHTML = `<span>${d.total} aviso(s)</span><span>
                    <button class="btn btn-light btn-sm" ${d.page <= 1 ? 'disabled' : ''} onclick="cd.loadSales(${id}, ${d.page - 1})">‹</button> ${d.page} / ${d.last_page}
                    <button class="btn btn-light btn-sm" ${d.page >= d.last_page ? 'disabled' : ''} onclick="cd.loadSales(${id}, ${d.page + 1})">›</button></span>`;
                document.getElementById('cdSalesCard').style.display = 'block';
            } catch (e) { notify(e.message, false); }
        },
        async loadLogs(id, page) {
            this.logTarget = id; this.logPage = page;
            const t = this.targets.find(x => x.id === id);
            const st = document.getElementById('cdLogStatus').value;
            try {
                const d = await api(`/catalog-distribution/targets/${id}/logs?page=${page}&status=${st}`);
                document.getElementById('cdLogName').textContent = t ? t.name : '';
                document.getElementById('cdLogCounts').innerHTML = `Enviados <span class="badge badge-success">${d.counts.sent}</span> · Con error <span class="badge badge-danger">${d.counts.error}</span> · Pendientes <span class="badge badge-warning">${d.counts.pending}</span>`;
                document.getElementById('cdLogs').innerHTML = d.data.length ? d.data.map(l => `<tr>
                    <td><code>${esc(l.internal_id || '—')}</code></td><td>${esc(l.item_name || ('#' + l.item_id))}</td><td class="small">${esc(l.action || '')}</td>
                    <td><span class="badge badge-${badge(l.status)}">${esc(l.status)}</span>${l.http_status ? ` <small class="text-muted">${l.http_status}</small>` : ''}</td>
                    <td class="small" style="max-width:360px">${esc(l.message || '')}</td><td>${l.attempts}</td><td class="small">${esc(l.updated_at)}</td>
                    <td>${l.action !== 'delete' ? `<button class="btn btn-light btn-sm" onclick="cd.oneTarget=${id}; cd.sendOne(${l.item_id})">Reenviar</button>` : ''}</td></tr>`).join('')
                    : '<tr><td colspan="8" class="text-muted text-center py-3">Sin envíos todavía.</td></tr>';
                document.getElementById('cdLogPager').innerHTML = `<span>${d.total} registro(s)</span><span>
                    <button class="btn btn-light btn-sm" ${d.page <= 1 ? 'disabled' : ''} onclick="cd.loadLogs(${id}, ${d.page - 1})">‹</button> ${d.page} / ${d.last_page}
                    <button class="btn btn-light btn-sm" ${d.page >= d.last_page ? 'disabled' : ''} onclick="cd.loadLogs(${id}, ${d.page + 1})">›</button></span>`;
                document.getElementById('cdLogCard').style.display = 'block';
            } catch (e) { notify(e.message, false); }
        },
    };
    cd.load().catch(e => notify(e.message, false));
})();
</script>
@endsection
