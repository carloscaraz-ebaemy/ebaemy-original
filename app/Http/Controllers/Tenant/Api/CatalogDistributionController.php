<?php

namespace App\Http\Controllers\Tenant\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant\CatalogDistributionTarget;
use App\Services\Tenant\CatalogDistributionSalesService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Endpoint que recibe los avisos de venta de las tiendas hijas (PRO 9).
 *
 *   POST /api/catalog-distribution/sales
 *   Cabecera: X-Catalog-Token = el mismo token configurado para esa hija.
 *
 * No permite nada más: ni leer productos, ni clientes, ni ventas del padre.
 */
class CatalogDistributionController extends Controller
{
    protected function target(Request $request): ?CatalogDistributionTarget
    {
        $token = (string) ($request->header('X-Catalog-Token') ?: $request->bearerToken());
        if ($token === '') return null;
        foreach (CatalogDistributionTarget::active()->get() as $t) {
            if (hash_equals((string) $t->token, $token)) return $t;
        }
        return null;
    }

    public function sales(Request $request)
    {
        $target = $this->target($request);
        if (!$target) {
            return response()->json(['ok' => false, 'message' => 'Token inválido o destino desactivado'], 401);
        }
        try {
            $res = (new CatalogDistributionSalesService())->apply($target, $request->all());
            return response()->json([
                'ok' => $res['ok'], 'status' => $res['status'], 'message' => $res['message'],
                'lines' => $res['sale'] ? $res['sale']->lines : [],
            ], $res['ok'] ? 200 : 422);
        } catch (\Throwable $e) {
            Log::error('CatalogDistribution sales', ['error' => $e->getMessage()]);
            return response()->json(['ok' => false, 'message' => 'No se pudo aplicar el aviso: ' . $e->getMessage()], 500);
        }
    }
}
