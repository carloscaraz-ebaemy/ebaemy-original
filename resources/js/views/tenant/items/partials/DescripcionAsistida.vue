<template>
    <div class="da">
        <!-- Estado del texto: cuánto hay y si alcanza para Google -->
        <div class="da__estado" :class="{'da__estado--corto': corto}">
            <template v-if="corto">
                <strong>Sin descripción, Google casi nunca muestra este producto.</strong>
                Escribe 2 a 4 frases: qué es, material, medidas, para qué sirve.
                <span class="da__n">{{ largo }} de 120 caracteres mínimos</span>
            </template>
            <template v-else>
                Descripción completa ({{ largo }} caracteres).
            </template>
        </div>

        <!-- Borrador con IA -->
        <div v-if="!borrador" class="da__acciones">
            <el-button size="mini"
                       :type="corto ? 'primary' : 'default'"
                       :loading="cargando"
                       :disabled="!form.description || cargando"
                       @click="pedir(false)">
                {{ cargando ? 'Redactando…' : (corto ? 'Redactar un borrador por mí' : 'Proponer otra redacción') }}
            </el-button>
            <span v-if="!form.description" class="da__hint">Escribe primero el nombre del producto.</span>
            <span v-else class="da__hint">Se arma con el nombre, la categoría, la marca y los atributos que cargaste. Tú lo revisas antes de usarlo.</span>
        </div>
        <div v-if="error" class="da__error">{{ error }}</div>

        <div v-if="borrador" class="da__borrador">
            <div class="da__borrador-titulo">Borrador propuesto. Revisa medidas y materiales antes de usarlo.</div>
            <div class="da__borrador-texto" v-html="borrador.html"></div>
            <div class="da__borrador-botones">
                <el-button size="mini" type="primary" @click="usar">Usar este texto</el-button>
                <el-button size="mini" :loading="cargando" @click="pedir(true)">Otra versión</el-button>
                <el-button size="mini" type="text" @click="borrador = null">Descartar</el-button>
            </div>
        </div>
    </div>
</template>

<script>
/**
 * Aviso + borrador de «Descripción del producto».
 *
 * - Cuenta el texto plano de `form.mp_notes` (o `form.name` si mp_notes está
 *   vacío, que es el mismo respaldo que usa el sync del marketplace) y avisa
 *   cuando hay menos de 120 caracteres: esas fichas Google las deja en
 *   «rastreada, sin indexar».
 * - «Redactar un borrador» pide a /items/describe-draft un texto hecho con los
 *   datos ya cargados. No se guarda nada hasta que el vendedor pulsa «Usar
 *   este texto», que emite `usar` con el HTML para el CKEditor.
 *
 * Se usa igual en items/form.vue e items_ecommerce/form.vue.
 */
export default {
    name: 'DescripcionAsistida',
    props: {
        form: { type: Object, required: true },
        // Lista de nombres de variante, si el formulario la tiene a mano.
        variantes: { type: Array, default: () => [] },
    },
    data() {
        return { cargando: false, borrador: null, error: null }
    },
    computed: {
        textoPlano() {
            const html = (this.form.mp_notes || '').toString()
            const div = document.createElement('div')
            div.innerHTML = html
            let t = (div.textContent || '').replace(/ /g, ' ').replace(/\s+/g, ' ').trim()
            if (t === '') {
                const legacy = (this.form.name || '').toString().trim()
                const titulo = (this.form.description || '').toString().trim()
                if (legacy && legacy.toLowerCase() !== titulo.toLowerCase()) t = legacy
            }
            return t
        },
        largo() { return this.textoPlano.length },
        corto() { return this.largo < 120 },
    },
    methods: {
        pedir(fresh) {
            if (this.cargando) return
            this.cargando = true
            this.error = null
            const atributos = (this.form.attributes || [])
                .map(a => {
                    const v = (a.value || '').toString().trim()
                    const d = (a.description || '').toString().trim()
                    return v ? (d ? `${d}: ${v}` : v) : ''
                })
                .filter(Boolean)
            this.$http.post('/items/describe-draft', {
                title: this.form.description,
                short_text: this.form.name,
                current_text: this.form.mp_notes,
                model: this.form.model,
                category_id: this.form.category_id,
                brand_id: this.form.brand_id,
                marketplace_category_id: this.form.marketplace_category_id,
                attributes: atributos,
                variants: this.variantes,
                fresh: !!fresh,
            }).then(res => {
                this.borrador = res.data
            }).catch(err => {
                const d = err && err.response && err.response.data
                this.error = (d && (d.error || d.message)) || 'No se pudo redactar el borrador. Inténtalo de nuevo.'
            }).finally(() => { this.cargando = false })
        },
        usar() {
            if (!this.borrador) return
            this.$emit('usar', this.borrador.html)
            this.borrador = null
            this.$message({ type: 'success', message: 'Texto colocado en la descripción. Revísalo y guarda el producto.' })
        },
    },
}
</script>

<style scoped>
.da { margin-top: 8px; display: flex; flex-direction: column; gap: 8px; }
.da__estado { font-size: 12px; color: #6b7280; }
.da__estado--corto { color: #92400e; background: #fffbeb; border: 1px solid #fcd34d; border-radius: 8px; padding: 8px 10px; }
.da__estado--corto strong { color: #78350f; display: block; }
.da__n { display: block; margin-top: 2px; font-size: 11px; opacity: .8; }
.da__acciones { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.da__hint { font-size: 11px; color: #9ca3af; }
.da__error { font-size: 12px; color: #b91c1c; }
.da__borrador { border: 1px solid #a7f3d0; background: #ecfdf5; border-radius: 8px; padding: 10px 12px; }
.da__borrador-titulo { font-size: 12px; font-weight: 600; color: #065f46; margin-bottom: 6px; }
.da__borrador-texto { font-size: 13px; color: #111827; line-height: 1.5; }
.da__borrador-texto >>> p { margin: 0 0 6px; }
.da__borrador-botones { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
</style>
