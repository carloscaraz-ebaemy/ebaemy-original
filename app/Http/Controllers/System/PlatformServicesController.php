<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Services\System\PlatformServices;
use Illuminate\Http\Request;

/**
 * SuperAdmin → Servicios y costos: qué servicios externos usa la plataforma,
 * si están activos, cuánto consumen y cuánto se pagan al mes.
 */
class PlatformServicesController extends Controller
{
    public function index()
    {
        $services = PlatformServices::all();
        $totals   = PlatformServices::totals($services);
        $ready    = PlatformServices::available();

        return view('system.platform_services.index', compact('services', 'totals', 'ready'));
    }

    /** Guarda lo anotado de un servicio del catálogo (por clave). */
    public function update(Request $request, string $key)
    {
        PlatformServices::save($key, null, $this->fields($request, false));

        return back()->with('ps_message', 'Guardado.')->withFragment('svc-' . $key);
    }

    /** Alta o edición de un servicio agregado a mano. */
    public function storeCustom(Request $request)
    {
        $id = $request->integer('id') ?: null;
        PlatformServices::save(null, $id, $this->fields($request, true));

        return redirect()->route('system.platform_services.index')->with('ps_message', $id ? 'Servicio actualizado.' : 'Servicio agregado.');
    }

    public function destroyCustom(int $id)
    {
        PlatformServices::deleteCustom($id);

        return redirect()->route('system.platform_services.index')->with('ps_message', 'Servicio eliminado.');
    }

    private function fields(Request $request, bool $custom): array
    {
        $rules = [
            'billing'     => 'required|in:' . implode(',', array_keys(PlatformServices::BILLING)),
            'cost_amount' => 'nullable|numeric|min:0|max:99999999',
            'currency'    => 'required|in:USD,PEN',
            'renewal_day' => 'nullable|integer|min:1|max:31',
            'billing_url' => 'nullable|url|max:300',
            'notes'       => 'nullable|string|max:500',
        ];
        if ($custom) {
            $rules += [
                'name'     => 'required|string|max:120',
                'provider' => 'nullable|string|max:120',
                'category' => 'required|in:' . implode(',', array_keys(PlatformServices::CATEGORIES)),
                'purpose'  => 'nullable|string|max:300',
            ];
        }

        $data = $request->validate($rules, [], [
            'cost_amount' => 'costo', 'renewal_day' => 'día de cobro', 'billing_url' => 'enlace de facturación',
            'name' => 'nombre', 'billing' => 'tipo de cobro',
        ]);

        // Coma decimal («69,90») como la escriben en Perú.
        if (isset($data['cost_amount'])) {
            $data['cost_amount'] = (float) str_replace(',', '.', (string) $data['cost_amount']);
        }

        return $data;
    }
}
