<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Order;
use App\Models\Tenant\ShippingRequest;
use App\Services\Tenant\OrderShipmentLinker;
use Illuminate\Http\Request;

/**
 * Acciones sobre el ENVÍO de un pedido, invocables desde Pedidos.
 *
 * Cambiar la modalidad de entrega, anular un envío y restaurarlo ya existían y
 * funcionaban en el panel de Envíos. Lo que faltaba era poder hacerlo sin salir
 * de Pedidos, que es donde el operador está mirando el pedido.
 *
 * ── Adaptador, no segunda implementación ─────────────────────────────────
 *
 * Estas acciones tienen reglas que no son evidentes: cambiar de modalidad
 * revalida los datos obligatorios de la modalidad nueva y bloquea si el envío
 * ya está en un lote impreso (salvo excepción de administrador, que queda
 * auditada); anular arrastra motivo y bitácora; restaurar solo aplica a un
 * envío anulado. Reescribir eso aquí sería tener dos verdades.
 *
 * Así que este controlador solo resuelve el envío del pedido y reenvía a
 * `ShipmentController`, traduciendo su respuesta —que es una redirección con
 * mensaje en sesión, porque el panel de Envíos son formularios— a JSON, que es
 * lo que la pantalla Vue de Pedidos sabe consumir.
 */
class OrderShipmentActionController extends Controller
{
    public function modalidad(Request $request, Order $order)
    {
        return $this->reenviar($order, fn ($envio) =>
            app(ShipmentController::class)->changeModality($request, $envio));
    }

    public function anular(Request $request, Order $order)
    {
        // UNICA excepcion al bloqueo del pedido anulado, y es deliberada:
        // anular el envio de un pedido ya anulado es limpieza, no una
        // modificacion comercial. Si se bloqueara, un pedido muerto se
        // quedaria con un envio VIGENTE para siempre, figurando como una
        // entrega en curso que nadie puede cerrar — un estado peor que el que
        // se intenta evitar. Nunca añade actividad: solo la retira.
        return $this->reenviar($order, fn ($envio) =>
            app(ShipmentController::class)->cancel($request, $envio), false, true, true);
    }

    /**
     * Postergar después de anular el envío: el paquete ya había salido, se
     * anuló su envío (el pedido siguió vivo) y el cliente lo quiere más
     * adelante. Se reabre ESE envío —con sus datos y sus pagos, que viven en
     * él— desde cero (recibido, sin rótulo ni guía) y en espera, hasta nuevo
     * aviso. La guía anterior queda en la bitácora.
     */
    public function postergar(Request $request, Order $order)
    {
        // Como restaurar: el envío anulado es justo lo que se reabre; solo
        // lo impide el PEDIDO anulado.
        if ($motivo = $order->motivoBloqueoLogistico()) {
            return response()->json(['success' => false, 'message' => $motivo], 422);
        }
        if (app(OrderShipmentLinker::class)->current($order)) {
            return response()->json(['success' => false, 'message' => 'El pedido ya tiene un envío vigente: usa «Postergar despacho» en ese envío.'], 422);
        }
        $envio = ShippingRequest::where('order_id', $order->id)->where('status', ShippingRequest::STATUS_ANULADO)->latest('id')->first();
        if (!$envio) {
            return response()->json(['success' => false, 'message' => 'Este pedido no tiene un envío anulado que postergar.'], 422);
        }
        if (!ShippingRequest::hasHoldColumns()) {
            return response()->json(['success' => false, 'message' => 'Esta tienda todavía no tiene activada la espera de pedidos.'], 422);
        }
        $motivo = trim((string) $request->input('motivo', ''));
        $guiaAntes = trim(($envio->shipping_agency ? $envio->shipping_agency . ' ' : '') . ($envio->tracking_number ?: ''));
        $user = auth()->user();

        $envio->forceFill(array_filter([
            'status'               => ShippingRequest::STATUS_RECIBIDO,
            'cancelled_at'         => null, 'cancelled_by' => null, 'cancelled_by_name' => null,
            'status_before_cancel' => null,
            'restored_at'          => now(), 'restored_by' => $user?->id, 'restored_by_name' => $user?->name,
            'restore_reason'       => 'Postergado hasta nuevo aviso' . ($motivo !== '' ? ': ' . $motivo : ''),
            'printed_at'           => null, 'print_count' => 0, 'print_batch_id' => null,
            'tracking_number'      => null, 'tracking_code' => null,
            'carrier_status'       => null, 'carrier_events' => null, 'carrier_checked_at' => null,
            'sent_at'              => null, 'ready_at' => null, 'picked_up_at' => null,
            'on_hold_since'        => now(),
        ], fn ($v, $k) => \Illuminate\Support\Facades\Schema::connection('tenant')->hasColumn('shipping_requests', $k), ARRAY_FILTER_USE_BOTH))->save();

        \App\Models\Tenant\ShippingAuditLog::log(\App\Models\Tenant\ShippingAuditLog::ACTION_RESTORE, $envio->id, 'status',
            ShippingRequest::STATUS_ANULADO, ShippingRequest::STATUS_RECIBIDO,
            'Postergado hasta nuevo aviso' . ($motivo !== '' ? ': ' . $motivo : '')
            . ($guiaAntes !== '' ? ' (envío anterior: ' . $guiaAntes . ')' : ''));

        return response()->json(['success' => true, 'message' => 'Pedido postergado: queda en espera, sin rótulo ni guía, hasta que lo reanudes.']);
    }

    public function restaurar(Request $request, Order $order)
    {
        // Restaurar es el único que trabaja sobre un envío ANULADO, así que no
        // puede pedir el vigente: `current()` los ignora por definición.
        //
        // Y por lo mismo se exceptúa del bloqueo comercial: si el envío está
        // anulado, restaurarlo es la salida, no una modificación más. Lo único
        // que lo impide es que el PEDIDO esté anulado.
        return $this->reenviar($order, fn ($envio) =>
            app(ShipmentController::class)->restore($request, $envio), true, true);
    }

    /**
     * Sube la guía de la agencia.
     *
     * El archivo viaja en el mismo `$request` que se reenvía, asi que
     * `uploadGuide` lo recibe igual que desde su propio formulario. No se
     * reimplementa nada: la validacion del tipo y tamaño, el guardado en el
     * disco del tenant, el cambio de estado a «enviado» y el sello de
     * `sent_at` siguen siendo suyos.
     */
    public function guia(Request $request, Order $order)
    {
        return $this->reenviar($order, fn ($envio) =>
            app(ShipmentController::class)->uploadGuide($request, $envio));
    }

    /** Crear la guía de Shalom del envío del pedido (cuenta Shalom Pro de la tienda). */
    public function shalomGuia(Request $request, Order $order)
    {
        return $this->reenviar($order, fn ($envio) =>
            app(ShipmentController::class)->createShalomGuide($request, $envio));
    }

    /**
     * Declaración jurada sugerida para la guía de Shalom, según las
     * categorías de los productos del pedido (solo lectura).
     */
    public function shalomDeclaracion(Order $order)
    {
        $items = $order->items;
        $items = is_string($items) ? json_decode($items, true) : json_decode(json_encode($items ?: []), true);
        $ids = collect($items ?: [])->map(fn ($i) => $i['item_id'] ?? $i['id'] ?? null)->filter()->unique()->values()->all();

        // El detalle que la tienda escribió para el paquete (el del rótulo):
        // es lo que se muestra; la opción de Shalom se deduce de las categorías.
        $detalle = trim((string) optional($order->shipment)->package_content);
        $detalle = $detalle !== '' ? preg_replace('/\s*\R\s*/u', ', ', $detalle) : null;

        return response()->json(['success' => true, 'detalle' => $detalle]
            + \App\Services\Tenant\ShalomGuide::suggestDeclaration($ids));
    }

    /** Poner el pedido en espera (acumulando productos) o listo para enviar. */
    public function espera(Request $request, Order $order)
    {
        return $this->reenviar($order, fn ($envio) =>
            app(ShipmentController::class)->toggleHold($request, $envio));
    }

    /** Cambiar la clave de recojo de la guía de Shalom. */
    public function shalomClave(Request $request, Order $order)
    {
        return $this->reenviar($order, fn ($envio) =>
            app(ShipmentController::class)->shalomChangeClave($request, $envio));
    }

    /** Pedir el código de Shalom para cambiar destino o quién recoge. */
    public function shalomCambio(Request $request, Order $order)
    {
        return $this->reenviar($order, fn ($envio) =>
            app(ShipmentController::class)->shalomChangeStart($request, $envio));
    }

    /** Traer al pedido lo que se cambió directamente en pro.shalom.pe. */
    public function shalomSincronizar(Request $request, Order $order)
    {
        return $this->reenviar($order, fn ($envio) =>
            app(ShipmentController::class)->shalomSync($request, $envio));
    }

    /** Confirmar el cambio con el código de Shalom. */
    public function shalomCambioConfirmar(Request $request, Order $order)
    {
        return $this->reenviar($order, fn ($envio) =>
            app(ShipmentController::class)->shalomChangeConfirm($request, $envio));
    }

    /** Quitar la guía de Shalom que no se entregó en la agencia. */
    public function shalomQuitar(Request $request, Order $order)
    {
        return $this->reenviar($order, fn ($envio) =>
            app(ShipmentController::class)->removeShalomGuide($request, $envio));
    }

    /**
     * Resuelve el envío del pedido, ejecuta la acción y traduce la respuesta.
     *
     * @param bool $incluirAnulados Para restaurar, que actúa justo sobre esos.
     */
    private function reenviar(
        Order $order,
        callable $accion,
        bool $incluirAnulados = false,
        bool $permitidoEnPedidoAnulado = false,
        bool $limpieza = false
    ) {
        // Un pedido anulado no se opera. Se comprueba aqui y no en cada accion
        // porque las cuatro pasan por este metodo, y porque el destino
        // —ShipmentController— solo sabe del estado del ENVIO: sobre un pedido
        // anulado con envio vigente dejaba cambiar la modalidad y subir la guia.
        // `$permitidoEnPedidoAnulado` marca las acciones que rehacen la
        // logistica (anular y restaurar el envio): esas solo las detiene el
        // PEDIDO anulado, no un envio anulado — con el envio caido, poder
        // restaurarlo es justo lo que hace falta.
        //
        // `$limpieza` (solo anular el envío): no la detiene nada. Con el pedido
        // anulado, motivoBloqueoLogistico() decía justo «está anulado» y el
        // envío se quedaba vigente y en espera para siempre (alasitas #554,
        // 2026-11-22), que es lo que el comentario de anular() quería evitar.
        $motivo = $limpieza ? null : ($permitidoEnPedidoAnulado
            ? $order->motivoBloqueoLogistico()
            : $order->motivoBloqueoModificacion());

        if ($motivo) {
            return response()->json(['success' => false, 'message' => $motivo], 422);
        }

        $envio = $incluirAnulados
            ? ShippingRequest::where('order_id', $order->id)->latest('id')->first()
            : app(OrderShipmentLinker::class)->current($order);

        if (!$envio) {
            return response()->json([
                'success' => false,
                'message' => 'Este pedido todavía no tiene envío configurado.',
            ], 422);
        }

        $respuesta = $accion($envio);

        return response()->json($this->traducir($respuesta));
    }

    /**
     * El panel de Envíos responde con `back()->with('success'|'error')`. Aquí
     * interesa el resultado, no la redirección: se lee de la sesión para no
     * perder el motivo exacto del rechazo, que es lo único que le dice al
     * operador qué corregir.
     */
    private function traducir($respuesta): array
    {
        if ($respuesta instanceof \Illuminate\Http\JsonResponse) {
            return (array) $respuesta->getData(true);
        }

        if ($respuesta instanceof \Illuminate\Http\RedirectResponse) {
            $sesion = $respuesta->getSession();
            $error  = $sesion ? $sesion->get('error') : null;

            return [
                'success' => !$error,
                'message' => $error ?: ($sesion ? $sesion->get('success') : 'Hecho.'),
            ];
        }

        return ['success' => true, 'message' => 'Hecho.'];
    }
}
