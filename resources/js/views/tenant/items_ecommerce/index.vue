<template>
    <div class="items_ecommerce">
        <div class="page-header pe-0">
            <h2>
                <a href="/items_ecommerce">
                    <svg
                        xmlns="http://www.w3.org/2000/svg"
                        style="margin-top: -5px;"
                        width="24"
                        height="24"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        class="icon icon-tabler icons-tabler-outline icon-tabler-shopping-cart"
                    >
                        <path stroke="none" d="M0 0h24v24H0z" fill="none" />
                        <path d="M6 19m-2 0a2 2 0 1 0 4 0a2 2 0 1 0 -4 0" />
                        <path d="M17 19m-2 0a2 2 0 1 0 4 0a2 2 0 1 0 -4 0" />
                        <path d="M17 17h-11v-14h-2" />
                        <path d="M6 5l14 1l-1 7h-13" />
                    </svg>
                </a>
            </h2>
            <ol class="breadcrumbs">
                <li class="active">
                    <span>Productos en tu tienda online</span>
                </li>
            </ol>
            <!-- Cuando itemsCount===0 mostramos el welcome card abajo con su
                 propio CTA grande "Crear mi primer producto". Ocultamos estos
                 botones del header para no duplicar acciones y dejarle al
                 seller una sola decisión clara. -->
            <div class="right-wrapper pull-right ie-toolbar" v-if="itemsCount !== 0">
                <!-- Ajustes de la tienda: un solo grupo, mismo estilo. -->
                <div class="ie-tb-group" role="group" aria-label="Ajustes de la tienda">
                    <button type="button" class="ie-tb-btn ie-shipping-btn"
                            title="Costos y plazos de envío, y cómo te pagan los compradores de ebaemy.com" @click="askShipping()">
                        <i class="fa fa-truck"></i><span>Envíos</span>
                    </button>
                    <button type="button" class="ie-tb-btn ie-returns-btn"
                            title="Tu política de cambios y devoluciones" @click="returnsDialogVisible = true">
                        <i class="fa fa-undo"></i><span>Cambios</span>
                    </button>
                    <button type="button" class="ie-tb-btn ie-ads-btn"
                            title="Pide a ebaemy que anuncie tus productos en Facebook e Instagram" @click="adsDialogVisible = true">
                        <i class="fa fa-bullhorn"></i><span>Publicidad</span><span v-if="showAdsNewBadge" class="ie-new-pill">Nuevo</span>
                    </button>
                </div>
                <!-- Marketplace: ver métricas y publicar todo. -->
                <div class="ie-tb-group" role="group" aria-label="Marketplace">
                    <a href="/marketplace-dashboard" class="ie-tb-btn" title="Ver métricas del marketplace">
                        <i class="fa fa-chart-line"></i><span>Dashboard</span>
                    </a>
                    <el-tooltip
                        content="Publica todos los productos de tu tienda online en ebaemy.com/marketplace"
                        placement="top"
                    >
                        <button
                            type="button"
                            class="ie-tb-btn ie-tb-btn--mp ie-publish-all"
                            :disabled="publishingAll"
                            @click.prevent="publishAllToMarketplace()"
                        >
                            <i class="fa" :class="publishingAll ? 'fa-spinner fa-spin' : 'fa-globe'"></i>
                            <span>{{ publishingAll ? 'Publicando…' : 'Publicar todos' }}</span>
                        </button>
                    </el-tooltip>
                </div>
                <button type="button" class="ie-tb-btn ie-tb-btn--primary" @click.prevent="clickCreate()">
                    <i class="fa fa-plus"></i><span>Nuevo</span>
                </button>
            </div>
        </div>
        <!-- ── Banner unificación catálogo (Opción A) ──
             Solo cuando ya hay productos. Sin productos, el welcome card de
             abajo es suficiente y este banner sería confuso ("publicados"
             cuando aún no hay nada). -->
        <div class="ie-strip" v-if="itemsCount !== 0">
            <span class="ie-strip__lead"
                  title="No se duplican: viven en el catálogo maestro. Precio, stock y datos de facturación se sincronizan solos.">
                <i class="fa fa-sync-alt"></i> Sincronizados con tu catálogo
            </span>
            <template v-if="mpStats.published > 0">
                <a href="/items_ecommerce?published_mp=1" class="ie-strip__stat ie-strip__stat--mp"
                   title="Ver solo los publicados en ebaemy.com/marketplace">
                    <b>{{ mpStats.published }}</b> en Marketplace
                </a>
                <span class="ie-strip__stat"><b>{{ mpStats.views }}</b> vistas</span>
                <span class="ie-strip__stat"><b>{{ mpStats.clicks }}</b> clics</span>
                <span class="ie-strip__stat"><b>{{ mpStats.leads_30d }}</b> pedidos (30 días)</span>
            </template>
            <span class="ie-strip__actions">
                <button type="button" class="ie-strip__link ie-info-banner__news" @click="$refs.tour && $refs.tour.start()">
                    ✨ Novedades
                </button>
                <a href="/items" class="ie-strip__link">Catálogo completo →</a>
            </span>
        </div>

        <!-- Guía de novedades: sale una vez por usuario (se guarda en su
             cuenta). Para una novedad futura en esta pantalla, cambiar la
             clave y los pasos. Ver components/FeatureTour.vue. -->
        <!-- Llegada desde el aviso del Inicio (?publicar=1): señala el botón de
             publicar todo. La guía general no arranca en ese caso, para no
             encimar dos recorridos. -->
        <feature-tour
            v-if="itemsCount !== 0"
            ref="tourPublicar"
            tour-key="publicar-marketplace-2026-10"
            :auto-start="false"
            :steps="tourPublicarSteps"
        ></feature-tour>
        <!-- Llegada desde el aviso «Muestra tus productos en video» (?video=1):
             señala el botón Editar del primer producto y dice dónde está la
             sección «Video del producto». Solo arranca al venir del aviso. -->
        <feature-tour
            v-if="itemsCount !== 0"
            ref="tourVideo"
            tour-key="video-producto-2026-12"
            :auto-start="false"
            :steps="tourVideoSteps"
        ></feature-tour>
        <!-- Publicidad (2026-10): un globo sobre el botón, una vez por usuario.
             Si también toca la guía general, espera su turno (FeatureTour). -->
        <!-- Cómo te pagan (2026-11): el comprador del marketplace te paga a ti;
             la tienda pone Yape/Plin/cuenta dentro del diálogo de Envíos. -->
        <!-- Descripción del producto (2026-12): aviso y borrador con IA dentro
             de la ficha. Solo si la tienda tiene productos sin texto. -->
        <feature-tour
            v-if="itemsCount !== 0 && mpStats.no_description > 0 && !fromInvite && !fromShippingInvite && !fromReturnsInvite && !fromAdsInvite && !fromVideoInvite"
            tour-key="descripcion-producto-2026-12"
            :delay="900"
            :steps="tourDescripcionSteps"
        ></feature-tour>
        <feature-tour
            v-if="itemsCount !== 0 && !fromInvite && !fromShippingInvite && !fromReturnsInvite && !fromAdsInvite && !fromVideoInvite"
            tour-key="pagos-tienda-2026-11"
            :delay="1200"
            :steps="tourPagosSteps"
        ></feature-tour>
        <feature-tour
            v-if="itemsCount !== 0 && !fromInvite && !fromShippingInvite && !fromReturnsInvite && !fromAdsInvite && !fromVideoInvite"
            tour-key="publicidad-2026-10"
            :delay="1500"
            :steps="tourAdsSteps"
        ></feature-tour>
        <feature-tour
            v-if="itemsCount !== 0 && !fromInvite && !fromShippingInvite && !fromReturnsInvite && !fromAdsInvite && !fromVideoInvite"
            ref="tour"
            tour-key="tienda-productos-2026-10-v2"
            :steps="tourSteps"
        ></feature-tour>

        <!-- ── Welcome / Empty state: solo cuando no hay productos ── -->
        <div v-if="itemsCount === 0" class="ie-welcome-card">
            <div class="ie-welcome-card__icon">🛍️</div>
            <h3 class="ie-welcome-card__title">¡Empieza a vender!</h3>
            <p class="ie-welcome-card__lead">
                Aún no tienes productos en tu tienda. Crea el primero y aparecerá en
                <strong>{{ tenantSubdomain }}.ebaemy.com</strong> en segundos.
            </p>
            <div class="ie-welcome-card__cta">
                <button type="button" class="btn btn-primary btn-lg" @click="clickCreate()">
                    <i class="fa fa-plus-circle"></i> Crear mi primer producto
                </button>
            </div>
            <div class="ie-welcome-card__tips">
                <div class="ie-welcome-card__tip">
                    <span class="ie-welcome-card__tip-icon">📷</span>
                    <span><strong>Fotos claras</strong> aumentan la conversión 3×</span>
                </div>
                <div class="ie-welcome-card__tip">
                    <span class="ie-welcome-card__tip-icon">🏷️</span>
                    <span><strong>Categoría correcta</strong> para que aparezca en marketplace</span>
                </div>
                <div class="ie-welcome-card__tip">
                    <span class="ie-welcome-card__tip-icon">💰</span>
                    <span><strong>Precio realista</strong> + describe los detalles</span>
                </div>
            </div>
        </div>

        <!-- ── Alerta: publicados en marketplace pero OCULTOS por no tener foto ──
             El marketplace filtra los listings sin ninguna imagen (ni del
             producto ni de sus variantes) porque la card sale vacia y no
             vende. Aqui el seller se entera y puede arreglarlo de un clic. -->
        <!-- Pedidos en línea sin atender («Por confirmar»). Es lo más urgente
             de la pantalla: va antes que cualquier otro aviso. -->
        <div v-if="pendingOrders.count > 0" class="mp-orders-card">
            <div class="mp-orders-head">
                <span class="mp-orders-icon">🛎️</span>
                <span class="mp-orders-text">
                    <strong>{{ pendingOrders.count }}</strong>
                    {{ pendingOrders.count === 1 ? 'pedido sin atender' : 'pedidos sin atender' }}
                    <template v-if="pendingOrders.oldest_days >= 1">
                        · el más antiguo lleva <strong>{{ pendingOrders.oldest_days }}</strong>
                        {{ pendingOrders.oldest_days === 1 ? 'día' : 'días' }} esperando
                    </template>
                </span>
                <a href="/orders?chip=por_confirmar" class="mp-orders-cta">Atender pedidos →</a>
            </div>
            <div class="mp-orders-list">
                <a v-for="o in pendingOrders.orders" :key="o.id" href="/orders?chip=por_confirmar" class="mp-orders-chip"
                   :title="o.channel + ' · hace ' + o.days + (o.days === 1 ? ' día' : ' días')">
                    {{ o.customer }} <small>S/ {{ o.total.toFixed(2) }} · {{ o.days === 0 ? 'hoy' : (o.days === 1 ? 'ayer' : 'hace ' + o.days + ' días') }}</small>
                </a>
                <span v-if="pendingOrders.count > pendingOrders.orders.length" class="mp-orders-more">
                    y {{ pendingOrders.count - pendingOrders.orders.length }} más…
                </span>
            </div>
            <div class="mp-orders-hint">
                Confirma el pedido o anúlalo si no tienes stock: el comprador está esperando tu respuesta y el stock sigue reservado.
            </div>
        </div>
        <div v-if="mpStats.no_image > 0" class="mp-noimg-card">
            <div class="mp-noimg-head">
                <span class="mp-noimg-icon">⚠️</span>
                <span>
                    <strong>{{ mpStats.no_image }}</strong>
                    {{ mpStats.no_image === 1 ? 'producto no se está mostrando' : 'productos no se están mostrando' }}
                    en <strong>ebaemy.com/marketplace</strong> porque no
                    {{ mpStats.no_image === 1 ? 'tiene' : 'tienen' }} imagen.
                </span>
            </div>
            <div class="mp-noimg-list">
                <button v-for="it in mpStats.no_image_items"
                        :key="it.id"
                        type="button"
                        class="mp-noimg-chip"
                        @click.prevent="clickCreate(it.remote_item_id)">
                    {{ it.title }}
                    <small v-if="it.has_variants">(variantes)</small>
                </button>
                <span v-if="mpStats.no_image > mpStats.no_image_items.length" class="mp-noimg-more">
                    y {{ mpStats.no_image - mpStats.no_image_items.length }} más…
                </span>
            </div>
            <div class="mp-noimg-hint">
                Sube una foto al producto (o a una de sus variantes) y volverá a aparecer en el siguiente sync.
            </div>
        </div>

        <!-- Tabla principal: oculta cuando itemsCount===0 (mostramos el
             welcome card en su lugar). Apenas haya >=1 producto, esto
             aparece y el welcome card desaparece. -->
        <div class="card tab-content-default row-new mb-0" v-show="itemsCount !== 0">
            <!-- <div class="card-header bg-info">
        <h3 class="my-0">Listado de productos Tienda Virtual</h3>
      </div> -->
            <div class="card-body">
                <data-table :resource="resource" :ecommerce="ecommerce" :sort-field="sortField" :sort-direction="sortDirection" :showChannelFilter="true" toolbar @sort-change="handleSortChange">
                    <tr slot="heading" width="100%" slot-scope="{ sort }">
                        <!-- <th>#</th> -->
                        <th>Cód. Interno</th>
                        <th>Unidad</th>
                        <th class="text-center">Imagen</th>
                        <th>
                            <a href="#" @click.prevent="sort('description')" style="color: inherit; text-decoration: none;">
                                Nombre 
                                <i class="fas" :class="{
                                    'fa-sort-up': sortField === 'description' && sortDirection === 'asc',
                                    'fa-sort-down': sortField === 'description' && sortDirection === 'desc',
                                    'fa-sort': sortField !== 'description' || 
                                              (sortField === 'description' && sortDirection === 'default')
                                }"></i>
                            </a>
                        </th>
                        <th class="text-end">Precio</th>
                        <th class="text-end">Precio oferta</th>
                        <th class="text-end">
                            Stock General
                            <span v-if="showNewBadge" class="ie-new-pill" title="Ahora puedes ajustar el stock desde aquí">Nuevo</span>
                        </th>
                        <th class="text-center">Tags</th>

                        <th class="text-center">En tienda</th>
                        <th class="text-center" style="min-width:90px">
                            Marketplace
                            <el-tooltip content="Publicar este producto en ebaemy.com/marketplace" placement="top">
                                <i class="el-icon-info text-info" style="cursor:help;margin-left:2px"></i>
                            </el-tooltip>
                        </th>
                        <th v-if="mpStats.has_saga" class="text-center" style="min-width:90px">
                            Saga Falabella
                            <el-tooltip content="Publicar este producto en Saga Falabella con un clic" placement="top">
                                <i class="el-icon-info text-info" style="cursor:help;margin-left:2px"></i>
                            </el-tooltip>
                        </th>
                        <th class="text-end">Acciones</th>
                    </tr>
                    <tr></tr>
                    <template slot-scope="{ index, row }">
                    <tr :class="{ 'ie-row--open': isOpen(row) }">
                        <!-- <td>{{ index }}</td> -->
                        <td>{{ row.internal_id }}</td>
                        <td>{{ row.unit_type_id }}</td>
                        <td class="text-center">
                            <a @click="viewImages(row)" href="#">
                                <img
                                    :src="row.image_url_small"
                                    tyle="object-fit: contain;"
                                    alt
                                    width="32px"
                                    height="32px"
                                />
                            </a>
                            <!--<img :src="row.image_url_medium"  width="40" height="40" class="img-thumbail img-custom" /> -->
                        </td>
                        <td>
                            <button
                                v-if="row.has_variants"
                                type="button"
                                class="ie-var-toggle"
                                :aria-expanded="isOpen(row) ? 'true' : 'false'"
                                :title="isOpen(row) ? 'Ocultar variantes' : 'Ver variantes'"
                                @click="toggleVariants(row)"
                            >
                                <i :class="isOpen(row) ? 'el-icon-arrow-down' : 'el-icon-arrow-right'"></i>
                            </button>
                            {{ row.description }}
                            <!-- Sello «ficha incompleta»: solo aparece si falta algo que
                                 impide venderse en línea (foto, descripción, categoría MP).
                                 Al tocarlo abre el producto. -->
                            <span v-if="row.ficha_faltan && row.ficha_faltan.length" class="fi-badges">
                                <a v-for="f in row.ficha_faltan" :key="f" href="#" class="fi-badge"
                                   :title="fichaFaltaTitulo(f)"
                                   @click.prevent="clickCreate(row.id)">{{ fichaFaltaTexto(f) }}</a>
                            </span>
                            <div v-if="row.has_variants">
                                <span class="ie-var-badge" @click="toggleVariants(row)">{{ variantsLabel(row) }}</span>
                            </div>
                            <!-- Estado en Saga Falabella -->
                            <template v-if="row.saga_status">
                                <span v-if="row.saga_status === 'error' || row.saga_qc === 'rejected'" class="ie-saga ie-saga--err" title="Saga Falabella: error / rechazado">🔴 Saga</span>
                                <span v-else-if="row.saga_status === 'pending' || row.saga_qc === 'queued' || row.saga_qc === 'processing'" class="ie-saga ie-saga--pend" title="Saga Falabella: pendiente / en revisión">🟡 Saga</span>
                                <span v-else-if="row.saga_status === 'synced'" class="ie-saga ie-saga--ok" title="En Saga Falabella">🟢 Saga</span>
                            </template>
                        </td>
                        <!-- Precio (normal) -->
                        <td class="text-end" style="white-space:nowrap">S/ {{ regularOf(row) }}</td>
                        <!-- Precio oferta: texto + tooltip (estado + duración) + lápiz -->
                        <td class="text-end" style="min-width:120px">
                            <div style="display:flex;align-items:center;justify-content:flex-end;gap:6px">
                                <el-tooltip placement="top" :disabled="!offerOf(row)" effect="dark">
                                    <div slot="content">
                                        <div><strong>El precio de oferta está {{ offerStatus(row) }}</strong></div>
                                        <div>Desde: {{ fmtDate(row.compare_at_from) }}</div>
                                        <div>Hasta: {{ fmtDate(row.compare_at_until) }}</div>
                                    </div>
                                    <span v-if="offerOf(row)" style="color:#e53e3e;font-weight:700;cursor:help">S/ {{ offerOf(row) }}</span>
                                    <span v-else style="color:#9ca3af">—</span>
                                </el-tooltip>
                                <el-button type="text" icon="el-icon-edit" @click="openOfferDialog(row)"
                                           title="Editar precio"
                                           style="padding:0;font-size:17px;color:#409eff"></el-button>
                            </div>
                        </td>
                        <td class="text-end" style="min-width:90px">
                            <div style="display:flex;align-items:center;justify-content:flex-end;gap:6px">
                                <span :class="{ 'text-danger': stock(row.warehouses) <= 0 }">
                                    {{ stock(row.warehouses) }}
                                </span>
                                <el-button type="text" icon="el-icon-edit" class="ie-stock-edit" @click="openStockDialog(row)"
                                           title="Ajustar stock"
                                           style="padding:0;font-size:17px;color:#409eff"></el-button>
                            </div>
                        </td>
                        <td class="text-center">
                            <el-tag
                                style="margin:1px"
                                v-for="tag in row.tags"
                                :key="tag.id"
                                >{{ tag.tag ? (tag.tag.name) : '' }}</el-tag
                            >
                        </td>
                        <td class="text-center">
                            <el-checkbox
                                size="medium"
                                @change="visibleStore($event, row.id)"
                                v-model="row.apply_store"
                            ></el-checkbox>
                        </td>
                        <td class="text-center">
                            <el-switch
                                v-model="row.marketplace_publishable"
                                active-color="#8b5cf6"
                                @change="toggleMarketplace($event, row.id, row)"
                            ></el-switch>
                        </td>
                        <td v-if="mpStats.has_saga" class="text-center">
                            <el-switch
                                v-model="row.saga_enabled"
                                active-color="#e30613"
                                :loading="sagaLoading === row.id"
                                @change="toggleSaga($event, row)"
                            ></el-switch>
                        </td>
                        <td class="text-end">
                            <div class="d-inline-flex align-items-center" style="gap:6px">
                                <!-- Acción principal: Editar -->
                                <button
                                    type="button"
                                    class="btn waves-effect waves-light btn-xs btn-info ie-row-edit"
                                    @click.prevent="clickCreate(row.id)"
                                >
                                    Editar
                                </button>

                                <!-- Acciones secundarias en menú "⋮" -->
                                <el-dropdown trigger="click" @command="onRowActionCommand($event, row)">
                                    <button
                                        type="button"
                                        class="btn waves-effect waves-light btn-xs"
                                        style="background:#f3f4f6;border:1px solid #d1d5db;color:#374151;padding:0 8px;line-height:1"
                                    >
                                        <i class="el-icon-more" style="font-size:16px;font-weight:700"></i>
                                    </button>
                                    <el-dropdown-menu slot="dropdown">
                                        <el-dropdown-item command="erp">
                                            <i class="el-icon-document"></i> Ficha ERP completa
                                        </el-dropdown-item>
                                        <el-dropdown-item v-if="row.apply_store && row.slug" command="store">
                                            🛍️ Ver en mi tienda
                                        </el-dropdown-item>
                                        <el-dropdown-item v-if="row.marketplace_publishable && row.mp_status === 'active'" command="marketplace">
                                            🌐 Ver en ebaemy.com/marketplace
                                        </el-dropdown-item>
                                        <!-- Retirar: la salida real para un producto ya vendido,
                                             que por histórico no se puede eliminar. -->
                                        <el-dropdown-item v-if="row.active" divided command="retire">
                                            <i class="el-icon-remove-outline"></i> Retirar del sistema
                                        </el-dropdown-item>
                                        <el-dropdown-item v-else divided command="restore">
                                            <i class="el-icon-refresh-left"></i> Reactivar producto
                                        </el-dropdown-item>
                                        <el-dropdown-item command="delete">
                                            <span style="color:#dc2626"><i class="el-icon-delete"></i> Eliminar</span>
                                        </el-dropdown-item>
                                    </el-dropdown-menu>
                                </el-dropdown>
                            </div>
                        </td>
                    </tr>
                    <!-- Variantes del producto: no son productos aparte, viven
                         dentro de este y se cargan al desplegar la flecha. Cada
                         variante ocupa su fila alineada con las columnas del
                         padre: código bajo el código, foto bajo la foto, precios
                         y stock en su columna. -->
                    <template v-if="row.has_variants && isOpen(row)">
                        <tr v-if="variantsLoading[row.id]" class="ie-vrow ie-vrow--msg">
                            <td colspan="100"><i class="el-icon-loading"></i> Cargando variantes…</td>
                        </tr>
                        <tr v-else-if="!(variantsOf[row.id] || []).length" class="ie-vrow ie-vrow--msg">
                            <td colspan="100">Sin variantes activas.</td>
                        </tr>
                        <template v-else>
                        <tr
                            v-for="(v, vi) in variantsOf[row.id]"
                            :key="'v' + v.id"
                            class="ie-vrow"
                            :class="{ 'ie-vrow--last': vi === variantsOf[row.id].length - 1 }"
                        >
                            <!-- Cód. Interno: SKU propio o subcódigo sugerido -->
                            <td class="ie-vrow__code">
                                <span v-if="v.sku">{{ v.sku }}</span>
                                <el-tooltip v-else placement="top" content="Sin SKU propio: código sugerido a partir del producto (no está guardado)">
                                    <span class="ie-vrow__auto">{{ subCode(row, vi) }}</span>
                                </el-tooltip>
                            </td>
                            <!-- Unidad -->
                            <td class="ie-vrow__muted">{{ row.unit_type_id }}</td>
                            <!-- Imagen: la de la variante, bajo la del producto -->
                            <td class="text-center">
                                <img
                                    v-if="v.image_url"
                                    :src="v.image_url"
                                    alt=""
                                    width="28"
                                    height="28"
                                    loading="lazy"
                                    class="ie-vrow__img"
                                />
                                <span v-else class="ie-vrow__muted" title="Sin foto propia: usa la del producto">—</span>
                            </td>
                            <!-- Nombre de la variante -->
                            <td class="ie-vrow__name">
                                <span class="ie-vrow__branch">└</span><span class="ie-vrow__tag">Variante</span>
                                <i
                                    v-for="ov in colorValues(v)"
                                    :key="ov.id"
                                    class="ie-var__dot"
                                    :style="{ background: ov.color_hex }"
                                ></i>
                                {{ v.display_name || ('Variante #' + v.id) }}
                            </td>
                            <!-- Precio -->
                            <td class="text-end" style="white-space:nowrap">
                                S/ {{ variantRegular(v, row) }}
                                <small v-if="v.sale_unit_price === null" class="ie-vrow__muted" title="Hereda el precio del producto">(hereda)</small>
                            </td>
                            <!-- Precio oferta: lápiz para el precio de ESTA variante,
                                 igual que el del producto -->
                            <td class="text-end" style="min-width:120px">
                                <div style="display:flex;align-items:center;justify-content:flex-end;gap:6px">
                                    <el-tooltip v-if="variantOffer(v, row)" placement="top" effect="dark">
                                        <div slot="content">
                                            <div><strong>La oferta está {{ variantOfferStatus(v) }}</strong></div>
                                            <div v-if="v.offer.source === 'parent'">Heredada del producto (la variante no tiene precio propio)</div>
                                            <div>Desde: {{ fmtDate(v.offer.from) }}</div>
                                            <div>Hasta: {{ fmtDate(v.offer.until) }}</div>
                                        </div>
                                        <span class="ie-voffer" :class="'ie-voffer--' + v.offer.status">
                                            S/ {{ variantOffer(v, row) }}
                                            <small v-if="v.offer.status !== 'active'" class="ie-voffer__st">{{ variantOfferStatus(v) }}</small>
                                            <small v-else-if="v.offer.source === 'parent'" class="ie-voffer__st">del producto</small>
                                        </span>
                                    </el-tooltip>
                                    <span v-else style="color:#9ca3af">—</span>
                                    <el-button type="text" icon="el-icon-edit" @click="openVariantPriceDialog(row, v)"
                                               title="Editar precio de la variante"
                                               style="padding:0;font-size:17px;color:#409eff"></el-button>
                                </div>
                            </td>
                            <!-- Stock: lápiz para el stock de ESTA variante -->
                            <td class="text-end" style="min-width:90px">
                                <div style="display:flex;align-items:center;justify-content:flex-end;gap:6px">
                                    <span :class="{ 'text-danger': Number(v.stock) <= 0 }">{{ fmtQty(v.stock) }}</span>
                                    <el-button type="text" icon="el-icon-edit" @click="openStockDialog(row, v)"
                                               title="Ajustar stock de la variante"
                                               style="padding:0;font-size:17px;color:#409eff"></el-button>
                                </div>
                            </td>
                            <!-- Tags, Visible, Marketplace, Saga y Acciones: son del producto -->
                            <td></td>
                            <td></td>
                            <td></td>
                            <td v-if="mpStats.has_saga"></td>
                            <td></td>
                        </tr>
                        </template>
                    </template>
                    </template>
                </data-table>
            </div>

            <items-form
                :showDialog.sync="showDialog"
                :recordId="recordId"
                @marketplace-blocked="onFormMarketplaceBlocked"
            ></items-form>

            <!-- <items-import :showDialog.sync="showImportDialog"></items-import> -->

            <warehouses-detail
                :showDialog.sync="showWarehousesDetail"
                :warehouses="warehousesDetail"
            ></warehouses-detail>

            <!-- <images-record :showDialog.sync="showImageDetail" :recordImages="recordImages"></images-record> -->

            <el-dialog
                :visible.sync="showImageDetail"
                title="Imagenes de Producto"
                width="50%"
                append-to-body
                top="7vh"
            >
                <div class="row d-flex align-items-end justify-content-end">
                    <div class="col-md-3">
                        <h4>Thumbs</h4>
                        <img
                            class="img-thumbnail"
                            :src="recordImages.image_url_small"
                            alt
                            width="128"
                        />
                    </div>
                    <div class="col-md-4">
                        <h4>Para productos de Venta</h4>
                        <img
                            class="img-thumbnail"
                            :src="recordImages.image_url_medium"
                            alt
                            width="256"
                        />
                    </div>
                    <div class="col-md-4">
                        <h4>Para Tienda</h4>
                        <img
                            class="img-thumbnail"
                            :src="recordImages.image_url"
                            alt
                            width="512"
                        />
                    </div>
                </div>
                <div class="row text-end pt-2">
                    <div class="col align-self-end">
                        <el-button
                            type="primary"
                            @click="showImageDetail = false"
                            >Cerrar</el-button
                        >
                    </div>
                </div>
            </el-dialog>

            <!-- Popup: política de envío de la tienda (obligatoria para el marketplace) -->
            <store-shipping-settings
                :visible.sync="shippingDialogVisible"
                :reason="shippingReason"
                @saved="onShippingSaved"
            ></store-shipping-settings>

            <!-- Popup: política de cambios y devoluciones (datos → texto publicado) -->
            <store-returns-settings :visible.sync="returnsDialogVisible"></store-returns-settings>

            <!-- Popup: pedir a ebaemy una campaña de publicidad -->
            <ad-request-settings :visible.sync="adsDialogVisible"></ad-request-settings>

            <!-- Popup: ajustar stock (mismo servicio que la pestaña de variantes) -->
            <stock-adjust
                :visible.sync="stockDialogVisible"
                :item-id="stockItemId"
                :variant-id="stockVariantId"
                @saved="onStockSaved"
            ></stock-adjust>

            <!-- Popup: editar precio oferta + duración (estilo Saga) -->
            <el-dialog :title="offerForm._variant ? 'Precio de la variante' : 'Editar precio'" :visible.sync="offerDialogVisible" width="380px" append-to-body>
                <template v-if="offerForm._variant">
                    <p class="ie-offer-variant">
                        <span class="ie-vrow__tag">Variante</span>{{ offerForm._variant.display_name }}
                    </p>
                    <el-checkbox v-model="offerForm.inherit" style="margin-bottom:10px">
                        Usar el precio del producto (S/ {{ offerForm.parentPrice }})
                    </el-checkbox>
                </template>
                <div class="form-group" :class="{ 'ie-offer-off': offerForm.inherit }">
                    <label class="control-label">Precio normal</label>
                    <el-input v-model.number="offerForm.regular" type="number" min="0" step="0.01" placeholder="Ej. 200"></el-input>
                </div>
                <div class="form-group" :class="{ 'ie-offer-off': offerForm.inherit }">
                    <label class="control-label">Precio de venta (oferta)</label>
                    <el-input v-model.number="offerForm.offer" type="number" min="0" step="0.01" placeholder="Ej. 109"></el-input>
                    <small class="text-muted">Debe ser menor al normal. Deja vacío para quitar la oferta.</small>
                </div>
                <div class="form-group" :class="{ 'ie-offer-off': offerForm.inherit }">
                    <label class="control-label">Duración oferta</label>
                    <el-date-picker v-model="offerForm.dateRange" type="daterange" value-format="yyyy-MM-dd"
                                    format="dd/MM/yyyy" range-separator="→"
                                    start-placeholder="Desde" end-placeholder="Hasta" style="width:100%"></el-date-picker>
                </div>
                <span slot="footer">
                    <el-button @click="offerDialogVisible=false">Cancelar</el-button>
                    <el-button type="primary" @click="saveOffer">Guardar</el-button>
                </span>
            </el-dialog>
        </div>
    </div>
</template>
<style>
@media only screen and (max-width: 485px) {
    .filter-container {
        margin-top: 0px;
        & .btn-filter-content,
        .btn-container-mobile {
            display: flex;
            align-items: center;
            justify-content: start;
        }
    }
}

/* ── Alerta productos sin imagen (ocultos en marketplace) ───────────── */
/* ── Pedidos sin atender ── */
.mp-orders-card { background:#fff1f2; border:1px solid #fecdd3; border-left:4px solid #e11d48; border-radius:10px; padding:10px 14px; margin:0 0 10px; }
.mp-orders-head { display:flex; align-items:center; gap:8px; flex-wrap:wrap; font-size:13px; color:#881337; line-height:1.4; }
.mp-orders-icon { flex:0 0 auto; }
.mp-orders-text { flex:1; min-width:200px; }
.mp-orders-cta { font-size:12.5px; font-weight:600; color:#fff; background:#e11d48; border-radius:6px; padding:5px 11px; text-decoration:none; white-space:nowrap; }
.mp-orders-cta:hover { background:#be123c; color:#fff; text-decoration:none; }
.mp-orders-list { display:flex; flex-wrap:wrap; gap:6px; margin-top:8px; }
.mp-orders-chip { background:#fff; border:1px solid #fda4af; color:#9f1239; border-radius:999px; padding:2px 10px; font-size:11.5px; text-decoration:none; max-width:100%; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.mp-orders-chip:hover { background:#ffe4e6; text-decoration:none; }
.mp-orders-chip small { color:#be123c; }
.mp-orders-more { font-size:11.5px; color:#9f1239; align-self:center; }
.mp-orders-hint { margin-top:7px; font-size:11.5px; color:#9f1239; }
.mp-noimg-card {
    background:#fffbeb;
    border:1px solid #fde68a;
    border-left:4px solid #f59e0b;
    border-radius:10px;
    padding:10px 14px;
    margin:0 0 10px;
}
.mp-noimg-head { display:flex; align-items:flex-start; gap:8px; font-size:13px; color:#78350f; line-height:1.4; }
.mp-noimg-icon { flex:0 0 auto; }
.mp-noimg-list { display:flex; flex-wrap:wrap; gap:6px; margin-top:8px; }
.mp-noimg-chip {
    background:#fff; border:1px solid #fcd34d; color:#92400e;
    border-radius:999px; padding:2px 10px; font-size:11.5px; cursor:pointer;
    max-width:100%; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;
}
.mp-noimg-chip:hover { background:#fef3c7; }
.mp-noimg-chip small { color:#b45309; }
.mp-noimg-more { font-size:11.5px; color:#92400e; align-self:center; }
.mp-noimg-hint { margin-top:7px; font-size:11.5px; color:#a16207; }

/* ── Marketplace stats card ─────────────────────────────────────────── */
.mp-stats-card {
    background: linear-gradient(135deg,#faf5ff 0%,#f3e8ff 100%);
    border: 1px solid #e9d5ff;
    border-radius: 10px;
    padding: 8px 14px;
    margin: 0 0 10px;
}
.mp-stats-head { display:flex; align-items:center; justify-content:space-between; margin-bottom:6px; }
.mp-stats-title { font-size:13px; color:#6b21a8; }
.mp-stats-link  { font-size:12px; color:#7e22ce; text-decoration:none; }
.mp-stats-link:hover { text-decoration:underline; }
/* Compacto: tira horizontal de mini-stats en vez de 4 tarjetas grandes. */
.mp-stats-grid { display:flex; flex-wrap:wrap; gap:6px 20px; }
.mp-stat { background:transparent; border:0; padding:0; display:flex; align-items:baseline; gap:6px; }
.mp-stat__n { font-size:15px; font-weight:700; color:#111827; }
.mp-stat__l { font-size:11px; color:#6b7280; margin-top:0; text-transform:none; letter-spacing:0; }
.mp-stat--hl .mp-stat__n { color:#7e22ce; }
.mp-stats-top { margin-top:6px; font-size:11.5px; color:#64748b; display:flex; gap:10px; flex-wrap:wrap; }
/* Chip de estado en Saga Falabella (celda Nombre) */
.ie-saga { display:inline-block; margin-left:6px; padding:1px 7px; border-radius:999px; font-size:10.5px; font-weight:600; vertical-align:middle; white-space:nowrap; }
.ie-saga--ok   { background:#dcfce7; color:#166534; }
.ie-saga--pend { background:#fef3c7; color:#92400e; }
.ie-saga--err  { background:#fee2e2; color:#991b1b; }
.mp-stats-top__label { font-weight:600; }
.mp-stats-top__item small { color:#9ca3af; }
@media (max-width:680px) {
    .mp-stats-grid { grid-template-columns:repeat(2,1fr); }
}
</style>
<script>
import ItemsForm from "./form.vue";
import WarehousesDetail from "./partials/warehouses.vue";
import StockAdjust from "./partials/stock_adjust.vue";
import StoreShippingSettings from "../../../components/StoreShippingSettings.vue";
import StoreReturnsSettings from "../../../components/StoreReturnsSettings.vue";
import AdRequestSettings from "../../../components/AdRequestSettings.vue";
import FeatureTour from "../../../components/FeatureTour.vue";

// Hasta cuándo se marca «Nuevo» en la cabecera de Stock General.
const NOVEDAD_STOCK_HASTA = new Date('2026-11-30T23:59:59');
const NOVEDAD_PUBLICIDAD_HASTA = new Date('2026-12-07T23:59:59');
// import ItemsImport from './import.vue'
import DataTable from "../../../components/DataTable.vue";
import { deletable } from "../../../mixins/deletable";
import { itemRemoval } from "../../../mixins/itemRemoval";

export default {
    props: [], //'typeUser'
    mixins: [deletable, itemRemoval],
    components: { ItemsForm, DataTable, WarehousesDetail, StockAdjust, FeatureTour, StoreShippingSettings, StoreReturnsSettings, AdRequestSettings }, //ItemsImport
    data() {
        return {
            showDialog: false,
            offerDialogVisible: false,
            stockDialogVisible: false,
            stockItemId: null,
            stockRow: null,
            stockVariantId: null,
            shippingDialogVisible: false,
            shippingReason: '',
            shippingThen: null,
            returnsDialogVisible: false,
            adsDialogVisible: new URLSearchParams(window.location.search).get('publicidad') === '1',
            fromAdsInvite: new URLSearchParams(window.location.search).get('publicidad') === '1',
            fromVideoInvite: new URLSearchParams(window.location.search).get('video') === '1',
            tourVideoSteps: [{
                target: '.ie-row-edit',
                title: 'Toca Editar en el producto',
                body: 'Dentro de la ficha, baja hasta «Video del producto». Ahí pegas el enlace de tu video de TikTok, YouTube o Instagram (Compartir › Copiar enlace), tocas Vista previa y luego Enviar a aprobación.',
            }],
            showAdsNewBadge: new Date() <= NOVEDAD_PUBLICIDAD_HASTA,
            tourDescripcionSteps: [{
                target: '.ie-row-edit',
                title: 'Dale texto a tus productos',
                body: 'Tienes productos publicados sin descripción, y Google casi nunca los muestra. Toca Editar: bajo «Descripción del producto» verás un aviso y el botón «Redactar un borrador por mí», que propone el texto con el nombre, la categoría y los atributos. Revísalo, úsalo y guarda. En Productos, el chip «Sin descripción» te los lista todos.',
            }],
            tourPagosSteps: [{
                target: '.ie-shipping-btn',
                title: 'Di cómo te pagan',
                body: 'En ebaemy.com el comprador te paga directamente a ti. Entra en Envíos y marca Yape, Plin, transferencia o pago al recibir: se lo mostramos al confirmar su pedido, con tu número y titular, para que no tengas que explicarlo por WhatsApp.',
            }],
            tourAdsSteps: [{
                target: '.ie-ads-btn',
                title: 'Pide publicidad desde aquí',
                body: 'Toca Publicidad para que ebaemy anuncie tus productos en Facebook e Instagram. Tú eliges qué anunciar, el presupuesto y los días; te escribimos por WhatsApp para coordinar.',
            }],
            fromReturnsInvite: new URLSearchParams(window.location.search).get('cambios') === '1',
            showNewBadge: new Date() <= NOVEDAD_STOCK_HASTA,
            fromInvite: new URLSearchParams(window.location.search).get('publicar') === '1',
            fromShippingInvite: new URLSearchParams(window.location.search).get('envios') === '1',
            tourPublicarSteps: [
                {
                    target: '.ie-publish-all',
                    title: 'Publica todo con un clic',
                    body: 'Este botón publica en ebaemy.com todos los productos de tu tienda que aún no están en el marketplace. Antes te pedirá confirmación.',
                },
            ],
            tourSteps: [
                {
                    target: '.ie-stock-edit',
                    title: 'Ajusta el stock desde aquí',
                    body: 'Toca el lápiz para corregir las unidades de un producto, por almacén y por variante, sin ir a Inventario. Cada cambio queda registrado en el kardex y se actualiza al momento en tu tienda y en el marketplace.',
                },
                {
                    target: '.ie-var-toggle',
                    title: 'Mira y edita cada variante',
                    body: 'Despliega esta flecha: cada talla o color sale en su fila, con su propio lápiz para cambiar su precio, su oferta o su stock. Si una oferta está programada o vencida, lo verás indicado.',
                },
            ],
            // Variantes desplegadas en la lista: { [itemId]: true }
            openVariants: {},
            variantsOf: {},
            variantsLoading: {},
            offerForm: { id: null, regular: 0, offer: null, dateRange: [], _row: null, _variant: null, inherit: false, parentPrice: '' },
            showImportDialog: false,
            showWarehousesDetail: false,
            showImageDetail: false,
            resource: "items",
            recordId: null,
            warehousesDetail: [],
            recordImages: {
                image_url: "",
                image_url_medium: "",
                image_url_small: ""
            },
            ecommerce: true,
            sortField: localStorage.getItem('itemSortField') || 'id',
            sortDirection: localStorage.getItem('itemSortDirection') || 'desc',
            pendingOrders: { count: 0, oldest_days: 0, orders: [] },
            mpStats: { published: 0, views: 0, clicks: 0, leads_total: 0, leads_30d: 0, top: [], has_saga: false, no_image: 0, no_image_items: [], no_description: 0 },
            publishingAll: false,
            // id de la fila cuyo switch de Saga está procesando (spinner en el switch)
            sagaLoading: null,
            // null = cargando · 0 = vacío (mostrar welcome card) · >0 = hay items
            // Sólo se usa para decidir si mostrar el welcome card; el data-table
            // sigue siendo el dueño del listado real y paginación.
            itemsCount: null,
            // Subdomain del tenant para mostrar "X.ebaemy.com" en el welcome
            tenantSubdomain: (typeof window !== 'undefined' && window.location)
                ? (window.location.hostname.split('.')[0] || 'tu-tienda')
                : 'tu-tienda',
        };
    },
    created() {
        this.loadMarketplaceStats();
        this.loadItemsCount();
        this.loadPendingOrders();
    },
    mounted() {
        // Viene de «Completar productos» (botón «Subir foto»): abrir la ficha.
        const editar = parseInt(new URLSearchParams(window.location.search).get('editar'), 10);
        if (editar > 0) {
            this.$nextTick(() => this.clickCreate(editar));
            try { window.history.replaceState(null, '', window.location.pathname); } catch (e) { /* sin historial */ }
        }
        // Viene del aviso del Inicio: señalar el botón y limpiar la URL para que
        // recargar no vuelva a lanzar la guía.
        if (this.fromInvite) {
            this.$nextTick(() => { if (this.$refs.tourPublicar) this.$refs.tourPublicar.start(); });
            try { window.history.replaceState(null, '', window.location.pathname); } catch (e) { /* sin historial */ }
        }
        // Viene del aviso de video del Inicio: señalar «Editar» del primer producto.
        if (this.fromVideoInvite) {
            this.$nextTick(() => { if (this.$refs.tourVideo) this.$refs.tourVideo.start(); });
            try { window.history.replaceState(null, '', window.location.pathname); } catch (e) { /* sin historial */ }
        }
        // Viene del aviso de publicidad del Inicio: la ventana ya se abrió.
        if (this.fromAdsInvite) {
            try { window.history.replaceState(null, '', window.location.pathname); } catch (e) { /* sin historial */ }
        }
        // Viene del aviso de cambios y devoluciones: abrir su formulario.
        if (this.fromReturnsInvite) {
            this.returnsDialogVisible = true;
            try { window.history.replaceState(null, '', window.location.pathname); } catch (e) { /* sin historial */ }
        }
        // Viene de «Confirma cómo envías tus productos»: abrir el formulario.
        if (this.fromShippingInvite) {
            this.askShipping();
            try { window.history.replaceState(null, '', window.location.pathname); } catch (e) { /* sin historial */ }
        }
    },
    methods: {
        handleSortChange(sort) {
            if (this.sortField === sort.field && this.sortDirection === 'desc' && sort.field === 'description') {
                this.sortField = 'id';
                this.sortDirection = 'desc';
            } else {
                this.sortField = sort.field;
                this.sortDirection = sort.direction;
            }

            localStorage.setItem('itemSortField', this.sortField);
            localStorage.setItem('itemSortDirection', this.sortDirection);
        },
        viewImages(row) {
            this.recordImages.image_url = row.image_url;
            this.recordImages.image_url_medium = row.image_url_medium;
            this.recordImages.image_url_small = row.image_url_small;
            this.showImageDetail = true;
        },
        visibleStore(apply_store, id) {
            this.$http
                .post(`/${this.resource}/visible_store`, { id, apply_store })
                .then(response => {
                    if (response.data.success) {
                        if (apply_store) {
                            this.$message.success(response.data.message);
                        } else {
                            this.$message.warning(response.data.message);
                        }
                        this.$eventHub.$emit("reloadData");
                    } else {
                        this.$message.error(response.data.message);
                        this.$eventHub.$emit("reloadData");
                    }
                })
                .catch(error => {})
                .then(() => {});
        },
        // Precio "normal" mostrado: si hay oferta (compare_at > venta) el normal es
        // compare_at_price; si no, es el propio precio de venta.
        regularOf(row) {
            var sale = parseFloat(row.amount_sale_unit_price) || 0;
            var cap = parseFloat(row.compare_at_price) || 0;
            return (cap > sale ? cap : sale).toFixed(2);
        },
        // Precio "oferta": solo si hay descuento (compare_at > venta); si no, vacío.
        offerOf(row) {
            var sale = parseFloat(row.amount_sale_unit_price) || 0;
            var cap = parseFloat(row.compare_at_price) || 0;
            return (cap > sale) ? sale.toFixed(2) : '';
        },
        // Estado de la oferta según el rango de fechas (estilo Saga).
        offerStatus(row) {
            var today = new Date(); today.setHours(0,0,0,0);
            var from = row.compare_at_from ? new Date(row.compare_at_from + 'T00:00:00') : null;
            var until = row.compare_at_until ? new Date(row.compare_at_until + 'T00:00:00') : null;
            if (from && today < from) return 'Programado';
            if (until && today > until) return 'Vencido';
            return 'Activo';
        },
        // 'yyyy-MM-dd' → '10 de junio de 2026'
        fmtDate(d) {
            if (!d) return 'Sin definir';
            var meses = ['enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre'];
            var p = String(d).split('-');
            if (p.length < 3) return d;
            return parseInt(p[2],10) + ' de ' + (meses[parseInt(p[1],10)-1] || '') + ' de ' + p[0];
        },
        isOpen(row) {
            return !!this.openVariants[row.id];
        },
        toggleVariants(row) {
            const open = !this.isOpen(row);
            this.$set(this.openVariants, row.id, open);
            if (open) this.loadVariants(row.id);
        },
        // Se piden al desplegar (y se refrescan cada vez): la lista no paga
        // por las variantes de los productos que nadie abre.
        // Con `row`, también rehace su resumen («12 variantes · S/ 69.90–89.90»)
        // tras editar un precio o un stock, sin recargar la tabla.
        loadVariants(itemId, row = null) {
            if (!this.variantsOf[itemId]) this.$set(this.variantsLoading, itemId, true);
            this.$http
                .get(`/items/${itemId}/variants`)
                .then(r => {
                    const list = (r.data && r.data.variants) || [];
                    this.$set(this.variantsOf, itemId, list);
                    if (row && list.length) {
                        const precios = list.map(v => this.variantPrices(v, row).sale);
                        row.variants_summary = {
                            count: list.length,
                            price_min: Math.min(...precios),
                            price_max: Math.max(...precios),
                            stock: list.reduce((t, v) => t + (Number(v.stock) || 0), 0),
                        };
                    }
                })
                .catch(() => { this.$message.error('No se pudieron cargar las variantes'); })
                .then(() => { this.$set(this.variantsLoading, itemId, false); });
        },
        // Mismo resumen que el listado del ERP (variants_summary viaja con la fila).
        variantsLabel(row) {
            const sum = row.variants_summary;
            if (!sum || !sum.count) return 'Variantes';
            const f = n => (parseFloat(n) || 0).toFixed(2);
            const precio = sum.price_min === sum.price_max
                ? `S/ ${f(sum.price_min)}`
                : `S/ ${f(sum.price_min)}–${f(sum.price_max)}`;
            return `${sum.count} ${sum.count === 1 ? 'variante' : 'variantes'} · ${precio}`;
        },
        colorValues(v) {
            return (v.option_values || []).filter(ov => ov.color_hex);
        },
        // Subcódigo para mostrar cuando la variante no tiene SKU propio:
        // código del producto + posición («ROPA-002-03»). Solo se muestra.
        subCode(row, vi) {
            const base = row.internal_id || ('P' + row.id);
            return base + '-' + String(vi + 1).padStart(2, '0');
        },
        // Venta y tachado de la variante. La regla (oferta propia; sin precio
        // propio hereda precio y oferta del producto; precio propio sin oferta
        // propia = sin oferta) vive en ItemVariant::offerFor() y llega en
        // `v.offer`: aquí solo se pinta, para que el panel diga lo mismo que la
        // tienda y el marketplace.
        variantPrices(v, row) {
            const o = v.offer || {};
            const sale = parseFloat(o.price != null ? o.price
                : (v.sale_unit_price != null ? v.sale_unit_price : row.amount_sale_unit_price)) || 0;
            const cap = o.compare_at != null ? parseFloat(o.compare_at) : null;
            return { sale, cap };
        },
        variantRegular(v, row) {
            const { sale, cap } = this.variantPrices(v, row);
            return (cap && cap > sale ? cap : sale).toFixed(2);
        },
        variantOffer(v, row) {
            const { sale, cap } = this.variantPrices(v, row);
            return cap && cap > sale ? sale.toFixed(2) : '';
        },
        variantOfferStatus(v) {
            const s = (v.offer || {}).status;
            return s === 'scheduled' ? 'Programado' : s === 'expired' ? 'Vencido' : 'Activo';
        },
        fmtQty(n) {
            const x = Number(n) || 0;
            return Number.isInteger(x) ? String(x) : x.toFixed(2);
        },
        // Con `v`, el diálogo muestra solo esa variante (lápiz de su fila).
        openStockDialog(row, v = null) {
            this.stockRow = row;
            this.stockItemId = row.id;
            this.stockVariantId = v ? v.id : null;
            this.stockDialogVisible = true;
        },
        // Repinta «Stock General» de la fila sin recargar la tabla.
        onStockSaved({ id, warehouses }) {
            if (this.openVariants[id]) this.loadVariants(id, this.stockRow && this.stockRow.id === id ? this.stockRow : null);
            if (this.stockRow && this.stockRow.id === id && warehouses) {
                this.stockRow.warehouses = warehouses;
            } else {
                this.$eventHub.$emit("reloadData");
            }
        },
        openOfferDialog(row) {
            var regular = parseFloat(this.regularOf(row));
            var offerStr = this.offerOf(row);
            this.offerForm = {
                id: row.id,
                regular: regular,
                offer: offerStr === '' ? null : parseFloat(offerStr),
                dateRange: (row.compare_at_from || row.compare_at_until)
                    ? [row.compare_at_from || '', row.compare_at_until || ''] : [],
                _row: row,
                _variant: null,
                inherit: false,
                parentPrice: '',
            };
            this.offerDialogVisible = true;
        },
        // Mismo diálogo, para el precio de UNA variante (lápiz de su fila).
        openVariantPriceDialog(row, v) {
            const offerStr = this.variantOffer(v, row);
            this.offerForm = {
                id: row.id,
                regular: parseFloat(this.variantRegular(v, row)),
                offer: offerStr === '' ? null : parseFloat(offerStr),
                dateRange: (v.offer && (v.offer.from || v.offer.until))
                    ? [v.offer.from || '', v.offer.until || ''] : [],
                _row: row,
                _variant: v,
                inherit: v.sale_unit_price === null,
                parentPrice: this.regularOf(row),
            };
            this.offerDialogVisible = true;
        },
        // PATCH al endpoint de la ficha de variantes: valida el margen mínimo y
        // resincroniza el marketplace. null en los campos = hereda del producto.
        saveVariantPrice(f, offer, from, until) {
            const v = f._variant;
            const row = f._row;
            let payload;
            if (f.inherit) {
                payload = { sale_unit_price: null, compare_at_price: null, compare_at_from: null, compare_at_until: null };
            } else if (offer !== null) {
                payload = { sale_unit_price: offer, compare_at_price: f.regular, compare_at_from: from, compare_at_until: until };
            } else {
                payload = { sale_unit_price: f.regular, compare_at_price: null, compare_at_from: null, compare_at_until: null };
            }
            this.$http
                .patch(`/items/${row.id}/variants/${v.id}`, payload)
                .then(response => {
                    if (response.data && response.data.success) {
                        this.$message.success('Precio de la variante actualizado');
                        this.offerDialogVisible = false;
                        this.loadVariants(row.id, row);
                    } else {
                        this.$message.error((response.data && response.data.message) || 'No se pudo actualizar');
                    }
                })
                .catch(e => {
                    const d = e.response && e.response.data;
                    this.$message.error((d && (d.message || (d.errors && Object.values(d.errors)[0][0]))) || 'Error al actualizar precio');
                });
        },
        saveOffer() {
            var f = this.offerForm;
            if (f._variant && f.inherit) {
                return this.saveVariantPrice(f, null, null, null);
            }
            var offer = (f.offer === '' || f.offer === null || f.offer === undefined) ? null : parseFloat(f.offer);
            if (offer !== null && offer >= f.regular) {
                this.$message.warning('La oferta debe ser menor al precio normal');
                return;
            }
            var from = (f.dateRange && f.dateRange.length) ? (f.dateRange[0] || null) : null;
            var until = (f.dateRange && f.dateRange.length) ? (f.dateRange[1] || null) : null;
            if (!(f.regular > 0)) {
                this.$message.warning('El precio debe ser mayor a 0');
                return;
            }
            if (f._variant) {
                return this.saveVariantPrice(f, offer, from, until);
            }
            this.$http
                .post(`/${this.resource}/quick-price`, {
                    id: f.id, regular_price: f.regular, offer_price: offer,
                    compare_at_from: from, compare_at_until: until,
                })
                .then(response => {
                    if (response.data.success) {
                        this.$message.success('Precio actualizado');
                        var row = f._row;
                        row.amount_sale_unit_price = response.data.sale_unit_price;
                        row.compare_at_price = response.data.compare_at_price;
                        row.compare_at_from = response.data.compare_at_from;
                        row.compare_at_until = response.data.compare_at_until;
                        row.sale_unit_price = 'S/ ' + parseFloat(response.data.sale_unit_price).toFixed(2);
                        this.offerDialogVisible = false;
                    } else {
                        this.$message.error(response.data.message || 'No se pudo actualizar');
                    }
                })
                .catch(() => this.$message.error('Error al actualizar precio'));
        },
        toggleMarketplace(value, id, row = null) {
            this.$http
                .post(`/items/marketplace-toggle`, { id, marketplace_publishable: value })
                .then(response => {
                    if (response.data.needs_shipping) {
                        // Falta confirmar los envíos: se revierte el switch, se
                        // abre el formulario y al guardar se reintenta.
                        if (row) row.marketplace_publishable = !value;
                        return this.askShipping(response.data.message, () => {
                            if (row) row.marketplace_publishable = value;
                            this.toggleMarketplace(value, id, row);
                        });
                    }
                    if (response.data.success) {
                        value
                            ? this.$message.success(response.data.message)
                            : this.$message.warning(response.data.message);
                        // Recarga stats para reflejar el cambio sin refrescar la página
                        this.loadMarketplaceStats();
                    } else {
                        // El servidor dijo no (sin código interno, cupo del plan,
                        // producto no encontrado): el switch vuelve a su sitio.
                        // Antes quedaba encendido y la tienda creía que publicó.
                        if (row) row.marketplace_publishable = !value;
                        this.$message.error(response.data.message || 'No se pudo actualizar');
                    }
                })
                .catch(() => {
                    if (row) row.marketplace_publishable = !value;
                    this.$message.error('Error al actualizar marketplace');
                });
        },
        /**
         * El formulario guardó el producto pero no pudo publicarlo: si faltan
         * los envíos se abre esa ventana y, al guardarla, se publica el
         * producto; si es el cupo, con el aviso basta.
         */
        onFormMarketplaceBlocked({ id, needs_shipping, message }) {
            if (!needs_shipping) return;
            this.askShipping(message, () => this.toggleMarketplace(true, id, null));
        },
        // Un clic: publicar / retirar este producto en Saga Falabella. El switch
        // ya está optimista (v-model); si el backend falla lo revertimos. Al
        // volver, sincronizamos saga_status para que el chip 🔴🟡🟢 quede al día.
        toggleSaga(value, row) {
            this.sagaLoading = row.id;
            this.$http
                .post(`/items/saga-toggle`, { id: row.id, saga_enabled: value })
                .then(response => {
                    const d = response.data || {};
                    if (d.success) {
                        // Refleja el estado real devuelto por el backend.
                        row.saga_status = d.saga_status || null;
                        row.saga_enabled = !!d.saga_enabled;
                        d.warning
                            ? this.$message.warning(d.message)
                            : this.$message.success(d.message);
                    } else {
                        // No se aplicó: revertir el switch a su estado previo.
                        row.saga_enabled = !value;
                        this.$message.error(d.message || 'No se pudo actualizar Saga');
                    }
                })
                .catch(() => {
                    row.saga_enabled = !value;
                    this.$message.error('Error al actualizar Saga Falabella');
                })
                .finally(() => {
                    this.sagaLoading = null;
                });
        },
        loadMarketplaceStats() {
            this.$http
                .get(`/items/marketplace-stats`)
                .then(r => { if (r.data) this.mpStats = r.data; })
                .catch(() => { /* stats opcionales; si fallan, el card queda oculto */ });
        },
        // Solo necesitamos saber si hay 0 productos para decidir si renderizar
        // el welcome card. Limit 1 para mantener la query barata; total viene
        // en el meta de la paginación estándar de Laravel.
        loadItemsCount() {
            this.$http.get(`/items/records?limit=1&page=1`)
                .then(r => {
                    const total = (r.data && r.data.meta && r.data.meta.total) || (r.data && r.data.total) || 0
                    this.itemsCount = total
                })
                .catch(() => { this.itemsCount = null })
        },
        // Abre «¿Cómo envías tus productos?»; `then` se ejecuta al guardar
        // (reintenta la publicación que el servidor frenó).
        askShipping(reason = '', then = null) {
            this.shippingReason = reason || '';
            this.shippingThen = then;
            this.shippingDialogVisible = true;
        },
        onShippingSaved() {
            const then = this.shippingThen;
            this.shippingThen = null;
            if (typeof then === 'function') this.$nextTick(then);
        },
        publishAllToMarketplace() {
            this.$confirm(
                'Se publicarán en ebaemy.com/marketplace todos los productos de tu tienda online que aún no estén publicados. ¿Continuar?',
                'Publicar todos en Marketplace',
                {
                    confirmButtonText: 'Sí, publicar todos',
                    cancelButtonText: 'Cancelar',
                    type: 'info'
                }
            ).then(() => {
                this.publishingAll = true;
                this.$http
                    .post('/items/marketplace-publish-all-store')
                    .then(response => {
                        const data = response.data || {};
                        if (data.needs_shipping) {
                            return this.askShipping(data.message, () => this.publishAllToMarketplace());
                        }
                        if (data.success) {
                            if ((data.updated || 0) > 0) {
                                this.$message.success(data.message);
                            } else {
                                this.$message.info(data.message);
                            }
                            this.loadMarketplaceStats();
                            this.$eventHub.$emit('reloadData');
                        } else if (data.limit_reached) {
                            this.$alert(data.message, 'Límite de plan alcanzado', {
                                confirmButtonText: 'Entendido',
                                type: 'warning'
                            });
                        } else {
                            this.$message.error(data.message || 'No se pudo publicar');
                        }
                    })
                    .catch(() => {
                        this.$message.error('Error al publicar al marketplace');
                    })
                    .then(() => {
                        this.publishingAll = false;
                    });
            }).catch(() => { /* cancelado */ });
        },
        clickWarehouseDetail(warehouses) {
            this.warehousesDetail = warehouses;
            this.showWarehousesDetail = true;
        },
        // Sello «ficha incompleta» (claves que manda Item::fichaFaltan()).
        fichaFaltaTexto(f) {
            return { image: 'Sin foto', description: 'Sin descripción', mp_category: 'Sin categoría MP' }[f] || f
        },
        fichaFaltaTitulo(f) {
            return {
                image: 'Sin foto el marketplace no muestra el producto. Toca para subirla.',
                description: 'Con menos de 120 caracteres Google casi nunca lo muestra. Toca para escribirla o pedir un borrador.',
                mp_category: 'Sin categoría del marketplace no sale en su categoría ni en el buscador. Toca para elegirla.',
            }[f] || ''
        },
        loadPendingOrders() {
            this.$http.get('/items/pending-orders')
                .then(res => { if (res.data && typeof res.data.count === 'number') this.pendingOrders = res.data })
                .catch(() => {})
        },
        clickCreate(recordId = null) {
            this.recordId = recordId;
            this.showDialog = true;
        },
        clickImport() {
            this.showImportDialog = true;
        },
        clickDelete(id) {
            // `removeItem` lee la respuesta del servidor y, si el producto ya tiene
            // histórico, ofrece retirarlo en el mismo paso. Ver mixins/itemRemoval.
            return this.removeItem(id);
        },
        // Despacha la opción elegida del dropdown "⋮" de cada fila.
        onRowActionCommand(command, row) {
            switch (command) {
                case 'erp':
                    window.location.href = '/items#edit-' + row.id;
                    break;
                case 'store':
                    if (row.slug) window.open('/item/' + row.slug, '_blank', 'noopener');
                    break;
                case 'marketplace':
                    window.open(
                        'https://ebaemy.com/marketplace?q=' + encodeURIComponent(row.description || row.name || ''),
                        '_blank', 'noopener'
                    );
                    break;
                case 'retire':
                    this.retireItem(row.id);
                    break;
                case 'restore':
                    this.restoreItem(row.id);
                    break;
                case 'delete':
                    this.clickDelete(row.id);
                    break;
            }
        },
        stock(items) {
            let stock = 0;
            items.forEach(item => {
                stock += parseInt(item.stock);
            });
            return stock;
        }
    }
};
</script>

<style scoped>
/* ── Precio de una variante (mismo diálogo que el del producto) ── */
.ie-offer-variant { font-weight: 600; color: #3730a3; margin: 0 0 8px; }
.ie-offer-off { opacity: .45; pointer-events: none; }
/* Oferta de una variante: roja si está vigente; gris y con su estado si está
   programada o vencida (el comprador no la ve). */
.ie-voffer { white-space: nowrap; font-weight: 700; cursor: help; }
.ie-voffer--active { color: #e53e3e; }
.ie-voffer--scheduled, .ie-voffer--expired { color: #94a3b8; text-decoration: line-through dotted; }
.ie-voffer__st {
    display: block; font-size: 10px; font-weight: 600; text-decoration: none;
    color: #6366f1; text-align: right; line-height: 1.1;
}
.ie-voffer--scheduled .ie-voffer__st { color: #d97706; }
.ie-voffer--expired .ie-voffer__st { color: #94a3b8; }
/* ── Sello «ficha incompleta» ── */
.fi-badges { display: inline-flex; flex-wrap: wrap; gap: 4px; margin-left: 6px; vertical-align: middle; }
.fi-badge { display: inline-block; font-size: 10.5px; font-weight: 600; line-height: 1; padding: 3px 7px; border-radius: 999px;
            background: #fffbeb; border: 1px solid #fcd34d; color: #92400e; text-decoration: none; white-space: nowrap; }
.fi-badge:hover { background: #fef3c7; color: #78350f; text-decoration: none; }
/* ── Novedades ── */
.ie-new-pill {
    display: inline-block; font-size: 9px; font-weight: 700; letter-spacing: .05em;
    text-transform: uppercase; color: #fff; background: #6366f1; border-radius: 4px;
    padding: 1px 5px; margin-left: 4px; vertical-align: 1px;
    animation: ie-pulse 2s ease-in-out infinite;
}
/* En móvil los botones de la cabecera ocupan todo el ancho y sus hijos
   heredaban width 100%: la pastilla salía como una barra. */
.ie-ads-btn .ie-new-pill { display: inline-block !important; width: auto !important; vertical-align: 2px; }
@keyframes ie-pulse {
    0%, 100% { box-shadow: 0 0 0 0 rgba(99, 102, 241, .5); }
    50% { box-shadow: 0 0 0 4px rgba(99, 102, 241, 0); }
}
@media (prefers-reduced-motion: reduce) {
    .ie-new-pill { animation: none; }
}
.ie-info-banner__news {
    background: #eef2ff; color: #4338ca; border: 1px solid #c7d2fe; font-weight: 600;
}
.ie-info-banner__news:hover { background: #e0e7ff; color: #3730a3; }
/* ── Variantes desplegables en la lista ── */
.ie-var-toggle {
    border: 0; background: #eef2ff; color: #4f46e5; border-radius: 4px;
    width: 20px; height: 20px; padding: 0; margin-right: 4px; cursor: pointer;
    display: inline-flex; align-items: center; justify-content: center; vertical-align: middle;
}
.ie-var-toggle:hover { background: #e0e7ff; }
.ie-var-badge {
    font-size: 11px; color: #4f46e5; background: #eef2ff; border-radius: 10px;
    padding: 1px 7px; margin-top: 3px; cursor: pointer; white-space: nowrap; display: inline-block;
}
/* Producto abierto: cabecera del grupo, mismo tono que sus variantes. */
.ie-row--open > td {
    background: #c7d2fe !important; font-weight: 600; color: #312e81;
    border-bottom: 0 !important;
}
.ie-row--open > td:first-child { box-shadow: inset 4px 0 0 #4f46e5; }
/* Filas de variante: fondo índigo claro, barra lateral y etiqueta «Variante»
   para que no se confundan con los productos de alrededor. */
.ie-vrow > td {
    background: #eef2ff; font-size: 12.5px; color: #3730a3;
    padding-top: 4px !important; padding-bottom: 4px !important;
    border-top: 0 !important; border-bottom: 1px solid #e0e7ff;
}
.ie-vrow:hover > td { background: #e0e7ff; }
.ie-vrow > td:first-child { box-shadow: inset 4px 0 0 #818cf8; }
.ie-vrow--last > td { border-bottom: 3px solid #c7d2fe; }
.ie-vrow--msg > td { color: #4f46e5; padding: 8px 12px !important; }
.ie-vrow__code { white-space: nowrap; padding-left: 14px !important; }
.ie-vrow__auto { color: #6366f1; font-style: italic; cursor: help; border-bottom: 1px dotted #a5b4fc; }
.ie-vrow__muted { color: #818cf8; font-size: 11px; }
.ie-vrow__img {
    display: inline-block; width: 28px; height: 28px; object-fit: contain;
    border-radius: 4px; background: #fff; border: 1px solid #e5e7eb; vertical-align: middle;
}
.ie-vrow__name { white-space: nowrap; }
.ie-vrow__branch { color: #818cf8; margin: 0 4px 0 6px; }
.ie-vrow__tag {
    font-size: 9.5px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase;
    color: #fff; background: #6366f1; border-radius: 3px; padding: 1px 5px; margin-right: 6px; vertical-align: 1px;
}
.ie-var__dot {
    display: inline-block; width: 10px; height: 10px; border-radius: 50%;
    border: 1px solid rgba(0,0,0,.15); margin-right: 3px; vertical-align: -1px;
}
/* ── Banner informativo unificado ── */
.ie-info-banner {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 10px;
    padding: 7px 13px;
    background: #ecfdf5;
    border: 1px solid #a7f3d0;
    border-radius: 9px;
    flex-wrap: wrap;
}
.ie-info-banner__icon { font-size: 17px; line-height: 1; flex-shrink: 0; }
.ie-info-banner__text { flex: 1; min-width: 240px; }
.ie-info-banner__title {
    font-weight: 600;
    font-size: 13px;
    color: #065f46;
}
.ie-info-banner__hint {
    font-size: 11.5px;
    color: #047857;
    margin-top: 2px;
}
.ie-info-banner__cta {
    border-color: #10b981;
    color: #065f46;
    flex-shrink: 0;
}

/* ── Welcome card (estado vacío) ── */
.ie-welcome-card {
    background: linear-gradient(135deg, #fafbff 0%, #fef3ff 100%);
    border: 1px solid #e0e7ff;
    border-radius: 14px;
    padding: 36px 28px;
    margin-bottom: 18px;
    text-align: center;
    box-shadow: 0 4px 20px -8px rgba(99, 102, 241, .12);
}
.ie-welcome-card__icon {
    font-size: 48px;
    line-height: 1;
    margin-bottom: 12px;
}
.ie-welcome-card__title {
    font-size: 22px;
    font-weight: 700;
    color: #1e293b;
    margin: 0 0 8px;
}
.ie-welcome-card__lead {
    font-size: 14px;
    color: #475569;
    max-width: 560px;
    margin: 0 auto 22px;
    line-height: 1.5;
}
.ie-welcome-card__lead strong {
    color: #4338ca;
    font-weight: 600;
}
.ie-welcome-card__cta { margin-bottom: 28px; }
.ie-welcome-card__cta .btn-lg {
    background: #4f46e5;
    border-color: #4338ca;
    color: #fff;
    font-weight: 600;
    padding: 12px 28px;
    font-size: 15px;
    border-radius: 10px;
    transition: transform .12s, box-shadow .12s;
}
.ie-welcome-card__cta .btn-lg:hover {
    background: #4338ca;
    transform: translateY(-2px);
    box-shadow: 0 8px 20px -6px rgba(79, 70, 229, .4);
}
.ie-welcome-card__tips {
    display: flex;
    justify-content: center;
    flex-wrap: wrap;
    gap: 16px 24px;
    max-width: 760px;
    margin: 0 auto;
    padding-top: 18px;
    border-top: 1px dashed #c7d2fe;
}
.ie-welcome-card__tip {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 12.5px;
    color: #475569;
}
.ie-welcome-card__tip-icon {
    font-size: 18px;
    line-height: 1;
}
.ie-welcome-card__tip strong { color: #1e293b; }

/* ── Header del page (h2 + breadcrumb + buttons) ── */
/* Franja informativa: una línea en lugar de banner + tarjeta de cifras. */
.ie-strip {
    display: flex; flex-wrap: wrap; align-items: center; gap: 6px 18px;
    padding: 9px 14px; margin: 0 0 30px; font-size: 13px; color: #475569;
    background: #fff; border: 1px solid #e2e8f0; border-radius: 10px;
}
.ie-strip__lead { color: #64748b; cursor: help; }
.ie-strip__lead i { color: #10b981; margin-right: 4px; font-size: 12px; }
.ie-strip__stat b { color: #0f172a; font-weight: 700; font-size: 14px; margin-right: 2px; }
.ie-strip__stat--mp, .ie-strip__stat--mp:hover { color: #6d28d9; text-decoration: none; }
.ie-strip__stat--mp b { color: #6d28d9; }
.ie-strip__actions { margin-left: auto; display: flex; gap: 8px; align-items: center; }
.ie-strip__link {
    font-size: 12.5px; padding: 4px 10px; border-radius: 6px; border: 1px solid #e2e8f0;
    background: #fff; color: #334155; text-decoration: none; cursor: pointer; white-space: nowrap;
}
.ie-strip__link:hover { background: #f1f5f9; color: #0f172a; text-decoration: none; }
@media (max-width: 767px) {
    /* La tarjeta de la tabla sube 18px (margen negativo del tema) y tapaba
       el borde de abajo de la franja. */
    .ie-strip { gap: 6px 14px; padding: 10px 12px; margin-bottom: 30px; }
    /* La cabecera viene con pe-0: sin esto los botones tocan el borde derecho. */
    .items_ecommerce .page-header { padding-right: 16px !important; }
    .ie-strip__lead { flex: 1 1 100%; }
    .ie-strip__actions { margin-left: 0; flex: 1 1 100%; }
    .ie-strip__link { flex: 1 1 0; text-align: center; }
}

/* Barra de acciones: grupos con borde compartido, misma altura; «Nuevo»
   es la única acción de color. */
.items_ecommerce .page-header .ie-toolbar {
    display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end;
    gap: 8px; margin-top: 8px;
}
.ie-tb-group { display: inline-flex; }
.ie-tb-btn {
    display: inline-flex; align-items: center; gap: 6px; height: 32px; padding: 0 12px;
    font-size: 13px; font-weight: 500; line-height: 1; white-space: nowrap;
    color: #334155; background: #fff; border: 1px solid #cbd5e1; border-radius: 6px;
    cursor: pointer; text-decoration: none; transition: background .15s, color .15s;
}
.ie-tb-btn i { font-size: 12px; color: #64748b; width: 13px; text-align: center; }
.ie-tb-btn:hover { background: #f1f5f9; color: #0f172a; text-decoration: none; }
.ie-tb-btn:focus-visible { outline: 2px solid #6366f1; outline-offset: 1px; position: relative; z-index: 1; }
.ie-tb-btn:disabled { opacity: .6; cursor: wait; }
.ie-tb-group > .ie-tb-btn { border-radius: 0; }
.ie-tb-group > .ie-tb-btn + .ie-tb-btn { margin-left: -1px; }
.ie-tb-group > .ie-tb-btn:first-child { border-radius: 6px 0 0 6px; }
.ie-tb-group > .ie-tb-btn:last-child { border-radius: 0 6px 6px 0; }
.ie-tb-btn--mp i { color: #7c3aed; }
.ie-tb-btn--mp { color: #6d28d9; }
.ie-tb-btn--mp:hover { background: #f5f3ff; color: #5b21b6; }
.ie-tb-btn--primary { color: #fff; background: #4f46e5; border-color: #4f46e5; font-weight: 600; }
.ie-tb-btn--primary i { color: #fff; }
.ie-tb-btn--primary:hover { background: #4338ca; border-color: #4338ca; color: #fff; }

/* ── Responsive ── */
@media (max-width: 767px) {
    .ie-info-banner {
        padding: 10px 12px;
        gap: 8px;
        margin-bottom: 10px;
    }
    .ie-info-banner__icon { font-size: 18px; }
    .ie-info-banner__title { font-size: 13px; }
    .ie-info-banner__hint { font-size: 11px; }
    .ie-info-banner__cta {
        width: 100%;
        text-align: center;
    }
    .ie-welcome-card {
        padding: 24px 16px;
        margin-bottom: 12px;
        border-radius: 10px;
    }
    .ie-welcome-card__icon { font-size: 38px; }
    .ie-welcome-card__title { font-size: 18px; }
    .ie-welcome-card__lead { font-size: 13px; margin-bottom: 16px; }
    .ie-welcome-card__cta .btn-lg {
        width: 100%;
        padding: 12px;
        font-size: 14px;
    }
    .ie-welcome-card__tips {
        gap: 10px;
        padding-top: 14px;
        flex-direction: column;
        align-items: flex-start;
        text-align: left;
    }
    /* Header buttons stack vertical en mobile */
    .items_ecommerce .page-header { display: flex; flex-direction: column; align-items: stretch; gap: 8px; }
    /* En móvil: cada grupo ocupa su fila y reparte el ancho entre sus botones. */
    .items_ecommerce .page-header .ie-toolbar { width: 100%; justify-content: stretch; margin-top: 0; }
    .ie-tb-group { flex: 1 1 100%; }
    .ie-tb-group > .ie-tb-btn { flex: 1 1 auto; min-width: 0; justify-content: center; padding: 0 6px; gap: 5px; }
    .ie-tb-group { min-width: 0; }
    .ie-tb-btn { height: 38px; }
    .ie-tb-btn--primary { flex: 1 1 100%; justify-content: center; }
}
</style>
