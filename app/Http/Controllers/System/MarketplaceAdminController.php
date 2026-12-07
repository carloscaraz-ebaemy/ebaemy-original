<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Models\System\MarketplaceLead;
use App\Models\System\MarketplaceListing;
use App\Models\System\MarketplaceReview;
use App\Services\System\MarketplaceOrderDispatcher;
use Illuminate\Http\Request;

/**
 * Panel de moderación del marketplace central. Accesible solo para admins del
 * landlord. Permite revisar listings publicados por tenants, pausar/activar/
 * rechazar y ver los leads (solicitudes) generados desde el storefront.
 */
class MarketplaceAdminController extends Controller
{
    // ── Dashboard ─────────────────────────────────────────────────────────────

    /**
     * Dashboard ÚNICO del marketplace. Fusiona la analítica por producto
     * (vistas/clicks/CTR/leads con filtro por fecha y gráficos) con los KPIs
     * de negocio (pedidos, revenue, tiendas, funnel). Todo respeta el rango
     * de fechas elegido.
     *
     * FUENTE: vistas/clicks por día → marketplace_listing_stats_daily (tracking
     * going-forward). Si el rango empieza antes del inicio del tracking, se usa
     * el acumulado histórico de marketplace_listings (ver $useFallback).
     */
    public function dashboard(Request $request)
    {
        $conn = \DB::connection('system');

        // ── Filtros (rango por defecto: últimos 30 días, incluye hoy) ──────────
        // Parseo defensivo: la URL es editable por el usuario, una fecha
        // inválida (?from=bad) NO debe tirar 500 — cae al default.
        $parseDate = function ($value, string $default): string {
            if (!$value) return $default;
            try { return \Carbon\Carbon::parse($value)->toDateString(); }
            catch (\Throwable $e) { return $default; }
        };
        $to   = $parseDate($request->input('to'),   now()->toDateString());
        $from = $parseDate($request->input('from'), now()->subDays(29)->toDateString());
        if ($from > $to) { [$from, $to] = [$to, $from]; }

        $sort       = in_array($request->input('sort'), ['views', 'clicks', 'ctr', 'leads'], true)
                      ? $request->input('sort') : 'views';
        $tenant     = trim((string) $request->input('tenant', ''));
        $categoryId = $request->input('category');
        $status     = $request->input('status');
        $q          = trim((string) $request->input('q', ''));
        $minViews   = max(0, (int) $request->input('min_views', 0));

        // Desglose diario SOLO si todo el rango cae dentro del período trackeado.
        $trackingStart = $conn->table('marketplace_listing_stats_daily')->min('stat_date');
        $useFallback   = !$trackingStart || $from < $trackingStart;

        // ── Agregado por producto en el rango ──────────────────────────────────
        if ($useFallback) {
            $base = MarketplaceListing::query()
                ->selectRaw('marketplace_listings.id,
                    marketplace_listings.view_count  as views,
                    marketplace_listings.click_count as clicks,
                    marketplace_listings.lead_count  as leads');
        } else {
            $base = MarketplaceListing::query()
                ->leftJoinSub(
                    $conn->table('marketplace_listing_stats_daily')
                        ->selectRaw('listing_id, SUM(views) as views, SUM(clicks) as clicks')
                        ->whereBetween('stat_date', [$from, $to])->groupBy('listing_id'),
                    'd', 'd.listing_id', '=', 'marketplace_listings.id'
                )
                ->leftJoinSub(
                    $conn->table('marketplace_leads')
                        ->selectRaw('listing_id, COUNT(*) as leads')
                        ->whereBetween('created_at', [$from . ' 00:00:00', $to . ' 23:59:59'])->groupBy('listing_id'),
                    'lq', 'lq.listing_id', '=', 'marketplace_listings.id'
                )
                ->selectRaw('marketplace_listings.id,
                    COALESCE(d.views, 0)  as views,
                    COALESCE(d.clicks, 0) as clicks,
                    COALESCE(lq.leads, 0) as leads');
        }
        $base->addSelect(
            'marketplace_listings.title', 'marketplace_listings.slug',
            'marketplace_listings.tenant_fqdn', 'marketplace_listings.status',
            'marketplace_listings.image_url', 'marketplace_listings.marketplace_category_id'
        );
        if ($tenant !== '') $base->where('marketplace_listings.tenant_fqdn', 'like', "%{$tenant}%");
        if ($categoryId)    $base->where('marketplace_listings.marketplace_category_id', $categoryId);
        if ($status)        $base->where('marketplace_listings.status', $status);
        if ($q !== '')      $base->where('marketplace_listings.title', 'like', "%{$q}%");

        $rows = $base->get()->map(function ($r) {
            $r->views  = (int) $r->views;
            $r->clicks = (int) $r->clicks;
            $r->leads  = (int) $r->leads;
            $r->ctr    = $r->views > 0 ? round($r->clicks / $r->views * 100, 1) : 0.0;
            return $r;
        });
        if ($minViews > 0) $rows = $rows->where('views', '>=', $minViews)->values();
        $rows = $rows->sortByDesc($sort === 'ctr' ? 'ctr' : $sort)->values();

        // ── Pedidos + revenue del rango (respetan el filtro de fecha) ──────────
        $ordersAgg = $conn->table('tenant_marketplace_orders')
            ->whereBetween('created_at', [$from . ' 00:00:00', $to . ' 23:59:59'])
            ->selectRaw('COUNT(*) as total, COALESCE(SUM(subtotal),0) as gross, COALESCE(SUM(discount_amount),0) as discount')
            ->first();
        $ordersRange  = (int) ($ordersAgg->total ?? 0);
        $revenueRange = round((float) (($ordersAgg->gross ?? 0) - ($ordersAgg->discount ?? 0)), 2);

        // ── KPIs ───────────────────────────────────────────────────────────────
        $kpis = [
            'products'          => $rows->count(),
            'views'             => (int) $rows->sum('views'),
            'clicks'            => (int) $rows->sum('clicks'),
            'leads'             => (int) $rows->sum('leads'),
            'orders'            => $ordersRange,
            'revenue'           => $revenueRange,
            // Estado actual (no depende del rango de fechas).
            'tenants_active'    => (int) MarketplaceListing::where('is_active', true)->distinct()->count('hostname_id'),
            'listings_total'    => MarketplaceListing::count(),
            'listings_active'   => MarketplaceListing::where('status', 'active')->count(),
            'listings_paused'   => MarketplaceListing::where('status', 'paused')->count(),
            'listings_rejected' => MarketplaceListing::where('status', 'rejected')->count(),
        ];
        $kpis['ctr'] = $kpis['views'] > 0 ? round($kpis['clicks'] / $kpis['views'] * 100, 2) : 0;

        $topByViews = $rows->sortByDesc('views')->take(10)->values();
        $champion   = $topByViews->first();

        // "Rezagado": producto con tráfico real pero la PEOR conversión — se ve
        // mucho y nadie hace click. Es el más accionable ("desperdicia vistas").
        // Lo buscamos entre los 20 más vistos para que no sea un producto con
        // 1 sola vista; de esos, el de menor CTR.
        $laggard = $rows->sortByDesc('views')->take(20)
            ->filter(fn($r) => $r->views > 0)
            ->sortBy('ctr')->first();

        // ── Línea de tiempo de vistas/clicks ───────────────────────────────────
        // A diferencia de los KPIs (que pueden caer al acumulado histórico), la
        // línea de tiempo SIEMPRE muestra el tracking diario dentro del rango,
        // agrupado según la granularidad elegida (día / semana / mes).
        $granularity = in_array($request->input('granularity'), ['day', 'week', 'month'], true)
            ? $request->input('granularity') : 'day';

        $spanDays  = \Carbon\Carbon::parse($from)->diffInDays(\Carbon\Carbon::parse($to)) + 1;
        $trendFrom = $trackingStart ? max($from, $trackingStart) : $from;

        // Expresión SQL del "bucket" según granularidad (ver bucketExprFor()).
        $bucketExpr = $this->bucketExprFor('stat_date', $granularity);

        $dailyView = !$trackingStart ? collect() : $conn->table('marketplace_listing_stats_daily')
            ->selectRaw("$bucketExpr as day, SUM(views) as views, SUM(clicks) as clicks")
            ->whereBetween('stat_date', [$trendFrom, $to])
            ->when($tenant !== '' || $categoryId || $status || $q !== '', function ($qb) use ($tenant, $categoryId, $status, $q) {
                $ids = MarketplaceListing::query()
                    ->when($tenant !== '', fn($x) => $x->where('tenant_fqdn', 'like', "%{$tenant}%"))
                    ->when($categoryId, fn($x) => $x->where('marketplace_category_id', $categoryId))
                    ->when($status, fn($x) => $x->where('status', $status))
                    ->when($q !== '', fn($x) => $x->where('title', 'like', "%{$q}%"))
                    ->pluck('id');
                $qb->whereIn('listing_id', $ids);
            })
            ->groupByRaw($bucketExpr)->orderBy('day')->get()->keyBy('day');

        // Serie continua del tracking diario (desde el inicio del tracking).
        $dailySeries = $trackingStart
            ? $this->bucketSeries($dailyView, $trendFrom, $to, $granularity, ['views', 'clicks'])
            : collect();

        // ── Tendencia HISTÓRICA (compradores registrados) ──────────────────────
        // marketplace_user_views guarda vistas con fecha (viewed_at) de usuarios
        // logueados, con 90 días de retención. Es un SUBCONJUNTO de las vistas
        // (no incluye anónimos), pero permite mostrar una curva real ANTES de
        // que el tracking diario completo acumule historia. Se usa solo como
        // referencia cuando el tracking propio todavía no tiene >=2 puntos.
        $histRaw = collect();
        if (\Schema::connection('system')->hasTable('marketplace_user_views')) {
            $bucketViewed = $this->bucketExprFor('viewed_at', $granularity);
            $histRaw = $conn->table('marketplace_user_views')
                ->selectRaw("$bucketViewed as day, COUNT(*) as views")
                ->whereBetween('viewed_at', [$from . ' 00:00:00', $to . ' 23:59:59'])
                ->when($tenant !== '' || $categoryId || $status || $q !== '', function ($qb) use ($tenant, $categoryId, $status, $q) {
                    $ids = MarketplaceListing::query()
                        ->when($tenant !== '', fn($x) => $x->where('tenant_fqdn', 'like', "%{$tenant}%"))
                        ->when($categoryId, fn($x) => $x->where('marketplace_category_id', $categoryId))
                        ->when($status, fn($x) => $x->where('status', $status))
                        ->when($q !== '', fn($x) => $x->where('title', 'like', "%{$q}%"))
                        ->pluck('id');
                    $qb->whereIn('listing_id', $ids);
                })
                ->groupByRaw($bucketViewed)->orderBy('day')->get()->keyBy('day');
        }
        $histSeries = $histRaw->isNotEmpty()
            ? $this->bucketSeries($histRaw, $from, $to, $granularity, ['views'])
            : collect();

        // ── Elegir qué serie alimenta la línea de tiempo ───────────────────────
        // Preferimos el tracking propio (completo) si ya tiene >=2 puntos; si no,
        // mostramos la histórica de compradores registrados para que haya algo
        // que mirar; si tampoco hay, el único punto del tracking; si nada, vacío.
        $histTotal = (int) $histSeries->sum('views');
        if ($dailySeries->count() >= 2) {
            $timelineSource = 'tracking';
        } elseif ($histTotal > 0) {
            $timelineSource = 'historical';
        } elseif ($dailySeries->count() >= 1) {
            $timelineSource = 'tracking';
        } else {
            $timelineSource = 'none';
        }
        $trendIsHistorical = $timelineSource === 'historical';
        $trendSeries = $trendIsHistorical ? $histSeries : $dailySeries;

        // Stats de la línea de tiempo (sobre la serie activa).
        $trendStats = [
            'total_views' => (int) $trendSeries->sum('views'),
            'avg_views'   => $trendSeries->count() ? round($trendSeries->avg('views'), 1) : 0,
            'peak_views'  => (int) ($trendSeries->max('views') ?? 0),
            'peak_day'    => optional($trendSeries->sortByDesc('views')->first())->day,
            'days'        => $trendSeries->count(),
        ];

        // ── Actividad en el tiempo (leads + pedidos) ───────────────────────────
        // A diferencia de las vistas, leads y pedidos SÍ guardan fecha real
        // (created_at), así que su línea de tiempo tiene historia completa. Va
        // en un gráfico APARTE del de vistas.
        $leadBucket = $this->bucketExprFor('created_at', $granularity);
        $leadsRaw = MarketplaceLead::query()
            ->selectRaw("$leadBucket as day, COUNT(*) as cnt")
            ->whereBetween('created_at', [$from . ' 00:00:00', $to . ' 23:59:59'])
            ->when($tenant !== '' || $categoryId || $status || $q !== '', function ($qb) use ($tenant, $categoryId, $status, $q) {
                $ids = MarketplaceListing::query()
                    ->when($tenant !== '', fn($x) => $x->where('tenant_fqdn', 'like', "%{$tenant}%"))
                    ->when($categoryId, fn($x) => $x->where('marketplace_category_id', $categoryId))
                    ->when($status, fn($x) => $x->where('status', $status))
                    ->when($q !== '', fn($x) => $x->where('title', 'like', "%{$q}%"))
                    ->pluck('id');
                $qb->whereIn('listing_id', $ids);
            })
            ->groupByRaw($leadBucket)->orderBy('day')->pluck('cnt', 'day');

        $orderBucket = $this->bucketExprFor('created_at', $granularity);
        $ordersRaw = $conn->table('tenant_marketplace_orders')
            ->selectRaw("$orderBucket as day, COUNT(*) as cnt")
            ->whereBetween('created_at', [$from . ' 00:00:00', $to . ' 23:59:59'])
            ->when($tenant !== '', function ($qb) use ($tenant, $conn) {
                $hids = $conn->table('hostnames')->where('fqdn', 'like', "%{$tenant}%")->pluck('id');
                $qb->whereIn('hostname_id', $hids);
            })
            ->groupByRaw($orderBucket)->orderBy('day')->pluck('cnt', 'day');

        // Mapa unificado [day => {leads, orders}] para la serie continua.
        $actMap = collect();
        foreach ($leadsRaw as $day => $cnt) {
            $actMap[$day] = (object) ['leads' => (int) $cnt, 'orders' => 0];
        }
        foreach ($ordersRaw as $day => $cnt) {
            if (isset($actMap[$day])) $actMap[$day]->orders = (int) $cnt;
            else $actMap[$day] = (object) ['leads' => 0, 'orders' => (int) $cnt];
        }
        $activitySeries = $actMap->isNotEmpty()
            ? $this->bucketSeries($actMap, $from, $to, $granularity, ['leads', 'orders'])
            : collect();
        $activityStats = [
            'leads'  => (int) $activitySeries->sum('leads'),
            'orders' => (int) $activitySeries->sum('orders'),
        ];

        // ── Agregados para los gráficos ────────────────────────────────────────
        $categories = $conn->table('marketplace_categories')->orderBy('name')->get(['id', 'name']);
        $catName = $categories->pluck('name', 'id');

        $byCategory = $rows->groupBy('marketplace_category_id')
            ->map(fn($g, $cid) => (object) [
                'label' => $cid ? ($catName[$cid] ?? 'Categoría #' . $cid) : 'Sin categoría',
                'views' => (int) $g->sum('views'),
            ])
            ->filter(fn($c) => $c->views > 0)->sortByDesc('views')->values()->take(7);

        $byTenant = $rows->groupBy('tenant_fqdn')
            ->map(fn($g, $fqdn) => (object) [
                'label'  => $fqdn,
                'views'  => (int) $g->sum('views'),
                'clicks' => (int) $g->sum('clicks'),
            ])
            ->filter(fn($t) => $t->views > 0)->sortByDesc('views')->values()->take(8);

        // Funnel global del rango.
        $funnel = [
            ['stage' => 'Vistas',  'value' => $kpis['views'],  'rate' => 100],
            ['stage' => 'Clicks',  'value' => $kpis['clicks'], 'rate' => $kpis['views'] > 0 ? round($kpis['clicks'] / $kpis['views'] * 100, 2) : 0],
            ['stage' => 'Leads',   'value' => $kpis['leads'],  'rate' => $kpis['views'] > 0 ? round($kpis['leads']  / $kpis['views'] * 100, 2) : 0],
            ['stage' => 'Pedidos', 'value' => $kpis['orders'], 'rate' => $kpis['views'] > 0 ? round($kpis['orders'] / $kpis['views'] * 100, 2) : 0],
        ];

        // ── Informe por campaña ────────────────────────────────────────────────
        //
        // De dónde vino cada pedido. Lo llena el middleware mp.attribution en
        // el primer aterrizaje del visitante y se escribe al crear el pedido.
        //
        // Se lee de `marketplace_orders` (el pedido PADRE, que es donde vive la
        // atribución), no de `tenant_marketplace_orders` como el KPI de arriba.
        // Por eso los dos números no coinciden y no deben: un pedido con
        // productos de tres tiendas es 1 aquí y 3 allá. La vista lo dice.
        //
        // Tampoco aplica el filtro de tienda: una campaña es del marketplace y
        // un pedido padre puede repartirse entre varias tiendas, así que
        // recortarlo por una sola daría un ingreso inflado.
        $campaignOrders = $conn->table('marketplace_orders')
            ->whereBetween('created_at', [$from . ' 00:00:00', $to . ' 23:59:59'])
            ->selectRaw("COALESCE(NULLIF(utm_source, ''), '')   as source,
                         COALESCE(NULLIF(utm_campaign, ''), '') as campaign,
                         COALESCE(NULLIF(utm_medium, ''), '')   as medium,
                         COUNT(*)                     as orders,
                         COALESCE(SUM(total), 0)      as revenue")
            // groupByRaw con la expresión repetida, no por alias: con
            // sql_mode=only_full_group_by (el default de MySQL 8) agrupar por
            // el alias da 1055 y el dashboard entero devuelve 500.
            ->groupByRaw("COALESCE(NULLIF(utm_source, ''), ''),
                          COALESCE(NULLIF(utm_campaign, ''), ''),
                          COALESCE(NULLIF(utm_medium, ''), '')")
            ->get();

        $campaignLeads = $conn->table('marketplace_leads')
            ->whereBetween('created_at', [$from . ' 00:00:00', $to . ' 23:59:59'])
            ->selectRaw("COALESCE(NULLIF(utm_source, ''), '')   as source,
                         COALESCE(NULLIF(utm_campaign, ''), '') as campaign,
                         COUNT(*) as leads")
            ->groupByRaw("COALESCE(NULLIF(utm_source, ''), ''),
                          COALESCE(NULLIF(utm_campaign, ''), '')")
            ->get()
            ->keyBy(fn ($r) => $r->source . '|' . $r->campaign);

        $byCampaign = $campaignOrders
            ->map(function ($r) use ($campaignLeads) {
                $key = $r->source . '|' . $r->campaign;
                $orders  = (int) $r->orders;
                $revenue = round((float) $r->revenue, 2);

                return (object) [
                    'source'   => $r->source ?: null,
                    'campaign' => $r->campaign ?: null,
                    'medium'   => $r->medium ?: null,
                    'orders'   => $orders,
                    'revenue'  => $revenue,
                    'ticket'   => $orders > 0 ? round($revenue / $orders, 2) : 0.0,
                    'leads'    => (int) (optional($campaignLeads->get($key))->leads ?? 0),
                ];
            })
            ->sortByDesc('revenue')
            ->values();

        // Leads de campañas que todavía no trajeron ningún pedido: sin esto
        // desaparecerían del informe y una campaña que genera interés pero no
        // vende parecería no existir, que es justo la que hay que arreglar.
        $campaignOrderKeys = $campaignOrders->map(fn ($r) => $r->source . '|' . $r->campaign)->all();
        $leadOnly = $campaignLeads
            ->reject(fn ($r, $key) => in_array($key, $campaignOrderKeys, true))
            ->map(fn ($r) => (object) [
                'source'   => $r->source ?: null,
                'campaign' => $r->campaign ?: null,
                'medium'   => null,
                'orders'   => 0,
                'revenue'  => 0.0,
                'ticket'   => 0.0,
                'leads'    => (int) $r->leads,
            ])
            ->sortByDesc('leads')
            ->values();

        $byCampaign = $byCampaign->concat($leadOnly);

        // Cobertura: qué parte de los pedidos del rango trae origen conocido.
        // Es el primer número a mirar — con cobertura 0 % el resto del informe
        // no dice nada, y la causa suele ser que los anuncios no llevan UTM en
        // la URL de destino.
        $attributed   = (int) $byCampaign->filter(fn ($c) => $c->source || $c->campaign)->sum('orders');
        $totalParent  = (int) $byCampaign->sum('orders');
        $campaignStats = [
            'orders_total'      => $totalParent,
            'orders_attributed' => $attributed,
            'coverage'          => $totalParent > 0 ? round($attributed / $totalParent * 100, 1) : 0.0,
            'revenue_attributed'=> round((float) $byCampaign->filter(fn ($c) => $c->source || $c->campaign)->sum('revenue'), 2),
            'campaigns'         => $byCampaign->filter(fn ($c) => $c->source || $c->campaign)->count(),
        ];

        // ── Que buscan los compradores ─────────────────────────────────────────
        //
        // Lo accionable no es el top de busquedas, es la lista de lo que se
        // busca y no existe: cada fila es alguien que vino con una intencion
        // concreta y se fue con las manos vacias. Tambien es el mejor
        // argumento para captar tiendas nuevas.
        $insights      = app(\App\Services\Marketplace\SearchInsights::class);
        $searchStats   = $insights->summary($from, $to);
        $topSearches   = $insights->topTerms($from, $to);
        $zeroSearches  = $insights->zeroResultTerms($from, $to);

        $filters = compact('from', 'to', 'sort', 'tenant', 'status', 'q', 'minViews', 'granularity') + ['category' => $categoryId];

        return view('system.marketplace.dashboard', compact(
            'rows', 'kpis', 'topByViews', 'champion', 'laggard',
            'trendSeries', 'trendIsHistorical', 'timelineSource', 'activitySeries', 'activityStats',
            'categories', 'filters', 'useFallback', 'trackingStart', 'spanDays', 'trendStats',
            'byCategory', 'byTenant', 'funnel', 'byCampaign', 'campaignStats',
            'searchStats', 'topSearches', 'zeroSearches'
        ));
    }

    // ── Feeds de catálogo (Facebook / TikTok / Google) ────────────────────────

    /**
     * Página que expone las URLs del feed de productos del marketplace para
     * conectar TODO el catálogo a Facebook (Meta), TikTok y Google con un solo
     * feed en formato Google Shopping (RSS-XML con namespace g:).
     *
     * Las URLs ya existían (rutas marketplace.feed.*) pero no estaban visibles
     * en ningún lado del admin — esta página las surfacea con instrucciones.
     */
    public function feeds()
    {
        $metaUrl      = route('marketplace.feed.meta');    // /feeds/meta-catalog.xml
        $googleUrl    = route('marketplace.feed.google');  // /feeds/google-merchant.xml
        $productCount = MarketplaceListing::published()->count();

        // Tiendas con productos publicados → feed por tienda (?tienda=subdominio).
        $tenants = MarketplaceListing::published()
            ->selectRaw('tenant_fqdn, MAX(tenant_name) as tenant_name, COUNT(*) as cnt')
            ->groupBy('tenant_fqdn')
            ->orderByDesc('cnt')->get()
            ->map(function ($t) {
                $t->subdomain = strtolower(strtok((string) $t->tenant_fqdn, '.')) ?: null;
                return $t;
            })
            ->filter(fn($t) => $t->subdomain)->values();

        // Categorías oficiales con productos publicados → feed por categoría.
        // Columnas calificadas: marketplace_categories también tiene is_active,
        // así que el scope published() (sin calificar) sería ambiguo en el join.
        $cats = MarketplaceListing::query()
            ->join('marketplace_categories as mc', 'mc.id', '=', 'marketplace_listings.marketplace_category_id')
            ->where('marketplace_listings.is_active', true)
            ->where('marketplace_listings.status', 'active')
            ->where('marketplace_listings.stock', '>', 0)
            ->selectRaw('mc.id, MAX(mc.name) as name, COUNT(*) as cnt')
            ->groupBy('mc.id')
            ->orderByDesc('cnt')->get();

        return view('system.marketplace.feeds', compact(
            'metaUrl', 'googleUrl', 'productCount', 'tenants', 'cats'
        ));
    }

    // ── SEO / Open Graph del marketplace ──────────────────────────────────────
    //
    // Permite al SuperAdmin editar el título, descripción e imagen que aparece
    // cuando alguien comparte ebaemy.com/marketplace por WhatsApp, Facebook,
    // Twitter, etc. La imagen debe ser 1200×630 para ratio óptimo.

    public function seo()
    {
        $config = \App\Models\System\Configuration::firstCached();
        $adsLog = \App\Services\Marketplace\SettingsAudit::latest(20);
        $capiMasked = \App\Services\Marketplace\SettingsAudit::mask($config->marketplace_meta_capi_token ?? null);
        return view('system.marketplace.seo', compact('config', 'adsLog', 'capiMasked'));
    }

    public function seoUpdate(Request $request)
    {
        $request->validate([
            'marketplace_og_title'       => 'nullable|string|max:120',
            'marketplace_og_description' => 'nullable|string|max:250',
            'marketplace_meta_keywords'  => 'nullable|string|max:500',
            'og_image'                   => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048|dimensions:min_width=600,min_height=300',
            'marketplace_facebook_url'   => 'nullable|url|max:500',
            'marketplace_instagram_url'  => 'nullable|url|max:500',
            'marketplace_whatsapp_url'   => 'nullable|url|max:500',
            'marketplace_tiktok_url'     => 'nullable|url|max:500',
            // Medicion de publicidad. Los IDs se validan por forma: un pixel
            // de Meta son digitos, el de TikTok es alfanumerico y el de GA4
            // empieza por G-. Un ID mal pegado no da error en ninguna parte,
            // simplemente no mide nunca.
            'marketplace_ads_enabled'      => 'nullable|boolean',
            'marketplace_meta_pixel_id'    => 'nullable|string|max:40|regex:/^[0-9]+$/',
            'marketplace_meta_capi_token'  => 'nullable|string|max:1000',
            'marketplace_tiktok_pixel_id'  => 'nullable|string|max:60|regex:/^[A-Za-z0-9]+$/',
            'marketplace_tiktok_capi_token'=> 'nullable|string|max:1000',
            'marketplace_ga4_id'           => 'nullable|string|max:40|regex:/^G-[A-Za-z0-9]+$/',
            'marketplace_ads_test_code'    => 'nullable|string|max:80',
            'marketplace_tiktok_test_code' => 'nullable|string|max:80',
            // Verificación de dominio: el código suelto o la <meta> entera.
            'marketplace_fb_domain_verification'   => 'nullable|string|max:300',
            'marketplace_google_site_verification' => 'nullable|string|max:300',
            'marketplace_tiktok_site_verification' => 'nullable|string|max:300',
            // AdSense: el ID suelto (ca-pub-…) o el <script> entero que da Google.
            'marketplace_adsense_client' => ['nullable', 'string', 'max:2000', function ($attr, $value, $fail) {
                if (trim((string) $value) !== '' && !self::adsenseClient($value)) {
                    $fail('No encuentro el ID de AdSense: debe contener ca-pub- seguido de números.');
                }
            }],
        ], [
            'marketplace_meta_pixel_id.regex'   => 'El ID del pixel de Meta son solo digitos.',
            'marketplace_tiktok_pixel_id.regex' => 'El ID del pixel de TikTok es alfanumerico, sin espacios.',
            'marketplace_ga4_id.regex'          => 'El ID de GA4 empieza por G- (ej. G-ABC123XYZ).',
        ]);

        $config = \App\Models\System\Configuration::firstOrCreate(['id' => 1]);
        // Foto de lo sensible antes de guardar, para el historial de cambios.
        $auditAntes = [];
        foreach (array_keys(\App\Services\Marketplace\SettingsAudit::FIELDS) as $f) {
            $auditAntes[$f] = $config->{$f} ?? null;
        }
        $config->marketplace_og_title       = $request->input('marketplace_og_title');
        $config->marketplace_og_description = $request->input('marketplace_og_description');
        $config->marketplace_meta_keywords  = $request->input('marketplace_meta_keywords');
        $config->marketplace_facebook_url   = $request->input('marketplace_facebook_url');
        $config->marketplace_instagram_url  = $request->input('marketplace_instagram_url');
        $config->marketplace_whatsapp_url   = $request->input('marketplace_whatsapp_url');
        $config->marketplace_tiktok_url     = $request->input('marketplace_tiktok_url');

        // Medicion. El interruptor llega como checkbox: hay un hidden en 0
        // delante, asi que desmarcado llega '0' y no se queda pegado en true.
        $config->marketplace_ads_enabled       = (bool) $request->boolean('marketplace_ads_enabled');
        $config->marketplace_meta_pixel_id     = $request->input('marketplace_meta_pixel_id');
        $config->marketplace_meta_capi_token   = $request->input('marketplace_meta_capi_token');
        $config->marketplace_tiktok_pixel_id   = $request->input('marketplace_tiktok_pixel_id');
        $config->marketplace_tiktok_capi_token = $request->input('marketplace_tiktok_capi_token');
        $config->marketplace_ga4_id            = $request->input('marketplace_ga4_id');
        $config->marketplace_ads_test_code     = $request->input('marketplace_ads_test_code');
        if (\Illuminate\Support\Facades\Schema::connection('system')->hasColumn('configurations', 'marketplace_tiktok_test_code')) {
            $config->marketplace_tiktok_test_code = $request->input('marketplace_tiktok_test_code');
        }

        // Verificación de dominio. Se acepta la etiqueta completa que copia la
        // plataforma (<meta name="..." content="CODIGO" />) o solo el código;
        // se guarda solo el código, con caracteres seguros para el <head>.
        foreach (['marketplace_fb_domain_verification', 'marketplace_google_site_verification', 'marketplace_tiktok_site_verification'] as $campo) {
            $config->{$campo} = self::verificationCode($request->input($campo));
        }

        if (\Illuminate\Support\Facades\Schema::connection('system')->hasColumn('configurations', 'marketplace_adsense_client')) {
            $config->marketplace_adsense_client = self::adsenseClient($request->input('marketplace_adsense_client'));
        }

        if ($request->hasFile('og_image')) {
            $file = $request->file('og_image');
            $filename = 'mp-og-' . time() . '.' . $file->getClientOriginalExtension();
            $file->storeAs('public/uploads/system', $filename);
            // Borramos el anterior para no dejar basura
            if ($config->marketplace_og_image) {
                @\Storage::delete('public/uploads/system/' . $config->marketplace_og_image);
            }
            $config->marketplace_og_image = $filename;
        }
        $config->save();

        // Historial: quién cambió píxeles, tokens (enmascarados), código de
        // prueba, verificaciones o el interruptor de medición.
        $auditDespues = [];
        foreach (array_keys(\App\Services\Marketplace\SettingsAudit::FIELDS) as $f) {
            $auditDespues[$f] = $config->{$f} ?? null;
        }
        \App\Services\Marketplace\SettingsAudit::recordChanges($auditAntes, $auditDespues, 'Desde el panel');

        \Cache::forget('system_config');

        // ── Invalidar caché de redes sociales automáticamente ─────────────
        // FB Graph: scrape=true fuerza a Facebook a re-fetchear la URL y
        // recachear los meta tags. WhatsApp usa la misma infra, así que
        // refresca también. Sin esto el SuperAdmin tendría que ir al
        // debugger de FB manualmente — feedback del usuario fue claro:
        // "no quiero hacer el procedimiento de ir a facebook".
        $invalidated = $this->invalidateSocialCache(url('/marketplace'));

        $msg = '✓ Configuración SEO actualizada.';
        if ($invalidated) {
            $msg .= ' Caché de WhatsApp/Facebook refrescado automáticamente. Probá compartir el link ahora.';
        } else {
            $msg .= ' (No pudimos refrescar el caché de FB automáticamente — usa el botón de abajo si la preview sigue saliendo vieja.)';
        }

        return redirect()->route('system.marketplace.seo')->with('mp_seo_message', $msg);
    }

    /**
     * Llama al Graph API de Facebook con scrape=true para forzar re-cacheo
     * del og:image y meta tags. No requiere autenticación (endpoint público).
     * WhatsApp usa la misma infraestructura — al refrescar FB se refresca
     * la preview de WhatsApp también.
     *
     * Si falla (timeout, network, FB cambió el endpoint), devolvemos false
     * para que el caller muestre el fallback manual. No tiramos exception.
     */
    // ── Portada de temporada del inicio ───────────────────────────────────────
    //
    // El banner de arriba del inicio de ebaemy.com/marketplace («Navidad en
    // casa → Ver Navidad»). Se guarda como JSON en configurations.marketplace_hero
    // y lo pinta partials/home-hero vía HomeShowcase::hero().

    public function hero()
    {
        $config = \App\Models\System\Configuration::firstCached();
        $hero   = \App\Services\Marketplace\HomeShowcase::heroConfig($config);
        $hasColumn = \Illuminate\Support\Facades\Schema::connection('system')->hasColumn('configurations', 'marketplace_hero');

        // Raíces y sus hijas directas, para elegir el destino y las fotos.
        $categories = \App\Models\System\MarketplaceCategory::query()->active()
            ->orderByRaw('COALESCE(parent_id, id), parent_id IS NOT NULL, sort_order')
            ->whereRaw("(parent_id IS NULL OR depth_path NOT LIKE '/%/%/')")
            ->get(['id', 'parent_id', 'name', 'full_slug', 'is_visible_in_marketplace']);

        $current = $categories->firstWhere('full_slug', $hero['category']);
        $preview = app(\App\Services\Marketplace\HomeShowcase::class)->hero();

        return view('system.marketplace.hero', compact('hero', 'categories', 'current', 'preview', 'hasColumn'));
    }

    public function heroUpdate(Request $request)
    {
        $data = $request->validate([
            'enabled'     => 'nullable|boolean',
            'title'       => 'required_if:enabled,1|nullable|string|max:80',
            'subtitle'    => 'nullable|string|max:160',
            'cta_text'    => 'nullable|string|max:40',
            'cta_type'    => 'required|in:category,url',
            'cta_url'     => ['nullable', 'required_if:cta_type,url', 'string', 'max:500', 'regex:#^(https?://|/)#i'],
            'category'    => 'nullable|string|max:191|exists:system.marketplace_categories,full_slug',
            'listing_ids' => ['nullable', 'string', 'max:200', 'regex:/^[\d,\s]*$/'],
            'starts_at'   => 'nullable|date_format:Y-m-d',
            'ends_at'     => 'nullable|date_format:Y-m-d|after_or_equal:starts_at',
        ], [
            'title.required_if'   => 'Con la portada activa hace falta un título.',
            'cta_url.required_if' => 'Si el botón lleva a una dirección, escríbela.',
            'cta_url.regex'       => 'La dirección debe empezar por https:// o por / (una ruta de ebaemy.com).',
            'listing_ids.regex'   => 'Los productos van como números separados por comas (ej. 120, 340).',
            'ends_at.after_or_equal' => 'La fecha de fin no puede ser anterior a la de inicio.',
        ]);

        if ($data['cta_type'] === 'category' && empty($data['category'])) {
            return back()->withInput()->withErrors(['category' => 'Elige la categoría a la que lleva el botón.']);
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,]+/', (string) ($data['listing_ids'] ?? '')) ?: []))));

        $config = \App\Models\System\Configuration::firstOrCreate(['id' => 1]);
        $config->marketplace_hero = [
            'enabled'     => $request->boolean('enabled'),
            'title'       => trim((string) ($data['title'] ?? '')),
            'subtitle'    => trim((string) ($data['subtitle'] ?? '')) ?: null,
            'cta_text'    => trim((string) ($data['cta_text'] ?? '')) ?: 'Ver más',
            'cta_type'    => $data['cta_type'],
            'cta_url'     => $data['cta_type'] === 'url' ? trim((string) $data['cta_url']) : null,
            'category'    => $data['category'] ?? null,
            'listing_ids' => array_slice($ids, 0, 2),
            'starts_at'   => ($data['starts_at'] ?? null) ?: null,
            'ends_at'     => ($data['ends_at'] ?? null) ?: null,
        ];
        $config->save();   // el modelo ya olvida 'system_config' al guardar

        return redirect()->route('system.marketplace.hero')
            ->with('mp_hero_message', '✓ Portada guardada. El inicio del marketplace la muestra ya (las fotos pueden tardar hasta 10 min en cambiar).');
    }

    /**
     * Expresión SQL que agrupa una columna de fecha en buckets según la
     * granularidad. WEEKDAY()=0 es lunes, así que restarlo lleva la fecha al
     * lunes de su semana (ISO). Para mes, el primero del mes.
     */
    private function bucketExprFor(string $col, string $gran): string
    {
        return match ($gran) {
            'week'  => "DATE(DATE_SUB($col, INTERVAL WEEKDAY($col) DAY))",
            'month' => "DATE_FORMAT($col, '%Y-%m-01')",
            default => "DATE($col)",
        };
    }

    /**
     * Construye una serie temporal CONTINUA (sin huecos) a partir de un mapa
     * de buckets [day => row]. Itera bucket a bucket entre $from y $to según la
     * granularidad, rellenando con 0 los buckets sin datos. Para 'day' limita a
     * los últimos 92 puntos para no saturar el gráfico.
     */
    private function bucketSeries($map, string $from, string $to, string $gran, array $keys = ['views']): \Illuminate\Support\Collection
    {
        $series = collect();
        $end    = \Carbon\Carbon::parse($to);
        $cursor = \Carbon\Carbon::parse($from);
        if ($gran === 'week')  $cursor->startOfWeek();   // lunes ISO
        if ($gran === 'month') $cursor->startOfMonth();
        if ($gran === 'day' && $cursor->diffInDays($end) + 1 > 92) {
            $cursor = (clone $end)->subDays(91);
        }
        $guard = 0;
        while ($cursor->lte($end) && $guard < 400) {
            $key = $cursor->toDateString();
            $row = ['day' => $key];
            foreach ($keys as $k) {
                $row[$k] = (int) ($map[$key]->{$k} ?? 0);
            }
            $series->push((object) $row);
            $gran === 'week' ? $cursor->addWeek()
                : ($gran === 'month' ? $cursor->addMonth() : $cursor->addDay());
            $guard++;
        }
        return $series;
    }

    private function invalidateSocialCache(string $url): bool
    {
        try {
            $token = config('services.facebook.app_token') ?: '';
            $endpoint = 'https://graph.facebook.com/';
            $params = ['id' => $url, 'scrape' => 'true'];
            if ($token) $params['access_token'] = $token;

            $response = \Illuminate\Support\Facades\Http::timeout(8)
                ->asForm()
                ->post($endpoint, $params);

            return $response->successful();
        } catch (\Throwable $e) {
            \Log::warning('[MarketplaceAdmin] FB scrape failed', [
                'url' => $url, 'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    // ── Listings ──────────────────────────────────────────────────────────────

    public function listings(Request $request)
    {
        $query = MarketplaceListing::query()
            ->orderByDesc('updated_at');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('tenant')) {
            $query->where('tenant_fqdn', 'like', '%' . $request->tenant . '%');
        }
        if ($request->filled('q')) {
            $query->where('title', 'like', '%' . $request->q . '%');
        }

        $listings = $query->paginate(\App\Support\PerPage::resolve(20))->withQueryString();
        $stats = [
            'total'    => MarketplaceListing::count(),
            'active'   => MarketplaceListing::where('status', 'active')->count(),
            'pending'  => MarketplaceListing::where('status', 'pending_review')->count(),
            'rejected' => MarketplaceListing::where('status', 'rejected')->count(),
            'leads'    => MarketplaceLead::count(),
        ];

        return view('system.marketplace.listings', compact('listings', 'stats'));
    }

    public function updateListingStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:active,paused,rejected,pending_review',
            'rejection_reason' => 'nullable|string|max:250',
        ]);

        $listing = MarketplaceListing::findOrFail($id);
        $listing->status = $request->status;
        $listing->is_active = $request->status === 'active';
        if ($request->status === 'rejected') {
            $listing->rejection_reason = $request->rejection_reason;
        } else {
            $listing->rejection_reason = null;
        }
        $listing->save();

        return back()->with('ok', "Listing actualizado: {$request->status}");
    }

    /**
     * Activa o desactiva el flag de "destacado" para un listing. Permite
     * configurar duración (en días) y score de orden entre destacados.
     *
     * Sin pasarela de pago todavía: el SuperAdmin decide a qué listings dar
     * realce. Cuando exista billing, esto será un upgrade pagado por el seller.
     */
    public function toggleListingFeatured(Request $request, $id)
    {
        $request->validate([
            'is_featured'   => 'required|boolean',
            'duration_days' => 'nullable|integer|min:1|max:365',
            'score'         => 'nullable|integer|min:0|max:1000',
        ]);

        $listing = MarketplaceListing::findOrFail($id);

        if ($request->boolean('is_featured')) {
            $listing->is_featured     = true;
            $listing->featured_score  = (int) ($request->input('score') ?? 100);
            $listing->featured_until  = $request->filled('duration_days')
                ? now()->addDays((int) $request->input('duration_days'))
                : null;
        } else {
            $listing->is_featured     = false;
            $listing->featured_until  = null;
            $listing->featured_score  = 0;
        }

        $listing->save();
        // La portada se arma con caché: que el destacado se vea ya.
        try { \App\Services\Marketplace\HomeShowcase::forget(); } catch (\Throwable $_) {}

        if (!$request->expectsJson() && !$request->ajax()) {
            return redirect()->back()->with('ok', $request->boolean('is_featured')
                ? "«{$listing->title}» destacado en portada." : "«{$listing->title}» ya no está destacado.");
        }

        return [
            'success'        => true,
            'message'        => $request->boolean('is_featured')
                ? 'Listing destacado en el marketplace.'
                : 'Listing retirado de destacados.',
            'is_featured'    => $listing->is_featured,
            'featured_until' => $listing->featured_until?->toIso8601String(),
            'featured_score' => $listing->featured_score,
        ];
    }

    /**
     * Toggle de tenant verificado — muestra badge "Tienda verificada" en la
     * vitrina pública del marketplace central. Actualiza el cache denormalizado
     * en todos los listings del cliente afectado.
     */
    public function toggleTenantVerified(Request $request, $clientId)
    {
        $request->validate([
            'is_verified' => 'required|boolean',
            'note'        => 'nullable|string|max:180',
        ]);

        $client = \App\Models\System\Client::findOrFail($clientId);
        $client->is_verified = (bool) $request->is_verified;
        $client->verified_at = $client->is_verified ? now() : null;
        $client->verified_note = $request->note;
        $client->save();

        // Propagar cache denormalizado a todos los listings del tenant
        MarketplaceListing::where('client_id', $client->id)
            ->update(['tenant_verified' => $client->is_verified]);

        return back()->with('ok', $client->is_verified
            ? "Tienda verificada: {$client->name}"
            : "Verificación removida: {$client->name}");
    }

    // ── Leads ─────────────────────────────────────────────────────────────────

    public function leads(Request $request)
    {
        $query = MarketplaceLead::with('listing')
            ->orderByDesc('created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('tenant')) {
            $query->where('tenant_fqdn', 'like', '%' . $request->tenant . '%');
        }

        $leads = $query->paginate(\App\Support\PerPage::resolve(20))->withQueryString();

        return view('system.marketplace.leads', compact('leads'));
    }

    public function retryLead($id, MarketplaceOrderDispatcher $dispatcher)
    {
        $lead = MarketplaceLead::findOrFail($id);
        if (!in_array($lead->status, ['failed', 'new'])) {
            return back()->with('error', 'Solo se reintentan leads fallidos o nuevos');
        }

        $ok = $dispatcher->dispatchLead($lead);
        return back()->with($ok ? 'ok' : 'error', $ok ? 'Lead reenviado al tenant' : 'No se pudo reenviar: ' . $lead->sync_error);
    }

    public function archiveLead($id)
    {
        $lead = MarketplaceLead::findOrFail($id);
        $lead->update(['status' => 'archived']);
        return back()->with('ok', 'Lead archivado');
    }

    // ── Reviews ───────────────────────────────────────────────────────────────

    public function reviews(Request $request)
    {
        $query = MarketplaceReview::with('listing:id,title,slug,tenant_fqdn')
            ->orderByDesc('created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('tenant')) {
            $tenantFqdn = $request->tenant;
            $query->whereHas('listing', fn($q) => $q->where('tenant_fqdn', 'like', '%'.$tenantFqdn.'%'));
        }

        $reviews = $query->paginate(\App\Support\PerPage::resolve(20))->withQueryString();
        $stats = [
            'pending'  => MarketplaceReview::where('status', 'pending')->count(),
            'approved' => MarketplaceReview::where('status', 'approved')->count(),
            'rejected' => MarketplaceReview::where('status', 'rejected')->count(),
        ];

        return view('system.marketplace.reviews', compact('reviews', 'stats'));
    }

    public function approveReview($id)
    {
        $review = MarketplaceReview::findOrFail($id);
        $review->update(['status' => 'approved', 'approved_at' => now(), 'rejection_reason' => null]);
        MarketplaceReview::recalculateListingStats($review->listing_id);
        return back()->with('ok', 'Review aprobada');
    }

    public function rejectReview(Request $request, $id)
    {
        $request->validate(['rejection_reason' => 'nullable|string|max:200']);
        $review = MarketplaceReview::findOrFail($id);
        $review->update([
            'status' => 'rejected',
            'approved_at' => null,
            'rejection_reason' => $request->rejection_reason,
        ]);
        MarketplaceReview::recalculateListingStats($review->listing_id);
        return back()->with('ok', 'Review rechazada');
    }

    /**
     * Export de leads a CSV respetando filtros activos. Stream para no cargar
     * todos los leads en memoria si crece la tabla.
     */
    public function exportLeads(Request $request)
    {
        $query = MarketplaceLead::query()->orderByDesc('created_at');
        if ($request->filled('status'))  $query->where('status', $request->status);
        if ($request->filled('tenant'))  $query->where('tenant_fqdn', 'like', '%' . $request->tenant . '%');

        $filename = 'marketplace-leads-' . now()->format('Ymd-His') . '.csv';

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            // BOM para que Excel abra UTF-8 correctamente
            fputs($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'Fecha', 'Tienda', 'Producto', 'SKU', 'Cliente',
                'Telefono', 'Email', 'Cantidad', 'Precio snapshot', 'Total',
                'Mensaje', 'Estado', 'Order externo', 'Error',
            ]);

            $query->chunk(500, function ($leads) use ($out) {
                foreach ($leads as $l) {
                    fputcsv($out, [
                        $l->created_at?->format('Y-m-d H:i'),
                        $l->tenant_fqdn,
                        $l->snapshot_title,
                        $l->remote_item_id,
                        $l->customer_name,
                        $l->customer_phone,
                        $l->customer_email,
                        $l->quantity,
                        $l->snapshot_price,
                        number_format($l->snapshot_price * $l->quantity, 2, '.', ''),
                        $l->message,
                        $l->status,
                        $l->tenant_order_external_id,
                        $l->sync_error,
                    ]);
                }
            });
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * «<meta name="x" content="ABC" />» o «ABC» → «ABC». null si no queda un
     * código válido: solo caracteres que no pueden romper el <head>.
     */
    /** «ca-pub-123…» a partir del ID suelto o del <script> que copia AdSense. */
    public static function adsenseClient(?string $raw): ?string
    {
        return preg_match('/ca-pub-(\d{10,20})/', (string) $raw, $m) ? 'ca-pub-' . $m[1] : null;
    }

    public static function verificationCode(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        if (preg_match('/content\s*=\s*["\']([^"\']+)["\']/i', $raw, $m)) {
            $raw = trim($m[1]);
        }

        return preg_match('/^[A-Za-z0-9_\-=.]{4,120}$/', $raw) ? $raw : null;
    }
}
