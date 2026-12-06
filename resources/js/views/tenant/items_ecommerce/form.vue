<template>
    <el-dialog :close-on-click-modal="false"
               :title="titleDialog"
               :visible="showDialog"
               append-to-body
               :top="dialogTop"
               :width="dialogWidth"
               custom-class="ie-items-dialog"
               @close="close"
               @open="create">

        <!-- Banner: edición rápida sobre el catálogo maestro + estado de canales -->
        <div style="margin:-6px 0 14px;padding:9px 12px;background:var(--ie-surface-sunken);border:1px solid var(--ie-border);border-radius:var(--ie-radius);display:flex;align-items:center;gap:12px;font-size:12.5px;flex-wrap:wrap">
            <div style="flex:1;min-width:220px;color:var(--ie-text-muted)">
                Los cambios afectan el <strong style="color:var(--ie-text)">producto maestro</strong>: inventario, tienda y marketplace.
            </div>
            <!-- Badges de estado: muestran de un vistazo dónde se está vendiendo
                 el producto. Se sincronizan automáticamente con los checkboxes
                 de "Canales de venta" del form. -->
            <div v-if="form.id" class="ie-status-badges">
                <span class="ie-status-badge"
                      :class="form.apply_store ? 'ie-status-badge--on' : 'ie-status-badge--off'"
                      :title="form.apply_store ? 'Visible en tu tienda virtual' : 'No publicado en tu tienda'">
                    🏪 Tienda
                </span>
                <span class="ie-status-badge"
                      :class="form.marketplace_publishable ? 'ie-status-badge--mp' : 'ie-status-badge--off'"
                      :title="form.marketplace_publishable ? 'Publicado en ebaemy.com/marketplace' : 'No publicado en marketplace'">
                    🌐 Marketplace
                </span>
            </div>
            <a v-if="form.id" :href="'/items#edit-' + form.id" style="color:var(--ie-accent);font-size:12px;font-weight:600;text-decoration:none">
                Abrir ficha completa →
            </a>
        </div>

        <!-- Tabs adicionales para Restaurant -->
        <el-tabs v-model="activeTab" class="mt-3">
            <el-tab-pane label="General" name="general">
                <form autocomplete="off"
                    @submit.prevent="submit">

                    <!-- ━━━━━━━━━━ BANNER DE PROGRESO ━━━━━━━━━━
                         Guía visual para que el seller sepa qué falta. Sticky top
                         dentro del tab para que siempre quede a la vista mientras
                         scrollea el form. Click en cualquier ítem faltante hace
                         scroll al campo correspondiente. -->
                    <div class="ie-progress-banner"
                         :class="{ 'is-complete': completionPercent === 100,
                                   'is-ready-mp': completionPercent >= 60 && completionPercent < 100 }">
                        <div class="ie-progress-banner__head">
                            <div class="ie-progress-banner__title">
                                <span v-if="completionPercent === 100">
                                    Producto listo para publicar
                                </span>
                                <span v-else>
                                    Tu producto: <strong>{{ completionPercent }}%</strong> listo
                                </span>
                            </div>
                            <div class="ie-progress-banner__bar">
                                <div class="ie-progress-banner__bar-fill"
                                     :style="{ width: completionPercent + '%' }"></div>
                            </div>
                        </div>
                        <div class="ie-progress-banner__items">
                            <button v-for="item in completionItems" :key="item.key"
                                    type="button"
                                    class="ie-progress-banner__chip"
                                    :class="['is-' + item.status, item.required ? 'is-required' : 'is-optional']"
                                    @click="scrollToField(item.target)"
                                    :title="item.hint">
                                <span class="ie-progress-banner__chip-icon">
                                    <span v-if="item.status === 'done'">✓</span>
                                    <span v-else-if="item.required">!</span>
                                    <span v-else>○</span>
                                </span>
                                {{ item.label }}
                            </button>
                        </div>
                    </div>

                    <div class="form-body">
                        <!-- ━━━━━━━━━━ SECCIÓN: INFORMACIÓN BÁSICA ━━━━━━━━━━ -->
                        <div class="mp-form-section">
                            <div class="mp-form-section__head">Datos básicos</div>
                        </div>
                        <div class="row">

                            <div v-if="fromRestaurant && !form.has_sets" class="col-md-3 center-el-checkbox">
                                <div :class="{'has-danger': errors.is_dish}"
                                    class="form-group">
                                    <el-checkbox v-model="form.is_dish" :disabled="form.has_supplies" @change="changeIsDish()">Producto con receta
                                        <el-tooltip class="item"
                                                    content="Este producto consume insumos del almacén al venderse."
                                                    effect="dark"
                                                    placement="top-start">
                                            <i class="fa fa-info-circle" style="margin-left: 5px;"></i>
                                        </el-tooltip></el-checkbox>
                                    <br>
                                    <small v-if="errors.is_dish"
                                        class="form-control-feedback"
                                        v-text="errors.is_dish[0]"></small>
                                </div>
                            </div>

                            <div v-show="show_has_igv" class="col-md-3 center-el-checkbox">
                                <div  :class="{'has-danger': errors.has_igv}"
                                    class="form-group">
                                    <el-checkbox v-model="form.has_igv">Incluye Igv</el-checkbox>
                                    <br>
                                    <small v-if="errors.has_igv"
                                        class="form-control-feedback"
                                        v-text="errors.has_igv[0]"></small>
                                </div>
                            </div>

                        </div>
                        <div class="row">

                            <!-- <div class="col-md-6">
                                <div class="form-group" :class="{'has-danger': errors.description}">
                                    <label class="control-label">Descripción <span class="text-danger">*</span></label>
                                    <el-input v-model="form.description" dusk="description"></el-input>
                                    <small class="form-control-feedback" v-if="errors.description" v-text="errors.description[0]"></small>
                                </div>
                            </div> -->
                            <div class="col-md-6">
                                <div :class="{'has-danger': errors.description}"
                                    class="form-group">
                                    <label class="control-label">Nombre<span class="text-danger">*</span></label>
                                    <el-input v-model="form.description"
                                            dusk="description"></el-input>
                                    <small v-if="errors.description"
                                        class="form-control-feedback"
                                        v-text="errors.description[0]"></small>
                                </div>
                            </div>
        <!--
                            <div class="col-md-6">
                                <div :class="{'has-danger': errors.second_name}"
                                    class="form-group">
                                    <label class="control-label">Nombre secundario </label>
                                    <el-input v-model="form.second_name"
                                            dusk="second_name"></el-input>
                                    <small v-if="errors.second_name"
                                        class="form-control-feedback"
                                        v-text="errors.second_name[0]"></small>
                                </div>
                            </div> -->

                            <!-- <div class="col-md-9">
                            <div class="form-group" :class="{'has-danger': errors.name}">
                                <label class="control-label">Nombre  <span class="text-danger">*</span></label>
                                <el-input v-model="form.name" dusk="name"></el-input>
                                <small class="form-control-feedback" v-if="errors.name" v-text="errors.name[0]"></small>
                            </div>
                        </div> -->
                            <!-- <div class="col-md-9">
                                <div :class="{'has-danger': errors.name}"
                                    class="form-group">
                                    <label class="control-label">Descripción</label>
                                    <el-input v-model="form.name"
                                        dusk="name"></el-input>
                                    <small v-if="errors.name"
                                        class="form-control-feedback"
                                        v-text="errors.name[0]"></small>
                                </div>
                            </div> -->

                            <!-- <div v-if="!fromRestaurant" class="col-md-3"> -->
                            <div class="col-md-3" v-if="!form.is_dish" v-show="show_unit_type">
                                <div :class="{'has-danger': errors.unit_type_id}"
                                    class="form-group">
                                    <label class="control-label">Unidad</label>
                                    <el-select v-model="form.unit_type_id"
                                            dusk="unit_type_id"
                                            :disabled="form.is_dish">
                                        <el-option v-for="option in unit_types"
                                                :key="option.id"
                                                :label="option.description"
                                                :value="option.id"></el-option>
                                    </el-select>
                                    <small v-if="errors.unit_type_id"
                                        class="form-control-feedback"
                                        v-text="errors.unit_type_id[0]"></small>
                                </div>
                            </div>
                <!--       
                            <div class="col-md-3">
                                <div :class="{'has-danger': errors.unit_type_id}" class="form-group">
                                    <label class="control-label">Unidad</label>

                                    <el-select v-model="form.unit_type_id" dusk="unit_type_id">
                                        <el-option label="Plato" value="ZZ"></el-option>
                                        <el-option label="Producto" value="NIU"></el-option>
                                    </el-select>

                                    <small v-if="errors.unit_type_id"
                                        class="form-control-feedback"
                                        v-text="errors.unit_type_id[0]">
                                    </small>
                                </div>
                            </div>
                            -->
        <!--
                            <div class="col-md-12">
                                <div :class="{'has-danger': errors.technical_specifications}"
                                    class="form-group">
                                    <label class="control-label">Especificaciones técnicas</label>
                                    <vue-ckeditor
                                        v-model="form.technical_specifications"
                                        :editors="editors"
                                        type="classic"></vue-ckeditor>
                                    <small v-if="errors.technical_specifications"
                                        class="form-control-feedback"
                                        v-text="errors.technical_specifications[0]"></small>
                                </div>
                            </div> -->

                            <div class="col-md-3">
                                <div :class="{'has-danger': errors.currency_type_id}"
                                    class="form-group">
                                    <label class="control-label">Moneda</label>
                                    <el-select v-model="form.currency_type_id"
                                            dusk="currency_type_id">
                                        <el-option v-for="option in currency_types"
                                                :key="option.id"
                                                :label="option.description"
                                                :value="option.id"></el-option>
                                    </el-select>
                                    <small v-if="errors.currency_type_id"
                                        class="form-control-feedback"
                                        v-text="errors.currency_type_id[0]"></small>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div :class="{'has-danger': errors.sale_unit_price}"
                                    class="form-group">
                                    <label class="control-label">Precio Unitario (Venta)
                                        <span class="text-danger">*</span></label>
                                    <el-input v-model="form.sale_unit_price"
                                            type="number" min="0" step="0.0001"
                                            dusk="sale_unit_price"
                                            @input="calculatePercentageOfProfitBySale"></el-input>
                                    <small v-if="errors.sale_unit_price"
                                        class="form-control-feedback"
                                        v-text="errors.sale_unit_price[0]"></small>

                                    <!-- ═════════ Fase 2 pricing — chip de margen tiempo real ═════════
                                         Verde: margen >= objetivo
                                         Ámbar: margen entre min y objetivo
                                         Rojo: margen < min (warn)
                                         Crítico: precio < costo (bloqueado por backend)
                                         Ver project_pricing_redesign.md -->
                                    <div v-if="priceSnapshot" class="ie-margin-chip" :class="'is-' + priceSnapshot.status">
                                        <strong v-if="priceSnapshot.status === 'ok'" class="ie-margin-chip__label">Margen {{ priceSnapshot.margin_actual_pct }}%</strong>
                                        <strong v-else-if="priceSnapshot.status === 'warn_below_target'" class="ie-margin-chip__label">Margen {{ priceSnapshot.margin_actual_pct }}% · bajo objetivo</strong>
                                        <strong v-else-if="priceSnapshot.status === 'warn_below_min'" class="ie-margin-chip__label">Margen {{ priceSnapshot.margin_actual_pct }}% · bajo mínimo</strong>
                                        <strong v-else-if="priceSnapshot.status === 'block_below_cost'" class="ie-margin-chip__label">Pérdida · bloqueado</strong>
                                        <span class="ie-margin-chip__profit">Utilidad: S/ {{ priceSnapshot.profit_per_unit.toFixed(2) }}</span>
                                        <a v-if="priceSnapshot.list_price && priceSnapshot.list_price != form.sale_unit_price"
                                           href="#" @click.prevent="applyListPriceSuggestion" class="ie-margin-chip__action">
                                            Sugerido S/ {{ priceSnapshot.list_price.toFixed(2) }} · aplicar
                                        </a>
                                    </div>
                                    <!-- Sugerencia de costo desde WeightedAverageCost -->
                                    <a v-if="priceRecommendation && priceRecommendation.wac_suggested_cost && Math.abs((priceRecommendation.wac_diff_pct || 0)) > 1"
                                       href="#" @click.prevent="applyWacSuggestion" class="ie-note ie-note--link">
                                        Costo ponderado últ. compras: <strong>S/ {{ priceRecommendation.wac_suggested_cost.toFixed(2) }}</strong> · aplicar
                                    </a>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div :class="{'has-danger': errors.sale_affectation_igv_type_id}"
                                    class="form-group">
                                    <label class="control-label">Tipo de afectación (Venta)</label>
                                    <el-select v-model="form.sale_affectation_igv_type_id"
                                            @change="changeAffectationIgvType">
                                        <el-option v-for="option in affectation_igv_types"
                                                :key="option.id"
                                                :label="option.description"
                                                :value="option.id"></el-option>
                                    </el-select>
                                    <small v-if="errors.sale_affectation_igv_type_id"
                                        class="form-control-feedback"
                                        v-text="errors.sale_affectation_igv_type_id[0]"></small>
                                </div>
                            </div>

                            <!-- ═════════ Fase 2 pricing — configuración avanzada de precio ═════════
                                 Colapsable por default. Inputs profesionales:
                                 margen objetivo, margen mínimo (guardrail), costo adicional %,
                                 precio tachado tipo Shopify, modo liquidación.
                                 Toda lógica se sincroniza con el chip vía watchers. -->
                            <div class="col-md-12" style="margin-top:6px">
                                <div style="background:var(--ie-surface-sunken);border:1px solid var(--ie-border);border-radius:var(--ie-radius);padding:10px 14px">
                                    <a href="#" @click.prevent="advancedPricingOpen = !advancedPricingOpen"
                                       style="display:flex;align-items:center;gap:7px;color:var(--ie-text);font-weight:600;font-size:13px;text-decoration:none">
                                        <span style="color:var(--ie-text-faint);font-size:11px">{{ advancedPricingOpen ? '▼' : '▶' }}</span>
                                        Configuración avanzada de precio
                                        <small style="color:var(--ie-text-faint);font-weight:normal">(margen objetivo, mínimo, precio tachado, liquidación)</small>
                                    </a>
                                    <div v-show="advancedPricingOpen" style="margin-top:10px">
                                        <div class="row">
                                            <div class="col-md-3">
                                                <div class="form-group">
                                                    <label class="control-label" style="font-size:12px">
                                                        Margen objetivo %
                                                        <el-tooltip content="Margen de ganancia deseado sobre el precio de venta (no sobre costo). El sistema sugerirá el precio de lista." placement="top">
                                                            <i class="fa fa-info-circle" style="color:#9ca3af"></i>
                                                        </el-tooltip>
                                                    </label>
                                                    <el-input v-model.number="form.target_margin_pct" type="number" min="0" max="99.99" step="0.01" placeholder="ej. 35"></el-input>
                                                    <small v-if="errors.target_margin_pct" class="form-control-feedback" v-text="errors.target_margin_pct[0]"></small>
                                                </div>
                                            </div>
                                            <div class="col-md-3">
                                                <div class="form-group">
                                                    <label class="control-label" style="font-size:12px">
                                                        Margen mínimo % (piso)
                                                        <el-tooltip content="Margen mínimo permitido. El sistema bloquea descuentos que rompan este piso. Si vacío, usa el default del tenant." placement="top">
                                                            <i class="fa fa-info-circle" style="color:#9ca3af"></i>
                                                        </el-tooltip>
                                                    </label>
                                                    <el-input v-model.number="form.min_margin_pct" type="number" min="0" max="99.99" step="0.01"
                                                              :placeholder="pricingSettings ? ('default ' + pricingSettings.default_min_margin_pct + '%') : 'ej. 10'"></el-input>
                                                    <small v-if="errors.min_margin_pct" class="form-control-feedback" v-text="errors.min_margin_pct[0]"></small>
                                                </div>
                                            </div>
                                            <div class="col-md-3">
                                                <div class="form-group">
                                                    <label class="control-label" style="font-size:12px">
                                                        Costo adicional %
                                                        <el-tooltip content="Porcentaje adicional al costo: flete, importación, mermas. Se suma al costo efectivo." placement="top">
                                                            <i class="fa fa-info-circle" style="color:#9ca3af"></i>
                                                        </el-tooltip>
                                                    </label>
                                                    <el-input v-model.number="form.landed_cost_extra_pct" type="number" min="0" max="100" step="0.01" placeholder="0"></el-input>
                                                </div>
                                            </div>
                                            <div class="col-md-3">
                                                <div class="form-group">
                                                    <label class="control-label" style="font-size:12px">
                                                        Precio tachado (referencia)
                                                        <el-tooltip content="Precio anterior mostrado al cliente como referencia (tipo Shopify). Debe ser mayor o igual al precio de venta." placement="top">
                                                            <i class="fa fa-info-circle" style="color:#9ca3af"></i>
                                                        </el-tooltip>
                                                    </label>
                                                    <el-input v-model.number="form.compare_at_price" type="number" min="0" step="0.01" placeholder="Opcional"></el-input>
                                                    <small v-if="errors.compare_at_price" class="form-control-feedback" v-text="errors.compare_at_price[0]"></small>
                                                </div>
                                            </div>
                                            <div class="col-md-3">
                                                <div class="form-group">
                                                    <label class="control-label" style="font-size:12px">
                                                        Descuento válido hasta
                                                        <el-tooltip content="Fecha hasta la que se muestra el descuento (precio tachado) en la tienda. Vacío = sin vencimiento." placement="top">
                                                            <i class="fa fa-info-circle" style="color:#9ca3af"></i>
                                                        </el-tooltip>
                                                    </label>
                                                    <el-date-picker v-model="form.compare_at_until" type="date" value-format="yyyy-MM-dd" format="dd/MM/yyyy" placeholder="Sin vencimiento" style="width:100%"></el-date-picker>
                                                    <small v-if="errors.compare_at_until" class="form-control-feedback" v-text="errors.compare_at_until[0]"></small>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="row">
                                            <div class="col-md-12">
                                                <el-checkbox v-model="form.liquidation_mode" style="font-size:12px">
                                                    Modo liquidación
                                                    <small style="color:#6b7280;margin-left:4px">(permite vender bajo el precio piso — usar solo para liquidación real)</small>
                                                </el-checkbox>
                                            </div>
                                        </div>
                                        <div v-if="priceSnapshot && priceSnapshot.floor_price > 0" class="row" style="margin-top:8px">
                                            <div class="col-md-12">
                                                <small style="color:var(--ie-text-muted)">
                                                    Costo efectivo: <strong>S/ {{ priceSnapshot.effective_cost.toFixed(2) }}</strong>
                                                    · Precio piso: <strong>S/ {{ priceSnapshot.floor_price.toFixed(2) }}</strong>
                                                    <template v-if="priceSnapshot.customer_savings > 0">
                                                        · Ahorro cliente: <strong style="color:var(--ie-ok)">S/ {{ priceSnapshot.customer_savings.toFixed(2) }} ({{ priceSnapshot.customer_savings_pct }}%)</strong>
                                                    </template>
                                                </small>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <!-- <div v-show="form.unit_type_id !='ZZ'"
                                class="col-md-3 center-el-checkbox">
                                <div :class="{'has-danger': errors.calculate_quantity}"
                                    class="form-group">
                                    <el-checkbox v-model="form.calculate_quantity">Calcular cantidad por precio</el-checkbox>
                                    <br>
                                    <small v-if="errors.calculate_quantity"
                                        class="form-control-feedback"
                                        v-text="errors.calculate_quantity[0]"></small>
                                </div>
                            </div> -->

                            <div class="col-md-3">
                                <div :class="{'has-danger': errors.internal_id}"
                                    class="form-group">
                                    <label class="control-label">Código Interno
                                        <el-tooltip class="item"
                                                    content="Código interno de la empresa para el control de sus productos"
                                                    effect="dark"
                                                    placement="top-start">
                                            <i class="fa fa-info-circle"></i>
                                        </el-tooltip>
                                    </label>
                                    <el-input v-model="form.internal_id"
                                            dusk="internal_id"></el-input>
                                    <small v-if="errors.internal_id"
                                        class="form-control-feedback"
                                        v-text="errors.internal_id[0]"></small>
                                </div>
                            </div>
                            <!-- <div class="col-md-3">
                                <div :class="{'has-danger': errors.item_code}"
                                    class="form-group">
                                    <label class="control-label">Código Sunat
                                        <el-tooltip class="item"
                                                    content="Código proporcionado por SUNAT, campo obligatorio para exportaciones"
                                                    effect="dark"
                                                    placement="top">
                                            <i class="fa fa-info-circle"></i>
                                        </el-tooltip>
                                    </label>
                                    <el-input v-model="form.item_code"
                                            dusk="item_code"></el-input>
                                    <small v-if="errors.item_code"
                                        class="form-control-feedback"
                                        v-text="errors.item_code[0]"></small>
                                </div>
                            </div> -->
                            <div v-if="form.unit_type_id !== 'ZZ'" v-show="recordId==null"
                                class="col-md-3">
                                <div :class="{'has-danger': errors.stock}"
                                    class="form-group">
                                    <label class="control-label">Stock Inicial</label>
                                    <el-input v-model="form.stock" type="number" min="0" step="1"></el-input>
                                    <small v-if="errors.stock"
                                        class="form-control-feedback"
                                        v-text="errors.stock[0]"></small>
                                </div>
                            </div>
                            <div v-if="form.unit_type_id !== 'ZZ'" class="col-md-3">
                                <div :class="{'has-danger': errors.stock_min}"
                                    class="form-group">
                                    <label class="control-label">Stock Mínimo</label>
                                    <el-input v-model="form.stock_min" type="number" min="0" step="1"></el-input>
                                    <small v-if="errors.stock_min"
                                        class="form-control-feedback"
                                        v-text="errors.stock_min[0]"></small>
                                </div>
                            </div>
                            <div v-show="form.unit_type_id !='ZZ'"
                                class="col-md-3">
                                <div :class="{'has-danger': errors.warehouse_id}"
                                    class="form-group">
                                    <label class="control-label">Almacen</label>
                                    <el-select v-model="form.warehouse_id"
                                            filterable>
                                        <el-option v-for="option in warehouses"
                                                :key="option.id"
                                                :label="option.description"
                                                :value="option.id"></el-option>
                                    </el-select>
                                    <small v-if="errors.warehouse_id"
                                        class="form-control-feedback"
                                        v-text="errors.warehouse_id[0]"></small>
                                </div>
                            </div>

                            <!-- Descripción del producto en el marketplace.
                                 IMPORTANTE: usa form.mp_notes (no form.description),
                                 porque en este proyecto items.description guarda el
                                 NOMBRE del producto (convención legacy SUNAT). El
                                 sync mapea items.mp_notes → marketplace_listings.description
                                 que es lo que renderiza show.blade.php.

                                 Desplegable: el CKEditor ocupa mucho espacio vertical y
                                 muchas veces el seller ya completó la descripción. Se
                                 abre solo si está vacía (sin mp_notes) o si el seller
                                 lo expande manualmente. -->
                            <div class="col-md-12">
                                <details class="ie-collapse" :open="mpDescOpen" @toggle="mpDescOpen = $event.target.open">
                                    <summary class="ie-collapse__summary">
                                        <span class="ie-collapse__chev">▼</span>
                                        <strong>Descripción</strong>
                                        <span class="ie-collapse__hint">
                                            (la misma que se edita en Productos y Servicios)
                                        </span>
                                        <span v-if="form.mp_notes" class="ie-collapse__badge">✓ con texto</span>
                                    </summary>
                                    <div :class="{'has-danger': errors.mp_notes}" class="form-group mt-2">
                                        <vue-ckeditor
                                            v-model="form.mp_notes"
                                            :editors="editors"
                                            type="classic"></vue-ckeditor>
                                        <descripcion-asistida :form="form"
                                                              @usar="html => form.mp_notes = html"></descripcion-asistida>
                                        <small v-if="errors.mp_notes"
                                               class="form-control-feedback"
                                               v-text="errors.mp_notes[0]"></small>
                                    </div>
                                </details>
                            </div>

                            <!-- La tienda muestra «Especificaciones técnicas» pero ningún
                                 formulario dejaba escribirlas. -->
                            <div class="col-md-12">
                                <details class="ie-collapse mt-2" :open="specsOpen" @toggle="specsOpen = $event.target.open">
                                    <summary class="ie-collapse__summary">
                                        <span class="ie-collapse__chev">▼</span>
                                        <strong>Especificaciones técnicas</strong>
                                        <span class="ie-collapse__hint">(medidas, material, compatibilidad…)</span>
                                        <span v-if="form.technical_specifications" class="ie-collapse__badge">✓ con texto</span>
                                    </summary>
                                    <div :class="{'has-danger': errors.technical_specifications}" class="form-group mt-2">
                                        <vue-ckeditor
                                            v-if="specsOpen"
                                            v-model="form.technical_specifications"
                                            :editors="editors"
                                            type="classic"></vue-ckeditor>
                                        <small v-if="errors.technical_specifications"
                                               class="form-control-feedback"
                                               v-text="errors.technical_specifications[0]"></small>
                                    </div>
                                </details>
                            </div>

                            <!-- <div class="col-md-3 center-el-checkbox">
                                <div class="form-group">
                                    <el-checkbox v-model="has_percentage_perception"
                                                @change="changePercentagePerception">Incluye percepción
                                    </el-checkbox>
                                    <br>
                                </div>
                            </div> -->
                            <!-- <div v-show="has_percentage_perception"
                                class="col-md-3 center-el-checkbox">
                                <div class="form-group">
                                    <label class="control-label">Porcentaje de percepción</label>

                                    <el-input v-model="form.percentage_perception"></el-input>
                                </div>
                            </div> -->
                            <!-- <div class="col-md-3 center-el-checkbox">
                                <div class="form-group" >
                                    <el-checkbox v-model="have_account" @change="changeHaveAccount">¿Tiene cuenta contable?</el-checkbox><br>
                                </div>
                            </div>
                            <div class="col-md-3" v-show="have_account">
                                <div class="form-group" :class="{'has-danger': errors.account_id}">
                                    <label class="control-label">Cuenta contable</label>
                                    <el-select v-model="form.account_id" filterable>
                                        <el-option v-for="option in accounts" :key="option.id" :value="option.id" :label="`${option.number} - ${option.description}`"></el-option>
                                    </el-select>
                                    <small class="form-control-feedback" v-if="errors.account_id" v-text="errors.account_id[0]"></small>
                                </div>
                            </div> -->
                            <!-- <div v-show="form.unit_type_id !='ZZ'"
                                class="col-md-12">
                                <h5 class="separator-title ">
                                    Listado de precios
                                    <a class="control-label font-weight-bold text-info"
                                    href="#"
                                    @click="clickAddRow"> [ + Nuevo]</a>
                                </h5>
                            </div> -->
                            <!-- <div v-if="form.item_unit_types.length > 0"
                                v-show="form.unit_type_id !='ZZ'"
                                class="col-md-12">
                                <div class="table-responsive">
                                    <table class="table">
                                        <thead>
                                        <tr>
                                            <th class="text-center">Unidad</th>
                                            <th class="text-center">Descripción</th>
                                            <th class="text-center">Factor</th>
                                            <th class="text-center">{{ config.price1_label }}</th>
                                            <th class="text-center">{{ config.price2_label }}</th>
                                            <th class="text-center">{{ config.price3_label }}</th>
                                            <th class="text-center">P. Defecto</th>
                                            <th></th>
                                        </tr>
                                        </thead>
                                        <tbody>
                                        <tr v-for="(row, index) in form.item_unit_types">
                                            <template v-if="row.id">
                                                <td class="text-center">{{ row.unit_type_id }}</td>
                                                <td class="text-center">{{ row.description }}</td>
                                                <td class="text-center">{{ row.quantity_unit }}</td>
                                                <td class="text-center">{{ row.price1 }}</td>
                                                <td class="text-center">{{ row.price2 }}</td>
                                                <td class="text-center">{{ row.price3 }}</td>
                                                <td class="text-center">Precio {{ row.price_default }}</td>
                                                <td class="series-table-actions text-right">
                                                    <button class="btn waves-effect waves-light btn-xs btn-danger"
                                                            type="button"
                                                            @click.prevent="clickDelete(row.id)">
                                                        <i class="fa fa-trash"></i>
                                                    </button>
                                                </td>
                                            </template>
                                            <template v-else>
                                                <td>
                                                    <div class="form-group">
                                                        <el-select v-model="row.unit_type_id"
                                                                dusk="item_unit_type.unit_type_id">
                                                            <el-option v-for="option in unit_types"
                                                                    :key="option.id"
                                                                    :label="option.description"
                                                                    :value="option.id"></el-option>
                                                        </el-select>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div class="form-group">
                                                        <el-input v-model="row.description"></el-input>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div class="form-group">
                                                        <el-input v-model="row.quantity_unit"></el-input>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div class="form-group">
                                                        <el-input v-model="row.price1"></el-input>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div class="form-group">
                                                        <el-input v-model="row.price2"></el-input>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div class="form-group">
                                                        <el-input v-model="row.price3"></el-input>
                                                    </div>
                                                </td>
                                                <td>
                                                    <div>
                                                        <el-radio-group v-model="row.price_default">
                                                            <el-radio :label="1"
                                                                    class="d-block">{{ config.price1_label }}
                                                            </el-radio>
                                                            <el-radio :label="2"
                                                                    class="d-block">{{ config.price2_label }}
                                                            </el-radio>
                                                            <el-radio :label="3"
                                                                    class="d-block">{{ config.price3_label }}
                                                            </el-radio>
                                                        </el-radio-group>
                                                    </div>
                                                </td>
                                                <td class="series-table-actions text-right">
                                                    <button class="btn waves-effect waves-light btn-xs btn-danger"
                                                            type="button"
                                                            @click.prevent="clickCancel(index)">
                                                        <i class="fa fa-trash"></i>
                                                    </button>
                                                </td>
                                            </template>
                                        </tr>
                                        </tbody>
                                    </table>

                                </div>
                            </div> -->

                            <!-- <div v-if="attribute_types.length > 0"
                                class="col-md-12">
                                <h5 class="separator-title ">
                                    Atributos
                                    <el-tooltip class="item"
                                                content="Diferentes presentaciones para la venta del producto"
                                                effect="dark"
                                                placement="top">
                                        <i class="fa fa-info-circle"></i>
                                    </el-tooltip>
                                    <a class="control-label font-weight-bold text-info"
                                    href="#"
                                    @click.prevent="clickAddAttribute">[+ Agregar]</a>
                                </h5>
                            </div> -->
                            <!-- <div v-if="form.attributes.length > 0"
                                class="col-md-12">
                                <div class="table-responsive">
                                    <table class="table">
                                        <thead>
                                        <tr>
                                            <th>Tipo</th>
                                            <th>Descripción</th>
                                            <th></th>
                                        </tr>
                                        </thead>
                                        <tbody>
                                        <tr v-for="(row, index) in form.attributes">
                                            <td>
                                                <el-select v-model="row.attribute_type_id"
                                                        filterable
                                                        @change="changeAttributeType(index)">
                                                    <el-option v-for="option in attribute_types"
                                                            :key="option.id"
                                                            :label="option.description"
                                                            :value="option.id"></el-option>
                                                </el-select>
                                            </td>
                                            <td>
                                                <el-input v-model="row.value"></el-input>
                                            </td>
                                            <td>
                                                <button class="btn btn-danger"
                                                        type="button"
                                                        @click.prevent="clickRemoveAttribute(index)">x
                                                </button>
                                            </td>
                                        </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div> -->


                            <!-- ━━━━━━━━━━ SECCIÓN: IMAGEN + CATEGORIZACIÓN (colapsable) ━━━━━━━━━━ -->
                            <div class="col-md-12">
                                <div class="mp-form-section mp-form-section--alt mp-form-section--collapsible"
                                     :class="{ 'is-collapsed': !imageSectionOpen }"
                                     @click="imageSectionOpen = !imageSectionOpen"
                                     role="button">
                                    <div class="mp-form-section__head">
                                        <span class="mp-collapse-chev" :class="{ 'is-open': imageSectionOpen }">▸</span>
                                        Imagen y categoría
                                        <span v-if="!imageSectionOpen && form.image_url && form.marketplace_category_id"
                                              class="ie-collapse__badge"
                                              style="margin-left:auto">Completo</span>
                                    </div>
                                </div>
                            </div>
                            <div v-show="imageSectionOpen" class="row col-md-12">
                                <!-- Strip horizontal full-width: imagen principal a la izquierda,
                                     galería desplegándose en fila hacia la derecha. Antes estaba
                                     todo apilado en col-md-3 (vertical), comía mucho espacio. -->
                                <div class="col-md-12">
                                    <div class="ie-image-card ie-image-card--row">

                                        <!-- ═══════ Imagen principal (izquierda) ═══════ -->
                                        <div class="ie-image-card__primary-wrap">
                                            <div class="ie-image-card__label">
                                                <span>Principal</span>
                                                <span v-if="form.image_url" class="ie-image-card__ok-pill">✓</span>
                                            </div>
                                            <!-- Igual que en Variantes: con foto, tocarla la cambia;
                                                 sin foto, se eligen VARIAS de una vez y la primera
                                                 queda de principal (el resto, a la galería). -->
                                            <el-upload v-if="hasPrimaryImage"
                                                    :action="`/${resource}/upload`"
                                                    :data="{'type': 'items', 'skip_preview': 1}"
                                                    :headers="headers"
                                                    :on-success="onSuccess"
                                                    :on-error="onUploadError"
                                                    :before-upload="beforePrincipalUpload"
                                                    :on-change="onFileChange"
                                                    :show-file-list="false"
                                                    accept="image/jpeg,image/jpg,image/png,image/gif,image/webp,image/bmp,image/heic,image/heif"
                                                    class="ie-primary-upload"
                                                    title="Cambiar la foto principal">
                                                <img :src="form.image_url"
                                                    class="ie-primary-upload__img">
                                            </el-upload>
                                            <el-upload v-else
                                                    :action="`/${resource}/upload`"
                                                    :data="{'type': 'items', 'skip_preview': 1}"
                                                    :headers="headers"
                                                    multiple
                                                    :show-file-list="false"
                                                    :before-upload="beforeGalleryUpload"
                                                    :on-success="onGallerySuccess"
                                                    :on-error="onGalleryError"
                                                    accept="image/jpeg,image/jpg,image/png,image/gif,image/webp,image/bmp,image/heic,image/heif"
                                                    class="ie-primary-upload"
                                                    title="Subir fotos del producto (puedes elegir varias)">
                                                <div class="ie-primary-upload__empty">
                                                    <i :class="galleryUploading ? 'el-icon-loading' : 'el-icon-camera'"></i>
                                                    <span>Fotos</span>
                                                </div>
                                            </el-upload>
                                            <quitar-fondo :temp-path="form.temp_path"
                                                          :image="form.image"
                                                          :preview-url="form.image_url"
                                                          :fondo-malo="!!(fondoPrincipal && !fondoPrincipal.ok)"
                                                          :subiendo="uploadingImage"
                                                          @aplicar="onFondoQuitado"></quitar-fondo>
                                            <div class="ie-image-card__hint">
                                                <strong>1024×720</strong> Full HD
                                            </div>
                                        </div>

                                        <!-- ═══════ Galería adicional (derecha) ═══════ -->
                                        <div class="ie-image-card__gallery-wrap">
                                            <div class="ie-image-card__label">
                                                <span>Galería adicional</span>
                                                <span v-if="allGalleryImages.length"
                                                      class="ie-image-card__count-pill">
                                                    {{ allGalleryImages.length }} foto<span v-if="allGalleryImages.length > 1">s</span>
                                                </span>
                                                <span v-else
                                                      class="ie-image-card__count-pill ie-image-card__count-pill--empty">
                                                    sin fotos
                                                </span>
                                                <small v-if="hasPendingImages"
                                                       class="ie-image-card__hint-pending"
                                                       style="margin-left:8px">
                                                    {{ pendingImagesCount }} sin guardar
                                                </small>
                                            </div>

                                            <!-- Strip horizontal de thumbnails. Combina galleryImages (DB)
                                                 + form.multi_images (pendientes). Pendientes con borde ámbar
                                                 + ⏳. Click en cualquier thumb o en "+" abre el dialog. -->
                                            <div class="ie-image-card__strip">
                                                <!-- Tocar una foto muestra sus acciones debajo (como en Variantes). -->
                                                <button v-for="(img, i) in allGalleryImages" :key="img._key || i"
                                                        type="button"
                                                        class="ie-image-card__thumb"
                                                        :class="{ 'is-pending': img._pending, 'is-picked': pickedGalleryKey === img._key }"
                                                        :aria-label="'Foto ' + (i + 2) + (img._pending ? ' (pendiente de guardar)' : '')"
                                                        @click="pickedGalleryKey = (pickedGalleryKey === img._key ? null : img._key)">
                                                    <img :src="img.url" alt="">
                                                </button>
                                                <div v-for="n in galleryUploading" :key="'up_' + n"
                                                     class="ie-image-card__thumb is-uploading">
                                                    <i class="el-icon-loading"></i>
                                                </div>
                                                <!-- Selección múltiple directa: varias fotos de una vez,
                                                     sin pasar por el diálogo. Sin `capture`: en Android
                                                     abre la cámara y no deja elegir varias. -->
                                                <el-upload :action="`/${resource}/upload`"
                                                           :data="{'type': 'items', 'skip_preview': 1}"
                                                           :headers="headers"
                                                           multiple
                                                           :show-file-list="false"
                                                           :before-upload="beforeGalleryUpload"
                                                           :on-success="onGallerySuccess"
                                                           :on-error="onGalleryError"
                                                           accept="image/jpeg,image/jpg,image/png,image/gif,image/webp,image/bmp,image/heic,image/heif"
                                                           class="ie-image-card__add-upload">
                                                    <div class="ie-image-card__add"
                                                         :title="allGalleryImages.length ? 'Agregar más fotos' : 'Agregar fotos'">
                                                        <i class="el-icon-plus"></i>
                                                        <span>{{ allGalleryImages.length ? 'Más' : 'Agregar' }}</span>
                                                    </div>
                                                </el-upload>
                                            </div>
                                            <div v-if="pickedGalleryImage" class="ie-pick-bar">
                                                <button type="button" class="ie-pick-btn ie-pick-btn--star"
                                                        :disabled="uploadingImage"
                                                        @click="promoteToPrimary(pickedGalleryImage); pickedGalleryKey = null">★ Principal</button>
                                                <button v-if="pickedGalleryImage._kind !== 'original'"
                                                        type="button" class="ie-pick-btn ie-pick-btn--del"
                                                        @click="removeGalleryImage(pickedGalleryImage); pickedGalleryKey = null">Quitar</button>
                                            </div>
                                            <small v-else class="ie-image-card__hint">
                                                Puedes elegir varias fotos a la vez. Toca una foto para hacerla principal o quitarla.
                                            </small>
                                        </div>

                                    </div>
                                </div>

                                <div class="col-md-12">
                                    <div class="row">
                                        <!-- ═════════ 1) CATEGORÍA OFICIAL ═════════
                                             Lo primero que el seller debería ver. Si no la
                                             elige, no puede publicar en marketplace. -->
                                        <div class="col-md-12">
                                            <div class="form-group">
                                                <label class="control-label">
                                                    Categoría <span class="text-danger">*</span>
                                                    <small style="font-weight:normal;color:#6b7280;margin-left:4px">(taxonomía oficial de ebaemy)</small>
                                                </label>

                                                <!-- Sugerencias automaticas basadas en el nombre del producto.
                                                     Son el camino mas rapido — un solo click y queda elegida. -->
                                                <div v-if="mp_category_suggestions.length && !form.marketplace_category_id"
                                                     class="ie-mp-cat-suggestions">
                                                    <div class="ie-mp-cat-suggestions__head">
                                                        <strong>Sugerencias para tu producto:</strong>
                                                        <small>(click para aplicar)</small>
                                                    </div>
                                                    <div class="ie-mp-cat-suggestions__chips">
                                                        <button v-for="s in mp_category_suggestions" :key="s.id"
                                                                type="button"
                                                                @click="applyMpSuggestion(s)"
                                                                class="ie-mp-cat-chip">
                                                            ✓ {{ s.breadcrumb }}
                                                        </button>
                                                    </div>
                                                </div>

                                                <!-- Cascader filterable. Tip prominent encima para que el
                                                     seller sepa que puede escribir directamente. -->
                                                <div v-if="!mp_category_suggestions.length || form.marketplace_category_id"
                                                     class="ie-mp-cat-tip">
                                                    🔍 <strong>Escribe el tipo de producto</strong>
                                                    (ej. <em>plantas, polo, audífonos</em>)
                                                    o navega con la flecha ↓
                                                </div>

                                                <el-cascader
                                                    :key="'cas-' + cascaderKey"
                                                    v-model="form.marketplace_category_path"
                                                    :options="mp_category_tree"
                                                    :props="{ value: 'id', label: 'name', children: 'children', checkStrictly: false, emitPath: true }"
                                                    :show-all-levels="true"
                                                    :filter-method="filterMpCategory"
                                                    placeholder="🔍 Escribe (ej. plantas, polo) o despliega →"
                                                    filterable
                                                    clearable
                                                    size="medium"
                                                    style="width:100%"
                                                    @change="onMpCategoryChange"
                                                    @click.native="loadMarketplaceCategoryTree"
                                                    @focus.native="loadMarketplaceCategoryTree"
                                                />
                                                <!-- Fallback: si no encuentra la categoría que necesita, puede
                                                     solicitar una nueva al SuperAdmin. Siempre visible cuando no
                                                     hay categoría elegida. -->
                                                <div v-if="!form.marketplace_category_id"
                                                     style="font-size:11.5px;color:#6b7280;margin-top:6px">
                                                    ¿No encuentras tu categoría?
                                                    <a href="#" @click.prevent="openMpCategoryRequest" style="color:#4f46e5;font-weight:600;text-decoration:underline">Solicitar nueva categoría →</a>
                                                </div>

                                                <!-- Confirmación visible cuando hay categoria elegida —
                                                     muestra el path completo asi el seller esta seguro. -->
                                                <div v-if="form.marketplace_category_id && mp_category_breadcrumb_text"
                                                     class="ie-mp-cat-selected">
                                                    <span>✓ Categoría asignada:</span>
                                                    <strong>{{ mp_category_breadcrumb_text }}</strong>
                                                </div>

                                                <small v-else style="font-size:11px;color:#9ca3af">
                                                    Necesaria para que tu producto aparezca en marketplace · usada también para tu catálogo interno.
                                                </small>
                                            </div>
                                        </div>

                                        <!-- Marca: antes solo se podía poner en Productos (ERP) y
                                             la mayoría de fichas del marketplace salían sin ella. -->
                                        <div class="col-md-6">
                                            <div :class="{'has-danger': errors.brand_id}" class="form-group">
                                                <label class="control-label">
                                                    Marca
                                                    <small style="font-weight:normal;color:#6b7280;margin-left:4px">(se muestra en la ficha y ayuda a encontrar el producto)</small>
                                                </label>
                                                <el-select v-model="form.brand_id"
                                                           clearable
                                                           filterable
                                                           placeholder="Escribe la marca; Enter para crearla"
                                                           style="width:100%"
                                                           :filter-method="filterBrands"
                                                           @visible-change="onBrandDropdownChange"
                                                           @keydown.enter.native.prevent="createBrandFromSearch">
                                                    <el-option v-for="option in filteredBrands"
                                                               :key="option.id"
                                                               :label="option.name"
                                                               :value="option.id"></el-option>
                                                    <template slot="empty">
                                                        <p class="el-select-dropdown__empty">
                                                            {{ brandSearchQuery ? 'No existe esa marca' : 'Sin marcas todavía. Escribe el nombre y presiona Enter' }}
                                                        </p>
                                                        <div v-if="brandSearchQuery"
                                                             class="el-select-dropdown__item new-option"
                                                             @click.stop="createBrandFromSearch">
                                                            <span>Crear marca "{{ brandSearchQuery }}"</span>
                                                        </div>
                                                    </template>
                                                </el-select>
                                                <small v-if="errors.brand_id"
                                                       class="form-control-feedback"
                                                       v-text="errors.brand_id[0]"></small>
                                            </div>
                                        </div>

                                        <!-- ═════════ 2) CANALES DE VENTA (destacado) ═════════
                                             Subido al tope para que sea evidente dónde se vende
                                             el producto. Antes estaba escondido entre datos de
                                             compra y tags. -->
                                        <div class="col-md-12">
                                            <div class="ie-channels-card">
                                                <div class="ie-channels-card__head">Canales de venta</div>
                                                <div class="ie-channels-card__body">
                                                    <label class="ie-channel">
                                                        <el-checkbox v-model="form.apply_store">
                                                            <span class="ie-channel__title">Tu tienda virtual</span>
                                                        </el-checkbox>
                                                        <div class="ie-channel__hint">
                                                            Visible en <strong>{{ tenant_subdomain || 'tu tienda' }}.ebaemy.com</strong>
                                                        </div>
                                                    </label>
                                                    <label class="ie-channel">
                                                        <el-checkbox v-model="form.marketplace_publishable">
                                                            <span class="ie-channel__title">Marketplace ebaemy</span>
                                                        </el-checkbox>
                                                        <div class="ie-channel__hint">
                                                            Aparece en <strong>ebaemy.com/marketplace</strong> para todos
                                                            <el-tooltip content="Las solicitudes llegan como pedidos en el canal 'Marketplace ebaemy'." placement="top">
                                                                <i class="el-icon-info text-info" style="margin-left:4px;cursor:help"></i>
                                                            </el-tooltip>
                                                        </div>
                                                    </label>
                                                </div>

                                                <!-- Panel extra solo si publica en marketplace -->
                                                <div v-if="form.marketplace_publishable" class="ie-channels-card__extra">
                                                    <div v-if="!form.marketplace_category_id" class="ie-note ie-note--danger" style="margin-bottom:8px">
                                                        Selecciona una categoría arriba para poder publicar.
                                                    </div>
                                                    <!-- Fase 2 pricing — warning si publica en marketplace sin costo registrado.
                                                         Sin costo el sistema no puede validar pérdidas en descuentos/cupones.
                                                         Si BLOCK_MARKETPLACE_WITHOUT_COST=true en .env, ItemRequest bloquea
                                                         al guardar; sin ese flag solo advertimos visualmente. -->
                                                    <div v-if="!(parseFloat(form.purchase_unit_price) > 0)" class="ie-note ie-note--warn" style="margin-bottom:8px">
                                                        Sin <strong>precio de compra (costo)</strong> el sistema no puede validar márgenes ni pérdidas al aplicar descuentos. Regístralo en "Datos contables".
                                                    </div>
                                                    <div class="ie-mp-extra-row">
                                                        <div>
                                                            <label class="ie-mp-extra-label">Precio en marketplace</label>
                                                            <el-input-number v-model="form.mp_price" :min="0" :precision="2" :step="1"
                                                                placeholder="Igual al precio normal" controls-position="right" size="small"
                                                                style="width:100%"></el-input-number>
                                                            <small style="color:var(--ie-text-faint);font-size:11px">Vacío = precio de venta normal.</small>
                                                        </div>
                                                        <a href="#" @click.prevent="openMpCategoryRequest" class="ie-mp-extra-link">
                                                            ¿No encuentras una categoría adecuada?
                                                        </a>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- ═════════ 3) DATOS DE COMPRA Y ETIQUETADO (colapsable) ═════════
                                             Datos secundarios: el seller común no los toca al editar
                                             un producto. Por default cerrados; chevron + abrir manual. -->
                                        <div class="col-md-12">
                                            <details class="ie-collapse mt-2" :open="contableOpen" @toggle="contableOpen = $event.target.open">
                                                <summary class="ie-collapse__summary">
                                                    <span class="ie-collapse__chev">▼</span>
                                                    <strong>Datos contables y etiquetas</strong>
                                                    <span class="ie-collapse__hint">(compra, tags, área de preparación)</span>
                                                </summary>
                                                <div class="row mt-2">
                                                    <div class="col-md-6">
                                                        <div :class="{'has-danger': errors.purchase_affectation_igv_type_id}" class="form-group">
                                                            <label class="control-label">Tipo de afectación (Compra)</label>
                                                            <el-select v-model="form.purchase_affectation_igv_type_id">
                                                                <el-option v-for="option in affectation_igv_types"
                                                                        :key="option.id"
                                                                        :label="option.description"
                                                                        :value="option.id"></el-option>
                                                            </el-select>
                                                            <small v-if="errors.purchase_affectation_igv_type_id"
                                                                class="form-control-feedback"
                                                                v-text="errors.purchase_affectation_igv_type_id[0]"></small>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <div :class="{'has-danger': errors.purchase_unit_price}" class="form-group">
                                                            <label class="control-label">Precio Unitario (Compra)</label>
                                                            <el-input v-model="form.purchase_unit_price"
                                                                    type="number" min="0" step="0.0001"
                                                                    dusk="purchase_unit_price"
                                                                    @input="calculatePercentageOfProfitByPurchase"></el-input>
                                                            <small v-if="errors.purchase_unit_price"
                                                                class="form-control-feedback"
                                                                v-text="errors.purchase_unit_price[0]"></small>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <div class="form-group">
                                                            <label class="control-label">Tags</label>
                                                            <el-select v-model="form.tags_id" filterable multiple
                                                                       placeholder="Selecciona o crea etiquetas">
                                                                <el-option v-for="option in tags"
                                                                        :key="option.id"
                                                                        :label="option.name"
                                                                        :value="option.id"></el-option>
                                                            </el-select>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <div :class="{'has-danger': errors.preparation_area_id}" class="form-group">
                                                            <label class="control-label">Área de Preparación</label>
                                                            <el-select v-model="form.preparation_area_id" clearable placeholder="Seleccione">
                                                                <el-option v-for="area in preparation_areas"
                                                                        :key="area.id"
                                                                        :label="area.name"
                                                                        :value="area.id"></el-option>
                                                            </el-select>
                                                            <small v-if="errors.preparation_area_id"
                                                                class="form-control-feedback"
                                                                v-text="errors.preparation_area_id[0]"></small>
                                                        </div>
                                                    </div>
                                                </div>
                                            </details>
                                        </div>
                                    </div>
                                </div>
                            </div>


                            <!--<div class="col-md-12" v-if="form.warehouses">
                                <table class="table">
                                    <thead>
                                    <tr>
                                        <th>Ubicación</th>
                                        <th class="text-right">Stock</th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                    <tr v-for="row in form.warehouses">
                                        <th>{{ row.warehouse_description }}</th>
                                        <th class="text-right">{{ row.stock }}</th>
                                    </tr>
                                    </tbody>
                                </table>
                            </div>-->
                        </div>
                    </div>

                    <!-- ════════════ VARIANTES (talla, color, etc.) — Colapsable ════════════
                         El componente VariantsTab puede ser grande (tablas con
                         varias filas + matriz). Lo envolvemos en <details> con
                         el mismo patrón visual que descripción y datos contables.
                         Abierto por default si el producto ya tiene variantes. -->
                    <div class="col-md-12 mt-3">
                        <details class="ie-collapse ie-collapse--variants"
                                 :open="variantsSectionOpen"
                                 @toggle="variantsSectionOpen = $event.target.open">
                            <summary class="ie-collapse__summary">
                                <span class="ie-collapse__chev">▼</span>
                                <strong>Variantes del producto</strong>
                                <span class="ie-collapse__hint">
                                    talla, color, etc. (opcional)
                                </span>
                                <span v-if="form.has_variants" class="ie-collapse__badge">
                                    Activas
                                </span>
                            </summary>
                            <div class="ie-collapse__content">
                                <!-- Estado bloqueado: el producto aún no existe. NO mostramos botón
                                     "Guardar y continuar" acá porque genera duplicidad con el botón
                                     "Guardar" del bottom bar. En su lugar, el botón del bottom detecta
                                     que esta sección está expandida y cambia su label automáticamente a
                                     "Guardar y agregar variantes" + lleva al seller acá tras crear. -->
                                <div v-if="!form.id" style="color:var(--ie-text-muted);text-align:center;padding:22px 16px;background:var(--ie-surface-sunken);border:1px dashed var(--ie-border-strong);border-radius:var(--ie-radius)">
                                    <div style="font-weight:600;margin-bottom:4px;color:var(--ie-text)">Primero guarda el producto</div>
                                    <div style="font-size:12.5px">
                                        Usa <strong>"Guardar y agregar variantes"</strong> abajo: vuelves aquí y se habilitan las variantes.
                                    </div>
                                </div>
                                <variants-tab v-else
                                              :item-id="form.id"
                                              :parent-price="parseFloat(form.sale_unit_price) || 0"
                                              :parent-cost="parseFloat(form.purchase_unit_price) || 0"
                                              :landed-cost-extra-pct="parseFloat(form.landed_cost_extra_pct) || 0"
                                              :item-code="form.internal_id || form.item_code || ''"
                                              :is-marketplace-publishable="!!form.marketplace_publishable"
                                              :use-parent-image-initial="!!form.use_parent_image_for_variants"
                                              @use-parent-image-changed="form.use_parent_image_for_variants = $event"
                                              ></variants-tab>
                            </div>
                        </details>
                    </div>

                    <!-- ════════════ VIDEO DEL PRODUCTO (extra de pago) ════════════
                         Enlace a un video de TikTok / YouTube / Instagram que,
                         aprobado por ebaemy, sale en el marketplace. Sin el
                         extra activo muestra solo un aviso. -->
                    <div class="col-md-12 mt-3">
                        <product-video-section :item-id="form.id || null"></product-video-section>
                    </div>

                    <!-- Sticky bottom bar: el botón Guardar/Cancelar sigue al scroll
                         para que el seller no tenga que bajar hasta el final del form.
                         Position sticky + backdrop blur sobre el contenido detrás.

                         El label del botón Guardar cambia dinámicamente:
                         - "Guardar y agregar variantes" si el seller está creando un
                           producto nuevo Y abrió la sección de variantes
                         - "Guardar" en cualquier otro caso. -->
                    <div class="form-actions ie-sticky-actions text-end">
                        <el-button class="second-buton me-2" @click.prevent="close()">Cancelar</el-button>
                        <el-button :loading="loading_submit || uploadingImage"
                                :disabled="uploadingImage"
                                type="primary"
                                @click.prevent="submitFromBottomBar()">
                            {{ uploadingImage ? 'Subiendo imagen…' : saveButtonLabel }}
                        </el-button>
                    </div>
                </form>
            </el-tab-pane>
            <el-tab-pane :disabled="!fromRestaurant || (fromRestaurant && form.is_dish === false)" label="Insumos" name="supplies">
                <template #label>
                    <el-tooltip
                        v-if="!fromRestaurant || (fromRestaurant && form.is_dish == false)"
                        content="Solo se puede colocar insumos a los productos con receta"
                        placement="top"
                    >
                        <span>Insumos</span>
                    </el-tooltip>

                    <span v-else>Insumos</span>
                </template>
                <supplies-tab :itemId="recordId"></supplies-tab>
            </el-tab-pane>
            <el-tab-pane :disabled="!fromRestaurant" label="Modificadores" name="modifiers">
                <modifiers-tab :itemId="recordId"></modifiers-tab>
            </el-tab-pane>

            <!-- Tab "Variantes" eliminado: ahora vive inline al final del
                 tab General para que toda la edición rápida quede en una
                 sola vista. -->
        </el-tabs>
        <!-- <percentage-perception
                :showDialog.sync="showPercentagePerception"
                :percentage_perception="percentage_perception">
        </percentage-perception> -->

        <form-images ref="form_images"
                     :recordId="recordId"
                     :showDialog.sync="showDialogImages"
                     @saveImages="saveImages"></form-images>

        <el-dialog title="Solicitar nueva categoría" :visible.sync="mp_category_request_dialog" width="500px" append-to-body>
            <div style="font-size:13px;color:#555;margin-bottom:12px">
                Si no encuentras una categoría adecuada, envíala al equipo de ebaemy. Te avisaremos cuando sea aprobada.
            </div>
            <el-form label-position="top" size="small">
                <el-form-item label="Nombre sugerido *">
                    <el-input v-model="mp_category_request_form.suggested_name" placeholder="Ej: Accesorios para gatos"></el-input>
                </el-form-item>
                <el-form-item label="Categoría padre sugerida (opcional)">
                    <el-cascader
                        v-model="mp_category_request_form._parent_path"
                        :options="mp_category_tree"
                        :props="{ value: 'id', label: 'name', children: 'children', checkStrictly: true, emitPath: true }"
                        :show-all-levels="true"
                        placeholder="Sin padre (categoría raíz)"
                        filterable clearable style="width:100%"
                        @change="onMpRequestParentChange">
                    </el-cascader>
                </el-form-item>
                <el-form-item label="Descripción / motivo (opcional)">
                    <el-input v-model="mp_category_request_form.description" type="textarea" :rows="3"
                        placeholder="¿Qué tipo de productos publicarías aquí?"></el-input>
                </el-form-item>
            </el-form>
            <span slot="footer">
                <el-button size="small" @click="mp_category_request_dialog = false">Cancelar</el-button>
                <el-button size="small" type="primary" :loading="mp_category_request_sending" @click="submitMpCategoryRequest">Enviar solicitud</el-button>
            </span>
        </el-dialog>

    </el-dialog>
</template>

<style>
/* ═══════════════════════════════════════════════════════════════════
   SISTEMA DE DISEÑO — formulario de producto (rediseño profesional)
   Un solo acento (índigo, el primario existente). Neutros tintados al
   mismo hue. Semánticos desaturados, sólo para estados accionables.
   Todo scoped a .ie-items-dialog para no filtrar a otras vistas.
   ═══════════════════════════════════════════════════════════════════ */
.ie-items-dialog {
    --ie-accent:         oklch(0.52 0.20 277);
    --ie-accent-weak:    oklch(0.965 0.022 277);
    --ie-accent-border:  oklch(0.88 0.05 277);
    --ie-text:           oklch(0.30 0.02 277);
    --ie-text-muted:     oklch(0.53 0.015 277);
    --ie-text-faint:     oklch(0.66 0.012 277);
    --ie-surface:        oklch(0.995 0.003 277);
    --ie-surface-sunken: oklch(0.975 0.006 277);
    --ie-border:         oklch(0.92 0.008 277);
    --ie-border-strong:  oklch(0.86 0.01 277);
    --ie-ok:             oklch(0.56 0.12 155);
    --ie-ok-weak:        oklch(0.965 0.035 155);
    --ie-warn:           oklch(0.64 0.13 70);
    --ie-warn-weak:      oklch(0.965 0.045 80);
    --ie-danger:         oklch(0.56 0.17 27);
    --ie-danger-weak:    oklch(0.965 0.035 27);
    --ie-radius:         10px;
}
.el-tabs__item.is-disabled {
    pointer-events: auto !important;   /* No clics ni hover */
    cursor: not-allowed !important;
    opacity: 0.6;                      /* Opcional */
}

/* Quitar efectos hover */
.el-tabs__item.is-disabled:hover {
    color:  #c0c4cc !important;
    background-color: transparent !important;
    cursor: not-allowed !important;
}

/* ───────── Separadores de sección (Información básica / Imagen / etc.) ───────── */
/* Sección = etiqueta corta en mayúsculas + línea fina. Sin cards de color,
   sin side-stripes, sin gradientes. El aire y la tipografía hacen la jerarquía. */
.mp-form-section {
    margin: 26px 0 14px;
    padding: 0 0 7px;
    background: none;
    border: 0;
    border-bottom: 1px solid var(--ie-border);
    border-radius: 0;
}
.mp-form-section--alt,
.mp-form-section--variants {
    background: none;
    border: 0;
    border-bottom: 1px solid var(--ie-border);
}
.mp-form-section__head {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .09em;
    text-transform: uppercase;
    color: var(--ie-text-muted);
}
.mp-form-section--variants .mp-form-section__head { color: var(--ie-text-muted); }
.mp-form-section__hint {
    font-size: 12px;
    color: var(--ie-text-faint);
    margin-top: 4px;
    font-weight: 400;
    text-transform: none;
    letter-spacing: 0;
}
/* Labels de campo consistentes en todo el form */
.ie-items-dialog .control-label {
    font-size: 12.5px;
    font-weight: 600;
    color: var(--ie-text);
    margin-bottom: 5px;
}
.ie-items-dialog .form-group { margin-bottom: 15px; }
/* Texto de ayuda bajo campos, uniforme y discreto */
.ie-items-dialog .form-group > small:not(.form-control-feedback) { color: var(--ie-text-faint); }

/* ─────── Desplegable con <details> (descripción rica) ─────── */
.ie-collapse {
    border: 1px solid var(--ie-border);
    border-radius: var(--ie-radius);
    background: var(--ie-surface);
    overflow: hidden;
    margin-bottom: 12px;
}
.ie-collapse__summary {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 11px 14px;
    cursor: pointer;
    user-select: none;
    background: var(--ie-surface-sunken);
    list-style: none;          /* quita el triángulo nativo del browser */
    transition: background .12s;
    font-size: 13px;
    color: var(--ie-text);
}
.ie-collapse__summary::-webkit-details-marker { display: none; }
.ie-collapse__summary:hover { background: var(--ie-accent-weak); }
.ie-collapse__chev {
    color: var(--ie-text-faint);
    transition: transform .15s;
    font-size: 12px;
}
.ie-collapse[open] .ie-collapse__chev { transform: rotate(180deg); }
.ie-collapse__hint {
    font-size: 11.5px;
    color: var(--ie-text-faint);
    font-weight: 400;
    margin-left: 4px;
}
.ie-collapse__badge {
    margin-left: auto;
    font-size: 11px;
    font-weight: 600;
    color: var(--ie-text-muted);
    background: var(--ie-surface);
    border: 1px solid var(--ie-border-strong);
    padding: 2px 8px;
    border-radius: 999px;
}
.ie-collapse > *:not(summary) {
    padding: 12px 14px;
}

/* ─────── Badges de estado (header banner) ─────── */
.ie-status-badges {
    display: inline-flex;
    gap: 6px;
    flex-wrap: wrap;
}
.ie-status-badge {
    font-size: 11.5px;
    font-weight: 600;
    padding: 3px 9px;
    border-radius: 999px;
    border: 1px solid;
    line-height: 1.4;
    white-space: nowrap;
}
.ie-status-badge--on  { background:transparent; color:var(--ie-text); border-color:var(--ie-border-strong); }
.ie-status-badge--mp  { background:transparent; color:var(--ie-accent); border-color:var(--ie-accent-border); }
.ie-status-badge--off { background:transparent; color:var(--ie-text-faint); border-color:var(--ie-border); }

/* ─────── Banner de progreso (sticky top) ─────── */
.ie-progress-banner {
    position: sticky;
    top: 0;
    z-index: 20;
    background: var(--ie-surface);
    border: 1px solid var(--ie-border);
    border-radius: var(--ie-radius);
    padding: 12px 14px;
    margin-bottom: 18px;
    box-shadow: none;
}
.ie-progress-banner.is-ready-mp,
.ie-progress-banner.is-complete {
    background: var(--ie-surface);
    border-color: var(--ie-border);
}
.ie-progress-banner__head {
    display: flex;
    align-items: center;
    gap: 14px;
    margin-bottom: 10px;
}
.ie-progress-banner__title {
    font-size: 13px;
    font-weight: 600;
    color: var(--ie-text);
    white-space: nowrap;
}
.is-ready-mp .ie-progress-banner__title,
.is-complete .ie-progress-banner__title { color: var(--ie-text); }
.ie-progress-banner__title strong { font-weight: 700; }
.ie-progress-banner__bar {
    flex: 1;
    height: 6px;
    background: var(--ie-surface-sunken);
    border-radius: 999px;
    overflow: hidden;
    box-shadow: none;
}
.ie-progress-banner__bar-fill {
    height: 100%;
    background: var(--ie-accent);
    border-radius: 999px;
    transition: width .4s cubic-bezier(.22,1,.36,1);
}
.is-ready-mp .ie-progress-banner__bar-fill { background: var(--ie-warn); }
.is-complete .ie-progress-banner__bar-fill { background: var(--ie-ok); }
.ie-progress-banner__items {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}
.ie-progress-banner__chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 11.5px;
    font-weight: 500;
    padding: 4px 10px;
    border-radius: 999px;
    cursor: pointer;
    border: 1px solid var(--ie-border-strong);
    background: var(--ie-surface);
    color: var(--ie-text-muted);
    transition: border-color .12s, color .12s;
}
.ie-progress-banner__chip:hover { border-color: var(--ie-accent); color: var(--ie-text); }
.ie-progress-banner__chip.is-done {
    color: var(--ie-text);
    border-color: var(--ie-border);
}
.ie-progress-banner__chip.is-pending.is-required {
    color: var(--ie-danger);
    border-color: var(--ie-danger);
}
.ie-progress-banner__chip.is-pending.is-optional {
    color: var(--ie-text-faint);
    border-color: var(--ie-border);
    border-style: dashed;
}
.ie-progress-banner__chip-icon {
    width: 14px;
    height: 14px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 700;
    line-height: 1;
}
.ie-progress-banner__chip.is-done .ie-progress-banner__chip-icon {
    background: var(--ie-ok);
    color: #fff;
}
.ie-progress-banner__chip.is-pending.is-required .ie-progress-banner__chip-icon {
    background: var(--ie-danger);
    color: #fff;
}
.ie-progress-banner__chip.is-pending.is-optional .ie-progress-banner__chip-icon {
    background: transparent;
    color: var(--ie-text-faint);
    border: 1px solid var(--ie-border-strong);
}
/* Flash visual cuando se hace scroll a un campo */
@keyframes ie-flash-pulse {
    0%, 100% { box-shadow: 0 0 0 0 rgba(59, 130, 246, 0); }
    50%      { box-shadow: 0 0 0 6px rgba(59, 130, 246, .25); }
}
.ie-flash {
    animation: ie-flash-pulse 1.4s ease;
    border-radius: 8px;
}
@media (max-width: 767px) {
    .ie-progress-banner { padding: 10px 12px; margin-bottom: 12px; border-radius: 8px; }
    .ie-progress-banner__head { flex-direction: column; align-items: stretch; gap: 8px; margin-bottom: 8px; }
    .ie-progress-banner__title { white-space: normal; font-size: 12.5px; }
    .ie-progress-banner__items { gap: 4px; }
    .ie-progress-banner__chip { font-size: 11px; padding: 3px 8px; }
    .ie-progress-banner__chip-icon { width: 12px; height: 12px; font-size: 9px; }
}

/* ─────── Responsive global del form ─────── */
.ie-items-dialog .el-dialog__body { padding: 14px 18px; }
@media (min-width: 768px) {
    /* Casi pantalla completa (ver dialogWidth) con tope para monitores muy
       anchos, y margen inferior para que el pie no quede pegado al borde. */
    .ie-items-dialog { max-width: 1600px; margin-bottom: 2vh !important; }
}
@media (max-width: 767px) {
    /* En mobile NO forzamos full-screen con flex+altura fija: eso obligaba al
       body a ser el contenedor de scroll y chocaba con la estructura interna
       de los tabs de Element (el form se desbordaba bajo la máscara o se
       colapsaba). En su lugar el diálogo CRECE con su contenido y el scroll lo
       hace el contenedor exterior de Element (.el-dialog__wrapper ya trae
       overflow:auto). Header y footer quedan pegados con position:sticky.
       Resultado: sin blanco dentro de la caja, sin desborde, form completo. */
    .ie-items-dialog {
        margin: 0 auto !important;
        width: 100% !important;
        max-width: 100% !important;
        min-height: 100vh;        /* la tarjeta llena la pantalla → no se ve gris debajo */
        border-radius: 0 !important;
    }
    .ie-items-dialog .el-dialog__header {
        padding: 12px 14px;
        position: sticky;
        top: 0;
        z-index: 6;
        background: #fff;
        border-bottom: 1px solid #eef0f2;
    }
    /* padding-bottom amplio: deja sitio para el footer fijo y evita que el
       último campo quede tapado por él. */
    .ie-items-dialog .el-dialog__body { padding: 10px 14px 96px; }
    /* Header sections con menos padding */
    .mp-form-section { padding: 10px 12px !important; margin-bottom: 10px !important; }
    .mp-form-section__head h5 { font-size: 14px !important; }
    .mp-form-section__hint { font-size: 11.5px !important; }
    /* Element UI inputs/selects más compactos */
    .el-input__inner, .el-select .el-input__inner, .el-cascader .el-input__inner {
        height: 36px !important;
        line-height: 36px !important;
        font-size: 14px;
    }
    .control-label { font-size: 12.5px; margin-bottom: 4px; }
    /* CKEditor no se desborda */
    .ck-editor__main { max-width: 100%; overflow-x: auto; }
    /* Footer fijo al fondo de la pantalla (no sticky): los botones quedan
       anclados abajo siempre, sin importar el largo del form. Así el espacio
       sobre ellos se lee como margen, nunca como hueco roto. */
    .ie-items-dialog .ie-sticky-actions {
        position: fixed !important;
        left: 0;
        right: 0;
        bottom: 0;
        margin: 0 !important;
        padding: 10px 14px calc(10px + env(safe-area-inset-bottom)) !important;
        z-index: 10;
    }
    .ie-sticky-actions .el-button { padding: 10px 14px; font-size: 14px; }
}
@media (max-width: 480px) {
    /* Smartphone pequeño: tipografía más chica + secciones más estrechas */
    .ie-items-dialog .el-dialog__body { padding: 8px 10px 12px; }
    .mp-form-section { padding: 8px 10px !important; }
    .form-group { margin-bottom: 10px; }
}

/* ─────── Card "Imagen principal + Galería adicional" ─────── */
.ie-image-card {
    display: flex;
    flex-direction: column;
    gap: 18px;
    padding: 14px;
    background: #fff;
    border: 1px solid #e5e7eb;
    border-radius: 10px;
    box-shadow: 0 1px 2px rgba(0,0,0,.03);
}
.ie-image-card__section { display: flex; flex-direction: column; gap: 8px; }

/* Modo horizontal: imagen principal a la izquierda (fija) + galería en fila a la derecha */
.ie-image-card--row {
    flex-direction: row;
    align-items: stretch;
    gap: 18px;
}
.ie-image-card__primary-wrap {
    display: flex;
    flex-direction: column;
    gap: 6px;
    width: 140px;
    flex-shrink: 0;
}
.ie-image-card__gallery-wrap {
    display: flex;
    flex-direction: column;
    gap: 8px;
    flex: 1;
    min-width: 0;
    border-left: 1px solid #e5e7eb;
    padding-left: 18px;
}
/* Strip horizontal de thumbs — scroll si hay muchos */
.ie-image-card__strip {
    display: flex;
    flex-direction: row;
    gap: 8px;
    overflow-x: auto;
    padding-bottom: 4px;
    scrollbar-width: thin;
}
.ie-image-card__strip::-webkit-scrollbar { height: 6px; }
.ie-image-card__strip::-webkit-scrollbar-thumb { background: #d1d5db; border-radius: 3px; }
.ie-image-card__strip .ie-image-card__thumb,
.ie-image-card__strip .ie-image-card__add {
    width: 90px;
    height: 90px;
    aspect-ratio: unset;
    flex-shrink: 0;
}
@media (max-width: 767px) {
    .ie-image-card--row { flex-direction: column; }
    .ie-image-card__primary-wrap { width: 100%; }
    .ie-image-card__gallery-wrap {
        border-left: none;
        border-top: 1px solid #e5e7eb;
        padding-left: 0;
        padding-top: 14px;
    }
}
.ie-image-card__label {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    font-size: 13px;
    font-weight: 600;
    color: #1f2937;
}
.ie-image-card__hint {
    font-size: 11.5px;
    color: #6b7280;
    line-height: 1.4;
}
.ie-image-card__hint strong { color: #374151; }
.ie-image-card__ok-pill {
    font-size: 10px;
    font-weight: 700;
    padding: 2px 6px;
    border-radius: 999px;
    background: #dcfce7;
    color: #166534;
    border: 1px solid #86efac;
}
.ie-image-card__count-pill {
    font-size: 11px;
    font-weight: 600;
    padding: 2px 8px;
    border-radius: 999px;
    background: #dbeafe;
    color: #1d4ed8;
    border: 1px solid #93c5fd;
}
.ie-image-card__count-pill--empty {
    background: #f3f4f6;
    color: #9ca3af;
    border-color: #e5e7eb;
}

/* Imagen principal: avatar uploader grande, cuadrado, prominente */
.ie-primary-upload .el-upload {
    width: 100%;
    aspect-ratio: 1 / 1;
    border: 2px dashed #cbd5e1;
    border-radius: 8px;
    background: #fafbfc;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: border-color .12s, background .12s;
    overflow: hidden;
}
.ie-primary-upload .el-upload:hover {
    border-color: #3b82f6;
    background: #f0f9ff;
}
.ie-primary-upload__img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}
.ie-primary-upload__empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 6px;
    color: #94a3b8;
    font-size: 12.5px;
    font-weight: 500;
}
.ie-primary-upload__empty i {
    font-size: 28px;
    color: #3b82f6;
}

/* Galería: grid 3-cols */
.ie-image-card__grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 6px;
}
.ie-image-card__thumb,
.ie-image-card__add {
    aspect-ratio: 1 / 1;
    border-radius: 6px;
    overflow: hidden;
    border: 1px solid #e5e7eb;
    background: #f9fafb;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: center;
    transition: border-color .12s, transform .08s;
}
.ie-image-card__thumb:hover,
.ie-image-card__add:hover {
    border-color: #3b82f6;
    transform: translateY(-1px);
}
.ie-image-card__thumb img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}
.ie-image-card__add {
    flex-direction: column;
    gap: 2px;
    color: #6b7280;
    background: #fff;
    border: 1px dashed #cbd5e1;
    font-size: 10.5px;
    font-weight: 600;
}
.ie-image-card__add i { font-size: 16px; color: #3b82f6; }

.ie-image-card__thumb { position: relative; cursor: default; }
.ie-image-card__thumb.is-uploading { color: #3b82f6; font-size: 20px; }
.ie-image-card__add-upload { flex-shrink: 0; }
.ie-image-card__add-upload .el-upload { display: block; }
.ie-thumb-btn {
    position: absolute;
    border: 0;
    cursor: pointer;
    line-height: 1;
    opacity: 0;
    transition: opacity .12s;
}
.ie-thumb-btn--del {
    top: 3px;
    left: 3px;
    width: 22px;
    height: 22px;
    border-radius: 999px;
    background: rgba(17, 24, 39, .75);
    color: #fff;
    font-size: 15px;
}
.ie-thumb-btn--star {
    left: 0;
    right: 0;
    bottom: 0;
    padding: 5px 0;
    background: rgba(17, 24, 39, .75);
    color: #fde68a;
    font-size: 10.5px;
    font-weight: 600;
}
.ie-thumb-btn--star:disabled { cursor: not-allowed; color: #9ca3af; }
.ie-image-card__thumb:hover .ie-thumb-btn,
.ie-thumb-btn:focus-visible { opacity: 1; }
/* En pantallas táctiles no hay hover: los botones siempre a la vista. */
@media (hover: none) {
    .ie-thumb-btn { opacity: 1; }
}

/* Thumb pendiente de guardar (subido via upload-async pero el item aún no se guardó) */
.ie-image-card__thumb.is-pending {
    border: 2px dashed #f59e0b;
    background: #fffbeb;
    position: relative;
}
.ie-image-card__thumb.is-pending::after {
    content: '⏳';
    position: absolute;
    top: 2px;
    right: 2px;
    font-size: 11px;
    background: rgba(255,255,255,.9);
    border-radius: 999px;
    padding: 1px 4px;
    line-height: 1;
}
.ie-image-card__hint-pending {
    font-size: 11px;
    color: #92400e;
    background: #fffbeb;
    border: 1px solid #fcd34d;
    border-radius: 6px;
    padding: 4px 8px;
    display: inline-block;
}
.ie-image-card__hint-pending strong { color: #78350f; }

/* ─────── Sección colapsable (Imagen y categorización) ─────── */
.mp-form-section--collapsible {
    cursor: pointer;
    user-select: none;
    transition: background .12s;
}
.mp-form-section--collapsible:hover { filter: brightness(0.97); }
.mp-form-section--collapsible .mp-form-section__head {
    display: flex;
    align-items: center;
    gap: 8px;
}
.mp-form-section--collapsible.is-collapsed { margin-bottom: 6px; }
.mp-collapse-chev {
    color: #6b7280;
    font-size: 11px;
    transition: transform .15s;
    display: inline-block;
}
.mp-collapse-chev.is-open { transform: rotate(90deg); }

/* ─────── Card destacado de canales de venta ─────── */
/* ── Selector de categoría oficial marketplace — más intuitivo ── */
.ie-mp-cat-suggestions {
    margin: 0 0 10px;
    padding: 10px 12px;
    background: var(--ie-surface-sunken);
    border: 1px solid var(--ie-border);
    border-radius: 8px;
}
.ie-mp-cat-suggestions__head {
    font-size: 12px;
    color: var(--ie-text-muted);
    margin-bottom: 8px;
}
.ie-mp-cat-suggestions__head small { color: var(--ie-text-faint); margin-left: 4px; font-weight: 400; }
.ie-mp-cat-suggestions__chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}
.ie-mp-cat-chip {
    background: var(--ie-surface);
    border: 1px solid var(--ie-accent-border);
    color: var(--ie-accent);
    padding: 5px 12px;
    border-radius: 999px;
    font-size: 12.5px;
    font-weight: 600;
    cursor: pointer;
    transition: background .12s, color .12s;
}
.ie-mp-cat-chip:hover {
    background: var(--ie-accent);
    color: #fff;
}
.ie-mp-cat-tip {
    margin: 0 0 8px;
    padding: 8px 11px;
    background: var(--ie-surface-sunken);
    border: 1px solid var(--ie-border);
    border-radius: 8px;
    font-size: 12px;
    color: var(--ie-text-muted);
}
.ie-mp-cat-tip em { color: var(--ie-text); font-style: normal; font-weight: 600; }
.ie-mp-cat-selected {
    margin-top: 8px;
    padding: 7px 11px;
    background: var(--ie-accent-weak);
    border: 1px solid var(--ie-accent-border);
    border-radius: 8px;
    font-size: 12.5px;
    color: var(--ie-text);
}
.ie-mp-cat-selected span { color: var(--ie-accent); margin-right: 4px; font-weight: 600; }
.ie-mp-cat-selected strong { font-weight: 700; }

/* ─────── Nota / aviso unificado (reemplaza los 9 callouts de colores) ─────── */
.ie-note {
    font-size: 12px;
    line-height: 1.45;
    color: var(--ie-text-muted);
    background: var(--ie-surface-sunken);
    border: 1px solid var(--ie-border);
    border-radius: 8px;
    padding: 8px 11px;
}
.ie-note strong { color: var(--ie-text); font-weight: 600; }
.ie-note--warn   { color: var(--ie-warn);   background: var(--ie-warn-weak);   border-color: color-mix(in oklch, var(--ie-warn) 30%, transparent); }
.ie-note--danger { color: var(--ie-danger); background: var(--ie-danger-weak); border-color: color-mix(in oklch, var(--ie-danger) 30%, transparent); }
.ie-note--warn strong, .ie-note--danger strong { color: inherit; }
.ie-note--link { display: block; text-decoration: none; cursor: pointer; transition: border-color .12s; }
.ie-note--link:hover { border-color: var(--ie-accent); color: var(--ie-accent); }
.ie-note--link strong { color: var(--ie-accent); }

/* Chip de margen: semántico (verde/ámbar/rojo) porque comunica salud del
   margen, un estado accionable. Punto de color + etiqueta, sin emoji. */
.ie-margin-chip {
    margin-top: 8px;
    padding: 8px 11px;
    border-radius: 8px;
    font-size: 11.5px;
    line-height: 1.55;
    border: 1px solid var(--ie-border);
    background: var(--ie-surface-sunken);
    display: flex;
    flex-direction: column;
    gap: 1px;
}
.ie-margin-chip__label { font-weight: 700; position: relative; padding-left: 14px; }
.ie-margin-chip__label::before {
    content: '';
    position: absolute; left: 0; top: 50%; transform: translateY(-50%);
    width: 8px; height: 8px; border-radius: 999px; background: currentColor;
}
.ie-margin-chip__profit { color: var(--ie-text-muted); }
.ie-margin-chip__action { color: var(--ie-accent); font-weight: 600; text-decoration: none; }
.ie-margin-chip__action:hover { text-decoration: underline; }
.ie-margin-chip.is-ok               { background: var(--ie-ok-weak);     border-color: color-mix(in oklch, var(--ie-ok) 28%, transparent); }
.ie-margin-chip.is-ok .ie-margin-chip__label { color: var(--ie-ok); }
.ie-margin-chip.is-warn_below_target { background: var(--ie-warn-weak);  border-color: color-mix(in oklch, var(--ie-warn) 28%, transparent); }
.ie-margin-chip.is-warn_below_target .ie-margin-chip__label { color: var(--ie-warn); }
.ie-margin-chip.is-warn_below_min,
.ie-margin-chip.is-block_below_cost  { background: var(--ie-danger-weak); border-color: color-mix(in oklch, var(--ie-danger) 28%, transparent); }
.ie-margin-chip.is-warn_below_min .ie-margin-chip__label,
.ie-margin-chip.is-block_below_cost .ie-margin-chip__label { color: var(--ie-danger); }

.ie-channels-card {
    border: 1px solid var(--ie-border);
    border-radius: var(--ie-radius);
    background: transparent;
    padding: 0;
    margin-bottom: 12px;
    overflow: hidden;
}
.ie-channels-card__head {
    font-size: 11px;
    font-weight: 700;
    color: var(--ie-text-muted);
    padding: 10px 14px;
    letter-spacing: .09em;
    text-transform: uppercase;
    border-bottom: 1px solid var(--ie-border);
    background: var(--ie-surface-sunken);
}
.ie-channels-card__body {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
    padding: 12px 14px;
}
@media (max-width: 720px) {
    .ie-channels-card__body { grid-template-columns: 1fr; }
}
.ie-channel {
    display: block;
    padding: 11px 12px;
    background: var(--ie-surface);
    border: 1px solid var(--ie-border);
    border-radius: 8px;
    cursor: pointer;
    transition: border-color .12s;
    margin: 0;
}
.ie-channel:hover { border-color: var(--ie-accent); }
.ie-channel__title { font-weight: 600; color: var(--ie-text); font-size: 13px; }
.ie-channel__hint  { font-size: 11.5px; color: var(--ie-text-muted); margin-top: 3px; }
.ie-channels-card__extra {
    margin: 0 14px 14px;
    padding: 11px 12px;
    background: var(--ie-surface-sunken);
    border: 1px solid var(--ie-border);
    border-radius: 8px;
}
.ie-mp-extra-row {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    align-items: flex-end;
    justify-content: space-between;
}
.ie-mp-extra-row > div { flex: 1; min-width: 180px; }
.ie-mp-extra-label {
    display: block;
    font-size: 12px;
    color: var(--ie-text-muted);
    font-weight: 500;
    margin-bottom: 3px;
}
.ie-mp-extra-link {
    font-size: 11px;
    color: var(--ie-accent);
    text-decoration: none;
    white-space: nowrap;
}
.ie-mp-extra-link:hover { text-decoration: underline; }

/* ─────── Colapsable variantes — más espacioso ─────── */
.ie-collapse--variants .ie-collapse__content { padding: 14px; }
@media (max-width: 767px) {
    /* Las tarjetas de variante ya traen su propio relleno: en el celular cada
       píxel de ancho cuenta para las fotos. */
    .ie-collapse--variants .ie-collapse__content { padding: 8px 4px; }
}

/* ─────── Sticky action bar al fondo del dialog ─────── */
.ie-sticky-actions {
    position: sticky;
    bottom: 0;
    margin: 18px -20px -20px;        /* compensa el padding del el-dialog__body */
    padding: 12px 20px;
    background: rgba(255,255,255,.96);
    backdrop-filter: blur(8px);
    -webkit-backdrop-filter: blur(8px);
    border-top: 1px solid #e5e7eb;
    z-index: 5;
    box-shadow: 0 -4px 12px -8px rgba(0,0,0,.08);
}
.mp-form-section__head {
    font-size: 14px;
    font-weight: 700;
    color: #065f46;
    line-height: 1.3;
}
.mp-form-section--alt .mp-form-section__head { color: #1e40af; }
.mp-form-section__hint {
    font-size: 12px;
    color: #047857;
    margin-top: 2px;
}
.mp-form-section--alt .mp-form-section__hint { color: #1d4ed8; }
.mp-form-subhead {
    font-size: 12px;
    font-weight: 700;
    color: #64748b;
    text-transform: uppercase;
    letter-spacing: .4px;
    margin-bottom: 6px;
    padding-bottom: 4px;
    border-bottom: 1px dashed #e2e8f0;
}
</style>

<script>
// import PercentagePerception from './partials/percentage_perception.vue'
import FormImages from "./partials/form_images.vue";
import SuppliesTab from "../../../../../modules/Restaurant/Resources/assets/js/views/items/supplies-tab.vue";
import ModifiersTab from "../../../../../modules/Restaurant/Resources/assets/js/views/items/modifiers-tab.vue";
import VariantsTab from "../items/partials/variants-tab.vue";
import ClassicEditor from '@ckeditor/ckeditor5-build-classic';
import VueCkeditor from 'vue-ckeditor5';
import { imageCompressor } from '../../../mixins/imageCompressor';
import QuitarFondo from '../items/partials/QuitarFondo.vue';
import DescripcionAsistida from '../items/partials/DescripcionAsistida.vue';
import ProductVideoSection from './partials/ProductVideoSection.vue';

export default {
    mixins: [imageCompressor],
    props: ['showDialog', 'recordId', 'external', 'fromRestaurant'],
    components: {
        DescripcionAsistida,
        QuitarFondo,
        ProductVideoSection,
        FormImages,
        SuppliesTab,
        ModifiersTab,
        VariantsTab,
        'vue-ckeditor': VueCkeditor.component
    },

    data() {
        return {
            activeTab: 'general',
            // Toggle del bloque "Imagen y categorización" — abierto por
            // default; se cierra automáticamente al editar un producto que
            // ya tiene imagen + categoría (loadRecord ajusta este flag).
            imageSectionOpen: true,
            // Toggle manual del bloque Descripción (CKEditor). Antes estaba
            // bindeado a `!form.mp_notes` que reaccionaba con cada keystroke
            // cerrando el editor al primer carácter. Ahora el usuario lo
            // controla y loadRecord lo ajusta una sola vez al inicio.
            mpDescOpen: true,
            specsOpen: false,
            brands: [],
            filteredBrands: [],
            brandSearchQuery: '',
            // Toggle del bloque "Datos contables y etiquetas".
            contableOpen: false,
            // Toggle del bloque Variantes — controlado por el usuario via
            // click en el chevron. Se inicializa desde hasVariantsOpen
            // en loadRecord. Sirve para que el botón Guardar del bottom
            // bar cambie a "Guardar y agregar variantes" cuando el usuario
            // expandió esta sección estando en producto nuevo.
            variantsSectionOpen: false,
            // Galería de fotos adicionales (item_images). Se carga en
            // loadRecord vía GET /items/images/{id} y se refresca cuando
            // el dialog cierra (saveImages).
            galleryImages: [],
            // Fotos de la galería subiéndose ahora (miniaturas con spinner) y
            // vistas previas locales por uid del archivo.
            galleryUploading: 0,
            galleryPreviews: {},
            // Foto de la galería tocada: muestra «★ Principal» y «Quitar».
            pickedGalleryKey: null,
            // URL de la principal guardada, para mostrarla en la galería si
            // el vendedor elige otra con ★ Principal.
            primaryOriginalUrl: null,
            // Ancho del viewport — alimenta los computed dialogWidth/dialogTop
            // para que el modal se ajuste a celular/tablet/desktop. Se actualiza
            // en el resize handler (mounted/beforeDestroy).
            viewportWidth: (typeof window !== 'undefined' ? window.innerWidth : 1200),
            // Subdomain del tenant para el texto "tu_subdomain.ebaemy.com"
            // en el card de canales. Se lee de window si está disponible.
            tenant_subdomain: (typeof window !== 'undefined' && window.location)
                ? (window.location.hostname.split('.')[0] || '')
                : '',
            loading_search: false,
            tags: [],
            categories: [],
            preparation_areas: [],
            form_category: {add: false, name: null, id: null},
            warehouses: [],
            loading_submit: false,
            uploadingImage: false,
            categorySearchQuery: '',
            showPercentagePerception: false,
            filteredCategories: [],
            has_percentage_perception: false,
            percentage_perception: null,
            titleDialog: null,
            resource: 'items',
            errors: {},
            headers: headers_token,
            form: {},
            // Fase 2 pricing — snapshot calculado por backend con debounce
            priceSnapshot: null,
            priceRecommendation: null,
            priceCalcDebounceId: null,
            advancedPricingOpen: false,
            pricingSettings: null,
            unit_types: [],
            currency_types: [],
            system_isc_types: [],
            affectation_igv_types: [],
            accounts: [],
            show_has_igv: true,
            show_unit_type: true,
            have_account: false,
            editors: {
                classic: ClassicEditor
            },
            item_unit_type: {
                id: null,
                unit_type_id: null,
                quantity_unit: 0,
                price1: 0,
                price2: 0,
                price3: 0,
                price_default: 2,

            },
            showDialogImages: false,
            attribute_types: [],
            mp_category_tree: [],
            mp_category_loading: false,
            // Bump para forzar re-mount del el-cascader cuando llegan tree+
            // record en momentos distintos. Element UI cascader 2.x tiene
            // un bug donde no re-renderiza si v-model y :options cambian
            // muy cercanos en el tiempo. Re-mount fuerza la hidratación.
            cascaderKey: 0,
            mp_category_request_dialog: false,
            mp_category_request_form: {
                suggested_name: '',
                suggested_parent_id: null,
                description: '',
            },
            mp_category_request_sending: false,
            mp_category_suggestions: [],
        }
    },
    computed: {
        // Si el producto NO tiene variantes aún, dejamos cerrado por default
        // (probablemente no las necesita). Si ya tiene, abrimos para que el
        // seller vea el listado al editar.
        hasVariantsOpen() {
            return !!(this.form && this.form.has_variants)
        },
        // El el-dialog no se adapta solo: en mobile (<768px) el 65% deja
        // mucho espacio en blanco a los lados. Calculamos según el ancho
        // del viewport. Refresca via this.viewportWidth en mounted/resize.
        dialogWidth() {
            const w = this.viewportWidth || (typeof window !== 'undefined' ? window.innerWidth : 1200)
            // Casi pantalla completa desde tablet: las variantes, con su foto
            // principal y su galería, necesitan sitio para cargarse rápido. En
            // escritorio el tope de ancho (CSS .ie-items-dialog) evita líneas
            // de texto interminables en monitores muy anchos.
            if (w < 768) return '100%'        // celular: pantalla completa
            if (w < 1200) return '96%'        // tablet
            return '94%'                       // escritorio
        },
        dialogTop() {
            const w = this.viewportWidth || (typeof window !== 'undefined' ? window.innerWidth : 1200)
            return w < 768 ? '0' : '2vh'      // mobile: pegado arriba
        },
        // Galería unificada: fotos persistidas en DB (galleryImages, de
        // /items/images/{id}) + fotos recién subidas via upload-async
        // (form.multi_images) que todavía no se guardaron. Los pending
        // se marcan con _pending para mostrar el badge ⏳.
        // _kind: 'persisted' (item_images), 'pending' (form.multi_images) u
        // 'original' (la principal guardada que se bajó a la galería con
        // ★ Principal; se puede volver a subir).
        allGalleryImages() {
            const persisted = (this.galleryImages || [])
                .filter(img => img.id !== this.form.primary_gallery_id)
                .map((img, i) => ({
                    url: img.url,
                    id: img.id,
                    _kind: 'persisted',
                    _key: 'p_' + (img.id || i),
                    _pending: false,
                }))
            const original = (this.form.previous_primary_to_gallery && this.primaryOriginalUrl)
                ? [{ url: this.primaryOriginalUrl, _kind: 'original', _key: 'orig', _pending: true }]
                : []
            const pending = (this.form.multi_images || []).map((img, i) => ({
                url: img.url || img.image_url || img.temp_image,
                _kind: 'pending',
                _index: i,
                _key: 'n_' + (img._uid || img.filename || i),
                _pending: true,
            }))
            return [...persisted, ...original, ...pending]
        },
        pickedGalleryImage() {
            if (!this.pickedGalleryKey) return null
            return this.allGalleryImages.find(img => img._key === this.pickedGalleryKey) || null
        },
        hasPrimaryImage() {
            const url = this.form.image_url
            return !!url && !/imagen-no-disponible/.test(url)
        },
        hasPendingImages() {
            return (this.form.multi_images || []).length > 0
        },
        pendingImagesCount() {
            return (this.form.multi_images || []).length
        },
        // Label dinámico del botón Guardar del bottom bar. Si el seller está
        // creando producto nuevo AND tiene expandida la sección Variantes,
        // asumimos que quiere ir a variantes después → cambia el texto +
        // dispara submit con keepOpen=true.
        saveButtonLabel() {
            if (!this.form.id && this.wantsVariantsAfterSave) {
                return 'Guardar y agregar variantes'
            }
            return 'Guardar'
        },
        wantsVariantsAfterSave() {
            // Solo cuando estamos creando nuevo Y el usuario expandió la
            // sección de variantes manualmente. Esto refleja intención de
            // ir a configurar variantes después del save.
            return !this.form.id && this.variantsSectionOpen
        },
        // Resuelve el breadcrumb textual de la categoría seleccionada
        // navegando el árbol con marketplace_category_path. Ej:
        // "Hogar › Decoración › Plantas artificiales"
        mp_category_breadcrumb_text() {
            const path = this.form.marketplace_category_path
            const tree = this.mp_category_tree || []
            if (!Array.isArray(path) || !path.length || !tree.length) return ''
            const names = []
            let nodes = tree
            for (const id of path) {
                const node = nodes.find(n => Number(n.id) === Number(id))
                if (!node) return ''
                names.push(node.name)
                nodes = node.children || []
            }
            return names.join(' › ')
        },
        // Items que componen el checklist del banner de progreso. Cada uno tiene:
        //   key      identificador estable para v-for
        //   label    texto del chip
        //   status   'done' | 'pending'
        //   required true = obligatorio para guardar/publicar; false = recomendado
        //   target   selector CSS o data-key para hacer scroll al campo
        //   hint     tooltip explicativo
        completionItems() {
            const f = this.form || {}
            const has = v => !!v && (typeof v !== 'string' || v.trim() !== '')
            const items = [
                {
                    key: 'name',
                    label: 'Nombre',
                    required: true,
                    // En este proyecto el campo "Nombre" del UI se guarda en
                    // items.description (convencion legacy SUNAT). El input
                    // tiene v-model="form.description" — chequeamos ambos
                    // para no romper si algun caller usa el campo 'name'.
                    status: (has(f.description) || has(f.name)) ? 'done' : 'pending',
                    target: '[dusk="description"]',
                    hint: 'El nombre del producto es obligatorio',
                },
                {
                    key: 'price',
                    label: 'Precio',
                    required: true,
                    status: parseFloat(f.sale_unit_price) > 0 ? 'done' : 'pending',
                    target: '[dusk="sale_unit_price"]',
                    hint: 'El precio de venta debe ser mayor a 0',
                },
                {
                    key: 'image',
                    label: 'Imagen principal',
                    required: true,
                    status: has(f.image_url) ? 'done' : 'pending',
                    target: '.ie-primary-upload',
                    hint: 'Sube al menos 1 foto para que el cliente vea el producto',
                },
                {
                    key: 'mp_category',
                    label: 'Categoría',
                    required: !!f.marketplace_publishable,
                    status: f.marketplace_category_id ? 'done' : 'pending',
                    target: '.el-cascader',
                    hint: 'Obligatoria si publicas en marketplace',
                },
                {
                    key: 'description',
                    label: 'Descripción',
                    required: false,
                    status: has(f.mp_notes) ? 'done' : 'pending',
                    target: '.ie-collapse',
                    hint: 'Recomendado: productos con descripción venden 3x más',
                },
                {
                    key: 'gallery',
                    label: 'Más fotos (2+)',
                    required: false,
                    status: this.allGalleryImages.length >= 2 ? 'done' : 'pending',
                    target: '.ie-image-card',
                    hint: 'Recomendado: 2+ fotos mejoran la conversión hasta 40%',
                },
            ]
            return items
        },
        completionPercent() {
            const items = this.completionItems
            if (!items.length) return 0
            const done = items.filter(i => i.status === 'done').length
            return Math.round((done / items.length) * 100)
        },
    },
    watch: {
        'form.marketplace_publishable'(val) {
            if (val) {
                this.loadMarketplaceCategoryTree()
                this.suggestMpCategoryFromTenant()
            } else {
                this.mp_category_suggestions = []
            }
        },
        'form.category_id'() {
            // Si el seller cambia su categoría interna mientras el toggle MP
            // está activo y aún no eligió una oficial, recalcular sugerencias
            if (this.form.marketplace_publishable && !this.form.marketplace_category_id) {
                this.suggestMpCategoryFromTenant()
            }
        },
        // Fase 2 pricing — cualquier cambio en inputs de costo/margen dispara recalc
        'form.purchase_unit_price'() { this.scheduleRecalcPriceSnapshot() },
        'form.landed_cost_extra_pct'() { this.scheduleRecalcPriceSnapshot() },
        'form.target_margin_pct'() { this.scheduleRecalcPriceSnapshot() },
        'form.min_margin_pct'() { this.scheduleRecalcPriceSnapshot() },
        'form.compare_at_price'() { this.scheduleRecalcPriceSnapshot() },
    },
    mounted() {
        // Listener para que el modal se reajuste si el seller rota el
        // celular (portrait <-> landscape) o redimensiona la ventana.
        this._onResize = () => { this.viewportWidth = window.innerWidth }
        window.addEventListener('resize', this._onResize)
    },
    beforeDestroy() {
        if (this._onResize) window.removeEventListener('resize', this._onResize)
    },
    created() {
        this.initForm()
        this.$http.get(`/${this.resource}/tables`)
            .then(response => {
                this.unit_types = response.data.unit_types
                this.accounts = response.data.accounts
                this.currency_types = response.data.currency_types
                this.system_isc_types = response.data.system_isc_types
                this.affectation_igv_types = response.data.affectation_igv_types
                this.warehouses = response.data.warehouses
                this.categories = response.data.categories
                this.tags = response.data.tags
                this.attribute_types = response.data.attribute_types
                this.brands = response.data.brands || []
                this.filteredBrands = this.brands

                this.form.sale_affectation_igv_type_id = (this.affectation_igv_types.length > 0) ? this.affectation_igv_types[0].id : null
                this.form.purchase_affectation_igv_type_id = (this.affectation_igv_types.length > 0) ? this.affectation_igv_types[0].id : null
                this.filteredCategories = this.categories;
            })

        // Cargar áreas de preparación
        this.$http.get('/restaurant/preparation-areas')
            .then(response => {
                if (response.data.success) {
                    this.preparation_areas = response.data.data
                }
            })
            .catch(() => {
                this.preparation_areas = []
            })

        this.$eventHub.$on('submitPercentagePerception', (data) => {
            this.form.percentage_perception = data
            if (!this.form.percentage_perception) this.has_percentage_perception = false
        })

    },
    methods: {

        changeIsDish() {
            if (!this.form.is_dish) {
                this.form.unit_type_id = 'NIU';
                this.show_unit_type = true;
            } else {
                this.form.unit_type_id = 'ZZ';
                this.show_unit_type = !this.form.is_dish;
            }
        },

        saveCategory() {
            this.form_category.add = false

            this.$http.post(`/categories`, this.form_category)
                .then(response => {
                    if (response.data.success) {
                        this.$message.success(response.data.message)
                        this.categories.push(response.data.data)
                        this.filteredCategories = this.categories
                        this.form_category.name = null
                    } else {
                        this.$message.error('No se guardaron los cambios')
                    }
                })
                .catch(error => {

                })
        },
        filterBrands(query) {
            this.brandSearchQuery = query
            const q = (query || '').toLowerCase()
            this.filteredBrands = q
                ? this.brands.filter(b => (b.name || '').toLowerCase().includes(q))
                : this.brands
        },
        onBrandDropdownChange(visible) {
            if (!visible) this.brandSearchQuery = ''
            this.filteredBrands = this.brands
        },
        createBrandFromSearch() {
            const name = (this.brandSearchQuery || '').trim()
            if (!name) return
            // Si ya existe (distinta mayúscula), se elige en vez de duplicarla.
            const existente = this.brands.find(b => (b.name || '').toLowerCase() === name.toLowerCase())
            if (existente) {
                this.form.brand_id = existente.id
                this.brandSearchQuery = ''
                return
            }
            this.$http.post(`/brands`, { name, add: false, id: null })
                .then(response => {
                    if (!response.data.success) {
                        this.$message.error(response.data.message || 'No se pudo crear la marca')
                        return
                    }
                    this.brands.push(response.data.data)
                    this.filteredBrands = this.brands
                    this.$nextTick(() => { this.form.brand_id = response.data.data.id })
                    this.brandSearchQuery = ''
                })
                .catch(() => this.$message.error('Error al crear la marca'))
        },
        filterCategories(query) {
            this.categorySearchQuery = query
            
            if (query) {
                this.filteredCategories = this.categories.filter(category => {
                    return category.name.toLowerCase().includes(query.toLowerCase())
                })
            } else {
                this.filteredCategories = this.categories
            }
        },
        onCategoryDropdownChange(visible) {
            if (!visible) {
                // Reset cuando se cierra
                this.categorySearchQuery = ''
            } else {
                // Inicializar cuando se abre
                this.filteredCategories = this.categories
            }
        },
        createCategoryFromSearch() {
            const categoryName = this.categorySearchQuery
            
            if (!categoryName || categoryName.trim() === '') {
                return
            }

            this.form_category.name = categoryName
            
            this.$http.post(`/categories`, this.form_category)
                .then(response => {
                    if (response.data.success) {
                        this.$message.success(response.data.message)
                        this.categories.push(response.data.data)
                        this.filteredCategories = this.categories
                        
                        this.$nextTick(() => {
                            this.form.category_id = response.data.data.id
                        })
                        
                        this.form_category.name = null
                        this.categorySearchQuery = ''
                    } else {
                        this.$message.error('No se guardaron los cambios')
                    }
                })
                .catch(error => {
                    this.$message.error('Error al crear la categoría')
                })
        },
        clickAddAttribute() {
            this.form.attributes.push({
                attribute_type_id: null,
                description: null,
                value: null,
                start_date: null,
                end_date: null,
                duration: null,
            })
        },
        changeHaveAccount() {
            if (!this.have_account) this.form.account_id = null
        },
        clickDelete(id) {

            this.$http.delete(`/${this.resource}/item-unit-type/${id}`)
                .then(res => {
                    if (res.data.success) {
                        this.loadRecord()
                        this.$message.success('Se eliminó correctamente el registro')
                    }
                })
                .catch(error => {
                    if (error.response.status === 500) {
                        this.$message.error('Error al intentar eliminar');
                    } else {
                        console.log(error.response.data.message)
                    }
                })

        },
        changePercentagePerception() {
            // if(this.has_percentage_perception){
            //     // this.percentage_perception = (this.recordId) ? this.form.percentage_perception:null
            // } else{
            //     this.form.percentage_perception = null
            // }

        },
        clickAddRow() {
            this.form.item_unit_types.push({
                id: null,
                description: null,
                unit_type_id: 'NIU',
                quantity_unit: 0,
                price1: 0,
                price2: 0,
                price3: 0,
                price_default: 2
            })
        },
        clickCancel(index) {
            this.form.item_unit_types.splice(index, 1)
            // this.initDocumentTypes()
            // this.showAddButton = true
        },
        initForm() {
            this.loading_submit = false,
                this.errors = {}
            this.form = {
                id: null,
                item_type_id: '01',
                internal_id: null,
                item_code: null,
                item_code_gs1: null,
                description: null,
                name: null,
                second_name: null,
                unit_type_id: 'NIU',
                currency_type_id: 'PEN',
                sale_unit_price: 0,
                purchase_unit_price: 0,
                // Fase 2 rediseño pricing (2026-05-18) — ver project_pricing_redesign.md
                landed_cost_extra_pct: 0,
                target_margin_pct: null,
                min_margin_pct: null,
                compare_at_price: null,
                compare_at_until: null,
                pricing_mode: 'margin',
                liquidation_mode: false,
                has_isc: false,
                system_isc_type_id: null,
                percentage_isc: 0,
                suggested_price: 0,
                category_id: null,
                preparation_area_id: null,
                sale_affectation_igv_type_id: null,
                purchase_affectation_igv_type_id: null,
                calculate_quantity: false,
                stock: 0,
                stock_min: 1,
                has_igv: true,
                has_supplies: false,
                has_sets: false,
                is_dish: false,
                item_unit_types: [],
                percentage_of_profit: 0,
                percentage_perception: 0,
                image: null,
                image_url: null,
                temp_path: null,
                account_id: null,
                apply_store: true,
                marketplace_publishable: false,
                mp_price: null,
                marketplace_category_id: null,
                marketplace_category_path: [],
                tags_id: [],
                brand_id: null,
                multi_images: [],
                primary_gallery_id: null,
                previous_primary_to_gallery: false,
                attributes: [],
                technical_specifications: ''
            }
            this.show_has_igv = true
        },
        /**
         * La imagen principal pasa por la puerta con aviso de fondo. Si la
         * subida se cancela, se devuelve la foto que habia y se desbloquea
         * Guardar: `on-change` ya habia pintado la nueva y puesto
         * `uploadingImage`, y Element no vuelve a avisar al cancelar.
         */
        async beforePrincipalUpload(file) {
            try {
                const lista = await this.prepararImagenPrincipal(file)
                // `on-change` pintó el archivo ORIGINAL; si era HEIC (iPhone) el
                // navegador no lo muestra y la foto se veía rota. Se repinta
                // con el ya convertido a JPG.
                if (lista && lista !== file && (lista.type || '').startsWith('image/')) {
                    if (typeof this.form.image_url === 'string' && this.form.image_url.startsWith('blob:')
                        && this.form.image_url !== this.imagenPrevia) {
                        URL.revokeObjectURL(this.form.image_url)
                    }
                    this.form.image_url = URL.createObjectURL(lista)
                }
                return lista
            } catch (e) {
                this.uploadingImage = false
                if (this.imagenPrevia !== undefined) {
                    if (typeof this.form.image_url === 'string' && this.form.image_url.startsWith('blob:')) {
                        URL.revokeObjectURL(this.form.image_url)
                    }
                    this.form.image_url = this.imagenPrevia
                    this.imagenPrevia = undefined
                }
                throw e
            }
        },
        _soltarImagenPrevia() {
            const previa = this.imagenPrevia
            this.imagenPrevia = undefined
            if (typeof previa === 'string' && previa.startsWith('blob:') && previa !== this.form.image_url) {
                URL.revokeObjectURL(previa)
            }
        },
        /**
         * El vendedor acepto la foto sin fondo: se guarda como una subida
         * nueva (`temp_path`), igual que si la hubiera elegido el.
         */
        onFondoQuitado(d) {
            if (!d) return
            if (typeof this.form.image_url === 'string' && this.form.image_url.startsWith('blob:')) {
                URL.revokeObjectURL(this.form.image_url)
            }
            this.form.temp_path = d.temp_path
            this.form.image = d.filename
            this.form.image_url = d.temp_image
            if ('processed_filename' in this.form) this.form.processed_filename = null
            this.fondoPrincipal = null
        },
        onSuccess(response, file, fileList) {
            this.uploadingImage = false
            if (response.success) {
                this._soltarImagenPrevia()
                this.form.image = response.data.filename
                this.form.temp_path = response.data.temp_path
                this.form.primary_gallery_id = null
                // Si el server no devolvió temp_image (skip_preview), el preview ya
                // se mostró desde onFileChange con un blob URL local.
                if (response.data.temp_image) {
                    this.form.image_url = response.data.temp_image
                }
            } else {
                // El servidor la rechazó: sin esto quedaba pintada como si se
                // hubiera subido y al guardar el producto salía sin foto.
                this._restaurarImagenPrevia()
                this.$message.error(response.message || 'Error al subir la imagen.')
            }
        },
        _restaurarImagenPrevia() {
            if (this.imagenPrevia === undefined) return
            if (typeof this.form.image_url === 'string' && this.form.image_url.startsWith('blob:')) {
                URL.revokeObjectURL(this.form.image_url)
            }
            this.form.image_url = this.imagenPrevia
            this.imagenPrevia = undefined
        },
        // Maneja preview local instantáneo + estado de subida.
        // El preview se pinta en cuanto se selecciona el archivo (sin esperar al server),
        // pero `uploadingImage=true` bloquea el botón Guardar hasta que el server confirme
        // el temp_path — sin ese path el backend no procesa la nueva imagen.
        onFileChange(file) {
            if (!file || !file.raw) return
            // Solo al elegirla: `on-change` vuelve a dispararse al terminar.
            // La foto anterior se guarda para devolverla si la subida se
            // cancela (aviso de fondo, archivo no valido); se libera en onSuccess.
            if (file.status === 'ready' && file.raw.type && file.raw.type.startsWith('image/')) {
                this.imagenPrevia = this.form.image_url
                this.form.image_url = URL.createObjectURL(file.raw)
            }
            if (file.status === 'ready' || file.status === 'uploading') {
                this.uploadingImage = true
            } else if (file.status === 'success' || file.status === 'fail') {
                this.uploadingImage = false
            }
        },
        onUploadError(err, file) {
            this.uploadingImage = false
            this._restaurarImagenPrevia()
            console.error('[items_ecommerce] upload error:', err)
            this.$message.error('No se pudo subir "' + file.name + '". ' + (err.message || 'Intenta de nuevo.'))
        },
        changeAffectationIgvType() {

            let affectation_igv_type_exonerated = [20, 21, 30, 31, 32, 33, 34, 35, 36, 37]
            let is_exonerated = affectation_igv_type_exonerated.includes((parseInt(this.form.sale_affectation_igv_type_id)));

            if (is_exonerated) {
                this.show_has_igv = false
                this.form.has_igv = true
            } else {
                this.show_has_igv = true
            }

        },
        resetForm() {
            this.initForm()
            this.form.sale_affectation_igv_type_id = (this.affectation_igv_types.length > 0) ? this.affectation_igv_types[0].id : null
            this.form.purchase_affectation_igv_type_id = (this.affectation_igv_types.length > 0) ? this.affectation_igv_types[0].id : null
        },
        create() {
            this.titleDialog = (this.recordId) ? 'Editar Producto' : 'Nuevo Producto'
            if (this.recordId) {
                // Cargar tree + record en PARALELO. Esperamos ambos antes de
                // asignar this.form para que el cascader vea las options ya
                // disponibles cuando v-model recibe marketplace_category_path
                // (sin esperar, el cascader se queda con placeholder porque
                // el path llegó pero el árbol estaba vacío y no re-renderiza).
                Promise.all([
                    this.loadMarketplaceCategoryTree(),
                    this.$http.get(`/${this.resource}/record/${this.recordId}`),
                ]).then((results) => {
                    const response = results[1]
                    this.form = this.withImageFields(response.data.data)
                    if (!Array.isArray(this.form.marketplace_category_path)) {
                        this.form.marketplace_category_path = []
                    }
                    // Si el backend no resolvió el path correcto pero sí
                    // devolvió el ID, lo calculamos en el frontend buscando
                    // en el árbol que ya está cargado. Esto cubre items
                    // creados antes de tener resolveMarketplaceCategoryPath
                    // y casos donde la columna depth_path está vacía.
                    this.hydrateMpCategoryPath()
                    this.has_percentage_perception = (this.form.percentage_perception) ? true : false
                    this.changeAffectationIgvType()
                    // Cargar imágenes adicionales de la galería. El @open del
                    // dialog dispara create() (no loadRecord), así que esta
                    // llamada DEBE estar acá explícita — el watcher de recordId
                    // no existe y sin esta línea la galería queda vacía aunque
                    // item_images tenga filas. Trampa Vue documentada.
                    this.loadGalleryImages()
                    // Fase 2 pricing — cargar snapshot inicial + WAC sugerido
                    this.recalcPriceSnapshot()
                    this.loadPriceRecommendation()
                    // Re-mount del cascader para forzar hidratación con
                    // tree + path nuevos (workaround del bug ElementUI).
                    this.$nextTick(() => { this.cascaderKey++ })
                })
            } else {
                // Producto nuevo: solo necesitamos el tree disponible.
                this.loadMarketplaceCategoryTree()
                this.galleryImages = []
            }
        },

        // El ERP tiene DOS columnas que historicamente se rotularon "Descripcion":
        //   items.name     -> texto corto legacy (comprobantes, listados)
        //   items.mp_notes -> descripcion rica que ve el comprador (canonica)
        // Los productos viejos tienen el texto en `name` y el editor de mp_notes
        // salia vacio, asi que parecia que la descripcion "se perdia" al pasar de
        // un modulo al otro. Sembramos el editor con el texto legacy cuando esta
        // vacio: no se pierde nada (name queda intacto) y al guardar la descripcion
        // queda ya en el campo canonico, sin que el usuario reescriba nada.
        seedDescriptionFromLegacy() {
            const legacy = (this.form.name || '').toString().trim()
            const current = (this.form.mp_notes || '').toString().trim()
            if (current !== '' || legacy === '') return
            // Si `name` solo repite el nombre del producto no aporta descripcion.
            const title = (this.form.description || '').toString().trim()
            if (title !== '' && legacy.toLowerCase() === title.toLowerCase()) return
            const escape = (t) => t
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            this.form.mp_notes = legacy
                .split(/\r?\n\s*\r?\n/)
                .map(block => `<p>${escape(block).replace(/\r?\n/g, '<br>')}</p>`)
                .join('')
        },
        loadRecord() {
            if (this.recordId) {
                Promise.all([
                    this.loadMarketplaceCategoryTree(),
                    this.$http.get(`/${this.resource}/record/${this.recordId}`),
                ]).then((results) => {
                    const response = results[1]
                    this.form = this.withImageFields(response.data.data)
                    if (!Array.isArray(this.form.marketplace_category_path)) {
                        this.form.marketplace_category_path = []
                    }
                    this.hydrateMpCategoryPath()
                    this.changeAffectationIgvType()
                    // Si el producto YA tiene imagen y categoría oficial,
                    // colapsamos la sección por default — el seller raramente
                    // necesita verla al editar. Se abre con un click si quiere.
                    if (this.form.image_url && this.form.marketplace_category_id) {
                        this.imageSectionOpen = false
                    }
                    // Si ya hay descripción, arrancar colapsado para no comer
                    // espacio vertical — el usuario expande con el chevron
                    // si quiere editarla.
                    this.seedDescriptionFromLegacy()
                    this.mpDescOpen = !this.form.mp_notes
                    // Variantes: abrir si el producto ya tiene variantes
                    this.variantsSectionOpen = !!this.form.has_variants
                    this.loadGalleryImages()
                    this.$nextTick(() => { this.cascaderKey++ })
                })
            } else {
                this.loadMarketplaceCategoryTree()
            }
        },

        // Si el ID está pero el path no, busca el path en el árbol cargado.
        // Recursión simple sobre node.children (el tree puede tener cualquier
        // profundidad). Falla silencioso: si no encuentra el ID, deja el
        // path como estaba (al menos vacío para no romper el cascader).
        hydrateMpCategoryPath() {
            const id = this.form.marketplace_category_id
            const currentPath = this.form.marketplace_category_path
            if (!id) return
            // Si el path ya está bien (incluye el id final), no tocamos
            if (Array.isArray(currentPath) && currentPath.length
                && Number(currentPath[currentPath.length - 1]) === Number(id)) {
                return
            }
            const tree = this.mp_category_tree || []
            const find = (nodes, target, acc) => {
                for (const n of nodes) {
                    const next = acc.concat([n.id])
                    if (Number(n.id) === Number(target)) return next
                    if (n.children && n.children.length) {
                        const found = find(n.children, target, next)
                        if (found) return found
                    }
                }
                return null
            }
            const path = find(tree, id, [])
            if (path) this.form.marketplace_category_path = path
        },
        // Retorna una promesa que resuelve cuando el árbol está cargado
        // (o ya estaba). Permite encadenar con Promise.all en create/load.
        // Filter custom del cascader marketplace_category — accent-insensitive
        // y por substring en cualquier parte del path completo. Antes el filter
        // default de Element UI no encontraba 'polos' aunque existe 'Polos y
        // blusas'. Este normaliza ambos lados (input + paths) sacando tildes y
        // pasando a lowercase.
        filterMpCategory(node, keyword) {
            if (!keyword) return true
            const norm = s => (s || '')
                .toString()
                .normalize('NFD')
                .replace(/[̀-ͯ]/g, '')
                .toLowerCase()
                .trim()
            const q = norm(keyword)
            if (!q) return true
            // node.pathLabels es array con el path completo: ['Hogar', 'Decoración', 'Plantas']
            // node.text es el path concatenado: 'Hogar / Decoración / Plantas'
            const haystack = norm((node.pathLabels || []).join(' ') + ' ' + (node.text || '') + ' ' + (node.label || ''))
            // Soportar múltiples palabras: 'planta verde' busca cada una y todas deben matchear
            return q.split(/\s+/).every(part => haystack.includes(part))
        },
        loadMarketplaceCategoryTree() {
            if (this.mp_category_tree.length) return Promise.resolve()
            if (this.mp_category_loading) {
                // Ya hay request en vuelo; esperar a que termine vía polling
                // mínimo (15ms) — alternativa a guardar el promise en data.
                return new Promise((resolve) => {
                    const wait = () => this.mp_category_loading
                        ? setTimeout(wait, 15)
                        : resolve()
                    wait()
                })
            }
            this.mp_category_loading = true
            return this.$http.get('/marketplace-categories/tree')
                .then(res => { this.mp_category_tree = res.data.tree || [] })
                .catch(() => { this.mp_category_tree = [] })
                .then(() => { this.mp_category_loading = false })
        },
        onMpCategoryChange(path) {
            const lastId = Array.isArray(path) && path.length ? path[path.length - 1] : null
            this.form.marketplace_category_id = lastId
            // Si el seller eligió manualmente, ocultar sugerencias
            if (lastId) this.mp_category_suggestions = []
        },
        suggestMpCategoryFromTenant() {
            if (this.form.marketplace_category_id) return
            const cat = (this.categories || []).find(c => c.id === this.form.category_id)
            const name = cat ? (cat.name || '') : ''
            if (!name || name.trim().length < 2) {
                this.mp_category_suggestions = []
                return
            }
            this.$http.get('/marketplace-categories/suggest', { params: { q: name.trim() } })
                .then(res => { this.mp_category_suggestions = res.data.suggestions || [] })
                .catch(() => { this.mp_category_suggestions = [] })
        },
        applyMpSuggestion(suggestion) {
            this.form.marketplace_category_path = suggestion.path_ids
            this.form.marketplace_category_id   = suggestion.id
            this.mp_category_suggestions = []
        },
        openMpCategoryRequest() {
            this.mp_category_request_form = {
                suggested_name: '',
                suggested_parent_id: null,
                description: '',
                _parent_path: [],
            }
            this.mp_category_request_dialog = true
        },
        onMpRequestParentChange(path) {
            const lastId = Array.isArray(path) && path.length ? path[path.length - 1] : null
            this.mp_category_request_form.suggested_parent_id = lastId
        },
        submitMpCategoryRequest() {
            if (!this.mp_category_request_form.suggested_name || !this.mp_category_request_form.suggested_name.trim()) {
                this.$message.error('Ingresa el nombre sugerido de la categoría.')
                return
            }
            this.mp_category_request_sending = true
            this.$http.post('/marketplace-categories/request-new', {
                suggested_name: this.mp_category_request_form.suggested_name.trim(),
                suggested_parent_id: this.mp_category_request_form.suggested_parent_id,
                description: this.mp_category_request_form.description,
                product_id: this.form.id,
            })
                .then(res => {
                    if (res.data.success) {
                        this.$message.success(res.data.message || 'Solicitud enviada.')
                        this.mp_category_request_dialog = false
                    } else {
                        this.$message.error(res.data.message || 'No se pudo enviar la solicitud.')
                    }
                })
                .catch(err => {
                    const msg = (err.response && err.response.data && err.response.data.message) || 'Error al enviar la solicitud.'
                    this.$message.error(msg)
                })
                .then(() => { this.mp_category_request_sending = false })
        },
        calculatePercentageOfProfitBySale() {
            let difference = parseFloat(this.form.sale_unit_price) - parseFloat(this.form.purchase_unit_price);

            if (parseFloat(this.form.purchase_unit_price) === 0) {
                this.form.percentage_of_profit = 0;
            } else {
                this.form.percentage_of_profit = difference / parseFloat(this.form.purchase_unit_price) * 100;
            }
            // Fase 2: además del cálculo legacy, recalcular el snapshot del chip
            this.scheduleRecalcPriceSnapshot()
        },
        // Fase 2 pricing — debounce 300ms para no spammear el endpoint en cada keystroke
        scheduleRecalcPriceSnapshot() {
            if (this.priceCalcDebounceId) clearTimeout(this.priceCalcDebounceId)
            this.priceCalcDebounceId = setTimeout(() => this.recalcPriceSnapshot(), 300)
        },
        recalcPriceSnapshot() {
            const cost = parseFloat(this.form.purchase_unit_price) || 0
            if (cost <= 0) {
                this.priceSnapshot = null
                return
            }
            this.$http.post(`/${this.resource}/calculate-price`, {
                cost: cost,
                landed_cost_extra_pct: parseFloat(this.form.landed_cost_extra_pct) || 0,
                target_margin_pct: this.form.target_margin_pct,
                min_margin_pct: this.form.min_margin_pct,
                sale_price: parseFloat(this.form.sale_unit_price) || null,
                discount_pct: 0,
                compare_at_price: this.form.compare_at_price,
                compare_at_until: this.form.compare_at_until,
            })
            .then(res => {
                if (res.data.success) {
                    this.priceSnapshot = res.data.data
                    this.pricingSettings = res.data.settings
                }
            })
            .catch(() => { /* no romper si endpoint falla — chip simplemente no se muestra */ })
        },
        loadPriceRecommendation() {
            if (!this.recordId) {
                this.priceRecommendation = null
                return
            }
            this.$http.get(`/${this.resource}/${this.recordId}/price-recommendation`)
                .then(res => {
                    if (res.data.success) this.priceRecommendation = res.data.data
                })
                .catch(() => { this.priceRecommendation = null })
        },
        applyWacSuggestion() {
            if (!this.priceRecommendation || !this.priceRecommendation.wac_suggested_cost) return
            this.form.purchase_unit_price = this.priceRecommendation.wac_suggested_cost
            this.scheduleRecalcPriceSnapshot()
        },
        applyListPriceSuggestion() {
            if (!this.priceSnapshot || !this.priceSnapshot.list_price) return
            this.form.sale_unit_price = this.priceSnapshot.list_price
            this.scheduleRecalcPriceSnapshot()
        },
        calculatePercentageOfProfitByPurchase() {
            // En esta vista el seller fija el PRECIO DE VENTA directamente y el
            // costo solo sirve para derivar el margen. El comportamiento legacy
            // (heredado del ERP: costo × margen → venta) sobrescribía la venta
            // con el costo cuando percentage_of_profit era 0, borrando el precio
            // que el seller ya había puesto. Ahora derivamos el margen desde la
            // venta existente y NO tocamos sale_unit_price.
            const cost = parseFloat(this.form.purchase_unit_price)
            const sale = parseFloat(this.form.sale_unit_price)
            if (!cost || cost <= 0) {
                this.form.percentage_of_profit = 0
            } else {
                this.form.percentage_of_profit = ((sale - cost) / cost) * 100
            }
            // Fase 2: refrescar el chip de margen/snapshot.
            this.scheduleRecalcPriceSnapshot()
        },
        calculatePercentageOfProfitByPercentage() {
            if (this.form.percentage_of_profit === '') {
                this.form.percentage_of_profit = 0;
            }
            this.form.sale_unit_price = (this.form.purchase_unit_price * (100 + parseFloat(this.form.percentage_of_profit))) / 100
        },
        // Llamada desde el botón único del bottom bar. Detecta si el seller
        // expandió variantes (intención de ir a configurarlas) y dispara
        // submit con keepOpen=true para no cerrar el form. Si no, submit
        // normal que cierra al guardar.
        submitFromBottomBar() {
            const opts = this.wantsVariantsAfterSave ? { keepOpen: true } : undefined
            this.submit(opts)
        },
        // `options.keepOpen=true` — guarda pero NO cierra el formulario:
        // útil para el botón "Guardar y continuar con variantes" del empty
        // state. Después del save reseteamos el recordId con el id devuelto
        // y disparamos loadRecord() para entrar en modo edición sin que el
        // seller tenga que volver a abrir el form.
        submit(options) {
            const keepOpen = !!(options && options.keepOpen)
            if (this.uploadingImage) {
                return this.$message.warning('Espera a que termine de subir la imagen.')
            }
            if (this.has_percentage_perception && !this.form.percentage_perception) return this.$message.error('Ingrese un porcentaje');
            if (!this.has_percentage_perception) this.form.percentage_perception = null

            if (this.form.marketplace_publishable && !this.form.marketplace_category_id) {
                return this.$message.error('Selecciona una categoría oficial del marketplace antes de publicar.')
            }

            this.$refs.form_images.clear()

            this.loading_submit = true
            this.$http.post(`/${this.resource}`, this.form)
                .then(response => {
                    if (response.data.success) {
                        if (response.data.marketplace_blocked) {
                            // Guardado si, publicado no: el padre abre Envios
                            // (o avisa del cupo) y al confirmar vuelve a
                            // encender el marketplace de este producto.
                            this.form.marketplace_publishable = false
                            this.$message.warning({ message: response.data.message, duration: 8000 })
                            this.$emit('marketplace-blocked', {
                                id: response.data.id,
                                needs_shipping: !!response.data.needs_shipping,
                                limit_reached: !!response.data.limit_reached,
                                message: response.data.message,
                            })
                        } else {
                            this.$message.success(response.data.message)
                        }
                        if (this.external) {
                            this.$eventHub.$emit('reloadDataItems', response.data.id)
                        } else {
                            this.$eventHub.$emit('reloadData')
                        }
                        if (keepOpen && response.data.id) {
                            // Re-abrir como edición: setear recordId y recargar
                            // el form con los datos persistidos para que las
                            // secciones bloqueadas (variantes) se desbloqueen.
                            this.recordId = response.data.id
                            this.form.id = response.data.id
                            this.loadRecord()
                            // Y dejar abierta la sección de variantes
                            this.$nextTick(() => {
                                const variantsSection = this.$el.querySelector('.ie-collapse--variants')
                                if (variantsSection) {
                                    variantsSection.setAttribute('open', '')
                                    variantsSection.scrollIntoView({ behavior: 'smooth', block: 'start' })
                                }
                            })
                        } else {
                            this.close()
                        }
                    } else {
                        this.$message.error(response.data.message)
                    }
                })
                .catch(error => {
                    if (error.response.status === 422) {
                        this.errors = error.response.data
                    } else {
                        this.$message.error(error.response.data.message)
                        console.log(error)
                    }
                })
                .then(() => {
                    this.loading_submit = false
                })
        },
        close() {
            this.$emit('update:showDialog', false)
            this.activeTab = 'general'
            this.resetForm()
            this.$refs.form_images.clear()
        },
        changeHasIsc() {
            this.form.system_isc_type_id = null
            this.form.percentage_isc = 0
            this.form.suggested_price = 0
        },
        changeSystemIscType() {
            if (this.form.system_isc_type_id !== '03') {
                this.form.suggested_price = 0
            }
        },
        openImages() {
            this.showDialogImages = true
        },
        // Los campos de imagen no vienen en /record: sin declararlos aquí no
        // serían reactivos y la galería no se repintaría.
        withImageFields(record) {
            this.primaryOriginalUrl = null
            this.galleryUploading = 0
            this.specsOpen = !!(record && record.technical_specifications)
            return Object.assign({}, record, {
                multi_images: [],
                primary_gallery_id: null,
                previous_primary_to_gallery: false,
            })
        },
        async beforeGalleryUpload(file) {
            const lista = await this.prepararImagen(file)
            // Vista previa del archivo YA preparado: el HEIC del iPhone llega
            // convertido a JPG; el original no lo muestra el navegador.
            const fuente = lista || file
            if (fuente && (fuente.type || '').startsWith('image/') && !/hei[cf]/i.test(fuente.type)) {
                this.$set(this.galleryPreviews, file.uid, URL.createObjectURL(fuente))
            }
            this.galleryUploading++
            return lista
        },
        onGallerySuccess(response, file) {
            this.galleryUploading = Math.max(0, this.galleryUploading - 1)
            const preview = this.galleryPreviews[file.uid]
            this.$delete(this.galleryPreviews, file.uid)
            if (!response || !response.success) {
                if (preview) URL.revokeObjectURL(preview)
                this.$message.error('No se pudo subir "' + file.name + '". ' + ((response && response.message) || 'Intenta de nuevo.'))
                return
            }
            const data = response.data || {}
            this.form.multi_images.push({
                filename: data.filename,
                temp_path: data.temp_path,
                url: preview || data.temp_image || data.image_url,
                _uid: file.uid,
            })
            // Producto sin principal: la primera foto elegida pasa a serlo.
            if (!this.hasPrimaryImage && !this.uploadingImage) {
                this.promoteToPrimary(this.allGalleryImages[this.allGalleryImages.length - 1])
            }
        },
        onGalleryError(err, file) {
            this.galleryUploading = Math.max(0, this.galleryUploading - 1)
            const preview = this.galleryPreviews[file.uid]
            if (preview) URL.revokeObjectURL(preview)
            this.$delete(this.galleryPreviews, file.uid)
            this.$message.error('No se pudo subir "' + file.name + '". ' + ((err && err.message) || 'Intenta de nuevo.'))
        },
        /**
         * ★ Principal: la foto elegida pasa a ser la principal y la que lo
         * era baja a la galería. Todo queda pendiente hasta Guardar; el
         * backend hace el cambio (primary_gallery_id / previous_primary_to_gallery).
         */
        promoteToPrimary(img) {
            if (!img || this.uploadingImage) return
            const f = this.form

            // 1) La principal actual baja a la galería.
            if (f.temp_path) {
                f.multi_images.push({ filename: f.image, temp_path: f.temp_path, url: f.image_url })
            } else if (f.primary_gallery_id) {
                // Era una foto guardada de la galería: vuelve a verse en la tira.
            } else if (this.hasPrimaryImage && !f.previous_primary_to_gallery) {
                f.previous_primary_to_gallery = true
                this.primaryOriginalUrl = f.image_url
            }

            // 2) La elegida sube.
            f.temp_path = null
            f.primary_gallery_id = null
            if ('processed_filename' in f) f.processed_filename = null
            if (img._kind === 'pending') {
                const p = f.multi_images.splice(img._index, 1)[0]
                f.temp_path = p.temp_path
                f.image = p.filename
                f.image_url = p.url
            } else if (img._kind === 'persisted') {
                f.primary_gallery_id = img.id
                f.image_url = img.url
            } else if (img._kind === 'original') {
                f.previous_primary_to_gallery = false
                f.image_url = this.primaryOriginalUrl
            }
            this.fondoPrincipal = null
        },
        removeGalleryImage(img) {
            if (img._kind === 'pending') {
                const p = this.form.multi_images.splice(img._index, 1)[0]
                if (p && typeof p.url === 'string' && p.url.startsWith('blob:')) URL.revokeObjectURL(p.url)
                return
            }
            if (img._kind !== 'persisted') return
            this.$confirm('¿Quitar esta foto de la galería?', 'Quitar foto', {
                confirmButtonText: 'Quitar',
                cancelButtonText: 'Cancelar',
                type: 'warning',
            }).then(() => this.$http.get(`/${this.resource}/images/delete/${img.id}`))
              .then(() => this.loadGalleryImages())
              .catch(() => {})
        },
        saveImages(source) {
            // Se suman a las pendientes: abrir el diálogo dos veces no debe
            // perder las fotos de la primera vez.
            this.form.multi_images = [...(this.form.multi_images || []), ...source]
            // Refrescar la galería inline para que el seller vea las
            // fotos recién subidas sin tener que recargar el form.
            this.loadGalleryImages()
        },
        loadGalleryImages() {
            if (!this.recordId) {
                this.galleryImages = []
                return
            }
            this.$http.get(`/${this.resource}/images/${this.recordId}`)
                .then(response => { this.galleryImages = response.data.data || [] })
                .catch(()  => { this.galleryImages = [] })
        },
        // Click en chip del banner de progreso: scroll al campo + flash visual
        // breve para que el seller vea exactamente dónde escribir.
        scrollToField(selector) {
            if (!selector) return
            const el = this.$el.querySelector(selector)
            if (!el) return
            el.scrollIntoView({ behavior: 'smooth', block: 'center' })
            // Pequeño "flash" para resaltar el campo destino. Funciona porque
            // agregamos la clase, esperamos 1.5s, la quitamos. Si el elemento
            // ya tiene una clase animada Element UI igual ignora la nuestra.
            el.classList.add('ie-flash')
            setTimeout(() => el.classList.remove('ie-flash'), 1500)
            // Intentar enfocar si es input
            if (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA') {
                el.focus()
            } else {
                const input = el.querySelector('input, textarea')
                if (input) input.focus()
            }
        },
        changeAttributeType(index) {
            let attribute_type_id = this.form.attributes[index].attribute_type_id
            let attribute_type = _.find(this.attribute_types, {id: attribute_type_id})
            this.form.attributes[index].description = attribute_type.description
        },
        clickRemoveAttribute(index) {
            this.form.attributes.splice(index, 1)
        },
    }
}
</script>
