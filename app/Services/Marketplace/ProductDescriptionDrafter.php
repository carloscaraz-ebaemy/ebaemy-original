<?php

namespace App\Services\Marketplace;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\RateLimitException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Borrador de «Descripción del producto» redactado por Claude a partir de los
 * datos que la tienda ya cargó (nombre, categoría, marca, modelo, atributos,
 * variantes). El vendedor lo ve en el formulario y decide si lo usa: nada se
 * guarda sin que lo acepte.
 *
 * Por qué existe: 87 de 277 fichas del marketplace (2026-12-06) tenían menos
 * de 120 caracteres de texto y Search Console las tenía en «rastreada, sin
 * indexar». Copiar el título no sirve; hace falta texto con atributos reales.
 *
 * Comparte clave, modelo y tope diario de tokens con el asistente de compras
 * (ShoppingAssistant / ShoppingAssistantLog). Se enciende con la misma
 * ANTHROPIC_API_KEY; no depende de MARKETPLACE_ASSISTANT_ENABLED porque es
 * una función del panel, no del escaparate.
 */
class ProductDescriptionDrafter
{
    /** Máximo de borradores por tienda y día: evita que un bucle o un clic
     *  compulsivo gaste la cuota de todos. */
    public const MAX_POR_TIENDA_DIA = 150;

    public const SYSTEM_PROMPT = <<<'TXT'
Eres redactor de fichas de producto para tiendas peruanas que venden en ebaemy.com.
Escribes en español neutro, en segunda persona del singular (tú), con frases cortas.

Reglas:
- Entre 3 y 5 frases, de 60 a 120 palabras en total. Nada de listas ni títulos.
- Usa SOLO los datos que te dan. Si no te dan una medida, material, color o
  cantidad, no la inventes ni la supongas. Es preferible un texto corto a uno falso.
- Primera frase: qué es el producto y para qué sirve o dónde se usa.
- Después: los atributos concretos que tengas (material, medidas, variantes
  disponibles, marca, modelo), integrados en frases naturales.
- Puedes cerrar con una frase de uso o de cuidado, sin promesas comerciales.
- Prohibido: superlativos vacíos («el mejor», «increíble», «de alta calidad»),
  precios, envíos, garantías, «compra ahora», emojis, mayúsculas sostenidas,
  repetir el nombre del producto tal cual.
- Devuelve solo el texto, en párrafos separados por una línea en blanco.
  Sin comillas, sin encabezados, sin explicaciones.
TXT;

    public static function disponible(): bool
    {
        return (string) config('services.anthropic.key') !== ''
            && class_exists(Client::class)
            && (bool) config('services.anthropic.drafts_enabled', true);
    }

    /**
     * @param  array $datos  title, short_text, category, marketplace_category,
     *                       brand, model, attributes (array de "tipo: valor"),
     *                       variants (array de nombres), store, current_text
     * @param  string $tenantKey  identificador de la tienda para el cupo diario
     * @return array{ok:bool, html?:string, text?:string, error?:string, remaining?:int}
     */
    public function redactar(array $datos, string $tenantKey): array
    {
        if (!static::disponible()) {
            return ['ok' => false, 'error' => 'El redactor automático no está disponible en este momento.'];
        }
        if (ShoppingAssistantLog::overBudget()) {
            return ['ok' => false, 'error' => 'Se alcanzó el límite diario del redactor. Vuelve a intentarlo mañana o escribe el texto a mano.'];
        }

        $cupoKey = 'mp-draft-cupo:' . $tenantKey . ':' . now()->format('Y-m-d');
        $usados  = (int) Cache::get($cupoKey, 0);
        if ($usados >= self::MAX_POR_TIENDA_DIA) {
            return ['ok' => false, 'error' => 'Tu tienda ya usó los ' . self::MAX_POR_TIENDA_DIA . ' borradores de hoy. Mañana se renuevan.'];
        }

        $titulo = trim((string) ($datos['title'] ?? ''));
        if (mb_strlen($titulo) < 3) {
            return ['ok' => false, 'error' => 'Escribe primero el nombre del producto: el borrador se arma a partir de él.'];
        }

        $prompt = $this->armarPrompt($datos);

        // El mismo producto con los mismos datos da el mismo borrador durante
        // una hora: recargar el formulario no vuelve a cobrar la llamada.
        // «Otra versión» pasa fresh=true y salta la caché.
        $cacheKey = 'mp-draft:' . md5($tenantKey . '|' . $prompt);
        if (empty($datos['fresh']) && ($hit = Cache::get($cacheKey))) {
            return $hit + ['cached' => true, 'remaining' => self::MAX_POR_TIENDA_DIA - $usados];
        }

        $client = new Client(apiKey: (string) config('services.anthropic.key'));
        $model  = (string) config('services.anthropic.assistant_model');

        try {
            // maxTokens cubre también el razonamiento interno del modelo: con
            // 600 el texto salía cortado a mitad de frase (probado en prod).
            $response = $client->messages->create(
                model: $model,
                maxTokens: 2500,
                system: [['type' => 'text', 'text' => self::SYSTEM_PROMPT, 'cacheControl' => ['type' => 'ephemeral']]],
                outputConfig: ['effort' => 'low'],
                messages: [['role' => 'user', 'content' => $prompt]],
            );
        } catch (RateLimitException $e) {
            return ['ok' => false, 'error' => 'Hay muchas solicitudes en este momento. Inténtalo en un minuto.'];
        } catch (APIStatusException $e) {
            Log::warning('ProductDescriptionDrafter: API ' . $e->getMessage());
            return ['ok' => false, 'error' => 'El redactor no respondió. Inténtalo de nuevo en unos minutos.'];
        } catch (\Throwable $e) {
            Log::warning('ProductDescriptionDrafter: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'No se pudo conectar con el redactor. Inténtalo de nuevo.'];
        }

        $in  = (int) ($response->usage->inputTokens ?? 0);
        $out = (int) ($response->usage->outputTokens ?? 0);
        ShoppingAssistantLog::addTokens($in + $out);
        ShoppingAssistantLog::addMonthlyUsage('drafter', $in, $out);

        $texto = '';
        foreach ($response->content as $block) {
            if (($block->type ?? null) === 'text') {
                $texto .= $block->text;
            }
        }
        $texto = $this->limpiar($texto);
        if (($response->stopReason ?? null) === 'max_tokens') {
            Log::warning('ProductDescriptionDrafter: respuesta cortada por max_tokens', ['in' => $in, 'out' => $out]);
            return ['ok' => false, 'error' => 'El borrador salió incompleto. Pulsa de nuevo para intentarlo otra vez.'];
        }
        if (mb_strlen($texto) < 40) {
            return ['ok' => false, 'error' => 'El borrador salió vacío. Agrega categoría o atributos y vuelve a intentarlo.'];
        }

        try {
            Cache::add($cupoKey, 0, now()->addDays(2));
            Cache::increment($cupoKey);
        } catch (\Throwable $e) {
        }

        $resultado = [
            'ok'   => true,
            'text' => $texto,
            'html' => $this->aHtml($texto),
            'tokens' => $in + $out,
        ];
        Cache::put($cacheKey, $resultado, now()->addHour());

        return $resultado + ['remaining' => self::MAX_POR_TIENDA_DIA - $usados - 1];
    }

    private function armarPrompt(array $d): string
    {
        $lineas = ['Datos del producto:'];
        $campo = function (string $etiqueta, $valor) use (&$lineas) {
            $valor = is_array($valor) ? implode(', ', array_filter(array_map('trim', $valor))) : trim((string) $valor);
            if ($valor !== '') {
                $lineas[] = "- {$etiqueta}: " . mb_substr($valor, 0, 400);
            }
        };
        $campo('Nombre', $d['title'] ?? '');
        $campo('Categoría de la tienda', $d['category'] ?? '');
        $campo('Categoría en el marketplace', $d['marketplace_category'] ?? '');
        $campo('Marca', $d['brand'] ?? '');
        $campo('Modelo', $d['model'] ?? '');
        $campo('Atributos', $d['attributes'] ?? []);
        $campo('Variantes disponibles', $d['variants'] ?? []);
        $campo('Texto corto que ya tiene', $d['short_text'] ?? '');
        $campo('Texto actual de la descripción (si sirve, mejóralo)', $d['current_text'] ?? '');
        $campo('Tienda', $d['store'] ?? '');

        $lineas[] = '';
        $lineas[] = 'Redacta la descripción del producto siguiendo las reglas.';

        return implode("\n", $lineas);
    }

    private function limpiar(string $t): string
    {
        $t = strip_tags($t);
        $t = str_replace(["\r\n", "\r"], "\n", $t);
        $t = preg_replace('/^\s*["«»]+|["«»]+\s*$/u', '', trim($t));
        // Si el modelo encabezó con «Descripción:» o similar, fuera.
        $t = preg_replace('/^\s*(descripci[oó]n|texto)\s*:\s*/iu', '', $t);
        return trim($t);
    }

    /** Párrafos <p> limpios para CKEditor: el editor acepta HTML por v-model. */
    private function aHtml(string $t): string
    {
        $bloques = preg_split('/\n\s*\n/', $t) ?: [];
        $html = '';
        foreach ($bloques as $b) {
            $b = trim(preg_replace('/\s*\n\s*/', ' ', $b));
            if ($b === '') {
                continue;
            }
            $html .= '<p>' . htmlspecialchars($b, ENT_QUOTES, 'UTF-8') . '</p>';
        }
        return $html;
    }
}
