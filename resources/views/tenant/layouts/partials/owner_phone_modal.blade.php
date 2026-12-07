{{-- Celular del responsable: obligatorio para recibir los avisos de ebaemy.
     Solo lo ve el administrador de la tienda (no el soporte de ebaemy) y no se
     cierra hasta guardar. Ver App\Http\Controllers\Tenant\OwnerPhoneController. --}}
@if(\App\Http\Controllers\Tenant\OwnerPhoneController::mustAsk())
<div id="eb-owner-phone" role="dialog" aria-modal="true" aria-labelledby="eb-op-title">
  <form class="eb-op-card" id="eb-op-form" novalidate>
    <div class="eb-op-icon" aria-hidden="true">📱</div>
    <h2 id="eb-op-title">¿A qué WhatsApp te avisamos?</h2>
    <p>Escribe el celular del responsable de la tienda. Por ahí te avisaremos si un comprobante es rechazado por SUNAT, si tu certificado está por vencer o si tienes pedidos sin atender.</p>
    <label for="eb-op-phone">Celular (WhatsApp)</label>
    <div class="eb-op-row">
      <span class="eb-op-prefix">+51</span>
      <input id="eb-op-phone" name="phone" type="tel" inputmode="numeric" autocomplete="tel-national"
             maxlength="11" placeholder="987654321" required>
    </div>
    <small class="eb-op-err" id="eb-op-err" role="alert"></small>
    <button type="submit" id="eb-op-btn">Guardar</button>
    <small class="eb-op-note">Te llegará un WhatsApp de confirmación. No lo publicamos en tu tienda.</small>
  </form>
</div>
<style>
#eb-owner-phone{position:fixed;inset:0;z-index:2147483000;background:rgba(15,23,42,.6);display:flex;align-items:center;justify-content:center;padding:16px}
#eb-owner-phone .eb-op-card{background:#fff;border-radius:16px;max-width:420px;width:100%;padding:24px 20px;box-shadow:0 20px 50px rgba(0,0,0,.3);font-family:inherit;color:#0f172a}
#eb-owner-phone .eb-op-icon{font-size:34px;line-height:1;margin-bottom:8px}
#eb-owner-phone h2{font-size:20px;font-weight:700;margin:0 0 8px}
#eb-owner-phone p{font-size:14px;color:#475569;line-height:1.5;margin:0 0 16px}
#eb-owner-phone label{font-size:13px;font-weight:600;display:block;margin-bottom:6px}
#eb-owner-phone .eb-op-row{display:flex;border:1px solid #cbd5e1;border-radius:10px;overflow:hidden}
#eb-owner-phone .eb-op-row:focus-within{border-color:#16a34a;box-shadow:0 0 0 3px rgba(22,163,74,.15)}
#eb-owner-phone .eb-op-prefix{background:#f1f5f9;padding:0 12px;display:flex;align-items:center;font-weight:600;color:#475569;font-size:16px}
#eb-owner-phone input{border:0;outline:0;padding:12px;font-size:16px;flex:1;min-width:0;min-height:48px}
#eb-owner-phone button{margin-top:14px;width:100%;min-height:48px;border:0;border-radius:10px;background:#16a34a;color:#fff;font-size:16px;font-weight:700;cursor:pointer}
#eb-owner-phone button:disabled{opacity:.6;cursor:wait}
#eb-owner-phone .eb-op-err{display:block;color:#b91c1c;font-size:13px;min-height:18px;margin-top:6px}
#eb-owner-phone .eb-op-note{display:block;color:#64748b;font-size:12px;margin-top:10px;text-align:center}
</style>
<script>
(function () {
  var form = document.getElementById('eb-op-form');
  var input = document.getElementById('eb-op-phone');
  var err = document.getElementById('eb-op-err');
  var btn = document.getElementById('eb-op-btn');
  setTimeout(function () { try { input.focus(); } catch (e) {} }, 300);
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var digits = (input.value || '').replace(/\D+/g, '');
    if (digits.length === 11 && digits.indexOf('51') === 0) digits = digits.slice(2);
    if (!/^9\d{8}$/.test(digits)) { err.textContent = 'Escribe un celular de 9 dígitos que empiece con 9.'; input.focus(); return; }
    err.textContent = '';
    btn.disabled = true; btn.textContent = 'Guardando…';
    fetch('{{ route('tenant.owner_phone.store') }}', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
      body: JSON.stringify({ phone: digits })
    }).then(function (r) { return r.json().then(function (d) { return { ok: r.ok, d: d }; }); })
      .then(function (res) {
        if (res.ok && res.d.success) {
          var card = form;
          card.innerHTML = '<div class="eb-op-icon">✅</div><h2>¡Listo!</h2><p>' + (res.d.message || 'Guardamos tu celular.') + ' Revisa tu WhatsApp.</p>';
          setTimeout(function () { var m = document.getElementById('eb-owner-phone'); if (m) m.remove(); }, 1800);
        } else {
          err.textContent = (res.d && res.d.message) || 'No se pudo guardar. Inténtalo otra vez.';
          btn.disabled = false; btn.textContent = 'Guardar';
        }
      }).catch(function () {
        err.textContent = 'Sin conexión. Inténtalo otra vez.';
        btn.disabled = false; btn.textContent = 'Guardar';
      });
  });
})();
</script>
@endif
