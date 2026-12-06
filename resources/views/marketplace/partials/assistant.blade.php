{{-- ════════════════════════ ASISTENTE DE COMPRAS (IA) ════════════════════════
     Burbuja de chat con Claude (ver App\Services\Marketplace\ShoppingAssistant).
     Sale oculta y solo aparece si /marketplace/asistente/estado dice que está
     encendido: la página se cachea igual para todos, así que no se decide aquí.

     Identidad de asistente, no de chat de soporte: marca propia (la chispa),
     insignia «IA», tarjeta de bienvenida con lo que sabe hacer, pasos de
     trabajo visibles mientras busca («Buscando «cojín»…» ✓), hallazgos con
     rótulo y respuestas rápidas que propone él. Estilos en marketplace.css
     (bloque .mp-ai).

     La conversación vive en el navegador (sessionStorage) y se manda en cada
     mensaje; si el comprador está conectado y no tiene nada local, se recupera
     la última del servidor. Cada navegador tiene una clave de sesión (UUID en
     localStorage) con la que se registran turnos, 👍/👎 y clics.

     La respuesta llega por SSE: eventos `status` y un `done`. El texto del bot
     se pinta con textContent (nunca innerHTML) y los enlaces solo se vuelven
     <a> si apuntan a este sitio o a WhatsApp. --}}
@php
    $mpAiSpark = '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2.5c.4 3.9 3.6 7.1 7.5 7.5-3.9.4-7.1 3.6-7.5 7.5-.4-3.9-3.6-7.1-7.5-7.5 3.9-.4 7.1-3.6 7.5-7.5z"/><path d="M19 15c.2 1.6 1.4 2.8 3 3-1.6.2-2.8 1.4-3 3-.2-1.6-1.4-2.8-3-3 1.6-.2 2.8-1.4 3-3z" opacity=".75"/></svg>';
@endphp
<div class="mp-ai" id="mpAi" hidden>
    <button type="button" class="mp-ai__fab" id="mpAiFab" aria-expanded="false" aria-controls="mpAiPanel">
        <span class="mp-ai__mark">{!! $mpAiSpark !!}</span>
        <span class="mp-ai__fab-label">Asistente IA<small>Te ayudo a encontrar</small></span>
    </button>
    <section class="mp-ai__panel" id="mpAiPanel" role="dialog" aria-label="Asistente de compras con inteligencia artificial" hidden>
        <header class="mp-ai__head">
            <span class="mp-ai__mark">{!! $mpAiSpark !!}</span>
            <div>
                <strong>Asistente de compras<span class="mp-ai__badge">IA</span></strong>
                <span class="mp-ai__status" id="mpAiStatus">Responde al instante</span>
            </div>
            <button type="button" class="mp-ai__icon" id="mpAiReset" title="Nueva conversación" aria-label="Nueva conversación">↺</button>
            <button type="button" class="mp-ai__icon" id="mpAiClose" aria-label="Cerrar">✕</button>
        </header>
        <div class="mp-ai__log" id="mpAiLog" aria-live="polite"></div>
        <div class="mp-ai__chips" id="mpAiChips">
            <button type="button" data-q="Busco un regalo para mi mamá, menos de 80 soles">Regalo para mamá</button>
            <button type="button" data-q="¿Qué ofertas hay hoy?">Ofertas de hoy</button>
            <button type="button" data-q="¿Cómo funcionan los envíos?">Envíos</button>
            <button type="button" data-q="¿Qué hago si mi producto llega con falla?">Devoluciones</button>
        </div>
        <form class="mp-ai__form" id="mpAiForm">
            <input type="text" id="mpAiInput" maxlength="500" autocomplete="off"
                   placeholder="Pregúntame lo que buscas…" aria-label="Escribe tu pregunta">
            <button type="submit" id="mpAiSend" aria-label="Enviar">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 19V5"/><path d="m5 12 7-7 7 7"/></svg>
            </button>
        </form>
        <p class="mp-ai__note">Respuestas generadas con IA a partir del catálogo publicado. Confirma precio y stock en la ficha.</p>
    </section>
</div>

<script>
    window.mpAiConfig = {
        spark: @json($mpAiSpark),
        urls: {
            message:  @json(route('marketplace.assistant.message')),
            status:   @json(route('marketplace.assistant.status')),
            feedback: @json(route('marketplace.assistant.feedback')),
            event:    @json(route('marketplace.assistant.event')),
            history:  @json(route('marketplace.assistant.history')),
            cart:     @json(route('marketplace.cart'))
        }
    };
</script>
<script src="{{ asset_v('js/mp-assistant.js') }}" defer></script>
