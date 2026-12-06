<template>
    <div class="items">
        <div class="page-header pe-0">
            <h2>
                <a :href="itemUrl">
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
                        class="icon icon-tabler icons-tabler-outline icon-tabler-category-2"
                    >
                        <path stroke="none" d="M0 0h24v24H0z" fill="none" />
                        <path d="M14 4h6v6h-6z" />
                        <path d="M4 14h6v6h-6z" />
                        <path d="M17 17m-3 0a3 3 0 1 0 6 0a3 3 0 1 0 -6 0" />
                        <path d="M7 7m-3 0a3 3 0 1 0 6 0a3 3 0 1 0 -6 0" />
                    </svg>
                </a>
            </h2>
            <ol class="breadcrumbs">
                <li class="active">
                    <span>{{ titleTopBar }}</span>
                </li>
            </ol>
            <div class="right-wrapper pull-right">
                <template v-if="typeUser === 'admin'">
                    <div class="btn-group flex-wrap dropdown">
                        <!-- <button
                            aria-expanded="false"
                            class="btn btn-custom btn-sm mt-2 me-2 dropdown-toggle"
                            @click="showDialogTagsExports = true"
                            type="button"
                        >
                            <i class="fa fa-download"></i> Etiquetas
                            <span class="caret"></span>
                        </button> -->
                        <button
                            aria-expanded="false"
                            class="btn btn-custom btn-sm mt-2 me-2 dropdown-toggle"
                            data-bs-toggle="dropdown" 
                            type="button"
                        >
                            <i class="fa fa-download"></i> Exportar
                            <span class="caret"></span>
                        </button>
                        <div
                            class="dropdown-menu"
                            role="menu"
                            style="
                                position: absolute;
                                will-change: transform;
                                top: 0px;
                                left: 0px;
                                transform: translate3d(0px, 42px, 0px);
                            "
                            x-placement="bottom-start"
                        >
                            <a
                                class="dropdown-item text-1"
                                href="#"
                                @click.prevent="clickExport()"
                                >Productos</a
                            >
                            <a
                                class="dropdown-item text-1"
                                href="#"
                                @click.prevent="clickExportWp()"
                                >Woocommerce</a
                            >
                            <a
                                class="dropdown-item text-1"
                                href="#"
                                @click="showDialogTagsExports = true"
                                >Etiquetas Personalizadas PDF</a
                            >
                            <template v-if="config.show_extra_info_to_item">
                                <a
                                    class="dropdown-item text-1"
                                    href="#"
                                    @click.prevent="clickExportExtra()"
                                >
                                    Atributos Extra
                                </a>
                            </template>
                            <a
                                class="dropdown-item text-1"
                                href="#"
                                @click.prevent="clickExportBartender()"
                                >TXT para impresoras tiqueteras</a
                            >
                        </div>
                    </div>
                    <div class="btn-group flex-wrap dropdown">
                        <button
                            aria-expanded="false"
                            class="btn btn-custom btn-sm mt-2 me-2 dropdown-toggle"
                            data-bs-toggle="dropdown" 
                            type="button"
                        >
                            <i class="fa fa-upload"></i> Importar
                            <span class="caret"></span>
                        </button>
                        <div
                            class="dropdown-menu"
                            role="menu"
                            style="
                                position: absolute;
                                will-change: transform;
                                top: 0px;
                                left: 0px;
                                transform: translate3d(0px, 42px, 0px);
                            "
                            x-placement="bottom-start"
                        >
                            <a
                                class="dropdown-item text-1"
                                href="#"
                                @click.prevent="clickImport()"
                                >Productos</a
                            >
                            <a
                                class="dropdown-item text-1"
                                href="#"
                                @click.prevent="clickImportListPrice()"
                                >L. Precios</a
                            >
                            <template v-if="config.show_extra_info_to_item">
                                <a
                                    class="dropdown-item text-1"
                                    href="#"
                                    @click.prevent="
                                        clickImportExtraWithExtraInfo()
                                    "
                                    >L. Atributos</a
                                >
                            </template>

                            <a
                                class="dropdown-item text-1"
                                href="#"
                                @click.prevent="clickImportUpdatePrice()"
                                >Actualizar precios</a
                            >
                        </div>
                    </div>
                </template>
                <button
                    v-if="can_add_new_product"
                    class="btn btn-custom btn-sm mt-2 me-2"
                    type="button"
                    @click.prevent="clickCreate()"
                >
                    <i class="fa fa-plus-circle"></i> Nuevo
                </button>
            </div>
        </div>
        <!-- Guía de novedades (2026-12): señala el chip «Sin descripción» una
             vez por usuario. Solo arranca si el chip existe (hay productos sin
             texto); FeatureTour descarta los pasos sin destino en pantalla. -->
        <feature-tour
            v-if="channelStats.no_description > 0"
            tour-key="descripcion-producto-2026-12"
            :delay="1200"
            :steps="tourDescripcionSteps"
        ></feature-tour>
        <!-- Widget stats por canal (Fase 7) — chips clickeables que aplican el filtro -->
        <div v-if="channelStats.total > 0" style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:12px;padding:12px 14px;background:#fff;border:1px solid #e5e7eb;border-radius:10px;align-items:center">
            <div style="font-size:12px;color:#6b7280;font-weight:500;margin-right:4px">Catálogo:</div>
            <a href="#" @click.prevent="applyChannelFilter('all')"
               :class="['cs-chip', activeChannel === 'all' ? 'cs-chip--active' : '']">
                📦 Todos <strong>{{ channelStats.total }}</strong>
            </a>
            <a href="#" @click.prevent="applyChannelFilter('in_store')"
               :class="['cs-chip', activeChannel === 'in_store' ? 'cs-chip--active' : '']">
                🛍️ En tienda <strong>{{ channelStats.in_store }}</strong>
            </a>
            <a href="#" @click.prevent="applyChannelFilter('in_marketplace')"
               :class="['cs-chip', activeChannel === 'in_marketplace' ? 'cs-chip--active' : '']">
                🌐 En marketplace <strong>{{ channelStats.in_marketplace }}</strong>
            </a>
            <a v-if="channelStats.pending_mp > 0" href="#" @click.prevent="applyChannelFilter('pending_mp')"
               :class="['cs-chip', 'cs-chip--warn', activeChannel === 'pending_mp' ? 'cs-chip--active' : '']">
                ⏳ Pendientes MP <strong>{{ channelStats.pending_mp }}</strong>
            </a>
            <a v-if="channelStats.rejected_mp > 0" href="#" @click.prevent="applyChannelFilter('rejected_mp')"
               :class="['cs-chip', 'cs-chip--danger', activeChannel === 'rejected_mp' ? 'cs-chip--active' : '']">
                ❌ Rechazados <strong>{{ channelStats.rejected_mp }}</strong>
            </a>
            <a href="#" @click.prevent="applyChannelFilter('unpublished')"
               :class="['cs-chip', 'cs-chip--muted', activeChannel === 'unpublished' ? 'cs-chip--active' : '']">
                💤 Sin publicar <strong>{{ channelStats.unpublished }}</strong>
            </a>
            <!-- Publicados sin texto para el comprador: Google no los muestra. -->
            <a v-if="channelStats.no_description > 0" href="#" @click.prevent="applyChannelFilter('no_description')"
               :class="['cs-chip', 'cs-chip--warn', 'cs-chip--nodesc', activeChannel === 'no_description' ? 'cs-chip--active' : '']"
               title="Productos publicados con menos de 120 caracteres de descripción. Sin texto, Google casi nunca los muestra.">
                ✍️ Sin descripción <strong>{{ channelStats.no_description }}</strong>
            </a>
            <!-- Saga Falabella (canal externo): chips de estado -->
            <a v-if="channelStats.in_saga > 0" href="#" @click.prevent="applyChannelFilter('in_saga')"
               :class="['cs-chip', activeChannel === 'in_saga' ? 'cs-chip--active' : '']">
                🟢 En Saga <strong>{{ channelStats.in_saga }}</strong>
            </a>
            <a v-if="channelStats.saga_pending > 0" href="#" @click.prevent="applyChannelFilter('saga_pending')"
               :class="['cs-chip', 'cs-chip--warn', activeChannel === 'saga_pending' ? 'cs-chip--active' : '']">
                🟡 Saga pendiente <strong>{{ channelStats.saga_pending }}</strong>
            </a>
            <a v-if="channelStats.saga_error > 0" href="#" @click.prevent="applyChannelFilter('saga_error')"
               :class="['cs-chip', 'cs-chip--danger', activeChannel === 'saga_error' ? 'cs-chip--active' : '']">
                🔴 Saga error <strong>{{ channelStats.saga_error }}</strong>
            </a>
        </div>

        <div class="card tab-content-default row-new mb-0">
            <!-- <div class="card-header bg-info">
                <h3 class="my-0">{{ title }}</h3>
            </div> -->
            <!-- ── Filtros de negocio ────────────────────────────────────
                 Facetas acumulables, separadas de la búsqueda por texto. Antes
                 solo se podía buscar por nombre o código, así que las preguntas
                 de todos los días —qué se agotó, qué vende con poco margen— no
                 se podían hacer desde aquí. -->
            <div class="it-facets">
                <button type="button" class="it-facet"
                        :class="{ 'is-on': facets.out_of_stock }"
                        @click="toggleFacet('out_of_stock')">
                    Agotados
                </button>
                <button type="button" class="it-facet"
                        :class="{ 'is-on': facets.any_variant_out_of_stock }"
                        @click="toggleFacet('any_variant_out_of_stock')"
                        title="Productos con variantes en los que alguna talla o color se quedó en cero, aunque el producto siga teniendo stock">
                    Con alguna variante agotada
                </button>
                <button type="button" class="it-facet"
                        :class="{ 'is-on': facets.low_stock }"
                        @click="toggleFacet('low_stock')"
                        title="Stock por debajo del mínimo configurado en el producto">
                    Stock bajo
                </button>
                <button type="button" class="it-facet"
                        :class="{ 'is-on': facets.has_variants === true }"
                        @click="setVariantFacet(true)">
                    Con variantes
                </button>
                <button type="button" class="it-facet"
                        :class="{ 'is-on': facets.has_variants === false }"
                        @click="setVariantFacet(false)">
                    Sin variantes
                </button>

                <span class="it-facet-group">
                    <span class="it-facet-label">Precio</span>
                    <input type="number" class="it-facet-input" placeholder="desde"
                           v-model.number="facets.price_min" @change="applyFacets">
                    <input type="number" class="it-facet-input" placeholder="hasta"
                           v-model.number="facets.price_max" @change="applyFacets">
                </span>

                <span class="it-facet-group">
                    <span class="it-facet-label" title="Margen sobre el precio de venta, contra el costo efectivo. Solo productos con costo cargado.">Margen menor a</span>
                    <input type="number" class="it-facet-input" placeholder="%"
                           v-model.number="facets.margin_below" @change="applyFacets">
                </span>

                <button v-if="hasActiveFacets" type="button"
                        class="it-facet is-clear" @click="clearFacets">
                    Limpiar filtros
                </button>
            </div>

            <div class="data-table-visible-columns">                
                <el-dropdown v-if="selected.length > 0">
                  <el-button aria-expanded="false"
                    class="dropdown-toggle me-2"
                    data-toggle="dropdown"
                    type="button">
                    Acciones masivas
                    <i class="el-icon-arrow-down el-icon--right"></i>
                  </el-button>
                  <el-dropdown-menu slot="dropdown">
                    <el-dropdown-item @click.native="clickDeleteSelected">Eliminar</el-dropdown-item>
                    <el-dropdown-item @click.native="clickRetireSelected">Retirar del sistema</el-dropdown-item>
                    <el-dropdown-item @click.native="duplicateSelected">Duplicar</el-dropdown-item>

                    <!-- Solo si TODOS los seleccionados están habilitados -->
                    <el-dropdown-item
                      v-if="showDisable"
                      @click.native="clickDisableSelected">
                      Inhabilitar
                    </el-dropdown-item>

                    <!-- Solo si TODOS los seleccionados están inhabilitados -->
                    <el-dropdown-item
                      v-if="showEnable"
                      @click.native="clickEnableSelected">
                      Habilitar
                    </el-dropdown-item>

                    <el-dropdown-item divided @click.native="bulkChannel('store', true)">
                      🛍️ Publicar en tienda online
                    </el-dropdown-item>
                    <el-dropdown-item @click.native="bulkChannel('store', false)">
                      Retirar de tienda online
                    </el-dropdown-item>
                    <el-dropdown-item divided @click.native="bulkChannel('marketplace', true)">
                      🌐 Publicar en Marketplace ebaemy
                    </el-dropdown-item>
                    <el-dropdown-item @click.native="bulkChannel('marketplace', false)">
                      Retirar de Marketplace
                    </el-dropdown-item>
                  </el-dropdown-menu>
                </el-dropdown>
                <el-dropdown :hide-on-click="false">
                    <el-button type="secondary">
                        Mostrar columnas<i
                            class="el-icon-arrow-down el-icon--right"
                        ></i>
                    </el-button>
                    <el-dropdown-menu slot="dropdown">
                        <el-dropdown-item
                            v-for="(column, index) in columnsComputed"
                            :key="index"
                        >
                            <el-checkbox
                                v-if="
                                    column.title !== undefined &&
                                        column.visible !== undefined
                                "
                                v-model="column.visible"
                                @change="saveColumnVisibility"
                                >{{ column.title }}
                            </el-checkbox>
                        </el-dropdown-item>
                    </el-dropdown-menu>
                </el-dropdown>
            </div>
            <div class="card-body">
                <data-table ref="DataTable" :productType="type" :resource="resource" :sort-field="sortField" :sort-direction="sortDirection" :showProductFilter="type !== 'ZZ'" :showChannelFilter="false" :extra-filters="facets" @sort-change="handleSortChange" @records-changed="handleRecordsChanged" @channel-filter-change="onChannelFilterChange">
                    <tr slot="heading" width="100%" slot-scope="{ sort }">
                        <th class="text-center" style="width: 34px;">
                            <el-checkbox
                                :value="allSelectedInView"
                                @change="toggleSelectAll"
                            ></el-checkbox>
                        </th>
                        <th class="text-end" style="max-width: 83px;">ID</th>
                        <th class="text-end">Cód. Interno</th>
                        <th>Unidad</th>
                        <th>Imagen</th>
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
                        <th v-if="columns.description.visible">Descripción</th>
                        <th v-if="columns.model.visible">Modelo</th>
                        <th v-if="columns.brand.visible">Marca</th>
                        <th class="text-end" v-if="columns.item_code.visible">
                            Cód. SUNAT
                        </th>
                        <th
                            class="text-end"
                            v-if="
                                columns.sanitary !== undefined &&
                                    columns.sanitary.visible === true
                            "
                        >
                            R.S.
                        </th>
                        <th
                            v-if="
                                columns.cod_digemid !== undefined &&
                                    columns.cod_digemid.visible === true
                            "
                        >
                            DIGEMID
                        </th>
                        <template v-if="typeUser == 'admin'">
                            <th class="text-center">Historial</th>
                        </template>
                        <th class="text-start">Stock</th>
                        <th
                            v-if="
                                columns.extra_data !== undefined &&
                                    columns.extra_data.visible === true
                            "
                            class="text-center"
                        >
                            Stock por datos extra
                        </th>
                        <th class="text-end">P.Unitario (Venta)</th>
                        <th
                            v-if="
                                typeUser != 'seller' &&
                                    columns.purchase_unit_price.visible
                            "
                            class="text-end"
                        >
                            P.Unitario (Compra)
                        </th>
                        <th
                            v-if="columns.real_unit_price.visible"
                            class="text-end"
                        >
                            P. venta
                        </th>
                        <th class="text-start">Tiene Igv (Venta)</th>
                        <th
                            v-if="columns.purchase_has_igv_description.visible"
                            class="text-start"
                        >
                            Tiene Igv (Compra)
                        </th>
                        <th class="text-end"></th>
                    </tr>

                    <tr></tr>
                    <!-- El slot-scope vive en un <template> y no en el <tr> para
                         poder emitir DOS filas por producto: la del producto y,
                         cuando se despliega, la de sus variantes. -->
                    <template slot-scope="{ index, row }">
                    <tr valign="middle"
                        :class="{ disable_color: !row.active }"
                    >
                        <td>
                          <el-checkbox
                            :value="selected.includes(row.id)"
                            @change="handleSelectionChange(row)"
                          ></el-checkbox>
                        </td>
                        <td class="text-end">{{ row.id }}</td>
                        <td class="text-end">{{ row.internal_id }}</td>
                        <td>{{ row.unit_type_id }}</td>
                        <td>
                            <img
                                :src="row.image_url_small"
                                style="object-fit: contain;"
                                alt
                                width="32px"
                                height="32px"
                            />
                        </td>
                        <td>
                            {{ row.description }}
                            <!-- Sello «ficha incompleta»: solo aparece si falta algo que
                                 impide venderse en línea (foto, descripción, categoría MP).
                                 Al tocarlo abre el producto. -->
                            <span v-if="row.ficha_faltan && row.ficha_faltan.length" class="fi-badges">
                                <a v-for="f in row.ficha_faltan" :key="f" href="#" class="fi-badge"
                                   :title="fichaFaltaTitulo(f)"
                                   @click.prevent="clickCreate(row.id)">{{ fichaFaltaTexto(f) }}</a>
                            </span>
                            <!-- La etiqueta pasa a ser el disparador: antes decía
                                 "Variantes" y no llevaba a ningún sitio, porque el
                                 listado no recibía ninguna. Ahora resume y despliega. -->
                            <a v-if="row.has_variants" href="#"
                               class="it-variants-toggle"
                               :class="{ 'is-open': expandedItemId === row.id }"
                               @click.prevent="toggleVariants(row)"
                               :title="variantsSummaryTitle(row)">
                                <i :class="expandedItemId === row.id ? 'fa fa-caret-down' : 'fa fa-caret-right'"></i>
                                {{ variantsSummaryLabel(row) }}
                            </a>
                            <div style="margin-top:3px;display:flex;flex-wrap:wrap;gap:3px">
                                <el-tooltip v-if="row.apply_store" content="Publicado en tu tienda online" placement="top">
                                    <span style="display:inline-flex;align-items:center;gap:3px;font-size:10px;padding:2px 6px;background:#ecfdf5;color:#065f46;border-radius:4px;font-weight:500">🛍️ Tienda</span>
                                </el-tooltip>
                                <template v-if="row.marketplace_publishable">
                                    <el-tooltip v-if="row.mp_status === 'active'" content="Publicado en Marketplace ebaemy" placement="top">
                                        <span style="display:inline-flex;align-items:center;gap:3px;font-size:10px;padding:2px 6px;background:#ede9fe;color:#5b21b6;border-radius:4px;font-weight:500">🌐 Marketplace</span>
                                    </el-tooltip>
                                    <el-tooltip v-else-if="row.mp_status === 'pending' || !row.mp_status" content="Pendiente de aprobación en Marketplace" placement="top">
                                        <span style="display:inline-flex;align-items:center;gap:3px;font-size:10px;padding:2px 6px;background:#fef3c7;color:#92400e;border-radius:4px;font-weight:500">⏳ Pendiente MP</span>
                                    </el-tooltip>
                                    <el-tooltip v-else-if="row.mp_status === 'paused'" content="Pausado en Marketplace" placement="top">
                                        <span style="display:inline-flex;align-items:center;gap:3px;font-size:10px;padding:2px 6px;background:#f3f4f6;color:#374151;border-radius:4px;font-weight:500">⏸️ MP pausado</span>
                                    </el-tooltip>
                                    <el-tooltip v-else-if="row.mp_status === 'rejected'" :content="'Rechazado: ' + (row.rejection_reason || 'sin motivo')" placement="top">
                                        <span style="display:inline-flex;align-items:center;gap:3px;font-size:10px;padding:2px 6px;background:#fee2e2;color:#991b1b;border-radius:4px;font-weight:500">❌ MP rechazado</span>
                                    </el-tooltip>
                                </template>
                                <!-- Estado en Saga Falabella (canal externo, distinto del Marketplace ebaemy) -->
                                <template v-if="row.saga_status">
                                    <el-tooltip v-if="row.saga_status === 'error' || row.saga_qc === 'rejected'" content="Saga Falabella: error / rechazado. Revisa Configuración → Marketplace → Ver productos." placement="top">
                                        <span style="display:inline-flex;align-items:center;gap:3px;font-size:10px;padding:2px 6px;background:#fee2e2;color:#991b1b;border-radius:4px;font-weight:500">🔴 Saga</span>
                                    </el-tooltip>
                                    <el-tooltip v-else-if="row.saga_status === 'pending' || row.saga_qc === 'queued' || row.saga_qc === 'processing'" content="Saga Falabella: pendiente / en revisión (QC)" placement="top">
                                        <span style="display:inline-flex;align-items:center;gap:3px;font-size:10px;padding:2px 6px;background:#fef3c7;color:#92400e;border-radius:4px;font-weight:500">🟡 Saga</span>
                                    </el-tooltip>
                                    <el-tooltip v-else-if="row.saga_status === 'synced'" :content="row.saga_qc === 'live' ? 'Publicado en Saga Falabella' : 'En Saga Falabella (sincronizado)'" placement="top">
                                        <span style="display:inline-flex;align-items:center;gap:3px;font-size:10px;padding:2px 6px;background:#dcfce7;color:#166534;border-radius:4px;font-weight:500">🟢 Saga</span>
                                    </el-tooltip>
                                </template>
                            </div>
                        </td>
                        <td v-if="columns.description.visible">
                            {{ row.name }}
                        </td>
                        <td v-if="columns.model.visible">{{ row.model }}</td>
                        <td v-if="columns.brand.visible">{{ row.brand }}</td>
                        <td class="text-end" v-if="columns.item_code.visible">
                            {{ row.item_code }}
                        </td>
                        <td
                            v-if="
                                columns.sanitary !== undefined &&
                                    columns.sanitary.visible === true
                            "
                        >
                            {{ row.sanitary }}
                        </td>
                        <td
                            class="text-end"
                            v-if="
                                columns.cod_digemid !== undefined &&
                                    columns.cod_digemid.visible === true
                            "
                        >
                            {{ row.cod_digemid }}
                        </td>

                        <template v-if="typeUser == 'admin'">
                            <td class="text-center">
                                <button
                                    class="btn waves-effect waves-light btn-xs btn-primary"
                                    type="button"
                                    @click.prevent="clickHistory(row.id)"
                                >
                                    <i class="fa fa-history"></i>
                                </button>
                            </td>
                        </template>

                        <td>
                            <div
                                v-if="config.product_only_location == true"
                                :class="{
                                    'text-danger': row.stock < row.stock_min
                                }"
                            >
                                {{ row.stock }}
                            </div>
                            <div v-else>
                                <template
                                    v-if="
                                        typeUser == 'seller' &&
                                            row.unit_type_id != 'ZZ'
                                    "
                                    ><span
                                        :class="{
                                            'text-danger':
                                                row.stock < row.stock_min
                                        }"
                                        >{{ row.stock }}</span
                                    >
                                </template>
                                <template
                                    v-else-if="
                                        typeUser != 'seller' &&
                                            row.unit_type_id != 'ZZ'
                                    "
                                >
                                    <button
                                        class="btn waves-effect waves-light btn-xs btn-info"
                                        type="button"
                                        @click.prevent="
                                            clickWarehouseDetail(
                                                row.warehouses,
                                                row.item_unit_types
                                            )
                                        "
                                    >
                                        <i class="fa fa-search"></i>
                                    </button>
                                </template>
                            </div>
                            <!-- <template v-for="item in row.warehouses">
                                <template>{{item.stock}} - {{item.warehouse_description}}</template><br>
                            </template> -->

                            <!-- <br/>Mín:{{ row.stock_min }} -->
                        </td>
                        <td
                            v-if="
                                columns.extra_data !== undefined &&
                                    columns.extra_data.visible === true
                            "
                            class="text-center"
                        >
                            <template
                                v-if="
                                    config.show_extra_info_to_item &&
                                        (row.stock_by_extra.total !== null ||
                                            row.stock_by_extra.colors !==
                                                null ||
                                            row.stock_by_extra.CatItemSize !==
                                                null ||
                                            row.stock_by_extra.CatItemStatus !==
                                                null ||
                                            row.stock_by_extra
                                                .CatItemUnitBusiness !== null ||
                                            row.stock_by_extra
                                                .CatItemMoldCavity !== null ||
                                            row.stock_by_extra
                                                .CatItemPackageMeasurement !==
                                                null ||
                                            row.stock_by_extra
                                                .CatItemUnitsPerPackage !==
                                                null ||
                                            row.stock_by_extra
                                                .CatItemMoldProperty !== null ||
                                            row.stock_by_extra
                                                .CatItemProductFamily !== null)
                                "
                            >
                                <button
                                    class="btn waves-effect waves-light btn-xs btn-primary"
                                    type="button"
                                    @click.prevent="clickStockItems(row)"
                                >
                                    <i class="fa fa-database"></i>
                                </button>
                            </template>
                        </td>
                        <td class="text-end">{{ row.sale_unit_price }}</td>
                        <td
                            v-if="
                                typeUser != 'seller' &&
                                    columns.purchase_unit_price.visible
                            "
                            class="text-end"
                        >
                            {{ row.purchase_unit_price }}
                        </td>
                        <td
                            v-if="columns.real_unit_price.visible"
                            class="text-end"
                        >
                            {{ row.sale_unit_price_with_igv }}
                        </td>
                        <td class="text-start">
                            {{ row.has_igv_description }}
                        </td>
                        <td
                            v-if="columns.purchase_has_igv_description.visible"
                            class="text-start"
                        >
                            {{ row.purchase_has_igv_description }}
                        </td>
                        <td class="text-end">
                            <el-dropdown trigger="click">
                                <button
                                    id="dropdownMenuButton"
                                    aria-expanded="false"
                                    aria-haspopup="true"
                                    class="btn btn-default btn-sm btn-dropdown-toggle"
                                    type="button"
                                >
                                    <i class="fas fa-ellipsis-v"></i>
                                    <i class="fas fa-ellipsis-h" style="display: none;"></i>
                                </button>
                                <el-dropdown-menu slot="dropdown">
                                  <template v-if="typeUser === 'admin'">                                    
                                    <el-dropdown-item
                                      @click.native.prevent="clickCreate(row.id)"
                                    >
                                      <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-edit me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M7 7h-1a2 2 0 0 0 -2 2v9a2 2 0 0 0 2 2h9a2 2 0 0 0 2 -2v-1" /><path d="M20.385 6.585a2.1 2.1 0 0 0 -2.97 -2.97l-8.415 8.385v3h3l8.385 -8.415z" /><path d="M16 5l3 3" /></svg>
                                      Editar
                                    </el-dropdown-item>
                                
                                    <el-dropdown-item
                                      @click.native.prevent="clickPrintBarcode(row)"
                                      class="d-flex align-items-center justify-content-between"
                                    >
                                      <span class="d-flex align-items-center me-5">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-tags me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M3 8v4.172a2 2 0 0 0 .586 1.414l5.71 5.71a2.41 2.41 0 0 0 3.408 0l3.592 -3.592a2.41 2.41 0 0 0 0 -3.408l-5.71 -5.71a2 2 0 0 0 -1.414 -.586h-4.172a2 2 0 0 0 -2 2z" /><path d="M18 19l1.592 -1.592a4.82 4.82 0 0 0 0 -6.816l-4.592 -4.592" /><path d="M7 10h-.01" /></svg>
                                        Etiquetas
                                      </span>
                                
                                      <el-tooltip
                                        effect="dark"
                                        content="Generar código de barras"
                                        placement="top-start"
                                      >
                                        <button
                                          class="position-relative btn barcode d-flex align-items-center justify-content-center"
                                          @click.stop.prevent="clickBarcode(row)"
                                        >
                                          <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20"
                                            viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                            stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path stroke="none" d="M0 0h24v24H0z" fill="none"/>
                                            <path d="M4 7v-1a2 2 0 0 1 2 -2h2" />
                                            <path d="M4 17v1a2 2 0 0 0 2 2h2" />
                                            <path d="M16 4h2a2 2 0 0 1 2 2v1" />
                                            <path d="M16 20h2a2 2 0 0 0 2 -2v-1" />
                                            <path d="M5 11h1v2h-1z" />
                                            <path d="M10 11l0 2" />
                                            <path d="M14 11h1v2h-1z" />
                                            <path d="M19 11l0 2" />
                                          </svg>
                                        </button>
                                      </el-tooltip>
                                    </el-dropdown-item>
                                
                                    <el-dropdown-item
                                      @click.native.prevent="duplicate(row.id)"
                                    >
                                      <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-copy me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M7 7m0 2.667a2.667 2.667 0 0 1 2.667 -2.667h8.666a2.667 2.667 0 0 1 2.667 2.667v8.666a2.667 2.667 0 0 1 -2.667 -2.667z" /><path d="M4.012 16.737a2.005 2.005 0 0 1 -1.012 -1.737v-10c0 -1.1 .9 -2 2 -2h10c.75 0 1.158 .385 1.5 1" /></svg>
                                      Duplicar
                                    </el-dropdown-item>

                                    <el-dropdown-item v-if="row.apply_store && row.slug" @click.native.prevent="openInStore(row)">
                                      <span style="margin-right:6px">🛍️</span>
                                      Ver en Tienda online
                                    </el-dropdown-item>

                                    <el-dropdown-item v-if="row.marketplace_publishable && row.mp_status === 'active'" @click.native.prevent="openInMarketplace(row)">
                                      <span style="margin-right:6px">🌐</span>
                                      Ver en Marketplace
                                    </el-dropdown-item>

                                    <el-dropdown-item divided />
                                
                                    <el-dropdown-item
                                      v-if="row.active"
                                      @click.native.prevent="clickDisable(row.id)"
                                    >
                                      <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-ban me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M12 12m-9 0a9 9 0 1 0 18 0a9 9 0 1 0 -18 0" /><path d="M5.7 5.7l12.6 12.6" /></svg>
                                      Inhabilitar
                                    </el-dropdown-item>
                                
                                    <el-dropdown-item
                                      v-else
                                      @click.native.prevent="clickEnable(row.id)"
                                    >
                                      <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-circle-check me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M12 12m-9 0a9 9 0 1 0 18 0a9 9 0 1 0 -18 0" /><path d="M9 12l2 2l4 -4" /></svg>
                                      Habilitar
                                    </el-dropdown-item>
                                
                                    <!-- Retirar: lo deja inactivo y además lo saca de la
                                         tienda y del marketplace de una vez. -->
                                    <el-dropdown-item
                                      v-if="row.active || row.apply_store || row.marketplace_publishable"
                                      @click.native.prevent="clickRetire(row.id)"
                                    >
                                      <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M12 12m-9 0a9 9 0 1 0 18 0a9 9 0 1 0 -18 0" /><path d="M9 12l6 0" /></svg>
                                      Retirar del sistema
                                    </el-dropdown-item>

                                    <el-dropdown-item
                                      @click.native.prevent="clickDelete(row.id)"
                                      class="text-danger option-delete"
                                    >
                                      <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="icon icon-tabler icons-tabler-outline icon-tabler-trash me-2"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><path d="M4 7l16 0" /><path d="M10 11l0 6" /><path d="M14 11l0 6" /><path d="M5 7l1 12a2 2 0 0 0 2 2h8a2 2 0 0 0 2 -2l1 -12" /><path d="M9 7v-3a1 1 0 0 1 1 -1h4a1 1 0 0 1 1 1v3" /></svg>
                                      Eliminar
                                    </el-dropdown-item>
                                  </template>
                                </el-dropdown-menu>
                            </el-dropdown>
                        </td>
                    </tr>

                    <!-- ── Variantes del producto ───────────────────────────
                         El resumen (cuántas, rango de precio, stock) viaja con
                         la fila; el detalle se pide al desplegar contra el
                         endpoint que ya existía, para no cargar miles de
                         variantes que nadie va a mirar. -->
                    <tr v-if="row.has_variants && expandedItemId === row.id" :key="`v-${row.id}`">
                        <td :colspan="100" class="it-variants-cell">
                            <div v-if="loadingVariants" class="it-variants-loading">
                                Cargando variantes…
                            </div>
                            <table v-else-if="(expandedVariants || []).length" class="it-variants-table">
                                <thead>
                                    <tr>
                                        <th>Variante</th>
                                        <th>SKU</th>
                                        <th>Cód. barras</th>
                                        <th class="text-end">Costo</th>
                                        <th class="text-end">Precio</th>
                                        <th class="text-end">Stock</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="v in expandedVariants" :key="v.id"
                                        :class="{ 'it-variant-match': matchesSearch(v) }">
                                        <td>{{ v.display_name }}</td>
                                        <td>{{ v.sku || '—' }}</td>
                                        <td>{{ v.barcode || '—' }}</td>
                                        <td class="text-end">
                                            {{ v.purchase_unit_price !== null ? formatNumber(v.purchase_unit_price) : 'hereda' }}
                                        </td>
                                        <td class="text-end">
                                            {{ v.sale_unit_price !== null ? formatNumber(v.sale_unit_price) : 'hereda' }}
                                        </td>
                                        <td class="text-end" :class="{ 'it-variant-zero': v.stock <= 0 }">
                                            {{ v.stock }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                            <div v-else class="it-variants-loading">
                                Este producto está marcado con variantes pero no tiene ninguna activa.
                            </div>
                        </td>
                    </tr>
                    </template>
                </data-table>
            </div>

            <items-form
                :recordId="recordId"
                :showDialog.sync="showDialog"
                :type="type"
            ></items-form>

            <items-import :showDialog.sync="showImportDialog"></items-import>
            <items-export :showDialog.sync="showExportDialog"></items-export>
            <items-export-wp
                :showDialog.sync="showExportWpDialog"
            ></items-export-wp>

            <items-export-barcode
                :showDialog.sync="showExportBarcodeDialog"
            ></items-export-barcode>

            <items-export-extra
                :showDialog.sync="showExportExtraDialog"
            ></items-export-extra>
            <warehouses-detail
                :item_unit_types="item_unit_types"
                :showDialog.sync="showWarehousesDetail"
                :warehouses="warehousesDetail"
            >
            </warehouses-detail>

            <items-import-list-price
                :showDialog.sync="showImportListPriceDialog"
            ></items-import-list-price>

            <items-import-extra-info
                :showDialog.sync="showImportExtraWithExtraInfo"
            ></items-import-extra-info>

            <items-import-update-price
                :showDialog.sync="showImporUpdatePrice"
            ></items-import-update-price>

            <items-import-tags
                :showDialog.sync="showDialogTagsExports"
            ></items-import-tags>

            <!--
            : false,
            show_extra_info_to_item
            -->
            <tenant-item-aditional-info-modal
                :item="recordItem"
                :showDialog.sync="showDialogItemStock"
            ></tenant-item-aditional-info-modal>
            <items-history
                :recordId="recordId"
                :showDialog.sync="showDialogHistory"
            >
            </items-history>
            <items-export-bartender
                :configuration="configuration"
                :showDialog.sync="showExportBartenderDialog"
            ></items-export-bartender>
        </div>
    </div>
</template>
<style>
/* ── Filtros de negocio ──────────────────────────────────────────────── */
.it-facets {
    display: flex; flex-wrap: wrap; align-items: center; gap: 6px;
    padding: 10px 12px; border-bottom: 1px solid #e9edf0;
}
.it-facet {
    font-size: 11.5px; font-weight: 500; line-height: 1.4;
    padding: 4px 10px; border-radius: 999px;
    border: 1px solid #d9e0e4; background: #fff; color: #47555e;
    cursor: pointer; transition: background .12s, color .12s, border-color .12s;
}
.it-facet:hover { background: #f1f5f7; }
.it-facet.is-on { background: #0a5260; border-color: #0a5260; color: #fff; }
.it-facet.is-clear { border-style: dashed; color: #8a5a09; }
.it-facet-group {
    display: inline-flex; align-items: center; gap: 4px;
    padding: 2px 8px 2px 10px; border: 1px solid #d9e0e4; border-radius: 999px;
}
.it-facet-label { font-size: 11px; color: #7a8892; white-space: nowrap; }
.it-facet-input {
    width: 66px; font-size: 11.5px; padding: 2px 6px;
    border: none; border-bottom: 1px solid #e3e9ec; background: transparent;
    text-align: right;
}
.it-facet-input:focus { outline: none; border-bottom-color: #0a5260; }

@media (max-width: 767px) {
    /* Las facetas hacen scroll horizontal propio en vez de apilarse en cuatro
       líneas y empujar la tabla fuera de la primera pantalla. */
    .it-facets { flex-wrap: nowrap; overflow-x: auto; padding: 8px 10px; }
    .it-facet, .it-facet-group { flex: none; }
}

/* ── Variantes en el listado ─────────────────────────────────────────── */
/* ── Sello «ficha incompleta» ── */
.fi-badges { display: inline-flex; flex-wrap: wrap; gap: 4px; margin-left: 6px; vertical-align: middle; }
.fi-badge { display: inline-block; font-size: 10.5px; font-weight: 600; line-height: 1; padding: 3px 7px; border-radius: 999px;
            background: #fffbeb; border: 1px solid #fcd34d; color: #92400e; text-decoration: none; white-space: nowrap; }
.fi-badge:hover { background: #fef3c7; color: #78350f; text-decoration: none; }
.it-variants-toggle {
    display: inline-flex; align-items: center; gap: 4px;
    margin-left: 6px; vertical-align: middle;
    font-size: 10px; font-weight: 600; line-height: 1.4;
    padding: 2px 7px; border-radius: 4px;
    background: #eef2ff; color: #3730a3; text-decoration: none;
    white-space: nowrap;
}
.it-variants-toggle:hover { background: #e0e7ff; color: #312e81; text-decoration: none; }
.it-variants-toggle.is-open { background: #3730a3; color: #fff; }
.it-variants-toggle i { font-size: 11px; }

.it-variants-cell { background: #f8fafc; padding: 10px 14px !important; }
.it-variants-loading { font-size: 12px; color: #64748b; padding: 6px 2px; }

.it-variants-table { width: 100%; margin: 0; font-size: 12px; background: transparent; }
.it-variants-table th {
    font-size: 10px; text-transform: uppercase; letter-spacing: .04em;
    color: #64748b; font-weight: 600; padding: 4px 8px;
    border-bottom: 1px solid #e2e8f0; white-space: nowrap;
}
.it-variants-table td { padding: 5px 8px; border-bottom: 1px solid #eef2f6; color: #334155; }
.it-variants-table tr:last-child td { border-bottom: none; }
.it-variant-zero { color: #dc2626; font-weight: 600; }
/* La variante que casó con lo buscado: al escanear el código de una talla el
   resultado es el producto padre, y sin esto habría que buscarla a ojo. */
.it-variant-match td { background: #fef9c3; }

@media (max-width: 767px) {
    /* La tabla interna se desborda en móvil: scroll propio, nunca del body. */
    .it-variants-cell { overflow-x: auto; }
    .it-variants-table { min-width: 520px; }
}
.dropdown-menu.show {
    max-height: 130px;
}
.btn-icon{
    border-radius: 8px;
    padding: 2px !important;
    line-height: normal;
    width: 23px;
    height: 23px;
}
/* Chips clickeables del widget stats por canal */
.cs-chip {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 5px 11px;
    background: #f9fafb;
    border: 1px solid #e5e7eb;
    border-radius: 999px;
    font-size: 12px;
    color: #374151;
    text-decoration: none;
    transition: all .15s;
    cursor: pointer;
    user-select: none;
}
.cs-chip:hover { background: #f3f4f6; border-color: #d1d5db; color: #111827; text-decoration: none; }
.cs-chip strong { font-weight: 700; color: #111827; }
.cs-chip--warn   { background: #fffbeb; border-color: #fcd34d; color: #92400e; }
.cs-chip--warn strong { color: #78350f; }
.cs-chip--danger { background: #fef2f2; border-color: #fca5a5; color: #991b1b; }
.cs-chip--danger strong { color: #7f1d1d; }
.cs-chip--muted  { background: #f3f4f6; color: #6b7280; }
.cs-chip--active {
    background: #0f8a82;
    border-color: #0f8a82;
    color: #fff;
    box-shadow: 0 2px 6px -1px rgba(15,138,130,.35);
}
.cs-chip--active strong { color: #fff; }
</style>
<script>
import ItemsForm from "./form.vue";
import FeatureTour from "../../../components/FeatureTour.vue";
import WarehousesDetail from "./partials/warehouses.vue";
import ItemsImport from "./import.vue";
import ItemsImportListPrice from "./partials/import_list_price.vue";
import ItemsImportExtraInfo from "./partials/import_list_extra_info.vue";
// resources/js/views/tenant/items/partials/import_list_extra_info.vue
import ItemsExport from "./partials/export.vue";
import ItemsExportWp from "./partials/export_wp.vue";
import ItemsExportBarcode from "./partials/export_barcode.vue";
import ItemsExportExtra from "./partials/export_extra.vue";
import DataTable from "../../../components/DataTable.vue";
import { deletable } from "../../../mixins/deletable";
import { itemRemoval } from "../../../mixins/itemRemoval";
import ItemsHistory from "@viewsModuleItem/items/history.vue";
import { mapActions, mapState } from "vuex";
import ItemsImportUpdatePrice from "./partials/update_prices.vue";
import ItemsImportTags from "./partials/export_tag.vue";
import ItemsExportBartender from "./partials/export_bartender.vue";

export default {
    props: ["configuration", "typeUser", "type"],
    mixins: [deletable, itemRemoval],
    components: {
        ItemsForm,
        FeatureTour,
        ItemsImport,
        ItemsExport,
        ItemsExportWp,
        ItemsExportBarcode,
        ItemsExportExtra,
        DataTable,
        WarehousesDetail,
        ItemsImportListPrice,
        ItemsImportExtraInfo,
        ItemsHistory,
        ItemsImportTags,
        ItemsImportUpdatePrice,
        ItemsExportBartender
    },
    data() {
        return {
            selected: [],
            selectedMeta: {},
            visibleRows: [],

            // Facetas de negocio. Se mandan al backend por la prop extraFilters
            // del DataTable; las claves vacías se descartan allí.
            facets: {
                out_of_stock:             false,
                any_variant_out_of_stock: false,
                low_stock:                false,
                has_variants:             null,
                price_min:                null,
                price_max:                null,
                margin_below:             null,
            },

            // Fila de variantes desplegada. Solo una a la vez: abrir otra cierra
            // la anterior, para que la tabla no crezca sin control con productos
            // de 24 combinaciones.
            expandedItemId:   null,
            expandedVariants: [],
            loadingVariants:  false,

            channelStats: { total: 0, in_store: 0, in_marketplace: 0, pending_mp: 0, paused_mp: 0, rejected_mp: 0, unpublished: 0, no_description: 0, in_saga: 0, saga_pending: 0, saga_error: 0 },
            activeChannel: 'all',
            tourDescripcionSteps: [{
                target: '.cs-chip--nodesc',
                title: 'Productos sin descripción',
                body: 'Estos productos están publicados pero no tienen texto, y Google casi nunca los muestra. Toca aquí para verlos. Dentro de cada uno, bajo «Descripción del producto», el botón «Redactar un borrador por mí» te propone el texto a partir del nombre, la categoría y los atributos: revísalo, úsalo y guarda.',
            }],
            can_add_new_product: false,
            showDialog: false,
            showImportDialog: false,
            showExportDialog: false,
            showExportWpDialog: false,
            showExportBarcodeDialog: false,
            showExportBartenderDialog: false,
            showExportExtraDialog: false,
            showDialogTagsExports: false,
            showImportListPriceDialog: false,
            showImportExtraWithExtraInfo: false,
            showImporUpdatePrice: false,
            showWarehousesDetail: false,
            resource: "items",
            recordId: null,
            recordItem: {},
            warehousesDetail: [],
            columns: {
                description: {
                    title: "Descripción",
                    visible: false
                },
                item_code: {
                    title: "Cód. SUNAT",
                    visible: false
                },
                purchase_unit_price: {
                    title: "P.Unitario (Compra)",
                    visible: false
                },
                purchase_has_igv_description: {
                    title: "Tiene Igv (Compra)",
                    visible: false
                },
                model: {
                    title: "Modelo",
                    visible: false
                },
                brand: {
                    title: "Marca",
                    visible: false
                },
                sanitary: {
                    title: "N° Sanitario",
                    visible: false
                },
                cod_digemid: {
                    title: "DIGEMID",
                    visible: false
                },
                real_unit_price: {
                    title:
                        "Mostrar el precio de venta total (con el cálculo IGV)",
                    visible: false
                },
                extra_data: {
                    title: "Stock Por datos extra",
                    visible: false
                }
            },
            item_unit_types: [],
            titleTopBar: "",
            title: "",
            showDialogHistory: false,
            showDialogItemStock: false,
            sortField: localStorage.getItem('itemSortField') || 'id',
            sortDirection: localStorage.getItem('itemSortDirection') || 'desc',
        };
    },
    created() {
        this.loadColumnVisibility();
        this.$store.commit("setConfiguration", this.configuration);
        this.loadConfiguration();

        if (this.config.is_pharmacy !== true) {
            delete this.columns.sanitary;
            delete this.columns.cod_digemid;
        }
        if (this.config.show_extra_info_to_item !== true) {
            delete this.columns.extra_data;
        }
        if (this.type === "ZZ") {
            this.titleTopBar = "Servicios";
            this.title = "Listado de servicios";
        } else {
            this.titleTopBar = "Productos";
            this.title = "Listado de productos";
        }
        this.$http.get(`/configurations/record`).then(response => {
            this.$store.commit("setConfiguration", response.data.data);
            //this.config = response.data.data;
        });
        this.canCreateProduct();
        this.getItems();
        this.loadChannelStats();

        try {
            const allowed = ['all', 'in_store', 'in_marketplace', 'pending_mp', 'paused_mp', 'rejected_mp', 'unpublished', 'no_description', 'in_saga', 'saga_pending', 'saga_error']
            const qs = new URLSearchParams(window.location.search)
            const qsChannel = qs.get('channel')
            if (qsChannel && allowed.includes(qsChannel)) {
                this.activeChannel = qsChannel
            } else {
                const storedChannel = localStorage.getItem(`datatable_channel_filter:${this.resource}`)
                if (allowed.includes(storedChannel)) this.activeChannel = storedChannel
            }
        } catch (e) {}

        this.$eventHub.$on('reloadData', () => this.loadChannelStats());

        this.filterDisabled = localStorage.getItem('filterDisabled') || 'all'
    },
    computed: {
        ...mapState([
            "config",
            "colors",
            "CatItemSize",
            "CatItemMoldCavity",
            "CatItemMoldProperty",
            "CatItemUnitBusiness",
            "CatItemStatus",
            "CatItemPackageMeasurement",
            "CatItemProductFamily",
            "CatItemUnitsPerPackage"
        ]),
        hasActiveFacets() {
            const f = this.facets;
            return !!(f.out_of_stock || f.any_variant_out_of_stock || f.low_stock
                || f.has_variants !== null
                || (f.price_min !== null && f.price_min !== '')
                || (f.price_max !== null && f.price_max !== '')
                || (f.margin_below !== null && f.margin_below !== ''));
        },
        columnsComputed: function() {
            return this.columns;
        },
        itemUrl() {
            return this.type === "ZZ" ? "/services" : "/items";
        },
        selectedEnabledCount() {
          return this.selected.reduce((acc, id) => {
            const meta = this.selectedMeta[id];
            return acc + (meta && meta.active ? 1 : 0);
          }, 0);
        },
        selectedDisabledCount() {
          return this.selected.reduce((acc, id) => {
            const meta = this.selectedMeta[id];
            // active === false => inhabilitado
            return acc + (meta && meta.active === false ? 1 : 0);
          }, 0);
        },
        showDisable() {
          // Mostrar "Inhabilitar" solo si TODOS los seleccionados están habilitados
          return this.selected.length > 0 &&
                 this.selectedEnabledCount === this.selected.length &&
                 this.selectedDisabledCount === 0;
        },
        showEnable() {
          // Mostrar "Habilitar" solo si TODOS los seleccionados están inhabilitados
          return this.selected.length > 0 &&
                 this.selectedDisabledCount === this.selected.length &&
                 this.selectedEnabledCount === 0;
        },

        selectedInViewCount() {
            if (!this.visibleRows.length) return 0;
            const visibleIds = new Set(this.visibleRows.map(r => r.id));
            return this.selected.reduce((acc, id) => acc + (visibleIds.has(id) ? 1 : 0), 0);
        },
        allSelectedInView() {
            return this.visibleRows.length > 0 && this.selectedInViewCount === this.visibleRows.length;
        },
        isIndeterminate() {
            return this.selectedInViewCount > 0 && this.selectedInViewCount < this.visibleRows.length;
        },
    },
    methods: {
        // ── Facetas de negocio ───────────────────────────────────────────

        applyFacets() {
            // Volver a la página 1: si estabas en la 7 y el filtro deja 12
            // resultados, la tabla saldría vacía y parecería que no hay nada.
            const dt = this.$refs.DataTable
            if (!dt) return
            dt.pagination.current_page = 1
            dt.getRecords()
        },

        toggleFacet(key) {
            this.facets[key] = !this.facets[key]
            this.applyFacets()
        },

        // Tres estados: con variantes, sin variantes, y sin filtrar. Volver a
        // pulsar el que ya está activo lo quita.
        setVariantFacet(value) {
            this.facets.has_variants = this.facets.has_variants === value ? null : value
            this.applyFacets()
        },

        clearFacets() {
            this.facets = {
                out_of_stock: false, any_variant_out_of_stock: false, low_stock: false,
                has_variants: null, price_min: null, price_max: null, margin_below: null,
            }
            this.applyFacets()
        },

        // ── Variantes en el listado ──────────────────────────────────────

        variantsSummaryLabel(row) {
            const sum = row.variants_summary
            if (!sum || !sum.count) return 'Variantes'

            const precio = sum.price_min === sum.price_max
                ? `S/ ${this.formatNumber(sum.price_min)}`
                : `S/ ${this.formatNumber(sum.price_min)}–${this.formatNumber(sum.price_max)}`

            return `${sum.count} variantes · ${precio}`
        },

        variantsSummaryTitle(row) {
            const sum = row.variants_summary
            if (!sum || !sum.count) return 'Ver variantes'
            return `${sum.count} variantes activas · ${sum.stock} unidades en total. Clic para ver el detalle.`
        },

        toggleVariants(row) {
            if (this.expandedItemId === row.id) {
                this.expandedItemId = null
                this.expandedVariants = []
                return
            }

            this.expandedItemId   = row.id
            this.expandedVariants = []
            this.loadingVariants  = true

            // Endpoint que ya existía para la pestaña de edición. No hacía falta
            // uno nuevo: lo que faltaba era que el listado supiera pedirlo.
            this.$http.get(`/items/${row.id}/variants`)
                .then(({ data }) => { this.expandedVariants = data.variants || [] })
                .catch(() => {
                    this.$message.error('No se pudieron cargar las variantes')
                    this.expandedItemId = null
                })
                .finally(() => { this.loadingVariants = false })
        },

        // Resalta la variante que coincide con lo buscado. Al escanear el código
        // de barras de una talla, el resultado es el producto padre: sin esto
        // habría que buscar a ojo cuál de las 24 filas era.
        matchesSearch(v) {
            // El término vive en el DataTable, no aquí: lo leemos por el ref en
            // vez de duplicar el estado, que se desincronizaría al paginar.
            const dt = this.$refs.DataTable
            const term = ((dt && dt.search && dt.search.value) || '').trim().toLowerCase()
            if (!term) return false
            return (v.sku || '').toLowerCase().includes(term)
                || (v.barcode || '').toLowerCase().includes(term)
        },

        formatNumber(n) {
            return Number(n || 0).toLocaleString('es-PE', {
                minimumFractionDigits: 2, maximumFractionDigits: 2,
            })
        },

        handleRecordsChanged(records) {
            this.visibleRows = Array.isArray(records) ? records : [];
        },
        toggleSelectAll(checked) {
            if (!this.visibleRows.length) return;

            if (checked) {
                this.visibleRows.forEach(row => {
                    if (!this.selected.includes(row.id)) {
                        this.selected.push(row.id);
                    }
                    this.$set(this.selectedMeta, row.id, { active: !!row.active });
                });
                return;
            }

            this.visibleRows.forEach(row => {
                const idx = this.selected.indexOf(row.id);
                if (idx > -1) this.selected.splice(idx, 1);
                if (this.selectedMeta[row.id] !== undefined) this.$delete(this.selectedMeta, row.id);
            });
        },
        reloadTable() {
          localStorage.setItem('filterDisabled', this.filterDisabled)
          this.$refs.DataTable.showDisabled = this.filterDisabled;
          this.$refs.DataTable.getRecords();
        },
        async clickDeleteSelected() {
            const confirmed = await this.confirmAction(
                '¿Eliminar los productos seleccionados? Los que ya figuren en ventas o compras no se pueden borrar y se te dirá cuáles son.',
                'Eliminar productos',
                'Eliminar'
            );

            if (!confirmed) return;

            try {
                const res = await this.$http.post(`${this.resource}/destroyMassive`, {
                    selected: this.selected
                });
                const data = res.data || {};

                if (!data.success) {
                    this.$message.error(data.message || 'No se pudieron eliminar los productos');
                    return;
                }

                // Un lote parcial no es un éxito liso: si algo quedó sin borrar,
                // se avisa en amarillo para que el usuario lo lea y use «Retirar».
                if (data.blocked > 0) {
                    this.$message({ message: data.message, type: 'warning', duration: 10000, showClose: true });
                } else {
                    this.$message.success(data.message);
                }

                this.selected = [];
                this.selectedMeta = {};
                this.$eventHub.$emit("reloadData");
            } catch (error) {
                this.$message.error('No se pudo contactar al servidor para eliminar los productos');
            }
        },
        /** Saca de circulación los seleccionados sin borrar nada del histórico. */
        async clickRetireSelected() {
            const confirmed = await this.confirmAction(
                '¿Retirar los productos seleccionados? Dejarán de verse y de poder venderse, pero se conserva su histórico.',
                'Retirar del sistema',
                'Retirar'
            );

            if (!confirmed) return;

            try {
                const res = await this.$http.post(`${this.resource}/retireMassive`, {
                    selected: this.selected
                });
                const data = res.data || {};

                if (data.success) {
                    this.$message.success(data.message);
                    this.selected = [];
                    this.selectedMeta = {};
                    this.$eventHub.$emit("reloadData");
                } else {
                    this.$message.error(data.message || 'No se pudieron retirar los productos');
                }
            } catch (error) {
                this.$message.error('No se pudo contactar al servidor para retirar los productos');
            }
        },
        clickDisableSelected() {
            return new Promise((resolve) => {
                this.$confirm('¿Desea inhabilitar los registros seleccionados?', 'Inhabilitar', {
                    confirmButtonText: 'Inhabilitar',
                    cancelButtonText: 'Cancelar',
                    type: 'warning'
                }).then(() => {
                    this.$http.post(`${this.resource}/disableMassive`, {
                        selected: this.selected
                    })
                        .then(res => {
                            if(res.data.success) {
                                this.$message.success(res.data.message)
                                this.selected = []
                                this.selectedMeta = {}
                                this.$eventHub.$emit("reloadData")
                                resolve()
                            }else{
                                this.$message.error(res.data.message)
                                resolve()
                            }
                        })
                        .catch(error => {
                            if (error.response.status === 500) {
                                this.$message.error('Error al intentar inhabilitar');
                            } else {
                                console.log(error.response.data.message)
                            }
                        })
                }).catch(error => {
                    console.log(error)
                });
            })
        },
        duplicateSelected() {
            this.selected.forEach(id => this.duplicate(id));
            this.selected = []
            this.selectedMeta = {}
            this.$eventHub.$emit("reloadData")
        },
        clickEnableSelected() {
            return new Promise((resolve) => {
                this.$confirm('¿Desea habilitar los registros seleccionados?', 'Habilitar', {
                    confirmButtonText: 'Habilitar',
                    cancelButtonText: 'Cancelar',
                    type: 'warning'
                }).then(() => {
                    this.$http.post(`${this.resource}/enableMassive`, {
                        selected: this.selected
                    })
                        .then(res => {
                            if(res.data.success) {
                                this.$message.success(res.data.message)
                                this.selected = []
                                this.selectedMeta = {}
                                this.$eventHub.$emit("reloadData")
                                resolve()
                            }else{
                                this.$message.error(res.data.message)
                                resolve()
                            }
                        })
                        .catch(error => {
                            if (error.response.status === 500) {
                                this.$message.error('Error al intentar habilitar');
                            } else {
                                console.log(error.response.data.message)
                            }
                        })
                }).catch(error => {
                    console.log(error)
                });
            })
        },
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
        saveColumnVisibility() {
            localStorage.setItem(
                "columnVisibilityItems",
                JSON.stringify(this.columns)
            );
        },
        loadColumnVisibility() {
            const savedColumns = localStorage.getItem("columnVisibilityItems");
            if (savedColumns) {
                this.columns = JSON.parse(savedColumns);
            }
        },
        ...mapActions(["loadConfiguration"]),
        clickHistory(recordId) {
            this.recordId = recordId;
            this.showDialogHistory = true;
        },
        clickStockItems(row) {
            this.recordItem = row;
            this.showDialogItemStock = true;
        },
        canCreateProduct() {
            if (this.typeUser === "admin") {
                this.can_add_new_product = true;
            } else if (this.typeUser === "seller") {
                if (
                    this.config !== undefined &&
                    this.config.seller_can_create_product !== undefined
                ) {
                    this.can_add_new_product = this.config.seller_can_create_product;
                }
            }
            return this.can_add_new_product;
        },
        duplicate(id) {
            this.$http
                .post(`${this.resource}/duplicate`, { id })
                .then(response => {
                    if (response.data.success) {
                        this.$message.success(
                            "Se guardaron los cambios correctamente."
                        );
                        this.$eventHub.$emit("reloadData");
                    } else {
                        this.$message.error("No se guardaron los cambios");
                    }
                })
                .catch(error => {});
            this.$eventHub.$emit("reloadData");
        },
        clickWarehouseDetail(warehouses, item_unit_types) {
            this.warehousesDetail = warehouses;
            this.item_unit_types = item_unit_types;
            this.showWarehousesDetail = true;
        },
        loadChannelStats() {
            this.$http.get(`/${this.resource}/channel-stats`)
                .then(res => { this.channelStats = res.data })
                .catch(() => {})
        },
        applyChannelFilter(value) {
            this.activeChannel = value
            const dt = this.$refs.DataTable
            if (dt && typeof dt.setChannelFilter === 'function') {
                dt.setChannelFilter(value)
            }
        },
        onChannelFilterChange(value) {
            // Evento del DataTable (selector toolbar o localStorage restore).
            this.activeChannel = value || 'all'
        },
        openInStore(row) {
            if (row && row.slug) window.open('/item/' + row.slug, '_blank', 'noopener')
        },
        openInMarketplace(row) {
            const q = encodeURIComponent(row.description || row.name || '')
            window.open('https://ebaemy.com/marketplace?q=' + q, '_blank', 'noopener')
        },
        bulkChannel(channel, enabled) {
            if (!this.selected.length) return
            const labels = {
                store: enabled ? 'publicar en tienda online' : 'retirar de tienda online',
                marketplace: enabled ? 'publicar en Marketplace ebaemy' : 'retirar de Marketplace',
            }
            const label = labels[channel]
            this.$confirm(`¿${labels[channel]} ${this.selected.length} producto(s)?`, 'Confirmar', {
                confirmButtonText: 'Sí, continuar',
                cancelButtonText: 'Cancelar',
                type: 'warning',
            }).then(() => {
                this.$http.post(`${this.resource}/bulk-channel`, {
                    ids: this.selected,
                    channel: channel,
                    enabled: enabled,
                }).then(res => {
                    if (res.data.success) {
                        this.$message.success(res.data.message)
                        this.selected = []
                        this.$eventHub.$emit('reloadData')
                    } else {
                        this.$message.error(res.data.message || 'Error')
                    }
                }).catch(err => {
                    const msg = (err.response && err.response.data && err.response.data.message) || 'Error en la operación masiva'
                    this.$message.error(msg)
                })
            }).catch(() => {})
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
        clickCreate(recordId = null) {
            this.recordId = recordId;
            this.showDialog = true;
        },
        clickImport() {
            this.showImportDialog = true;
        },
        clickExport() {
            this.showExportDialog = true;
        },
        clickExportWp() {
            this.showExportWpDialog = true;
        },
        clickExportBarcode() {
            this.showExportBarcodeDialog = true;
        },
        clickExportBartender() {
            this.showExportBartenderDialog = true;
        },
        clickExportExtra() {
            this.showExportExtraDialog = true;
        },
        clickImportListPrice() {
            this.showImportListPriceDialog = true;
        },
        clickImportExtraWithExtraInfo() {
            this.showImportExtraWithExtraInfo = true;
        },
        clickImportUpdatePrice() {
            this.showImporUpdatePrice = true;
        },
        clickDelete(id) {
            // `removeItem` lee la respuesta del servidor y, si el producto ya tiene
            // histórico, ofrece retirarlo en el mismo paso. Ver mixins/itemRemoval.
            return this.removeItem(id);
        },
        clickRetire(id) {
            return this.retireItem(id);
        },
        clickDisable(id) {
            this.disable(`/${this.resource}/disable/${id}`).then(() =>
                this.$eventHub.$emit("reloadData")
            );
        },
        clickEnable(id) {
            this.enable(`/${this.resource}/enable/${id}`).then(() =>
                this.$eventHub.$emit("reloadData")
            );
        },
        clickBarcode(row) {
            if (!row.barcode) {
                return this.$message.error(
                    "Para generar el código de barras debe registrar el código de barras."
                );
            }

            window.open(`/${this.resource}/barcode/${row.id}`);
        },
        clickPrintBarcode(row) {
            if (!row.barcode) {
                return this.$message.error(
                    "Para generar el código de barras debe registrar el código de barras."
                );
            }

            window.open(`/${this.resource}/export/barcode/print?id=${row.id}`);
        },
        clickPrintBarcodeX(row, x) {
            if (!row.barcode) {
                return this.$message.error(
                    "Para generar el código de barras debe registrar el código de barras."
                );
            }

            window.open(
                `/${this.resource}/export/barcode/print_x?format=${x}&id=${
                    row.id
                }`
            );
        },
        getItems() {
            this.$http.get(`/${this.resource}/item/tables`).then(response => {
                let data = response.data;
                if (this.config.show_extra_info_to_item) {
                    this.$store.commit("setColors", data.colors);
                    this.$store.commit("setCatItemSize", data.CatItemSize);
                    this.$store.commit(
                        "setCatItemMoldCavity",
                        data.CatItemMoldCavity
                    );
                    this.$store.commit(
                        "setCatItemMoldProperty",
                        data.CatItemMoldProperty
                    );
                    this.$store.commit(
                        "setCatItemUnitBusiness",
                        data.CatItemUnitBusiness
                    );
                    this.$store.commit("setCatItemStatus", data.CatItemStatus);
                    this.$store.commit(
                        "setCatItemPackageMeasurement",
                        data.CatItemPackageMeasurement
                    );
                    this.$store.commit(
                        "setCatItemProductFamily",
                        data.CatItemProductFamily
                    );
                    this.$store.commit(
                        "setCatItemUnitsPerPackage",
                        data.CatItemUnitsPerPackage
                    );
                }
            });
        },
        handleSelectionChange(row) {
          const id = row.id;
          const idx = this.selected.indexOf(id);

          if (idx > -1) {
            this.selected.splice(idx, 1);
            this.$delete(this.selectedMeta, id);
          } else {
            this.selected.push(id);
            this.$set(this.selectedMeta, id, { active: !!row.active });
          }
        //   console.log('selected:', this.selected, 'meta:', this.selectedMeta);
        },
    }
};
</script>
