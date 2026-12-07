<template>
    <div class="dtx" :class="{ 'dtx--foco': foco }">
        <div class="dtx__barra" role="toolbar" aria-label="Formato de la descripción">
            <button v-for="b in botones" :key="b.id" type="button" class="dtx__btn"
                    :class="[b.cls, { 'is-on': activos[b.id] }]" :title="b.title" :aria-label="b.title"
                    :aria-pressed="activos[b.id] ? 'true' : 'false'"
                    @mousedown.prevent @click="aplicar(b.id)" v-html="b.label"></button>
        </div>
        <div ref="area" class="dtx__area" contenteditable="true" role="textbox" aria-multiline="true"
             :data-placeholder="placeholder"
             @input="emitir" @paste="pegar" @keyup="estado" @mouseup="estado"
             @focus="foco = true; estado()" @blur="foco = false; emitir()"></div>
        <div class="dtx__ayuda">
            Selecciona el texto y usa la barra: <strong>negrita</strong>, títulos, letra pequeña o listas.
            Lo que pegues de otra página entra limpio.
        </div>
    </div>
</template>

<script>
// Única «Descripción» del producto (items.mp_notes), con formato básico.
// Editor propio (contenteditable) en vez de CKEditor: liviano, se usa bien en
// el celular y solo produce las etiquetas que la tienda online y el
// marketplace saben mostrar: p, br, strong, em, u, h3, h4, small, ul, ol, li.
// Todo lo demás (estilos, spans, fuentes pegadas de Word…) se limpia.

const escapar = t => t.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
const VINETA = /^\s*(?:[-*•·]|\d+[.)])\s+/

/** Texto plano (con «- » para listas) → HTML simple. Se usa al pegar y con descripciones viejas. */
export function textoAHtml(texto) {
    const limpio = (texto || '').replace(/\r\n?/g, '\n').replace(/\s+$/, '')
    if (limpio.trim() === '') return ''
    return limpio.split(/\n\s*\n/).map(bloque => {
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

/** HTML → texto legible (para items.name y para medir el largo). */
export function htmlATexto(html) {
    if (!html) return ''
    let s = String(html)
    if (!/<[a-z][\s\S]*>/i.test(s)) return s
    s = s.replace(/\r?\n/g, ' ')
        .replace(/<\/(p|h[1-6])>\s*(?=<(ul|ol)[\s>])/gi, '')
        .replace(/<br\s*\/?>/gi, '\n')
        .replace(/<li[^>]*>/gi, '\n• ')
        .replace(/<\/(p|div|h[1-6]|ul|ol|blockquote|tr)>/gi, '\n\n')
        .replace(/<[^>]+>/g, '')
    const tmp = document.createElement('textarea')
    tmp.innerHTML = s
    return tmp.value
        .replace(/ /g, ' ')
        .replace(/[ \t]+\n/g, '\n')
        .replace(/\n{3,}/g, '\n\n')
        .replace(/^\n+|\n+$/g, '')
}

// Etiquetas permitidas y equivalencias de lo que producen los navegadores/Word.
const BLOQUE = { P: 'p', DIV: 'p', H1: 'h3', H2: 'h3', H3: 'h3', H4: 'h4', H5: 'h4', H6: 'h4', UL: 'ul', OL: 'ol', LI: 'li', BLOCKQUOTE: 'p' }
const EN_LINEA = { B: 'strong', STRONG: 'strong', I: 'em', EM: 'em', U: 'u', SMALL: 'small' }

function limpiarNodo(nodo, doc) {
    const frag = doc.createDocumentFragment()
    nodo.childNodes.forEach(n => {
        if (n.nodeType === 3) { frag.appendChild(doc.createTextNode(n.nodeValue.replace(/ /g, ' '))); return }
        if (n.nodeType !== 1) return
        const tag = n.tagName
        if (tag === 'BR') { frag.appendChild(doc.createElement('br')); return }
        if (['SCRIPT', 'STYLE', 'META', 'LINK', 'TITLE', 'IMG', 'TABLE', 'IFRAME', 'OBJECT'].includes(tag)) {
            if (tag === 'TABLE') frag.appendChild(doc.createTextNode(' ' + n.textContent + ' '))
            return
        }
        let destino = BLOQUE[tag] || EN_LINEA[tag] || null
        // <font size="1|2"> y <span style="font-size:small"> → letra pequeña
        if (!destino && tag === 'FONT' && parseInt(n.getAttribute('size') || '3', 10) <= 2) destino = 'small'
        if (!destino && tag === 'SPAN') {
            const st = (n.getAttribute('style') || '').toLowerCase()
            if (/font-weight:\s*(bold|[6-9]00)/.test(st)) destino = 'strong'
            else if (/font-style:\s*italic/.test(st)) destino = 'em'
            else if (/font-size:\s*(x-small|small|smaller|1[0-2]px|[0-9]px)/.test(st)) destino = 'small'
        }
        const hijos = limpiarNodo(n, doc)
        if (destino) {
            const el = doc.createElement(destino)
            el.appendChild(hijos)
            frag.appendChild(el)
        } else {
            frag.appendChild(hijos) // etiqueta no permitida: se queda solo su contenido
        }
    })
    return frag
}

/** Deja solo las etiquetas permitidas, sin atributos, y el texto suelto en párrafos. */
export function limpiarHtml(html) {
    if (!html) return ''
    const doc = document.implementation.createHTMLDocument('')
    const caja = doc.createElement('div')
    caja.innerHTML = /<[a-z][\s\S]*>/i.test(html) ? html : textoAHtml(html)
    const limpio = doc.createElement('div')
    limpio.appendChild(limpiarNodo(caja, doc))
    // Texto y etiquetas en línea sueltos en la raíz → dentro de un <p>
    const out = doc.createElement('div')
    let p = null
    Array.from(limpio.childNodes).forEach(n => {
        const enLinea = n.nodeType === 3 || ['STRONG', 'EM', 'U', 'SMALL', 'BR'].includes(n.tagName)
        if (enLinea) {
            if (!p) { p = doc.createElement('p'); out.appendChild(p) }
            p.appendChild(n)
        } else {
            p = null
            out.appendChild(n)
        }
    })
    // Quitar párrafos vacíos y <br> sobrantes al final de cada bloque
    out.querySelectorAll('p,h3,h4,li').forEach(el => {
        while (el.lastChild && el.lastChild.nodeName === 'BR') el.removeChild(el.lastChild)
        if (!el.textContent.trim() && !el.querySelector('br')) el.remove()
    })
    const html2 = out.innerHTML.trim()
    return out.textContent.trim() === '' ? '' : html2
}

export default {
    name: 'DescripcionTexto',
    props: {
        value: { type: String, default: '' },
        placeholder: { type: String, default: 'Cuenta qué es, para qué sirve, medidas, material, qué incluye…' },
    },
    data() {
        return {
            ultimoHtml: null,
            foco: false,
            activos: {},
            botones: [
                { id: 'bold', label: '<b>B</b>', title: 'Negrita' },
                { id: 'italic', label: '<i>I</i>', title: 'Cursiva' },
                { id: 'underline', label: '<u>S</u>', title: 'Subrayado' },
                { id: 'h3', label: 'Título', title: 'Letra grande (título)', cls: 'dtx__btn--sep' },
                { id: 'h4', label: 'Subtítulo', title: 'Letra mediana (subtítulo)' },
                { id: 'p', label: 'Normal', title: 'Texto normal' },
                { id: 'small', label: '<small>Pequeña</small>', title: 'Letra pequeña' },
                { id: 'ul', label: '• Lista', title: 'Lista con viñetas', cls: 'dtx__btn--sep' },
                { id: 'ol', label: '1. Lista', title: 'Lista numerada' },
                { id: 'clear', label: '✕ Formato', title: 'Quitar formato del texto seleccionado', cls: 'dtx__btn--sep' },
            ],
        }
    },
    mounted() {
        this.pintar(this.value)
    },
    watch: {
        // Cambios que vienen de fuera (cargar el producto, borrador de IA).
        value(v) {
            if ((v || '') === this.ultimoHtml) return
            this.pintar(v)
        },
    },
    methods: {
        pintar(v) {
            const html = limpiarHtml(v || '')
            this.$refs.area.innerHTML = html
            this.ultimoHtml = v || ''
        },
        emitir() {
            const html = limpiarHtml(this.$refs.area.innerHTML)
            this.ultimoHtml = html
            this.$emit('input', html)
        },
        aplicar(id) {
            const area = this.$refs.area
            area.focus()
            try { document.execCommand('styleWithCSS', false, false) } catch (e) {}
            if (id === 'bold' || id === 'italic' || id === 'underline') document.execCommand(id)
            else if (id === 'h3' || id === 'h4' || id === 'p') {
                // Volver a pulsar Título/Subtítulo en uno que ya lo es → texto normal
                const ya = this.activos[id]
                document.execCommand('formatBlock', false, ya && id !== 'p' ? '<p>' : `<${id}>`)
            } else if (id === 'small') this.alternarPequena()
            else if (id === 'ul') document.execCommand('insertUnorderedList')
            else if (id === 'ol') document.execCommand('insertOrderedList')
            else if (id === 'clear') { document.execCommand('removeFormat'); document.execCommand('formatBlock', false, '<p>') }
            this.emitir()
            this.estado()
        },
        alternarPequena() {
            const sel = window.getSelection()
            if (!sel.rangeCount) return
            const dentro = this.ancestro(sel.anchorNode, 'SMALL')
            if (dentro) { // quitar: desenvolver el <small>
                const padre = dentro.parentNode
                while (dentro.firstChild) padre.insertBefore(dentro.firstChild, dentro)
                padre.removeChild(dentro)
                return
            }
            if (sel.isCollapsed) return
            // fontSize 2 crea <font size="2">; limpiarHtml lo convierte en <small>
            document.execCommand('fontSize', false, '2')
        },
        ancestro(nodo, tag) {
            while (nodo && nodo !== this.$refs.area) {
                if (nodo.nodeType === 1 && nodo.tagName === tag) return nodo
                nodo = nodo.parentNode
            }
            return null
        },
        estado() {
            const sel = window.getSelection()
            const n = sel && sel.anchorNode
            if (!n || !this.$refs.area.contains(n)) return
            const q = c => { try { return document.queryCommandState(c) } catch (e) { return false } }
            this.activos = {
                bold: q('bold'), italic: q('italic'), underline: q('underline'),
                h3: !!this.ancestro(n, 'H3'), h4: !!this.ancestro(n, 'H4'),
                small: !!this.ancestro(n, 'SMALL') || !!this.ancestro(n, 'FONT'),
                ul: !!this.ancestro(n, 'UL'), ol: !!this.ancestro(n, 'OL'),
            }
        },
        pegar(e) {
            const cd = e.clipboardData || window.clipboardData
            if (!cd) return
            e.preventDefault()
            const html = cd.getData('text/html')
            const limpio = html ? limpiarHtml(html) : textoAHtml(cd.getData('text/plain') || '')
            document.execCommand('insertHTML', false, limpio)
            this.emitir()
        },
    },
}
</script>

<style scoped>
.dtx { border: 1px solid #dcdfe6; border-radius: 8px; background: #fff; overflow: hidden; }
.dtx--foco { border-color: #409eff; box-shadow: 0 0 0 2px rgba(64, 158, 255, .12); }
.dtx__barra { display: flex; flex-wrap: wrap; gap: 2px; padding: 4px 6px; border-bottom: 1px solid #ebeef5; background: #f8fafc; }
.dtx__btn { border: 0; background: transparent; border-radius: 5px; padding: 4px 8px; min-width: 30px; min-height: 30px;
    font-size: 13px; line-height: 1; color: #374151; cursor: pointer; }
.dtx__btn:hover { background: #e8edf3; }
.dtx__btn.is-on { background: #dbeafe; color: #1d4ed8; }
.dtx__btn--sep { margin-left: 8px; }
.dtx__area { min-height: 160px; max-height: 460px; overflow-y: auto; padding: 10px 12px; font-size: 14px; line-height: 1.55;
    color: #1f2937; outline: none; word-break: break-word; }
.dtx__area:empty::before { content: attr(data-placeholder); color: #9ca3af; pointer-events: none; }
.dtx__area >>> p { margin: 0 0 .6em; }
.dtx__area >>> h3 { font-size: 1.3em; font-weight: 700; margin: .4em 0 .4em; }
.dtx__area >>> h4 { font-size: 1.1em; font-weight: 600; margin: .4em 0 .3em; }
.dtx__area >>> small, .dtx__area >>> font[size="2"], .dtx__area >>> font[size="1"] { font-size: .82em; color: #4b5563; }
.dtx__area >>> ul, .dtx__area >>> ol { margin: 0 0 .6em; padding-left: 1.4em; }
.dtx__ayuda { font-size: 11.5px; color: #6b7280; padding: 4px 10px 6px; border-top: 1px solid #f1f5f9; }
@media (max-width: 600px) {
    .dtx__btn { padding: 6px 8px; min-height: 36px; }
    .dtx__btn--sep { margin-left: 2px; }
}
</style>
