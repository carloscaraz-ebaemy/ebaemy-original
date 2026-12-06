<?php

namespace App\Http\Controllers;

use App\Models\System\MarketplaceCategory;
use App\Models\System\MarketplaceLead;
use App\Models\System\MarketplaceListing;
use App\Models\System\MarketplaceReview;
use App\Services\System\MarketplaceOrderDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Vista pública del marketplace central (ebaemy.com/marketplace).
 * Consume el índice marketplace_listings, no toca BDs de tenants.
 * La compra se transforma en un Lead que un Dispatcher convierte en Order dentro
 * del tenant dueño del producto.
 */
class MarketplaceController extends Controller
{
    /** Resultados de consultas repetidas dentro de la MISMA petición (vitrina). */
    private array $requestMemo = [];

    private function memo(string $key, \Closure $fn)
    {
        if (!array_key_exists($key, $this->requestMemo)) {
            $this->requestMemo[$key] = $fn();
        }
        return $this->requestMemo[$key];
    }

    /** Tarjetas por página de la rejilla del inicio limpio (ver index()). */
    public const HOME_GRID_PER_PAGE = 12;

    public function index(Request $request)
    {
        // Canonicalización: si solo viene ?shop=X (sin otros filtros) redirigimos
        // 301 a /marketplace/tienda/X. SEO sin contenido duplicado y OG correcto
        // (preview con logo de la tienda al compartir en WhatsApp/FB).
        if ($request->filled('shop') && $this->isPlainShopFilter($request)) {
            $sub = strtolower(trim((string) $request->input('shop')));
            if ($sub !== '') {
                return redirect()->route('marketplace.tenant', ['subdomain' => $sub], 301);
            }
        }

        $q              = MarketplaceListing::cleanQuery($request->input('q'));
        $q              = $q === '' ? null : $q;
        $category       = $request->input('category');
        $officialCatId  = $request->filled('official_category_id') ? (int) $request->input('official_category_id') : null;
        $sort           = $request->input('sort', 'relevance');
        // Filtros de precio — usa el campo efectivo (mp_price ?? price).
        $priceMin = $request->filled('price_min') ? max(0, (float) $request->input('price_min')) : null;
        $priceMax = $request->filled('price_max') ? max(0, (float) $request->input('price_max')) : null;

        // Detector de intent de precio en la query libre. Si el comprador
        // tipea '50 soles', 'S/ 50', 'menos de 100', interpretamos como
        // price_max=N en lugar de busqueda textual (que daria 0 resultados
        // porque 'soles' no aparece en ningun titulo de producto).
        if (!empty($q) && $priceMin === null && $priceMax === null) {
            $priceIntent = $this->detectPriceIntent($q);
            if ($priceIntent) {
                $priceMin = $priceIntent['min'] ?? null;
                $priceMax = $priceIntent['max'] ?? null;
                $q        = $priceIntent['remaining'] ?: null;
            }
        }
        // Lo que busca queda en sesion para poder ordenar los escaparates por
        // su interes (ofertas del dia). Se guarda despues del intent de precio
        // para no registrar el '50 soles' que ya no es busqueda textual.
        if (!empty($q)) {
            app(\App\Services\Marketplace\ShopperAffinityService::class)->pushQuery($q);
        }

        // Filtro por tienda — el sidebar lo expone como ?shop=<subdomain>.
        // Resolvemos contra hostnames.fqdn (subdomain.ebaemy.com).
        $shopSubdomain = $request->input('shop');
        $shopHostnameId = null;
        if ($shopSubdomain) {
            $shopHostnameId = \DB::connection('system')->table('hostnames')
                ->where('fqdn', 'like', strtolower($shopSubdomain) . '.%')
                ->value('id');
        }

        // Filtros booleanos del sidebar — todos opcionales, se activan solo
        // si vienen en query string. Validamos con boolean() para aceptar
        // ?on_offer=1 y ?on_offer=true igual.
        $onOfferOnly  = $request->boolean('on_offer');
        $verifiedOnly = $request->boolean('verified');
        $inStockOnly  = $request->boolean('in_stock');
        $packsOnly    = $request->boolean('packs');
        $brand        = $request->filled('brand') ? trim((string) $request->input('brand')) : null;

        // Filtros compartidos: se aplican a la query de resultados Y al conteo de
        // tiendas del sidebar (facetas) para que ambos cuadren. $includeShop=false
        // omite el filtro de tienda seleccionada (el facet muestra todas para
        // poder cambiar de tienda, estilo MercadoLibre).
        //
        // `$term` busca otro termino con los mismos filtros (comprobar una
        // correccion de errata) y `$loose` usa la busqueda FLEXIBLE en vez de
        // la exacta (ver MarketplaceListing::scopeSearchLoose).
        // `$includeOfficialCat=false` omite el filtro de categoria oficial: lo
        // usa la faceta «Categoría» del panel, que muestra todas las raices
        // con su numero para poder cambiar de una a otra (igual que tiendas).
        $applyFilters = function ($qb, bool $includeShop = true, ?string $term = null, bool $loose = false, bool $includeOfficialCat = true) use (
            $q, $category, $officialCatId, $shopHostnameId, $priceMin, $priceMax,
            $onOfferOnly, $verifiedOnly, $inStockOnly, $packsOnly, $brand
        ) {
            $term = $term ?? $q;
            ($loose ? $qb->searchLoose($term) : $qb->search($term))
                ->category($category)->inOfficialCategory($includeOfficialCat ? $officialCatId : null);
            if ($includeShop && $shopHostnameId) $qb->where('hostname_id', $shopHostnameId);
            // COALESCE(mp_price, price) → precio efectivo mostrado al usuario
            if ($priceMin !== null) $qb->whereRaw('COALESCE(mp_price, price) >= ?', [$priceMin]);
            if ($priceMax !== null) $qb->whereRaw('COALESCE(mp_price, price) <= ?', [$priceMax]);
            if ($onOfferOnly)  $qb->where('is_on_offer', true);
            if ($verifiedOnly) $qb->where('tenant_verified', true);
            if ($inStockOnly)  $qb->where('stock', '>', 0);
            if ($packsOnly)    $qb->where('is_pack', true);
            if ($brand)        $qb->where('brand_name', $brand);
            return $qb;
        };

        // Orden del listado. `$matchCount` solo llega en la busqueda flexible:
        // va POR DELANTE de todo, tambien de un orden por precio, porque ahi
        // hay productos que casan con todas menos una palabra y otros con la
        // mitad, y el precio solo ordena dentro de cada grupo.
        $applySort = function ($query, ?string $matchCount = null) use ($sort, $q) {
            if ($matchCount) {
                $query->orderByRaw("{$matchCount} DESC");
            }
            switch ($sort) {
                case 'price_asc':
                    $query->orderByRaw('COALESCE(mp_price, price) ASC');
                    break;
                case 'price_desc':
                    $query->orderByRaw('COALESCE(mp_price, price) DESC');
                    break;
                case 'newest':
                    $query->orderByDesc('created_at');
                    break;
                default:
                    // Relevance + DIVERSIDAD DE TIENDAS a nivel SQL (window function,
                    // MySQL 8). Rankeamos cada producto DENTRO de su tienda por
                    // relevancia (tenant_rank vía ROW_NUMBER) y ordenamos globalmente
                    // por ese rank primero → round-robin REAL en TODA la paginación:
                    // el 1er producto de cada tienda, luego el 2º de cada una, etc.
                    // Así ninguna pantalla queda dominada por una sola tienda (antes
                    // el ranking global agrupaba muchos productos del mismo seller).
                    //
                    // El orden de relevancia interno: destacados (no expirados), luego
                    // impulso de novedad (≤14 días, igual al badge "NUEVO"), después
                    // desempeño (score, vistas) y created_at como desempate. El cutoff
                    // de novedad va INLINE (no binding) a propósito: así no aparece en
                    // el SELECT/ORDER del COUNT de la paginación y no rompe el conteo.
                    $newCut = now()->subDays(14)->toDateTimeString();

                    // Con query de texto, la RELEVANCIA TEXTUAL manda sobre todo
                    // lo demas: no sirve que un destacado con muchas vistas se
                    // cuele arriba si solo casa a mitad de palabra (buscar "polo"
                    // devolvia "espolon calcaneo" primero). Ver
                    // MarketplaceListing::textRelevanceSql.
                    $textRelevance = MarketplaceListing::textRelevanceSql($q);
                    $relevanceOrder =
                        ($matchCount ? "{$matchCount} DESC, " : '')
                        . ($textRelevance ? "{$textRelevance} DESC, " : '')
                        . "CASE WHEN is_featured = 1 AND (featured_until IS NULL OR featured_until > NOW()) THEN 1 ELSE 0 END DESC, "
                        . "featured_score DESC, "
                        . "CASE WHEN created_at >= '{$newCut}' THEN 1 ELSE 0 END DESC, "
                        . "sort_score DESC, "
                        . "view_count DESC, "
                        . "created_at DESC";
                    $query->selectRaw(
                            "marketplace_listings.*, "
                            . "ROW_NUMBER() OVER (PARTITION BY hostname_id ORDER BY {$relevanceOrder}) AS tenant_rank"
                        );
                    // Con busqueda de texto: primero el grado de acierto, y la
                    // diversidad de tiendas intercala DENTRO de cada grado. Asi se
                    // conserva el round-robin (es intencional) sin que un match
                    // flojo de otra tienda adelante al producto que se buscaba.
                    if ($textRelevance) {
                        $query->orderByRaw("{$textRelevance} DESC");
                    }
                    $query->orderBy('tenant_rank')          // round-robin entre tiendas
                        ->orderByDesc('tenant_verified')    // dentro de cada ronda, verificadas primero
                        ->orderByRaw($relevanceOrder);      // y luego por relevancia
            }
        };

        $query = MarketplaceListing::published();
        $applyFilters($query);
        $applySort($query);

        // El inicio limpio (sin búsqueda, filtros ni otro orden) pagina de
        // HOME_GRID_PER_PAGE en HOME_GRID_PER_PAGE: encima de su rejilla va la
        // vitrina, y 24 tarjetas más eran ~1.100 nodos en el HTML inicial
        // que nadie ve al abrir. Se aplica a TODAS sus páginas (no solo a la
        // 1), para que ?page=N y el «cargar más» sigan siendo coherentes.
        $isHomeGrid = !$q && !$category && !$officialCatId && $priceMin === null && $priceMax === null
            && !$onOfferOnly && !$verifiedOnly && !$inStockOnly && !$packsOnly && !$shopSubdomain && !$brand
            && ($sort ?: 'relevance') === 'relevance';
        // Resultados de BÚSQUEDA en caché 5 min por (término, filtros, orden,
        // página): cada búsqueda eran 4 REGEXP por fila + count; a dos
        // compradores que buscan «arbol» les sirve la misma página.
        $searchCacheKey = $q ? 'mp_search_v1_' . md5(json_encode([
            mb_strtolower($q), $category, $officialCatId, $shopHostnameId, $priceMin, $priceMax,
            $onOfferOnly, $verifiedOnly, $inStockOnly, $packsOnly, $brand, $sort, (int) $request->input('page', 1),
        ])) : null;
        $perPage = $isHomeGrid ? self::HOME_GRID_PER_PAGE : 24;
        $listings = $searchCacheKey
            ? Cache::remember($searchCacheKey, 300, fn () => $query->paginate($perPage))
            : $query->paginate($perPage);
        $listings->withQueryString();

        // Busqueda flexible: true si lo que se muestra NO es la busqueda
        // exacta sino «parecidos» (la vista lo avisa).
        $looseSearch = false;

        // Rescate por errata: la busqueda no devolvio nada, asi que antes de
        // dar la cara con una pantalla vacia probamos si fue un error de
        // tecleo. Solo corrige contra palabras que existen en el catalogo, de
        // modo que la correccion siempre lleva a resultados reales.
        //
        // Tres guardas contra el bucle de redirecciones: no se reintenta si ya
        // venimos de un rescate (`rescued_from`), si el comprador pidio el
        // termino exacto (`exact`), o si la correccion es igual al original.
        if ($listings->total() === 0
            && !empty($q)
            && !$request->filled('rescued_from')
            && !$request->boolean('exact')
        ) {
            $sugerencia = app(\App\Services\Marketplace\SearchSpellRescue::class)->suggest($q);

            // Solo se redirige si la correccion encuentra algo: antes
            // «floreros colgantes» saltaba a «florero colgantes» y la pagina
            // seguia vacia, ahora con un aviso de correccion encima. Si no
            // encuentra, se sigue con la busqueda flexible del original.
            if ($sugerencia && $sugerencia !== $q
                && $applyFilters(MarketplaceListing::published(), true, $sugerencia)->exists()
            ) {
                // Se redirige en vez de rehacer la consulta aqui para que la
                // URL refleje lo que se esta mostrando: asi el enlace se puede
                // compartir y el boton de atras hace lo esperable.
                return redirect()->route('marketplace.index', array_merge(
                    $request->except(['page', 'rescued_from']),
                    ['q' => $sugerencia, 'rescued_from' => $q]
                ));
            }
        }

        // Busqueda FLEXIBLE: ni la exacta ni la correccion encontraron nada.
        // Se muestran los productos que tienen al menos la mitad de las
        // palabras, los que mas aciertan primero, con un aviso de que no son
        // exactos. Mismos filtros, orden (con el numero de aciertos delante),
        // diversidad de tiendas y paginacion. Dos consultas mas, y solo en
        // las busquedas que iban a dar la pantalla vacia.
        if ($listings->total() === 0 && !empty($q)
            && MarketplaceListing::looseMinMatches($q) !== null
        ) {
            $looseQuery = MarketplaceListing::published();
            $applyFilters($looseQuery, true, null, true);
            $applySort($looseQuery, MarketplaceListing::matchCountSql($q));
            $parecidos = $looseQuery->paginate(24)->withQueryString();

            if ($parecidos->total() > 0) {
                $listings    = $parecidos;
                $looseSearch = true;
            }
        }

        // Que busca la gente, y que busca sin encontrar. Se registra aqui
        // porque es el unico punto donde ya se conoce el total: hacerlo antes
        // obligaria a una consulta de conteo extra.
        //
        // Va DESPUES del rescate a proposito: si la busqueda se corrige y se
        // redirige, lo que cuenta es el termino que el comprador acabo viendo.
        // Registrar ademas la errata llenaria la lista de «sin resultados» de
        // casos que el sistema ya resuelve solo, tapando los que de verdad
        // piden catalogo nuevo.
        //
        // Solo la busqueda de la pagina, nunca el autocompletado: ese dispara
        // con cada tecla y llenaria la tabla de prefijos a medio escribir
        // («z», «za», «zap»...) que no son intenciones reales.
        if (!empty($q)) {
            app(\App\Services\Marketplace\SearchInsights::class)
                ->record($q, (int) $listings->total());
        }

        // Nota: la diversidad de tiendas en el orden 'relevance' ahora se
        // resuelve a nivel SQL (window function tenant_rank, ver el switch de
        // orden arriba), que intercala por tienda en TODA la paginación. Ya no
        // hace falta el reshuffle por página de diversifyBySeller() — que solo
        // reordenaba los 24 visibles y dejaba las páginas siguientes agrupadas.

        // Decora cada listing con los datos que la card necesita: dots de
        // color, thumbs de variantes con imagen, imagen primaria heredada
        // de la variante is_primary, y color activo. Reusable por todas
        // las acciones que renderizan grids de cards.
        //
        // Las tarjetas de los carruseles por categoría del inicio (vitrina,
        // ver más abajo) se cargan AQUÍ para decorarlas en la misma pasada
        // que la rejilla: mismas consultas de variantes/«también en», una
        // sola vez para los dos conjuntos.
        $showcase  = app(\App\Services\Marketplace\HomeShowcase::class);
        $rootStats = $showcase->roots();
        $isShowcaseHome = !$q && !$category && !$officialCatId && $priceMin === null && $priceMax === null
            && !$onOfferOnly && !$verifiedOnly && !$inStockOnly && !$packsOnly && !$shopSubdomain && !$brand
            && !$looseSearch && ($sort ?: 'relevance') === 'relevance' && $listings->currentPage() === 1;
        $reelRoots = collect();
        $reelItems = collect();
        if ($isShowcaseHome) {
            $reelRoots = $showcase->reelRoots();
            // Solo el PRIMER carrusel va en el HTML inicial (es el primer
            // pliegue y su primera tarjeta, el LCP en movil). Los demas, los
            // videos y las ofertas los trae el navegador al acercarse con el
            // scroll (showcaseSection). Con todo dentro el inicio pesaba
            // ~580 KB de HTML y ~1,8 s de Style & Layout en movil (2026-11-19).
            if ($reelRoots->isNotEmpty()) {
                $reelItems = $this->loadReelItems($reelRoots->take(1));
            }
        }
        $toDecorate = $reelItems->isEmpty() ? $listings : collect($listings->items())->concat($reelItems);

        $this->decorateListingsWithVariantData($toDecorate);
        $this->explodeVariantsIntoCards($listings, $q);
        $this->decorateListingsWithAlsoIn($toDecorate);
        $this->decorateListingsWithPersonalCoupon($toDecorate);

        // Facetas del sidebar — cacheadas 30min, igual que el resto de
        // agregados de esta pantalla. Son dos GROUP BY sobre toda la tabla y
        // NO dependen de los filtros de la petición: se recalculaban en cada
        // carga de la home para devolver siempre lo mismo. El catálogo cambia
        // cada 30 min como mucho (el cron de sync), así que la ventana de
        // caché coincide con la frecuencia real de cambio.
        $categories = Cache::remember('mp_facet_categories_v1', 1800, function () {
            return MarketplaceListing::published()
                ->whereNotNull('category_name')
                ->select('category_name')
                ->groupBy('category_name')
                ->orderBy('category_name')
                ->limit(40)
                ->pluck('category_name');
        });

        // Faceta de marcas — top marcas por nº de productos publicados. Faceta
        // facetada estilo Amazon/MercadoLibre; aprovecha brand_name ya sincronizado.
        $brands = Cache::remember('mp_facet_brands_v1', 1800, function () {
            return MarketplaceListing::published()
                ->whereNotNull('brand_name')
                ->where('brand_name', '!=', '')
                ->select('brand_name', \DB::raw('COUNT(*) as products_count'))
                ->groupBy('brand_name')
                ->orderByDesc(\DB::raw('COUNT(*)'))
                ->orderBy('brand_name')
                ->limit(30)
                ->pluck('brand_name');
        });

        // Árbol oficial (sólo raíces visibles) — cacheado 30min.
        $officialRoots = $this->getOfficialRootsCached();

        // Ofertas del día — solo en home (sin filtros). Cache 30min para no
        // pegarle a la BD en cada visita. Limite 12 productos: suficiente para
        // un carrusel destacado sin saturar visualmente. Solo se muestra si
        // hay 4+ ofertas; abajo de eso queda mejor ocultar la sección.
        $isHome = empty($q) && empty($category) && !$officialCatId
                  && $priceMin === null && $priceMax === null;
        $dailyOffers = $isHome ? $this->dailyOffersBase() : collect();

        // Top tiendas con productos publicados — sidebar de filtro por tienda.
        // Cache 30 min porque el ranking cambia lento. 12 max para no inflar
        // visualmente; las tiendas restantes quedan accesibles vía buscador.
        // v2: incluye logo y verified — útil para el sidebar del marketplace.
        // Limit subido de 12 → 20 para que se vean más tiendas (con buscador
        // inline + scroll vertical en el sidebar el shopper puede llegar a
        // cualquiera). MAX(tenant_verified) porque la query es agrupada y
        // el flag está repetido en todos los listings de la misma tienda.
        $mapShop = function ($s) {
            $sub = strtolower(strtok((string) $s->tenant_fqdn, '.')) ?: null;
            return (object) [
                'subdomain'      => $sub,
                'name'           => $s->tenant_name ?: $sub,
                'logo_url'       => $s->tenant_logo_url,
                'verified'       => (bool) $s->tenant_verified,
                'products_count' => (int) $s->products_count,
            ];
        };
        $shopSelect = function ($qb) {
            return $qb->whereNotNull('tenant_fqdn')
                ->select(
                    'tenant_fqdn',
                    'tenant_name',
                    \DB::raw('MAX(tenant_logo_url) as tenant_logo_url'),
                    \DB::raw('MAX(tenant_verified) as tenant_verified'),
                    \DB::raw('COUNT(*) as products_count')
                )
                ->groupBy('tenant_fqdn', 'tenant_name')
                ->orderByDesc(\DB::raw('MAX(tenant_verified)'))
                ->orderByDesc('products_count')
                ->limit(20);
        };

        $hasFilters = $q || $category || $officialCatId || $priceMin !== null || $priceMax !== null
            || $onOfferOnly || $verifiedOnly || $inStockOnly || $packsOnly || $brand;

        if ($hasFilters) {
            // Facetas acotadas a la búsqueda/filtros (sin el filtro de tienda) →
            // los conteos del sidebar cuadran con los resultados (no más "208"
            // cuando la búsqueda da 0).
            $fq = MarketplaceListing::published();
            $applyFilters($fq, false, null, $looseSearch);
            // Misma caché de 5 min que los resultados (una consulta REGEXP más por búsqueda).
            $shops = $searchCacheKey
                ? Cache::remember($searchCacheKey . '_shops_' . (int) $looseSearch, 300, fn () => $shopSelect($fq)->get()->map($mapShop)->filter(fn($s) => $s->subdomain)->values())
                : $shopSelect($fq)->get()->map($mapShop)->filter(fn($s) => $s->subdomain)->values();
        } else {
            // Home limpia → lista global cacheada (ranking lento).
            $shops = Cache::remember('mp_shops_top_v2', 1800, function () use ($shopSelect, $mapShop) {
                return $shopSelect(MarketplaceListing::published())->get()->map($mapShop)
                    ->filter(fn($s) => $s->subdomain)->values();
            });
        }

        // "Vistos recientemente" — solo si la home está sin filtros (es la
        // home propiamente dicha). Con filtros activos el usuario está
        // buscando algo específico y no quiere distracciones.
        $recentlyViewed = collect();
        $isCleanHome = !$q && !$category && !$officialCatId
                      && !$priceMin && !$priceMax
                      && !$onOfferOnly && !$verifiedOnly && !$inStockOnly && !$packsOnly
                      && !$shopSubdomain;
        // Solo para quien ha entrado: el bloque de recomendados lo necesita
        // para no repetirle lo que ya vio. Para el visitante anonimo NO se
        // calcula, porque su "visto recientemente" ya no se pinta en el
        // servidor: lo trae el navegador desde /marketplace/personalizacion,
        // y asi el HTML sale igual para todos y se puede cachear.
        if ($isCleanHome && auth('marketplace')->check()) {
            $recentlyViewed = app(\App\Services\Marketplace\RecentlyViewedService::class)
                ->listings(null, 8);
            if ($recentlyViewed->isNotEmpty()) {
                $this->decorateListingsWithVariantData($recentlyViewed);
            }
        }

        // Las ofertas del dia se mandan en su orden NEUTRO. El reordenado por
        // afinidad (lo que el visitante busco y vio) lo aplica el navegador
        // sobre el carrusel ya pintado, con el orden que le da
        // /marketplace/personalizacion. El algoritmo sigue viviendo en un solo
        // sitio: ShopperAffinityService. Ver personalization().

        // Cupones del comprador prximos a vencer (<=72h). Item 8 del
        // roadmap visibilidad  banner urgente en la home para incentivar
        // uso antes de que expiren.
        $expiringCoupons = collect();
        $mktUser = auth('marketplace')->user();
        if ($mktUser) {
            $expiringCoupons = \DB::connection('system')->table('marketplace_user_coupons as uc')
                ->join('marketplace_coupons as c', 'c.id', '=', 'uc.coupon_id')
                ->where('uc.user_id', $mktUser->id)
                ->where('c.is_active', true)
                ->whereNull('uc.used_at')
                ->where(function ($q) {
                    $q->whereNotNull('uc.expires_at')
                      ->where('uc.expires_at', '>=', now())
                      ->where('uc.expires_at', '<=', now()->addHours(72));
                })
                ->select('c.code', 'c.name', 'c.type', 'c.value', 'uc.expires_at')
                ->orderBy('uc.expires_at', 'asc')
                ->limit(3)
                ->get();
        }

        // "Recomendado para ti" — personalización on-site usando el perfil de
        // intereses por categoría ya calculado por RecalculateMarketplaceUserInterests
        // (hasta ahora solo alimentaba el digest semanal por email). Solo en home
        // limpia y para compradores logueados con historial.
        $recommendedForYou = collect();
        if ($isCleanHome && $mktUser) {
            $topCategoryIds = \DB::connection('system')->table('marketplace_user_interests')
                ->where('user_id', $mktUser->id)
                ->orderByDesc('score')
                ->limit(3)
                ->pluck('category_id')
                ->filter()
                ->all();

            if (!empty($topCategoryIds)) {
                $excludeIds = $recentlyViewed->pluck('id')->filter()->all();
                $recommendedForYou = MarketplaceListing::published()
                    ->whereIn('marketplace_category_id', $topCategoryIds)
                    ->when(!empty($excludeIds), fn($qq) => $qq->whereNotIn('id', $excludeIds))
                    ->orderByDesc('is_featured')
                    ->orderByDesc('sort_score')
                    ->orderByDesc('view_count')
                    ->limit(8)
                    ->get();
                if ($recommendedForYou->isNotEmpty()) {
                    $this->decorateListingsWithVariantData($recommendedForYou);
                }
            }
        }

        // ── Vitrina del inicio (fase 2 del rediseño) ─────────────────────
        // Portada de temporada, «Compra por categoría» y carruseles por
        // categoría: solo en el inicio limpio y en su primera página. Todo
        // sale del cálculo cacheado de HomeShowcase (10 min); por petición
        // solo se cargan por id las tarjetas de los carruseles.
        // (los carruseles ya se cargaron y decoraron junto a la rejilla, arriba)
        $hero = null;
        $categoryTiles = collect();
        $categoryReels = collect();
        $deferredSections = [];
        if ($isShowcaseHome) {
            $hero          = $showcase->hero();
            $categoryTiles = $rootStats->filter(fn ($r) => $r->image)->values();
            $categoryReels = $this->buildReels($reelRoots->take(1), $reelItems);

            // Lo que va bajo el pliegue: un hueco con alto reservado por
            // seccion que el navegador rellena al acercarse (partials/
            // showcase-deferred). Solo se anuncia lo que tiene contenido: los
            // carruseles 2-5 ya se sabe por la cache de HomeShowcase, los
            // videos y las ofertas por sus caches (lectura, sin cargar nada).
            foreach ($reelRoots->slice(1) as $r) {
                $deferredSections[] = (object) [
                    'key'   => 'reel-' . $r->id,
                    'kind'  => 'reel',
                    'title' => $r->name,
                    'url'   => route('marketplace.category_official', ['fullSlug' => $r->full_slug]),
                ];
            }
            if ($showcase->hasVideos()) {
                $deferredSections[] = (object) ['key' => 'videos', 'kind' => 'videos', 'title' => 'Míralo en video', 'url' => null];
            }
            if ($dailyOffers->count() >= 4) {
                $deferredSections[] = (object) [
                    'key'   => 'ofertas',
                    'kind'  => 'offers',
                    'title' => '🔥 Ofertas del día',
                    'url'   => route('marketplace.index', ['on_offer' => 1]),
                ];
            }
        }

        // Faceta «Categoría» del panel: raíces visibles con su número. Sin
        // filtros, el número global (cacheado); con búsqueda o filtros, el de
        // ESOS resultados (sin el propio filtro de categoría), para que cuadre
        // con lo que se ve — una consulta agrupada, solo cuando se filtra.
        if ($hasFilters) {
            $rootOf = $showcase->rootOfMap();
            $byCat  = $applyFilters(MarketplaceListing::published(), true, null, $looseSearch, false)
                ->whereNotNull('marketplace_category_id')
                ->selectRaw('marketplace_category_id, COUNT(*) as c')
                ->groupBy('marketplace_category_id')
                ->pluck('c', 'marketplace_category_id');
            $perRoot = [];
            foreach ($byCat as $catId => $c) {
                $root = $rootOf[$catId] ?? null;
                if ($root) $perRoot[$root] = ($perRoot[$root] ?? 0) + (int) $c;
            }
            $categoryFacet = $rootStats
                ->map(fn ($r) => (object) ['id' => $r->id, 'name' => $r->name, 'full_slug' => $r->full_slug, 'count' => $perRoot[$r->id] ?? 0])
                ->filter(fn ($r) => $r->count > 0 || $r->id === $officialCatId)
                ->sortByDesc('count')->values();
        } else {
            $categoryFacet = $rootStats;
        }

        return view('marketplace.index', compact(
            'listings', 'categories', 'officialRoots', 'dailyOffers',
            'q', 'category', 'officialCatId',
            'sort', 'priceMin', 'priceMax',
            'shops', 'shopSubdomain',
            'onOfferOnly', 'verifiedOnly', 'inStockOnly', 'packsOnly',
            'brand', 'brands',
            'recentlyViewed', 'expiringCoupons', 'recommendedForYou',
            'looseSearch',
            'isShowcaseHome', 'hero', 'categoryTiles', 'categoryReels', 'categoryFacet',
            'deferredSections'
        ));
    }

    /**
     * Autocomplete del buscador del marketplace. Devuelve hasta 8 productos
     * matcheando título, internal_id, brand_name, category_name o tenant_name
     * por LIKE. JSON liviano (no decoración de variantes) para que el
     * dropdown responda fluido (~80ms target).
     *
     * Cache en memoria por query corto: si 100 usuarios buscan "polo" en 1min,
     * pegamos a DB una vez. TTL 60s.
     */
    /**
     * Newsletter del marketplace — opt-in público desde el footer. Crea o
     * actualiza una MarketingContact con consent_marketing=true. Respeta
     * decisiones previas de opt-out (no reactiva contactos que se dieron de
     * baja). Throttle por IP a nivel de ruta.
     */
    /**
     * Las ofertas del dia tal como las ve TODO el mundo: mismo contenido y
     * mismo orden para cualquier visitante, cacheadas 30 min y rotando por
     * franja de 6h.
     *
     * El reordenado por afinidad del visitante NO se hace aqui: iria dentro
     * del HTML y haria la pagina distinta para cada uno, que es justo lo que
     * impide cachearla. Lo hace el navegador con el orden que le da
     * MarketplaceController::personalization.
     */
    /**
     * Una sección de la vitrina del inicio que va bajo el pliegue, como
     * fragmento HTML: `reel-{idRaiz}` (carruseles 2-5), `videos` («Míralo en
     * video») u `ofertas` (Ofertas del día). El inicio deja en su lugar un
     * hueco con alto reservado y la pide al acercarse con el scroll
     * (partials/showcase-deferred); sin JS queda un enlace rastreable.
     *
     * El fragmento es igual para todos (nada del visitante: ni cupones
     * personales ni el orden de afinidad, que aplica el navegador), así que se
     * cachea en público unos minutos. Lo pesado ya viene de la cache de 10 min
     * de HomeShowcase / dailyOffersBase; aquí solo se cargan por id las
     * tarjetas. 204 si la sección se quedó sin contenido.
     */
    public function showcaseSection(Request $request, string $seccion)
    {
        $html = $this->renderShowcaseSection($seccion);

        $res = $html === '' ? response('', 204) : response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        return $res->header('Cache-Control', 'public, max-age=300')
                   ->header('X-Robots-Tag', 'noindex');
    }

    /**
     * Todas las secciones diferidas de una vez: `?s=reel-86,reel-104,videos`.
     * Devuelve {clave: html} (html vacío = sección sin contenido).
     *
     * Por qué (2026-12-03): el inicio pedía cada sección por separado, recién
     * tras el evento `load` y solo al acercarse con el scroll. El servidor
     * está en EE. UU. y desde Perú cada ida y vuelta cuesta ~160 ms: en un
     * móvil con 4G las secciones bajo el pliegue se quedaban en blanco 4-5 s.
     * Ahora el navegador las pide todas en UNA petición apenas termina de
     * leer el HTML, y aquí cada fragmento sale de una caché de 5 min.
     */
    public function showcaseSections(Request $request)
    {
        $keys = array_values(array_unique(array_filter(
            explode(',', (string) $request->query('s', '')),
            fn ($k) => preg_match('/^(reel-\d+|videos|ofertas)$/', $k)
        )));
        $out = [];
        foreach (array_slice($keys, 0, 12) as $k) {
            $out[$k] = $this->renderShowcaseSection($k);
        }

        return response()->json($out)
            ->header('Cache-Control', 'public, max-age=300')
            ->header('X-Robots-Tag', 'noindex');
    }

    /** El HTML de una sección diferida, cacheado 5 min (es igual para todos). */
    private function renderShowcaseSection(string $seccion): string
    {
        return (string) Cache::remember('mp_showcase_frag_v1_' . $seccion, 300, function () use ($seccion) {
            $html = $this->buildShowcaseSection($seccion);

            return app(\App\Http\Middleware\CentralizeMarketplaceImages::class)->rewrite($html);
        });
    }

    private function buildShowcaseSection(string $seccion): string
    {
        $showcase = app(\App\Services\Marketplace\HomeShowcase::class);
        $html = '';

        if (preg_match('/^reel-(\d+)$/', $seccion, $m)) {
            $roots = $showcase->reelRoots()->filter(fn ($r) => (int) $r->id === (int) $m[1])->values();
            if ($roots->isNotEmpty()) {
                $items = $this->loadReelItems($roots);
                $this->decorateListingsWithVariantData($items);
                $this->decorateListingsWithAlsoIn($items);
                $reels = $this->buildReels($roots, $items);
                if ($reels->isNotEmpty()) {
                    $html = view('marketplace.partials.showcase-fragment', ['section' => 'reel', 'reels' => $reels])->render();
                }
            }
        } elseif ($seccion === 'videos') {
            $videos = $showcase->videoRow();
            if ($videos->isNotEmpty()) {
                $html = view('marketplace.partials.showcase-fragment', ['section' => 'videos', 'videos' => $videos])->render();
            }
        } else { // ofertas
            $offers = $this->dailyOffersBase();
            if ($offers->count() >= 4) {
                $html = view('marketplace.partials.showcase-fragment', ['section' => 'offers', 'offers' => $offers])->render();
            }
        }

        return $html;
    }

    /**
     * El drawer «Categorías» (partials/category-drawer) del marketplace
     * central, pedido por el navegador al acercarse al botón en vez de viajar
     * oculto en el HTML de cada página. Igual para todos: cache pública.
     */
    public function categoryMenu()
    {
        $html = view('marketplace.partials.category-drawer', [
            'marketplaceNavCategories' => \App\Http\ViewComposers\MarketplaceLayoutComposer::navCategories(),
            'navScopedToSubdomain'     => null,
        ])->render();

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8'])
            ->header('Cache-Control', 'public, max-age=600')
            ->header('X-Robots-Tag', 'noindex');
    }

    /**
     * Tarjetas de los carruseles de esas raíces: las primeras REEL_RENDER (+3
     * de margen por si alguna dejó de estar publicada) de su selección
     * cacheada. published() otra vez: en los 10 min de cache un producto pudo
     * quedarse sin stock o ser pausado.
     */
    private function loadReelItems(\Illuminate\Support\Collection $roots): \Illuminate\Support\Collection
    {
        $ids = $roots
            ->map(fn ($r) => array_slice($r->reel_ids, 0, \App\Services\Marketplace\HomeShowcase::REEL_RENDER + 3))
            ->flatten()->unique()->values()->all();

        return $ids ? MarketplaceListing::published()->whereIn('id', $ids)->get() : collect();
    }

    /** Arma los carruseles (raíz + tarjetas en el orden de la selección). */
    private function buildReels(\Illuminate\Support\Collection $roots, \Illuminate\Support\Collection $items): \Illuminate\Support\Collection
    {
        if ($items->isEmpty()) {
            return collect();
        }
        $byId = $items->keyBy('id');
        return $roots->map(fn ($r) => (object) [
            'root'  => $r,
            'items' => collect($r->reel_ids)->map(fn ($id) => $byId[$id] ?? null)->filter()
                ->take(\App\Services\Marketplace\HomeShowcase::REEL_RENDER)->values(),
        ])->filter(fn ($reel) => $reel->items->count() >= \App\Services\Marketplace\HomeShowcase::REEL_MIN)->values();
    }

    private function dailyOffersBase()
    {
        // v5: 'diversity-first' + ROTACION por franja de 6h. El reparto por
        // tienda ya funcionaba, pero con pocas tiendas en oferta el rail
        // mostraba SIEMPRE las dos mismas ofertas de cada una, y en movil
        // (donde caben ~2 cards) parecia el escaparate de una sola tienda. La
        // franja cambia que ofertas de cada tienda salen, sin tocar el reparto
        // ni perder el cache.
        $rotSlot = (int) (now()->dayOfYear * 4 + intdiv((int) now()->hour, 6));

        return Cache::remember('mp_daily_offers_v6_' . $rotSlot, 1800, function () use ($rotSlot) {
            // Pool amplio de candidatos: si una sola tienda concentra las
            // ofertas de mayor descuento, un limit pequeño (30) la dejaba
            // monopolizar el top y el cap de 2/tienda recortaba el carrusel
            // por debajo del umbral de 4 → la sección desaparecía. Con un
            // pool grande entran ofertas de TODAS las tiendas antes de
            // aplicar la diversidad.
            $candidates = MarketplaceListing::published()
                ->onOffer()
                ->orderByDesc('discount_pct')
                ->orderByDesc('view_count')
                ->limit(300)
                ->get();

            // Agrupar por tenant preservando el orden por descuento (la mejor
            // oferta de cada tienda queda primera en su grupo). El orden de
            // aparición de los grupos = tienda con el descuento más alto
            // primero.
            $byTenant = [];
            foreach ($candidates as $c) {
                $byTenant[$c->hostname_id][] = $c;
            }

            // Cuantas menos tiendas tengan oferta, mas ofertas por tienda
            // hacen falta para que el rail no quede corto. Con 4 tiendas (el
            // caso real hoy) salen 16 cards en vez de 8.
            $tenantCount  = count($byTenant);
            $perTenantCap = $tenantCount >= 8 ? 2 : ($tenantCount >= 5 ? 3 : 4);
            $maxCards     = 18;

            // Rotar el punto de partida DENTRO de cada tienda: la franja
            // decide por donde se empieza, y el desfase por hostname evita
            // que todas las tiendas salten a la vez. La tienda con 141
            // ofertas deja de mostrar eternamente las mismas dos.
            foreach ($byTenant as $hid => $offers) {
                $n = count($offers);
                if ($n > $perTenantCap) {
                    $start = ($rotSlot + (int) $hid) % $n;
                    $byTenant[$hid] = array_merge(
                        array_slice($offers, $start),
                        array_slice($offers, 0, $start)
                    );
                }
            }

            // Intercalar tiendas (round-robin): ronda 0 toma una oferta de
            // CADA tienda, ronda 1 la siguiente, etc. Así el carrusel alterna
            // tiendas (tienda A, B, C, D, A, B…) en vez de agrupar las
            // ofertas de cada una juntas.
            $diverse = collect();
            for ($round = 0; $round < $perTenantCap; $round++) {
                foreach ($byTenant as $offers) {
                    if (isset($offers[$round])) {
                        $diverse->push($offers[$round]);
                        if ($diverse->count() >= $maxCards) break 2;
                    }
                }
            }

            return $diverse;
        });
    }

    /**
     * Lo que la pagina NO puede traer dentro si se quiere cachear: lo que es
     * de cada visitante.
     *
     * Devuelve dos cosas, en una sola peticion y con `no-store`:
     *   · `offers_order` — los ids de las ofertas del dia en el orden que le
     *     toca a ESTE visitante segun lo que busco y vio. El navegador
     *     reordena el carrusel que ya esta pintado; no se vuelve a mandar su
     *     HTML. El algoritmo sigue en ShopperAffinityService y en ningun sitio
     *     mas: portarlo a JS habria dejado la misma regla escrita dos veces en
     *     dos lenguajes, y la que se olvide de actualizar seria la que falla.
     *   · `recently_viewed` — el HTML de las cards de "Vistos recientemente".
     *     Se manda renderizado, con el mismo partial que usa el servidor, para
     *     no acabar con una copia de la card en JavaScript: tiene que seguir
     *     siendo la misma en las cuatro vistas que la pintan.
     *
     * Si esto falla o el visitante no tiene JS, la pagina se queda como salio
     * del servidor: ofertas en su orden neutro y sin bloque de vistos. Se
     * degrada, no se rompe.
     */
    public function personalization(Request $request)
    {
        $excluir = $request->filled('excluir') ? (int) $request->input('excluir') : null;

        // Ficha de producto: aquí se apunta la vista (buzón) y el «visto
        // recientemente» (sesión). Antes iba en show(); con el HTML en caché
        // compartida show() no se ejecuta para la mayoría de las visitas.
        if ($excluir) {
            $hostnameId = MarketplaceListing::where('id', $excluir)->value('hostname_id');
            if ($hostnameId !== null) {
                app(\App\Services\Marketplace\ViewEventBuffer::class)->record($excluir, (int) $hostnameId, 'views');
                app(\App\Services\Marketplace\RecentlyViewedService::class)->push($excluir);
            }
        }

        $recientes = app(\App\Services\Marketplace\RecentlyViewedService::class)
            ->listings($excluir, 8);

        $html = '';
        if ($recientes->isNotEmpty()) {
            $this->decorateListingsWithVariantData($recientes);
            $this->explodeVariantsIntoCards($recientes);
            $this->decorateListingsWithAlsoIn($recientes);
            $this->decorateListingsWithPersonalCoupon($recientes);
            $html = view('marketplace.partials.recently-viewed-items', [
                'recentlyViewed' => $recientes,
            ])->render();
        }

        $orden  = [];
        $ofertas = $this->dailyOffersBase();
        if ($ofertas->isNotEmpty()) {
            $orden = app(\App\Services\Marketplace\ShopperAffinityService::class)
                ->rankOffers($ofertas, $recientes)
                ->pluck('id')
                ->filter()
                ->values()
                ->all();
        }

        return response()
            ->json([
                'offers_order'    => $orden,
                'recently_viewed' => $html,
                'recently_count'  => $recientes->count(),
            ])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    /**
     * Entrega el token CSRF por separado, fuera del HTML.
     *
     * El token es distinto para cada visitante, asi que mientras viva dentro
     * de la pagina esa pagina NO se puede cachear: dos visitantes anonimos
     * reciben HTML distinto y una cache compartida serviria el token de uno
     * al otro. Sacandolo de aqui, el HTML del marketplace es identico para
     * todos y el token lo pide el navegador cuando le hace falta.
     *
     * Normalmente el JS lo saca de la cookie `XSRF-TOKEN`, que Laravel pone
     * en cada respuesta. Este endpoint es para el caso en que la pagina venga
     * de una cache (una respuesta cacheada no lleva `Set-Cookie`, asi que el
     * visitante puede llegar sin cookie). `no-store` porque esta respuesta es
     * justo lo unico que nunca se debe compartir entre visitantes.
     */
    public function csrf(Request $request)
    {
        return response()
            ->json(['token' => csrf_token()])
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
    }

    public function newsletterSubscribe(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|email|max:180',
        ]);

        $email = mb_strtolower(trim($data['email']));

        try {
            $existing = \App\Models\System\MarketingContact::query()
                ->where('email', $email)
                ->first();

            if ($existing && $existing->opted_out) {
                // Respetamos la decisión previa — no reactivamos silenciosamente
                return response()->json([
                    'success' => false,
                    'message' => 'Este email se dio de baja previamente. Para reactivar tu suscripción, escríbenos a soporte@ebaemy.com.',
                ], 422);
            }

            if ($existing) {
                $existing->update([
                    'consent_marketing' => true,
                    'consent_at'        => $existing->consent_at ?: now(),
                    'consent_source'    => $existing->consent_source ?: 'footer_newsletter',
                ]);
            } else {
                \App\Models\System\MarketingContact::create([
                    'email'             => $email,
                    'consent_marketing' => true,
                    'consent_source'    => 'footer_newsletter',
                    'source'            => 'marketplace_footer',
                    'source_ip'         => $request->ip(),
                    'source_ua'         => \Illuminate\Support\Str::limit((string) $request->userAgent(), 250, ''),
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => '¡Gracias! Te avisaremos de ofertas y nuevas tiendas.',
            ]);
        } catch (\Throwable $e) {
            \Log::warning('[Newsletter] subscribe failed', ['error' => $e->getMessage(), 'email' => $email]);
            return response()->json([
                'success' => false,
                'message' => 'No se pudo procesar tu suscripción. Intenta de nuevo en un momento.',
            ], 500);
        }
    }

    /** Columnas mínimas para las tarjetas de sugerencia. */
    private const SUGGEST_COLS = [
        'id', 'slug', 'title', 'image_url', 'price', 'mp_price',
        'tenant_name', 'tenant_fqdn', 'is_on_offer', 'discount_pct',
        'is_pack', 'stock',
    ];

    private function mapListingForSuggest($l): array
    {
        return [
            'slug'         => $l->slug,
            'title'        => $l->title,
            'image_url'    => $l->image_url,
            'price'        => (float) ($l->mp_price ?: $l->price),
            'tenant_name'  => $l->tenant_name,
            'is_on_offer'  => (bool) $l->is_on_offer,
            'discount_pct' => (int) $l->discount_pct,
            'is_pack'      => (bool) $l->is_pack,
            'out_of_stock' => (int) $l->stock <= 0,
        ];
    }

    /** Productos populares + categorías top (para foco vacío y "sin resultados"). */
    private function suggestPopular(): array
    {
        return \Cache::remember('mp_suggest_popular_v1', 300, function () {
            $popular = MarketplaceListing::published()
                ->orderByRaw('CASE WHEN is_featured = 1 AND (featured_until IS NULL OR featured_until > NOW()) THEN 1 ELSE 0 END DESC')
                ->orderByDesc('view_count')
                ->limit(6)
                ->get(self::SUGGEST_COLS)
                ->map(fn ($l) => $this->mapListingForSuggest($l))
                ->values();

            $categories = MarketplaceListing::published()
                ->whereNotNull('category_name')->where('category_name', '!=', '')
                ->select('category_name', \DB::raw('COUNT(*) as c'))
                ->groupBy('category_name')
                ->orderByDesc('c')
                ->limit(8)
                ->pluck('category_name')
                ->values();

            return ['suggestions' => [], 'shops' => [], 'popular' => $popular, 'categories' => $categories];
        });
    }

    public function searchSuggest(Request $request)
    {
        $q = MarketplaceListing::cleanQuery($request->input('q', ''));

        // Foco con input vacío → sugerencias populares + categorías.
        if (mb_strlen($q) < 2) {
            return response()->json($this->suggestPopular());
        }

        $cacheKey = 'mp_suggest_v6_' . md5(mb_strtolower($q));
        $data = \Cache::remember($cacheKey, 60, function () use ($q) {
            $qNorm = trim(preg_replace('/\s+/', ' ', $q));

            ['listings' => $listings, 'shops' => $shops] = $this->buscarParaSugerencia($qNorm);

            $out = ['suggestions' => $listings, 'shops' => $shops];

            if ($listings->isNotEmpty() || $shops->isNotEmpty()) {
                return $out;
            }

            // Vacio. Antes de decir "sin resultados" probamos si fue una errata.
            //
            // El filtro ya aguanta las faltas que SUENAN igual («cogines» ->
            // «cojines»), que se resuelven sin llegar aqui. Lo que queda son
            // las que no suenan igual: letras cambiadas de sitio u omitidas
            // («zapatila», «audifnos»). Para eso ya existe SearchSpellRescue,
            // que corrige por distancia contra el vocabulario REAL del
            // catalogo. Solo estaba enchufado en la pagina de resultados, no
            // aqui: el desplegable se quedaba mudo, que es justo lo que se
            // reporto el 2026-10-05 («no me muestra ninguna otra opcion»).
            $correccion = app(\App\Services\Marketplace\SearchSpellRescue::class)->suggest($qNorm);

            if ($correccion && $correccion !== $qNorm) {
                $rescate = $this->buscarParaSugerencia($correccion);

                if ($rescate['listings']->isNotEmpty() || $rescate['shops']->isNotEmpty()) {
                    return [
                        'suggestions'    => $rescate['listings'],
                        'shops'          => $rescate['shops'],
                        'corrected_to'   => $correccion,
                        'corrected_from' => $qNorm,
                    ];
                }
            }

            // Ni corrigiendo: busqueda FLEXIBLE (al menos la mitad de las
            // palabras), la misma que el listado. `loose` hace que el
            // desplegable avise de que no son resultados exactos.
            if (MarketplaceListing::looseMinMatches($qNorm) !== null) {
                $parecidos = $this->buscarParaSugerencia($qNorm, true);
                if ($parecidos['listings']->isNotEmpty()) {
                    return [
                        'suggestions' => $parecidos['listings'],
                        'shops'       => $shops,
                        'loose'       => true,
                    ];
                }
            }

            // Nada: populares + categorías para no dejar el vacío.
            return array_merge($out, $this->suggestPopular());
        });

        return response()->json($data);
    }

    /**
     * Las dos consultas del desplegable para un termino dado.
     *
     * Extraido porque se ejecutan dos veces: con lo que se tecleo y, si eso no
     * devolvio nada, con la correccion. Tenerlo en un solo sitio evita que las
     * dos pasadas puedan discrepar en orden o en columnas.
     *
     * @return array{listings:\Illuminate\Support\Collection,shops:\Illuminate\Support\Collection}
     */
    private function buscarParaSugerencia(string $termino, bool $loose = false): array
    {
        // El filtro es el MISMO scopeSearch del listado — antes estaba
        // duplicado aqui y las dos busquedas podian discrepar.
        // Relevancia textual primero: el desplegable solo tiene 8 huecos,
        // no puede gastarlos en coincidencias a mitad de palabra con
        // muchas vistas. Puede venir null (query sin letras ni digitos,
        // tipo '!!'): entonces se omite el termino.
        $textRelevance = MarketplaceListing::textRelevanceSql($termino);

        // `$loose`: segunda pasada flexible, ordenada primero por cuantas
        // palabras casan (ver MarketplaceListing::scopeSearchLoose).
        $matchCount = $loose ? MarketplaceListing::matchCountSql($termino) : null;

        $listings = MarketplaceListing::published()
            ->when($loose, fn ($qb) => $qb->searchLoose($termino), fn ($qb) => $qb->search($termino))
            ->when($matchCount, fn ($qb) => $qb->orderByRaw("{$matchCount} DESC"))
            ->when($textRelevance, fn ($qb) => $qb->orderByRaw("{$textRelevance} DESC"))
            ->orderByRaw('CASE WHEN is_featured = 1 AND (featured_until IS NULL OR featured_until > NOW()) THEN 1 ELSE 0 END DESC')
            ->orderByDesc('view_count')
            ->limit(8)
            ->get(self::SUGGEST_COLS)
            ->map(fn ($l) => $this->mapListingForSuggest($l))
            ->values();

        // En la pasada flexible las tiendas ya se buscaron (y no salio ninguna).
        $shops = $loose ? collect() : MarketplaceListing::published()
            ->where('tenant_name', 'like', '%' . $termino . '%')
            ->select('tenant_name', 'tenant_fqdn', \DB::raw('COUNT(*) as products_count'))
            ->groupBy('tenant_name', 'tenant_fqdn')
            ->orderByDesc('products_count')
            ->limit(3)
            ->get()
            ->map(function ($s) {
                $sub = strtolower(strtok((string) $s->tenant_fqdn, '.')) ?: null;
                return [
                    'name'           => $s->tenant_name,
                    'subdomain'      => $sub,
                    'products_count' => (int) $s->products_count,
                ];
            })
            ->values();

        return ['listings' => $listings, 'shops' => $shops];
    }

    /**
     * Autocompletado de DNI/RUC en el checkout: dado un documento, devuelve el
     * nombre/razón social (y ubigeo para RUC) para rellenar el formulario.
     *
     * - RUC (11 díg) → reusa RucValidationService (apiperu.dev → SUNAT scraper).
     * - DNI (8 díg)  → apiperu.dev /api/dni con el token de system.configurations.
     *
     * Degrada con elegancia: si no hay token o el provider falla, responde
     * { ok:false } sin error visible — el comprador simplemente escribe a mano.
     */
    public function lookupDocument(Request $request)
    {
        $type   = strtoupper(trim((string) $request->input('type', '')));
        $number = preg_replace('/\D+/', '', (string) $request->input('number', ''));

        // RUC ───────────────────────────────────────────────────────────────
        if ($type === 'RUC' || strlen($number) === 11) {
            if (strlen($number) !== 11) {
                return response()->json(['ok' => false]);
            }
            $cacheKey = 'mp_doc_ruc_v2_' . $number;
            return response()->json(\Cache::remember($cacheKey, 86400, function () use ($number) {
                try {
                    $res = app(\App\Services\System\RucValidationService::class)->validate($number);
                    if (!empty($res['business_name'])) {
                        return [
                            'ok'         => true,
                            'type'       => 'RUC',
                            'name'       => $res['business_name'],
                            'address'    => $res['fiscal_address'] ?? null,
                            'department' => $res['department'] ?? null,
                            'province'   => $res['province'] ?? null,
                            'district'   => $res['district'] ?? null,
                        ];
                    }
                } catch (\Throwable $e) {
                    \Log::warning('mp lookupDocument RUC falló', ['e' => $e->getMessage()]);
                }
                return ['ok' => false];
            }));
        }

        // DNI ───────────────────────────────────────────────────────────────
        if ($type === 'DNI' || strlen($number) === 8) {
            if (strlen($number) !== 8) {
                return response()->json(['ok' => false]);
            }
            $cacheKey = 'mp_doc_dni_' . $number;
            return response()->json(\Cache::remember($cacheKey, 86400, function () use ($number) {
                try {
                    $config = \App\Models\System\Configuration::first();
                    $token  = $config->token_apiruc ?? null;
                    if (!$token) return ['ok' => false];
                    $url = ($config->url_apiruc ?? null)
                        ?: config('configuration.api_service_url', 'https://apiperu.dev');
                    $resp = \Illuminate\Support\Facades\Http::timeout(10)
                        ->withHeaders(['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'])
                        ->get(rtrim($url, '/') . '/api/dni/' . $number);
                    if ($resp->ok()) {
                        $data = $resp->json('data') ?? [];
                        $name = $data['nombre_completo']
                            ?? trim(($data['nombres'] ?? '') . ' ' . ($data['apellido_paterno'] ?? '') . ' ' . ($data['apellido_materno'] ?? ''));
                        if (!empty(trim((string) $name))) {
                            return ['ok' => true, 'type' => 'DNI', 'name' => trim($name)];
                        }
                    }
                } catch (\Throwable $e) {
                    \Log::warning('mp lookupDocument DNI falló', ['e' => $e->getMessage()]);
                }
                return ['ok' => false];
            }));
        }

        return response()->json(['ok' => false]);
    }

    /**
     * Decora un paginator/colección de listings con los datos que usa la card
     * del marketplace: dots de color con su imagen, thumbs de variantes con
     * imagen propia, y la "variante principal" que define la imagen y el
     * color activo por defecto. Lo invocan todas las acciones que renderizan
     * grids de cards (index, category, categoryOfficial, tenantPage) para
     * que las cards se vean igual en todas las vistas.
     *
     * Side effect: setea $listing->variant_thumbs, $listing->color_dots,
     * $listing->primary_image_url, $listing->active_color_hex/value.
     */
    private function decorateListingsWithVariantData($listings): void
    {
        // Soporta tanto paginators (Paginator::items() devuelve array) como
        // Collections (no tienen items(); iteramos directo). El '??' anterior
        // NO atrapaba BadMethodCallException — tiraba 500 al recibir Collection
        // (caso de favoritos, recently-viewed, tenant page con get()).
        if ($listings instanceof \Illuminate\Contracts\Pagination\Paginator) {
            $iterable = $listings->items();
        } else {
            $iterable = $listings;
        }
        $listingIds = collect($iterable)->pluck('id');
        if ($listingIds->isEmpty()) return;

        // Memo por petición: la vitrina decora 4-5 secciones con muchos
        // productos repetidos; cada una repetía estas tres consultas.
        $memoKey = md5($listingIds->sort()->values()->implode(','));
        $variantImages = $this->memo('variantImages_' . $memoKey, fn () => \App\Models\System\MarketplaceListingVariant::query()
            ->whereIn('listing_id', $listingIds)
            ->where('is_active', true)
            ->whereNotNull('image_url')
            ->orderBy('listing_id')
            ->orderBy('id')
            ->get(['id', 'listing_id', 'tenant_variant_id', 'display_name', 'image_url'])
            ->groupBy('listing_id'));

        // Color values: dots circulares en cards. Reglas:
        //  1. La opción debe llamarse "color" (case-insensitive).
        //  2. value.color_hex no nulo (los que solo tienen imagen se descartan).
        //  3. Al menos una variante activa con stock > 0 usa ese value.
        $colorValuesByListing = $this->memo('colorValues_' . $memoKey, fn () => \DB::connection('system')->table('marketplace_listing_option_values as v')
            ->join('marketplace_listing_options as o', 'o.id', '=', 'v.option_id')
            ->whereIn('o.listing_id', $listingIds)
            ->whereRaw('LOWER(o.name) LIKE ?', ['%color%'])
            ->whereNotNull('v.color_hex')
            ->whereExists(function ($q) {
                $q->select(\DB::raw(1))
                    ->from('marketplace_listing_variant_values as vv')
                    ->join('marketplace_listing_variants as lv', 'lv.id', '=', 'vv.listing_variant_id')
                    ->whereColumn('vv.option_value_id', 'v.id')
                    ->where('lv.is_active', true)
                    ->where('lv.stock', '>', 0);
            })
            ->orderBy('o.listing_id')
            ->orderBy('v.position')
            ->select(
                'o.listing_id',
                'v.value',
                'v.color_hex',
                \DB::connection('system')->raw('(
                    SELECT lv.image_url
                    FROM marketplace_listing_variant_values vv
                    INNER JOIN marketplace_listing_variants lv
                        ON lv.id = vv.listing_variant_id
                    WHERE vv.option_value_id = v.id
                      AND lv.is_active = 1
                      AND lv.stock > 0
                      AND lv.image_url IS NOT NULL
                    ORDER BY lv.id ASC
                    LIMIT 1
                ) AS image_url')
            )
            ->get()
            ->groupBy('listing_id'));

        // Variante "principal" — define imagen + color activo por defecto.
        $primaryByListing = $this->memo('primaryBy_' . $memoKey, fn () => \DB::connection('system')->table('marketplace_listing_variants as lv')
            ->whereIn('lv.listing_id', $listingIds)
            ->where('lv.is_active', true)
            ->whereNotNull('lv.image_url')
            ->leftJoin('marketplace_listing_variant_values as vv', 'vv.listing_variant_id', '=', 'lv.id')
            ->leftJoin('marketplace_listing_option_values as ov', 'ov.id', '=', 'vv.option_value_id')
            ->leftJoin('marketplace_listing_options as o', 'o.id', '=', 'ov.option_id')
            ->select(
                'lv.listing_id',
                'lv.id as variant_id',
                'lv.image_url',
                'lv.is_primary',
                'lv.stock',
                \DB::raw("MAX(CASE WHEN LOWER(o.name) LIKE '%color%' THEN ov.color_hex END) AS active_color_hex"),
                \DB::raw("MAX(CASE WHEN LOWER(o.name) LIKE '%color%' THEN ov.value     END) AS active_color_value")
            )
            ->groupBy('lv.listing_id', 'lv.id', 'lv.image_url', 'lv.is_primary', 'lv.stock')
            ->orderByDesc('lv.is_primary')
            ->orderByRaw('lv.stock > 0 DESC')
            ->orderBy('lv.id')
            ->get()
            ->groupBy('listing_id')
            ->map(fn($rows) => $rows->first()));

        foreach ($listings as $l) {
            // Los puntos de variante son botones de 20 px: con la foto completa
            // (hasta 195 KB cada una) el inicio descargaba ~1,1 MB que nadie
            // veia (Lighthouse, 2026-11-19). Van con la `_small` (256 px), o la
            // `_medium` si no hay; `thumb_url` null = se pinta la completa.
            $l->variant_thumbs = $variantImages->get($l->id, collect())->take(4)
                ->each(function ($vt) {
                    $vt->thumb_url = \App\Services\Marketplace\ImageVariantUrl::sibling($vt->image_url, ['_small', '_medium']);
                });
            $l->color_dots     = $colorValuesByListing->get($l->id, collect())->take(5);

            $primary = $primaryByListing->get($l->id);
            $l->primary_image_url   = $primary->image_url   ?? null;
            // Miniatura de 512 px de ESA foto de variante para el srcset de la
            // card: thumb_image_url es la del padre y no vale para otra foto
            // (feedback_srcset_ignora_src). Sin ella la card bajaba el original.
            $l->primary_thumb_url   = $l->primary_image_url
                ? \App\Services\Marketplace\ImageVariantUrl::sibling($l->primary_image_url, ['_medium'])
                : null;
            $l->active_color_hex    = $primary->active_color_hex ?? null;
            $l->active_color_value  = $primary->active_color_value ?? null;
        }
    }

    /**
     * Si alguna palabra del nombre de la variante («Rojo / M») empieza por
     * alguna de las grafías buscadas, o si su SKU contiene lo tecleado. Al
     * inicio de palabra en el nombre, como el filtro; el SKU casa a mitad,
     * igual que `internal_id` en MarketplaceListing::scopeSearch.
     *
     * @param array<int,string> $grafias
     * @param array<int,string> $tokens  palabras buscadas tal cual (para el SKU)
     */
    private function variantMatchesSearch(?string $nombre, array $grafias, ?string $sku = null, array $tokens = []): bool
    {
        // Medidas a su forma canonica, como el indice: la variante «2.40 m»
        // casa con lo buscado «240cm».
        $palabras = preg_split(
            '/[^\p{L}\p{N}]+/u',
            \App\Services\System\SearchMeasures::normalize(
                \App\Services\System\MarketplaceListingSyncService::normalizeForSearch((string) $nombre)
            ),
            -1,
            PREG_SPLIT_NO_EMPTY
        );
        foreach ($palabras as $p) {
            foreach ($grafias as $g) {
                if ($g !== '' && str_starts_with($p, $g)) {
                    return true;
                }
            }
        }
        if ($sku !== null && $sku !== '') {
            $skuNorm = \App\Services\System\MarketplaceListingSyncService::normalizeForSearch($sku);
            foreach ($tokens as $t) {
                $t = \App\Services\System\MarketplaceListingSyncService::normalizeForSearch($t);
                if (mb_strlen($t) >= 3 && str_contains($skuNorm, $t)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Expande cada producto CON variantes en UNA card por variante: la grilla
     * muestra cada color/talla individualmente (decisión de negocio). Reusa el
     * MISMO partial — clona el listing y sobreescribe imagen/precio/título/stock
     * con los de la variante, y marca `variant_card_id` (id de
     * marketplace_listing_variants) para que la card enlace a `?variant=<id>`.
     *
     * La expansión es POR PÁGINA, después de paginar: la paginación, el orden
     * (relevance + round-robin de tiendas), los filtros y el total
     * («N productos») siguen siendo por PRODUCTO; solo cambia cuántas cards
     * caben en la página. Por eso no se expande en SQL.
     *
     * Reglas:
     *  - Solo variantes activas y CON stock: las agotadas no son card propia.
     *  - Si NINGUNA variante con stock tiene foto propia → UNA sola card del
     *    padre (nueve cards con la misma foto no ayudan a elegir).
     *  - Variante sin foto (habiendo otras con foto) usa la foto del PRODUCTO.
     *  - Título «<producto> — <variante>»; precio, oferta y stock son los de
     *    la variante que publica el sync (ItemVariant::offerFor).
     *  - Sin búsqueda NO se expande: el catálogo (inicio, categorías, página
     *    de tienda) muestra una tarjeta por producto. Decisión del dueño
     *    2026-11-18: expandido, un solo producto llenaba el catálogo con sus
     *    variantes. Las variantes como tarjetas son solo para la búsqueda.
     *  - Con búsqueda (`$q`): si alguna variante casa con lo buscado por
     *    nombre o SKU («polo rojo» → la variante Rojo) salen SOLO esas; si
     *    ninguna casa (se buscó el producto: «colgantes») salen TODAS las
     *    que tienen stock, hasta 12 por producto.
     *
     * Solo aplica a paginators (las rails de "recomendados/recién vistos" se
     * quedan con 1 card por producto). Llamar DESPUÉS de
     * decorateListingsWithVariantData en las vistas de listado.
     */
    /**
     * Modos del desdoble, decisión del dueño 2026-12-03:
     *  - 'search' (por defecto): solo cuando hay texto buscado. En el inicio y
     *    los carruseles un producto con 8 colores no debe ocupar 8 tarjetas ni
     *    tapar a las demás tiendas.
     *  - 'always': página de la tienda dentro del marketplace. Una tienda con
     *    un solo producto y varias variantes se veía abandonada con una tarjeta.
     *  - 'sparse': categorías. Solo en la primera página y si la grilla tiene
     *    menos de SPARSE_GRID_MAX tarjetas, con tope SPARSE_CARDS_EACH por
     *    producto; al crecer la categoría vuelve sola a una tarjeta por producto.
     */
    private const SPARSE_GRID_MAX   = 8;
    private const SPARSE_CARDS_EACH = 3;

    private function explodeVariantsIntoCards($listings, ?string $q = null, string $mode = 'search'): void
    {
        if (!$listings instanceof \Illuminate\Contracts\Pagination\Paginator) {
            return;
        }
        $items = collect($listings->items());
        $hayBusqueda = trim((string) $q) !== '';
        if (!$hayBusqueda) {
            if ($mode === 'search') {
                return;
            }
            if ($mode === 'sparse' && ($items->count() >= self::SPARSE_GRID_MAX || $listings->currentPage() > 1)) {
                return;
            }
        }
        $variantListingIds = $items->filter(fn($l) => !empty($l->has_variants))->pluck('id');
        if ($variantListingIds->isEmpty()) {
            return;
        }

        $variantsByListing = \App\Models\System\MarketplaceListingVariant::whereIn('listing_id', $variantListingIds)
            ->where('is_active', true)
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->get()
            ->groupBy('listing_id');

        // Grafías de cada palabra buscada (plural, erratas): las mismas que
        // usa el filtro, para que la variante elegida cuadre con él.
        $tokensBuscados  = MarketplaceListing::searchTokens($q);
        $grafiasBuscadas = [];
        foreach ($tokensBuscados as $tok) {
            foreach (MarketplaceListing::tokenSpellings($tok) as $g) {
                $grafiasBuscadas[] = $g;
            }
        }
        $buscando = !empty($tokensBuscados);
        $maxCards = $buscando ? 12 : 6;
        if ($mode === 'sparse' && !$buscando) {
            $maxCards = self::SPARSE_CARDS_EACH;
        }

        $expanded = collect();
        foreach ($items as $l) {
            $variants = $variantsByListing->get($l->id);
            // Solo cards de variantes CON stock (las agotadas no se muestran en la
            // grilla, igual que published() filtra productos sin stock).
            $inStock = $variants ? $variants->filter(fn($v) => (int) $v->stock > 0) : collect();

            // Decisión del dueño 2026-11-18: una variante SIN foto propia no sale
            // como tarjeta (se puede elegir y comprar en la ficha). Si ninguna
            // tiene foto, sale la tarjeta del producto.
            $conFoto = $inStock->filter(fn ($v) => !empty($v->image_url));

            $explotar = !empty($l->has_variants) && $variants && $variants->count() >= 2 && $conFoto->isNotEmpty();
            if (!$explotar) {
                $expanded->push($l);
                continue;
            }

            $mostrar = $conFoto;
            if ($grafiasBuscadas) {
                $casan = $inStock->filter(fn ($v) => $this->variantMatchesSearch($v->display_name, $grafiasBuscadas, $v->sku, $tokensBuscados));
                if ($casan->isNotEmpty()) {
                    // Lo buscado es una variante concreta («polo rojo»): si no
                    // tiene foto, la tarjeta del producto, nunca otros colores.
                    $casanConFoto = $casan->filter(fn ($v) => !empty($v->image_url));
                    if ($casanConFoto->isEmpty()) {
                        $expanded->push($l);
                        continue;
                    }
                    $mostrar = $casanConFoto;
                }
            }
            $mostrar = $mostrar->take($maxCards);

            // La foto del producto, no la de la variante principal: una
            // variante sin foto no debe mostrar la de otra.
            $parentImg = $l->image_url ?: ($l->primary_image_url ?? null);

            foreach ($mostrar as $v) {
                // Sin foto no hay card: ni la variante ni el padre tienen
                // imagen -> la card saldria con el bloque "Sin imagen".
                // El seller lo ve como alerta en su panel de productos.
                $cardImg = $v->image_url ?: $parentImg;
                if (!$cardImg) {
                    continue;
                }
                // Oferta vencida que el sync aún no limpió: precio de lista.
                $ofertaVigente = (bool) $v->is_on_offer
                    && (empty($v->offer_ends_at) || $v->offer_ends_at->isFuture());
                $unit = (float) ($v->price ?: $l->display_price);
                if (!$ofertaVigente && $v->is_on_offer && (float) $v->original_price > 0) {
                    $unit = (float) $v->original_price;
                }
                $nombreVar = trim((string) $v->display_name);
                $card = clone $l;
                $card->variant_card_id     = $v->id;                       // marca: card de variante concreta
                $card->has_variants        = false;                        // precio exacto, sin "Desde", sin dots
                $card->title               = ($nombreVar !== '' && mb_strtolower($nombreVar) !== mb_strtolower(trim((string) $l->title)))
                    ? ($l->title . ' — ' . $nombreVar)
                    : $l->title;
                $card->primary_image_url   = $cardImg;
                $card->image_url           = $v->image_url ?: $l->image_url;
                $card->secondary_image_url = null;
                // La miniatura de 512px es la del PRODUCTO: la tarjeta la usa
                // cuando primary_image_url == image_url (aquí siempre), así que
                // heredada mostraba la foto general en cada tarjeta de variante.
                $card->thumb_image_url     = null;
                // La reducida de la foto que SÍ pinta esta card (la de la variante).
                $card->primary_thumb_url   = \App\Services\Marketplace\ImageVariantUrl::sibling($cardImg, ['_medium']);
                $card->gallery_image_urls  = [];                           // la galería del padre no es de esta variante
                // display_price es accessor (lee mp_price/price) → seteamos
                // las columnas para que muestre el precio de la variante.
                $card->price               = $unit;
                $card->mp_price            = null;
                $card->original_price      = $ofertaVigente ? $v->original_price : null;
                $card->is_on_offer         = $ofertaVigente;
                $card->discount_pct        = $ofertaVigente ? $v->discount_pct : null;
                // «hasta -X%» (variant_partial) describe al producto; esta card
                // es una variante exacta.
                if (($card->discount_source ?? null) !== 'flash_sale') {
                    $card->discount_source = null;
                }
                $card->stock               = (int) $v->stock;
                $card->color_dots          = collect();
                $card->variant_thumbs      = collect();
                $expanded->push($card);
            }
        }
        $listings->setCollection($expanded);
    }

    /**
     * Decora cada listing con personal_discount y personal_price si el
     * comprador logueado tiene un cupon de plataforma aplicable a esa
     * tienda. Hace una sola query a marketplace_user_coupons al inicio
     * y aplica en memoria.
     *
     * El descuento se calcula sobre el precio efectivo (display_price)
     * y respeta min_subtotal del cupon — si el precio individual del
     * producto no llega al minimo, no se aplica (el descuento aparece
     * recien en checkout cuando el subtotal del cart si cumple).
     */
    private function decorateListingsWithPersonalCoupon($listings): void
    {
        $user = \Illuminate\Support\Facades\Auth::guard('marketplace')->user();
        if (!$user) return;

        if ($listings instanceof \Illuminate\Contracts\Pagination\Paginator) {
            $iterable = $listings->items();
        } else {
            $iterable = $listings;
        }
        if (empty($iterable) || (is_countable($iterable) && count($iterable) === 0)) return;

        // Cupones vigentes del user (no usados, dentro de ventana, activos).
        $now = now();
        $coupons = \DB::connection('system')->table('marketplace_user_coupons as uc')
            ->join('marketplace_coupons as c', 'c.id', '=', 'uc.coupon_id')
            ->where('uc.user_id', $user->id)
            ->whereNull('uc.used_at')
            ->where('c.is_active', true)
            ->where(function ($q) use ($now) {
                $q->whereNull('uc.expires_at')->orWhere('uc.expires_at', '>', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('c.valid_until')->orWhere('c.valid_until', '>', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('c.valid_from')->orWhere('c.valid_from', '<=', $now);
            })
            ->select(
                'uc.id as assignment_id',
                'c.code', 'c.type', 'c.value', 'c.min_subtotal', 'c.max_discount',
                'c.scope', 'c.tenant_id'
            )
            ->get();
        if ($coupons->isEmpty()) return;

        // Indexamos por scope para lookup rapido por listing.
        $platformCoupons = $coupons->where('scope', 'platform')->values();
        $tenantCoupons   = $coupons->where('scope', 'tenant')->groupBy('tenant_id');

        foreach ($iterable as $l) {
            $effPrice = (float) (($l->mp_price ?? null) ?: $l->price ?? 0);
            if ($effPrice <= 0) continue;

            // Candidatos para esta tienda: platform + los del hostname_id.
            $candidates = $platformCoupons->concat(
                $tenantCoupons->get((int) $l->hostname_id, collect())
            );

            $bestDiscount = 0;
            $bestCode = null;
            foreach ($candidates as $c) {
                // min_subtotal: el precio individual del producto debe llegar.
                if ($c->min_subtotal !== null && $effPrice < (float) $c->min_subtotal) continue;
                $raw = $c->type === 'percent'
                    ? round($effPrice * ((float) $c->value / 100), 2)
                    : (float) $c->value;
                if ($c->type === 'percent' && $c->max_discount !== null) {
                    $raw = min($raw, (float) $c->max_discount);
                }
                $raw = min($raw, $effPrice);
                if ($raw > $bestDiscount) {
                    $bestDiscount = $raw;
                    $bestCode = $c->code;
                }
            }
            if ($bestDiscount > 0) {
                $l->personal_discount = $bestDiscount;
                $l->personal_price    = round($effPrice - $bestDiscount, 2);
                $l->personal_code     = $bestCode;
            }
        }
    }

    /**
     * Decora cada listing con also_in_count + also_in_min_price: cuantas
     * OTRAS tiendas publican el mismo producto y a que precio minimo. Es
     * el feature que distingue un marketplace de una coleccion de tiendas
     * sueltas — el comprador ve de un vistazo si puede ahorrar comparando.
     *
     * Agrupamos por LOWER(TRIM(title)) en una sola query. Cada listing
     * obtiene also_in_count (tiendas distintas excluyendo la propia) y
     * also_in_min_price (precio efectivo minimo entre todos).
     */
    private function decorateListingsWithAlsoIn($listings): void
    {
        if ($listings instanceof \Illuminate\Contracts\Pagination\Paginator) {
            $iterable = $listings->items();
        } else {
            $iterable = $listings;
        }
        if (empty($iterable) || (is_countable($iterable) && count($iterable) === 0)) return;

        $titleKeys = [];
        foreach ($iterable as $l) {
            $k = mb_strtolower(trim((string) ($l->title ?? '')));
            $l->_also_key = $k;
            $l->also_in_count = 0;
            $l->also_in_min_price = null;
            if ($k !== '') $titleKeys[$k] = true;
        }
        if (empty($titleKeys)) return;
        $keys = array_keys($titleKeys);

        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $rows = MarketplaceListing::published()
            ->whereRaw("LOWER(TRIM(title)) IN ($placeholders)", $keys)
            ->select('hostname_id', 'title', 'price', 'mp_price')
            ->get();

        $groups = [];
        foreach ($rows as $r) {
            $k = mb_strtolower(trim((string) $r->title));
            if ($k === '') continue;
            $effective = (float) ($r->mp_price ?: $r->price);
            $groups[$k][] = ['hostname_id' => (int) $r->hostname_id, 'price' => $effective];
        }

        foreach ($iterable as $l) {
            $k = $l->_also_key ?? '';
            if ($k === '' || empty($groups[$k])) continue;
            $rowsK = $groups[$k];
            $otherHosts = [];
            $minOtherPrice = null;
            foreach ($rowsK as $r) {
                if ($r['hostname_id'] === (int) $l->hostname_id) continue;
                $otherHosts[$r['hostname_id']] = true;
                if ($r['price'] > 0 && ($minOtherPrice === null || $r['price'] < $minOtherPrice)) {
                    $minOtherPrice = $r['price'];
                }
            }
            $l->also_in_count = count($otherHosts);
            $l->also_in_min_price = $minOtherPrice;
        }
    }

    /**
     * Raíces publicables del árbol oficial con conteo de listings. Cacheado
     * 30 min — el SuperAdmin rara vez cambia el árbol y el TTL corto basta.
     */
    private function getOfficialRootsCached()
    {
        // v3: solo `active()` para children — `visible()` (is_visible_in_marketplace)
        // está marcado en muchas roots pero NO en sus subcategorías, así que filtrar
        // por visible aquí dejaba la mayoría de roots con children vacíos. La root
        // ya pasó por visible() arriba; los hijos solo necesitan estar activos.
        return Cache::remember('marketplace_public_roots_v3', 1800, function () {
            return MarketplaceCategory::query()
                ->active()
                ->visible()
                ->roots()
                ->orderBy('sort_order')
                ->with(['children' => function ($q) {
                    $q->active()->orderBy('sort_order')
                      ->select(['id', 'parent_id', 'name', 'slug', 'full_slug', 'icon', 'listings_count_cache']);
                }])
                ->get(['id', 'name', 'slug', 'full_slug', 'icon', 'image', 'listings_count_cache']);
        });
    }

    /**
     * Página de categoría con SEO propio: URL canónica distinta a /marketplace?category=X,
     * meta tags específicos, JSON-LD BreadcrumbList. Listado filtrado por categoría.
     * Usa el mismo scope published y sorting del index.
     */
    public function category(Request $request, string $categorySlug)
    {
        // Migración Fase D: si el slug viejo coincide con una categoría oficial
        // (por slug final, no full_slug), redirigimos 301 a la URL canónica nueva.
        // Así recuperamos el SEO de las URLs legacy sin romper backlinks.
        $officialMatch = MarketplaceCategory::query()
            ->where('slug', $categorySlug)
            ->active()
            ->visible()
            ->first();
        if ($officialMatch) {
            return redirect()->to('/marketplace/c/' . $officialMatch->full_slug, 301);
        }

        // El slug es URL-friendly; recuperamos el category_name real buscando por
        // Str::slug(category_name) === $categorySlug sobre categorías publicadas.
        $category = MarketplaceListing::published()
            ->whereNotNull('category_name')
            ->get(['category_name'])
            ->pluck('category_name')
            ->unique()
            ->first(fn($c) => \Illuminate\Support\Str::slug($c) === $categorySlug);

        if (!$category) {
            abort(404);
        }

        $sort     = $request->input('sort', 'relevance');
        $priceMin = $request->filled('price_min') ? max(0, (float) $request->input('price_min')) : null;
        $priceMax = $request->filled('price_max') ? max(0, (float) $request->input('price_max')) : null;

        $query = MarketplaceListing::published()
            ->with(['hostname:id,fqdn']) // eager load — evita N+1 al renderizar links de tienda
            ->where('category_name', $category);

        if ($priceMin !== null) $query->whereRaw('COALESCE(mp_price, price) >= ?', [$priceMin]);
        if ($priceMax !== null) $query->whereRaw('COALESCE(mp_price, price) <= ?', [$priceMax]);

        switch ($sort) {
            case 'price_asc':  $query->orderByRaw('COALESCE(mp_price, price) ASC');  break;
            case 'price_desc': $query->orderByRaw('COALESCE(mp_price, price) DESC'); break;
            case 'newest':     $query->orderByDesc('created_at');                    break;
            default:
                // Mismo impulso de novedad que el index: nuevos (≤14 días) arriba,
                // luego por desempeño.
                $query->orderByRaw('CASE WHEN created_at >= ? THEN 1 ELSE 0 END DESC', [now()->subDays(14)->toDateTimeString()])
                      ->orderByDesc('sort_score')->orderByDesc('view_count')->orderByDesc('created_at');
        }

        $listings = $query->paginate(24)->withQueryString();
        $this->decorateListingsWithVariantData($listings);
        $this->explodeVariantsIntoCards($listings, null, 'sparse');
        $this->decorateListingsWithAlsoIn($listings);
        $this->decorateListingsWithPersonalCoupon($listings);
        // Total de la categoría — NO depende de los filtros de la petición
        // (es el "de N productos" del encabezado), así que se cachea en vez de
        // contar toda la tabla en cada visita.
        $total = Cache::remember('mp_cat_total_v1_' . md5((string) $category), 1800, function () use ($category) {
            return MarketplaceListing::published()->where('category_name', $category)->count();
        });

        return view('marketplace.category', compact('listings', 'category', 'categorySlug', 'sort', 'priceMin', 'priceMax', 'total'));
    }

    /**
     * Página de categoría oficial del marketplace. URL canónica:
     *   /marketplace/c/{fullSlug}   p.ej. /marketplace/c/hogar/muebles/sillas
     *
     * Filtra por la FK `marketplace_category_id` incluyendo toda la descendencia
     * (una categoría padre muestra productos publicados en cualquier hoja interna).
     *
     * Convive con /marketplace/categoria/{categorySlug} (legacy basada en
     * category_name string). En Fase E, cuando >95% de listings tengan FK,
     * se retira la vieja.
     */
    public function categoryOfficial(Request $request, string $fullSlug)
    {
        $fullSlug = trim($fullSlug, '/');
        $category = MarketplaceCategory::query()
            ->where('full_slug', $fullSlug)
            ->active()
            ->visible()
            ->first();

        if (!$category) {
            abort(404);
        }

        $sort     = $request->input('sort', 'relevance');
        $priceMin = $request->filled('price_min') ? max(0, (float) $request->input('price_min')) : null;
        $priceMax = $request->filled('price_max') ? max(0, (float) $request->input('price_max')) : null;

        $query = MarketplaceListing::published()->inOfficialCategory($category->id);

        if ($priceMin !== null) $query->whereRaw('COALESCE(mp_price, price) >= ?', [$priceMin]);
        if ($priceMax !== null) $query->whereRaw('COALESCE(mp_price, price) <= ?', [$priceMax]);

        switch ($sort) {
            case 'price_asc':  $query->orderByRaw('COALESCE(mp_price, price) ASC');  break;
            case 'price_desc': $query->orderByRaw('COALESCE(mp_price, price) DESC'); break;
            case 'newest':     $query->orderByDesc('created_at');                    break;
            default:
                // Mismo impulso de novedad que el index: nuevos (≤14 días) arriba.
                $query->orderByRaw('CASE WHEN created_at >= ? THEN 1 ELSE 0 END DESC', [now()->subDays(14)->toDateTimeString()])
                      ->orderByDesc('sort_score')->orderByDesc('view_count')->orderByDesc('created_at');
        }

        $listings = $query->paginate(24)->withQueryString();
        $this->decorateListingsWithVariantData($listings);
        $this->explodeVariantsIntoCards($listings, null, 'sparse');
        $this->decorateListingsWithAlsoIn($listings);
        $this->decorateListingsWithPersonalCoupon($listings);
        $total = Cache::remember('mp_catoff_total_v1_' . $category->id, 1800, function () use ($category) {
            return MarketplaceListing::published()->inOfficialCategory($category->id)->count();
        });

        // Breadcrumb oficial: ancestros + self
        $breadcrumb = $category->ancestorsAndSelf();

        // Subcategorías inmediatas del nodo actual (si no es hoja) — para navegación lateral
        $subcategories = MarketplaceCategory::query()
            ->active()
            ->visible()
            ->where('parent_id', $category->id)
            ->orderBy('sort_order')
            ->get(['id', 'name', 'full_slug', 'icon', 'listings_count_cache']);

        $activeCategoryFullSlug = $category->full_slug;

        return view('marketplace.category_official', compact(
            'listings', 'category', 'breadcrumb', 'subcategories',
            'sort', 'priceMin', 'priceMax', 'total',
            'activeCategoryFullSlug'
        ));
    }

    /**
     * Galería de una variante para la ficha: [{thumb, full}] o null. La
     * miniatura es la versión _medium (512px) que genera el pipeline; si no
     * existiera, la ficha cae a la completa (onerror).
     */
    private function variantGalleryForShow($variant): ?array
    {
        $urls = $variant->gallery_image_urls ?? null;
        if (!is_array($urls) || !$urls) return null;

        $out = [];
        foreach (array_values(array_unique(array_filter($urls))) as $u) {
            $out[] = [
                'full'  => $u,
                'thumb' => preg_replace('/(\.[a-z0-9]+)$/i', '_medium$1', $u),
            ];
        }
        return $out ?: null;
    }

    public function show(string $slug)
    {
        // Activos con foto, aunque esten agotados (ver scopeHasPublicPage). Los
        // pausados/rechazados devuelven 404 para no exponer productos retirados
        // en búsquedas Google.
        $listing = MarketplaceListing::hasPublicPage()
            ->where('slug', $slug)
            ->firstOrFail();

        // Pageview — se APUNTA, no se suma. Antes esto eran dos escrituras
        // sincronas (`view_count + 1` y el upsert del dia) sobre la misma fila
        // del mismo producto: con un producto popular MySQL las serializa y la
        // cola de locks acaba frenando a todo el mundo. Ahora es un INSERT en
        // un buzon que nadie bloquea, y `marketplace:flush-view-events` lo
        // suma una vez por minuto. Ver ViewEventBuffer.
        // Desde la fase 3 (2026-12-06) la vista y los «vistos recientemente»
        // se apuntan en personalization(?excluir=), que el navegador llama
        // en cada ficha: esta respuesta puede venir de la caché compartida
        // (mp.cache) sin pasar por aquí. De paso los rastreadores sin JS ya
        // no inflan el contador. Ver personalization().

        // Tracking persistente cross-device del comprador logueado. Dedupe
        // por (user_id, listing_id) en los ultimos 60s para no inflar la
        // tabla si recarga la ficha. El dispatch es async — nunca frena
        // el render. Si la queue no esta corriendo, los jobs se acumulan
        // y los procesa cuando arranque.
        $mktUserId = auth('marketplace')->id();
        if ($mktUserId) {
            $cacheKey = "mkt_view_dedup:{$mktUserId}:{$listing->id}";
            if (!\Cache::has($cacheKey)) {
                \Cache::put($cacheKey, 1, 60);
                \App\Jobs\Marketplace\RecordMarketplaceUserView::dispatch(
                    (int) $mktUserId,
                    (int) $listing->id,
                    $listing->hostname_id ? (int) $listing->hostname_id : null,
                    \request()->session()->getId(),
                    \request()->headers->get('referer'),
                )->afterResponse();
            }
        }

        // Variantes (solo si el listing las tiene). Orden: la marcada como
        // is_primary primero (define qué imagen y combo aparece al cargar),
        // después por precio asc. Si nadie está marcado, fallback al precio.
        $variants    = collect();
        $options     = collect();
        $variantMap  = []; // [option_value_id, option_value_id] join → variant_id
        $valueImages = []; // option_value_id → foto de una variante que lo lleva (botones de color)
        $primaryValueIds = []; // option_value_ids de la variante is_primary
        if ($listing->has_variants) {
            $variants = $listing->variants()
                ->where('is_active', true)
                ->orderByDesc('is_primary')
                ->orderBy('price')
                ->get();

            // Al entrar NO se preselecciona ninguna variante (decisión del
            // dueño, 2026-11-17): antes se marcaban los valores de la variante
            // is_primary. $primaryValueIds queda vacío a propósito. La única
            // preselección es el enlace ?variant=<marketplace_listing_variants.id>,
            // que resuelve el JS de la ficha para que el HTML siga siendo el
            // mismo para todos (cacheable).

            // Opciones agrupadas (Color/Talla) con sus valores, listas para
            // renderizar como thumbs-imagen o pills según corresponda.
            $options = \App\Models\System\MarketplaceListingOption::query()
                ->where('listing_id', $listing->id)
                ->with(['values' => fn($q) => $q->orderBy('position')])
                ->orderBy('position')
                ->get();

            // Mapa "combo de valores → variant data" para que el JS resuelva
            // qué variante se elige al combinar Color + Talla. La key es el
            // array de option_value_ids ordenado ASC (formato: "12-34").
            if ($options->isNotEmpty()) {
                $pivots = \DB::connection('system')->table('marketplace_listing_variant_values')
                    ->join('marketplace_listing_variants', 'marketplace_listing_variants.id', '=', 'marketplace_listing_variant_values.listing_variant_id')
                    ->where('marketplace_listing_variants.listing_id', $listing->id)
                    ->select(
                        'marketplace_listing_variant_values.listing_variant_id',
                        'marketplace_listing_variant_values.option_value_id',
                    )
                    ->get()
                    ->groupBy('listing_variant_id');

                $variantsById = $variants->keyBy('id');
                foreach ($pivots as $variantId => $rows) {
                    $v = $variantsById->get($variantId);
                    if (!$v) continue;
                    $valueIds = $rows->pluck('option_value_id')->map(fn($i) => (int) $i)->sort()->values()->all();
                    $key = implode('-', $valueIds);
                    $variantMap[$key] = [
                        'id'             => (int) $v->id,
                        'tenant_variant_id' => (int) $v->tenant_variant_id,
                        'price'          => (float) $v->price,
                        'original_price' => $v->original_price ? (float) $v->original_price : null,
                        'is_on_offer'    => (bool) $v->is_on_offer,
                        'discount_pct'   => $v->discount_pct ? (int) $v->discount_pct : null,
                        'stock'          => (int) $v->stock,
                        // Sin foto propia → la del padre (la de la ficha).
                        'image_url'      => $v->image_url ?: ($listing->image_full_url ?: null),
                        // Foto propia (sin el respaldo del padre): la galería de
                        // la ficha la usa cuando la variante no tiene galería.
                        'own_image_url'  => $v->image_url ?: null,
                        // Galería propia de la variante (principal + adicionales);
                        // null = la ficha muestra la del producto.
                        'gallery'        => $this->variantGalleryForShow($v),
                        'display_name'   => $v->display_name,
                    ];
                }

                // Foto para el botón de cada valor de color que no trae imagen
                // propia (los vendedores externos nunca la mandan; los tenants
                // casi nunca la pintan): la de la primera variante CON STOCK que
                // lleve ese valor, y si ninguna tiene stock, la de cualquiera.
                // Sin esto el comprador veía «VINO», «NEGRO» en texto y tenía
                // que tocar cada uno para ver el bolso (malle, 2026-12-05).
                $ordenadas = $variants->sortByDesc(fn ($v) => (int) $v->stock > 0 ? 1 : 0);
                foreach ($ordenadas as $v) {
                    if (empty($v->image_url) || !$pivots->has($v->id)) continue;
                    $thumb = \App\Services\Marketplace\ImageVariantUrl::sibling($v->image_url, ['_small', '_medium']) ?: $v->image_url;
                    foreach ($pivots->get($v->id) as $row) {
                        $valueImages[(int) $row->option_value_id] ??= $thumb;
                    }
                }
            }
        }

        // Relacionados: scoring ponderado para mostrar productos realmente
        // parecidos en lugar de items random de la misma categoría.
        //
        // Scoring:
        //   +10  same brand_name
        //   +6   same marketplace_category_id (FK oficial)
        //   +3   same category_name (legacy fallback)
        //   +4   same hostname_id (misma tienda — cross-sell directo)
        //   +3   misma franja de precio (50%-150% del precio actual)
        //   +2   is_on_offer (capta atención)
        //   +stock>0 obligatorio
        //
        // El SUM se evalúa en SQL para que MySQL ordene server-side.
        $basePrice = (float) $listing->display_price;
        $minPriceRange = $basePrice > 0 ? round($basePrice * 0.5, 2) : null;
        $maxPriceRange = $basePrice > 0 ? round($basePrice * 1.5, 2) : null;

        $relatedQ = MarketplaceListing::published()
            ->where('id', '!=', $listing->id)
            ->where('stock', '>', 0); // Sin out-of-stock en relacionados

        $scoringParts = [];
        $bindings = [];

        if ($listing->brand_name) {
            $scoringParts[] = '(CASE WHEN brand_name = ? THEN 10 ELSE 0 END)';
            $bindings[]     = $listing->brand_name;
        }
        if ($listing->marketplace_category_id) {
            $scoringParts[] = '(CASE WHEN marketplace_category_id = ? THEN 6 ELSE 0 END)';
            $bindings[]     = $listing->marketplace_category_id;
        }
        if ($listing->category_name) {
            $scoringParts[] = '(CASE WHEN category_name = ? THEN 3 ELSE 0 END)';
            $bindings[]     = $listing->category_name;
        }
        if ($listing->hostname_id) {
            $scoringParts[] = '(CASE WHEN hostname_id = ? THEN 4 ELSE 0 END)';
            $bindings[]     = $listing->hostname_id;
        }
        if ($minPriceRange !== null) {
            $scoringParts[] = '(CASE WHEN COALESCE(mp_price, price) BETWEEN ? AND ? THEN 3 ELSE 0 END)';
            $bindings[]     = $minPriceRange;
            $bindings[]     = $maxPriceRange;
        }
        $scoringParts[] = '(CASE WHEN is_on_offer = 1 THEN 2 ELSE 0 END)';

        // Score mínimo 1 — descarta items con score 0 (sin nada en común).
        // Si no se pudo armar scoring, fallback al algoritmo viejo.
        if (count($scoringParts) > 0) {
            $scoreExpr = implode(' + ', $scoringParts);
            $relatedQ->selectRaw("marketplace_listings.*, ($scoreExpr) as related_score", $bindings)
                     ->havingRaw('related_score > 0')
                     ->orderByDesc('related_score')
                     ->orderByDesc('view_count');
        } else {
            $relatedQ->orderByDesc('view_count');
        }

        $related = $relatedQ->limit(8)->get();

        $reviews = MarketplaceReview::where('listing_id', $listing->id)
            ->approved()
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();

        // Verificar compras: marcar cada review con is_verified_buyer si el
        // email del autor aparece en una orden marketplace de este listing.
        // Optimización: una sola query con los emails únicos del batch.
        if ($reviews->isNotEmpty()) {
            $emails = $reviews->pluck('customer_email')->filter()->unique()->values()->all();
            $verifiedEmails = collect();
            if (!empty($emails)) {
                $verifiedEmails = \DB::connection('system')
                    ->table('marketplace_order_items as moi')
                    ->join('marketplace_orders as mo', 'mo.id', '=', 'moi.marketplace_order_id')
                    ->where('moi.listing_id', $listing->id)
                    ->whereIn('mo.customer_email', $emails)
                    ->whereIn('mo.payment_status', ['paid', 'unpaid']) // unpaid permite pre-MP / legacy
                    ->pluck('mo.customer_email')
                    ->map(fn($e) => mb_strtolower(trim((string) $e)))
                    ->unique();
            }
            foreach ($reviews as $r) {
                $emailLower = $r->customer_email ? mb_strtolower(trim($r->customer_email)) : null;
                $r->is_verified_buyer = $emailLower && $verifiedEmails->contains($emailLower);
            }
        }

        // Breadcrumb oficial si el listing tiene FK
        $officialBreadcrumb = null;
        $officialCategoryUrl = null;
        if ($listing->marketplace_category_id) {
            $cat = MarketplaceCategory::query()->find($listing->marketplace_category_id);
            if ($cat) {
                $officialBreadcrumb  = $cat->ancestorsAndSelf();
                $officialCategoryUrl = url('/marketplace/c/' . $cat->full_slug);
            }
        }

        // "Vistos recientemente" ya NO se calcula aqui: lo trae el navegador
        // desde /marketplace/personalizacion (que excluye el producto actual),
        // para que el HTML de la ficha sea igual para todos y se pueda cachear.
        $recentlyViewed = collect();

        // Ofertas contextuales: 2 colecciones separadas para mejor UX cuando
        // hay variedad multi-tenant.
        //
        //   sameStoreOffers: del MISMO tenant (cross-sell intra-tienda,
        //                    beneficio de un solo envio).
        //   otherStoreOffers: de OTROS tenants (descubrimiento del marketplace,
        //                     variedad de la oferta global).
        //
        // El blade renderiza las dos secciones cuando ambas tienen contenido.
        // Si solo una existe, muestra esa unica.

        $sameStoreOffers = MarketplaceListing::published()
            ->onOffer()
            ->where('hostname_id', $listing->hostname_id)
            ->where('id', '!=', $listing->id)
            ->orderByDesc('discount_pct')
            ->orderByDesc('view_count')
            ->limit(8)
            ->get();

        // Para "otras tiendas" excluimos: producto actual + related + lo del
        // mismo tenant que ya mostramos arriba, para no duplicar visualmente.
        $excludeIds = array_merge(
            [$listing->id],
            $related->pluck('id')->all(),
            $sameStoreOffers->pluck('id')->all()
        );

        $otherStoreOffers = MarketplaceListing::published()
            ->onOffer()
            ->where('hostname_id', '!=', $listing->hostname_id)
            ->whereNotIn('id', $excludeIds)
            ->orderByDesc('discount_pct')
            ->orderByDesc('view_count')
            ->limit(8)
            ->get();

        if ($sameStoreOffers->isNotEmpty()) {
            $this->decorateListingsWithVariantData($sameStoreOffers);
        }
        if ($otherStoreOffers->isNotEmpty()) {
            $this->decorateListingsWithVariantData($otherStoreOffers);
        }

        $sameStoreLabel  = '🔥 Más ofertas en ' . ($listing->tenant_name ?: 'esta tienda');
        $otherStoreLabel = '🔥 Ofertas en otras tiendas';

        // "Comprados juntos" — market-basket por co-ocurrencia en pedidos reales
        // (marketplace_order_items). Cache 6h porque el patrón cambia lento y la
        // query con self-join es costosa. Es la palanca de cross-sell tipo
        // "quienes compraron esto también llevaron…".
        $boughtTogether = collect();
        $boughtTogetherIds = Cache::remember('mp_bought_together_' . $listing->id, 21600, function () use ($listing) {
            return \DB::connection('system')->table('marketplace_order_items as a')
                ->join('marketplace_order_items as b', 'a.marketplace_order_id', '=', 'b.marketplace_order_id')
                ->where('a.listing_id', $listing->id)
                ->where('b.listing_id', '!=', $listing->id)
                ->whereNotNull('b.listing_id')
                ->groupBy('b.listing_id')
                ->orderByRaw('COUNT(*) DESC')
                ->limit(8)
                ->pluck('b.listing_id')
                ->all();
        });
        if (!empty($boughtTogetherIds)) {
            $boughtTogether = MarketplaceListing::published()
                ->whereIn('id', $boughtTogetherIds)
                ->get()
                ->sortBy(fn($l) => array_search($l->id, $boughtTogetherIds))
                ->values();
            if ($boughtTogether->isNotEmpty()) {
                $this->decorateListingsWithVariantData($boughtTogether);
            }
        }

        // Cupones del comprador disponibles para esta tienda (item 6
        // roadmap visibilidad). Se muestran en una seccin debajo del
        // precio para que el comprador sepa que tiene descuento antes
        // de llegar al checkout.
        $availableCoupons = collect();
        $mktUser = auth('marketplace')->user();
        if ($mktUser && $listing->hostname_id) {
            try {
                $availableCoupons = app(\App\Services\Marketplace\MarketplaceCouponService::class)
                    ->availableForUser($mktUser, (int) $listing->hostname_id, (float) $listing->display_price);
            } catch (\Throwable $e) {
                // Falla silenciosa  no romper la pgina por un fail de cupones
            }
        }

        return view('marketplace.show', compact(
            'listing', 'related', 'reviews', 'officialBreadcrumb', 'officialCategoryUrl',
            'variants', 'options', 'variantMap', 'valueImages', 'primaryValueIds',
            'recentlyViewed',
            'sameStoreOffers', 'sameStoreLabel',
            'otherStoreOffers', 'otherStoreLabel',
            'availableCoupons', 'boughtTogether'
        ));
    }

    /**
     * Enlaces cortos para anuncios y redes: /m, /m/t/{tienda}, /m/c/{categoría}.
     * 301 a la URL canónica CONSERVANDO la query: los utm_* y el fbclid del
     * anuncio tienen que llegar a la página de destino, que es donde
     * mp.attribution los registra.
     */
    public function shortLink(Request $request)
    {
        // Por nombre: Laravel pasa los parámetros por posición y los defaults
        // de la ruta van al final, así que una firma ($kind, $path) se cruza.
        $path = (string) $request->route('path');
        $url = match ($request->route('kind')) {
            't'     => route('marketplace.tenant', strtolower($path)),
            'c'     => route('marketplace.category_official', strtolower($path)),
            default => route('marketplace.index'),
        };
        $qs = $request->getQueryString();

        return redirect()->to($qs ? $url . '?' . $qs : $url, 301);
    }

    /**
     * Directorio de tiendas: ebaemy.com/marketplace/tiendas.
     *
     * Es la pagina que responde a «ebaemy tiendas»: antes no existia y Google
     * solo encontraba las paginas sueltas de cada tienda. Cada tarjeta enlaza a
     * la pagina de la tienda DENTRO del marketplace (enlace interno).
     */
    public function stores()
    {
        $stores = Cache::remember('mp_stores_dir_v1', 1800, function () {
            $rows = MarketplaceListing::published()
                ->whereNotNull('tenant_fqdn')
                ->select('hostname_id', \DB::raw('COUNT(*) as products'), \DB::raw('MAX(updated_at) as last_update'))
                ->groupBy('hostname_id')
                ->get();

            // Arbol de categorias en memoria (son unos cientos) para subir
            // cada producto a su categoria raiz sin una consulta por tienda.
            $cats = MarketplaceCategory::query()->active()->visible()
                ->get(['id', 'name', 'full_slug', 'depth_path'])->keyBy('id');
            $rootOf = function ($id) use ($cats) {
                $c = $cats->get($id);
                if (!$c) return null;
                $parts = array_values(array_filter(explode('/', trim((string) $c->depth_path, '/'))));
                return $cats->get((int) ($parts[0] ?? $c->id)) ?: $c;
            };

            return $rows->map(function ($row) use ($rootOf) {
                $listings = MarketplaceListing::published()
                    ->where('hostname_id', $row->hostname_id)
                    ->orderByDesc('sort_score')->orderByDesc('view_count')
                    ->get(['id', 'slug', 'title', 'image_url', 'thumb_image_url', 'marketplace_category_id',
                           'tenant_name', 'tenant_logo_url', 'tenant_verified', 'tenant_fqdn']);
                $first = $listings->first();
                if (!$first || !$first->subdomain) {
                    return null;
                }

                $roots = [];
                foreach ($listings as $l) {
                    if ($r = $rootOf($l->marketplace_category_id)) {
                        $roots[$r->id] = ['name' => $r->name, 'slug' => $r->full_slug, 'n' => ($roots[$r->id]['n'] ?? 0) + 1];
                    }
                }
                usort($roots, fn ($a, $b) => $b['n'] <=> $a['n']);

                return (object) [
                    'subdomain'  => $first->subdomain,
                    'name'       => html_entity_decode((string) $first->seller_display, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'logo'       => $first->tenant_logo_url,
                    'verified'   => (bool) $first->tenant_verified,
                    'products'   => (int) $row->products,
                    'categories' => array_slice($roots, 0, 3),
                    'photos'     => $listings->filter(fn ($l) => $l->image_url)->take(4)
                        ->map(fn ($l) => ['src' => $l->thumb_image_url ?: $l->image_url, 'alt' => $l->title])->values()->all(),
                    'updated'    => $row->last_update,
                ];
            })->filter()->sortByDesc('products')->values();
        });

        return view('marketplace.stores', compact('stores'));
    }

    /**
     * Lectores de vista previa de enlaces. No siempre siguen un 301, asi que
     * a ellos se les sirve la ficha con las etiquetas og en vez de redirigir.
     * Google no esta: sigue viendo los 301 y el SEO no cambia.
     */
    public const PREVIEW_BOTS = '/facebookexternalhit|Facebot|WhatsApp|Twitterbot|TelegramBot|Slackbot|LinkedInBot|Discordbot|Pinterest|SkypeUriPreview|redditbot|Viber|vkShare|Embedly/i';

    public static function isPreviewBot(Request $request): bool
    {
        return (bool) preg_match(self::PREVIEW_BOTS, (string) $request->userAgent());
    }

    /**
     * Enlace corto para compartir un producto: ebaemy.com/m/p/{id}.
     * La persona va a la ficha (301); WhatsApp/Facebook reciben la ficha de
     * vista previa con la foto del producto en JPG.
     */
    public function shareProduct(Request $request, int $id)
    {
        // Igual que la ficha: un agotado conserva su enlace y su foto.
        $listing = MarketplaceListing::hasPublicPage()->find($id);
        if (!$listing) {
            abort(404);
        }
        $url = route('marketplace.item', $listing->slug);

        if (self::isPreviewBot($request)) {
            $card = [
                'type'        => 'product',
                'title'       => $listing->title,
                'description' => 'S/ ' . number_format($listing->display_price, 2) . ' · ' . $listing->seller_display . ' en ebaemy',
                'image'       => $listing->image_url ? route('marketplace.share.image', $listing->id) : null,
                'width'       => $listing->image_url ? 1080 : null,
                'height'      => $listing->image_url ? 1080 : null,
                'url'         => $url,
            ];
            return response()->view('marketplace.share-card', compact('card'))->header('Vary', 'User-Agent');
        }

        $qs = $request->getQueryString();
        return redirect()->to($qs ? $url . '?' . $qs : $url, 301)->header('Vary', 'User-Agent');
    }

    /**
     * Foto del producto en JPG 1080x1080 para las vistas previas.
     *
     * El catalogo guarda solo WebP y WhatsApp a menudo no pinta la vista
     * previa con WebP: el enlace sale sin foto. Se genera una vez a partir de
     * la version `_mp` (cuadrada) y se guarda; si la foto del producto cambia,
     * cambia el nombre del archivo y se regenera sola.
     */
    public function shareImage(int $id)
    {
        // Igual que la ficha: un agotado conserva su enlace y su foto.
        $listing = MarketplaceListing::hasPublicPage()->find($id);
        if (!$listing || !$listing->image_url) {
            abort(404);
        }

        $dir  = storage_path('app/public/uploads/share');
        $file = $dir . '/p' . $listing->id . '-' . substr(md5($listing->image_url), 0, 10) . '.jpg';

        if (!is_file($file)) {
            $rel   = parse_url($listing->image_url, PHP_URL_PATH);
            $local = $rel && str_starts_with($rel, '/storage/')
                ? storage_path('app/public/' . substr($rel, strlen('/storage/')))
                : null;
            $bytes = ($local && is_file($local)) ? @file_get_contents($local) : @file_get_contents($listing->image_url);
            $src   = $bytes ? @imagecreatefromstring($bytes) : false;
            if (!$src) {
                return redirect()->to($listing->image_url, 302);
            }

            // Lienzo blanco 1080x1080 con la foto entera y centrada: nunca se
            // recorta el producto ni se deforma.
            $size = 1080;
            $dst  = imagecreatetruecolor($size, $size);
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
            $w = imagesx($src);
            $h = imagesy($src);
            $scale = min($size / $w, $size / $h);
            $nw = (int) round($w * $scale);
            $nh = (int) round($h * $scale);
            imagecopyresampled($dst, $src, (int) (($size - $nw) / 2), (int) (($size - $nh) / 2), 0, 0, $nw, $nh, $w, $h);

            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            imagejpeg($dst, $file, 85);
            imagedestroy($src);
            imagedestroy($dst);
        }

        return response()->file($file, [
            'Content-Type'  => 'image/jpeg',
            'Cache-Control' => 'public, max-age=604800',
        ]);
    }

    /**
     * Página pública de una tienda dentro del marketplace central.
     * URL: /marketplace/tienda/{subdomain}
     *
     * Resuelve el tenant por la primera parte del FQDN (subdominio). Solo
     * muestra tiendas con marketplace_enabled=true. Los productos provienen
     * del índice central — no se conecta a la BD del tenant.
     */
    public function tenantPage(Request $request, string $subdomain)
    {
        $subdomain = strtolower(trim($subdomain));
        if (!preg_match('/^[a-z0-9][a-z0-9\-]{1,62}$/', $subdomain)) {
            abort(404);
        }

        // Resolver el hostname por subdominio. El FQDN del tenant siempre
        // empieza con "{subdomain}." — usamos LIKE para no acoplarnos al
        // dominio raíz (ebaemy.com vs cualquier otro).
        // Si el subdominio coincide con un tenant de ebaemy y con un vendedor
        // externo (PRO 9, hostname sin website), gana el tenant.
        $hostname = \Hyn\Tenancy\Models\Hostname::query()
            ->where('fqdn', 'like', $subdomain . '.%')
            ->orderByRaw('website_id IS NULL')
            ->first();

        if (!$hostname) {
            abort(404);
        }

        $client = \App\Models\System\Client::query()
            ->where('hostname_id', $hostname->id)
            ->first();

        // Vendedor externo: no tiene Client; se muestra mientras esté activo y
        // tenga productos publicados (lo comprueba el criterio de abajo).
        $externalSeller = $client ? null : \App\Models\System\MarketplaceExternalSeller::forHostname($hostname->id);

        if (!$client && !($externalSeller && $externalSeller->is_active)) {
            abort(404);
        }

        // El criterio de "tienda visible" es el MISMO que usa el listing global
        // /marketplace?shop=X: existen listings publicados para este hostname.
        // Evitamos 404 cuando el seller tiene productos vivos pero su flag
        // marketplace_enabled quedó en false por data inconsistente (sellers
        // antiguos a la migración de ese flag).
        $hasPublishedListings = MarketplaceListing::published()
            ->where('hostname_id', $hostname->id)
            ->exists();

        if (!($client->marketplace_enabled ?? false) && !$hasPublishedListings) {
            abort(404);
        }

        $sort     = $request->input('sort', 'relevance');
        $priceMin = $request->filled('price_min') ? max(0, (float) $request->input('price_min')) : null;
        $priceMax = $request->filled('price_max') ? max(0, (float) $request->input('price_max')) : null;
        $q        = MarketplaceListing::cleanQuery($request->input('q')) ?: null;
        $catSlug  = $request->input('category');

        // Resolver categoría oficial seleccionada (filtro por full_slug). Acepta
        // tanto nodo padre como hoja: en padres se incluyen descendientes vía
        // el scope inOfficialCategory.
        $selectedCategory = null;
        if ($catSlug) {
            $selectedCategory = MarketplaceCategory::query()
                ->where('full_slug', trim($catSlug, '/'))
                ->active()
                ->visible()
                ->first();
        }

        $query = MarketplaceListing::published()
            ->where('hostname_id', $hostname->id)
            ->search($q);

        if ($selectedCategory) {
            $query->inOfficialCategory($selectedCategory->id);
        }

        if ($priceMin !== null) {
            $query->whereRaw('COALESCE(mp_price, price) >= ?', [$priceMin]);
        }
        if ($priceMax !== null) {
            $query->whereRaw('COALESCE(mp_price, price) <= ?', [$priceMax]);
        }

        switch ($sort) {
            case 'price_asc':  $query->orderByRaw('COALESCE(mp_price, price) ASC');  break;
            case 'price_desc': $query->orderByRaw('COALESCE(mp_price, price) DESC'); break;
            case 'newest':     $query->orderByDesc('created_at');                    break;
            default:
                // Mismo impulso de novedad que el index: nuevos (≤14 días) arriba.
                $query->orderByRaw('CASE WHEN created_at >= ? THEN 1 ELSE 0 END DESC', [now()->subDays(14)->toDateTimeString()])
                      ->orderByDesc('sort_score')->orderByDesc('view_count')->orderByDesc('created_at');
        }

        $listings = $query->paginate(24)->withQueryString();
        $this->decorateListingsWithVariantData($listings);
        $this->explodeVariantsIntoCards($listings, $q, 'always');
        $this->decorateListingsWithAlsoIn($listings);
        $this->decorateListingsWithPersonalCoupon($listings);
        $total = Cache::remember('mp_shop_total_v1_' . $hostname->id, 1800, function () use ($hostname) {
            return MarketplaceListing::published()
                ->where('hostname_id', $hostname->id)
                ->count();
        });

        // Categorías oficiales con productos en esta tienda — para el filtro
        // lateral. Solo nodos hoja distintos para no duplicar al subir el árbol.
        $tenantCategoryIds = Cache::remember('mp_shop_catids_v1_' . $hostname->id, 1800, function () use ($hostname) {
            return MarketplaceListing::published()
                ->where('hostname_id', $hostname->id)
                ->whereNotNull('marketplace_category_id')
                ->distinct()
                ->pluck('marketplace_category_id');
        });

        $tenantCategories = $tenantCategoryIds->isEmpty()
            ? collect()
            : MarketplaceCategory::query()
                ->whereIn('id', $tenantCategoryIds)
                ->active()
                ->visible()
                ->orderBy('name')
                ->get(['id', 'name', 'full_slug', 'icon']);

        $activeCategoryFullSlug = $selectedCategory ? $selectedCategory->full_slug : null;

        // Megamenú scoped a la tienda: agrupamos las categorías oficiales
        // donde esta tienda tiene productos, bajo su root (depth 1). El layout
        // detecta $navScopedToSubdomain y arma los links como
        // /marketplace/tienda/{sub}?category=... (en vez de los globales).
        $marketplaceNavCategories = collect();
        if ($tenantCategoryIds->isNotEmpty()) {
            $tenantCatsAll = MarketplaceCategory::whereIn('id', $tenantCategoryIds)
                ->active()->visible()
                ->orderBy('name')
                ->get(['id', 'parent_id', 'name', 'full_slug', 'icon', 'depth_path']);

            $byRoot = [];
            foreach ($tenantCatsAll as $cat) {
                // depth_path tiene formato "/1/4/15/" — quitamos slashes laterales
                // antes de explotar para obtener el root real (primer ID).
                $parts = array_filter(explode('/', trim((string) $cat->depth_path, '/')));
                $rootId = (int) (reset($parts) ?: 0);
                // Si la categoría YA es root (no tiene ancestros), usar su propio id.
                if ($rootId === 0) $rootId = (int) $cat->id;
                if ($rootId > 0) $byRoot[$rootId][] = $cat;
            }

            if (!empty($byRoot)) {
                $marketplaceNavCategories = MarketplaceCategory::query()
                    ->whereIn('id', array_keys($byRoot))
                    ->active()->visible()
                    ->orderBy('sort_order')
                    ->get(['id', 'name', 'slug', 'full_slug', 'icon']);
                $marketplaceNavCategories->each(function ($r) use ($byRoot) {
                    $r->setRelation('children', collect($byRoot[$r->id] ?? []));
                });
            }
        }
        $navScopedToSubdomain = $subdomain;

        // Ofertas del día de ESTA tienda — alimentan el carrusel + modal de
        // bienvenida (mismo partial que la home). Cache 30 min por tenant. El
        // Blade solo lo muestra si hay 4+ ofertas vigentes (mismo umbral).
        $dailyOffers = Cache::remember('mp_tenant_offers_v2_' . $hostname->id, 1800, function () use ($hostname) {
            return MarketplaceListing::published()
                ->where('hostname_id', $hostname->id)
                ->onOffer()
                ->orderByDesc('discount_pct')
                ->orderByDesc('view_count')
                ->limit(15)
                ->get();
        });

        // Metadata visible: priorizar la del listing más reciente que ya
        // tiene tenant_name/logo/verified denormalizados. Si no hay listings,
        // caer al Client.
        $sample = MarketplaceListing::query()
            ->where('hostname_id', $hostname->id)
            ->orderByDesc('synced_at')
            ->first(['tenant_name', 'tenant_logo_url', 'tenant_verified', 'tenant_fqdn']);

        // La direccion publica de la tienda: su dominio principal si lo tiene.
        //
        // Este es el UNICO enlace entrante que recibe cada tienda desde
        // ebaemy.com, asi que importa a donde apunta. En cuanto un tenant
        // tenga dominio propio y lo marque como principal, enlazar al
        // subdominio viejo obligaria a Google a seguir un 301 — y un enlace
        // que pasa por una redireccion vale menos que uno directo.
        //
        // Sin dominio principal marcado se queda como siempre: el `tenant_fqdn`
        // de la ficha o el hostname encontrado por subdominio.
        $principal = $hostname->website_id
            ? \Hyn\Tenancy\Models\Hostname::where('website_id', $hostname->website_id)
                ->where('is_primary', true)
                ->value('fqdn')
            : null;

        $hostPublico = $principal ?: ($sample->tenant_fqdn ?? $hostname->fqdn);

        $store = (object) [
            'subdomain'  => $subdomain,
            'name'       => $sample->tenant_name ?? $client->name ?? $hostname->fqdn,
            'logo_url'   => $sample->tenant_logo_url ?? null,
            'verified'   => (bool) ($sample->tenant_verified ?? $client->is_verified ?? false),
            'fqdn'       => $hostPublico,
            'ruc'        => $client->number ?? null,
            'site_url'   => 'https://' . $hostPublico,
        ];

        return view('marketplace.tenant', compact(
            'store', 'listings', 'total', 'sort', 'priceMin', 'priceMax', 'q',
            'tenantCategories', 'activeCategoryFullSlug',
            'marketplaceNavCategories', 'navScopedToSubdomain', 'dailyOffers'
        ));
    }

    /**
     * Recibe el formulario "Solicitar/Comprar" y crea un lead. El
     * MarketplaceOrderDispatcher lo convierte en Order dentro del tenant.
     */
    public function lead(Request $request, string $slug, MarketplaceOrderDispatcher $dispatcher)
    {
        // Solo acepta leads sobre listings publicados — evita crear órdenes
        // a partir de productos que el admin ya retiró/pausó.
        $listing = MarketplaceListing::published()
            ->where('slug', $slug)
            ->firstOrFail();

        // Honeypot anti-bot: si el campo `website` trae contenido, es un bot.
        // Respondemos 200 falso (para no dar pistas) sin crear lead.
        if (trim((string) $request->input('website')) !== '') {
            return redirect()->route('marketplace.thanks', ['slug' => $slug]);
        }

        $data = $request->validate([
            'customer_name'  => 'required|string|max:180',
            'customer_phone' => 'nullable|string|max:40',
            'customer_email' => 'nullable|email|max:180',
            'quantity'       => ['nullable', 'integer', 'min:1', 'max:' . max(1, (int) $listing->stock)],
            'message'        => 'nullable|string|max:1000',
        ]);

        // Atribucion del lead: de que campana vino. Mismas columnas que en
        // marketplace_orders, para que el informe por campana pueda sumar
        // pedidos y leads sin casos especiales.
        $leadAttribution = \App\Services\Marketplace\AdsTracking::attributionColumns()
                         + \App\Services\Marketplace\AdsTracking::consentColumn();

        $lead = MarketplaceLead::create($leadAttribution + [
            'listing_id'     => $listing->id,
            'hostname_id'    => $listing->hostname_id,
            'tenant_fqdn'    => $listing->tenant_fqdn,
            'remote_item_id' => $listing->remote_item_id,
            'customer_name'  => $data['customer_name'],
            'customer_phone' => $data['customer_phone'] ?? null,
            'customer_email' => $data['customer_email'] ?? null,
            'quantity'       => $data['quantity'] ?? 1,
            'message'        => $data['message'] ?? null,
            'snapshot_title' => $listing->title,
            'snapshot_price' => $listing->display_price,
            'status'         => 'new',
            'source_ip'      => $request->ip(),
            'source_ua'      => substr((string) $request->header('User-Agent'), 0, 250),
        ]);

        // Intento sincrónico de despacho al tenant (si falla, queda en estado failed
        // para que un job o admin lo reintente más tarde).
        $dispatcher->dispatchLead($lead);

        // Notificar al SuperAdmin (campanita). Best-effort: si falla no
        // bloquea el lead, solo se loguea.
        try {
            \App\Models\System\SystemAdminNotification::notify(
                'marketplace_lead',
                'Nuevo pedido: ' . $listing->title,
                $data['customer_name'] . ' solicitó información'
                    . ($data['customer_phone'] ?? '' ? ' (' . $data['customer_phone'] . ')' : '')
                    . ' — vendedor: ' . ($listing->seller_display ?: $listing->tenant_fqdn),
                '/admin/marketplace/leads',
                '🛒',
                'marketplace_lead',
                $lead->id
            );
        } catch (\Throwable $e) {
            \Log::warning('[MarketplaceController::lead] notify admin failed: ' . $e->getMessage());
        }

        // Conversion Lead. El event_id se siembra con el id del lead para que
        // el evento del navegador (en la pantalla de gracias) y el del
        // servidor sean el MISMO y la plataforma deduplique.
        $adsLeadPayload = \App\Services\Marketplace\AdsTracking::payload(
            'lead',
            [[
                'content_id'   => \App\Services\Marketplace\AdsTracking::catalogId($listing->id),
                'content_name' => (string) $listing->title,
                'quantity'     => (int) ($data['quantity'] ?? 1),
                'price'        => round((float) $listing->display_price, 2),
            ]],
            (float) $listing->display_price * (int) ($data['quantity'] ?? 1),
            'lead-' . $lead->id
        );

        // Mismo criterio que en la venta: sin un «acepto» expreso no salen de
        // aqui el correo ni el telefono de nadie.
        if (\App\Services\Marketplace\AdsTracking::serverEnabled()
            && \App\Services\Marketplace\AdsTracking::consentState() === 'granted'
        ) {
            \App\Jobs\Marketplace\SendAdsConversion::dispatch(
                'lead',
                $adsLeadPayload + ['url' => $request->fullUrl()],
                \App\Services\Marketplace\AdsTracking::userDataFromRequest($request),
                [
                    'email' => $data['customer_email'] ?? null,
                    'phone' => $data['customer_phone'] ?? null,
                ]
            );
        }

        return redirect()
            ->route('marketplace.thanks', ['slug' => $slug])
            ->with('lead_id', $lead->id)
            // dispatchLead() ya persistió el status en $lead, no recargamos de BD
            ->with('lead_status', $lead->status)
            ->with('ads_lead_payload', $adsLeadPayload);
    }

    public function thanks(string $slug)
    {
        // En thanks se muestra incluso el listing pausado — el visitante llegó
        // acá desde su propio POST, no vale la pena ocultar la ficha de su compra.
        $listing = MarketplaceListing::where('slug', $slug)->firstOrFail();
        $leadStatus = session('lead_status');
        // Solo existe cuando se llega aqui desde el POST del formulario: una
        // visita directa a /gracias no debe emitir una conversion.
        $adsLeadPayload = session('ads_lead_payload');
        return view('marketplace.thanks', compact('listing', 'leadStatus', 'adsLeadPayload'));
    }

    /**
     * Recibe un review del público sobre un listing. Queda 'pending' hasta
     * que un admin lo aprueba. Anti-spam: honeypot + throttle ruta +
     * chequeo de duplicado por email/ip dentro de 24h.
     */
    public function review(Request $request, string $slug)
    {
        $listing = MarketplaceListing::where('slug', $slug)->firstOrFail();

        // Honeypot
        if (trim((string) $request->input('website')) !== '') {
            return redirect()->route('marketplace.item', $slug)
                ->with('review_msg', '¡Gracias por tu opinión!');
        }

        $data = $request->validate([
            'customer_name'  => 'required|string|max:120',
            'customer_email' => 'nullable|email|max:180',
            'rating'         => 'required|integer|min:1|max:5',
            'comment'        => 'nullable|string|max:1000',
        ]);

        // Evita duplicados: mismo email/IP en las últimas 24h sobre este listing
        $duplicate = MarketplaceReview::where('listing_id', $listing->id)
            ->where('created_at', '>=', now()->subDay())
            ->where(function ($q) use ($request, $data) {
                $q->where('source_ip', $request->ip());
                if (!empty($data['customer_email'])) {
                    $q->orWhere('customer_email', $data['customer_email']);
                }
            })
            ->exists();

        if ($duplicate) {
            return redirect()->route('marketplace.item', $slug)
                ->with('review_msg', 'Ya enviaste una reseña recientemente. ¡Gracias!');
        }

        MarketplaceReview::create([
            'listing_id'     => $listing->id,
            'hostname_id'    => $listing->hostname_id,
            'customer_name'  => $data['customer_name'],
            'customer_email' => $data['customer_email'] ?? null,
            'rating'         => $data['rating'],
            'comment'        => $data['comment'] ?? null,
            'status'         => 'pending',
            'source_ip'      => $request->ip(),
            'source_ua'      => substr((string) $request->header('User-Agent'), 0, 250),
        ]);

        return redirect()->route('marketplace.item', $slug)
            ->with('review_msg', '¡Gracias por tu opinión! Será publicada tras revisión.');
    }

    /**
     * Click-through al storefront del tenant. Incrementa click_count y
     * redirige con UTM tags para que el tenant sepa que el visitante vino
     * de ebaemy.com. El tenant factura la venta con su RUC por su cuenta.
     */
    public function go(string $slug)
    {
        // Solo redirige si el listing sigue publicado. Evita deep-links viejos
        // llevando a tenants que ya pausaron la venta en el marketplace.
        $listing = MarketplaceListing::published()
            ->where('slug', $slug)
            ->firstOrFail();

        // Igual que la vista de la ficha: se apunta y lo suma el cron. Aqui
        // ademas el visitante esta esperando una redireccion, asi que cuanto
        // menos haga esta accion, antes llega a la tienda.
        app(\App\Services\Marketplace\ViewEventBuffer::class)
            ->record($listing->id, $listing->hostname_id, 'clicks');

        return redirect()->away($listing->tenant_item_url_with_utm, 302);
    }

    /**
     * sitemap-marketplace.xml — expone todas las fichas públicas del marketplace
     * para que Google / Bing indexen los productos. Incluye la home y el detalle
     * de cada listing activo. Respuesta cacheada por 1 hora para reducir carga.
     */
    public function sitemap()
    {
        // Mismo criterio que la ficha: un agotado conserva su URL en el indice.
        $listings = MarketplaceListing::hasPublicPage()
            ->orderByDesc('updated_at')
            ->limit(40000) // límite seguro, sitemap máx 50k
            ->get(['slug', 'updated_at', 'image_url', 'title', 'client_id', 'remote_item_id']);

        // Videos promocionales publicados, por (tienda, producto): una sola
        // consulta para todo el sitemap. Google pide miniatura, titulo,
        // descripcion y el archivo o el reproductor.
        // Sin miniatura propia (un Reel sin oEmbed) vale la foto del
        // producto: Google exige thumbnail_loc.
        $videos = \App\Models\System\PromoVideo::publico()
            ->get()
            ->keyBy(fn ($v) => \App\Models\System\PromoVideo::clave($v->hostname_id, $v->remote_item_id));

        $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" '
              . 'xmlns:image="http://www.google.com/schemas/sitemap-image/1.1" '
              . 'xmlns:video="http://www.google.com/schemas/sitemap-video/1.1">' . "\n";

        // La portada y el directorio cambian cuando cambia el catalogo: su
        // lastmod es el del ultimo producto modificado, no la hora de la
        // peticion (un lastmod que siempre es «ahora» Google lo ignora).
        $catalogoCambio = $listings->max('updated_at') ?: now();

        $xml .= $this->sitemapUrl(url('/marketplace'), $catalogoCambio, '1.0', 'daily');

        // Categorías oficiales (URL canónica nueva) — prioridad alta.
        $officialCategories = MarketplaceCategory::query()
            ->active()
            ->visible()
            ->orderBy('full_slug')
            ->get(['full_slug', 'updated_at']);
        // Solo las que tienen productos (propios o de alguna subcategoria):
        // 148 de 226 estaban vacias y le pedian a Google indexar paginas sin
        // contenido. Esas paginas llevan ademas `noindex`.
        $conProductos = [];
        $slugsConListings = MarketplaceCategory::query()
            ->whereIn('id', MarketplaceListing::hasPublicPage()->whereNotNull('marketplace_category_id')
                ->distinct()->pluck('marketplace_category_id'))
            ->pluck('full_slug');
        foreach ($slugsConListings as $slug) {
            $partes = explode('/', (string) $slug);
            while ($partes) {
                $conProductos[implode('/', $partes)] = true;
                array_pop($partes);
            }
        }
        foreach ($officialCategories as $oc) {
            if (!isset($conProductos[$oc->full_slug])) {
                continue;
            }
            $xml .= $this->sitemapUrl(
                url('/marketplace/c/' . $oc->full_slug),
                $oc->updated_at ?: now(),
                '0.8',
                'daily'
            );
        }

        // Las categorias legacy (/marketplace/categoria/...) ya no se anuncian:
        // repetian el contenido de las oficiales y algunas eran 301. Las
        // paginas siguen respondiendo para los enlaces que ya existen.

        // Directorio de tiendas (la pagina que responde a «ebaemy tiendas»).
        $xml .= $this->sitemapUrl(route('marketplace.stores'), $catalogoCambio, '0.9', 'daily');

        // Paginas informativas: responden a busquedas de confianza («ebaemy
        // devoluciones», «es seguro comprar en ebaemy») y no estaban en el
        // sitemap. Su lastmod es la fecha de la vista, que solo cambia cuando
        // se edita el texto.
        foreach ([
            'marketplace.faq'              => 'faq',
            'marketplace.shipping_returns' => 'shipping_returns',
            'marketplace.terms'            => 'terms',
            'marketplace.privacy'          => 'privacy',
        ] as $ruta => $vista) {
            $archivo = resource_path("views/marketplace/legal/{$vista}.blade.php");
            $xml .= $this->sitemapUrl(
                route($ruta),
                is_file($archivo) ? \Carbon\Carbon::createFromTimestamp(filemtime($archivo)) : $catalogoCambio,
                '0.4',
                'monthly'
            );
        }

        // Páginas públicas por tienda — una entrada por seller activo.
        // Tomamos el subdominio del FQDN denormalizado en marketplace_listings
        // para no consultar BDs de tenants.
        $stores = MarketplaceListing::query()
            ->where('is_active', true)
            ->where('status', 'active')
            ->whereNotNull('tenant_fqdn')
            ->select('tenant_fqdn', \DB::raw('MAX(updated_at) as updated_at'))
            ->groupBy('tenant_fqdn')
            ->get();
        foreach ($stores as $store) {
            $sub = strtolower(strtok((string) $store->tenant_fqdn, '.')) ?: null;
            if (!$sub) {
                continue;
            }
            $xml .= $this->sitemapUrl(
                url('/marketplace/tienda/' . $sub),
                $store->updated_at ?: now(),
                '0.7',
                'weekly'
            );
        }

        foreach ($listings as $l) {
            $loc     = url('/marketplace/item/' . $l->slug);
            $lastmod = optional($l->updated_at)->toIso8601String() ?: now()->toIso8601String();
            $xml .= "<url>\n";
            $xml .= "  <loc>{$loc}</loc>\n";
            $xml .= "  <lastmod>{$lastmod}</lastmod>\n";
            $xml .= "  <changefreq>weekly</changefreq>\n";
            $xml .= "  <priority>0.8</priority>\n";
            if ($l->image_url) {
                $xml .= "  <image:image>\n";
                $xml .= '    <image:loc>' . htmlspecialchars($l->image_url, ENT_XML1) . "</image:loc>\n";
                $xml .= '    <image:title>' . htmlspecialchars($l->title, ENT_XML1) . "</image:title>\n";
                $xml .= "  </image:image>\n";
            }
            $video = $videos->get(\App\Models\System\PromoVideo::clave($l->hostname_id, $l->remote_item_id));
            $videoPlayer = $video ? $video->embedSrc() : null;
            $videoThumb  = $video ? $video->posterUrl($l->image_url) : null;
            if ($video && ($video->mp4_url || $videoPlayer) && $videoThumb) {
                $e = fn ($t) => htmlspecialchars((string) $t, ENT_XML1);
                $xml .= "  <video:video>\n";
                $xml .= '    <video:thumbnail_loc>' . $e($videoThumb) . "</video:thumbnail_loc>\n";
                $xml .= '    <video:title>' . $e($video->title ?: $l->title) . "</video:title>\n";
                $xml .= '    <video:description>' . $e($video->description ?: 'Video de ' . $l->title) . "</video:description>\n";
                if ($video->mp4_url) {
                    $xml .= '    <video:content_loc>' . $e($video->mp4_url) . "</video:content_loc>\n";
                }
                if ($videoPlayer) {
                    // De un enlace (YouTube/TikTok/Instagram): su reproductor
                    // embebible, armado desde el id validado.
                    $xml .= '    <video:player_loc>' . $e($videoPlayer) . "</video:player_loc>\n";
                }
                if ($video->duration_seconds) {
                    $xml .= '    <video:duration>' . (int) $video->duration_seconds . "</video:duration>\n";
                }
                if ($video->published_at) {
                    $xml .= '    <video:publication_date>' . $video->published_at->toIso8601String() . "</video:publication_date>\n";
                }
                $xml .= "  </video:video>\n";
            }
            $xml .= "</url>\n";
        }

        $xml .= '</urlset>';

        return response($xml, 200, [
            'Content-Type'  => 'application/xml; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    /**
     * /robots.txt del dominio central.
     *
     * Delega en RobotsController, que es el dueno unico para todos los hosts y
     * ramifica por tenant. Esta accion ya no construye su propio texto: era un
     * stub de 4 reglas, mucho mas pobre que el `public/robots.txt` que servia
     * nginx, y si el orden de registro de rutas cambiara y esta ganara,
     * ebaemy.com perderia en silencio todas las reglas de /marketplace/*.
     */
    public function robots()
    {
        return app(\Modules\Ecommerce\Http\Controllers\RobotsController::class)->index();
    }

    /**
     * /ads.txt: AdSense exige esta línea en la raíz del dominio para pagar
     * los anuncios. Sale del ID guardado en /admin/marketplace/seo.
     */
    public function adsTxt()
    {
        $client = optional(\App\Models\System\Configuration::firstCached())->marketplace_adsense_client;
        if (!$client) {
            abort(404);
        }

        return response('google.com, ' . substr($client, 3) . ", DIRECT, f08c47fec0942fa0\n", 200)
            ->header('Content-Type', 'text/plain; charset=UTF-8');
    }

    /**
     * Feed RSS-XML compatible con Meta Catalog y Google Merchant Center.
     * Lista todos los marketplace_listings publicados con stock > 0.
     *
     * URL: /feeds/meta-catalog.xml
     *
     * Compatible con:
     *   - Meta Commerce Manager → Catálogos → Subir producto via URL feed
     *   - Google Merchant Center → fuente de datos → URL programada
     *
     * Cada item incluye <g:id> = mp_{listing_id} para evitar colisiones con
     * IDs internos de tenants. <g:link> apunta a la ficha pública del marketplace.
     */
    public function metaCatalog(Request $request)
    {
        // hasPublicPage y no published(): un agotado sigue en el feed como
        // «out of stock». Si desaparece, Merchant Center lo da de baja y al
        // reponerlo vuelve a pasar la revisión desde cero (2026-11-26).
        $feedCacheKey = 'mp_feed_xml_v1_' . md5(strtolower((string) $request->query('tienda', '')) . '|' . (int) $request->query('categoria', 0));
        if (($cached = Cache::get($feedCacheKey)) !== null) {
            return response($cached, 200, [
                'Content-Type'  => 'application/xml; charset=utf-8',
                'Cache-Control' => 'public, max-age=3600',
                'X-Robots-Tag'  => 'noindex',
                'X-Cache'       => 'HIT',
            ]);
        }

        $query = MarketplaceListing::hasPublicPage();
        $title = 'ebaemy Marketplace';

        // Feed POR TIENDA: ?tienda={subdomain}. Resuelve el hostname por el
        // subdominio (igual criterio que tenantPage) y acota a sus listings.
        if ($sub = trim((string) $request->query('tienda', ''))) {
            $sub = strtolower($sub);
            $hostname = \Hyn\Tenancy\Models\Hostname::query()
                ->where('fqdn', 'like', $sub . '.%')
                ->orderByRaw('website_id IS NULL') // mismo desempate que tenantPage
                ->first();
            $query->where('hostname_id', $hostname?->id ?? 0);
            $title = 'ebaemy · ' . $sub;
        }

        // Feed POR CATEGORÍA: ?categoria={id}. Incluye descendencia (scope).
        if ($cat = (int) $request->query('categoria', 0)) {
            $query->inOfficialCategory($cat);
            $catName = optional(\App\Models\System\MarketplaceCategory::find($cat))->name;
            $title  .= $catName ? ' · ' . $catName : ' · categoría';
        }

        $listings = $query->orderByDesc('updated_at')
            ->limit(20000) // Meta Commerce permite hasta 20k items por feed
            ->get();

        // Variantes: para los productos con variantes emitimos UN <item> por
        // variante (mismo item_group_id) en vez del padre, para que Meta/Google
        // muestren cada color/talla. Batch-load para evitar N+1.
        $variantsByListing = collect();
        $attrsByVariant    = collect();
        $variantListingIds = $listings->where('has_variants', true)->pluck('id');
        if ($variantListingIds->isNotEmpty()) {
            // Solo variantes con foto PROPIA: con la del padre el anuncio enseña
            // otro color/modelo del que se vende (19 de 31 el 2026-10-26). Misma
            // regla en AdsTracking::catalogId() para que los eventos casen.
            $variantsByListing = \App\Models\System\MarketplaceListingVariant::whereIn('listing_id', $variantListingIds)
                ->where('is_active', true)
                ->whereNotNull('image_url')->where('image_url', '<>', '')
                ->orderBy('listing_id')
                ->orderByDesc('is_primary')
                ->orderBy('id')
                ->get()
                ->groupBy('listing_id');

            $variantIds = $variantsByListing->flatten(1)->pluck('id');
            if ($variantIds->isNotEmpty()) {
                $attrsByVariant = \DB::connection('system')->table('marketplace_listing_variant_values as vv')
                    ->join('marketplace_listing_option_values as ov', 'ov.id', '=', 'vv.option_value_id')
                    ->join('marketplace_listing_options as o', 'o.id', '=', 'ov.option_id')
                    ->whereIn('vv.listing_variant_id', $variantIds)
                    ->select('vv.listing_variant_id', 'o.name as option_name', 'ov.value')
                    ->get()
                    ->groupBy('listing_variant_id');
            }
        }

        $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<rss version="2.0" xmlns:g="http://base.google.com/ns/1.0">' . "\n";
        $xml .= '<channel>' . "\n";
        $xml .= '  <title>' . htmlspecialchars($title, ENT_XML1) . '</title>' . "\n";
        $xml .= '  <link>' . url('/marketplace') . '</link>' . "\n";
        $xml .= '  <description>Productos de tiendas verificadas en ebaemy.com</description>' . "\n";

        foreach ($listings as $l) {
            $variants = $variantsByListing->get($l->id);
            if (!empty($l->has_variants) && $variants && $variants->count() > 0) {
                // Un item por variante (agrupadas por item_group_id).
                foreach ($variants as $v) {
                    $xml .= $this->variantFeedItemXml($l, $v, $attrsByVariant->get($v->id, collect()));
                }
            } elseif ($l->image_url) {
                // Producto simple, variantes no sincronizadas o ninguna variante
                // con foto propia → un solo item del padre. Sin foto, fuera.
                $xml .= $this->productFeedItemXml($l);
            }
        }

        $xml .= '</channel>' . "\n";
        $xml .= '</rss>';

        // 30 min de caché de servidor (el sync del catálogo corre cada 30 min):
        // Meta y Google descargan el feed a la vez y antes cada descarga
        // regeneraba 289 items en PHP. `X-Robots-Tag: noindex` como ya hacen
        // los feeds de tienda: el rastreador lo lee pero no lo indexa.
        Cache::put($feedCacheKey, $xml, 1800);

        return response($xml, 200, [
            'Content-Type'  => 'application/xml; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
            'X-Robots-Tag'  => 'noindex',
        ]);
    }

    /**
     * Emite un <item> XML compatible con Google Shopping y Meta Commerce.
     * Usa el namespace g: (Google Merchant) que ambas plataformas aceptan.
     *
     * Campos enriquecidos vs versión legacy:
     *   - g:sale_price cuando hay oferta (original_price > display_price)
     *   - g:additional_image_link de la galería (hasta 10)
     *   - g:item_group_id para variantes (mismo group_id = variantes del mismo
     *     padre, Google las agrupa en el listing del shopping)
     *   - g:product_highlight si es pack (lista de componentes)
     *   - g:custom_label_1 con el discount_source para segmentar campañas
     */
    private ?\App\Services\Marketplace\ProductFeedFormatter $feedFormatter = null;

    /** Una instancia por petición: carga el árbol de categorías una sola vez. */
    private function feedFormatter(): \App\Services\Marketplace\ProductFeedFormatter
    {
        return $this->feedFormatter ??= new \App\Services\Marketplace\ProductFeedFormatter();
    }

    private function productFeedItemXml(MarketplaceListing $l): string
    {
        $esc = fn($s) => htmlspecialchars((string) $s, ENT_XML1);

        $availability = $l->stock > 0 ? 'in stock' : 'out of stock';
        // Texto limpio (sin «&nbsp;» ni etiquetas), marca real o la de la tienda y
        // categoría de Google: ver ProductFeedFormatter.
        $description  = \App\Services\Marketplace\ProductFeedFormatter::text($l->description ?? $l->title);
        $title        = \App\Services\Marketplace\ProductFeedFormatter::text($l->title, 150);
        $brand        = \App\Services\Marketplace\ProductFeedFormatter::brand($l->brand_name, $l->seller_display);
        $gpc          = $this->feedFormatter()->googleCategory($l->marketplace_category_id);

        // Precio principal: el del listing (display_price ya respeta mp_price si lo hay).
        // sale_price aparece SOLO si hay oferta vigente — Google muestra precio
        // tachado + nuevo, mejora CTR del anuncio.
        $price = number_format((float) $l->display_price, 2, '.', '') . ' PEN';
        $hasSale = !empty($l->is_on_offer)
            && !empty($l->original_price)
            && $l->original_price > $l->display_price;
        $regularPrice = $hasSale
            ? number_format((float) $l->original_price, 2, '.', '') . ' PEN'
            : null;

        $xml  = "  <item>\n";
        $xml .= '    <g:id>mp_' . $l->id . "</g:id>\n";
        $xml .= '    <g:title>' . $esc($title) . "</g:title>\n";
        $xml .= '    <g:description>' . $esc($description ?: $title) . "</g:description>\n";
        $xml .= '    <g:link>' . $esc($l->public_url) . "</g:link>\n";
        if ($l->image_url) {
            $xml .= '    <g:image_link>' . $esc($l->image_url) . "</g:image_link>\n";
        }
        // Galería: Google permite hasta 10 additional_image_link por item.
        if (is_array($l->gallery_image_urls) && count($l->gallery_image_urls)) {
            $extras = array_slice(
                array_filter($l->gallery_image_urls, fn($u) => $u && $u !== $l->image_url),
                0,
                10
            );
            foreach ($extras as $imgUrl) {
                $xml .= '    <g:additional_image_link>' . $esc($imgUrl) . "</g:additional_image_link>\n";
            }
        }
        $xml .= '    <g:availability>' . $availability . "</g:availability>\n";
        $xml .= '    <g:price>' . ($hasSale ? $regularPrice : $price) . "</g:price>\n";
        if ($hasSale) {
            $xml .= '    <g:sale_price>' . $price . "</g:sale_price>\n";
            if ($l->offer_ends_at) {
                $end = $l->offer_ends_at instanceof \DateTimeInterface
                    ? $l->offer_ends_at->format('c')
                    : (string) $l->offer_ends_at;
                $xml .= '    <g:sale_price_effective_date>' . $esc(now()->subMonth()->format('c') . '/' . $end) . "</g:sale_price_effective_date>\n";
            }
        }
        $xml .= '    <g:condition>new</g:condition>' . "\n";
        // Misma regla que las variantes: con SKU (internal_id) y marca se
        // declaran mpn+brand y se omite identifier_exists; si falta alguno,
        // «no» y sin mpn. Mandar los tres a la vez era la contradicción que
        // Merchant Center marcaba en 282 de 289 items (auditoría 2026-12-05).
        $mpn = $l->internal_id ? mb_substr(trim((string) $l->internal_id), 0, 70) : null;
        if (!($mpn && $brand)) {
            $xml .= '    <g:identifier_exists>no</g:identifier_exists>' . "\n";
            $mpn = null;
        }
        $xml .= \App\Services\Marketplace\ProductFeedFormatter::shippingXml(is_array($l->shipping ?? null) ? $l->shipping : null);
        if ($mpn) {
            $xml .= '    <g:mpn>' . $esc($mpn) . "</g:mpn>\n";
        }
        if ($brand) {
            $xml .= '    <g:brand>' . $esc($brand) . "</g:brand>\n";
        }
        if ($gpc) {
            $xml .= '    <g:google_product_category>' . $gpc . "</g:google_product_category>\n";
        }
        if ($l->category_name) {
            $xml .= '    <g:product_type>' . $esc(mb_substr($l->category_name, 0, 250)) . "</g:product_type>\n";
        }
        // Variantes: mismo item_group_id agrupa variantes del mismo padre en
        // el listing de Google Shopping (selector talla/color en el ad).
        if (!empty($l->has_variants) && !empty($l->remote_item_id) && !empty($l->hostname_id)) {
            $xml .= '    <g:item_group_id>' . $esc('t' . $l->hostname_id . '_' . $l->remote_item_id) . "</g:item_group_id>\n";
        }
        // Packs: highlights con componentes (máx 4 × 100 chars per Google spec)
        if (!empty($l->is_pack) && is_array($l->pack_contents)) {
            $highlights = array_slice($l->pack_contents, 0, 4);
            foreach ($highlights as $comp) {
                $hl = ($comp['quantity'] ?? 1) . '× ' . ($comp['name'] ?? '');
                $hl = mb_substr(trim($hl), 0, 100);
                if ($hl !== '') {
                    $xml .= '    <g:product_highlight>' . $esc($hl) . "</g:product_highlight>\n";
                }
            }
        }
        // Tienda dueña — Meta lo usa para mostrar atribución
        $xml .= '    <g:custom_label_0>' . $esc(mb_substr($l->seller_display, 0, 100)) . "</g:custom_label_0>\n";
        $xml .= $this->feedFormatter()->campaignLabelsXml($l->subdomain, $l->marketplace_category_id);
        // Tipo de descuento (cuando hay oferta) — útil para segmentar campañas
        // (ej. ads solo de flash sales con bid distinto al de descuentos regulares).
        if (!empty($l->is_on_offer) && !empty($l->discount_source)) {
            $xml .= '    <g:custom_label_1>discount_' . $esc($l->discount_source) . "</g:custom_label_1>\n";
        }
        $xml .= "  </item>\n";

        return $xml;
    }

    /**
     * Emite un <item> por VARIANTE (color/talla) de un producto con variantes.
     * Todas comparten el mismo g:item_group_id → Meta/Google las agrupan en un
     * solo producto con selector. Cada una lleva su propia imagen, precio, stock
     * y atributos g:color / g:size. Sin esto, el feed solo mostraba el padre.
     */
    private function variantFeedItemXml(MarketplaceListing $l, \App\Models\System\MarketplaceListingVariant $v, $attrs): string
    {
        $esc = fn($s) => htmlspecialchars((string) $s, ENT_XML1);

        // Color / talla desde las opciones de la variante.
        $color = null;
        $size  = null;
        $otros = [];
        foreach ($attrs as $a) {
            $name = mb_strtolower((string) $a->option_name);
            if (str_contains($name, 'color')) {
                $color = $a->value;
            } elseif (str_contains($name, 'talla') || str_contains($name, 'size') || str_contains($name, 'tama') || str_contains($name, 'medida')) {
                $size = $a->value;
            } else {
                $otros[] = $a->value;
            }
        }

        // Los nombres de opción los escribe cada tienda: en producción hay
        // «medias» (errata de «medidas») y «Modelo». Sin este respaldo esas
        // variantes llegaban al catálogo sin ningún atributo que las distinga
        // dentro de su grupo.
        if ($size === null && $otros) {
            $size = implode(' / ', $otros);
        }

        // Título: padre + nombre de la variante (color/talla) para distinguirlas.
        $suffix = $v->display_name ?: trim(implode(' ', array_filter([$color, $size])));
        $base   = \App\Services\Marketplace\ProductFeedFormatter::text($l->title, 150);
        $title  = $suffix ? ($base . ' - ' . $suffix) : $base;

        // Precio/oferta de la variante (cae al del padre si la variante no trae).
        $unit    = (float) ($v->price ?: $l->display_price);
        $price   = number_format($unit, 2, '.', '') . ' PEN';
        $hasSale = !empty($v->is_on_offer) && !empty($v->original_price) && $v->original_price > $unit;
        $regular = $hasSale ? number_format((float) $v->original_price, 2, '.', '') . ' PEN' : null;

        $availability = ($v->stock > 0) ? 'in stock' : 'out of stock';
        $image        = $v->image_url ?: $l->image_url;
        $description  = \App\Services\Marketplace\ProductFeedFormatter::text($l->description ?? $l->title);
        $brand        = \App\Services\Marketplace\ProductFeedFormatter::brand($l->brand_name, $l->seller_display);
        $gpc          = $this->feedFormatter()->googleCategory($l->marketplace_category_id);

        // item_group_id: el mismo que usa el padre (agrupa todas las variantes).
        $group = (!empty($l->remote_item_id) && !empty($l->hostname_id))
            ? 't' . $l->hostname_id . '_' . $l->remote_item_id
            : 'mp_' . $l->id;

        $xml  = "  <item>\n";
        $xml .= '    <g:id>mp_' . $l->id . '_v' . $v->id . "</g:id>\n";
        $xml .= '    <g:item_group_id>' . $esc($group) . "</g:item_group_id>\n";
        $xml .= '    <g:title>' . $esc(mb_substr($title, 0, 150)) . "</g:title>\n";
        $xml .= '    <g:description>' . $esc($description ?: $title) . "</g:description>\n";
        // La ficha abre con ESA variante elegida (`?variant=` es el id de
        // marketplace_listing_variants, el mismo que usan las cards).
        $xml .= '    <g:link>' . $esc($l->public_url . '?variant=' . $v->id) . "</g:link>\n";
        if ($image) {
            $xml .= '    <g:image_link>' . $esc($image) . "</g:image_link>\n";
        }
        $xml .= '    <g:availability>' . $availability . "</g:availability>\n";
        $xml .= '    <g:price>' . ($hasSale ? $regular : $price) . "</g:price>\n";
        if ($hasSale) {
            $xml .= '    <g:sale_price>' . $price . "</g:sale_price>\n";
        }
        $xml .= '    <g:condition>new</g:condition>' . "\n";
        // Google: identifier_exists=no significa «sin GTIN, sin MPN y sin
        // marca». Mandarlo junto con mpn+brand era una contradicción que
        // Merchant Center marcaba en cada variante. Con SKU y marca se
        // declaran ambos y se omite identifier_exists; si falta alguno, «no».
        $mpn = $v->sku ? mb_substr($v->sku, 0, 70) : null;
        if (!($mpn && $brand)) {
            $xml .= '    <g:identifier_exists>no</g:identifier_exists>' . "\n";
            $mpn = null;
        }
        $xml .= \App\Services\Marketplace\ProductFeedFormatter::shippingXml(is_array($l->shipping ?? null) ? $l->shipping : null);
        if ($mpn) {
            $xml .= '    <g:mpn>' . $esc($mpn) . "</g:mpn>\n";
        }
        if ($brand) {
            $xml .= '    <g:brand>' . $esc($brand) . "</g:brand>\n";
        }
        if ($gpc) {
            $xml .= '    <g:google_product_category>' . $gpc . "</g:google_product_category>\n";
        }
        if ($l->category_name) {
            $xml .= '    <g:product_type>' . $esc(mb_substr($l->category_name, 0, 250)) . "</g:product_type>\n";
        }
        if ($color) {
            $xml .= '    <g:color>' . $esc(mb_substr($color, 0, 100)) . "</g:color>\n";
        }
        if ($size) {
            $xml .= '    <g:size>' . $esc(mb_substr($size, 0, 100)) . "</g:size>\n";
        }
        $xml .= '    <g:custom_label_0>' . $esc(mb_substr($l->seller_display, 0, 100)) . "</g:custom_label_0>\n";
        $xml .= $this->feedFormatter()->campaignLabelsXml($l->subdomain, $l->marketplace_category_id);
        $xml .= "  </item>\n";

        return $xml;
    }

    private function sitemapUrl(string $loc, $lastmod, string $priority, string $changefreq): string
    {
        $lastmod = $lastmod instanceof \DateTimeInterface ? $lastmod->toIso8601String() : (string) $lastmod;
        return "<url>\n"
             . "  <loc>{$loc}</loc>\n"
             . "  <lastmod>{$lastmod}</lastmod>\n"
             . "  <changefreq>{$changefreq}</changefreq>\n"
             . "  <priority>{$priority}</priority>\n"
             . "</url>\n";
    }

    /**
     * Páginas legales/informativas del marketplace. Contenido estático
     * (Blade) — si más adelante se necesita editar desde admin, migrar
     * a Configuration con campos longText.
     */
    public function faq()     { return view('marketplace.legal.faq'); }
    public function terms()   { return view('marketplace.legal.terms'); }
    public function privacy() { return view('marketplace.legal.privacy'); }

    /**
     * «Envíos, cambios y devoluciones»: el marketplace no vende ni despacha,
     * así que esta página no fija una política propia — explica el modelo y
     * enlaza la de cada tienda. Es la URL de política de devoluciones que se
     * declara en Google Merchant Center y Meta.
     */
    public function shippingReturns()
    {
        $stores = \Illuminate\Support\Facades\Cache::remember('mp_shipping_returns_v2', 600, function () {
            return MarketplaceListing::published()
                ->orderByDesc('updated_at')
                ->get(['hostname_id', 'tenant_fqdn', 'tenant_name', 'shipping'])
                ->unique('hostname_id')
                ->sortBy(fn ($l) => mb_strtolower((string) $l->seller_display))
                ->map(fn ($l) => [
                    // Algunos nombres se guardaron con la entidad («pétalo &amp; encanto»).
                    'name'    => html_entity_decode((string) $l->seller_display, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'fqdn'    => $l->tenant_fqdn,
                    'sub'     => $l->subdomain,
                    'ship'    => \App\Services\Marketplace\ShippingSummaryText::short(is_array($l->shipping) ? $l->shipping : null),
                    'returns' => \App\Services\Marketplace\ShippingSummaryText::returns(is_array($l->shipping) ? $l->shipping : null),
                ])
                ->values()
                ->all();
        });

        return view('marketplace.legal.shipping_returns', compact('stores'));
    }

    /**
     * Toggle favorito: si el listing ya está marcado, lo borra; si no,
     * lo agrega. Session-based (cookie Laravel). En el futuro, si el
     * comprador inicia sesión, podemos hacer merge session → user_id.
     */
    public function favoritesToggle(Request $request)
    {
        $listingId = (int) $request->input('listing_id');
        if ($listingId <= 0) {
            return response()->json(['success' => false, 'message' => 'listing_id requerido'], 422);
        }

        $exists = MarketplaceListing::query()->whereKey($listingId)->exists();
        if (!$exists) {
            return response()->json(['success' => false, 'message' => 'Producto no encontrado'], 404);
        }

        $sessionId = $request->session()->getId();
        $userId = auth('marketplace')->id() ?: null;

        $query = \DB::connection('system')->table('marketplace_favorites')
            ->where('listing_id', $listingId);
        if ($userId) {
            $query->where('user_id', $userId);
        } else {
            $query->where('session_id', $sessionId);
        }

        $existing = $query->first();

        if ($existing) {
            \DB::connection('system')->table('marketplace_favorites')
                ->where('id', $existing->id)->delete();
            $isFavorited = false;
        } else {
            // Snapshot del precio actual para detectar bajadas despues:
            // si mp_price < price_snapshot al volver a /favoritos, mostramos
            // el badge '¡Bajo de precio!'. Usamos mp_price si existe (precio
            // del marketplace con descuento aplicado) o price normal.
            $listing = MarketplaceListing::whereKey($listingId)
                ->first(['mp_price', 'price']);
            $priceSnapshot = $listing
                ? ((float) ($listing->mp_price ?: $listing->price) ?: null)
                : null;

            try {
                \DB::connection('system')->table('marketplace_favorites')->insert([
                    'session_id'     => $sessionId,
                    'user_id'        => $userId,
                    'listing_id'     => $listingId,
                    'price_snapshot' => $priceSnapshot,
                    'created_at'     => now(),
                    'updated_at'     => now(),
                ]);
                $isFavorited = true;
            } catch (\Throwable $e) {
                // Race condition: alguien lo insertó entre el SELECT y el
                // INSERT. Tratamos como exitoso (idempotente).
                $isFavorited = true;
            }
        }

        return response()->json([
            'success'      => true,
            'is_favorited' => $isFavorited,
            'count'        => $this->favoritesCountForCurrent(),
        ]);
    }

    /**
     * Devuelve los IDs de listings favoritos del visitante actual.
     * Se usa para pintar el corazón "lleno" en las cards al cargar
     * cualquier vista que las renderice.
     */
    public function favoritesJson(Request $request)
    {
        $sessionId = $request->session()->getId();
        $userId = auth('marketplace')->id() ?: null;

        $query = \DB::connection('system')->table('marketplace_favorites');
        if ($userId) {
            $query->where('user_id', $userId);
        } else {
            $query->where('session_id', $sessionId);
        }

        $ids = $query->pluck('listing_id')->map(fn ($id) => (int) $id)->all();

        return response()->json([
            'ids'   => $ids,
            'count' => count($ids),
        ]);
    }

    /**
     * Página /marketplace/favoritos: grid con los productos que el
     * visitante guardó. Si está vacío muestra un empty state.
     */
    public function favorites(Request $request)
    {
        $sessionId = $request->session()->getId();
        $userId = auth('marketplace')->id() ?: null;

        $favsQ = \DB::connection('system')->table('marketplace_favorites');
        if ($userId) {
            $favsQ->where('user_id', $userId);
        } else {
            $favsQ->where('session_id', $sessionId);
        }
        // Tomamos snapshot de precios capturados al agregar favorito.
        // Sirve para detectar bajadas: si listing.price_actual < snapshot,
        // mostramos badge '¡Bajo de precio!' en la card.
        $favRows = $favsQ->orderByDesc('created_at')
            ->get(['listing_id', 'price_snapshot', 'price_drop_seen_at']);

        $favIds = $favRows->pluck('listing_id');
        $snapshotByListing = $favRows->keyBy('listing_id');

        $listings = collect();
        if ($favIds->isNotEmpty()) {
            $listings = MarketplaceListing::published()
                ->whereIn('id', $favIds)
                ->get();
            // Reordenar para respetar el orden 'recién marcado' del favIds.
            $listings = $listings->sortBy(fn ($l) => $favIds->search($l->id))->values();
            $this->decorateListingsWithVariantData($listings);

            // Decorar cada listing con info de price drop. La card lee
            // $listing->price_drop_amount/pct para renderizar el badge.
            foreach ($listings as $l) {
                $row = $snapshotByListing->get($l->id);
                if (!$row || !$row->price_snapshot) {
                    $l->price_drop_amount = null;
                    $l->price_drop_pct    = null;
                    continue;
                }
                $current = (float) ($l->mp_price ?: $l->price);
                $snap    = (float) $row->price_snapshot;
                if ($snap > 0 && $current > 0 && $current < $snap) {
                    $diff = $snap - $current;
                    $l->price_drop_amount   = round($diff, 2);
                    $l->price_drop_pct      = (int) round(($diff / $snap) * 100);
                    $l->price_drop_snapshot = $snap;
                } else {
                    $l->price_drop_amount = null;
                    $l->price_drop_pct    = null;
                }
            }
        }

        // Conteo de cuantos bajaron de precio — para el banner superior.
        $priceDropsCount = $listings->whereNotNull('price_drop_amount')->count();

        return view('marketplace.favorites', compact('listings', 'priceDropsCount'));
    }

    /**
     * Helper interno: conteo de favoritos del visitante actual.
     */
    private function favoritesCountForCurrent(): int
    {
        $userId = auth('marketplace')->id() ?: null;
        $query = \DB::connection('system')->table('marketplace_favorites');
        if ($userId) {
            $query->where('user_id', $userId);
        } else {
            $query->where('session_id', session()->getId());
        }
        return (int) $query->count();
    }

    /**
     * True cuando ?shop=X viene SIN otros filtros (incluye ?sort=relevance
     * que es el default y no cuenta). Sirve para decidir si el listing es
     * realmente una "página de tienda" y conviene redirigir 301.
     */
    private function isPlainShopFilter(Request $r): bool
    {
        $blockers = ['q','category','official_category_id','price_min','price_max',
                     'on_offer','verified','in_stock','packs','view','page'];
        foreach ($blockers as $p) {
            if ($r->filled($p)) return false;
        }
        if ($r->filled('sort') && $r->input('sort') !== 'relevance') return false;
        return true;
    }

    /**
     * Detecta si la query del usuario expresa una intencion de PRECIO en
     * lenguaje natural (en lugar de buscar productos por titulo). Si la
     * detecta, devuelve min/max + el texto restante (sin la parte de precio)
     * para combinar con busqueda textual si el usuario tipea ambas cosas.
     *
     * Ejemplos:
     *   '50 soles'           → ['max' => 50]
     *   'S/ 100'             → ['max' => 100]
     *   'menos de 80'        → ['max' => 80]
     *   'hasta 200'          → ['max' => 200]
     *   'mas de 50'          → ['min' => 50]
     *   'desde 30'           → ['min' => 30]
     *   'entre 50 y 100'     → ['min' => 50, 'max' => 100]
     *   'planta 100 soles'   → ['max' => 100, 'remaining' => 'planta']
     *
     * Si no hay intent de precio, devuelve null.
     */
    private function detectPriceIntent(string $q): ?array
    {
        $orig = trim($q);
        $lower = mb_strtolower($orig);

        // Patron: 'entre N y M' o 'entre N a M'
        if (preg_match('/\bentre\s+(\d+(?:\.\d+)?)\s+(?:y|a)\s+(\d+(?:\.\d+)?)\b/u', $lower, $m)) {
            $min = (float) $m[1];
            $max = (float) $m[2];
            if ($min > $max) [$min, $max] = [$max, $min];
            $remaining = trim(preg_replace('/\bentre\s+\d+(?:\.\d+)?\s+(?:y|a)\s+\d+(?:\.\d+)?\b/u', '', $lower));
            return ['min' => $min, 'max' => $max, 'remaining' => $remaining ?: null];
        }

        // Patron: 'menos de N' / 'hasta N' / 'no mas de N' / 'maximo N'
        if (preg_match('/\b(?:menos\s+de|hasta|no\s+m[aá]s\s+de|m[aá]ximo)\s+(?:s\/\s*)?(\d+(?:\.\d+)?)\b/u', $lower, $m)) {
            $remaining = trim(preg_replace('/\b(?:menos\s+de|hasta|no\s+m[aá]s\s+de|m[aá]ximo)\s+(?:s\/\s*)?\d+(?:\.\d+)?\b/u', '', $lower));
            return ['max' => (float) $m[1], 'remaining' => $remaining ?: null];
        }

        // Patron: 'mas de N' / 'desde N' / 'minimo N'
        if (preg_match('/\b(?:m[aá]s\s+de|desde|m[ií]nimo)\s+(?:s\/\s*)?(\d+(?:\.\d+)?)\b/u', $lower, $m)) {
            $remaining = trim(preg_replace('/\b(?:m[aá]s\s+de|desde|m[ií]nimo)\s+(?:s\/\s*)?\d+(?:\.\d+)?\b/u', '', $lower));
            return ['min' => (float) $m[1], 'remaining' => $remaining ?: null];
        }

        // Patron: 'N soles' / 'N sol' / 'S/ N' / 'S/N' (al final o solo)
        // Ejemplos: '50 soles', 'planta 100 soles', 'S/ 200', 's/100'
        if (preg_match('/(?:s\/\s*(\d+(?:\.\d+)?))|(\d+(?:\.\d+)?)\s*(?:soles?|sol)\b/u', $lower, $m)) {
            $value = (float) (!empty($m[1]) ? $m[1] : $m[2]);
            $remaining = trim(preg_replace('/(?:s\/\s*\d+(?:\.\d+)?)|(\d+(?:\.\d+)?)\s*(?:soles?|sol)\b/u', '', $lower));
            return ['max' => $value, 'remaining' => $remaining ?: null];
        }

        // Sin intent de precio
        return null;
    }
}
