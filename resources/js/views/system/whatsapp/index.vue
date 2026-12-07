<template>
  <div>
    <div class="d-flex justify-content-between align-items-center mb-3">
      <h3 class="mb-0">💬 WhatsApp — SuperAdmin</h3>
      <span class="badge" :class="configured ? 'bg-success' : 'bg-secondary'">
        {{ configured ? 'Enviando por ' + labelOf(active) : 'Sin configurar' }}
      </span>
    </div>

    <p class="text-muted small mb-4">
      El número de la plataforma: avisos a tus tiendas, a los compradores del marketplace,
      campañas y órdenes de pago. Elige cómo se envía.
      <span v-if="active !== 'none'"> Ahora sale por <b>{{ labelOf(active) }}</b>.</span>
    </p>

    <!-- Stats -->
    <div class="row g-2 mb-4">
      <div class="col-md-4">
        <div class="card border-0 shadow-sm"><div class="card-body py-2">
          <div class="text-muted small">Enviados hoy</div>
          <div class="h4 mb-0 text-success">{{ stats.today_sent || 0 }}</div>
        </div></div>
      </div>
      <div class="col-md-4">
        <div class="card border-0 shadow-sm"><div class="card-body py-2">
          <div class="text-muted small">Fallidos hoy</div>
          <div class="h4 mb-0 text-danger">{{ stats.today_failed || 0 }}</div>
        </div></div>
      </div>
      <div class="col-md-4">
        <div class="card border-0 shadow-sm"><div class="card-body py-2">
          <div class="text-muted small">Total histórico</div>
          <div class="h4 mb-0">{{ stats.total || 0 }}</div>
        </div></div>
      </div>
    </div>

    <!-- Tabs -->
    <ul class="nav nav-tabs mb-3">
      <li class="nav-item">
        <a class="nav-link" :class="{ active: tab === 'settings' }" @click.prevent="tab = 'settings'" href="#">
          ⚙️ Configuración
        </a>
      </li>
      <li class="nav-item">
        <a class="nav-link" :class="{ active: tab === 'notify' }" @click.prevent="tab = 'notify'" href="#">
          📤 Notificar a tenant
        </a>
      </li>
      <li class="nav-item">
        <a class="nav-link" :class="{ active: tab === 'logs' }" @click.prevent="tab = 'logs'" href="#" @click="loadLogs">
          📋 Historial
        </a>
      </li>
    </ul>

    <!-- TAB: Settings -->
    <div v-if="tab === 'settings'" class="card border-0 shadow-sm">
      <div class="card-body">
        <h5 class="mb-1">¿Cómo se envía?</h5>
        <p class="text-muted small mb-3">Todas las opciones son opcionales. Elige una o deja «Automático» para usar la primera que esté lista.</p>

        <div class="wa-opts mb-4">
          <label v-for="o in options" :key="o.key" class="wa-opt"
            :class="{ 'is-on': chosen === o.key, 'is-off': o.disabled }">
            <input type="radio" class="form-check-input" :value="o.key" v-model="chosen" :disabled="o.disabled" />
            <span class="wa-opt__body">
              <span class="wa-opt__title">
                {{ o.title }}
                <span v-if="o.ready" class="badge bg-success">Listo</span>
                <span v-else-if="o.disabled" class="badge bg-secondary">No disponible</span>
                <span v-else-if="o.key !== 'auto' && o.key !== 'none'" class="badge bg-warning text-dark">Falta configurar</span>
              </span>
              <span class="wa-opt__desc">{{ o.desc }}</span>
            </span>
          </label>
        </div>

        <!-- QR: número de la plataforma -->
        <div v-if="chosen === 'qr' || chosen === 'auto'" class="wa-box mb-4">
          <h6 class="fw-bold mb-2">WhatsApp por QR</h6>
          <div v-if="qr.estado && !qr.estado.available" class="text-muted small">
            El servidor no tiene Evolution API configurado, así que esta opción no está disponible.
          </div>
          <template v-else-if="qr.estado">
            <div v-if="qr.estado.connected" class="wa-ok">
              <div>
                <b>✓ Conectado</b>
                <span v-if="qr.estado.phone"> · +{{ qr.estado.phone }}</span>
                <span v-if="qr.estado.name"> · {{ qr.estado.name }}</span>
              </div>
              <button class="btn btn-outline-danger btn-sm" :disabled="qr.trabajando" @click="qrDesconectar">Desconectar</button>
            </div>
            <div v-else-if="qr.imagen" class="wa-scan">
              <img :src="qr.imagen" alt="Código QR para vincular el WhatsApp de la plataforma" />
              <ol>
                <li>Abre WhatsApp en el celular del número de la plataforma.</li>
                <li>Toca <b>⋮</b> o <b>Configuración</b> → <b>Dispositivos vinculados</b> → <b>Vincular un dispositivo</b>.</li>
                <li>Apunta la cámara a este código. Se renueva solo.</li>
              </ol>
              <button class="btn btn-light btn-sm" @click="qrCancelar">Cancelar</button>
            </div>
            <div v-else class="d-flex align-items-center gap-2 flex-wrap">
              <button class="btn btn-success btn-sm" :disabled="qr.trabajando" @click="qrConectar">
                {{ qr.trabajando ? 'Generando…' : 'Conectar con QR' }}
              </button>
              <small class="text-muted">Usa un número dedicado a ebaemy. Si se desvincula del celular, los avisos dejan de salir.</small>
            </div>
            <p v-if="qr.error" class="text-danger small mt-2 mb-0">{{ qr.error }}</p>
          </template>
          <div v-else class="text-muted small">Consultando…</div>
        </div>

        <!-- Gateway QR (Pro 8) y Evolution externo: comparten URL y token -->
        <div v-if="chosen === 'qr_api' || chosen === 'evolution'" class="wa-box mb-4">
          <h6 class="fw-bold mb-3">{{ chosen === 'qr_api' ? 'Gateway QR (Pro 8)' : 'Evolution API externo' }}</h6>
          <div class="mb-3">
            <label class="form-label fw-bold">URL</label>
            <input type="text" class="form-control" v-model="config.qr_api_url"
              :placeholder="chosen === 'qr_api' ? 'https://wa.midominio.com' : 'https://evolution.midominio.com'" />
            <small class="text-muted" v-if="chosen === 'qr_api'">Se envía a <code>{url}/api/message/send-text</code> con token Bearer, igual que el Pro 8.</small>
            <small class="text-muted" v-else>Se envía a <code>{url}/message/sendText/{instancia}</code> con el header <code>apikey</code>.</small>
          </div>
          <div class="mb-3">
            <label class="form-label fw-bold">{{ chosen === 'qr_api' ? 'Token' : 'API key' }}</label>
            <input type="password" class="form-control" v-model="config.qr_api_token" autocomplete="new-password"
              :placeholder="config.has_token ? '•••••••••• (guardado)' : 'Pega aquí el token'" />
            <small class="text-muted">Déjalo vacío para conservar el actual.</small>
          </div>
          <div class="mb-0" v-if="chosen === 'evolution'">
            <label class="form-label fw-bold">Instancia</label>
            <input type="text" class="form-control" v-model="config.qr_api_instance" placeholder="ebaemy-admin" />
            <small class="text-muted">Nombre de la instancia ya vinculada en ese Evolution.</small>
          </div>
        </div>

        <!-- Meta Cloud -->
        <div v-if="chosen === 'meta_cloud'" class="wa-box mb-4">
          <h6 class="fw-bold mb-3">Meta Cloud API</h6>
          <div class="mb-3">
            <label class="form-label fw-bold">Token de acceso permanente</label>
            <input type="password" class="form-control" v-model="config.whatsapp_meta_token" autocomplete="new-password"
              :placeholder="config.has_meta_token ? '•••••••••• (guardado)' : 'EAAG…'" />
            <small class="text-muted">Déjalo vacío para conservar el actual.</small>
          </div>
          <div class="mb-2">
            <label class="form-label fw-bold">Phone number ID</label>
            <input type="text" class="form-control" v-model="config.whatsapp_meta_phone_id" placeholder="1234567890" />
          </div>
          <small class="text-muted">
            Meta solo entrega texto libre si la persona escribió en las últimas 24 horas.
            Fuera de esa ventana exige plantillas aprobadas.
          </small>
        </div>

        <div class="mb-3">
          <label class="form-label fw-bold">Mensaje de órdenes de pago</label>
          <textarea class="form-control" rows="3" v-model="config.qr_api_msg"
            placeholder="Hola @variable_nombre, tu plan @variable_plan vence el @variable_fecha_vencimiento…"></textarea>
          <small class="text-muted">Variables: @variable_nombre, @variable_plan, @variable_precios, @variable_fecha_vencimiento.</small>
        </div>

        <button class="btn btn-primary" @click="saveSettings" :disabled="saving">
          {{ saving ? 'Guardando...' : 'Guardar' }}
        </button>

        <hr class="my-4" />

        <h5 class="mb-3">Probar envío</h5>
        <div class="row g-2">
          <div class="col-12 col-md-4">
            <input type="tel" class="form-control" v-model="testForm.phone" placeholder="51999999999" />
          </div>
          <div class="col-12 col-md-6">
            <input type="text" class="form-control" v-model="testForm.message" placeholder="Mensaje de prueba" />
          </div>
          <div class="col-12 col-md-2">
            <button class="btn btn-success w-100" @click="sendTest" :disabled="testing || !testForm.phone">
              {{ testing ? '...' : 'Enviar' }}
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- TAB: Notificar tenant -->
    <div v-if="tab === 'notify'" class="card border-0 shadow-sm">
      <div class="card-body">
        <h5 class="mb-3">Enviar mensaje a un tenant</h5>

        <div class="mb-3">
          <label class="form-label fw-bold">Tenant</label>
          <select class="form-select" v-model="notifyForm.hostname_id" @change="onTenantSelect">
            <option :value="null">— Selecciona un tenant —</option>
            <option v-for="t in tenants" :key="t.id" :value="t.id">
              {{ t.fqdn }}{{ t.client_name ? ' (' + t.client_name + ')' : '' }}{{ t.client_phone ? '' : ' · sin WhatsApp' }}
            </option>
          </select>
        </div>

        <div class="mb-3">
          <label class="form-label fw-bold">Teléfono destino</label>
          <input type="text" class="form-control" v-model="notifyForm.phone" placeholder="51999999999" />
          <small class="text-muted">Se rellena con el WhatsApp de la tienda. Si queda vacío, la tienda no tiene uno registrado.</small>
        </div>

        <div class="mb-3">
          <label class="form-label fw-bold">Mensaje</label>
          <textarea class="form-control" rows="4" v-model="notifyForm.message"
            placeholder="Hola, te escribimos desde EBAEMY..."></textarea>
        </div>

        <button class="btn btn-primary" @click="sendNotify" :disabled="notifying || !notifyForm.hostname_id">
          {{ notifying ? 'Enviando...' : 'Enviar notificación' }}
        </button>
      </div>
    </div>

    <!-- TAB: Logs -->
    <div v-if="tab === 'logs'" class="card border-0 shadow-sm">
      <div class="card-body">
        <h5 class="mb-3">Últimos 100 envíos</h5>
        <div class="table-responsive">
          <table class="table table-sm">
            <thead>
              <tr>
                <th>Fecha</th>
                <th>Tenant</th>
                <th>Teléfono</th>
                <th>Mensaje</th>
                <th>Estado</th>
                <th>Origen</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="!logs.length">
                <td colspan="6" class="text-center text-muted py-3">Sin envíos aún</td>
              </tr>
              <tr v-for="log in logs" :key="log.id">
                <td><small>{{ formatDate(log.created_at) }}</small></td>
                <td><small>{{ log.tenant_hostname_id || '—' }}</small></td>
                <td><code>{{ log.recipient_phone }}</code></td>
                <td><small>{{ truncate(log.message, 60) }}</small></td>
                <td>
                  <span class="badge"
                    :class="log.status === 'sent' ? 'bg-success' : log.status === 'failed' ? 'bg-danger' : 'bg-secondary'">
                    {{ log.status }}
                  </span>
                </td>
                <td><small class="text-muted">{{ log.source }}</small></td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</template>

<script>
export default {
  data() {
    return {
      tab: 'settings',
      configured: false,
      active: 'none',
      chosen: 'auto',
      drivers: [],
      config: {
        qr_api_url: '',
        qr_api_token: '',
        qr_api_instance: '',
        qr_api_msg: '',
        has_token: false,
        whatsapp_meta_token: '',
        whatsapp_meta_phone_id: '',
        has_meta_token: false,
      },
      qr: { estado: null, imagen: null, trabajando: false, error: null, timer: null, vueltas: 0 },
      stats: {},
      tenants: [],
      logs: [],
      testForm: { phone: '', message: 'Mensaje de prueba desde EBAEMY SuperAdmin' },
      notifyForm: { hostname_id: null, phone: '', message: '' },
      saving: false,
      testing: false,
      notifying: false,
    };
  },
  computed: {
    options() {
      const d = (k) => this.drivers.find((x) => x.key === k) || {};
      return [
        { key: 'auto', title: 'Automático', desc: 'Usa la primera opción lista: QR, Evolution externo, gateway Pro 8, Meta.', ready: this.configured && this.chosen === 'auto' },
        { key: 'qr', title: 'WhatsApp por QR', desc: 'Escaneas un QR con el celular de la plataforma, como en las tiendas (Pro 9). Usa el Evolution del servidor.', ready: d('qr').ready, disabled: d('qr').available === false },
        { key: 'qr_api', title: 'Gateway QR (Pro 8)', desc: 'Un servidor de WhatsApp-Web externo con URL y token, como el Pro 8.', ready: d('qr_api').ready },
        { key: 'evolution', title: 'Evolution API externo', desc: 'Otro Evolution con una instancia ya vinculada: URL, API key e instancia.', ready: d('evolution').ready },
        { key: 'meta_cloud', title: 'Meta Cloud API', desc: 'La API oficial de WhatsApp Business. Requiere app de Meta y plantillas.', ready: d('meta_cloud').ready },
        { key: 'none', title: 'Desactivado', desc: 'No se envía nada por WhatsApp desde la plataforma.', ready: false },
      ];
    },
  },
  created() {
    this.loadData();
    this.loadTenants();
    this.qrCargar();
  },
  beforeDestroy() {
    clearTimeout(this.qr.timer);
  },
  methods: {
    labelOf(key) {
      const d = this.drivers.find((x) => x.key === key);
      return d ? d.label : key;
    },
    qrCargar() {
      return this.$http.get('/admin/whatsapp/qr').then((r) => {
        this.qr.estado = r.data || null;
        if (this.qr.estado && this.qr.estado.connected) {
          if (this.qr.imagen) this.loadData();
          this.qr.imagen = null;
        }
      }).catch(() => { this.qr.estado = { available: false }; });
    },
    qrConectar() {
      this.qr.trabajando = true;
      this.qr.error = null;
      this.$http.post('/admin/whatsapp/qr/conectar').then((r) => {
        this.qr.imagen = r.data.qr || null;
        if (!this.qr.imagen) this.qr.error = 'El servidor no devolvió el QR. Inténtalo otra vez en unos segundos.';
        this.qr.vueltas = 0;
        this.qrVigilar();
      }).catch((e) => {
        this.qr.error = (e.response && e.response.data && e.response.data.message) || 'No se pudo iniciar la conexión.';
      }).then(() => { this.qr.trabajando = false; });
    },
    // Cada 3 s: ¿ya escaneó? Cada 30 s se pide un QR nuevo (caduca).
    qrVigilar() {
      clearTimeout(this.qr.timer);
      this.qr.timer = setTimeout(() => {
        this.qr.vueltas++;
        this.qrCargar().then(() => {
          if (!this.qr.imagen || (this.qr.estado && this.qr.estado.connected)) return;
          if (this.qr.vueltas % 10 === 0) {
            this.$http.get('/admin/whatsapp/qr/codigo').then((r) => { if (r.data.qr) this.qr.imagen = r.data.qr; }).catch(() => {});
          }
          if (this.qr.vueltas < 200) this.qrVigilar();
          else { this.qr.imagen = null; this.qr.error = 'El código venció. Pulsa «Conectar con QR» otra vez.'; }
        });
      }, 3000);
    },
    qrCancelar() {
      clearTimeout(this.qr.timer);
      this.qr.imagen = null;
    },
    qrDesconectar() {
      if (!window.confirm('Los avisos de la plataforma dejarán de salir por este número. ¿Desconectar?')) return;
      this.qr.trabajando = true;
      this.$http.post('/admin/whatsapp/qr/desconectar')
        .then(() => this.qrCargar())
        .then(() => this.loadData())
        .catch(() => {})
        .then(() => { this.qr.trabajando = false; });
    },
    async loadData() {
      try {
        const { data } = await this.$http.get('/admin/whatsapp/data');
        this.configured = data.configured;
        this.active = data.active || 'none';
        this.chosen = data.chosen || 'auto';
        this.drivers = data.drivers || [];
        this.config = { ...this.config, ...data.config, qr_api_token: '', whatsapp_meta_token: '' };
        this.stats = data.stats;
      } catch (e) {
        console.error(e);
      }
    },
    async loadTenants() {
      try {
        const { data } = await this.$http.get('/admin/whatsapp/tenants');
        this.tenants = data;
      } catch (e) {
        console.error(e);
      }
    },
    async loadLogs() {
      try {
        const { data } = await this.$http.get('/admin/whatsapp/logs');
        this.logs = data;
      } catch (e) {
        console.error(e);
      }
    },
    async saveSettings() {
      this.saving = true;
      try {
        const payload = {
          whatsapp_driver: this.chosen,
          qr_api_url: this.config.qr_api_url || null,
          qr_api_instance: this.config.qr_api_instance || null,
          qr_api_msg: this.config.qr_api_msg,
          whatsapp_meta_phone_id: this.config.whatsapp_meta_phone_id || null,
        };
        if (this.config.qr_api_token) payload.qr_api_token = this.config.qr_api_token;
        if (this.config.whatsapp_meta_token) payload.whatsapp_meta_token = this.config.whatsapp_meta_token;
        const { data } = await this.$http.put('/admin/whatsapp/settings', payload);
        this.$message({ message: data.message, type: data.success ? 'success' : 'error' });
        this.loadData();
      } catch (e) {
        const errs = e.response && e.response.data && e.response.data.errors;
        const first = errs ? Object.values(errs)[0][0] : null;
        this.$message({ message: first || 'Error al guardar', type: 'error' });
      } finally {
        this.saving = false;
      }
    },
    async sendTest() {
      this.testing = true;
      try {
        const { data } = await this.$http.post('/admin/whatsapp/test', this.testForm);
        this.$message({ message: data.message, type: data.success ? 'success' : 'error' });
        this.loadData();
      } catch (e) {
        this.$message({ message: (e.response && e.response.data && e.response.data.message) || 'Error en envío de prueba', type: 'error' });
      } finally {
        this.testing = false;
      }
    },
    async sendNotify() {
      this.notifying = true;
      try {
        const { data } = await this.$http.post('/admin/whatsapp/notify-tenant', this.notifyForm);
        this.$message({ message: data.message, type: data.success ? 'success' : 'error' });
        if (data.success) {
          this.notifyForm.message = '';
        }
        this.loadData();
      } catch (e) {
        const msg = e.response?.data?.message || 'Error al notificar';
        this.$message({ message: msg, type: 'error' });
      } finally {
        this.notifying = false;
      }
    },
    onTenantSelect() {
      const t = this.tenants.find((x) => x.id === this.notifyForm.hostname_id);
      this.notifyForm.phone = (t && t.client_phone) || '';
    },
    formatDate(iso) {
      if (!iso) return '—';
      try { return new Date(iso).toLocaleString('es-PE'); } catch { return iso; }
    },
    truncate(s, n) {
      if (!s) return '';
      return s.length > n ? s.substring(0, n) + '...' : s;
    },
  },
};
</script>

<style scoped>
.wa-opts { display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 10px; }
.wa-opt { display: flex; gap: 10px; align-items: flex-start; border: 1px solid #e2e8f0; border-radius: 10px;
  padding: 12px 14px; cursor: pointer; background: #fff; transition: border-color .15s, background .15s; margin: 0; }
.wa-opt.is-on { border-color: #16a34a; background: #f0fdf4; }
.wa-opt.is-off { opacity: .55; cursor: not-allowed; }
.wa-opt .form-check-input { margin-top: 3px; flex: 0 0 auto; }
.wa-opt__body { display: flex; flex-direction: column; gap: 4px; min-width: 0; }
.wa-opt__title { font-weight: 600; display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
.wa-opt__title .badge { font-size: 10.5px; font-weight: 600; }
.wa-opt__desc { font-size: 12.5px; color: #64748b; line-height: 1.4; }
.wa-box { border: 1px solid #e2e8f0; border-radius: 10px; padding: 14px 16px; background: #f8fafc; }
.wa-ok { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap;
  background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; border-radius: 8px; padding: 12px 14px; }
.wa-scan { display: flex; gap: 18px; align-items: flex-start; flex-wrap: wrap; }
.wa-scan img { width: 240px; height: 240px; border: 1px solid #e2e8f0; border-radius: 8px; background: #fff; }
.wa-scan ol { flex: 1 1 220px; margin: 0; padding-left: 18px; font-size: 13px; line-height: 1.6; color: #334155; }
.nav-tabs { flex-wrap: nowrap; overflow-x: auto; }
.nav-tabs .nav-link { white-space: nowrap; }
@media (max-width: 576px) { .wa-scan img { width: 100%; height: auto; max-width: 280px; } }
</style>
