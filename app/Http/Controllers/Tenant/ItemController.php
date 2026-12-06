<?php
namespace App\Http\Controllers\Tenant;

use Illuminate\Support\Facades\DB;
use App\Exports\DigemidItemExport;
use App\Exports\ItemExport;
use App\Exports\ItemExportWp;
use App\Exports\ItemExtraDataExport;
use App\Http\Controllers\Controller;
use App\Http\Controllers\PdfUnionController;
use App\Http\Controllers\SearchItemController;
use App\Http\Requests\Tenant\ItemRequest;
use App\Http\Resources\Tenant\ItemCollection;
use App\Http\Resources\Tenant\ItemResource;
use App\Imports\CatalogImport;
use App\Imports\ItemsImport;
use App\Imports\ItemsImportRestaurant;
use App\Models\Tenant\Catalogs\AffectationIgvType;
use App\Models\Tenant\Catalogs\AttributeType;
use App\Models\Tenant\Catalogs\CatColorsItem;
use App\Models\Tenant\Catalogs\CatItemMoldCavity;
use App\Models\Tenant\Catalogs\CatItemMoldProperty;
use App\Models\Tenant\Catalogs\CatItemPackageMeasurement;
use App\Models\Tenant\Catalogs\CatItemProductFamily;
use App\Models\Tenant\Catalogs\CatItemStatus;
use App\Models\Tenant\Catalogs\CatItemUnitBusiness;
use App\Models\Tenant\Catalogs\CatItemUnitsPerPackage;
use App\Models\Tenant\Catalogs\ChargeDiscountType;
use App\Models\Tenant\Catalogs\CurrencyType;
use App\Models\Tenant\Catalogs\OperationType;
use App\Models\Tenant\Catalogs\PriceType;
use App\Models\Tenant\Catalogs\SystemIscType;
use App\Models\Tenant\Catalogs\Tag;
use App\Models\Tenant\Catalogs\UnitType;
use App\Models\Tenant\CatItemSize;
use App\Models\Tenant\Company;
use App\Models\Tenant\Configuration;
use App\Models\Tenant\Establishment;
use App\Models\Tenant\Item;
use App\Models\Tenant\ItemImage;
use App\Models\Tenant\PricingSettings;
use App\Services\Tenant\Catalog\ItemDeletionService;
use App\Services\Tenant\Pricing\PriceCalculator;
use App\Models\Tenant\ItemMovement;
use App\Models\Tenant\ItemSupply;
use App\Models\Tenant\ItemTag;
use App\Models\Tenant\ItemUnitType;
use App\Models\Tenant\ItemWarehousePrice;
use App\Models\Tenant\Warehouse;
use App\Traits\OfflineTrait;
use Barryvdh\DomPDF\Facade\Pdf as PDF;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Excel;
use Modules\Account\Models\Account;
use Modules\Digemid\Models\CatDigemid;
use Modules\Finance\Helpers\UploadFileHelper;
use Modules\Inventory\Models\ItemWarehouse;
use Modules\Item\Models\Brand;
use Modules\Item\Models\Category;
use Modules\Item\Models\ItemLot;
use Modules\Item\Models\ItemLotsGroup;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use setasign\Fpdi\Fpdi;
use Modules\Inventory\Models\InventoryConfiguration;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Modules\Item\Http\Controllers\EditorTagController;
use Modules\Item\Models\TagTemplate;
use App\Jobs\Tenant\ProcessProductImageJob;
use App\Services\Tenant\ImageProcessingService;

class ItemController extends Controller
{
    use OfflineTrait;

    public function index()
    {
        $type = 'PRODUCTS';
        return view('tenant.items.index', compact('type'));
    }

    public function indexServices()
    {
        $type = 'ZZ';
        return view('tenant.items.index', compact('type'));
    }

    public function index_ecommerce()
    {
        return view('tenant.items_ecommerce.index');
    }

    public function columns()
    {
        return [
            // Búsqueda global (default): un solo cuadro que cruza nombre, códigos,
            // modelo, marca y categoría a la vez. Resuelta en getRecords (case 'all').
            'all' => '🔎 Todos los campos',
            'description' => 'Nombre',
            'internal_id' => 'Código interno',
            'barcode' => 'Código de barras',
            // El SKU y el código de barras de una variante viven en
            // item_variants, no en items. Sin estas dos entradas, escanear el
            // código de una talla en Productos devolvía cero resultados —sin
            // error, simplemente vacío— aunque el dato estuviera guardado.
            'variant_sku' => 'SKU de variante',
            'variant_barcode' => 'Cód. barras de variante',
            'model' => 'Modelo',
            'brand' => 'Marca',
            'date_of_due' => 'Fecha vencimiento',
            'lot_code' => 'Código lote',
            'active' => 'Habilitados',
            'inactive' => 'Inhabilitados',
            'category' => 'Categoria'
        ];
    }

    /**
     * Lista simple de productos para asignación a canales marketplace.
     */
    public function recordsAllSimple()
    {
        $items = Item::where('apply_store', 1)
            ->select('id', 'internal_id', 'description', 'sale_unit_price', 'stock', 'has_variants', 'image', 'image_small')
            ->orderBy('description')
            ->limit(500)
            ->get();

        return response()->json(['data' => $items]);
    }

    public function records(Request $request)
    {

        // dd($request->all());
        $records = $this->getRecords($request);

        return new ItemCollection($records->paginate(config('tenant.items_per_page')));
    }


    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function getRecords(Request $request)
    {

        $isEcommerce = filter_var($request->query('isEcommerce'), FILTER_VALIDATE_BOOLEAN);
        // $records = Item::whereTypeUser()->whereNotIsSet();
        $records = $this->getInitialQueryRecords($isEcommerce, $request->isRestaurant ?? false);

        $sortField = $request->get('sort_field', 'id');
        $sortDirection = $request->get('sort_direction', 'desc');

        switch ($request->column)
        {

            // Búsqueda global "más diversa": cada palabra debe aparecer en AL MENOS
            // uno de los campos (nombre/códigos/modelo/marca/categoría). Las palabras
            // se combinan con AND entre sí → "waflera corazon" exige ambas. El `like`
            // hereda la insensibilidad a acentos de la colación (utf8_*_ci).
            case 'all':
                $term = trim((string) $request->value);
                if ($term !== '') {
                    $tokens = $records->getModel()->getSearchValues($term);
                    $records->where(function ($outer) use ($tokens) {
                        foreach ($tokens as $tok) {
                            $outer->where(function ($q) use ($tok) {
                                $q->where('description', 'like', "%{$tok}%")
                                  ->orWhere('internal_id', 'like', "%{$tok}%")
                                  ->orWhere('item_code', 'like', "%{$tok}%")
                                  ->orWhere('barcode', 'like', "%{$tok}%")
                                  ->orWhere('model', 'like', "%{$tok}%")
                                  ->orWhereHas('brand', function ($b) use ($tok) {
                                      $b->where('name', 'like', "%{$tok}%");
                                  })
                                  ->orWhereHas('category', function ($c) use ($tok) {
                                      $c->where('name', 'like', "%{$tok}%");
                                  })
                                  // Variantes: el SKU y el código de barras de
                                  // una talla concreta también identifican al
                                  // producto. Solo las activas: una combinación
                                  // retirada no debe devolver resultados.
                                  ->orWhereHas('variants', function ($v) use ($tok) {
                                      $v->where(function ($q2) use ($tok) {
                                          $q2->where('sku', 'like', "%{$tok}%")
                                             ->orWhere('barcode', 'like', "%{$tok}%");
                                      });
                                  });
                            });
                        }
                    });
                }
                break;

            case 'brand':
                $records->whereHas('brand',function($q) use($request){
                                    $q->where('name', 'like', "%{$request->value}%");
                                });
                break;
            case 'category':
                $records->whereHas('category',function($q) use($request){
                                    $q->where('name', 'like', "%{$request->value}%");
                                });
                break;

            case 'variant_sku':
                $records->whereHas('variants', function ($v) use ($request) {
                    $v->where('sku', 'like', "%{$request->value}%");
                });
                break;

            case 'variant_barcode':
                $records->whereHas('variants', function ($v) use ($request) {
                    $v->where('barcode', 'like', "%{$request->value}%");
                });
                break;

            case 'active':
                $records->whereIsActive();
                break;

            case 'inactive':
                $records->whereIsNotActive();
                break;

            default:
                if($request->has('column'))
                {
                    $col = $request->column;
                    // Validar: debe ser string no numérico para evitar SQL "column '0'"
                    $validColumns = array_keys($this->columns());
                    if (is_string($col) && in_array($col, $validColumns, true)) {
                        if($this->applyAdvancedRecordsSearch() && $col === 'description')
                        {
                            if($request->value) $records->whereAdvancedRecordsSearch($col, $request->value);
                        }
                        else
                        {
                            $records->where($col, 'like', "%{$request->value}%");
                        }
                    }
                }
                break;
        }

        // ── Filtros de negocio ──────────────────────────────────────────────
        //
        // Acumulables entre sí y con la búsqueda: son facetas, no una elección
        // única. Antes solo había búsqueda por texto, así que las preguntas que
        // de verdad se hacen a diario —qué se agotó, qué vendo con poco margen—
        // no se podían responder desde el panel.
        $this->applyBusinessFilters($records, $request);

        if ($request->has('show_disabled')) {
            switch ($request->show_disabled) {
                case 'enabled':
                    $records->where('active', 1);
                    break;
                case 'disabled':
                    $records->where('active', 0);
                    break;
                // no hacer nada si es 'all'
            }
        }
        if ($request->type) {
            if($request->type ==='PRODUCTS') {
                // listar solo productos en la lista de productos
                $records->whereNotService();
            }else{
                $records->whereService();
            }
        }
        $isPharmacy = false;
        if($request->has('isPharmacy') ){
            $isPharmacy = ($request->isPharmacy==='true')?true:false;
        }
        if($isPharmacy == true){
            $records->Pharmacy()
                ->with(['cat_digemid']);
        }

        $isRestaurant = $request->has('isRestaurant') && $request->isRestaurant === 'true';
        $isEcommerce = $request->has('isEcommerce') && $request->isEcommerce === 'true';

        if ($request->has('list_value')) {
            switch ($request->list_value) {
                case 'visible':
                    if ($isRestaurant) {
                        $records->where('apply_restaurant', 1);
                    }
                    if ($isEcommerce) {
                        $records->where('apply_store', 1);
                    }
                    break;

                case 'hidden':
                    if ($isRestaurant) {
                        $records->where('apply_restaurant', 0);
                    }
                    if ($isEcommerce) {
                        $records->where('apply_store', 0);
                    }
                    break;

                case 'with_supplies':
                    if ($isRestaurant) {
                        $records->whereHas('restaurantItemSupplies');
                    }
                    break;
            }
        }

        // Filtro por canal de venta (Fase 5 unificación UX).
        // No depende de isEcommerce/isRestaurant — funciona en ambos listados.
        if ($request->filled('channel_filter')) {
            switch ($request->input('channel_filter')) {
                case 'in_store':
                    $records->where('apply_store', 1);
                    break;
                case 'in_marketplace':
                    $records->where('marketplace_publishable', 1)
                            ->where('mp_status', 'active');
                    break;
                case 'pending_mp':
                    $records->where('marketplace_publishable', 1)
                            ->where(function ($q) {
                                $q->whereNull('mp_status')->orWhere('mp_status', 'pending');
                            });
                    break;
                case 'paused_mp':
                    $records->where('marketplace_publishable', 1)
                            ->where('mp_status', 'paused');
                    break;
                case 'rejected_mp':
                    $records->where('mp_status', 'rejected');
                    break;
                case 'unpublished':
                    // "Sin publicar" = NO visible en la tienda online (apply_store
                    // 0/null), sin importar el marketplace. Antes exigía además no
                    // estar en marketplace, lo que ocultaba productos que el usuario
                    // sí considera "sin publicar en su tienda".
                    $records->where(function ($q) {
                        $q->where('apply_store', 0)->orWhereNull('apply_store');
                    });
                    break;

                // Estado en Saga Falabella (mapeo en marketplace_products del canal).
                case 'in_saga':
                case 'saga_pending':
                case 'saga_error':
                    $statusMap = ['in_saga' => 'synced', 'saga_pending' => 'pending', 'saga_error' => 'error'];
                    $ids = $this->sagaItemIdsByStatus($statusMap[$request->input('channel_filter')]);
                    $records->whereIn('id', $ids ?: [-1]); // [-1] = ninguno (lista vacía)
                    break;

                // Publicado (tienda o marketplace) pero sin texto para el comprador.
                case 'no_description':
                    $records->where(function ($q) {
                                $q->where('apply_store', 1)
                                  ->orWhere(fn ($m) => $m->where('marketplace_publishable', 1)->where('mp_status', 'active'));
                            })
                            ->whereRaw($this->sinDescripcionSql());
                    break;

                // Inventario (columna stock, la misma "Stock General" que se lista).
                case 'no_stock':
                    $records->where('stock', '<=', 0);
                    break;
                case 'with_stock':
                    $records->where('stock', '>', 0);
                    break;

                // Oferta vigente: precio tachado (compare_at_price) mayor al de venta
                // y dentro del rango de fechas (o sin fechas = siempre vigente).
                case 'on_offer':
                    $records->whereColumn('compare_at_price', '>', 'sale_unit_price')
                            ->where(function ($q) {
                                $q->whereNull('compare_at_from')->orWhere('compare_at_from', '<=', now());
                            })
                            ->where(function ($q) {
                                $q->whereNull('compare_at_until')->orWhere('compare_at_until', '>=', now());
                            });
                    break;
            }
        }

        return $records->orderBy($sortField, $sortDirection);

    }


    /**
     *
     * Aplicar filtros iniciales a la consulta
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function getInitialQueryRecords($isEcommerce, $isRestaurant)
    {

        if(Configuration::getRecordIndividualColumn('list_items_by_warehouse') && !$isEcommerce)
        {
            $records = Item::with(['item_type', 'unit_type', 'currency_type', 'warehouses', 'item_unit_types', 'tags'])->whereWarehouse()->whereNotIsSet();
        }
        else
        {   
            if($isRestaurant === "true")
            {
                $records = Item::with(['item_type', 'unit_type', 'currency_type', 'warehouses', 'item_unit_types', 'tags'])->whereTypeUser();
            } else {
                $records = Item::with(['item_type', 'unit_type', 'currency_type', 'warehouses', 'item_unit_types', 'tags'])->whereTypeUser()->whereNotIsSet();
            }
        }

        return $records;
    }


    public function create()
    {
        return view('tenant.items.form');
    }

    /**
     * Facetas de negocio del listado de productos.
     *
     * Cada una se salta si no viene en la petición, así que son acumulables y
     * el orden no importa. Las que dependen de variantes se resuelven con
     * whereHas sobre la relación de variantes ACTIVAS: un producto cuyo padre
     * marca 20 unidades puede tener la talla 38 en cero, y esa es justo la
     * pregunta que el encargado de reposición necesita hacer.
     */
    private function applyBusinessFilters($records, Request $request): void
    {
        // Con o sin variantes.
        if ($request->filled('has_variants')) {
            $records->where('has_variants', filter_var($request->has_variants, FILTER_VALIDATE_BOOLEAN) ? 1 : 0);
        }

        // Rango de precio. Para un producto con variantes, "su precio" es el
        // rango de las variantes, así que basta con que ALGUNA caiga dentro:
        // filtrar por el precio del padre escondería el modelo entero porque
        // una talla cara quedó fuera del tope.
        $priceMin = $request->filled('price_min') ? (float) $request->price_min : null;
        $priceMax = $request->filled('price_max') ? (float) $request->price_max : null;

        if ($priceMin !== null || $priceMax !== null) {
            $records->where(function ($q) use ($priceMin, $priceMax) {
                $q->where(function ($simple) use ($priceMin, $priceMax) {
                    $simple->where('has_variants', 0);
                    if ($priceMin !== null) $simple->where('sale_unit_price', '>=', $priceMin);
                    if ($priceMax !== null) $simple->where('sale_unit_price', '<=', $priceMax);
                })->orWhere(function ($conVar) use ($priceMin, $priceMax) {
                    $conVar->where('has_variants', 1)
                        ->whereHas('variants', function ($v) use ($priceMin, $priceMax) {
                            // COALESCE: la variante sin precio propio hereda el
                            // del padre, y debe filtrarse por el valor heredado.
                            $precio = 'COALESCE(item_variants.sale_unit_price, (SELECT sale_unit_price FROM items WHERE items.id = item_variants.item_id))';
                            if ($priceMin !== null) $v->whereRaw("{$precio} >= ?", [$priceMin]);
                            if ($priceMax !== null) $v->whereRaw("{$precio} <= ?", [$priceMax]);
                        });
                });
            });
        }

        // Margen por debajo de un umbral. Se calcula sobre el PRECIO de venta
        // (margen sobre venta, la fórmula canónica de PriceCalculator), no
        // sobre el costo. Solo tiene sentido con costo cargado: sin costo el
        // margen sería 100 % y ensuciaría el resultado con datos que faltan.
        if ($request->filled('margin_below')) {
            $umbral = (float) $request->margin_below;
            $records->where('purchase_unit_price', '>', 0)
                    ->where('sale_unit_price', '>', 0)
                    ->whereRaw(
                        '((sale_unit_price - (purchase_unit_price * (1 + COALESCE(landed_cost_extra_pct,0)/100))) / sale_unit_price) * 100 < ?',
                        [$umbral]
                    );
        }

        // Agotados. Con variantes, agotado = TODAS sus variantes activas en
        // cero; si queda una talla con stock el producto sigue vendible.
        if ($request->boolean('out_of_stock')) {
            $records->where(function ($q) {
                $q->where(function ($simple) {
                    $simple->where('has_variants', 0)->where('stock', '<=', 0);
                })->orWhere(function ($conVar) {
                    $conVar->where('has_variants', 1)
                           ->whereDoesntHave('variants', fn($v) => $v->where('stock', '>', 0));
                });
            });
        }

        // Alguna variante agotada, aunque el producto no lo esté. Es la pregunta
        // de reposición: "¿a qué modelo le falta una talla?".
        if ($request->boolean('any_variant_out_of_stock')) {
            $records->where('has_variants', 1)
                    ->whereHas('variants', fn($v) => $v->where('stock', '<=', 0));
        }

        // Stock bajo: por debajo del mínimo configurado en el producto.
        if ($request->boolean('low_stock')) {
            $records->where('stock_min', '>', 0)
                    ->whereColumn('stock', '<=', 'stock_min')
                    ->where('stock', '>', 0);
        }
    }

    public function tables()
    {
        $unit_types = UnitType::whereActive()->orderByDescription()->get();
        $currency_types = CurrencyType::whereActive()->orderByDescription()->get();
        $attribute_types = AttributeType::whereActive()->orderByDescription()->get();
        $system_isc_types = SystemIscType::whereActive()->orderByDescription()->get();
        $affectation_igv_types = AffectationIgvType::whereActive()->get();
        $warehouses = Warehouse::all();
        $accounts = Account::all();
        $tags = Tag::all();
        $categories = Category::all();
        $brands = Brand::all();
        $configuration= Configuration::first();
        /** Informacion adicional */
        $colors = collect([]);
        $CatItemStatus=$colors;
        $CatItemUnitBusiness = $colors;
        $CatItemMoldCavity = $colors;
        $CatItemPackageMeasurement =$colors;
        $CatItemUnitsPerPackage = $colors;
        $CatItemMoldProperty = $colors;
        $CatItemProductFamily= $colors;
        $CatItemSize= $colors;
        if($configuration->isShowExtraInfoToItem()){
            $colors = CatColorsItem::all();
            $CatItemStatus= CatItemStatus::all();
            $CatItemSize= CatItemSize::all();
            $CatItemUnitBusiness = CatItemUnitBusiness::all();
            $CatItemMoldCavity = CatItemMoldCavity::all();
            $CatItemPackageMeasurement = CatItemPackageMeasurement::all();
            $CatItemUnitsPerPackage = CatItemUnitsPerPackage::all();
            $CatItemMoldProperty = CatItemMoldProperty::all();
            $CatItemProductFamily= CatItemProductFamily::all();
        }
        /** Informacion adicional */
        $configuration = $configuration->getCollectionData();
        $inventory_configuration = InventoryConfiguration::firstOrFail();
        /*
        $configuration = Configuration::select(
            'affectation_igv_type_id',
            'is_pharmacy',
            'show_extra_info_to_item'
        )->firstOrFail();
        */
        return compact(
            'unit_types',
            'currency_types',
            'attribute_types',
            'system_isc_types',
            'affectation_igv_types',
            'warehouses',
            'accounts',
            'tags',
            'categories',
            'brands',
            'configuration',
            'colors',
            'CatItemSize',
            'CatItemMoldCavity',
            'CatItemMoldProperty',
            'CatItemUnitBusiness',
            'CatItemStatus',
            'CatItemPackageMeasurement',
            'CatItemProductFamily',
            'CatItemUnitsPerPackage',
            'inventory_configuration'
        );
    }

    public function record($id)
    {
        $record = new ItemResource(Item::with(['item_type', 'unit_type', 'currency_type', 'warehouses', 'item_unit_types', 'tags', 'item_lots'])->findOrFail($id));

        return $record;
    }

    public function store(ItemRequest $request) {


        $id = $request->input('id');
        if (!$request->barcode) {
            if ($request->internal_id) {
                $request->merge(['barcode' => $request->internal_id]);
            }
        }
        $item = Item::firstOrNew(['id' => $id]);
        $item->item_type_id = '01';
        $item->amount_plastic_bag_taxes = Configuration::firstOrFail()->amount_plastic_bag_taxes;
        if ($request->has('date_of_due')) {
            $time = $request->date_of_due;
            $date = null;
            if (isset($time['date'])) {
                $date = $time['date'];
                if (!empty($date)) {
                    $request->merge(['date_of_due' => Carbon::createFromFormat('Y-m-d H:i:s.u', $date)]);
                }
            }
        }
        $current_lot = null;
        if(!empty($item->id)){
            $current_lot = ItemLotsGroup::where([
                'code' => $item->lot_code,
                'item_id'=>$item->id
            ])->first();
        }

        // Preservar imagen actual ANTES del fill() para no perderla si no se sube una nueva
        $existingImage       = $item->image;
        $existingImageMedium = $item->image_medium;
        $existingImageSmall  = $item->image_small;

        // Snapshot del flag marketplace antes del fill() — si cambia con save(),
        // disparamos sync al central para reflejarlo en marketplace_listings.
        $mpPublishableBefore = (bool) $item->marketplace_publishable;

        // Si el item tiene variantes, items.stock es DERIVADO (suma de variantes
        // vía ItemVariantService::propagateStock). Excluimos 'stock' del fill
        // para que el form del padre no sobrescriba el cálculo. Si el seller
        // quiere ajustar stock, debe hacerlo desde el dialog de variantes.
        // Ver skill ebaemy-stock-flow.
        if ($item->exists && (bool) $item->has_variants) {
            $item->fill($request->except(['stock']));
        } else {
            $item->fill($request->all());
        }

        // mp_status es NOT NULL en la BD (enum, default 'active'). El form del
        // producto envía mp_status=null cuando NO se publica al marketplace, y
        // bajo MySQL en modo estricto (producción) insertar un NULL explícito en
        // una columna NOT NULL lanza "Column 'mp_status' cannot be null" (1048).
        // En local (modo no-estricto) pasa desapercibido. Garantizamos siempre un
        // valor no-null: 'active' es el default histórico de la columna y es
        // inocuo si marketplace_publishable=false (el sync solo actúa cuando
        // publishable=true).
        if (empty($item->mp_status)) {
            $item->mp_status = 'active';
        }

        // Auto-mapping de categoría: el form rápido (items_ecommerce) ya no
        // muestra el campo `category_id` (interna del tenant) — solo el cascader
        // de la categoría oficial del marketplace. Si llega `marketplace_category_id`
        // y `category_id` está vacío, buscamos/creamos una `Category` con el
        // nombre del leaf de la categoría oficial. Los reportes y filtros
        // internos siguen funcionando porque `category_id` queda poblado.
        if (empty($item->category_id) && !empty($item->marketplace_category_id)) {
            try {
                $mpCat = \App\Models\System\MarketplaceCategory::query()
                    ->find($item->marketplace_category_id);
                if ($mpCat) {
                    // La clase es `Modules\Item\Models\Category`. Hasta el
                    // 2026-10-05 esto apuntaba a `App\Models\Tenant\Category`,
                    // que no existe, asi que el `catch` de abajo se comia un
                    // "Class not found" en CADA guardado y el auto-mapeo nunca
                    // llego a ejecutarse una sola vez.
                    $leafName = Category::normalizeName((string) $mpCat->name);
                    if ($leafName !== '') {
                        $cat = Category::whereRaw('LOWER(name) = ?', [mb_strtolower($leafName)])
                            ->first();
                        if (!$cat) {
                            // Nace colgando de «Sin clasificar» y oculta en el
                            // escaparate, igual que las del importador de Saga:
                            // esto solo existe para que `category_id` quede
                            // poblado de cara a los reportes y filtros internos,
                            // no para dar forma a la tienda. Una categoria que
                            // nace sola en la raiz es como `carolayimport` acabo
                            // con 164 de primer nivel.
                            $cat = Category::create([
                                'name'              => $leafName,
                                'parent_id'         => Category::unclassified()->id,
                                'visible_ecommerce' => false,
                            ]);
                        }
                        $item->category_id = $cat->id;
                    }
                }
            } catch (\Throwable $e) {
                \Log::warning('[ItemController::store] auto-map categoría falló', [
                    'mp_category_id' => $item->marketplace_category_id,
                    'error'          => $e->getMessage(),
                ]);
                // No abortamos el save — la categoría interna queda en NULL
                // y el item se guarda igual. Los reportes simplemente no
                // tendrán categoría hasta que el admin la asigne manualmente.
            }
        }

        // Gate de cuota: si está activando marketplace en este save y no estaba
        // antes, validar contra el límite del plan. Excluye el propio item del
        // conteo para evitar bloquearse a sí mismo en re-saves.
        // Si el gate (envios sin confirmar, cupo del plan) no deja publicar,
        // el producto se GUARDA IGUAL con el marketplace apagado y la
        // respuesta lo dice. Antes se devolvia el gate aqui mismo y la tienda
        // perdia toda la edicion (precio, fotos, variantes) por un check.
        $mpEnablingNow = $item->marketplace_publishable
            && $item->mp_status === 'active'
            && !$mpPublishableBefore;
        $mpBlocked = null;
        if ($mpEnablingNow && ($gate = $this->marketplaceShippingGate())) {
            $mpBlocked = $gate;
        }
        if ($mpEnablingNow && !$mpBlocked) {
            $quota = app(\App\Services\Tenant\MarketplaceQuotaService::class)
                ->canPublish(1, $item->exists ? (int) $item->id : null);

            if (!$quota['allowed']) {
                $mpBlocked = [
                    'message'       => $quota['reason'],
                    'limit_reached' => true,
                    'quota'         => $quota,
                ];
            }
        }
        if ($mpBlocked) {
            $item->marketplace_publishable = false;
        }

        $temp_path           = $request->input('temp_path');
        $processed_filename  = $request->input('processed_filename');
        if ($processed_filename) {
            // Flujo async (F2): el job ya procesó la imagen y nos llega el
            // filename final. No reprocesamos — solo asignamos al item.
            $item->image        = $processed_filename;
            $item->image_medium = $request->input('processed_filename_medium') ?: $processed_filename;
            $item->image_small  = $request->input('processed_filename_small')  ?: $processed_filename;
        } elseif ($temp_path) {
            // Flujo síncrono legacy: mantener imagen anterior mientras el bloque
            // post-save procesa con ImageProcessingService.
            $item->image        = $existingImage       ?: 'imagen-no-disponible.jpg';
            $item->image_medium = $existingImageMedium ?: 'imagen-no-disponible.jpg';
            $item->image_small  = $existingImageSmall  ?: 'imagen-no-disponible.jpg';
        } else {
            // Sin nueva imagen — restaurar la existente o asignar placeholder
            if ($existingImage && $existingImage !== '') {
                $item->image        = $existingImage;
                $item->image_medium = $existingImageMedium ?: $existingImage;
                $item->image_small  = $existingImageSmall  ?: $existingImage;
            } else {
                $item->image        = 'imagen-no-disponible.jpg';
                $item->image_medium = 'imagen-no-disponible.jpg';
                $item->image_small  = 'imagen-no-disponible.jpg';
            }
        }

        // «Hacer principal» una foto de la galería ya guardada: sus versiones
        // _medium/_small ya existen en disco (processAndStore las genera para
        // toda foto), así que basta con cambiar los nombres.
        $primaryGallery = null;
        if ($item->exists && $request->filled('primary_gallery_id') && !$temp_path && !$processed_filename) {
            $primaryGallery = ItemImage::where('item_id', $item->id)
                ->find((int) $request->input('primary_gallery_id'));
            if ($primaryGallery) {
                $item->image        = $primaryGallery->image;
                $item->image_medium = $this->existingImageVariant($primaryGallery->image, '_medium');
                $item->image_small  = $this->existingImageVariant($primaryGallery->image, '_small');
            }
        }

        $item->save();

        if ($primaryGallery) {
            $primaryGallery->delete();
        }

        // Red de seguridad: si el item tiene variantes, recalcular stock derivado
        // desde item_variant_warehouse para que items.stock e item_warehouse.stock
        // queden alineados aunque algún campo del request los hubiera tocado.
        // Ver skill ebaemy-stock-flow.
        if ($item->has_variants) {
            try {
                app(\App\Services\Tenant\ItemVariantService::class)
                    ->propagateStock($item->fresh());
            } catch (\Throwable $e) {
                \Log::warning('[ItemController::store] propagateStock falló', [
                    'item_id' => $item->id, 'error' => $e->getMessage(),
                ]);
            }
        }

        // Procesar imagen principal de forma síncrona
        if ($temp_path) {
            try {
                $rawName  = $request->input('image', '');
                $prefix   = $item->internal_id ?: Str::limit(Str::slug($item->description), 15, '');
                $baseName = ImageProcessingService::sanitizeFilename($rawName ?: 'item', $prefix);
                $result   = ImageProcessingService::processAndStore($temp_path, $baseName);

                if ($result['main'])   $item->image        = $result['main'];
                if ($result['medium']) $item->image_medium = $result['medium'];
                if ($result['small'])  $item->image_small  = $result['small'];
                $item->saveQuietly();
            } catch (\Throwable $e) {
                \Log::error('[ItemController::store] Error procesando imagen: ' . $e->getMessage());
            }
        }

        // La principal que se reemplazó pasa a la galería en vez de perderse.
        // Solo si de verdad cambió: si la nueva falló al procesarse, la
        // anterior sigue de principal y no debe duplicarse.
        if ($request->boolean('previous_primary_to_gallery')
            && $existingImage && $existingImage !== 'imagen-no-disponible.jpg'
            && $item->image !== $existingImage) {
            ItemImage::create(['item_id' => $item->id, 'image' => $existingImage]);
        }

        foreach ($request->item_unit_types as $value) {

            $item_unit_type = ItemUnitType::firstOrNew(['id' => $value['id']]);
            $item_unit_type->item_id = $item->id;
            $item_unit_type->description = $value['description'];
            $item_unit_type->unit_type_id = $value['unit_type_id'];
            $item_unit_type->quantity_unit = $value['quantity_unit'];
            $item_unit_type->price1 = $value['price1'];
            $item_unit_type->price2 = $value['price2'];
            $item_unit_type->price3 = $value['price3'];
            $item_unit_type->price_default = $value['price_default'];
            $item_unit_type->save();

            // migracion desarrollo sin terminar #1401
            if(!$value['barcode']) {
                $item_unit_type->barcode = $item_unit_type->id.$item_unit_type->unit_type_id.$item_unit_type->quantity_unit;
                $item_unit_type->save();
            }
            else {
                $item_unit_type->barcode = $value['barcode'];
                $item_unit_type->save();
            }
        }
        if (isset($request->supplies)) {
            foreach($request->supplies as $value){

                if(!isset($value['item_id'])) $value['item_id'] = $item->id;
                $itemSupply = ItemSupply::firstOrCreate(['id' => $value['id']],$value);
                $itemSupply->fill($value);
                $itemSupply->save();
            }
        }

        $configuration = Configuration::first();
        if($configuration->isShowExtraInfoToItem()){
            // Extra data
            if($request->has('colors')){
                $item->setItemColor($request->colors);
            }
            if($request->has('CatItemUnitsPerPackage')){
                $item->setItemUnitsPerPackage($request->CatItemUnitsPerPackage);
            }
            if($request->has('CatItemMoldCavity')){
                $item->setItemMoldCavity($request->CatItemMoldCavity);
            }
            if($request->has('CatItemMoldProperty')){
                $item->setItemMoldProperty($request->CatItemMoldProperty);
            }
            if($request->has('CatItemUnitBusiness')){
                $item->setItemUnitBusiness($request->CatItemUnitBusiness);
            }
            if($request->has('CatItemStatus')){
                $item->setItemStatus($request->CatItemStatus);
            }
            if($request->has('CatItemPackageMeasurement')){
                $item->setItemPackageMeasurement($request->CatItemPackageMeasurement);
            }
            if($request->has('CatItemProductFamily')){
                $item->setItemProductFamily($request->CatItemProductFamily);
            }
            if($request->has('CatItemSize')){
                $item->setItemSize($request->CatItemSize);
            }
            // Extra data
        }



        if ($request->tags_id) {
            ItemTag::destroy(   ItemTag::where('item_id', $item->id)->pluck('id'));
            foreach ($request->tags_id as $value) {
                ItemTag::create(['item_id' => $item->id,  'tag_id' => $value]);
                //$tag = ItemTag::where('item_id', $item->id)->where('tag_id', $value)->first();
            }
        }

        if (!$id) {

            // $item->lots()->delete();
            $establishment = Establishment::where('id', auth()->user()->establishment_id)->first();
            $warehouse = Warehouse::where('establishment_id',$establishment->id)->first();

            //$warehouse = WarehouseModule::find(auth()->user()->establishment_id);
            if($warehouse && !isset($request->warehouse_id)){
                $item->warehouse_id = $warehouse->id;
                $item->save();
            }

            $v_lots = isset($request->lots) ? $request->lots:[];

            foreach ($v_lots as $lot) {
                $item->lots()->create([
                    'date' => $lot['date'],
                    'series' => $lot['series'],
                    'item_id' => $item->id,
                    'warehouse_id' => $warehouse ? $warehouse->id:null,
                    'has_sale' => false,
                    'state' => $lot['state'],
                ]);
            }
            $lots_enabled = isset($request->lots_enabled) ? $request->lots_enabled:false;
            $stock = (int)$request->stock;

            if ($lots_enabled && $stock > 0) {
                ItemLotsGroup::create([
                    'code'  => $request->lot_code,
                    'quantity'  => $request->stock,
                    'date_of_due'  => $request->date_of_due,
                    'item_id' => $item->id
                ]);
            }
        } else {
            /*
            $item->lots()->delete();
            $establishment = Establishment::where('id', auth()->user()->establishment_id)->first();
            $warehouse = Warehouse::where('establishment_id',$establishment->id)->first();
            $v_lots = isset($request->lots) ? $request->lots:[];
            foreach ($v_lots as $lot) {
                if ($lot['deleted'] == true) {
                    ItemLot::find($lot['id'])->delete();
                } else {
                    if ( isset( $lot['id'] )) {
                        ItemLot::find($lot['id'])->update([
                            'date' => $lot['date'],
                            'series' => $lot['series'],
                            'state' => $lot['state'],
                        ]);
                    } else {
                        $item->lots()->create([
                            'date' => $lot['date'],
                            'series' => $lot['series'],
                            'item_id' => $item->id,
                            'warehouse_id' => $warehouse ? $warehouse->id:null,
                            'has_sale' => false,
                            'state' => $lot['state'],
                        ]);
                    }
                }
            }
            */
            /****************************** SECCION PARA SEIRES EN ITEMLOT **********************************************/
            $establishment = Establishment::where('id', auth()->user()->establishment_id)->first();
            $warehouse = Warehouse::where('establishment_id',$establishment->id)->first();
            $v_lots = isset($request->lots) ? $request->lots:[];
            foreach ($v_lots as $lot) {
                /**
                 * @var  ItemLot $temp_serie
                 * @var Int $lot_id
                 * @var Bool $delete
                 */
                $lot_id = isset($lot['id'])? (int) $lot['id']:0;
                $delete = isset($lot['deleted'])?(boolean)$lot['deleted']:false;
                if($lot_id != 0){
                    $temp_serie = ItemLot::find($lot_id);
                    if(!empty($temp_serie)){
                        if($delete == true){
                            $temp_serie->delete();
                        }else{
                            $temp_serie
                                ->setDate($lot['date'])
                                ->setSeries($lot['series'])
                                ->setState($lot['state'])
                                ->push();
                        }
                    }
                }else{
                    $temp_serie = new ItemLot([
                        'date' => $lot['date'],
                        'series' => $lot['series'],
                        'item_id' => $item->id,
                        'warehouse_id' => $warehouse ? $warehouse->id:null,
                        'has_sale' => false,
                        'state' => $lot['state'],
                    ]);
                    $temp_serie->push();
                }
            }

            $lots_enabled = isset($request->lots_enabled) ? $request->lots_enabled:false;
            /****************************** SECCION PARA LOTE EN ITEM LOT_CODE ******************************************/
            if ($lots_enabled and !empty($request->lot_code)) {
                if(empty($current_lot)){
                    $current_lot = new ItemLotsGroup([
                        'code' => $item->lot_code,
                        'item_id'=>$item->id,
                        'quantity' => $request->stock,
                         'date_of_due'=>$request->date_of_due,
                    ]);
                    $current_lot->push();
                }else{
                    $lotes = ItemLotsGroup::where([
                        'code'=>$current_lot->code,
                        // 'quantity',
                        // 'date_of_due',
                        'item_id'=>$item->id
                    ])->get();
                    /** @var ItemLotsGroup $lot */
                    foreach($lotes as $lot){
                        $lot
                            ->setCode($request->lot_code)
                            ->setDateOfDue($request->date_of_due)
                            ->push();
                    }
                }
                /*
                 ItemLotsGroup::where('item_id', $item->id)->delete();
                ItemLotsGroup::create([
                    'code'  => $request->lot_code,
                    'quantity'  => $request->stock,
                    'date_of_due'  => $request->date_of_due,
                    'item_id' => $item->id
                ]);
                */
            }
        }

        $multi_images = isset($request->multi_images) ? $request->multi_images : [];

        // Con selección múltiple llegan varias fotos a la vez y cada una se
        // procesa aquí: el límite de 30 s del request no alcanza.
        if (count($multi_images) > 2) {
            @set_time_limit(30 + 10 * count($multi_images));
        }

        foreach ($multi_images as $im) {
            try {
                // F2 async: si la imagen ya fue procesada por el job, usamos
                // ese filename directamente. Sin reprocesar.
                if (!empty($im['processed_filename'])) {
                    \App\Models\Tenant\ItemImage::create([
                        'item_id' => $item->id,
                        'image'   => $im['processed_filename'],
                    ]);
                    continue;
                }
                // Flujo síncrono legacy
                if (!empty($im['temp_path']) && !empty($im['filename'])) {
                    $result = ImageProcessingService::processAndStore($im['temp_path'], $im['filename']);
                    if ($result['main']) {
                        \App\Models\Tenant\ItemImage::create(['item_id' => $item->id, 'image' => $result['main']]);
                    }
                }
            } catch (\Throwable $e) {
                \Log::error('[ItemController] Error procesando imagen galería: ' . $e->getMessage());
            }
        }

        if (!$item->barcode) {
            $item->barcode = str_pad($item->id, 12, '0', STR_PAD_LEFT);
        }

        $item->update();

        // migracion desarrollo sin terminar #1401
        // $inventory_configuration = InventoryConfiguration::firstOrFail();

        // if($inventory_configuration->generate_internal_id == 1) {
        //     if(!$item->internal_id) {
        //         $items = Item::count();
        //         $item->internal_id = (string)($items + 1);
        //         $item->save();
        //     }
        // }

        $this->generateInternalId($item);

        /********************************* SECCION PARA PRECIO POR ALMACENES ******************************************/

        // Precios por almacenes
        // $warehouses = $request->warehouses;

        $this->createItemWarehousePrices($request, $item);

        // if ($warehouses) {
            // /** @var ItemWarehousePrice $price */

            // foreach ($warehouses as $warehouse) {
            //     $price = ItemWarehousePrice::where([
            //         'item_id' => $item->id,
            //         'warehouse_id' => $warehouse['id'],
            //     ])->first();
            //     if(empty($price)){
            //         $price = new ItemWarehousePrice([
            //             'item_id' => $item->id,
            //             'warehouse_id' => $warehouse['id'],
            //         ]) ;
            //     }
            //     $price
            //         ->setPrice($warehouse['price'])
            //         ->push();
            // }

            /*
            ItemWarehousePrice::where('item_id', $item->id)
                ->delete();

            foreach ($warehouses as $warehousePrice) {
                try {
                    $price = $warehousePrice['price'];
					if (is_numeric($warehousePrice['price'])) {
						ItemWarehousePrice::query()->insert([
							'item_id'      => $item->id,
							'warehouse_id' => $warehousePrice['id'],
							'price'        => $price,
						]);
					}
                } catch (\Throwable $th) {
                    \Log::error('No se pudo agregar el precio del producto al almacén ' . $warehousePrice['id']);
                }
            }
            */
        // }

        if ($id) {
            Cache::forget("item_{$id}");
            Log::info('Caché eliminada para el ítem actualizado:', ['item_id' => $id]);
        }

        // Sync al marketplace central si el flag cambió o si está publicado.
        // Si el usuario toggleó desde el form de edición, esto replica el efecto
        // que hace marketplaceToggle() pero sin duplicar la lógica.
        $mpPublishableAfter = (bool) $item->marketplace_publishable;
        if ($mpPublishableAfter !== $mpPublishableBefore || $mpPublishableAfter) {
            try {
                $hostname = app(\Hyn\Tenancy\Contracts\CurrentHostname::class);
                if ($hostname) {
                    app(\App\Services\System\MarketplaceListingSyncService::class)
                        ->syncItem($hostname->id, (int) $item->id);
                }
            } catch (\Throwable $e) {
                \Log::warning('ItemController::store marketplace sync falló', [
                    'item_id' => $item->id, 'error' => $e->getMessage(),
                ]);
            }
        }

        $response = [
            'success' => true,
            'message' => ($id)?'Producto editado con éxito':'Producto registrado con éxito',
            'id' => $item->id
        ];
        if ($mpBlocked) {
            // El producto quedo guardado; lo que no se pudo fue publicarlo.
            // `needs_shipping` / `limit_reached` los lee el formulario para
            // abrir Envios o avisar del cupo; `marketplace_blocked` evita que
            // el front lo confunda con un fallo del guardado.
            $response = array_merge($response, $mpBlocked, [
                'success'             => true,
                'marketplace_blocked' => true,
                'message'             => $response['message'] . '. No se publicó en ebaemy.com: ' . $mpBlocked['message'],
            ]);
        }

        return $response;
    }

    public function visibleMassive(Request $request)
    {
        $type_product = $request->input('resource');
        $column = $type_product === 'restaurant' ? 'apply_restaurant' : 'apply_store';

        try {
            $items = Item::whereNotNull('internal_id')
                ->where($column, 0);

            if ($type_product === 'restaurant') {
                $items->where(function ($q) {
                    $q->where('unit_type_id', '!=', 'ZZ')
                    ->orWhereExists(function ($sub) {
                        $sub->select(DB::raw(1))
                            ->from('restaurant_item_supplies')
                            ->whereColumn(
                                'restaurant_item_supplies.item_id',
                                'items.id'
                            );
                    });
                });
            }

            $items->update([
                $column => true
            ]);

            return [
                'success' => true,
                'message' => 'Todo los productos son visible en el restaurante'
            ];
        } catch (\Throwable $th) {
            return [
                'success' => false,
                'message' => $th->getMessage()
            ];
        }

    }
    /**
     *
     * Generar codigo interno de forma automatica
     *
     * @param  Item $item
     * @return void
     */
    public function generateInternalId(Item &$item)
    {
        $inventory_configuration = InventoryConfiguration::select('generate_internal_id')->firstOrFail();

        if($inventory_configuration->generate_internal_id && !$item->internal_id)
        {
            $item->internal_id = str_pad($item->id, 5, '0', STR_PAD_LEFT);
            $item->save();
        }
    }



    /**
     * @param ItemRequest|null $request
     * @param null $item
     * @throws Exception
     */
    private function createItemWarehousePrices(ItemRequest $request = null, Item $item = null)
    {
        if ($request !== null && $request->has('item_warehouse_prices') && $item !== null) {
            foreach ($request->item_warehouse_prices as $item_warehouse_price) {
                if ($item_warehouse_price['price'] && $item_warehouse_price['price'] != '') {
                    ItemWarehousePrice::updateOrCreate([
                        'item_id' => $item->id,
                        'warehouse_id' => $item_warehouse_price['warehouse_id'],
                    ], [
                        'price' => $item_warehouse_price['price'],
                    ]);
                } else {
                    if ($item_warehouse_price['id']) {
                        ItemWarehousePrice::findOrFail($item_warehouse_price['id'])->delete();
                    }
                }
            }
        }
    }


    /**
     * Eliminar item
     *
     * Usado en:
     * Modules\MobileApp\Http\Controllers\Api\ItemController
     *
     * @param  int $id
     * @return array
     *
     */
    public function destroy($id)
    {
        $item = Item::findOrFail($id);

        return (new ItemDeletionService())->delete($item);
    }

    /**
     * Saca el producto de circulación sin borrarlo. Es la salida para los productos
     * que ya se vendieron o compraron: borrarlos alteraría el histórico, pero el
     * usuario sí necesita que dejen de verse y de venderse.
     */
    public function retire($id)
    {
        $item = Item::findOrFail($id);

        return (new ItemDeletionService())->retire($item);
    }

    /**
     * Devuelve al ERP un producto retirado. No lo republica en la tienda ni en el
     * marketplace: esos interruptores se vuelven a activar a mano.
     */
    public function restoreRetired($id)
    {
        $item = Item::findOrFail($id);

        return (new ItemDeletionService())->restore($item);
    }

    public function destroyMassive(Request $request)
    {
        $selected = collect($request->selected);
        $count = $selected->count();

        if ($count == 0 ) {
            return [
                'success'  => false,
                'message' => 'Tiene que seleccionar los items'
            ];
        }

        $service = new ItemDeletionService();
        $deleted = 0;
        $blocked = [];

        foreach ($selected as $id) {
            $item = Item::find($id);

            if (!$item) {
                continue;
            }

            $response = $service->delete($item);

            if ($response['success']) {
                $deleted++;
            } else {
                $blocked[] = $item->description ?: ($item->internal_id ?: ('#' . $item->id));
            }
        }

        // Un lote parcial se reportaba como éxito liso: el usuario veía "se eliminaron 0
        // de 12" y nada más. Ahora se nombra lo que quedó y se dice qué hacer con ello.
        $message = "Se eliminaron {$deleted} de {$count} productos seleccionados.";

        if ($blocked) {
            $shown = array_slice($blocked, 0, 5);
            $rest = count($blocked) - count($shown);
            $message .= ' No se pudo eliminar ' . implode(', ', $shown)
                . ($rest > 0 ? " y {$rest} más" : '')
                . ': ya figuran en ventas, compras u otros registros. Usa «Retirar seleccionados» para sacarlos de circulación sin tocar el histórico.';
        }

        return [
            'success'      => true,
            'deleted'      => $deleted,
            'blocked'      => count($blocked),
            'blocked_names'=> $blocked,
            'message'      => $message,
        ];
    }

    /**
     * Retira en lote los productos seleccionados.
     */
    public function retireMassive(Request $request)
    {
        $selected = collect($request->selected);
        $count = $selected->count();

        if ($count == 0) {
            return [
                'success' => false,
                'message' => 'Tiene que seleccionar los items'
            ];
        }

        $service = new ItemDeletionService();
        $retired = 0;

        foreach ($selected as $id) {
            $item = Item::find($id);

            if ($item) {
                $service->retire($item);
                $retired++;
            }
        }

        return [
            'success' => true,
            'message' => "Se retiraron {$retired} de {$count} productos: ya no se muestran ni se pueden vender.",
        ];
    }



    public function destroyItemUnitType($id)
    {
        $item_unit_type = ItemUnitType::findOrFail($id);
        $item_unit_type->delete();

        return [
            'success' => true,
            'message' => 'Registro eliminado con éxito'
        ];
    }


    public function import(Request $request)
    {
        $request->validate([
            'warehouse_id' => 'required|numeric|min:1'
        ]);
        if ($request->hasFile('file')) {
            try {
                $import = new ItemsImport();
                $import->import($request->file('file'), null, Excel::XLSX);
                $data = $import->getData();
                return [
                    'success' => true,
                    'message' =>  __('app.actions.upload.success'),
                    'data' => $data
                ];
            } catch (Exception $e) {
                return [
                    'success' => false,
                    'message' =>  $e->getMessage()
                ];
            }
        }
        return [
            'success' => false,
            'message' =>  __('app.actions.upload.error'),
        ];
    }

    public function importRestaurant(Request $request)
    {
        $request->validate([
            'warehouse_id' => 'required|numeric|min:1'
        ]);
        if ($request->hasFile('file')) {
            try {
                $import = new ItemsImportRestaurant();
                $import->import($request->file('file'), null, Excel::XLSX);
                $data = $import->getData();
                return [
                    'success' => true,
                    'message' =>  __('app.actions.upload.success'),
                    'data' => $data
                ];
            } catch (Exception $e) {
                return [
                    'success' => false,
                    'message' =>  $e->getMessage()
                ];
            }
        }
        return [
            'success' => false,
            'message' =>  __('app.actions.upload.error'),
        ];
    }

    public function catalog(Request $request)
    {
        $request->validate([
            'catalog_id' => 'required|numeric|min:1'
        ]);
        if ($request->hasFile('file')) {
            try {
                $old_digemid = CatDigemid::setInactiveMassive();
                $import = new CatalogImport();
                $import->import($request->file('file'), null, Excel::XLSX);
                $updated  = $import->getUpdated();
                return [
                    'success' => true,
                    'message' =>  __('app.actions.upload.success'),
                    'data' => count($updated),
                ];
            } catch (Exception $e) {
                return [
                    'success' => false,
                    'message' =>  $e->getMessage()
                ];
            }
        }
        return [
            'success' => false,
            'message' =>  __('app.actions.upload.error'),
        ];
    }

    public function upload(Request $request)
    {
        // Validación de MIME (acepta formatos comunes + iPhone HEIC)
        $validate_upload = UploadFileHelper::validateUploadFile(
            $request, 'file', 'jpg,jpeg,png,gif,webp,bmp,heic,heif'
        );

        if (!$validate_upload['success']) {
            return $validate_upload;
        }

        if ($request->hasFile('file')) {
            try {
                return $this->upload_image([
                    'file'         => $request->file('file'),
                    'type'         => $request->input('type', 'items'),
                    'skip_preview' => filter_var($request->input('skip_preview', false), FILTER_VALIDATE_BOOLEAN),
                ]);
            } catch (\Throwable $e) {
                Log::error('[ItemController::upload] Error: ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine());
                return ['success' => false, 'message' => 'Error al procesar imagen: ' . $e->getMessage()];
            }
        }

        return ['success' => false, 'message' => __('app.actions.upload.error')];
    }

    /**
     * Endpoint asíncrono: guarda el archivo en temp, crea ImageProcessingJob
     * con status=pending y dispatcha ProcessUploadedImageJob. Retorna el UUID
     * inmediatamente para que el frontend haga polling.
     *
     * Frontend recibe `{success, job_uuid, status: 'pending'}` y consulta
     * /items/upload-jobs/{uuid} hasta status=completed (con `filename`) o
     * status=failed (con `error_message`).
     *
     * Diferencia con upload(): aquel hace TODO el procesamiento durante el
     * request HTTP (5-15s con HEIC + Imagick); este libera el PHP-FPM worker
     * en <500ms.
     */
    public function uploadAsync(Request $request)
    {
        $validate = UploadFileHelper::validateUploadFile(
            $request, 'file', 'jpg,jpeg,png,gif,webp,bmp,heic,heif'
        );
        if (!$validate['success']) return $validate;

        if (!$request->hasFile('file')) {
            return ['success' => false, 'message' => __('app.actions.upload.error')];
        }

        try {
            $file = $request->file('file');

            // Copiar al temp propio (PHP limpia su upload temp al terminar el request)
            $temp = tempnam(sys_get_temp_dir(), 'imgq_');
            file_put_contents($temp, file_get_contents($file->getPathname()));

            // Validación rápida (sin pipeline)
            $validation = ImageProcessingService::validate($temp);
            if (!$validation['success']) {
                @unlink($temp);
                return ['success' => false, 'message' => $validation['message']];
            }

            $rawName  = $file->getClientOriginalName();
            $baseName = ImageProcessingService::sanitizeFilename($rawName);

            $job = \App\Models\Tenant\ImageProcessingJob::create([
                'user_id'       => optional($request->user())->id,
                'original_path' => $temp,
                'original_name' => $rawName,
                'base_name'     => $baseName,
                'status'        => 'pending',
            ]);

            // Dispatch al queue 'images'. Si no hay worker, queue=sync ejecuta
            // inline (config/queue.php) — el endpoint sigue funcionando.
            \App\Jobs\Tenant\ProcessUploadedImageJob::dispatch($job->uuid)
                ->onQueue('images');

            return [
                'success'  => true,
                'job_uuid' => $job->uuid,
                'status'   => 'pending',
            ];
        } catch (\Throwable $e) {
            Log::error('[ItemController::uploadAsync] ' . $e->getMessage());
            return ['success' => false, 'message' => 'Error al iniciar la subida: ' . $e->getMessage()];
        }
    }

    /**
     * Polling: el frontend consulta este endpoint cada 1-2s para saber el
     * estado del procesamiento. Retorna status + filename + image_url cuando
     * está listo, o error_message cuando falla.
     */
    public function uploadJobStatus(string $uuid)
    {
        $job = \App\Models\Tenant\ImageProcessingJob::where('uuid', $uuid)->first();
        if (!$job) {
            return response()->json(['success' => false, 'message' => 'Job no encontrado'], 404);
        }

        $payload = [
            'success'    => true,
            'status'     => $job->status,
            'attempts'   => (int) $job->attempts,
            'started_at' => optional($job->started_at)->toIso8601String(),
        ];

        if ($job->status === 'completed') {
            $payload['filename']        = $job->filename;
            $payload['filename_medium'] = $job->filename_medium;
            $payload['filename_small']  = $job->filename_small;
            $payload['image_url']       = ImageProcessingService::getUrl($job->filename);
        } elseif ($job->status === 'failed') {
            $payload['error_message'] = $job->error_message;
        }

        return response()->json($payload);
    }

    function upload_image($request)
    {
        $file        = $request['file'];
        $skipPreview = !empty($request['skip_preview']);

        // Copiar al temp propio (el PHP upload temp puede limpiarse antes del store())
        $temp = tempnam(sys_get_temp_dir(), 'img_');
        file_put_contents($temp, file_get_contents($file->getPathname()));

        // Validación de seguridad: archivo real, no corrupto, no demasiado grande
        $validation = ImageProcessingService::validate($temp);
        if (!$validation['success']) {
            @unlink($temp);
            return ['success' => false, 'message' => $validation['message']];
        }

        // Nombre original sanitizado (sin extensión — se añade .webp al guardar)
        $safeName = ImageProcessingService::sanitizeFilename($file->getClientOriginalName());

        $data = [
            'filename'  => $safeName,
            'temp_path' => $temp,
        ];

        // Si el cliente puede mostrar el preview localmente (URL.createObjectURL),
        // saltar la codificación base64 — ahorra ~1.3x el peso del archivo en el
        // response, crucial sobre redes celulares.
        if (!$skipPreview) {
            $mime = mime_content_type($temp);
            $bin  = file_get_contents($temp);
            $data['temp_image'] = 'data:' . $mime . ';base64,' . base64_encode($bin);
        }

        return [
            'success' => true,
            'data'    => $data,
        ];
    }

    private function deleteRecordInitialKardex($item){

        if($item->kardex->count() == 1){
            ($item->kardex[0]->type == null) ? $item->kardex[0]->delete() : false;
        }

    }


    /**
     *
     * @param  Item $item
     * @return void
     */
    private function deleteRecordInitialWeightedCosts($item)
    {
        if($item->weighted_average_costs()->count() == 1)
        {
            $item->weighted_average_cost()->delete();
        }
    }


    public function visibleStore(Request $request)
    {
        $item = Item::find($request->id);

        if(!$item->internal_id && $request->apply_store){
            return [
                'success' => false,
                'message' =>'Para habilitar la visibilidad, debe asignar un codigo interno al producto',
            ];
        }

        $visible = $request->apply_store == true ? 1 : 0 ;
        $item->apply_store = $visible;
        $item->save();

        return [
            'success' => true,
            'message' => ($visible > 0 )?'El Producto ya es visible en tienda virtual' : 'El Producto ya no es visible en tienda virtual',
            'id' => $request->id
        ];

    }

    /**
     * Edición rápida de precios desde la lista de Productos: precio de venta
     * (oferta) + precio tachado (normal) + opcional vigencia. saveQuietly para
     * no disparar la provisión de almacén/observers pesados.
     */
    public function quickPrice(Request $request)
    {
        $item = Item::find($request->id);
        if (!$item) {
            return ['success' => false, 'message' => 'Producto no encontrado'];
        }

        // El front envía "precio normal" (regular) y "precio oferta" (opcional).
        // Aquí los mapeamos al modelo interno: si hay oferta válida (menor al
        // normal) → sale_unit_price = oferta y compare_at_price = normal (tachado);
        // si no → sale_unit_price = normal y sin tachado.
        $regular = (float) $request->regular_price;
        if ($regular <= 0) {
            return ['success' => false, 'message' => 'El precio debe ser mayor a 0'];
        }

        $offerRaw = $request->offer_price;
        $offer = ($offerRaw !== null && $offerRaw !== '') ? (float) $offerRaw : null;

        if ($offer !== null && $offer > 0 && $offer < $regular) {
            $sale = $offer;
            $compare = $regular;
        } else {
            $sale = $regular;
            $compare = null;
        }

        $data = ['sale_unit_price' => $sale, 'compare_at_price' => $compare];
        // Duración de la oferta (rango). Solo tiene sentido si hay descuento.
        if ($request->has('compare_at_from')) {
            $data['compare_at_from'] = ($compare !== null && $request->compare_at_from) ? $request->compare_at_from : null;
        }
        if ($request->has('compare_at_until')) {
            $data['compare_at_until'] = ($compare !== null && $request->compare_at_until) ? $request->compare_at_until : null;
        }

        $item->forceFill($data)->saveQuietly();

        return [
            'success' => true,
            'message' => 'Precio actualizado',
            'id' => $item->id,
            'sale_unit_price' => $sale,
            'compare_at_price' => $compare,
            'compare_at_from' => $data['compare_at_from'] ?? null,
            'compare_at_until' => $data['compare_at_until'] ?? null,
        ];
    }

    /**
     * Stock por almacén (y por variante) para el diálogo «Ajustar stock» del
     * panel de la Tienda virtual.
     */
    public function quickStockRecord($id)
    {
        $item = Item::findOrFail($id);

        return app(\App\Services\Tenant\StockAdjustmentService::class)->estado($item);
    }

    /**
     * Ajuste rápido de stock desde la Tienda virtual. No es un camino propio:
     * pasa por StockAdjustmentService, el mismo de la pestaña de variantes, que
     * deja kardex y respeta la regla de variantes (skill `ebaemy-stock-flow`).
     *
     * Recibe una lista de cambios para guardar en un solo paso lo que el
     * vendedor tocó en varios almacenes o variantes: o se aplican todos o
     * ninguno.
     */
    public function quickStock(Request $request)
    {
        $data = $request->validate([
            'id'                     => 'required|integer',
            'reason'                 => 'nullable|string|max:150',
            'changes'                => 'required|array|min:1|max:200',
            'changes.*.warehouse_id' => 'required|integer|exists:tenant.warehouses,id',
            'changes.*.variant_id'   => 'nullable|integer',
            'changes.*.stock'        => 'required|numeric|min:0|max:9999999',
        ]);

        $item = Item::findOrFail($data['id']);
        $service = app(\App\Services\Tenant\StockAdjustmentService::class);

        try {
            DB::connection('tenant')->transaction(function () use ($item, $data, $service) {
                foreach ($data['changes'] as $c) {
                    $warehouseId = (int) $c['warehouse_id'];
                    $stock = (float) $c['stock'];

                    if ($item->has_variants) {
                        $variant = \App\Models\Tenant\ItemVariant::where('item_id', $item->id)
                            ->where('id', (int) ($c['variant_id'] ?? 0))
                            ->first();
                        if (!$variant) {
                            throw new \InvalidArgumentException('Indica la variante a ajustar.');
                        }
                        $service->ajustarVariante($item, $variant, $warehouseId, $stock, $data['reason'] ?? null);
                    } else {
                        $service->ajustarProducto($item, $warehouseId, $stock, $data['reason'] ?? null);
                    }
                }
            });
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $item->refresh();
        $service->sincronizarMarketplace($item);

        $estado = $service->estado($item);

        return [
            'success'    => true,
            'message'    => 'Stock actualizado',
            'record'     => $estado,
            // Lo que la fila del listado necesita para repintar «Stock General».
            'warehouses' => $item->warehouses()->with('warehouse')->get()->map(fn ($w) => [
                'warehouse_description' => optional($w->warehouse)->description,
                'stock'                 => $w->stock,
            ]),
        ];
    }

    /**
     * Publica o despublica el item en el marketplace central (ebaemy.com).
     * Requiere internal_id para que el sync pueda identificar el producto.
     * Sincroniza al instante al índice central para evitar esperar al cron.
     */
    /**
     * Toggle "este producto en Saga Falabella" desde la lista (1 clic), igual que
     * el de Marketplace. ON: crea/activa el mapeo e intenta publicarlo en Saga
     * (publishOne valida y empuja). OFF: lo excluye del sync (no borra historial).
     */
    public function sagaToggle(Request $request)
    {
        $item = Item::find($request->id);
        if (!$item) {
            return ['success' => false, 'message' => 'Producto no encontrado'];
        }

        $channel = \App\Models\Tenant\MarketplaceChannel::where('platform', 'falabella')
            ->where('status', 'active')->first();
        if (!$channel) {
            return ['success' => false, 'message' => 'No hay un canal de Saga Falabella activo.'];
        }

        $enable = filter_var($request->saga_enabled, FILTER_VALIDATE_BOOLEAN);
        \App\Models\Tenant\Item::$sagaStatusMap = null; // invalida el memo del badge

        if (!$enable) {
            // Retirar del sync (excluido) + intentar DESPUBLICAR de Saga (delist
            // reversible: Status=inactive, no borra el producto). Best-effort: si
            // el producto no existe en Saga o la API falla, igual queda excluido.
            $mapping = \App\Models\Tenant\MarketplaceProduct::where('channel_id', $channel->id)
                ->where('item_id', $item->id)
                ->whereNull('item_variant_id')
                ->first();

            $delisted = false;
            if ($mapping && $mapping->external_id) {
                $res = (new \App\Services\Marketplace\FalabellaService($channel))->setProductActive($mapping, false);
                $delisted = $res['success'] ?? false;
            }

            \App\Models\Tenant\MarketplaceProduct::where('channel_id', $channel->id)
                ->where('item_id', $item->id)
                ->update(['sync_status' => 'excluded']);

            $msg = $delisted
                ? 'Producto despublicado de Saga y retirado del sync.'
                : 'Retirado del sync de Saga. (Si seguía visible en Saga, despublícalo desde su panel.)';
            return ['success' => true, 'message' => $msg, 'saga_status' => null, 'saga_enabled' => false];
        }

        // Productos con variantes: el builder arma UN Product con un <Sku> por
        // variante (color/talla), así Saga las agrupa. El mapeo padre ancla la
        // publicación; syncStock empuja stock por variante. (Antes se bloqueaba.)
        $sku = $item->internal_id ?: $item->item_code;
        if (!$sku) {
            return ['success' => false, 'message' => 'Asigna un código interno (SKU) antes de publicar en Saga.'];
        }

        $mapping = \App\Models\Tenant\MarketplaceProduct::updateOrCreate(
            ['channel_id' => $channel->id, 'item_id' => $item->id, 'item_variant_id' => null],
            ['external_sku' => $sku, 'sync_status' => 'pending']
        );
        \App\Models\Tenant\Item::$sagaStatusMap = null;

        // Validación previa SÍNCRONA (local, sin API): feedback inmediato de qué
        // le falta al producto. La llamada a la API de Saga (lo que puede colgar)
        // va al job async → sin riesgo de timeout en el clic.
        $problems = (new \App\Services\Marketplace\SagaProductPayloadBuilder($channel, $mapping->fresh()))->validate();
        if (!empty($problems)) {
            return [
                'success'      => true,
                'warning'      => true,
                'message'      => 'Marcado para Saga, pero falta para publicarlo: ' . implode(' ', $problems),
                'saga_status'  => 'pending',
                'saga_enabled' => true,
            ];
        }

        // Encolar la publicación (reactivate=true → si quedó inactive por un OFF
        // previo, el job lo reactiva antes de re-publicar).
        $tenantUuid = optional(app(\Hyn\Tenancy\Environment::class)->tenant())->uuid;
        if ($tenantUuid) {
            \App\Jobs\Marketplace\PublishProductToSagaJob::dispatch($tenantUuid, $channel->id, $item->id, null, true);
            return ['success' => true, 'message' => 'Producto en cola para publicarse en Saga (se actualizará en breve).', 'saga_status' => 'pending', 'saga_enabled' => true];
        }

        // Sin contexto de tenant (no debería pasar en web): fallback síncrono.
        $result = (new \App\Services\Marketplace\FalabellaService($channel))->publishOne($mapping->fresh());
        \App\Models\Tenant\Item::$sagaStatusMap = null;
        $status = $mapping->fresh()->sync_status;
        return [
            'success'      => true,
            'warning'      => !($result['success'] ?? false),
            'message'      => ($result['success'] ?? false) ? 'Producto enviado a Saga Falabella.' : ('No se pudo publicar: ' . ($result['error'] ?? 'datos incompletos')),
            'saga_status'  => $status,
            'saga_enabled' => true,
        ];
    }

    public function marketplaceToggle(Request $request)
    {
        $item = Item::find($request->id);
        if (!$item) {
            return ['success' => false, 'message' => 'Producto no encontrado'];
        }

        $enable = filter_var($request->marketplace_publishable, FILTER_VALIDATE_BOOLEAN);

        if ($enable && !$item->internal_id) {
            return [
                'success' => false,
                'message' => 'Asigna un código interno antes de publicar en marketplace',
            ];
        }

        if ($enable) {
            $alreadyActive = $item->marketplace_publishable && $item->mp_status === 'active';
            if (!$alreadyActive && ($gate = $this->marketplaceShippingGate())) {
                return $gate;
            }
            if (!$alreadyActive) {
                $quota = app(\App\Services\Tenant\MarketplaceQuotaService::class)
                    ->canPublish(1, (int) $item->id);

                if (!$quota['allowed']) {
                    return [
                        'success'       => false,
                        'message'       => $quota['reason'],
                        'limit_reached' => true,
                        'quota'         => $quota,
                    ];
                }
            }
        }

        $item->marketplace_publishable = $enable;
        $item->mp_status = $enable ? 'active' : 'paused';
        $item->mp_synced_at = now();
        $item->save();

        // Sync inmediato al índice central (marketplace_listings) — sin esperar el cron.
        // El tenant_id se infiere del hostname actual vía hyn CurrentHostname.
        $syncedOk = false;
        try {
            $hostname = app(\Hyn\Tenancy\Contracts\CurrentHostname::class);
            if ($hostname) {
                app(\App\Services\System\MarketplaceListingSyncService::class)
                    ->syncItem($hostname->id, (int) $item->id);
                $syncedOk = true;
            }
        } catch (\Throwable $e) {
            \Log::warning('marketplaceToggle: sync inmediato falló', [
                'item_id' => $item->id, 'error' => $e->getMessage(),
            ]);
        }

        return [
            'success' => true,
            'message' => $enable
                ? ($syncedOk
                    ? 'Publicado en Marketplace ebaemy ✓'
                    : 'Publicado (aparecerá en el panel central tras el próximo sync)')
                : 'Retirado del Marketplace ebaemy',
            'id'     => $item->id,
        ];
    }

    /**
     * Activa o desactiva un canal (tienda / marketplace) sobre varios items
     * en una sola operación. Llamado desde el dropdown "Acciones masivas"
     * de los listados de productos.
     *
     * Body:
     *   ids:     int[]                           — productos seleccionados
     *   channel: 'store' | 'marketplace'         — canal a modificar
     *   enabled: bool                            — true activa, false retira
     *
     * Reglas:
     *   - marketplace requiere internal_id en cada item (mismo check que toggle individual)
     *   - marketplace dispara sync inmediato uno por uno (no bloqueante: si falla
     *     un item sigue con los demás, reportamos el conteo).
     *   - tienda simplemente setea apply_store; no hay sync.
     */
    public function bulkChannel(Request $request)
    {
        $data = $request->validate([
            'ids'     => 'required|array|min:1|max:500',
            'ids.*'   => 'integer',
            'channel' => 'required|in:store,marketplace',
            'enabled' => 'required|boolean',
        ]);

        $ids     = $data['ids'];
        $channel = $data['channel'];
        $enabled = (bool) $data['enabled'];

        $items = Item::whereIn('id', $ids)->get();
        $updated = 0;
        $skipped = [];
        $syncedOk = 0;
        $syncFailed = 0;

        if ($channel === 'store') {
            foreach ($items as $it) {
                $it->apply_store = $enabled ? 1 : 0;
                $it->save();
                $updated++;
            }
            return [
                'success' => true,
                'message' => $enabled
                    ? "Publicados en tienda online: {$updated}"
                    : "Retirados de tienda online: {$updated}",
                'updated' => $updated,
            ];
        }

        // channel === 'marketplace'
        $hostname = app(\Hyn\Tenancy\Contracts\CurrentHostname::class);
        $syncService = app(\App\Services\System\MarketplaceListingSyncService::class);
        $quotaService = app(\App\Services\Tenant\MarketplaceQuotaService::class);

        // Si vamos a publicar, validar la cuota global ANTES del bucle —
        // contamos cuántos vendrían a sumarse (los que aún no están activos)
        // y rechazamos toda la operación si supera el límite del plan.
        if ($enabled && ($gate = $this->marketplaceShippingGate())) {
            return $gate;
        }

        $quotaSkipped = [];
        $quotaLimitMessage = null;
        if ($enabled) {
            $itemsToActivate = $items->filter(function ($it) {
                if (!$it->internal_id) {
                    return false;
                }
                return !($it->marketplace_publishable && $it->mp_status === 'active');
            });

            $extra = $itemsToActivate->count();
            if ($extra > 0) {
                $quota = $quotaService->canPublish($extra);
                if (!$quota['allowed']) {
                    return [
                        'success'       => false,
                        'message'       => $quota['reason'],
                        'limit_reached' => true,
                        'quota'         => $quota,
                    ];
                }
            }
        }

        foreach ($items as $it) {
            if ($enabled && !$it->internal_id) {
                $skipped[] = $it->id;
                continue;
            }
            $it->marketplace_publishable = $enabled;
            $it->mp_status = $enabled ? 'active' : 'paused';
            $it->mp_synced_at = now();
            $it->save();
            $updated++;

            try {
                if ($hostname) {
                    $syncService->syncItem($hostname->id, (int) $it->id);
                    $syncedOk++;
                }
            } catch (\Throwable $e) {
                $syncFailed++;
                \Log::warning('bulkChannel marketplace sync falló', [
                    'item_id' => $it->id, 'error' => $e->getMessage(),
                ]);
            }
        }

        $parts = [];
        if ($enabled) {
            $parts[] = "Publicados en Marketplace: {$updated}";
            if ($syncFailed > 0) $parts[] = "({$syncFailed} con sync pendiente)";
            if (!empty($skipped))  $parts[] = "Saltados (sin código interno): " . count($skipped);
        } else {
            $parts[] = "Retirados de Marketplace: {$updated}";
        }

        return [
            'success'    => true,
            'message'    => implode(' · ', $parts),
            'updated'    => $updated,
            'skipped'    => $skipped,
            'synced_ok'  => $syncedOk,
            'sync_failed' => $syncFailed,
        ];
    }

    /**
     * Atajo para publicar TODOS los productos visibles en la tienda online
     * (apply_store=1) en el marketplace central con un solo click.
     *
     * Reglas:
     *   - Considera candidatos: apply_store=1 con internal_id válido.
     *   - Saltea los que ya estén marketplace_publishable=1 y mp_status='active'.
     *   - Valida la cuota global ANTES de iterar; si excede, rechaza todo.
     *   - Sincroniza cada item al índice central (no bloqueante por item).
     */
    /**
     * ¿Le toca a esta tienda el aviso «publica tus productos en el marketplace»
     * del Inicio? Solo al administrador, solo si tiene productos de su tienda
     * sin publicar, si su plan lo permite y si no lo cerró ya. Cuenta con el
     * MISMO criterio que publishAllStoreToMarketplace(), para que el número
     * del aviso sea el que después se publica. Calixto (sin tienda) no lo ve.
     */
    public function marketplaceInvite()
    {
        $no = ['show' => false];

        if (optional(auth()->user())->type !== 'admin') {
            return $no;
        }

        // Sin la tabla de «visto» (tenant sin migrar) no se muestra nada: no
        // habría forma de cerrar la tarjeta para siempre.
        try {
            if (!\Illuminate\Support\Facades\Schema::connection('tenant')->hasTable('user_feature_tours')) {
                return $no;
            }
        } catch (\Throwable $e) {
            return $no;
        }
        $cerro = fn (string $key) => \App\Models\Tenant\UserFeatureTour::where('user_id', auth()->id())
            ->where('tour_key', $key)->exists();

        $candidates = Item::where('apply_store', 1)
            ->whereNotNull('internal_id')
            ->where('internal_id', '!=', '')
            ->get(['id', 'marketplace_publishable', 'mp_status']);

        $published = $candidates->filter(fn ($it) => $it->marketplace_publishable && $it->mp_status === 'active')->count();
        $pending   = $candidates->count() - $published;

        // Primero los envíos: publicar los exige, y sin ellos la tienda online
        // y el marketplace no pueden decir cuánto cuesta ni cuándo llega.
        // Solo a tiendas que venden en línea (Calixto, sin tienda, no lo ve).
        $shipping = app(\App\Services\Tenant\StoreShipping::class);
        if ($candidates->count() > 0 && $shipping->available() && !$shipping->isConfirmed()) {
            if (!$cerro('aviso-envios-2026-10')) {
                return [
                    'show'      => true,
                    'kind'      => 'shipping',
                    'published' => $published,
                ];
            }
        }

        // «¿Cómo te pagan?» (2026-12-06): con los envíos confirmados pero sin
        // Yape/Plin/transferencia, el comprador del marketplace llega a la
        // confirmación sin saber cómo pagar y la tienda tiene que perseguirlo.
        // Vive en la misma ventana de Envíos. Solo a quien ya publica.
        if ($published > 0 && $shipping->available() && $shipping->isConfirmed()
            && !$shipping->payConfigured() && !$cerro('aviso-pagos-2026-12')) {
            return ['show' => true, 'kind' => 'pay', 'published' => $published];
        }

        // Después, la política de cambios: Google y la ley la piden, y hoy la
        // página «Cambios y devoluciones» de las tiendas está vacía.
        if ($candidates->count() > 0 && !app(\App\Services\Tenant\StoreReturnsPolicy::class)->isConfigured()
            && !$cerro('aviso-cambios-2026-10')) {
            return ['show' => true, 'kind' => 'returns', 'published' => $published];
        }

        // Video del producto (2026-12): la tienda pega el enlace de TikTok,
        // YouTube o Instagram en la ficha. Solo a quien ya publica en
        // ebaemy.com (ahí se ve el video) y tiene el extra activo: a nadie se
        // le anuncia algo que al abrir la ficha le diga «pídelo a ebaemy».
        if ($published > 0 && !$cerro('aviso-video-2026-12')
            && app(\App\Services\FeatureGate::class)->has(\App\Models\System\Addon::PROMO_VIDEOS)) {
            return ['show' => true, 'kind' => 'video', 'published' => $published];
        }

        // Publicidad: solo a quien ya tiene productos en ebaemy.com, que es a
        // donde lleva el anuncio. Botón «📣 Publicidad» de la Tienda virtual.
        if ($published > 0 && !$cerro('aviso-publicidad-2026-10')) {
            return ['show' => true, 'kind' => 'ads', 'published' => $published];
        }

        if ($pending <= 0 || $cerro('aviso-marketplace-2026-10')) {
            return $no;
        }

        $quota = app(\App\Services\Tenant\MarketplaceQuotaService::class)->canPublish(1);
        if (!$quota['allowed']) {
            return $no;
        }

        return [
            'show'      => true,
            'kind'      => 'publish',
            'total'     => $candidates->count(),
            'published' => $published,
            'pending'   => $pending,
        ];
    }

    /**
     * Para publicar en el marketplace la tienda tiene que haber confirmado cómo
     * envía (StoreShipping): sin eso el comprador no sabe cuánto ni cuándo, y
     * Google rechaza el catálogo. El front abre el formulario al ver
     * `needs_shipping`. Tenant sin la migración: no se bloquea.
     */
    private function marketplaceShippingGate(): ?array
    {
        $shipping = app(\App\Services\Tenant\StoreShipping::class);
        if (!$shipping->available() || $shipping->isConfirmed()) {
            return null;
        }

        return [
            'success'        => false,
            'needs_shipping' => true,
            'message'        => 'Antes de publicar en ebaemy.com, confirma cómo envías tus productos (costos y plazos). Solo se hace una vez.',
        ];
    }

    public function publishAllStoreToMarketplace()
    {
        if ($gate = $this->marketplaceShippingGate()) {
            return $gate;
        }

        $candidates = Item::where('apply_store', 1)
            ->whereNotNull('internal_id')
            ->where('internal_id', '!=', '')
            ->get();

        $skippedNoInternal = Item::where('apply_store', 1)
            ->where(function ($q) {
                $q->whereNull('internal_id')->orWhere('internal_id', '');
            })
            ->count();

        $toPublish = $candidates->filter(function ($it) {
            return !($it->marketplace_publishable && $it->mp_status === 'active');
        });

        $extra = $toPublish->count();

        if ($extra === 0) {
            return [
                'success' => true,
                'message' => $candidates->isEmpty()
                    ? 'No tienes productos en tu tienda online para publicar'
                    : 'Todos tus productos de tienda online ya están publicados en marketplace',
                'updated' => 0,
                'skipped_no_internal' => $skippedNoInternal,
            ];
        }

        $quotaService = app(\App\Services\Tenant\MarketplaceQuotaService::class);
        $quota = $quotaService->canPublish($extra);
        if (!$quota['allowed']) {
            return [
                'success'       => false,
                'message'       => $quota['reason'],
                'limit_reached' => true,
                'quota'         => $quota,
                'would_publish' => $extra,
            ];
        }

        $hostname = app(\Hyn\Tenancy\Contracts\CurrentHostname::class);
        $syncService = app(\App\Services\System\MarketplaceListingSyncService::class);
        $updated = 0;
        $syncedOk = 0;
        $syncFailed = 0;

        foreach ($toPublish as $it) {
            $it->marketplace_publishable = true;
            $it->mp_status = 'active';
            $it->mp_synced_at = now();
            $it->save();
            $updated++;

            try {
                if ($hostname) {
                    $syncService->syncItem($hostname->id, (int) $it->id);
                    $syncedOk++;
                }
            } catch (\Throwable $e) {
                $syncFailed++;
                \Log::warning('publishAllStoreToMarketplace: sync inmediato falló', [
                    'item_id' => $it->id, 'error' => $e->getMessage(),
                ]);
            }
        }

        $parts = ["Publicados en Marketplace: {$updated}"];
        if ($syncFailed > 0)         $parts[] = "({$syncFailed} con sync pendiente)";
        if ($skippedNoInternal > 0)  $parts[] = "Saltados (sin código interno): {$skippedNoInternal}";

        return [
            'success'             => true,
            'message'             => implode(' · ', $parts),
            'updated'             => $updated,
            'skipped_no_internal' => $skippedNoInternal,
            'synced_ok'           => $syncedOk,
            'sync_failed'         => $syncFailed,
        ];
    }

    /**
     * Contadores rápidos del catálogo por canal. Lo consume el listado ERP
     * como un widget de chips clickeables — cada número setea el filtro
     * channel_filter correspondiente.
     *
     * Una sola query agregada con SUM(CASE WHEN...) para no hacer 6 round trips.
     */
    public function channelStats()
    {
        $row = \DB::connection('tenant')->table('items')
            ->selectRaw("
                COUNT(*) AS total,
                SUM(CASE WHEN apply_store = 1 THEN 1 ELSE 0 END) AS in_store,
                SUM(CASE WHEN marketplace_publishable = 1 AND mp_status = 'active' THEN 1 ELSE 0 END) AS in_marketplace,
                SUM(CASE WHEN marketplace_publishable = 1 AND (mp_status IS NULL OR mp_status = 'pending') THEN 1 ELSE 0 END) AS pending_mp,
                SUM(CASE WHEN marketplace_publishable = 1 AND mp_status = 'paused' THEN 1 ELSE 0 END) AS paused_mp,
                SUM(CASE WHEN mp_status = 'rejected' THEN 1 ELSE 0 END) AS rejected_mp,
                SUM(CASE WHEN (apply_store = 0 OR apply_store IS NULL) THEN 1 ELSE 0 END) AS unpublished
            ")
            ->first();

        return array_merge([
            'total'          => (int) ($row->total ?? 0),
            'in_store'       => (int) ($row->in_store ?? 0),
            'in_marketplace' => (int) ($row->in_marketplace ?? 0),
            'pending_mp'     => (int) ($row->pending_mp ?? 0),
            'paused_mp'      => (int) ($row->paused_mp ?? 0),
            'rejected_mp'    => (int) ($row->rejected_mp ?? 0),
            'unpublished'    => (int) ($row->unpublished ?? 0),
            'no_description' => (int) ($row->no_description ?? 0),
        ], $this->sagaStatusCounts());
    }

    /**
     * Condición SQL «el comprador no tiene texto que leer». Mismo criterio que
     * MarketplaceListingSyncService: manda `mp_notes`; si falta, `name` vale
     * como descripción solo cuando no repite el nombre del producto. Menos de
     * 120 caracteres (contando etiquetas HTML) es «sin descripción»: Google
     * deja esas fichas en «rastreada, sin indexar» (Search Console 2026-11-29).
     */
    protected function sinDescripcionSql(): string
    {
        return "CHAR_LENGTH(COALESCE(
                    NULLIF(TRIM(mp_notes), ''),
                    CASE WHEN LOWER(TRIM(COALESCE(name,''))) = LOWER(TRIM(COALESCE(description,''))) THEN '' ELSE COALESCE(name,'') END
                )) < 120";
    }

    /**
     * Pedidos sin atender: estado «Por confirmar» (1) de cualquier canal salvo
     * Punto de venta. La auditoría del 2026-12-05 encontró 10
     * pedidos del marketplace esperando entre 39 y 227 días sin que nadie se
     * enterara: el aviso vive en Tienda virtual, que es donde la tienda entra.
     */
    public function pendingOrders()
    {
        try {
            // Todos los canales menos Punto de venta (ahí el pedido se cobra en
            // el acto): un pedido de WhatsApp o del registro de envíos «Por
            // confirmar» también es un cliente esperando.
            $q = \App\Models\Tenant\Order::query()
                ->where('status_order_id', 1)
                ->where(function ($w) {
                    $w->whereDoesntHave('channel', fn ($c) => $c->where('type', 'pos'));
                });

            $total = (clone $q)->count();
            if ($total === 0) {
                return ['count' => 0, 'oldest_days' => 0, 'orders' => []];
            }

            $rows = $q->with('channel:id,type,name')->orderBy('created_at')->limit(5)
                ->get(['id', 'external_id', 'customer', 'total', 'created_at', 'channel_id']);

            return [
                'count'       => $total,
                'oldest_days' => (int) now()->diffInDays($rows->first()->created_at),
                'orders'      => $rows->map(fn ($o) => [
                    'id'       => $o->id,
                    'customer' => \Illuminate\Support\Str::limit((string) ($o->customer['apellidos_y_nombres_o_razon_social'] ?? 'Cliente'), 28),
                    'total'    => (float) $o->total,
                    'days'     => (int) now()->diffInDays($o->created_at),
                    'channel'  => (string) (optional($o->channel)->name ?: 'Pedido'),
                ])->values(),
            ];
        } catch (\Throwable $e) {
            return ['count' => 0, 'oldest_days' => 0, 'orders' => []];
        }
    }

    /**
     * Borrador de «Descripción del producto» con Claude. Recibe lo que hay en
     * el formulario (aún sin guardar) y devuelve texto para que el vendedor lo
     * acepte o lo descarte. No escribe en la BD.
     */
    public function describeDraft(Request $request)
    {
        $data = $request->validate([
            'title'                   => 'required|string|min:3|max:250',
            'short_text'              => 'nullable|string|max:1000',
            'current_text'            => 'nullable|string|max:3000',
            'model'                   => 'nullable|string|max:120',
            'category_id'             => 'nullable|integer',
            'brand_id'                => 'nullable|integer',
            'marketplace_category_id' => 'nullable|integer',
            'attributes'              => 'nullable|array|max:20',
            'attributes.*'            => 'nullable|string|max:200',
            'variants'                => 'nullable|array|max:40',
            'variants.*'              => 'nullable|string|max:120',
            'fresh'                   => 'nullable|boolean',
        ]);

        $categoria = $data['category_id'] ? optional(Category::find($data['category_id']))->name : null;
        $marca     = $data['brand_id'] ? optional(Brand::find($data['brand_id']))->name : null;
        $mpCat     = null;
        if (!empty($data['marketplace_category_id'])) {
            $mpCat = \App\Models\System\MarketplaceCategory::query()
                ->whereKey($data['marketplace_category_id'])
                ->value('full_slug');
            $mpCat = $mpCat ? str_replace(['/', '-'], [' › ', ' '], $mpCat) : null;
        }
        $empresa = optional(Company::active())->trade_name ?: optional(Company::active())->name;

        $tenantKey = (string) (optional(app(\Hyn\Tenancy\Environment::class)->tenant())->uuid ?: request()->getHost());

        $resultado = app(\App\Services\Marketplace\ProductDescriptionDrafter::class)->redactar([
            'title'                => $data['title'],
            'short_text'           => $data['short_text'] ?? null,
            'current_text'         => isset($data['current_text']) ? trim(strip_tags($data['current_text'])) : null,
            'model'                => $data['model'] ?? null,
            'category'             => $categoria,
            'brand'                => $marca,
            'marketplace_category' => $mpCat,
            'attributes'           => array_values(array_filter($data['attributes'] ?? [])),
            'variants'             => array_values(array_filter($data['variants'] ?? [])),
            'store'                => $empresa,
            'fresh'                => (bool) ($data['fresh'] ?? false),
        ], $tenantKey);

        return response()->json($resultado, $resultado['ok'] ? 200 : 422);
    }

    /**
     * Conteo de productos por estado en Saga Falabella (reusa el mapa memoizado).
     * Devuelve ceros si el tenant no tiene canal Falabella activo.
     */
    protected function sagaStatusCounts(): array
    {
        $in = $pending = $error = 0;
        foreach (\App\Models\Tenant\Item::resolveSagaStatusMap() as $s) {
            switch ($s['sync_status'] ?? null) {
                case 'synced':  $in++;      break;
                case 'pending': $pending++; break;
                case 'error':   $error++;   break;
            }
        }
        return ['in_saga' => $in, 'saga_pending' => $pending, 'saga_error' => $error];
    }

    /**
     * item_ids cuyo estado AGREGADO en Saga coincide con $status (synced|pending|error).
     */
    protected function sagaItemIdsByStatus(string $status): array
    {
        $map = \App\Models\Tenant\Item::resolveSagaStatusMap();
        return array_keys(array_filter($map, fn ($s) => ($s['sync_status'] ?? null) === $status));
    }

    /**
     * KPIs agregados de los listings del tenant en ebaemy.com/marketplace.
     * Consulta la BD central (MarketplaceListing usa UsesSystemConnection) filtrada
     * por hostname_id del tenant activo. Si no hay listings, devuelve ceros.
     */
    public function marketplaceStats()
    {
        $hostname = app(\Hyn\Tenancy\Contracts\CurrentHostname::class);
        if (!$hostname) {
            return [
                'published' => 0, 'views' => 0, 'clicks' => 0,
                'leads_30d' => 0, 'leads_total' => 0, 'top' => [],
            ];
        }

        $hostnameId = $hostname->id;
        $row = \App\Models\System\MarketplaceListing::where('hostname_id', $hostnameId)
            ->selectRaw('
                SUM(CASE WHEN is_active=1 AND status=\'active\' THEN 1 ELSE 0 END) as published,
                COALESCE(SUM(view_count), 0)  as views,
                COALESCE(SUM(click_count), 0) as clicks,
                COALESCE(SUM(lead_count), 0)  as leads_total
            ')
            ->first();

        $leads30d = \App\Models\System\MarketplaceLead::where('hostname_id', $hostnameId)
            ->where('created_at', '>=', now()->subDays(30))
            ->count();

        $top = \App\Models\System\MarketplaceListing::where('hostname_id', $hostnameId)
            ->where('is_active', true)
            ->orderByDesc('click_count')
            ->limit(3)
            ->get(['title', 'view_count', 'click_count', 'lead_count']);

        // ¿El tenant tiene canal de Saga Falabella activo? Gatea la columna/switch
        // de Saga en la lista (la mayoría de tenants no vende en Saga).
        $hasSaga = \App\Models\Tenant\MarketplaceChannel::where('platform', 'falabella')
            ->where('status', 'active')->exists();

        $noImage = $this->marketplaceListingsWithoutImage($hostnameId);

        return [
            'published'        => (int) ($row->published ?? 0),
            'views'            => (int) ($row->views ?? 0),
            'clicks'           => (int) ($row->clicks ?? 0),
            'leads_total'      => (int) ($row->leads_total ?? 0),
            'leads_30d'        => $leads30d,
            'top'              => $top,
            'has_saga'         => $hasSaga,
            // Productos publicados que el marketplace NO muestra por no tener
            // ninguna foto (ni el padre ni sus variantes). Ver scopeHasImage.
            'no_image'         => $noImage->count(),
            'no_image_items'   => $noImage->take(8)->values(),
            // Publicados (tienda o marketplace) sin texto para el comprador:
            // dispara la guía «Dale texto a tus productos» en Tienda virtual.
            'no_description'   => (int) \DB::connection('tenant')->table('items')
                ->where(function ($q) {
                    $q->where('apply_store', 1)
                      ->orWhere(fn ($m) => $m->where('marketplace_publishable', 1)->where('mp_status', 'active'));
                })
                ->whereRaw($this->sinDescripcionSql())
                ->count(),
        ];
    }

    /**
     * Listings del tenant que están publicados y con stock pero que el
     * marketplace oculta porque no tienen ninguna imagen — ni la del producto
     * padre ni la de alguna variante activa. Es el complemento exacto de
     * MarketplaceListing::scopeHasImage(): si esa condición cambia, cambiar
     * las dos juntas o la alerta mentirá.
     *
     * Devuelve id remoto del item en el tenant (remote_item_id) para poder
     * enlazar directo al producto desde el panel.
     */
    private function marketplaceListingsWithoutImage(int $hostnameId)
    {
        return \App\Models\System\MarketplaceListing::where('hostname_id', $hostnameId)
            ->where('is_active', true)
            ->where('status', 'active')
            ->where('stock', '>', 0)
            ->whereNotExists(function ($sub) {
                $sub->select(\DB::raw(1))
                    ->from('marketplace_listing_variants as lvimg')
                    ->whereColumn('lvimg.listing_id', 'marketplace_listings.id')
                    ->where('lvimg.is_active', true)
                    ->whereNotNull('lvimg.image_url')
                    ->where('lvimg.image_url', '<>', '');
            })
            ->where(function ($q) {
                $q->whereNull('image_url')->orWhere('image_url', '');
            })
            ->orderBy('title')
            ->get(['id', 'remote_item_id', 'title', 'has_variants']);
    }

    /**
     * Vista del dashboard marketplace para el seller (página completa).
     * El JS Vue del lado tenant pega a marketplaceDashboardData() para los
     * KPIs y los charts.
     */
    public function marketplaceDashboardView()
    {
        return view('tenant.marketplace_dashboard.index');
    }

    /**
     * Datos JSON para el dashboard. Devuelve:
     *   - kpi:    contadores agregados con delta vs período previo
     *   - top:    arrays top-N por views / clicks / leads / orders
     *   - daily:  serie temporal últimos 30d para chart de tendencia
     *   - orders: total de pedidos marketplace (tenant_marketplace_orders) + revenue
     *   - funnel: views → clicks → leads → orders (conversion rates)
     */
    public function marketplaceDashboardData()
    {
        $hostname = app(\Hyn\Tenancy\Contracts\CurrentHostname::class);
        if (!$hostname) {
            return response()->json(['error' => 'no_tenant'], 404);
        }
        $hostnameId = $hostname->id;

        // ── KPI agregados con delta vs período previo ─────────────────────
        $now      = now();
        $start30  = $now->copy()->subDays(30);
        $prevStart= $now->copy()->subDays(60);

        $kpis = \App\Models\System\MarketplaceListing::where('hostname_id', $hostnameId)
            ->selectRaw('
                SUM(CASE WHEN is_active=1 AND status=\'active\' THEN 1 ELSE 0 END) as published,
                COALESCE(SUM(view_count), 0)  as views_total,
                COALESCE(SUM(click_count), 0) as clicks_total,
                COALESCE(SUM(lead_count), 0)  as leads_total,
                AVG(NULLIF(avg_rating, 0))    as avg_rating,
                COALESCE(SUM(rating_count), 0) as reviews_total
            ')
            ->first();

        $leads30  = \App\Models\System\MarketplaceLead::where('hostname_id', $hostnameId)
            ->where('created_at', '>=', $start30)->count();
        $leadsPrev= \App\Models\System\MarketplaceLead::where('hostname_id', $hostnameId)
            ->whereBetween('created_at', [$prevStart, $start30])->count();

        // ── Pedidos marketplace (tenant_marketplace_orders) ───────────────
        $ordersAgg = \DB::connection('system')->table('tenant_marketplace_orders')
            ->where('hostname_id', $hostnameId)
            ->where('created_at', '>=', $start30)
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(subtotal),0) as gross, COALESCE(SUM(discount_amount),0) as disc')
            ->first();
        $ordersPrevAgg = \DB::connection('system')->table('tenant_marketplace_orders')
            ->where('hostname_id', $hostnameId)
            ->whereBetween('created_at', [$prevStart, $start30])
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(subtotal),0) as gross')
            ->first();

        $deltaPct = function ($curr, $prev) {
            if ($prev <= 0) return $curr > 0 ? 100 : 0;
            return (int) round((($curr - $prev) / $prev) * 100);
        };

        $kpi = [
            'published'      => (int) ($kpis->published ?? 0),
            'views_total'    => (int) ($kpis->views_total ?? 0),
            'clicks_total'   => (int) ($kpis->clicks_total ?? 0),
            'leads_total'    => (int) ($kpis->leads_total ?? 0),
            'leads_30d'      => (int) $leads30,
            'leads_delta_pct'=> $deltaPct($leads30, $leadsPrev),
            'reviews_total'  => (int) ($kpis->reviews_total ?? 0),
            'avg_rating'     => round((float) ($kpis->avg_rating ?? 0), 2),
            'orders_30d'     => (int) ($ordersAgg->cnt ?? 0),
            'orders_delta_pct'=> $deltaPct((int) ($ordersAgg->cnt ?? 0), (int) ($ordersPrevAgg->cnt ?? 0)),
            'revenue_30d'    => round((float) (($ordersAgg->gross ?? 0) - ($ordersAgg->disc ?? 0)), 2),
            'revenue_delta_pct' => $deltaPct((float) ($ordersAgg->gross ?? 0), (float) ($ordersPrevAgg->gross ?? 0)),
        ];

        // ── Funnel: views → clicks → leads → orders ───────────────────────
        $totalViews  = $kpi['views_total'];
        $totalClicks = $kpi['clicks_total'];
        $totalLeads  = $kpi['leads_total'];
        $totalOrders = (int) \DB::connection('system')->table('tenant_marketplace_orders')
            ->where('hostname_id', $hostnameId)->count();

        $rate = fn($a, $b) => $b > 0 ? round(($a / $b) * 100, 2) : 0;
        $funnel = [
            ['stage' => 'Vistas',  'value' => $totalViews,  'rate' => 100],
            ['stage' => 'Clicks',  'value' => $totalClicks, 'rate' => $rate($totalClicks, max($totalViews, 1))],
            ['stage' => 'Leads',   'value' => $totalLeads,  'rate' => $rate($totalLeads, max($totalViews, 1))],
            ['stage' => 'Pedidos', 'value' => $totalOrders, 'rate' => $rate($totalOrders, max($totalViews, 1))],
        ];

        // ── Top productos por dimensión ───────────────────────────────────
        $topByMetric = function (string $metric) use ($hostnameId) {
            return \App\Models\System\MarketplaceListing::where('hostname_id', $hostnameId)
                ->where('is_active', true)
                ->where($metric, '>', 0)
                ->orderByDesc($metric)
                ->limit(5)
                ->get(['id','slug','title','image_url','view_count','click_count','lead_count','price','mp_price','stock','is_on_offer','discount_pct']);
        };
        $top = [
            'views'  => $topByMetric('view_count'),
            'clicks' => $topByMetric('click_count'),
            'leads'  => $topByMetric('lead_count'),
        ];

        // ── Serie temporal (chart): leads + pedidos por día últimos 30d ──
        $daily = collect();
        for ($i = 29; $i >= 0; $i--) {
            $daily->push([
                'date'    => $now->copy()->subDays($i)->toDateString(),
                'leads'   => 0,
                'orders'  => 0,
            ]);
        }
        $leadsDaily = \DB::connection('system')->table('marketplace_leads')
            ->where('hostname_id', $hostnameId)
            ->where('created_at', '>=', $start30)
            ->selectRaw('DATE(created_at) as d, COUNT(*) as c')
            ->groupBy('d')->pluck('c', 'd');
        $ordersDaily = \DB::connection('system')->table('tenant_marketplace_orders')
            ->where('hostname_id', $hostnameId)
            ->where('created_at', '>=', $start30)
            ->selectRaw('DATE(created_at) as d, COUNT(*) as c')
            ->groupBy('d')->pluck('c', 'd');
        $daily = $daily->map(function ($row) use ($leadsDaily, $ordersDaily) {
            $row['leads']  = (int) ($leadsDaily[$row['date']] ?? 0);
            $row['orders'] = (int) ($ordersDaily[$row['date']] ?? 0);
            return $row;
        })->values();

        // ── Productos ocultos por falta de imagen ─────────────────────────
        $noImage = $this->marketplaceListingsWithoutImage($hostnameId);

        return response()->json([
            'kpi'    => $kpi,
            'funnel' => $funnel,
            'top'    => $top,
            'daily'  => $daily,
            'no_image' => [
                'count' => $noImage->count(),
                'items' => $noImage->take(10)->values(),
            ],
        ]);
    }

    public function duplicate(Request $request)
    {
        // return $request->id;
        $obj = Item::find($request->id);

        if($obj->lots_enabled){
            $obj->date_of_due = null;
            $obj->lot_code = null;
            $obj->stock = 0;
        }

        $new = $obj->setDescription($obj->getDescription().' (Duplicado)')->replicate();

        // replicate() copia TODOS los atributos, incluido internal_id y barcode, que
        // se derivan del id del item original. Si no se limpian, el duplicado hereda
        // el mismo código interno → códigos repetidos. Se nulifican para regenerarlos
        // a partir del id nuevo (ver generateInternalId / generación de barcode).
        $new->internal_id = null;
        $new->barcode = null;
        $new->save();

        // Regenera barcode (mismo criterio que store) y código interno con el id nuevo.
        $new->barcode = str_pad($new->id, 12, '0', STR_PAD_LEFT);
        $new->save();
        $this->generateInternalId($new);

        return [
            'success' => true,
            'data' => [
                'id' => $new->id,
            ],
        ];

    }

    public function disable($id)
    {
        try {

            $item = Item::findOrFail($id);
            $item->active = 0;
            $item->save();

            return [
                'success' => true,
                'message' => 'Producto inhabilitado con éxito'
            ];

        } catch (Exception $e) {

            return  ['success' => false, 'message' => 'Error inesperado, no se pudo inhabilitar el producto'];

        }
    }

    public function disableMassive(Request $request)
    {
        $selected = collect($request->selected);
        $itemDisabled = 0;
        $count = $selected->count();


        if ($count == 0 ) {
            return [
                'success'  => false,
                'message' => 'Tiene que seleccionar los items'
            ];
        }

        $selected->each(function($id) use (&$itemDisabled){
            $response = $this->disable($id);
            if ($response['success']) $itemDisabled += 1;
        });

        return [
            'success' => true,
            'message' => "Se inhabilitaron {$itemDisabled} productos de {$count} productos seleccionados"
        ];

    }

    public function images($item)
    {
        $records = ItemImage::where('item_id', $item)->get()->transform(function($row){
            return [
                'id' => $row->id,
                'item_id' => $row->item_id,
                'image' => $row->image,
                'name' => $row->image,
                'url'=> asset('storage'.DIRECTORY_SEPARATOR.'uploads'.DIRECTORY_SEPARATOR.'items'.DIRECTORY_SEPARATOR.$row->image)
            ];
        });
        return [
            'success' => true,
            'data' => $records
        ];
    }

    /** Nombre de la versión reducida si existe en disco; si no, el principal. */
    private function existingImageVariant(string $filename, string $suffix): string
    {
        $variant = ImageProcessingService::variantFilename($filename, $suffix);

        return Storage::disk(ImageProcessingService::disk())->exists(ImageProcessingService::BASE_DIR . '/' . $variant)
            ? $variant
            : $filename;
    }

    public function delete_images($id)
    {
        $record = ItemImage::findOrFail($id);
        $record->delete();

        return [
            'success' => true,
            'message' => 'Imagen eliminada con éxito'
        ];
    }

    /**
     * GET /items/without-image
     * Retorna los productos que no tienen imagen asignada.
     * Útil para reportes y dashboard de contenido.
     */
    public function withoutImage(Request $request)
    {
        $query = ImageProcessingService::queryItemsWithoutImage();

        // Filtro opcional por categoría
        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        // Filtro opcional activos/inactivos
        if ($request->filled('active')) {
            $query->where('active', (bool) $request->active);
        }

        $items = $query->get();

        return [
            'success' => true,
            'total'   => $items->count(),
            'data'    => $items,
        ];
    }


    public function enable($id)
    {
        try {

            $item = Item::findOrFail($id);
            $item->active = 1;
            $item->save();

            return [
                'success' => true,
                'message' => 'Producto habilitado con éxito'
            ];

        } catch (Exception $e) {

            return  ['success' => false, 'message' => 'Error inesperado, no se pudo habilitar el producto'];

        }
    }

    public function enableMassive(Request $request)
    {
        $selected = collect($request->selected);
        $itemEnable = 0;
        $count = $selected->count();

        if ($count == 0 ) {
            return [
                'success'  => false,
                'message' => 'Tiene que seleccionar los items'
            ];
        }

        $selected->each(function($id) use (&$itemEnable){
            $response = $this->enable($id);
            if ($response['success']) $itemEnable += 1;
        });

        return [
            'success' => true,
            'message' => "Se habilitaron {$itemEnable} productos de {$count} productos seleccionados"
        ];

    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Response|\Symfony\Component\HttpFoundation\BinaryFileResponse
     */
    public function export(Request $request)
    {
        $d_start = null;
        $d_end = null;
        $period = $request->period;

        switch ($period) {
            case 'month':
                $d_start = Carbon::parse($request->month_start.'-01')->format('Y-m-d');
                $d_end = Carbon::parse($request->month_start.'-01')->endOfMonth()->format('Y-m-d');
                break;
            case 'between_months':
                $d_start = Carbon::parse($request->month_start.'-01')->format('Y-m-d');
                $d_end = Carbon::parse($request->month_end.'-01')->endOfMonth()->format('Y-m-d');
                break;
        }

        // $date = $request->month_start.'-01';
        // $start_date = Carbon::parse($date);
        // $end_date = Carbon::parse($date)->addMonth()->subDay();

        $items = Item::whereTypeUser()->whereNotIsSet();
        $extradata = [];
        $isPharmacy = false;
        if($request->has('isPharmacy') ){
            $isPharmacy = ($request->isPharmacy==='true')?true:false;
        }
        if($isPharmacy == true){
            $extradata[]='sanitary';
            $extradata[]='cod_digemid';
            $items->Pharmacy();
        }

        if($period !== 'all'){
            $items->whereBetween('items.created_at', [$d_start, $d_end]);
        }

        $records =  $items->get();
        return (new ItemExport())
            ->setExtraData($extradata)
            ->records($records)
            ->download('Reporte_Items_'.Carbon::now().'.xlsx');

    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Response|\Symfony\Component\HttpFoundation\BinaryFileResponse
     */
    public function exportWp(Request $request) {
        $records = Item::query();
        $extradata = [];
        $isPharmacy = $request->isPharmacy == 'true' ? true : false;
        if ($request->has('isPharmacy') && $isPharmacy == true) {
            $extradata[] = 'sanitary';
            $extradata[] = 'cod_digemid';
            $records->Pharmacy();
        }
        $records = $records->get();
        return (new ItemExportWp())
            ->setExtraData($extradata)
            ->records($records)
            ->download('Reporte_Items_Woocommerce_'.Carbon::now().'.csv', Excel::CSV);

    }

    /**
     * @param Request $request
     *
     * @return \Illuminate\Http\Response
     */
    public function downloadExtraDataPdf(Request $request){
        $field ='';
        $records = $this->exportExtraItem($request,$field);


        $pdf = PDF::loadView('tenant.items.exports.items_extra_data',
            compact("records", "field"))
            ->setPaper('a4', 'landscape');

        $filename = 'Reporte_Items_Extra_Data_'.Carbon::now().'.xlsx';

        return $pdf->download($filename.'.pdf');
    }

    /**
     * @param Request $request
     *
     * @return \Illuminate\Http\Response|mixed|\Symfony\Component\HttpFoundation\BinaryFileResponse
     */
    public function downloadExtraDataItemsExcel(Request $request){
        $field ='';
        $items = $this->exportExtraItem($request,$field);
        $excel = new ItemExtraDataExport();
        $excel->setRecords($items)->setField($field);
        $filename = 'Reporte_Items_Extra_Data_'.Carbon::now().'.xlsx';

        return $excel->download($filename);
        return $excel->view();

    }

    /**
     * Obtiene lo smovimientos de inventario para la categoria correspondiente,
     * se implementa en pdf y excel por igual
     *
     * @param Request $request
     * @param         $field
     *
     * @return Item[]|\Illuminate\Database\Eloquent\Collection|\Illuminate\Database\Query\Builder[]|\Illuminate\Support\Collection
     */
    public function exportExtraItem(Request $request, &$field){

        $stockByAttribute = ItemMovement::getQueryToStockWithOutItemId(auth()->user()->establishment_id)->distinct();
        $field = $request->fields ?? '';
        if($field == 'colors'){
            $stockByAttribute->where('item_movement_rel_extra.item_color_id','!=',0);
        }elseif($field == 'CatItemMoldProperty'){
            $stockByAttribute->where('item_movement_rel_extra.item_mold_properties_id','!=',0);
        }elseif($field == 'CatItemUnitBusiness'){
            $stockByAttribute->where('item_movement_rel_extra.item_unit_business_id','!=',0);
        }elseif($field == 'CatItemStatus'){
            $stockByAttribute->where('item_movement_rel_extra.item_status_id','!=',0);
        }
        elseif($field == 'CatItemPackageMeasurement'){
            $stockByAttribute->where('item_movement_rel_extra.item_package_measurements_id','!=',0);
        }
        elseif($field == 'CatItemProductFamily'){
            $stockByAttribute->where('item_movement_rel_extra.item_product_family_id','!=',0);
        }
        elseif($field == 'CatItemSize'){
            $stockByAttribute->where('item_movement_rel_extra.item_size_id','!=',0);
        }
        elseif($field == 'CatItemUnitsPerPackage'){
            $stockByAttribute->where('item_movement_rel_extra.item_units_per_package_id','!=',0);
        }
        elseif($field == 'CatItemMoldCavity'){
            $stockByAttribute->where('item_movement_rel_extra.item_mold_cavities_id','!=',0);
        }
        $itemsIds =$stockByAttribute->get()->pluck('item_id')->unique();
        $items = Item::wherein('id',$itemsIds)->get()->transform(function (Item $row){
           return $row->getCollectionData();
        });
        return $items;

    }
    public function exportBarCode(Request $request){

        ini_set("pcre.backtrack_limit", "50000000");

        $start = $request[0];
        $end = $request[1];

        $records = Item::whereBetween('id', [$start, $end]);
        $extradata = [];
        $isPharmacy = false;
        if($request->has('isPharmacy') ){
            $isPharmacy = ($request->isPharmacy==='true')?true:false;
        }
        if($isPharmacy == true){
            $extradata[]='sanitary';
            $extradata[]='cod_digemid';
            $records->Pharmacy();
        }
        $extra_data = $extradata;
        $records = $records->get();
        $pdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => [
                104.1,
                101.6
            ],
            'margin_top' => 2,
            'margin_right' => 2,
            'margin_bottom' => 0,
            'margin_left' => 2
        ]);
        $html = view('tenant.items.exports.items-barcode', compact('records','extra_data'))->render();

        $pdf->WriteHTML($html, HTMLParserMode::HTML_BODY);

        $pdf->output('etiquetas_'.now()->format('Y_m_d').'.pdf', 'I');
    }

    /**
     * Genera los codigos de barra por archivo para los items que tengan internal_id o barcode
     * Se prioriza barcode, sino se genera internal_id
     *
     * @param Request $request
     *
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse
     * @throws \Mpdf\MpdfException
     * @throws \Throwable
     */
    public function exportBarCodeFull(Request $request)
    {
        ini_set("pcre.backtrack_limit", "50000000");

        $start = $request[0];
        $end = $request[1];

        $records = Item::whereBetween('id', [$start, $end])
            ->where(function($q){
                $q->orwhere('barcode','!=','');
                $q->orwhere('internal_id','!=','');
            })
            // ->wherenotnull('barcode')
        ;
        $extradata = [];
        $establishment = \Auth::user()->establishment;
        $isPharmacy = false;
        if($request->has('isPharmacy') ){
            $isPharmacy = ($request->isPharmacy==='true')?true:false;
        }
        if($isPharmacy == true){
            $extradata[]='sanitary';
            $extradata[]='cod_digemid';
            $records->Pharmacy();
        }
        $extra_data = $extradata;
        $records = $records->get();
        $height = 30;

        $width = 48;
        $pdfj = new Fpdi();
        /** @var Item $item */
        foreach($records as $item){
            $pdf = new Mpdf([
                'mode' => 'utf-8',
                'format' => [
                    $width,
                    $height
                ],
                'margin_top' => 2,
                'margin_right' => 2,
                'margin_bottom' => 0,
                'margin_left' => 2
            ]);
            $html = view('tenant.items.exports.items-barcode-full', compact('item','extra_data','establishment'))->render();
            $pdf->AddPage();
            $pdf->WriteHTML($html, HTMLParserMode::HTML_BODY);
            PdfUnionController::addFpi($pdfj, $pdf);
        }

        return PdfUnionController::ResponseAsFile($pdfj,'bar_code_full');

    }
    /**
     * Exporta items al formato de DIGEMID
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Response|\Symfony\Component\HttpFoundation\BinaryFileResponse
     */
    public function exportDigemid(Request $request)
    {
        ini_set('max_execution_time', 0);
        $company = Company::first();
        $company_cod_digemid = $company->cod_digemid;
        $records = CatDigemid::where('active',1);
        $max_prices = $records->max('max_prices');
            $records = $records->get();
        $export = new DigemidItemExport();
        $export->setRecords($records)->setCompanyCodDigemid($company_cod_digemid)->setMaxPrice($max_prices);

        return $export->download('Reporte_Items_Digemid_'.Carbon::now().'.xlsx');
    }

    public function printBarCode(Request $request)
    {
        $controler = app(EditorTagController::class);
        $id = $request->id;


        $template = TagTemplate::with('fields')->where('is_default', true)->first();

        if (!$template) {
            return [
                'success' => false,
                'message' => 'No se ha configurado una plantilla por defecto para imprimir etiquetas. Por favor, configure una plantilla e intente nuevamente.'
            ];
        }

        $request->merge([
            'type' => 'individual',
            'items' => [$id],
            'quantity_per_item' => 1,
            'template_id' => $template->id,
        ]);

        return $controler->export($request);

    }

    public function printBarCodeX(Request $request)
    {
        ini_set("pcre.backtrack_limit", "50000000");
        $id = $request->input('id');
        $format = $request->input('format');

        $record = Item::find($id);
        $warehouseId = auth()->user()->establishment?->warehouse?->id;
        $item_warehouse = $warehouseId
            ? ItemWarehouse::where([['item_id', $id], ['warehouse_id', $warehouseId]])->first()
            : null;

        if(!$item_warehouse){
            return [
                'success' => false,
                'message' => "El producto seleccionado no esta disponible en su almacen!"
            ];
        }

        if($item_warehouse->stock < 1){
            return [
                'success' => false,
                'message' => "El producto seleccionado no tiene stock disponible en su almacen, no puede generar etiquetas!"
            ];
        }

        $stock = $item_warehouse->stock;

        $width = ($format == 1) ? 84 : 104.1;
        $height = ($format == 1) ? 30 : 28;

        $pdf = new Mpdf([
                'mode' => 'utf-8',
                'format' => [
                    $width,
                    $height
                    ],
                'margin_top' => 2,
                'margin_right' => 2,
                'margin_bottom' => 0,
                'margin_left' => 2
            ]);
        $html = view('tenant.items.exports.items-barcode-x', compact('record', 'stock', 'format'))->render();

        // return $html;

        $pdf->WriteHTML($html, HTMLParserMode::HTML_BODY);

        $pdf->output('etiquetas_1x'.$format.'_'.now()->format('Y_m_d').'.pdf', 'I');

    }

    public function itemLast()
    {
        // Sin productos (tienda nueva) daba «read property id on null».
        $record = Item::latest()->first();
        return json_encode(['data' => $record->id ?? null]);
    }

    public function tablesImport()
    {
        $user = auth()->user();
        $warehouses = Warehouse::select('id', 'description');
        if (!\App\Helpers\AuthorizationHelper::isAdmin()) {
            $warehouses = $warehouses->where('id', $user->establishment_id);
        }

        return response()->json([
            'warehouses' => $warehouses->get(),
        ], 200);
    }

    /**
     * Obtiene una lista de items del sistema
     *
     * @param \Illuminate\Http\Request $r
     *
     * @return \App\Http\Resources\Tenant\ItemCollection
     */
    public function getAllItems(Request $r){
        $records = $this->getRecords($r);
        return new ItemCollection($records->paginate(5000));

    }


    public function searchItemById($id)
    {
        // $items = SearchItemController::searchByIdToModal($id);
        $items = SearchItemController::getItemsToSupply(null, $id);
        return compact('items');
    }


    public function searchItems(Request $request)
    {

        $items = SearchItemController::getItemsToSupply($request);

        return compact('items');

    }

    public function item_tables()
    {
        // $items = $this->table('items');
        $items = SearchItemController::getItemsToDocuments();
        $categories = [];
        $affectation_igv_types = AffectationIgvType::whereActive()->get();
        $system_isc_types = SystemIscType::whereActive()->get();
        $price_types = PriceType::whereActive()->get();
        $operation_types = OperationType::whereActive()->get();
        $discount_types = ChargeDiscountType::whereType('discount')->whereLevel('item')->get();
        $charge_types = ChargeDiscountType::whereType('charge')->whereLevel('item')->get();
        $attribute_types = AttributeType::whereActive()->orderByDescription()->get();
        $is_client = $this->getIsClient();

        $configuration= Configuration::first();

        /** Informacion adicional */
        $colors = collect([]);
        $CatItemSize=$colors;
        $CatItemStatus=$colors;
        $CatItemUnitBusiness = $colors;
        $CatItemMoldCavity = $colors;
        $CatItemPackageMeasurement =$colors;
        $CatItemUnitsPerPackage = $colors;
        $CatItemMoldProperty = $colors;
        $CatItemProductFamily= $colors;
        if($configuration->isShowExtraInfoToItem()){

            $colors = CatColorsItem::all();
            $CatItemSize= CatItemSize::all();
            $CatItemStatus= CatItemStatus::all();
            $CatItemUnitBusiness = CatItemUnitBusiness::all();
            $CatItemMoldCavity = CatItemMoldCavity::all();
            $CatItemPackageMeasurement = CatItemPackageMeasurement::all();
            $CatItemUnitsPerPackage = CatItemUnitsPerPackage::all();
            $CatItemMoldProperty = CatItemMoldProperty::all();
            $CatItemProductFamily= CatItemProductFamily::all();
        }


        /** Informacion adicional */

        return compact(
            'items',
            'categories',
            'affectation_igv_types',
            'system_isc_types',
            'price_types',
            'operation_types',
            'discount_types',
            'charge_types',
            'attribute_types',
            'is_client',
            'colors',
            'CatItemSize',
            'CatItemMoldCavity',
            'CatItemMoldProperty',
            'CatItemUnitBusiness',
            'CatItemStatus',
            'CatItemPackageMeasurement',
            'CatItemProductFamily',
            'CatItemUnitsPerPackage');
    }

    /**
     * CSV con UNA FILA POR VARIANTE.
     *
     * Las exportaciones existentes son por producto, así que imprimir etiquetas
     * de código de barras por talla era imposible: solo conocían el código del
     * padre. Esta salida es la que sirve para eso, y también para inventariar
     * (la unidad de conteo físico es la variante, no el modelo).
     *
     * Las columnas de atributo se resuelven en tiempo de ejecución: un tenant de
     * calzado tendrá Talla y Color, otro de bebidas Sabor y Tamaño, y no hay una
     * lista fija que sirva a los dos.
     *
     * No reutiliza exportTxtBartender: ese trabaja con los catálogos legacy
     * CatItemSize/CatColorsItem, anteriores al sistema de variantes y sin
     * relación con item_variants.
     */
    public function exportVariantsCsv(Request $request)
    {
        $warehouseId = $request->filled('warehouse_id') && $request->warehouse_id !== 'all'
            ? (int) $request->warehouse_id
            : null;

        $items = Item::where('has_variants', true)
            ->where('active', true)
            ->orderBy('description')
            ->get(['id', 'internal_id', 'description', 'currency_type_id']);

        $variantRows = app(\App\Services\Tenant\StockQueryService::class)
            ->variantRowsFor($items->pluck('id')->all(), $warehouseId);

        // Nombres de opción por producto, para rellenar las columnas de atributo.
        $optionNames = \App\Models\Tenant\ItemOption::whereIn('item_id', $items->pluck('id'))
            ->orderBy('position')
            ->get(['item_id', 'name']);

        // La cabecera necesita tantas columnas de atributo como opciones tenga el
        // producto con más opciones. El resto quedan vacías en su fila.
        $maxOpciones = $optionNames->groupBy('item_id')->map->count()->max() ?: 0;

        $valoresPorVariante = $this->variantOptionValuesMap($variantRows);

        // Nombre de almacén. Las filas son por variante Y almacén: sin esta
        // columna, una talla con stock en dos almacenes aparecía dos veces con
        // cifras distintas y parecía un duplicado del informe.
        $almacenes = \Modules\Inventory\Models\Warehouse::pluck('description', 'id')->all();

        $filename = 'variantes_' . now()->format('Ymd_His') . '.csv';

        $headers = ['Producto', 'Código producto', 'Variante', 'SKU', 'Código de barras', 'Almacén'];
        for ($i = 1; $i <= $maxOpciones; $i++) {
            $headers[] = 'Atributo ' . $i;
            $headers[] = 'Valor ' . $i;
        }
        array_push($headers,
            'Stock físico', 'Comprometido', 'Disponible',
            'Costo unitario', 'Precio venta',
            'Valorización costo', 'Valorización venta', 'Moneda'
        );

        $response = new StreamedResponse(function () use (
            $items, $variantRows, $optionNames, $maxOpciones, $valoresPorVariante, $headers, $almacenes
        ) {
            $out = fopen('php://output', 'w');

            // BOM para que Excel en Windows abra los acentos bien; sin él,
            // "Talla" sale como "Talla" pero "Tamaño" sale roto.
            fwrite($out, "ï»¿");
            fputcsv($out, $headers, ';');

            foreach ($items as $item) {
                $opciones = $optionNames->where('item_id', $item->id)->pluck('name')->values();

                foreach ($variantRows[$item->id] ?? [] as $v) {
                    $fila = [
                        $item->description,
                        $item->internal_id,
                        $v['display_name'],
                        $v['sku'],
                        $v['barcode'],
                        $v['warehouse_id'] !== null
                            ? ($almacenes[$v['warehouse_id']] ?? ('Almacén ' . $v['warehouse_id']))
                            : 'Sin almacén',
                    ];

                    $valores = $valoresPorVariante[$v['variant_id']] ?? [];
                    for ($i = 0; $i < $maxOpciones; $i++) {
                        $fila[] = $opciones[$i] ?? '';
                        $fila[] = $valores[$i] ?? '';
                    }

                    array_push($fila,
                        $v['stock'], $v['committed'], $v['available'],
                        $v['cost'], $v['price'],
                        $v['valuation_cost'], $v['valuation_price'],
                        $item->currency_type_id
                    );

                    fputcsv($out, $fila, ';');
                }
            }

            fclose($out);
        });

        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');

        return $response;
    }

    /**
     * [variant_id => [valor1, valor2, ...]] en el orden de posición de la opción,
     * para que la columna "Valor 1" corresponda siempre a "Atributo 1".
     */
    private function variantOptionValuesMap(array $variantRows): array
    {
        $variantIds = [];
        foreach ($variantRows as $rows) {
            foreach ($rows as $r) {
                $variantIds[] = $r['variant_id'];
            }
        }

        if (empty($variantIds)) return [];

        $rows = \Illuminate\Support\Facades\DB::connection('tenant')
            ->table('item_variant_value_map as m')
            ->join('item_option_values as ov', 'ov.id', '=', 'm.item_option_value_id')
            ->join('item_options as o', 'o.id', '=', 'ov.item_option_id')
            ->whereIn('m.item_variant_id', $variantIds)
            ->orderBy('o.position')
            ->get(['m.item_variant_id', 'ov.value']);

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->item_variant_id][] = $row->value;
        }

        return $map;
    }

    public function exportTxtBartender(Request $request)
    {
        ini_set("pcre.backtrack_limit", "50000000");

        $items = $request->items;
        $columns = $request->columns;

        $columnSelected = $this->getColumnsToBartender($columns);
        $columnsKey = array_keys($columnSelected);

        $itemCollect = collect($items)->map(function($item){

            if(sizeof($item['size']) > 0){
                $sizes = CatItemSize::whereIn('id',$item['size'])->get();
                $item['size'] = $sizes->pluck('name')->implode('-');
            }else{
                $item['size'] = " ";
            }

            if(sizeof($item['color']) > 0){
                $sizes = CatColorsItem::whereIn('id',$item['color'])->get();
                $item['color'] = $sizes->pluck('name')->implode('-');
            }else{
                $item['color'] = " ";
            }

            if(sizeof($item['status']) > 0){
                $sizes = CatItemStatus::whereIn('id',$item['status'])->get();
                $item['status'] = $sizes->pluck('name')->implode('-');
            }else{
                $item['status'] = " ";
            }

            $price_formated = $item['sale_unit_price'];
            $price_formated = $item['currency_type_symbol'].number_format($item['sale_unit_price'], 2);
            $item['sale_unit_price'] = $price_formated;

            return $item;
        });

        $dataItems = $itemCollect->flatMap(function ($item) use ($columnsKey)  {
            return array_map(function () use ($item,$columnsKey) {
                $item = array_intersect_key($item, array_flip($columnsKey));
                $orderedItem = array_replace(array_flip($columnsKey), $item);
                return $orderedItem ;
            }, range(1, $item['quantity_printer']));
        });

        $nombre_archivo = "TxtBartender".Carbon::now();

        $response = new StreamedResponse(function () use ($dataItems,$columnSelected) {
            $handle = fopen('php://output', 'w');

            $headers = array_values($columnSelected);

            fwrite($handle, implode(',', $headers) . "\n");

            foreach ($dataItems as $item) {
                $data = array_values($item);
                fwrite($handle, implode(',', $data) . "\n");
            }

            fclose($handle);
        });

        $response->headers->set('Content-Type', 'text/plain');
        $response->headers->set('Content-Disposition', 'attachment; filename="'.$nombre_archivo.'"');

        return $response;

    }

    private function getColumnsToBartender($columns){

        $optionalColumns = [
            'internal_id' => 'Código Interno',
            'description' => 'Nombre',
            'barcode' => 'Código de barras',
            'category' => 'Categoría',
            'unit_type_id' => 'Unidad',
            'brand' => 'Marca',
            'sale_unit_price' => 'Precio',
            'size' => 'Talla',
            'color' => 'Colores',
            'status' => 'Status'
        ];

        $selected = array_intersect_key($optionalColumns, array_flip($columns));

        return $selected;
    }

    /**
     * Fase 2 rediseño pricing: cálculo en tiempo real para el chip de margen
     * del form. Recibe los inputs del usuario (cost, margin, sale, discount)
     * y devuelve el snapshot completo con todos los derivados.
     *
     * Endpoint POST /items/calculate-price
     *
     * Body: {
     *   cost: float, landed_cost_extra_pct?: float,
     *   target_margin_pct?: float, min_margin_pct?: float,
     *   sale_price?: float, discount_pct?: float, compare_at_price?: float
     * }
     */
    public function calculatePrice(Request $request)
    {
        $cost = (float) $request->input('cost', 0);
        if ($cost < 0) {
            return response()->json(['success' => false, 'message' => 'cost debe ser >= 0'], 422);
        }

        try {
            $snapshot = PriceCalculator::snapshot(
                $cost,
                (float) $request->input('landed_cost_extra_pct', 0),
                $request->filled('target_margin_pct') ? (float) $request->input('target_margin_pct') : null,
                $request->filled('min_margin_pct')    ? (float) $request->input('min_margin_pct')    : null,
                $request->filled('sale_price')        ? (float) $request->input('sale_price')        : null,
                (float) $request->input('discount_pct', 0),
                $request->filled('compare_at_price')  ? (float) $request->input('compare_at_price')  : null
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        // Settings del tenant para que el frontend pueda mostrar el default
        // de min_margin si el item no tiene override propio
        $settings = PricingSettings::find(1);

        return [
            'success'  => true,
            'data'     => $snapshot,
            'settings' => $settings ? [
                'default_min_margin_pct' => (float) $settings->default_min_margin_pct,
                'block_sales_below_cost' => (bool) $settings->block_sales_below_cost,
            ] : null,
        ];
    }

    /**
     * Fase 2 rediseño pricing: devuelve costo sugerido (weighted average) e
     * info de competencia marketplace para que el seller decida con datos.
     *
     * Endpoint GET /items/{item}/price-recommendation
     */
    public function priceRecommendation($item)
    {
        $itemModel = Item::find($item);
        if (!$itemModel) {
            return response()->json(['success' => false, 'message' => 'item no encontrado'], 404);
        }

        $wac = \Modules\Purchase\Models\WeightedAverageCost::findLastWeightedAverageCost($item);
        $wacCost = $wac && isset($wac->weighted_cost) ? (float) $wac->weighted_cost : null;

        return [
            'success' => true,
            'data'    => [
                'item_id'              => (int) $item,
                'current_cost'         => (float) $itemModel->purchase_unit_price,
                'current_sale_price'   => (float) $itemModel->sale_unit_price,
                'wac_suggested_cost'   => $wacCost,
                'wac_diff_pct'         => $wacCost && $itemModel->purchase_unit_price > 0
                    ? round((($wacCost - $itemModel->purchase_unit_price) / $itemModel->purchase_unit_price) * 100, 2)
                    : null,
            ],
        ];
    }

}
