<?php

namespace App\Services\Tenant;

use App\Models\Tenant\Order;
use App\Models\Tenant\SaleNote;
use App\Models\Tenant\SaleNoteItem;
use App\Models\Tenant\Series;
use App\Models\Tenant\Person;
use App\Models\Tenant\Establishment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderToSaleNoteService
{
    /**
     * Auto-generate a SaleNote from a confirmed ecommerce Order.
     * Returns the SaleNote or null if generation fails.
     */
    public function generate(Order $order): ?SaleNote
    {
        // Don't generate if order already has a sale_note
        if ($order->sale_note) {
            Log::info('Order already has sale_note', ['order_id' => $order->id]);
            return $order->sale_note;
        }

        // Don't generate for cancelled orders
        if ($order->status_order_id == 5) {
            return null;
        }

        // Guard: no generar si el pago está marcado como fallido.
        // `payment_status` puede ser null (flujo legacy), 'captured' (Culqi ok),
        // 'cash' (efectivo), 'pending_capture' (Culqi en curso) o 'capture_failed'.
        if ($order->payment_status === 'capture_failed') {
            Log::warning('Skip SaleNote: payment_status=capture_failed', [
                'order_id' => $order->id,
            ]);
            return null;
        }

        try {
            return DB::transaction(function () use ($order) {
                // Lock pesimista sobre la Order y re-chequeo de NV existente para
                // evitar race conditions entre CapturePaymentJob y updateStatusOrders.
                $locked = Order::lockForUpdate()->find($order->id);
                if (!$locked) {
                    return null;
                }
                if ($locked->sale_note()->lockForUpdate()->exists()) {
                    Log::info('Order already has sale_note (concurrent)', ['order_id' => $order->id]);
                    return $locked->sale_note;
                }

                $establishment = Establishment::first();

                // Find or create the person (customer)
                $person = $this->resolveCustomer($order);

                // `sale_notes.customer_id` es NOT NULL. Sin esta guarda el
                // insert moria con un 1048 que el catch de abajo convertia en un
                // null mudo, y el pedido se quedaba sin nota de venta sin que
                // nadie supiera por que. Falla igual, pero diciendolo.
                if (!$person) {
                    Log::warning('Skip SaleNote: el pedido no tiene documento del cliente', [
                        'order_id' => $order->id,
                    ]);
                    return null;
                }

                // Get next sale note number
                $series = Series::where('establishment_id', $establishment->id)
                    ->where('document_type_id', '80') // 80 = Nota de Venta
                    ->first();

                if (!$series) {
                    Log::warning('No series found for sale notes', ['establishment_id' => $establishment->id]);
                    return null;
                }

                // Mismo correlativo que SaleNoteController::store (serie + tipo
                // de envío de la EMPRESA). Antes se tomaba el máximo de la serie
                // y el tipo salía '01' (demo) aunque la empresa estuviera en
                // producción ('02'): la pantalla normal no veía estas notas y
                // repetía su número (dos NV01-29 en alasitas). El lock evita que
                // dos altas simultáneas tomen el mismo número.
                $soapTypeId = \App\Models\Tenant\Company::query()->value('soap_type_id') ?: '01';
                $lastNumber = SaleNote::where('series', $series->number)
                    ->where('soap_type_id', $soapTypeId)
                    ->lockForUpdate()
                    ->max('number') ?? 0;

                // Resolve customer data from order
                $customerData = $this->getCustomerArray($order);
                $isPickup = $this->isPickupOrder($order, $customerData);

                // Create SaleNote
                $saleNote = new SaleNote();
                // `sale_notes.external_id` es NOT NULL y sin default, y NO lo
                // pone el modelo: lo pone `SaleNoteController` en sus dos altas.
                // Este servicio nunca lo puso, así que cada insert moría con un
                // 1364 que el catch de abajo convertía en un null mudo. Junto con
                // el `customer_id` nulo, es la razón real de que 1.040 pedidos
                // hayan producido UNA nota de venta.
                //
                // Es además la clave con la que se imprime y se descarga
                // (`/sale-notes/print/{external_id}/a4`), así que sin ella la
                // nota tampoco tendría PDF.
                $saleNote->external_id = \Illuminate\Support\Str::uuid()->toString();
                // `prefix` tambien es NOT NULL sin default, y era el siguiente
                // insert que moria. 'NV' es el unico valor que existe en las
                // 16.131 notas de produccion, en los tres tenants que emiten.
                $saleNote->prefix = 'NV';
                $saleNote->user_id = $order->seller_id ?? auth()->id() ?? 1;
                $saleNote->establishment_id = $establishment->id;
                // Con distrito, provincia y departamento como hace la pantalla de
                // notas: con toArray() solo iban los ids y TODOS los PDF (A4, A5,
                // ticket) fallaban con «Undefined property: stdClass::$district».
                $saleNote->establishment = \App\CoreFacturalo\Requests\Inputs\Common\EstablishmentInput::set($establishment->id);
                $saleNote->soap_type_id = $soapTypeId;
                $saleNote->series = $series->number;
                $saleNote->number = $lastNumber + 1;
                $saleNote->date_of_issue = now()->format('Y-m-d');
                $saleNote->time_of_issue = now()->format('H:i:s');
                $saleNote->customer_id = $person?->id;
                // El documento a nombre de la empresa facturada, si la hay; la
                // entrega (shipping_*) sigue con los datos de quien recibe.
                $saleNote->customer = ($empresa = $this->empresaFacturada($order))
                    ? array_merge($customerData ?: [], [
                        'numero' => $empresa['numero'], 'numero_documento' => $empresa['numero'],
                        'apellidos_y_nombres_o_razon_social' => $empresa['nombre'] ?? ($person->name ?? ''),
                        'codigo_tipo_documento_identidad' => '6',
                    ])
                    : $customerData;
                // El modelo devuelve el cliente como objeto: se vuelve a array.
                $saleNote->customer = $this->customerSnapshot(
                    json_decode(json_encode($saleNote->customer ?: []), true) ?: [],
                    $person
                );
                $saleNote->currency_type_id = 'PEN';
                $saleNote->exchange_rate_sale = 1;
                $saleNote->total = $order->total;
                // Contado. Sin esto la NV quedaba sin condición de pago y la
                // factura que sale de ella iba sin FormaPago → SUNAT 3244
                // (F0F1-46 de alasitas, 2026-12-03).
                $saleNote->payment_condition_id = '01';
                $saleNote->state_type_id = '01'; // valid
                $saleNote->order_id = $order->id;
                $saleNote->payment_method_type_id = $this->resolvePaymentMethod($order);
                $saleNote->total_canceled = true;
                $saleNote->paid = true;

                // Logistic fields: pickup != envío provincia
                $saleNote->requires_warehouse_dispatch = !$isPickup;
                $saleNote->logistic_status = 'PENDIENTE';
                $saleNote->delivery_type = $isPickup ? 'pickup' : 'province';
                $saleNote->warehouse_id = $order->warehouse_id;

                // Shipping info from order customer data
                $saleNote->shipping_recipient = $customerData['apellidos_y_nombres_o_razon_social'] ?? null;
                $saleNote->shipping_phone = $customerData['telefono'] ?? null;
                $saleNote->shipping_address = $customerData['direccion'] ?? null;

                $saleNote->source_module = 'ecommerce';
                $saleNote->save();

                // Create SaleNoteItems
                $items = $this->getItemsArray($order);
                $totalTaxed = 0;
                $totalIgv = 0;
                $totalValue = 0;

                if (is_array($items)) {
                    foreach ($items as $orderItem) {
                        $itemId = $orderItem['item_id'] ?? $orderItem['id'] ?? null;

                        // `sale_note_items.item_id` es NOT NULL. Una linea sin
                        // producto del catalogo —pasa con pedidos de canales que
                        // mandan solo la descripcion— tumbaba la transaccion
                        // entera con otro 1048 mudo. Se corta antes y se dice
                        // cual, que es lo unico accionable.
                        if (!$itemId) {
                            Log::warning('Skip SaleNote: linea sin item_id', [
                                'order_id' => $order->id,
                                'linea'    => $orderItem['description'] ?? $orderItem['name'] ?? '(sin nombre)',
                            ]);
                            throw new \RuntimeException(
                                'El pedido tiene una linea sin producto del catalogo.'
                            );
                        }

                        $qty = (float) ($orderItem['quantity'] ?? 1);
                        $unitPrice = (float) ($orderItem['sale_unit_price'] ?? $orderItem['unit_price'] ?? 0);
                        $total = round($qty * $unitPrice, 2);

                        // Calculate IGV (18%)
                        $subtotal = round($total / 1.18, 2);
                        $igv = round($total - $subtotal, 2);
                        $unitValue = $qty > 0 ? round($subtotal / $qty, 10) : 0;

                        $totalTaxed += $subtotal;
                        $totalIgv += $igv;
                        $totalValue += $subtotal;

                        $saleNoteItem = new SaleNoteItem();
                        $saleNoteItem->sale_note_id = $saleNote->id;
                        $saleNoteItem->item_id = $itemId;
                        $saleNoteItem->item = $this->itemSnapshot($itemId, $orderItem);
                        $saleNoteItem->quantity = $qty;
                        $saleNoteItem->unit_value = $unitValue;
                        $saleNoteItem->unit_price = $unitPrice;
                        $saleNoteItem->total_value = $subtotal;
                        $saleNoteItem->total = $total;
                        $saleNoteItem->total_igv = $igv;
                        $saleNoteItem->total_base_igv = $subtotal;
                        $saleNoteItem->percentage_igv = 18;
                        $saleNoteItem->total_taxes = $igv;
                        $saleNoteItem->affectation_igv_type_id = '10'; // Gravado
                        $saleNoteItem->price_type_id = '01'; // Precio unitario (incluye IGV)
                        $saleNoteItem->warehouse_id = $order->warehouse_id;
                        $saleNoteItem->save();
                    }
                }

                // ── Descuentos globales de la Order (cupón + reglas + puntos) ──
                // Si hubo descuento, se persiste en el SaleNote y se ajustan los
                // totales cabecera para que cuadren con el total cobrado.
                // El template del comprobante (PDF/A4/ticket) ya consume
                // `total_discount` y `discounts` desde la NV.
                $orderDiscount = (float) ($order->total_discount ?? 0);
                $orderBreakdown = $order->discounts;
                if (is_string($orderBreakdown)) {
                    $orderBreakdown = json_decode($orderBreakdown, true) ?: [];
                }
                if ($orderDiscount > 0) {
                    // El descuento se aplica sobre el total bruto (con IGV).
                    // Recalcular la base gravada y el IGV desde el total final
                    // para evitar desfases de céntimos entre cabecera e items.
                    $finalTotal = (float) $order->total;
                    $taxed      = round($finalTotal / 1.18, 2);
                    $igv        = round($finalTotal - $taxed, 2);

                    $saleNote->total_taxed    = $taxed;
                    $saleNote->total_value    = $taxed;
                    $saleNote->total_igv      = $igv;
                    $saleNote->total_taxes    = $igv;
                    $saleNote->total_discount = round($orderDiscount, 2);
                    $saleNote->discounts      = is_array($orderBreakdown) ? $orderBreakdown : [];
                } else {
                    $saleNote->total_taxed = round($totalTaxed, 2);
                    $saleNote->total_igv   = round($totalIgv, 2);
                    $saleNote->total_value = round($totalValue, 2);
                    $saleNote->total_taxes = round($totalIgv, 2);
                }
                // `subtotal` = total con impuestos antes de cargos (convención
                // del ERP). Se quedaba en 0 y, al convertir la NV en factura,
                // el XML salía con TaxInclusiveAmount 0.00 → SUNAT 3280
                // (F0F1-44 de alasitas, 2026-11-25).
                $saleNote->subtotal = round((float) $saleNote->total, 2);
                $saleNote->save();

                // Copiar los OrderPayments registrados (método, banco, fecha, referencia)
                // a SaleNotePayments para que el comprobante refleje los pagos reales.
                // Si no hay OrderPayments, cae al fallback legacy (1 pago por el total
                // con método inferido de `reference_payment`).
                $this->copyPaymentsToSaleNote($order, $saleNote);

                // Link order to sale note
                $order->update([
                    'number_document' => $saleNote->number_full,
                ]);

                Log::channel('payments')->info('Auto-generated SaleNote from ecommerce order', [
                    'order_id' => $order->id,
                    'sale_note_id' => $saleNote->id,
                    'number_full' => $saleNote->number_full,
                    'total' => $saleNote->total,
                ]);

                return $saleNote;
            });
        } catch (\Throwable $e) {
            Log::error('Failed to auto-generate SaleNote from order', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return null;
        }
    }

    /**
     * Copia los OrderPayments del pedido a SaleNotePayments del comprobante.
     * Si no hay OrderPayments registrados (flujo legacy o pedido sin pago explícito),
     * crea un único SaleNotePayment con el total y método inferido por heurística.
     */
    /**
     * La línea del pedido completada con lo que el resto del sistema lee de
     * `sale_note_items.item`: el kardex pregunta `is_set` y `lots`, el PDF
     * `presentation`, `IdLoteSelected`, `model`… Las líneas armadas desde un
     * envío (productos escritos a mano) solo traían id, nombre y precio, y la
     * nota moría con «Undefined property: stdClass::$is_set» (pedido 539).
     * Lo que ya trae el pedido manda; el catálogo solo rellena lo que falta.
     */
    protected function itemSnapshot($itemId, array $orderItem): array
    {
        $cat = \App\Models\Tenant\Item::find($itemId);

        $base = [
            'id'                => $itemId,
            'item_id'           => $itemId,
            'description'       => $cat->description ?? ($orderItem['name'] ?? ''),
            'internal_id'       => $cat->internal_id ?? null,
            'model'             => $cat->model ?? null,
            'unit_type_id'      => ($cat->unit_type_id ?? null) ?: 'NIU',
            'is_set'            => (bool) ($cat->is_set ?? false),
            'presentation'      => null,
            'lots'              => [],
            'IdLoteSelected'    => null,
            'lots_enabled'      => (bool) ($cat->lots_enabled ?? false),
            'series_enabled'    => (bool) ($cat->series_enabled ?? false),
            'has_igv'           => (bool) ($cat->has_igv ?? true),
            'currency_type_id'  => $cat->currency_type_id ?? 'PEN',
            'sale_affectation_igv_type_id' => $cat->sale_affectation_igv_type_id ?? '10',
        ];

        return array_merge($base, array_filter($orderItem, fn ($v) => $v !== null));
    }

    /**
     * El cliente con las claves del resto de notas (`name`, `number`, …)
     * además de las del pedido (`apellidos_y_nombres_o_razon_social`, `numero`).
     * Sin `name`, el listado de notas de venta se caía entero
     * (SaleNote::getCollectionData lee `$customer->name`).
     */
    protected function customerSnapshot(array $c, ?Person $person): array
    {
        $c['name'] = $c['name'] ?? $c['apellidos_y_nombres_o_razon_social'] ?? $c['nombre'] ?? ($person->name ?? '');
        $c['number'] = $c['number'] ?? $c['numero'] ?? $c['numero_documento'] ?? ($person->number ?? '');
        $c['identity_document_type_id'] = $c['identity_document_type_id']
            ?? $c['codigo_tipo_documento_identidad']
            ?? ($person->identity_document_type_id ?? (strlen((string) $c['number']) === 11 ? '6' : '1'));
        $c['address'] = $c['address'] ?? $c['direccion'] ?? ($person->address ?? null);
        $c['telephone'] = $c['telephone'] ?? $c['telefono'] ?? ($person->telephone ?? null);
        $c['email'] = $c['email'] ?? $c['correo_electronico'] ?? ($person->email ?? null);

        // Base con la MISMA estructura que la pantalla de notas (PersonInput):
        // las plantillas del PDF leen `identity_document_type`, `district`,
        // `province`… como objetos y sin ellos fallaba todo PDF con «Undefined
        // property». Encima van los datos del pedido (quien compra/recibe).
        $base = [];
        if ($person) {
            try {
                $base = \App\CoreFacturalo\Requests\Inputs\Common\PersonInput::set($person->id) ?: [];
            } catch (\Throwable $e) {
                $base = [];
            }
        }
        $out = array_merge($base, array_filter($c, fn ($v) => $v !== null && $v !== ''));

        $tipoId = (string) ($out['identity_document_type_id'] ?? '1');
        $out['identity_document_type'] = [
            'id'          => $tipoId,
            'description' => optional(\App\Models\Tenant\Catalogs\IdentityDocumentType::find($tipoId))->description
                ?? ($tipoId === '6' ? 'RUC' : 'DNI'),
        ];
        foreach (['country', 'department', 'province', 'district'] as $geo) {
            if (!isset($out[$geo]) || !is_array($out[$geo])) {
                $out[$geo] = ['id' => $out[$geo . '_id'] ?? null, 'description' => null];
            }
        }

        return $out;
    }

    protected function copyPaymentsToSaleNote(Order $order, SaleNote $saleNote): void
    {
        // Los DOS libros: order_payments y shipping_payments (el panel «Cobros»
        // de Pedidos escribe en el segundo). Antes solo se leía el primero y un
        // pedido cobrado desde «Cobros» caía al pago genérico de abajo, sin
        // código de operación ni destino (pedido 576 de alasitas, 2026-12-03).
        $cobros = $order->cobrosParaComprobante();

        if ($cobros->isNotEmpty()) {
            foreach ($cobros as $op) {
                \App\Models\Tenant\SaleNotePayment::create([
                    'sale_note_id'           => $saleNote->id,
                    'date_of_payment'        => $op['date_of_payment'] ?: now()->toDateString(),
                    'payment_method_type_id' => $op['payment_method_type_id'],
                    'has_card'               => $op['has_card'],
                    'card_brand_id'          => $op['card_brand_id'],
                    'reference'              => $op['reference'],
                    'change'                 => $op['change'],
                    'payment'                => $op['payment'],
                ]);
            }
            Log::channel('payments')->info('SaleNote payments from order cobros', [
                'order_id'     => $order->id,
                'sale_note_id' => $saleNote->id,
                'count'        => $cobros->count(),
            ]);
            return;
        }

        // Fallback legacy: 1 pago único con método inferido del string reference_payment
        \App\Models\Tenant\SaleNotePayment::create([
            'sale_note_id'           => $saleNote->id,
            'date_of_payment'        => now()->toDateString(),
            'payment_method_type_id' => $this->resolvePaymentMethod($order),
            'has_card'               => false,
            'card_brand_id'          => null,
            'reference'              => $order->reference_payment,
            'change'                 => null,
            'payment'                => $saleNote->total,
        ]);
    }

    /**
     * El cliente de la nota de venta.
     *
     * ── Por qué esto cambió, y por qué importa ────────────────────────────
     *
     * Esta función SOLO buscaba: si el pedido no traía `person_id` y el cliente
     * no estaba ya en la cartera, devolvía null. Y `sale_notes.customer_id` es
     * NOT NULL, así que la nota reventaba con un 1048 que el `catch` de
     * `generate()` convertía en un `Log::error` y un `return null` mudo.
     *
     * O sea: la generación automática de notas de venta llevaba fallando en
     * silencio para todo pedido cuyo comprador no estuviera fichado. En
     * carolayimport son los 703, ninguno con `person_id`. Ese es el motivo real
     * de que 1.040 pedidos hayan producido UNA nota de venta.
     *
     * Ahora se delega en `Person::resolveCustomer()`, que es la única
     * implementación de «resolver el cliente» del sistema —la misma que usan la
     * Guía de Remisión, el espejo del encargo y el alta manual— y que SÍ crea la
     * ficha cuando hay documento, sin pisar la de una persona que ya existe.
     *
     * Sigue devolviendo null sin documento: es una decisión tomada y SUNAT lo
     * exige. Quien llame debe decirlo, no tragárselo.
     */
    protected function resolveCustomer(Order $order): ?Person
    {
        // Factura a otra empresa: recibe una persona (DNI) y se factura a un
        // RUC (alta manual, «RUC para la factura»). El documento va a la
        // empresa; la entrega sigue a nombre de quien recibe.
        if ($empresa = $this->empresaFacturada($order)) {
            return Person::resolveCustomer($empresa['numero'], $empresa['nombre'] ?? null, []);
        }

        if ($order->person_id) {
            $ficha = Person::find($order->person_id);

            if ($ficha) {
                return $ficha;
            }
        }

        $customer = $this->getCustomerArray($order) ?: [];

        // El checkout, Saga y el alta manual no usan la misma clave.
        $numero = $customer['numero']
            ?? $customer['number']
            ?? $customer['numero_documento']
            ?? null;

        $nombre = $customer['apellidos_y_nombres_o_razon_social']
            ?? $customer['nombre']
            ?? $customer['name']
            ?? null;

        return Person::resolveCustomer($numero, $nombre, [
            'telephone' => $customer['telefono'] ?? $customer['phone'] ?? null,
            'address'   => $customer['direccion'] ?? $customer['address'] ?? null,
            'email'     => $customer['correo_electronico'] ?? $customer['email'] ?? null,
        ]);
    }

    /** RUC y razón social a los que se factura, si no son los del cliente. */
    protected function empresaFacturada(Order $order): ?array
    {
        $bc = $order->billing_customer ?? null;
        if (is_string($bc)) {
            $bc = json_decode($bc, true);
        }
        $numero = preg_replace('/\D+/', '', (string) (($bc ?? [])['numero'] ?? ''));
        if (($order->billing_document_type_id ?? null) !== '01' || strlen($numero) !== 11) {
            return null;
        }

        return ['numero' => $numero, 'nombre' => trim((string) ($bc['nombre'] ?? '')) ?: null];
    }

    protected function resolvePaymentMethod(Order $order): string
    {
        $ref = strtolower($order->reference_payment ?? '');

        if (str_contains($ref, 'culqi') || str_contains($ref, 'card') || str_contains($ref, 'tarjeta')) {
            return '02'; // Credit/Debit card
        }
        if (str_contains($ref, 'transfer')) {
            return '03'; // Transfer
        }

        return '01'; // Cash (default)
    }

    /**
     * Get customer data as associative array from Order.
     */
    protected function getCustomerArray(Order $order): ?array
    {
        $customer = $order->customer;

        if (is_object($customer)) {
            return (array) $customer;
        }
        if (is_array($customer)) {
            return $customer;
        }
        if (is_string($customer)) {
            return json_decode($customer, true);
        }

        return null;
    }

    /**
     * Get items data as array from Order.
     */
    protected function getItemsArray(Order $order): ?array
    {
        $items = $order->items;

        if (is_object($items)) {
            return json_decode(json_encode($items), true);
        }
        if (is_array($items)) {
            return $items;
        }
        if (is_string($items)) {
            return json_decode($items, true);
        }

        return null;
    }

    /**
     * Determina si el pedido fue de recojo en tienda.
     */
    protected function isPickupOrder(Order $order, ?array $customerData = null): bool
    {
        $customerData = $customerData ?? $this->getCustomerArray($order) ?? [];
        $address = strtolower(trim((string)($customerData['direccion'] ?? $order->shipping_address ?? '')));
        return $address === 'recojo en tienda';
    }
}
