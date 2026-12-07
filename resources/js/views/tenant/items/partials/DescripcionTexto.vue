<template>
    <div class="dtx">
        <el-input v-model="texto"
                  type="textarea"
                  :autosize="{ minRows: 6, maxRows: 24 }"
                  :placeholder="placeholder"
                  @input="emitir"></el-input>
        <div class="dtx__ayuda">
            Escribe normal: un <strong>Enter</strong> baja de línea y una <strong>línea en blanco</strong> separa párrafos.
            Para una lista, empieza cada línea con <strong>-</strong> o <strong>•</strong>.
        </div>
    </div>
</template>

<script>
// Única «Descripción» del producto (items.mp_notes). Se edita como texto
// plano en un textarea —espacios, puntos, saltos de línea y viñetas— y se
// guarda como HTML simple (<p>, <br>, <ul><li>) porque eso es lo que pintan
// la tienda online, el marketplace y el sync. Al abrir un producto con HTML
// viejo (del editor enriquecido) se convierte a texto legible.

const escapar = t => t.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
const VINETA = /^\s*(?:[-*•·]|\d+[.)])\s+/

export function textoAHtml(texto) {
    const limpio = (texto || '').replace(/\r\n?/g, '\n').replace(/\s+$/, '')
    if (limpio.trim() === '') return ''
    return limpio.split(/\n\s*\n/).map(bloque => {
        // Dentro de un párrafo, las líneas seguidas con viñeta forman una lista
        // («Incluye:» + «- Maceta» + «- Tierra» → <p>Incluye:</p><ul>…</ul>).
        const lineas = bloque.split('\n').filter(l => l.trim() !== '')
        const partes = []
        for (const l of lineas) {
            const esVineta = VINETA.test(l)
            const ultima = partes[partes.length - 1]
            if (ultima && ultima.lista === esVineta) ultima.lineas.push(l)
            else partes.push({ lista: esVineta, lineas: [l] })
        }
        return partes.map(p => p.lista
            ? '<ul>' + p.lineas.map(l => `<li>${escapar(l.replace(VINETA, ''))}</li>`).join('') + '</ul>'
            : `<p>${p.lineas.map(escapar).join('<br>')}</p>`).join('')
    }).join('')
}

export function htmlATexto(html) {
    if (!html) return ''
    let s = String(html)
    if (!/<[a-z][\s\S]*>/i.test(s)) return s // ya era texto plano
    s = s.replace(/\r?\n/g, ' ')
        .replace(/<\/p>\s*(?=<(ul|ol)[\s>])/gi, '') // «Incluye:» pegado a su lista
        .replace(/<br\s*\/?>/gi, '\n')
        .replace(/<li[^>]*>/gi, '\n• ')
        .replace(/<\/(p|div|h[1-6]|ul|ol|blockquote|tr)>/gi, '\n\n')
        .replace(/<[^>]+>/g, '')
    const tmp = document.createElement('textarea')
    tmp.innerHTML = s // decodifica &nbsp; &amp; &oacute; …
    return tmp.value
        .replace(/ /g, ' ')
        .replace(/[ \t]+\n/g, '\n')
        .replace(/\n• /g, '\n• ')
        .replace(/\n{3,}/g, '\n\n')
        .replace(/^\n+|\n+$/g, '')
}

export default {
    name: 'DescripcionTexto',
    props: {
        value: { type: String, default: '' },
        placeholder: { type: String, default: 'Cuenta qué es, para qué sirve, medidas, material, qué incluye…' },
    },
    data() {
        return { texto: htmlATexto(this.value), ultimoHtml: this.value || '' }
    },
    watch: {
        // Cambios que vienen de fuera (cargar el producto, borrador de IA).
        value(v) {
            if ((v || '') === this.ultimoHtml) return
            this.texto = htmlATexto(v)
            this.ultimoHtml = v || ''
        },
    },
    methods: {
        emitir() {
            this.ultimoHtml = textoAHtml(this.texto)
            this.$emit('input', this.ultimoHtml)
        },
    },
}
</script>

<style scoped>
.dtx >>> textarea { font-size: 14px; line-height: 1.55; font-family: inherit; }
.dtx__ayuda { font-size: 11.5px; color: #6b7280; margin-top: 4px; }
</style>
