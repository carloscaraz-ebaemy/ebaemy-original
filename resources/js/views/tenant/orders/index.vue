<template>
    <div class="orders" v-loading="loading_submit">
        <div class="page-header pe-0">
            <h2>
                <a href="/orders">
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
                    <span>Pedidos</span>
                </li>
            </ol>
            <!-- El hueco de la cabecera estaba vacio y la barra de filtros
                 cargaba con siete controles. Lo que no se usa en cada consulta
                 —ajustes de la tienda y la descarga— sube aqui. -->
            <div class="right-wrapper pull-right ord-head-actions">
                <!-- Las cuatro pantallas de apoyo del envio. Estaban
                     repartidas entre tres entradas del menu lateral y este
                     boton; ahora entran todas por aqui, que es desde donde se
                     trabaja. El panel de «Registro de Envios» sale del menu:
                     dio de alta DOS envios en toda su vida.

                     El punto del boton avisa de lo que no puede esperar sin
                     obligar a abrir el menu para enterarse. -->
                <el-dropdown v-if="shipping" trigger="click" @command="irA">
                    <button class="ord-head-btn" :title="avisoEnvios || 'Pantallas de envío'">
                        <i class="fas fa-cog"></i> Envíos
                        <span v-if="avisoEnvios" class="ord-head-dot"></span>
                    </button>
                    <el-dropdown-menu slot="dropdown">
                        <el-dropdown-item command="tienda">
                            <i class="el-icon-office-building"></i>
                            Configuración de tienda
                        </el-dropdown-item>
                        <!-- OJO: esto NO es una configuracion de motorizados
                             —no existe tal catalogo— sino el tablero de
                             reparto a domicilio. -->
                        <!-- Shalom: oficina de despacho y cuenta Shalom Pro de la
                             tienda. Es la misma política de envío de Tienda
                             virtual, abierta aquí, que es donde se trabaja. -->
                        <el-dropdown-item command="shalom">
                            <i class="el-icon-s-promotion"></i>
                            Shalom: cuenta y despacho
                        </el-dropdown-item>
                        <el-dropdown-item command="motorizado">
                            <i class="el-icon-bicycle"></i>
                            Tablero de reparto a domicilio
                        </el-dropdown-item>
                        <el-dropdown-item command="tablero" divided>
                            <i class="el-icon-data-line"></i>
                            Tablero logístico
                            <span v-if="shipAlerts.sin_guia" class="ord-head-badge is-bad"
                                >{{ shipAlerts.sin_guia }} sin guía</span
                            >
                            <span v-if="shipAlerts.shalom_sin_entregar" class="ord-head-badge is-bad"
                                :title="'Guías de Shalom creadas hace más de 2 días hábiles y no entregadas en la agencia'"
                                >{{ shipAlerts.shalom_sin_entregar }} Shalom sin entregar</span
                            >
                            <span v-if="shipAlerts.shalom_destino_listo" class="ord-head-badge is-bad"
                                :title="'Paquetes de Shalom que ya llegaron y tienen un cambio de destino pendiente'"
                                >{{ shipAlerts.shalom_destino_listo }} cambio(s) de destino listos</span
                            >
                        </el-dropdown-item>
                        <el-dropdown-item command="lotes">
                            <i class="el-icon-tickets"></i>
                            Lotes de impresión
                            <span v-if="shipAlerts.lotes" class="ord-head-badge"
                                >{{ shipAlerts.lotes }} abierto{{ shipAlerts.lotes === 1 ? "" : "s" }}</span
                            >
                        </el-dropdown-item>
                    </el-dropdown-menu>
                </el-dropdown>

                <!-- Exporta lo FILTRADO, no todo: un boton que ignora los
                     filtros recien puestos descarga 710 filas cuando se
                     pidieron 12. -->
                <button class="ord-head-btn" title="Descargar el listado filtrado en Excel" @click="exportar">
                    <i class="fas fa-file-download"></i> Exportar
                </button>
            </div>
        </div>
        <div class="card tab-content-default row-new mb-0">
            <div class="card-body">
                <div class="ord-kpis">
                    <div class="ord-kpi">
                        <div class="ord-kpi-label">Por despachar</div>
                        <div class="ord-kpi-val">{{ chipCounts.todispatch || 0 }}</div>
                    </div>
                    <div class="ord-kpi ord-kpi-warn">
                        <div class="ord-kpi-label">Falta emitir</div>
                        <div class="ord-kpi-val">{{ chipCounts.no_invoice || 0 }}</div>
                    </div>
                    <div class="ord-kpi ord-kpi-ok">
                        <div class="ord-kpi-label">Entregados</div>
                        <div class="ord-kpi-val">{{ chipCounts.delivered || 0 }}</div>
                    </div>
                    <!-- Lo COBRADO del mes (tienda + marketplace + registro), no
                         la suma de totales: los pedidos del registro nacen en
                         S/ 0 y el KPI marcaba casi nada. Abre el resumen. -->
                    <button
                        type="button"
                        class="ord-kpi ord-kpi-rev ord-kpi-btn"
                        title="Ver ventas: hoy, ayer, 7 días, mes o rango, por tienda, marketplace y registro"
                        @click="showVentas = true"
                    >
                        <div class="ord-kpi-label">
                            Vendido del mes
                            <i class="fas fa-chart-line ord-kpi-ico"></i>
                        </div>
                        <div class="ord-kpi-val">
                            S/ {{ formatMoney(ventasMes !== null ? ventasMes : stats.revenueMonth) }}
                        </div>
                    </button>
                    <!-- Dar de alta cierra la fila de indicadores: es la unica
                         accion que CREA algo, y perdida entre los filtros
                         parecia uno mas de ellos. -->
                    <div class="ord-new-group">
                        <!-- El enlace que se comparte a los clientes para que
                             registren su pedido: estaba escondido en el menú de
                             cada fila y es lo que más se copia en el día. -->
                        <button
                            v-if="shipping"
                            type="button"
                            class="ord-link-btn"
                            title="Copia el enlace de registro para mandárselo al cliente por WhatsApp"
                            @click="copyLink(origenTienda + '/R3GISTRO', 'Enlace de registro')"
                        >
                            <i class="fas fa-link"></i> Copiar enlace de registro
                        </button>
                        <button class="ord-new-btn" @click="manualOrderId = null; manualCopyOf = null; showManualDialog = true">
                            <i class="fas fa-plus"></i> Nuevo pedido
                        </button>
                    </div>
                </div>
                <div v-if="countsError" class="ord-counts-error">
                    <i class="fas fa-exclamation-triangle"></i>
                    No se pudieron cargar los contadores: {{ countsError }}
                    <button class="ord-counts-retry" @click="loadChipCounts">Reintentar</button>
                </div>
                <!-- De donde viene el pedido, en DOS botones.
                     El operador trabaja con esa division y no con los once
                     canales: «lo mio» —el link de envio que se comparte a los
                     clientes, la tienda virtual, el marketplace de ebaemy.com y
                     el alta manual— y «lo de fuera», que llega de Saga,
                     MercadoLibre o TikTok y lleva su propio ciclo de vida.
                     El canal exacto es el SEGUNDO nivel: aparece solo cuando ya
                     se eligio un grupo, y solo con los canales que tienen
                     pedidos. Estaba escondido en el cajon de filtros como un
                     desplegable de tres valores donde tienda, link y marketplace
                     caian todos en «Otros pedidos». -->
                <!-- Origen y estado en UNA franja, separados por una linea.
                     Eran dos filas de pastillas casi iguales, una debajo de la
                     otra, las dos empezando por «Todos 73»: el mismo numero dos
                     veces y ninguna pista de que filtraban cosas distintas.
                     Ahora se lee de izquierda a derecha —de donde viene | en que
                     punto esta— y los botones de origen no repiten el total: el
                     chip «Todos» de la derecha ya lo dice. Ninguno hundido
                     significa los dos, que es lo que hacia ese boton. -->
                <div class="ord-franja">
                    <div class="ord-orig-grp" role="group" aria-label="Origen del pedido">
                        <button
                            v-for="g in gruposOrigen"
                            :key="g.key"
                            class="ord-origb"
                            :class="{ active: orderSource === g.key, vacio: g.n === 0 }"
                            :title="g.hint"
                            :disabled="g.n === 0"
                            @click="elegirOrigen(g.key)"
                        >
                            <i :class="g.icon"></i>
                            {{ g.label }}
                            <span v-if="g.n !== null" class="ord-origb-n">{{ g.n }}</span>
                        </button>
                    </div>

                    <span class="ord-franja-sep" aria-hidden="true"></span>

                    <!-- Cuatro chips y un cajon, no trece botones en fila.
                         Los trece estaban todos al mismo nivel, asi que para
                         encontrar uno habia que leerlos enteros cada vez. Arriba
                         se quedan los que se pulsan a diario; el resto sigue a un
                         clic y con su contador, no desaparece. -->
                    <div class="ord-chips">
                        <button
                            v-for="chip in chipsVisibles"
                            :key="chip.key"
                            class="ord-chip"
                            :class="{ active: mpFilter === chip.key }"
                            @click="applyMpFilter(chip.key)"
                        >
                            {{ chip.label }}
                            <span
                                v-if="chipCounts[chip.key] !== undefined"
                                class="ord-chip-n"
                                >{{ chipCounts[chip.key] }}</span
                            >
                        </button>

                        <el-dropdown
                            v-if="chipsOcultos.length"
                            trigger="click"
                            @command="applyMpFilter"
                        >
                            <button class="ord-chip ord-chip-more">
                                Más estados
                                <span v-if="totalOcultos" class="ord-chip-n">{{ totalOcultos }}</span>
                                <i class="el-icon-arrow-down"></i>
                            </button>
                            <el-dropdown-menu slot="dropdown">
                                <el-dropdown-item
                                    v-for="chip in chipsOcultos"
                                    :key="chip.key"
                                    :command="chip.key"
                                >
                                    {{ chip.label }}
                                    <span v-if="chipCounts[chip.key] !== undefined" class="ord-chip-n">{{
                                        chipCounts[chip.key]
                                    }}</span>
                                </el-dropdown-item>
                            </el-dropdown-menu>
                        </el-dropdown>
                    </div>
                </div>

                <!-- Segundo nivel: el canal exacto dentro del grupo elegido.
                     Aparece solo cuando hay grupo, y sin un «Todos» propio —el
                     grupo ya lo es—: pulsar un canal lo acota, volver a pulsarlo
                     lo suelta. -->
                <div v-if="canalesDelGrupo.length" class="ord-orig-sub">
                    <span class="ord-orig-lbl">Canal:</span>
                    <button
                        v-for="c in canalesDelGrupo"
                        :key="c.channel_id"
                        class="ord-origc"
                        :class="{ active: channelFilter === c.channel_id }"
                        @click="elegirCanal(c.channel_id)"
                    >
                        {{ c.name }}
                        <span class="ord-origc-n">{{ c.count }}</span>
                    </button>
                    <button
                        v-if="channelFilter"
                        class="ord-origc ord-origc-x"
                        title="Ver todos los canales de este grupo"
                        @click="elegirCanal(null)"
                    >
                        <i class="el-icon-close"></i> Quitar
                    </button>
                </div>
                <!-- Barra de filtros. Antes era una caja titulada "Gestión de
                     pedidos para facturar" (de Saga) con los controles
                     logísticos metidos dentro: se leían como si filtraran la
                     facturación. Ahora cada control lleva su etiqueta y van en
                     una rejilla que se apila sola en móvil. -->
                <!-- Barra de filtros.
                     Antes eran seis controles SIEMPRE visibles —periodo, fecha
                     a considerar, desde/hasta, modalidad, antiguedad y origen—
                     mas los chips y los KPI, todo antes de la primera fila.
                     Ahora quedan arriba la busqueda y los dos filtros que se
                     usan a diario; el resto entra en «Mas filtros», que se abre
                     solo si hace falta y avisa cuantos hay puestos. -->
                <!-- Barra de filtros.
                     Empezo con SEIS desplegables siempre visibles; luego bajaron
                     a cinco. Sigue siendo una fila de controles que el operador
                     lee de izquierda a derecha cada vez para saber que hay
                     puesto. Ahora arriba solo esta lo que se toca a diario, el
                     resto vive en un cajon, y lo que este activo se ve como
                     chips que se quitan de un clic — que es la pregunta real:
                     no «que filtros hay» sino «que estoy filtrando». -->
                <div class="ord-bar">
                    <!-- Una sola busqueda inteligente. NO es nueva: el backend
                         ya buscaba por codigo, cliente, DNI, telefono, direccion,
                         comprobante, envio y tracking en un solo campo. Estaba
                         detras de «Mostrar filtros» y de un desplegable donde
                         habia que elegir «Buscar en todo» primero. -->
                    <div class="ord-search">
                        <i class="el-icon-search"></i>
                        <input
                            ref="buscador"
                            v-model="q"
                            type="search"
                            placeholder="Buscar por código, cliente, DNI, RUC, teléfono o guía…"
                            @keyup.enter="applySearch"
                            @search="applySearch"
                        />
                        <span v-if="buscando" class="ord-search-wait">Buscando…</span>
                        <button v-if="q" class="ord-search-x" title="Limpiar" @click="q = ''; applySearch()">
                            <i class="el-icon-close"></i>
                        </button>
                        <button class="ord-search-go" @click="applySearch">Buscar</button>
                    </div>

                    <!-- Fecha. Dos controles que se turnan, siempre los dos a
                         la vista.

                         Antes el selector de dias solo aparecia despues de
                         elegir «Personalizado…» en un desplegable que, sin
                         nada puesto, dice «Todo el historico». Es decir: para
                         encontrar el filtro de fechas habia que adivinar que
                         estaba ahi dentro. La pantalla parecia no tenerlo.

                         Ahora el calendario esta siempre. Y no compiten —que
                         era el motivo de esconderlo—: elegir dias pasa el
                         desplegable a «Personalizado…», y elegir un rango
                         rapido vacia los dias. Manda siempre el ultimo que
                         tocaste, y se ve cual es. -->
                    <div class="ord-date">
                        <i class="el-icon-date ord-date-ico" title="Filtrar por fecha"></i>
                        <el-select
                            v-model="dateRange"
                            class="ord-date-sel"
                            size="small"
                            placeholder="Fecha"
                            @change="cambiarRangoRapido"
                        >
                            <el-option
                                v-for="opt in rangeOptions"
                                :key="opt.value"
                                :label="opt.label"
                                :value="opt.value"
                            ></el-option>
                        </el-select>
                        <el-date-picker
                            v-model="invoiceDateRange"
                            class="ord-date-range"
                            :class="{ 'is-libre': dateRange !== 'custom' }"
                            type="daterange"
                            size="small"
                            range-separator="a"
                            start-placeholder="Desde"
                            end-placeholder="Hasta"
                            format="dd/MM/yyyy"
                            value-format="yyyy-MM-dd"
                            :clearable="true"
                            :picker-options="opcionesCalendario"
                            @change="cambiarDias"
                        ></el-date-picker>
                        <!-- Cual de las once fechas se esta mirando. Solo
                             cuando no es la del pedido: decirlo siempre seria
                             ruido, callarlo cuando NO es la habitual hace que
                             un listado filtrado por fecha de entrega parezca
                             filtrado por fecha de alta. -->
                        <span
                            v-if="dateType !== 'order'"
                            class="ord-date-kind"
                            title="Cambialo en Filtros › Qué fecha se mira"
                            >{{ etiquetaDateType }}</span
                        >
                    </div>

                    <button
                        class="ord-bar-more"
                        :class="{ 'is-on': filtrosActivos.length }"
                        @click="showFiltersDrawer = true"
                    >
                        <i class="fas fa-sliders-h"></i> Filtros
                        <span v-if="filtrosActivos.length" class="ord-bar-badge">{{
                            filtrosActivos.length
                        }}</span>
                    </button>

                    <div class="ord-sort">
                        <el-select
                            v-model="orden"
                            class="ord-sort-sel"
                            size="small"
                            @change="pushFilters"
                        >
                            <el-option
                                v-for="opt in ordenOptions"
                                :key="opt.value"
                                :label="opt.label"
                                :value="opt.value"
                            ></el-option>
                        </el-select>
                        <button
                            class="ord-sort-dir"
                            :title="ordenDir === 'desc' ? 'De mayor a menor' : 'De menor a mayor'"
                            @click="ordenDir = ordenDir === 'desc' ? 'asc' : 'desc'; pushFilters()"
                        >
                            <i :class="ordenDir === 'desc' ? 'el-icon-bottom' : 'el-icon-top'"></i>
                        </button>
                    </div>
                </div>

                <!-- Lo que esta filtrando ahora mismo. Un filtro puesto y
                     escondido es la forma mas facil de que alguien crea que
                     faltan pedidos; aqui se ve y se quita de un clic. -->
                <div v-if="filtrosActivos.length" class="ord-fchips">
                    <!-- Cuántos salen con estos filtros: sin el número, una
                         lista corta parece rota y no filtrada. -->
                    <span v-if="totalFiltrado !== null" class="ord-fchips-n">
                        <b>{{ totalFiltrado }}</b> {{ totalFiltrado === 1 ? "pedido" : "pedidos" }}
                    </span>
                    <span
                        v-for="f in filtrosActivos"
                        :key="f.key"
                        class="ord-fchip"
                    >
                        {{ f.label }}
                        <button :title="'Quitar ' + f.label" @click="quitarFiltro(f.key)">×</button>
                    </span>
                    <button class="ord-fchips-clear" @click="clearFilters">
                        Limpiar todo
                    </button>
                </div>

                <!-- Aviso de vencidos. Solo si los hay: una franja permanente
                     diciendo «0 vencidos» ocupa sitio y deja de leerse, que es
                     lo contrario de lo que tiene que hacer una alerta. -->
                <div
                    v-if="shipping && chipCounts.vencidos > 0 && agingFilter !== 'vencidos'"
                    class="ord-overdue"
                >
                    <span>
                        <i class="fas fa-exclamation-triangle"></i>
                        <strong>{{ chipCounts.vencidos }}</strong>
                        {{ chipCounts.vencidos === 1 ? "pedido superó" : "pedidos superaron" }}
                        el plazo de despacho
                    </span>
                    <button class="ord-overdue-cta" @click="verAntiguedad('vencidos')">
                        Ver vencidos →
                    </button>
                </div>

                <!-- Prioridad. El plazo sale de los dias habiles configurados en
                     la tienda, no de dias de calendario: el filtro ya existia en
                     el servidor y lo que faltaba era poder llegar a el sin
                     abrir «Mas filtros». -->
                <!-- Esta franja es lo ultimo antes de la tabla, asi que su
                     extremo derecho cae justo sobre la columna «Acciones»: ahi
                     va el selector de columnas, que decide como se ve la tabla
                     y no que pedidos entran en ella.
                     El recuadro se pinta SIEMPRE aunque el tenant no tenga el
                     modulo de Envios; lo que desaparece sin envios son los
                     botones de prioridad, no las columnas. -->
                <div class="ord-prio">
                    <template v-if="shipping">
                    <span class="ord-prio-lbl">Prioridad</span>
                    <button
                        class="ord-prio-btn"
                        :class="{ 'is-on': orden === 'fecha' && ordenDir === 'asc' }"
                        title="El pedido que lleva más tiempo esperando, arriba"
                        @click="masAntiguosPrimero"
                    >
                        Más antiguos primero
                    </button>
                    <button
                        v-if="chipCounts.urgentes"
                        class="ord-prio-btn is-warn"
                        :class="{ 'is-on': agingFilter === 'urgentes' }"
                        title="A un día hábil de pasarse del plazo"
                        @click="verAntiguedad('urgentes')"
                    >
                        Urgentes <b>{{ chipCounts.urgentes }}</b>
                    </button>
                    <button
                        v-if="chipCounts.vencidos"
                        class="ord-prio-btn is-bad"
                        :class="{ 'is-on': agingFilter === 'vencidos' }"
                        title="Pasados del plazo de despacho"
                        @click="verAntiguedad('vencidos')"
                    >
                        Vencidos <b>{{ chipCounts.vencidos }}</b>
                    </button>
                    <button
                        v-if="chipCounts.espera"
                        class="ord-prio-btn is-hold"
                        :class="{ 'is-on': agingFilter === 'espera' }"
                        title="En espera o con el despacho postergado: no cuentan como vencidos y van al final de la lista"
                        @click="verAntiguedad('espera')"
                    >
                        En espera <b>{{ chipCounts.espera }}</b>
                    </button>
                    <button
                        v-if="agingFilter"
                        class="ord-prio-clear"
                        @click="agingFilter = ''; applyLogisticFilters()"
                    >
                        Quitar
                    </button>
                    </template>

                    <el-dropdown class="ord-prio-cols" trigger="click" :hide-on-click="false">
                        <button class="ord-cols-btn" title="Elegir qué columnas ver">
                            <i class="fas fa-table-columns"></i> Columnas
                        </button>
                        <el-dropdown-menu slot="dropdown" class="ord-cols-menu">
                            <div class="ord-cols-panel">
                                <div
                                    v-for="g in gruposColumnas"
                                    :key="g.nombre"
                                    class="ord-cols-grp"
                                >
                                    <h6>{{ g.nombre }}</h6>
                                    <label
                                        v-for="col in g.cols"
                                        :key="col.key"
                                        class="ord-cols-item"
                                    >
                                        <input
                                            type="checkbox"
                                            :checked="columnas[col.key]"
                                            @change="alternarColumna(col.key)"
                                        />
                                        <span>{{ col.label }}</span>
                                        <!-- Encender una columna y encontrarla
                                             entera de rayas parece un fallo del
                                             sistema. Se avisa ANTES: el dato
                                             existe, pero nadie lo ha escrito
                                             todavia en estos pedidos. -->
                                        <em
                                            v-if="columnaSinDatos(col.key)"
                                            class="ord-cols-empty"
                                            title="Ninguno de los pedidos que se ven ahora tiene este dato"
                                            >sin datos</em
                                        >
                                    </label>
                                </div>
                            </div>
                            <div class="ord-cols-foot">
                                <button @click="columnasTodas">Mostrar todas</button>
                                <button @click="columnasSoloBase">Ocultar opcionales</button>
                                <button @click="columnasReset">Restablecer</button>
                            </div>
                        </el-dropdown-menu>
                    </el-dropdown>
                </div>

                <!-- Todos los filtros, en un cajon.
                     Se aplican al cambiarlos, no al pulsar «Aplicar»: con un
                     boton habria DOS estados —lo elegido y lo aplicado— y basta
                     con que alguien cierre el cajon sin pulsarlo para que la
                     tabla y los controles digan cosas distintas. Los chips de
                     arriba dan la confirmacion inmediata que ese boton
                     pretendia dar. -->
                <el-drawer
                    :visible.sync="showFiltersDrawer"
                    :with-header="false"
                    direction="rtl"
                    size="380px"
                    custom-class="ord-fdrawer"
                >
                    <div class="ord-fd">
                        <header class="ord-fd-head">
                            <span>Filtros</span>
                            <button class="ord-fd-x" @click="showFiltersDrawer = false">
                                <i class="el-icon-close"></i>
                            </button>
                        </header>

                        <div class="ord-fd-body">
                            <section class="ord-fd-sec">
                                <h5>Cobro</h5>
                                <el-select v-model="estadoPago" size="small" @change="pushFilters">
                                    <el-option label="Todo el cobro" value=""></el-option>
                                    <el-option label="Pago pendiente" value="pendiente"></el-option>
                                    <el-option label="Pago parcial" value="parcial"></el-option>
                                    <el-option label="Pagado" value="pagado"></el-option>
                                    <el-option label="Cobrado por el canal" value="canal"></el-option>
                                </el-select>
                            </section>

                            <!-- El RANGO se subio a la barra: es de los tres
                                 filtros que se tocan a diario. Aqui se queda
                                 solo QUE fecha se mira, que se cambia una vez
                                 y se olvida. -->
                            <section class="ord-fd-sec">
                                <h5>Qué fecha se mira</h5>
                                <el-select v-model="dateType" size="small" @change="applyDateFilters">
                                    <el-option
                                        v-for="opt in dateTypeOptions"
                                        :key="opt.value"
                                        :label="opt.label"
                                        :value="opt.value"
                                    ></el-option>
                                </el-select>
                            </section>

                            <section v-if="shipping" class="ord-fd-sec">
                                <h5>Entrega</h5>
                                <el-select v-model="deliveryTypeFilter" size="small" @change="applyLogisticFilters">
                                    <el-option
                                        v-for="opt in deliveryTypeOptions"
                                        :key="opt.value"
                                        :label="opt.label"
                                        :value="opt.value"
                                    ></el-option>
                                </el-select>
                                <label class="ord-fd-lbl">Antigüedad</label>
                                <el-select v-model="agingFilter" size="small" @change="applyLogisticFilters">
                                    <el-option
                                        v-for="opt in agingOptions"
                                        :key="opt.value"
                                        :label="opt.label"
                                        :value="opt.value"
                                    ></el-option>
                                </el-select>
                            </section>
                        </div>

                        <footer class="ord-fd-foot">
                            <button
                                class="ord-fd-clear"
                                :disabled="!filtrosActivos.length"
                                @click="clearFilters"
                            >
                                Limpiar filtros
                            </button>
                            <el-button size="small" type="primary" @click="showFiltersDrawer = false">
                                Ver resultados
                            </el-button>
                        </footer>
                    </div>
                </el-drawer>

                <div v-if="selectedIds.length" class="ord-bulkbar">
                    <span class="ord-bulk-count"
                        >{{ selectedIds.length }} seleccionado(s)</span
                    >
                    <!-- Las dos son EXCLUSIVAS de Saga: la boleta externa la
                         emite el vendedor en el portal y el rotulo lo genera
                         Saga. En un negocio que no vende por ahi salian
                         siempre y no podian funcionar nunca: «Descargar
                         rotulos» respondia «ningun pedido seleccionado tiene
                         rotulo disponible» cada vez, porque ninguno era de
                         Saga. El rotulo de los envios propios se saca con
                         «Crear lote de impresion», que es el de al lado. -->
                    <template v-if="haySagaSeleccionado">
                        <button class="ord-bulk-btn" @click="bulkMarkInvoiced">
                            <i class="fas fa-check"></i> Marcar boleta (externa)
                        </button>
                        <button class="ord-bulk-btn" @click="bulkDownloadLabels">
                            <i class="fas fa-printer"></i> Rótulos de Saga
                        </button>
                    </template>
                    <!-- Lote de impresión desde los pedidos seleccionados: es
                         la operación que antes obligaba a saltar al módulo de
                         Registro de Envíos. -->
                    <button class="ord-bulk-btn" @click="bulkCreatePrintBatch">
                        <i class="fas fa-layer-group"></i> Crear lote de impresión
                    </button>
                    <button class="ord-bulk-btn ghost" @click="selectedIds = []">
                        Limpiar
                    </button>
                </div>
                <data-table
                    ref="ordersTable"
                    :resource="resource"
                    :page-sizes="[10, 25, 50, 100, 200]"
                    page-size-key="orders_per_page"
                    @records-changed="onRecordsChanged"
                >
                    <tr slot="heading" width="100%">
                        <th class="text-center" style="width: 36px">
                            <input
                                type="checkbox"
                                :checked="allSelected"
                                @change="toggleAll($event)"
                            />
                        </th>
                        <!-- Seis columnas, una por pregunta que se hace el
                             operador. Antes eran diez y la fila no entraba en
                             una laptop: «Codigo», «Cliente» y «Fecha»
                             respondian todas a «que pedido es y de quien», y
                             «Total» y «Medio Pago» hablaban las dos del cobro.
                             Nada se pierde: lo que sale de la fila esta en el
                             detalle del producto, en el tooltip o en el menu. -->
                        <th class="ord-c-order">Pedido</th>
                        <th v-if="columnas.cliente" class="ord-c-cli">Cliente</th>
                        <th v-if="columnas.canal" class="ord-c-x">Canal</th>
                        <th v-if="columnas.tienda" class="ord-c-x">Tienda</th>
                        <th v-if="columnas.vendedor" class="ord-c-x">Vendedor</th>
                        <th v-if="columnas.cobro" class="text-end ord-c-pay">Cobro</th>
                        <th v-if="columnas.pagado" class="text-end ord-c-x">Pagado</th>
                        <th v-if="columnas.saldo" class="text-end ord-c-x">Saldo</th>
                        <th v-if="columnas.medio" class="ord-c-x">Método</th>
                        <th v-if="columnas.fpago" class="ord-c-x">F. pago</th>
                        <th v-if="columnas.estado" class="ord-c-state">Estado</th>
                        <th v-if="columnas.envio" class="ord-c-ship">Envío</th>
                        <th v-if="columnas.entrega" class="ord-c-x">Entrega</th>
                        <th v-if="columnas.destino" class="ord-c-x">Destino</th>
                        <th v-if="columnas.agencia" class="ord-c-x">Agencia</th>
                        <th v-if="columnas.motorizado" class="ord-c-x">Motorizado</th>
                        <th v-if="columnas.tracking" class="ord-c-x">Tracking</th>
                        <th v-if="columnas.prioridad" class="ord-c-x">Prioridad</th>
                        <th v-if="columnas.antiguedad" class="text-center ord-c-x">Antigüedad</th>
                        <th v-if="columnas.docs" class="text-center ord-c-docs">Docs</th>
                        <th v-if="columnas.fdespacho" class="ord-c-x">F. despacho</th>
                        <th v-if="columnas.fentrega" class="ord-c-x">F. entrega</th>
                        <th class="text-end ord-c-act">Acciones</th>
                    </tr>
                    <tr></tr>
                    <!-- El asomo va en la FILA, no en el chip: es como
                         funciona Envios, donde basta recorrer la tabla con el
                         mouse para ir viendo que lleva cada paquete. Obligar a
                         apuntar a un chip de 90 px convierte en punteria lo
                         que deberia ser un barrido. -->
                    <!-- `data-order-id` es el ANCLA de la fila. Es lo unico
                         estable que tiene el DOM: el indice cambia cuando el
                         pedido se mueve de sitio al guardarlo, y el slot del
                         DataTable no lleva `:key`, asi que Vue reutiliza los
                         nodos en el sitio. Sin este atributo no hay forma de
                         encontrar «la fila del pedido 412» despues de recargar. -->
                    <tr
                        slot-scope="{ index, row }"
                        :data-order-id="row.id"
                        :class="[
                            peek.id === row.id ? 'ord-peek-on' : '',
                            resaltadoId !== null && resaltadoId === Number(row.id) ? 'ord-row-focus' : '',
                            tonoFila(row) ? 'ord-row-' + tonoFila(row) : '',
                            // Declara que esta fila tiene color propio, para
                            // que el hover gris del rediseño (que lleva
                            // `!important`) no la borre. Su hover lo define
                            // cada estado, unos renglones más abajo.
                            tonoFila(row) || resaltadoId === Number(row.id) ? 'row-tone' : ''
                        ]"
                        @mouseenter="asomarPaquete(row, $event)"
                        @mouseleave="ocultarPaquete"
                        @click="tocarTarjeta(row, $event)"
                    >
                        <td class="text-center">
                            <input
                                type="checkbox"
                                :value="row.id"
                                v-model="selectedIds"
                            />
                        </td>
                        <!-- Pedido: QUE pedido es. Numero, cuando entro y que
                             lleva dentro, en ese orden.

                             La caja va debajo del codigo, como parte de la
                             identificacion: este codigo es este pedido y esta
                             caja es su contenido. Deja de ser columna propia
                             —el contador cabe bajo el numero y ahorra una
                             columna en una tabla que ya iba justa— y el
                             contenido sigue asomandose al pasar por la fila.

                             El cliente sale de aqui: es otra pregunta y ahora
                             tiene su columna. -->
                        <td data-label="Pedido">
                            <div class="ord-o-top">
                                <!-- Texto, no boton. Abrir el pedido se hace
                                     desde «Ver», y solo desde ahi: habia
                                     CUATRO sitios haciendo lo mismo y ninguno
                                     lo hacia mejor que los otros. -->
                                <span class="ord-o-id">#{{ row.order_id }}</span>
                                <span
                                    class="ord-o-canal"
                                    :style="{ background: canalColor(row) }"
                                    :title="canalTitulo(row)"
                                ></span>
                                <!-- El numero del pedido en el canal, que es
                                     el que el operador reconoce al hablar con
                                     Saga. `mp_external_order_id` y no
                                     `external_order_ref`: el segundo existe en
                                     la tabla pero NO viaja en el payload de la
                                     fila, y pintarlo daria siempre vacio. -->
                                <span
                                    v-if="row.mp_external_order_id"
                                    class="ord-o-ext"
                                    :title="'Nº en el canal: ' + row.mp_external_order_id"
                                    >{{ row.mp_external_order_id }}</span
                                >
                            </div>
                            <div class="ord-o-fecha" :title="row.created_at">
                                {{ fechaCorta(row.created_at) }}
                            </div>
                            <!-- Cuanto lleva esperando. En Envios se lee
                                 «3 d hab · Urgente» debajo de la fecha; aqui
                                 existia solo como un punto de color sin
                                 numero, y habia que posar el raton en el para
                                 saber de cuantos dias hablaba. El plazo es en
                                 dias HABILES, como el del modulo: un pedido
                                 del viernes no esta vencido el lunes. -->
                            <div
                                v-if="antiguedad(row)"
                                class="ord-o-edad"
                                :style="antiguedad(row).estilo"
                                :title="antiguedad(row).titulo"
                            >
                                <span class="ord-o-edad-dot" :style="{ background: antiguedad(row).color }"></span>
                                {{ antiguedad(row).texto }}
                            </div>
                            <!-- La caja MUESTRA el contenido al posarse en la
                                 fila, y ademas abre la edicion para tocarlo:
                                 agregar un producto era ir al menu, buscar
                                 «Editar» y volver, teniendo el paquete
                                 delante. No duplica a «Ver»: aquel abre el
                                 cajon de consulta y este el formulario.
                                 Cuando el pedido ya no admite cambios se
                                 queda como estaba, sin clic. -->
                            <span
                                class="ord-pk"
                                :class="{
                                    'is-vacio': !paquete(row).length,
                                    'is-editable': puedeEditarLineas(row)
                                }"
                                :title="puedeEditarLineas(row)
                                    ? 'Agregar o quitar productos'
                                    : tituloPaquete(row)"
                                @click.stop="editarProductos(row)"
                            >
                                <span v-if="miniaturas(row).length" class="ord-pk-ths">
                                    <img
                                        v-for="(m, k) in miniaturas(row)"
                                        :key="k"
                                        :src="m"
                                        alt=""
                                        @error="sinImagen"
                                    />
                                    <span v-if="restantes(row)" class="ord-pk-mas"
                                        >+{{ restantes(row) }}</span
                                    >
                                </span>
                                <span class="ord-pk-t">
                                    <span v-if="!miniaturas(row).length" class="ord-pk-e">&#128230;</span>
                                    {{ resumenProductos(row) }}
                                </span>
                            </span>
                        </td>

                        <!-- Cliente: QUIEN lo hizo. Nombre, documento y
                             telefono — los tres datos con los que el operador
                             identifica a quien llama y decide a nombre de quien
                             sale la boleta. Estaban apretados bajo el codigo
                             del pedido, que responde otra pregunta. -->
                        <td v-if="columnas.cliente" data-label="Cliente">
                            <div class="ord-o-cli" :title="clienteTitulo(row)">
                                {{ row.customer }}
                            </div>
                            <div class="ord-o-meta">
                                <span v-if="row.customer_doc">{{ row.customer_doc }}</span>
                                <!-- Sin documento la boleta saldria como
                                     «Cliente Final 00000000»: hay que verlo. -->
                                <span
                                    v-else-if="row.mp_order_id"
                                    class="ord-o-nodoc"
                                    title="La boleta saldria como Cliente Final 00000000"
                                    >sin documento</span
                                >
                            </div>
                            <div v-if="row.customer_telefono || claveShalom(row)" class="ord-o-tel">
                                {{ row.customer_telefono }}
                                <!-- Clave de recojo de Shalom: cambia por día (no se
                                     puede repetir la de ayer) y no hay que abrir
                                     la guía para dictársela al cliente. -->
                                <button
                                    v-if="claveShalom(row)"
                                    type="button"
                                    class="ord-o-clave"
                                    :title="clavesVisibles[row.id] ? 'Ocultar la clave de recojo' : 'Ver la clave de recojo de Shalom'"
                                    @click.stop="$set(clavesVisibles, row.id, !clavesVisibles[row.id])"
                                >🔑 {{ clavesVisibles[row.id] ? claveShalom(row) : '••••' }}
                                    <span v-if="clavesVisibles[row.id]" class="ord-o-ojo"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 12C3.7 8 7.5 5 12 5s8.3 3 9.5 7c-1.2 4-5 7-9.5 7s-8.3-3-9.5-7z"/><circle cx="12" cy="12" r="2.5"/></svg></span>
                                    <span v-else class="ord-o-ojo"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/><path d="M9.4 5.2A9.6 9.6 0 0 1 12 5c4.5 0 8.3 3 9.5 7a10 10 0 0 1-2.4 3.8M6.4 6.4A10 10 0 0 0 2.5 12c1.2 4 5 7 9.5 7 1.6 0 3.1-.4 4.4-1"/><path d="M3 3l18 18"/></svg></span>
                                </button>
                            </div>
                            <!-- Cliente EMPRESA: la agencia no le entrega un
                                 paquete a un RUC, se lo entrega a la persona
                                 designada. El rotulo ya la imprime en su propia
                                 seccion «Recoge»; aqui no se veia, asi que no
                                 habia forma de comprobar contra el papel sin
                                 abrir el envio. -->
                            <div
                                v-if="row.shipment && row.shipment.pickup_person"
                                class="ord-o-recoge"
                                :title="'Recoge: ' + row.shipment.pickup_person.name
                                    + (row.shipment.pickup_person.dni ? ' · DNI ' + row.shipment.pickup_person.dni : '')
                                    + (row.shipment.pickup_person.phone ? ' · ' + row.shipment.pickup_person.phone : '')"
                            >
                                <span class="ord-o-recoge-lbl">Recoge</span>
                                {{ row.shipment.pickup_person.name }}
                                <template v-if="row.shipment.pickup_person.dni">
                                    · {{ row.shipment.pickup_person.dni }}
                                </template>
                            </div>
                        </td>
                        <!-- Cobro: importe, saldo y medio, juntos.
                             Estaban repartidos en «Total» y «Medio Pago», dos
                             columnas hablando del mismo hecho con vocabularios
                             distintos; el operador tenia que reconciliarlas en
                             cada fila. La regla de donde vive el dinero NO
                             cambia: en un encargo logistico sigue leyendose del
                             envio, derivado y no copiado. -->
                        <!-- Cobro: importe, saldo, estado economico y medio.
                             El ESTADO lo decide el servidor y no esta celda: es
                             la misma regla que filtra el listado en SQL, y con
                             dos copias el operador filtraria por «parcial» y le
                             saldrian pedidos que la fila pinta «pagado».
                             La regla de donde vive el dinero tampoco cambia: en
                             un encargo se lee del envio, derivado y no copiado. -->
                        <!-- Columnas opcionales. Todas leen un dato que la fila
                             ya trae; ninguna dispara consulta extra. Cuando el
                             pedido no tiene ese dato se pinta una raya, que se
                             lee distinto de un cero. -->
                        <td v-if="columnas.canal" data-label="Canal">
                            <span v-if="row.channel_name" class="ord-x-tag">{{ row.channel_name }}</span>
                            <span v-else class="ord-x-nada">—</span>
                        </td>
                        <td v-if="columnas.tienda" data-label="Tienda">
                            <span v-if="row.warehouse_description">{{ row.warehouse_description }}</span>
                            <span v-else class="ord-x-nada">—</span>
                        </td>
                        <td v-if="columnas.vendedor" data-label="Vendedor">
                            <span v-if="row.seller_name">{{ row.seller_name }}</span>
                            <span v-else class="ord-x-nada">—</span>
                        </td>
                        <td v-if="columnas.cobro" class="text-end" data-label="Cobro">
                            <!-- El importe abre los pagos. Era el dato que mas
                                 se mira antes de cobrar y habia que ir al menu
                                 a buscar la accion; el numero ya estaba ahi. -->
                            <button
                                type="button"
                                class="ord-p-total ord-p-btn"
                                :title="'Registrar o ver los pagos del pedido #' + row.order_id"
                                @click.stop="clickPayments(row.id)"
                            >
                                {{ importeCobro(row) }}
                            </button>
                            <!-- El chip tambien abre los cobros. «Sin monto»
                                 es el caso que mas lo pedia: el encargo al que
                                 nadie le cargo el importe: es justo donde hay
                                 que entrar a ponerlo y a registrar el pago, y
                                 era la unica parte de la celda que no llevaba
                                 a ningun sitio. -->
                            <button
                                v-if="row.payment_state"
                                type="button"
                                class="ord-p-chip ord-p-chip-btn"
                                :class="'is-' + row.payment_state"
                                :title="row.payment_state === 'sin_monto'
                                    ? 'Cargar el monto a cobrar y registrar el pago'
                                    : tituloCobro(row)"
                                @click.stop="clickPayments(row.id)"
                            >
                                {{ row.payment_state_label }}
                            </button>
                            <div v-if="saldoCobro(row)" class="ord-p-saldo">
                                {{ saldoCobro(row) }}
                            </div>
                            <div
                                v-if="isMarketplace(row)"
                                class="ord-p-medio is-mp"
                                title="Cobrado por el canal, fuera de EBAEMY"
                            >
                                {{ medioPago(row) }}
                            </div>
                            <div v-else class="ord-p-medio">{{ medioPago(row) }}</div>
                        </td>
                        <!-- Estado: EN QUE ETAPA esta el pedido. Nada mas.

                             Aqui vivian ademas la modalidad de entrega, el
                             destino, el estado del envio, el semaforo de
                             antiguedad y el aviso de datos que faltan. Seis
                             hechos de dos dimensiones distintas en una celda:
                             era la columna que hacia ilegible la fila.

                             Todo eso pasa a «Envio», que responde otra
                             pregunta —como y donde se entrega—. No se pierde
                             ni un dato: cambia de columna. -->
                        <td v-if="columnas.pagado" class="text-end ord-x-num" data-label="Pagado">
                            <span v-if="row.paid_total > 0">S/ {{ formatMoney(row.paid_total) }}</span>
                            <span v-else class="ord-x-nada">—</span>
                        </td>
                        <td v-if="columnas.saldo" class="text-end ord-x-num" data-label="Saldo">
                            <!-- `pending_total` es null cuando no hay ningun
                                 cobro: ahi no se afirma que deba todo. -->
                            <span v-if="row.pending_total > 0" class="ord-x-debe">
                                S/ {{ formatMoney(row.pending_total) }}
                            </span>
                            <span v-else-if="row.pending_total === 0" class="ord-x-ok">S/ 0.00</span>
                            <span v-else class="ord-x-nada">—</span>
                        </td>
                        <td v-if="columnas.medio" data-label="Método">
                            <span v-if="row.reference_payment">{{ row.reference_payment }}</span>
                            <span v-else class="ord-x-nada">—</span>
                        </td>
                        <td v-if="columnas.fpago" class="ord-x-fecha" data-label="F. pago">
                            <span v-if="row.paid_at">{{ formatDate(row.paid_at) }}</span>
                            <span v-else class="ord-x-nada">—</span>
                        </td>
                        <td v-if="columnas.estado" data-label="Estado">
                            <div class="ord-st">
                                <span
                                    v-if="row.status_order_id == 5"
                                    class="ord-st-chip is-cancel"
                                    >Cancelado</span
                                >
                                <span
                                    v-else
                                    class="ord-st-chip"
                                    :class="'is-' + estadoTono(row.status_order_id)"
                                    >{{ etiquetaOperativa(row.status_order_id) }}</span
                                >

                                <!-- Cambiar el estado sigue exactamente igual:
                                     candado, desplegable y `updateStatus`, que
                                     es quien decide si hay que emitir nota de
                                     venta o pedir el almacen. -->
                                <!-- Sin transiciones posibles no hay nada que
                                     cambiar: en un pedido anulado o entregado
                                     el candado abria un desplegable con una
                                     sola opcion, la que ya tenia. -->
                                <div
                                    v-if="!esExterno(row) && puedeCambiarEstado(row)"
                                    class="ord-status-editbar"
                                >
                                    <template v-if="editingStatusId === row.id">
                                        <el-select
                                            v-model="row.status_order_id"
                                            size="mini"
                                            class="ord-status-edit"
                                            placeholder="Cambiar estado"
                                            @change="updateStatus(row)"
                                        >
                                            <el-option
                                                v-for="item in estadosPosibles(row)"
                                                :key="item.id"
                                                :label="etiquetaOperativa(item.id)"
                                                :value="item.id"
                                            ></el-option>
                                        </el-select>
                                        <button
                                            class="ord-lock-btn cancel"
                                            title="Cancelar"
                                            @click="editingStatusId = null"
                                        >
                                            <i class="fas fa-times"></i>
                                        </button>
                                    </template>
                                    <button
                                        v-else
                                        class="ord-lock-btn"
                                        title="Desbloquear para cambiar el estado"
                                        @click="abrirEstado(row)"
                                    >
                                        <i class="fas fa-lock"></i> Cambiar
                                    </button>
                                </div>
                                <!-- `isMarketplace` cubre TODOS los
                                     marketplaces, no solo Saga: con el texto
                                     fijo, un pedido del marketplace propio de
                                     ebaemy.com decia venir de Saga. -->
                                <small v-else class="ord-saga-status"
                                    >Sincronizado desde {{ marketplaceLabel(row) }}</small
                                >
                            </div>
                        </td>

                        <!-- Envio: COMO y DONDE se entrega.

                             Tres renglones y ninguno repite lo de al lado: la
                             modalidad con su color, a donde va, y en que punto
                             del traslado esta. El semaforo de antiguedad y el
                             aviso de datos que faltan vienen con el envio
                             porque son suyos, no del pedido. -->
                        <td v-if="columnas.envio" data-label="Envío">
                            <template v-if="row.shipment">
                                <div class="ord-sh-l1">
                                    <span
                                        v-if="modalidadEnvio(row)"
                                        class="ord-st-mod"
                                        :style="{
                                            color: modalidadEnvio(row).color,
                                            background: modalidadEnvio(row).fondo,
                                            borderColor: modalidadEnvio(row).linea,
                                        }"
                                        :title="modalidadEnvio(row).titulo"
                                        >{{ modalidadEnvio(row).texto }}</span
                                    >
                                    <!-- Sin este aviso, el operador descubre que
                                         faltan datos recien al intentar rotular. -->
                                    <i
                                        v-if="row.shipment.missing_data && row.shipment.missing_data.length"
                                        class="fas fa-exclamation-triangle ord-st-warn"
                                        :title="'Faltan datos para rotular: ' + row.shipment.missing_data.join(', ')"
                                    ></i>
                                </div>
                                <!-- Shalom sin oficina: la elige el CLIENTE desde
                                     un enlace, no el supervisor por él. -->
                                <button
                                    v-if="row.shipment.needs_office && row.external_id"
                                    type="button"
                                    class="ord-ask-office"
                                    title="Envía al cliente un enlace para que elija su oficina de Shalom"
                                    @click.stop="pedirOficina(row)"
                                >
                                    <i class="fab fa-whatsapp"></i> Pedir oficina al cliente
                                </button>
                                <div
                                    v-if="destinoEnvio(row)"
                                    class="ord-st-dest"
                                    :title="destinoEnvio(row)"
                                >
                                    {{ destinoEnvio(row) }}
                                </div>
                                <!-- Guía de Shalom creada que no se llevó a la agencia. -->
                                <div
                                    v-if="row.shipment && row.shipment.shalom && row.shipment.shalom.not_delivered"
                                    class="ord-st-dest"
                                    style="color:#b45309;font-weight:600"
                                    title="Se creó la guía en Shalom pero el paquete no se entregó en la agencia. Llévalo o quita la guía desde el menú ⋮."
                                >
                                    ⚠ Guía Shalom sin entregar
                                </div>
                                <!-- El API de seguimiento de Shalom lleva horas sin responder:
                                     el cliente sigue viendo «preparando» hasta que la tienda
                                     marque el despacho a mano. -->
                                <div
                                    v-if="row.shipment && row.shipment.shalom && row.shipment.shalom.tracking_down"
                                    class="ord-st-dest"
                                    style="color:#b91c1c;font-weight:600"
                                    :title="'Shalom no responde el seguimiento de esta guía desde hace ' + row.shipment.shalom.tracking_down.hours
                                        + ' h. Si ya entregaste el paquete, cambia el estado del envío a «Entregado a agencia» para que el cliente vea que salió.'"
                                >
                                    ⚠ Seguimiento Shalom sin respuesta
                                </div>
                                <!-- Cambio de oficina que Shalom permite recién al llegar. -->
                                <div
                                    v-if="row.shipment && row.shipment.shalom && row.shipment.shalom.pending_destino"
                                    class="ord-st-dest"
                                    :style="{ color: row.shipment.shalom.pending_destino.ready ? '#b91c1c' : '#b45309', fontWeight: 600, cursor: 'pointer' }"
                                    :title="row.shipment.shalom.pending_destino.ready
                                        ? 'Ya llegó: abre la guía de Shalom y cambia la oficina de destino.'
                                        : 'Shalom permite el cambio cuando el paquete llegue. Te avisaremos.'"
                                    @click.stop="crearGuiaShalom(row)"
                                >
                                    {{ row.shipment.shalom.pending_destino.ready
                                        ? '🔔 Llegó: cambia el destino a ' + row.shipment.shalom.pending_destino.name
                                        : '⏳ Cambio a ' + row.shipment.shalom.pending_destino.name + ' al llegar' }}
                                </div>
                                <!-- Cada etapa con su color. En gris para
                                     todas, «Empacado» y «Entregado» se leian
                                     igual y habia que pararse a leer la fila
                                     para saber si quedaba trabajo. -->
                                <!-- Y ademas se cambia desde aqui. Mover el
                                     estado logistico —«ya salio», «ya se
                                     entrego»— obligaba a salir a la pantalla
                                     de Envios: el boton «Cambiar» de la
                                     columna ESTADO mueve el del PEDIDO, que es
                                     otra cosa. Los estados ofrecidos son los
                                     del flujo de SU modalidad, resueltos en
                                     PHP: un domicilio no pasa por «entregado a
                                     agencia». -->
                                <el-dropdown
                                    v-if="puedeMoverEnvio(row)"
                                    trigger="click"
                                    @command="moverEstadoEnvio(row, $event)"
                                >
                                    <div
                                        class="ord-sh-est is-click"
                                        :class="'is-' + faseEnvio(row.shipment.status)"
                                        :title="'Cambiar el estado del envío · ' + envioTitulo(row)"
                                    >
                                        {{ row.shipment.status_label }}
                                        <i class="el-icon-arrow-down"></i>
                                    </div>
                                    <el-dropdown-menu slot="dropdown">
                                        <el-dropdown-item
                                            v-for="e in row.shipment.status_flow"
                                            :key="e.value"
                                            :command="e.value"
                                            :disabled="e.value === row.shipment.status"
                                        >
                                            {{ e.label }}
                                        </el-dropdown-item>
                                    </el-dropdown-menu>
                                </el-dropdown>
                                <div
                                    v-else
                                    class="ord-sh-est"
                                    :class="'is-' + faseEnvio(row.shipment.status)"
                                    :title="envioTitulo(row)"
                                >
                                    {{ row.shipment.status_label }}
                                </div>
                            </template>

                            <!-- Un envio anulado NO es lo mismo que no tener
                                 envio, y decir «sin envio» seria falso. -->
                            <span
                                v-else-if="row.shipment_cancelled"
                                class="ord-st-chip is-void"
                                :title="'El envío ' + row.shipment_cancelled.code + ' fue anulado. Puedes restaurarlo desde el menú.'"
                                >Envío anulado</span
                            >
                            <span v-else class="ord-st-chip is-none">Sin envío</span>
                        </td>
                        <!-- Documentos: QUE SE IMPRIMIO.

                             Antes esta celda pintaba un chip por cada tipo que
                             el pedido PODIA emitir. Medido sobre 75 pedidos
                             reales de tres tenants: 98 chips pintados y CERO
                             documentos emitidos. La columna hablaba de
                             posibilidades, no de hechos.

                             Ahora solo sale lo que existe de verdad, y con la
                             distincion que faltaba: un contorno es «emitido» y
                             el punto es «ya se imprimio». Emitir y imprimir son
                             dos cosas: un comprobante que nunca fue a la
                             impresora no esta en la caja del paquete.

                             Entran ademas el rotulo y la guia de la agencia,
                             que son los que MAS se imprimen —24 de 25 filas en
                             importacionesdeywa— y vivian escondidos dentro del
                             envio, en una columna que no era esta.

                             Cuando no hay nada: una raya. Lo que corresponde
                             emitir se dice en su titulo y en el panel, que
                             sigue a un clic. -->
                        <td v-if="columnas.entrega" data-label="Entrega">
                            <span v-if="row.shipment" class="ord-x-tag">{{ row.shipment.delivery_short }}</span>
                            <span v-else class="ord-x-nada">—</span>
                        </td>
                        <td v-if="columnas.destino" data-label="Destino">
                            <span v-if="row.shipment && row.shipment.destination">{{ row.shipment.destination }}</span>
                            <span v-else class="ord-x-nada">—</span>
                        </td>
                        <td v-if="columnas.agencia" data-label="Agencia">
                            <span v-if="row.shipment && row.shipment.agency">{{ row.shipment.agency }}</span>
                            <span v-else class="ord-x-nada">—</span>
                        </td>
                        <td v-if="columnas.motorizado" data-label="Motorizado">
                            <!-- Solo el reparto a domicilio lleva motorizado:
                                 en agencia y recojo sale raya, no vacio. -->
                            <span v-if="row.shipment && row.shipment.courier_name">{{ row.shipment.courier_name }}</span>
                            <span v-else class="ord-x-nada">—</span>
                        </td>
                        <td v-if="columnas.tracking" data-label="Tracking">
                            <span v-if="row.shipment && row.shipment.tracking_number" class="ord-x-mono">
                                {{ row.shipment.tracking_number }}
                            </span>
                            <span v-else class="ord-x-nada">—</span>
                        </td>
                        <td v-if="columnas.prioridad" data-label="Prioridad">
                            <span v-if="row.shipment && row.shipment.priority_label">{{ row.shipment.priority_label }}</span>
                            <span v-else class="ord-x-nada">—</span>
                        </td>
                        <td v-if="columnas.antiguedad" class="text-center" data-label="Antigüedad">
                            <!-- El color lo pone el propio semaforo del envio;
                                 `aging_meta` es null cuando el reloj ya paro. -->
                            <span
                                v-if="row.shipment && row.shipment.aging_days !== null && row.shipment.aging_days !== undefined"
                                class="ord-x-aging"
                                :style="row.shipment.aging_meta
                                    ? { color: row.shipment.aging_meta.color, background: row.shipment.aging_meta.bg }
                                    : null"
                                :title="row.shipment.aging_meta ? row.shipment.aging_meta.label : 'Sin plazo en curso'"
                                >{{ row.shipment.aging_days }} d</span
                            >
                            <span v-else class="ord-x-nada">—</span>
                        </td>
                        <td v-if="columnas.docs" class="text-center" data-label="Docs">
                            <div
                                class="ord-doc-chips"
                                role="button"
                                tabindex="0"
                                title="Ver los documentos del pedido"
                                @click="abrirDocumentos(row)"
                                @keyup.enter="abrirDocumentos(row)"
                            >
                                <span
                                    v-for="s in docsReales(row)"
                                    :key="s.tipo"
                                    class="ord-doc-chip"
                                    :class="['is-' + docTone(s), { 'is-impreso': s.impreso }]"
                                    :title="docTitle(s)"
                                    >{{ s.chip
                                    }}<i v-if="s.impreso" class="ord-doc-dot"></i
                                ></span>

                                <span
                                    v-if="!docsReales(row).length"
                                    class="ord-doc-nada"
                                    :title="tituloSinDocs(row)"
                                    >—</span
                                >

                                <i
                                    v-if="row.mp_invoice_state === 'alert'"
                                    class="fas fa-exclamation-triangle ord-doc-flag"
                                    title="Saga devolvió el pedido con la boleta emitida."
                                ></i>
                            </div>
                        </td>
                        <td v-if="columnas.fdespacho" class="ord-x-fecha" data-label="F. despacho">
                            <span v-if="row.dispatched_at">{{ formatDate(row.dispatched_at) }}</span>
                            <span v-else class="ord-x-nada">—</span>
                        </td>
                        <td v-if="columnas.fentrega" class="ord-x-fecha" data-label="F. entrega">
                            <span v-if="row.delivered_at">{{ formatDate(row.delivered_at) }}</span>
                            <span v-else class="ord-x-nada">—</span>
                        </td>
                        <td class="text-end ord-td-act" data-label="Acciones">
                            <!-- Todas las acciones en un menu, incluida «Ver».
                                 Sueltas no caben —se fueron sumando boleta,
                                 rotulo, subir a Saga, PDF...— y con la columna
                                 fija el ancho es el que es: un boton de texto
                                 al lado del menu empujaba el resto a otra
                                 linea. El detalle no se pierde de vista: el
                                 numero de pedido tambien abre la ficha. -->
                            <el-dropdown
                                trigger="click"
                                @command="runAction($event, row)"
                            >
                                <!-- Ícono dibujado aquí: el tema «black» oculta .fa-ellipsis-v
                                     en todo el sistema y el botón quedaba vacío. -->
                                <el-button size="mini" class="ord-actions-btn" title="Acciones" aria-label="Acciones del pedido">
                                    <svg class="ord-dots" width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="2.2"/><circle cx="12" cy="12" r="2.2"/><circle cx="12" cy="19" r="2.2"/></svg>
                                </el-button>
                                <!-- El menu va por GRUPOS (Pedido, Envio, Rotulo y guia,
                                     Cobros y documentos) y lo que deshace algo queda al
                                     final, separado. Antes las acciones salian
                                     mezcladas: «Anular envio» entre las normales y las
                                     impresiones repartidas por todo el menu. -->
                                <el-dropdown-menu slot="dropdown" class="ord-menu">
                                    <li class="ord-menu-h">Pedido</li>
                                    <!-- UNA entrada: la ficha que abre ya trae «Editar
                                         pedido» y «Ver / editar envío». Antes eran tres
                                         líneas del menú que acababan en lo mismo. -->
                                    <el-dropdown-item command="ver">
                                        <i class="el-icon-view"></i>
                                        Ver / editar pedido
                                        <small class="ord-menu-sub">datos, envío e historial</small>
                                    </el-dropdown-item>
                                    <!-- Duplicar: pedido NUEVO con el mismo cliente, destino,
                                         referencias y productos. Vale también sobre enviados y
                                         entregados: es como se repone un pedido que salió al
                                         cliente equivocado. -->
                                    <el-dropdown-item v-if="!esAnulado(row)" command="duplicate">
                                        <i class="el-icon-document-copy"></i>
                                        Duplicar pedido
                                    </el-dropdown-item>
                                    <el-dropdown-item command="timeline">
                                        <i class="el-icon-time"></i>
                                        Ver historial
                                    </el-dropdown-item>

                                    <!-- Acciones del ENVIO. La modalidad NO se cambia
                                         desde aqui: se elige en «Configurar envio», que
                                         aplica el bloqueo por lote y la cascada. -->
                                    <li class="ord-menu-h">Envío</li>
                                    <!-- Con envío ya configurado se ve y edita desde la
                                         ficha del pedido (entrada «Ver / editar pedido»). -->
                                    <el-dropdown-item
                                        v-if="!row.shipment && row.shipment_cancelled"
                                        command="restoreShipment"
                                    >
                                        <i class="el-icon-refresh-left"></i>
                                        Restaurar envío anulado
                                    </el-dropdown-item>
                                    <el-dropdown-item v-else-if="!row.shipment" command="shipment">
                                        <i class="el-icon-truck"></i>
                                        Configurar envío
                                    </el-dropdown-item>
                                    <!-- Enlace para que el CLIENTE complete sus datos
                                         de entrega: llega al pedido, no crea uno nuevo. -->
                                    <el-dropdown-item
                                        v-if="!esAnulado(row) && !esEntregado(row)"
                                        command="shippingLink"
                                    >
                                        <i class="el-icon-link"></i>
                                        Pedir al cliente sus datos de envío
                                        <small class="ord-menu-sub">copia el enlace del formulario</small>
                                    </el-dropdown-item>
                                    <!-- Dónde está su pedido, en palabras del cliente
                                         (ShipmentTimeline): para mandarlo por WhatsApp. -->
                                    <el-dropdown-item
                                        v-if="row.shipment && row.shipment.code && !esAnulado(row)"
                                        command="trackingLink"
                                    >
                                        <i class="el-icon-location-outline"></i>
                                        Avisar al cliente dónde va su paquete
                                        <small class="ord-menu-sub">copia el enlace de seguimiento</small>
                                    </el-dropdown-item>
                                    <!-- Pedido abierto: el cliente va sumando productos y
                                         avisa cuando ya no pide más. El reloj no corre. -->
                                    <el-dropdown-item
                                        v-if="row.shipment && !row.shipment.on_hold && !row.shipment.printed_once
                                              && !esAnulado(row) && !esEntregado(row) && puedeEsperar(row)"
                                        command="holdOn"
                                    >
                                        <i class="el-icon-time"></i>
                                        Acumular productos (en espera)
                                    </el-dropdown-item>
                                    <!-- Ya salió (despachado / en agencia / en camino): no se
                                         posterga; se anula el envío y el pedido sigue. -->
                                    <el-dropdown-item
                                        v-if="row.shipment && yaSalio(row) && !esAnulado(row) && !esEntregado(row)
                                              && row.shipment.status !== 'entregado' && !esExterno(row)"
                                        command="cancelShipmentKeep"
                                    >
                                        <i class="el-icon-close"></i>
                                        Anular envío (el pedido sigue)
                                    </el-dropdown-item>
                                    <!-- Envío anulado y pedido vivo: postergar = reabrir ese
                                         envío en espera hasta nuevo aviso. -->
                                    <el-dropdown-item
                                        v-if="!row.shipment && row.shipment_cancelled && !esAnulado(row) && !esEntregado(row) && !esExterno(row)"
                                        command="postponeAfterCancel"
                                    >
                                        <i class="el-icon-time"></i>
                                        Postergar (hasta nuevo aviso)
                                    </el-dropdown-item>
                                    <!-- Ya rotulado y pagado, pero se despacha más adelante:
                                         se posterga y el reloj se detiene igual. -->
                                    <el-dropdown-item
                                        v-if="row.shipment && !row.shipment.on_hold && row.shipment.printed_once
                                              && !esAnulado(row) && !esEntregado(row) && puedeEsperar(row) && !yaSalio(row)"
                                        command="holdPostpone"
                                    >
                                        <i class="el-icon-time"></i>
                                        Postergar despacho (hasta nuevo aviso)
                                    </el-dropdown-item>
                                    <el-dropdown-item
                                        v-if="row.shipment && row.shipment.on_hold && !esAnulado(row)"
                                        command="holdOff"
                                    >
                                        <i class="el-icon-circle-check"></i>
                                        {{ row.shipment.printed_once ? "Reanudar despacho" : "Listo para enviar" }}
                                    </el-dropdown-item>
                                    <!-- Recojo en tienda: del mostrador a «entregado»
                                         en un clic (su flujo no tiene rotulo). -->
                                    <el-dropdown-item
                                        v-if="puedeEntregarEnTienda(row)"
                                        command="deliverPickup"
                                    >
                                        <i class="el-icon-circle-check"></i>
                                        Marcar como entregado
                                    </el-dropdown-item>

                                    <template v-if="tieneAccionesRotulo(row)">
                                        <li class="ord-menu-h">Rótulo y guía</li>
                                        <!-- Todo lo de Shalom en UNA entrada: crear, imprimir rótulo
                                             y ticket, cambiar oficina, quién recoge, clave o bultos,
                                             y quitar. Eran seis líneas sueltas en este menú. -->
                                        <el-dropdown-item v-if="usaPanelShalom(row)" command="shalomGuide">
                                            <i class="el-icon-s-promotion"></i>
                                            {{ row.shipment.shalom.has_guide ? "Guía de Shalom" : "Crear guía en Shalom" }}
                                            <small v-if="row.shipment.tracking_number" class="ord-menu-sub">{{ row.shipment.tracking_number }}</small>
                                        </el-dropdown-item>
                                        <!-- Con Shalom conectado el rótulo es el de Shalom:
                                             ofrecer también el de ebaemy era imprimir dos
                                             rótulos distintos para el mismo paquete. -->
                                        <el-dropdown-item
                                            v-if="row.shipment && !esAnulado(row) && !esEntregado(row)
                                                  && !(row.shipment.shalom && row.shipment.shalom.replaces_label)"
                                            command="label"
                                        >
                                            <i class="el-icon-printer"></i>
                                            {{ labelActionText(row) }}
                                        </el-dropdown-item>
                                        <el-dropdown-item v-if="canDownloadLabel(row)" command="sagaLabel">
                                            <i class="el-icon-printer"></i>
                                            Rótulo de Saga
                                        </el-dropdown-item>
                                        <!-- Si Shalom ya creó la guía no hay nada que
                                             subir (salía junto a «Quitar guía de Shalom»),
                                             y con la cuenta conectada se crea arriba: subirla
                                             a mano era el mismo paso por otro camino. -->
                                        <el-dropdown-item
                                            v-if="row.shipment && row.shipment.delivery_type === 'agencia' && !row.shipment.has_guide
                                                  && !(row.shipment.shalom && (row.shipment.shalom.has_guide
                                                       || (row.shipment.shalom.ready && usaPanelShalom(row) && !row.shipment.shalom.store_label)))"
                                            command="uploadGuide"
                                        >
                                            <i class="el-icon-upload"></i>
                                            Subir guía de la agencia
                                        </el-dropdown-item>
                                        <el-dropdown-item
                                            v-if="row.shipment && row.shipment.guide_url"
                                            command="viewGuide"
                                        >
                                            <i class="el-icon-document"></i>
                                            Ver guía de la agencia
                                        </el-dropdown-item>
                                    </template>

                                    <li class="ord-menu-h">Cobros y documentos</li>
                                    <el-dropdown-item command="payments">
                                        <i class="el-icon-wallet"></i>
                                        Pagos del pedido
                                    </el-dropdown-item>
                                    <!-- Verificar es OTRA cosa que registrar. Solo si
                                         el tenant lo exige. -->
                                    <el-dropdown-item v-if="verification" command="verifyPayments">
                                        <i class="el-icon-circle-check"></i>
                                        Verificar cobros
                                    </el-dropdown-item>
                                    <el-dropdown-item
                                        v-if="canGenerateInvoice(row) && !esAnulado(row)"
                                        command="invoice"
                                    >
                                        <i class="el-icon-document"></i>
                                        {{
                                            invoiceIsRisky(row)
                                                ? "Generar boleta ⚠ (sin entrega confirmada)"
                                                : "Generar boleta"
                                        }}
                                    </el-dropdown-item>
                                    <!-- Una sola entrada: el panel dice que corresponde
                                         emitir, que esta bloqueado y por que. -->
                                    <el-dropdown-item command="documents">
                                        <i class="el-icon-document"></i>
                                        Generar comprobante (nota de venta, boleta, factura)
                                    </el-dropdown-item>

                                    <!-- Lo que DESHACE algo, al final y separado de las
                                         acciones normales. Restaurar es la UNICA
                                         modificacion que admite un pedido anulado. -->
                                    <el-dropdown-item
                                        v-if="esAnulado(row)"
                                        command="restoreOrder"
                                        class="ord-menu-sep"
                                    >
                                        <i class="el-icon-refresh-left"></i>
                                        Restaurar pedido
                                    </el-dropdown-item>
                                    <!-- UNA sola entrada para anular. Eran dos seguidas
                                         («Anular envío» y «Anular pedido») y se leían como
                                         la misma. Si aplican las dos, pregunta cuál; si
                                         solo una, la nombra tal cual. -->
                                    <el-dropdown-item
                                        v-if="puedeAnularPedido(row) || (row.shipment && !esEntregado(row))"
                                        command="cancelAny"
                                        class="ord-menu-danger ord-menu-sep"
                                    >
                                        <i class="el-icon-close"></i>
                                        {{ textoAnular(row) }}
                                    </el-dropdown-item>
                                </el-dropdown-menu>
                            </el-dropdown>
                        </td>
                    </tr>
                </data-table>
            </div>
        </div>

        <!-- Envío del pedido: el detalle logístico vive DENTRO del pedido. -->
        <shipment-form
            :visible.sync="showShipmentDialog"
            :order-id="shipmentOrderId"
            :delivery-type="shipmentDeliveryType"
            @saved="onShipmentSaved"
        ></shipment-form>

        <!-- Pagos: el MISMO panel que usa Nota de Venta, apuntando al pedido
             o al envío segun donde viva el dinero. El componente ya es
             generico (se parametriza con `resource`), asi que no hay una
             segunda pantalla de pagos: hay una, con dos destinos. -->
        <record-payments
            v-if="showPaymentsDialog"
            :showDialog.sync="showPaymentsDialog"
            :recordId="paymentsRecordId"
            :resource="paymentsResource"
            :foreignKey="paymentsForeignKey"
            :fileType="paymentsFileType"
            :title="paymentsTitle"
            @updated="onPaymentsUpdated"
        ></record-payments>

        <!-- Alta manual: el pedido que llega por WhatsApp, telefono o mostrador
             y no lo crea ninguna integracion. -->
        <manual-order
            :key="manualOrderId || (manualCopyOf ? 'dup-' + manualCopyOf : 'nuevo')"
            :showDialog.sync="showManualDialog"
            :orderId="manualOrderId"
            :duplicarDe="manualCopyOf"
            @created="onManualCreated"
        ></manual-order>

        <!-- Solo el detalle: lo que lleva la caja, del catalogo o escrito a
             mano. Lo abre el chip de la columna Pedido. La `:key` fuerza una
             instancia nueva por pedido, que es lo que permite cargar en
             `created()` en vez de en un watcher. -->
        <order-detail
            v-if="showDetalleDialog"
            :key="'det-' + detalleOrderId"
            :showDialog.sync="showDetalleDialog"
            :orderId="detalleOrderId"
            @saved="onDetalleGuardado"
        ></order-detail>

        <!-- Política de envío (oficina de despacho y cuenta Shalom Pro). -->
        <store-shipping-settings
            :visible.sync="shippingSettingsVisible"
            reason="Configura desde qué oficina de Shalom despachas y conecta tu cuenta de Shalom Pro."
            @saved="refrescarTrasEnvio"
        ></store-shipping-settings>

        <!-- Guía de Shalom creada por API (plan con instancias). -->
        <sales-summary :showDialog.sync="showVentas" periodo-inicial="mes" @cargado="alCargarVentas"></sales-summary>
        <shalom-guide
            :showDialog.sync="showShalomDialog"
            :orderId="shalomOrderId"
            :shipmentId="shalomShipmentId"
            :shalom="shalomInfo"
            :packageCount="shalomBultos"
            :tracking="shalomTracking"
            @saved="refrescarTrasEnvio"
            @imprimir="u => { showShalomDialog = false; imprimirAqui(u, 'Guía de Shalom') }"
        ></shalom-guide>

        <print-dialog
            :visible.sync="impresion.visible"
            :url="impresion.url"
            :title="impresion.title"
        ></print-dialog>

        <!-- Guía de la agencia: el comprobante de que el paquete salió. -->
        <shipment-guide
            :showDialog.sync="showGuideDialog"
            :orderId="guideOrderId"
            :code="guideCode"
            @saved="refrescarTrasEnvio"
        ></shipment-guide>

        <!-- Con que se factura el pedido. Fase C: antes lo decidia solo el
             comprador en el checkout. -->
        <billing-type
            :showDialog.sync="showBillingDialog"
            :orderId="billingOrderId"
            :billing="billingData"
            @saved="refrescarTrasEnvio"
        ></billing-type>

        <!-- Novedades de Pedidos (2026-11): una vez por usuario, se guarda en su
             cuenta. Ver components/FeatureTour.vue. -->
        <feature-tour
            tour-key="pedidos-nota-venta-2026-11"
            :delay="2500"
            :steps="tourSteps"
        ></feature-tour>

        <!-- Nota de venta de un pedido con los productos escritos en el envío:
             se revisan líneas y precios antes de emitir. -->
        <nota-venta-revision
            :showDialog.sync="showNvRevision"
            :row="nvRevisionRow"
            @emitted="onNotaVentaEmitida"
        ></nota-venta-revision>

        <!-- Emitir boleta o factura. Es EL MISMO componente de Notas de Venta,
             reutilizado tal cual: lee todo de `/sale-notes/...` y postea a
             `/documents`. Por eso el pedido necesita su nota de venta primero. -->
        <sale-note-generate
            :show.sync="showCpeDialog"
            :recordId="cpeSaleNoteId"
            :showGenerate="true"
            :showClose="false"
            @hasGeneratedDocument="refrescarTrasEnvio"
        ></sale-note-generate>

        <!-- Panel de documentos del pedido (Fase F). Los chips de la columna son
             el vistazo; esto es el detalle, con las acciones y los motivos. -->
        <documents-panel
            :showDialog.sync="showDocsDialog"
            :row="docsRow"
            @emit-sale-note="emitirNotaVenta"
            @emit-document="emitirComprobante"
            @dispatch-guide="generarGuiaRemision"
            @print-label="printLabel"
            @fix-billing="corregirComprobante"
            @doc-options="abrirOpcionesDocumento"
            @upload-saga="uploadInvoice"
            @mark-external="markOneExternal"
        ></documents-panel>

        <!-- Detalle del pedido (paso 4). Aloja lo que la fila dejo de mostrar
             al pasar de diez columnas a seis, y delega cada accion en la
             pantalla que ya la hacia. -->
        <order-drawer
            :visible.sync="showDrawer"
            :row="drawerRow"
            @payments="clickPayments($event.id)"
            @emit-sale-note="emitirNotaVenta"
            @emit-document="emitirComprobante"
            @dispatch-guide="generarGuiaRemision"
            @print-label="printLabel"
            @fix-billing="corregirComprobante"
            @doc-options="abrirOpcionesDocumento"
            @upload-saga="uploadInvoice"
            @mark-external="markOneExternal"
            @shipment="openShipment"
            @upload-guide="subirGuia"
            @view-guide="openGuide"
            @restore-shipment="restaurarEnvio"
            @timeline="openTimeline"
            @edit="editarPedido($event.id)"
            @shipping-link="copyShippingLink"
            @tracking-link="copyTrackingLink"
            @restore-order="restaurarPedido"
        ></order-drawer>

        <!-- Verificar los cobros. Solo aparece si el tenant lo exige: con la
             regla apagada no hay nada que verificar y el boton seria ruido. -->
        <payment-verification
            :showDialog.sync="showVerifyDialog"
            :tipo="verifyTipo"
            :recordId="verifyRecordId"
            @changed="onVerificationChanged"
        ></payment-verification>

        <!-- Historial: estados del pedido + bitácora del envío + impresiones. -->
        <order-timeline
            :visible.sync="showTimelineDialog"
            :order-id="timelineOrderId"
        ></order-timeline>

        <el-dialog
            title="Stock en almacén"
            width="40%"
            :visible="showDialog"
            :close-on-click-modal="false"
            :close-on-press-escape="false"
            append-to-body
            :show-close="false"
        >
            <div class="form-body">
                <div class="row">
                    <div class="col-lg-12 col-md-12 table-responsive">
                        <table width="100%" class="table">
                            <thead>
                                <tr>
                                    <th>Producto</th>
                                    <th class="text-center">Almacén</th>
                                </tr>
                            </thead>
                            <tbody
                                v-for="(rowProduct,
                                indexProduct) in totalProduct"
                                :key="indexProduct"
                                width="100%"
                            >
                                <tr>
                                    <td>
                                        {{ record.items[indexProduct].name }}
                                    </td>
                                    <td>
                                        <el-select
                                            v-model="form[rowProduct]"
                                            placeholder="Almacenes"
                                        >
                                            <el-option
                                                v-if="
                                                    rowProduct === item.item_id
                                                "
                                                v-for="item in warehouses"
                                                :key="item.id"
                                                :label="
                                                    item.warehouse +
                                                        ' - ' +
                                                        'Stock -> ' +
                                                        Math.trunc(item.stock)
                                                "
                                                :value="item.id"
                                                :disabled="
                                                    optionDisable(
                                                        item.item_id,
                                                        item.stock
                                                    )
                                                "
                                            ></el-option>
                                        </el-select>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="form-actions text-end pt-2">
                <el-button class="second-buton" @click="close"
                    >Cerrar</el-button
                >
                <el-button type="primary" @click="save">Guardar</el-button>
            </div>
        </el-dialog>

        <options-form
            :showDialog.sync="showDialogOptions"
            :recordId="documentNewId"
            :statusDocument="statusDocument"
            :resource="resource_options"
        ></options-form>

        <document-form
            :order_id="order_id"
            :user="user"
            :document_types="document_types"
            ref="document_form"
        >
        </document-form>

        <sale-note-form
            :showDialog.sync="showDialogSaleNote"
            :orderId="order_id"
            :dataSaleNote="dataSaleNote"
        >
        </sale-note-form>

        <!-- ── El asomo del paquete ──────────────────────────────────────
             Una sola tarjeta para toda la tabla, no una por fila: pintar 20
             popovers ocultos es DOM que nadie mira.

             Se cuelga del <body> en `mounted`. Dentro de `.table-responsive`
             quedaria recortada por el overflow — es el mismo motivo por el
             que Envios la cuelga alli, y por el que el-dialog trae
             `append-to-body`. Vue la sigue gobernando: solo cambia el padre.
        -->
        <div
            ref="peekCard"
            class="ord-peek"
            :class="{ 'is-on': peek.on }"
            :style="{ left: peek.x + 'px', top: peek.y + 'px' }"
            role="tooltip"
        >
            <div class="ord-pk-h">
                <span class="ord-pk-h-t">Contenido del pedido</span>
                <span class="ord-pk-h-m">{{ peek.meta }}</span>
            </div>
            <ol class="ord-pk-l">
                <li v-for="(l, k) in peek.lineas" :key="k">
                    <img v-if="l.img" class="ord-pk-th" :src="l.img" alt="" @error="sinImagen" />
                    <span class="ord-pk-n">{{ l.nombre }}</span>
                    <span v-if="l.cant" class="ord-pk-c">&times;{{ entero(l.cant) }}</span>
                </li>
            </ol>
            <!-- El detalle de un encargo es texto que escribio el almacen: no
                 lleva precio, no reserva stock y no se puede facturar. -->
            <p v-if="peek.origen === 'envio'" class="ord-pk-f">
                Es el detalle del envío, no líneas de venta.
            </p>
        </div>
    </div>
</template>
<style>
/* Stepper de estado del pedido */
.ord-status-edit {
    width: 100%;
    margin-top: 2px;
}
/* Saldo del encargo logistico. Su dinero vive en el envio, asi que la celda
   de Total muestra el importe a cobrar y, debajo, lo que falta. En rojo solo
   cuando queda deuda: es la unica parte que pide accion. */
.ord-actions-btn {
    padding: 5px 9px;
}
.ord-actions-btn .ord-dots { display: block; color: #475569; }
/* Menu de la fila por grupos. El desplegable de Element cuelga del <body>:
   por eso estas reglas van sin ancestro de la tabla. */
.ord-menu .ord-menu-h {
    list-style: none;
    padding: 8px 16px 3px;
    font-size: 10.5px;
    font-weight: 700;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    color: #94a3b8;
    cursor: default;
}
.ord-menu .ord-menu-h:not(:first-child) {
    margin-top: 4px;
    border-top: 1px solid #eef2f6;
}
.ord-menu .ord-menu-sub {
    margin-left: 6px;
    font-size: 11px;
    color: #94a3b8;
    font-variant-numeric: tabular-nums;
}
/* Separador propio: el tema global (theme.css) le pone pointer-events:none
   a .el-dropdown-menu__item--divided y la opción dejaba de recibir clics
   («Anular envío» no hacía nada). Por eso aquí no se usa `divided`. */
.ord-menu .el-dropdown-menu__item.ord-menu-sep {
    margin-top: 6px;
    border-top: 1px solid #eef2f6;
}
.ord-menu .el-dropdown-menu__item--divided {
    pointer-events: auto;
}
.ord-menu .el-dropdown-menu__item.ord-menu-danger {
    color: #b91c1c;
}
.ord-menu .el-dropdown-menu__item.ord-menu-danger:hover,
.ord-menu .el-dropdown-menu__item.ord-menu-danger:focus {
    background: #fef2f2;
    color: #991b1b;
}
/* ── Columna "Documentos": los chips ─────────────────────────────────
   Cuatro siglas en una celda estrecha. El color dice el estado y el clic
   abre el panel (documents_panel.vue), donde ya caben el numero, la fecha,
   el motivo del bloqueo y la accion. Los tonos son los del resto de la tabla. */
.ord-doc-chips {
    display: inline-flex;
    gap: 4px;
    align-items: center;
    cursor: pointer;
    flex-wrap: wrap;
    justify-content: center;
}
.ord-doc-chip {
    display: inline-block;
    min-width: 26px;
    padding: 2px 6px;
    border-radius: 4px;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.02em;
    line-height: 1.5;
    border: 1px solid transparent;
}
/* Emitido y vigente. */
.ord-doc-chip.is-ok {
    background: #dcfce7;
    color: #166534;
}
/* En curso ante SUNAT: registrado o enviado, todavia sin respuesta. */
.ord-doc-chip.is-pend {
    background: #dbeafe;
    color: #1e40af;
}
/* Observado o por anular: hay algo que atender. */
.ord-doc-chip.is-warn {
    background: #fef3c7;
    color: #92400e;
}
/* Rechazado o anulado. */
.ord-doc-chip.is-err {
    background: #fee2e2;
    color: #b91c1c;
}
/* Se puede emitir ya: contorno, no relleno — no es un estado alcanzado. */
.ord-doc-chip.is-ready {
    background: #fff;
    color: #475569;
    border-color: #94a3b8;
    border-style: dashed;
}
/* Falta algo antes de poder emitirlo. Apagado a proposito. */
.ord-doc-chip.is-off {
    background: #f1f5f9;
    color: #94a3b8;
}
.ord-doc-flag {
    color: #b91c1c;
    font-size: 11px;
    margin-left: 2px;
}
/* Impreso. El punto es deliberadamente pequeno: la columna tiene que poder
   leerse de un vistazo en veinte filas, y un segundo chip por cada documento
   la doblaria de ancho. Contorno = emitido; contorno con punto = ya salio a
   la impresora. */
.ord-doc-chip {
    position: relative;
}
.ord-doc-chip.is-impreso {
    padding-right: 11px;
}
.ord-doc-dot {
    position: absolute;
    top: 3px;
    right: 3px;
    width: 4px;
    height: 4px;
    border-radius: 50%;
    background: currentColor;
}
.ord-doc-nada {
    color: #cbd5e1;
    font-weight: 700;
}
/* ══════════════════════════════════════════════════════════════════
   La fila: siete columnas, una pregunta cada una
   ══════════════════════════════════════════════════════════════════
   Que pedido es · quien lo hizo · si pago · en que etapa esta · como se
   entrega · que se imprimio · que puedo hacer.

   Eran seis y `Estado` cargaba con dos preguntas: la etapa del pedido Y
   todo el envio. Sale una columna nueva y entra otra —«Productos» deja
   de serlo, porque el contador cabe bajo el codigo— asi que el reparto
   crece en uno, no en dos.

   Porcentajes y no fijos: la tabla se reparte el espacio que haya en vez
   de exigir un minimo que en una laptop de 1366 no cabia. */
.orders th.ord-c-order { width: 19%; }
.orders th.ord-c-cli   { width: 18%; }
.orders th.ord-c-pay   { width: 13%; }
.orders th.ord-c-state { width: 16%; }
.orders th.ord-c-ship  { width: 17%; }
.orders th.ord-c-docs  { width: 9%;  }
.orders th.ord-c-act   { width: 8%;  }
/* Las opcionales no llevan ancho fijo: son muchas y de contenido dispar, asi
   que se reparten lo que sobra. El `%` de las principales deja de sumar 100
   cuando hay extras encendidas, que es justo cuando queremos scroll. */
.orders th.ord-c-x { width: auto; white-space: nowrap; }

/* ── Acciones, fija a la derecha ────────────────────────────────────────
   Con columnas opcionales encendidas la tabla se desplaza en horizontal y el
   menu de cada fila se iba fuera de la pantalla: habia que volver a arrastrar
   hasta el extremo para operar sobre el pedido que se acababa de leer.

   El fondo tiene que ser OPACO y repetir el de la fila en cada estado, o el
   contenido que pasa por debajo se transparenta sobre la celda. Por eso hay
   una regla por estado y no un solo `background: #fff`.

   El menu no se recorta contra el `overflow` del contenedor: Element UI monta
   el desplegable en `document.body` (`appendToBody` por defecto). Es lo que
   diferencia este caso del de Envios, que usa Bootstrap y necesito
   `strategy: 'fixed'` para lo mismo. */
.orders table th.ord-c-act,
.orders table td.ord-td-act {
    position: sticky;
    right: 0;
    background: #fff;
    /* La sombra hace de borde: dice que hay contenido por debajo sin pintar
       una linea dura cuando la tabla no esta desplazada. */
    box-shadow: -10px 0 12px -10px rgba(15, 23, 42, 0.28);
}
.orders table td.ord-td-act { z-index: 2; }
/* La cabecera va por encima de las celdas y del resto de cabeceras. */
.orders table th.ord-c-act {
    z-index: 4;
    background: #f8fafc;
}
.orders table tbody tr:hover > td.ord-td-act,
.orders tr.ord-peek-on > td.ord-td-act {
    background: #f8fafc;
}
/* ...salvo cuando la fila tiene color de estado. Esta regla gana por
   especificidad (0,4,4) a la de arriba (0,3,4): sin ella, apuntar a las
   acciones rompia la franja de color justo en la columna que se va a pulsar. */
.orders table tbody tr.ord-row-void > td.ord-td-act     { background: #fbcfca; }
.orders table tbody tr.ord-row-sent > td.ord-td-act     { background: #dce9fb; }
.orders table tbody tr.ord-row-review > td.ord-td-act   { background: #fdecd0; }
.orders table tbody tr.ord-row-done > td.ord-td-act     { background: #d8f0e2; }
/* En hover la columna pegada acompaña al resto de la fila: si se quedara con
   el tono en reposo, la franja de color se partiria justo en la columna que
   se va a pulsar. */
.orders table tbody tr.ord-row-void:hover > td.ord-td-act   { background: #f7bab3; }
.orders table tbody tr.ord-row-sent:hover > td.ord-td-act   { background: #c9dcf7; }
.orders table tbody tr.ord-row-review:hover > td.ord-td-act { background: #fbe0b3; }
.orders table tbody tr.ord-row-done:hover > td.ord-td-act   { background: #c3e8d4; }

/* Celdas opcionales: el dato manda, el relleno no. */
.ord-x-nada { color: #cbd5e1; }
.ord-x-tag {
    display: inline-block;
    padding: 1px 7px;
    border-radius: 999px;
    background: #f1f5f9;
    color: #475569;
    font-size: 11.5px;
    font-weight: 600;
    white-space: nowrap;
}
.ord-x-num { font-variant-numeric: tabular-nums; white-space: nowrap; }
.ord-x-debe { color: #b91c1c; font-weight: 700; }
.ord-x-ok { color: #15803d; }
.ord-x-fecha { white-space: nowrap; color: #475569; }
.ord-x-mono {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
    font-size: 11.5px;
}
.ord-x-aging {
    display: inline-block;
    min-width: 34px;
    padding: 1px 6px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    background: #f1f5f9;
    color: #64748b;
}

/* Densidad. La fila tenia 12px de padding vertical y celdas de cuatro
   renglones: en 1080px de alto entraban seis pedidos. */
.orders table tbody td {
    padding-top: 9px;
    padding-bottom: 9px;
    font-size: 12.5px;
    line-height: 1.4;
}

/* ── Pedido ─────────────────────────────────────────────────────── */
.ord-o-top {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
}
/* Ya no es un boton: abrir el pedido se hace desde «Ver», y solo desde ahi.
   Habia cuatro caminos al mismo cajon —el codigo, la caja, el popover de
   productos y «Ver»— y ninguno hacia nada que los otros no hicieran. */
.ord-o-id {
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    color: #0f172a;
    border: 0;
    background: transparent;
    padding: 0;
    font-size: inherit;
    font-family: inherit;
    cursor: pointer;
}
.ord-o-id:hover {
    color: #4338ca;
    text-decoration: underline;
}
/* Punto de canal: un dato de origen no merece una columna ni una
   etiqueta, pero si un color con su tooltip. */
.ord-o-canal {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    display: inline-block;
    flex: 0 0 auto;
}
.ord-o-ext {
    font-size: 10.5px;
    color: #94a3b8;
    font-variant-numeric: tabular-nums;
}
.ord-o-cli {
    color: #334155;
    margin-top: 1px;
    /* El nombre puede ser largo; se corta con puntos suspensivos en vez
       de ensanchar la columna. El completo esta en el tooltip. */
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
/* Documento y telefono: una linea, dos datos, separados por un punto.
   Ocupan un renglon mas por fila y es deliberado — el operador los pedia. */
.ord-o-meta {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
    color: #94a3b8;
    font-size: 11px;
    line-height: 1.35;
}
.ord-o-meta > span + span::before {
    content: "·";
    margin-right: 6px;
    color: #cbd5e1;
}
.ord-o-clave {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    margin-left: 6px;
    padding: 0 6px;
    border: 0;
    border-radius: 6px;
    background: #fef3c7;
    color: #92400e;
    font: 700 12px/1.6 inherit;
    letter-spacing: 0.5px;
    cursor: pointer;
}
.ord-o-clave:hover { background: #fde68a; }
.ord-o-ojo { display: inline-flex; }
.ord-o-tel {
    font-variant-numeric: tabular-nums;
}
.ord-o-nodoc {
    color: #b45309;
}
/* Quien recoge en nombre de una empresa. */
.ord-o-recoge {
    margin-top: 3px;
    font-size: 11px;
    color: #6d28d9;
    line-height: 1.35;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.ord-o-recoge-lbl {
    display: inline-block;
    margin-right: 4px;
    padding: 0 5px;
    border-radius: 3px;
    background: #ede9fe;
    font-size: 9.5px;
    font-weight: 700;
    letter-spacing: .03em;
    text-transform: uppercase;
}

.ord-o-edad {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    margin-top: 3px;
    padding: 1px 7px;
    border-radius: 999px;
    font-size: 10.5px;
    font-weight: 700;
    white-space: nowrap;
}
.ord-o-edad-dot {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    flex: none;
}
.ord-o-fecha {
    color: #94a3b8;
    font-size: 11px;
    font-variant-numeric: tabular-nums;
    margin-top: 1px;
}

/* ── Productos: el pedido como un paquete ───────────────── */
/* Mismo lenguaje que el chip de Envios: caja, cuenta y borde tenue. Alla
   esta en Blade y aca en Vue, asi que se comparte el aspecto y no el
   codigo; lo que NO se comparte es el posicionamiento, que alla son 170
   lineas a mano y aqui lo resuelve Popper. */
/* Es un `<span>`, no un `<button>`: su trabajo es MOSTRAR el contenido, y
   eso ya pasa al posarse en la fila. `default` y no `pointer` — un cursor
   de mano prometeria un clic que no lleva a ninguna parte. */
.ord-pk {
    margin-top: 3px;
    cursor: default;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    max-width: 100%;
    padding: 3px 8px 3px 4px;
    border: 1px solid #e2e8f0;
    border-radius: 999px;
    background: #f8fafc;
    color: #334155;
    font: inherit;
    font-size: 12px;
    font-weight: 600;
    line-height: 1.2;
    cursor: pointer;
    transition: background 0.14s ease-out, border-color 0.14s ease-out;
}
.ord-pk.is-vacio {
    color: #94a3b8;
    font-weight: 500;
}
.ord-pk-t {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    white-space: nowrap;
    padding-left: 4px;
}
.ord-pk-e {
    font-size: 12px;
    line-height: 1;
}
.ord-pk-ths {
    display: inline-flex;
    align-items: center;
    flex: 0 0 auto;
}
/* Superpuestas: tres miniaturas en fila harian crecer la columna, y la
   pila se lee igual de bien a este tamano. */
.ord-pk-ths img {
    width: 22px;
    height: 22px;
    border-radius: 50%;
    object-fit: cover;
    background: #fff;
    border: 1.5px solid #fff;
    box-shadow: 0 0 0 1px #e2e8f0;
}
.ord-pk-ths img + img {
    margin-left: -7px;
}
.ord-pk-mas {
    margin-left: -5px;
    width: 22px;
    height: 22px;
    border-radius: 50%;
    background: #e2e8f0;
    color: #475569;
    border: 1.5px solid #fff;
    font-size: 9.5px;
    font-weight: 800;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-variant-numeric: tabular-nums;
}

/* El asomo. Cabecera con tinte, lista numerada: al embalar se cuentan
   items, y un numero se sigue mejor que un punto. Es el mismo patron de
   `.sh-peek` en Envios. */
.ord-pk-h {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 10px;
    margin: -12px -12px 8px;
    padding: 8px 12px;
    background: #f1f5f9;
    border-bottom: 1px solid #e2e8f0;
}
.ord-pk-h-t {
    font-size: 10.5px;
    font-weight: 800;
    letter-spacing: 0.07em;
    text-transform: uppercase;
    color: #475569;
}
.ord-pk-h-m {
    font-size: 11px;
    font-weight: 700;
    color: #94a3b8;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}
.ord-pk-l {
    list-style: none;
    margin: 0;
    padding: 0;
    counter-reset: pk;
    max-height: 260px;
    overflow-y: auto;
}
.ord-pk-l li {
    counter-increment: pk;
    position: relative;
    display: flex;
    align-items: center;
    gap: 7px;
    padding-left: 22px;
    margin-bottom: 5px;
    font-size: 12.5px;
    line-height: 1.35;
    color: #1e293b;
}
.ord-pk-l li:last-child {
    margin-bottom: 0;
}
.ord-pk-l li::before {
    content: counter(pk);
    position: absolute;
    left: 0;
    top: 2px;
    width: 16px;
    height: 16px;
    border-radius: 50%;
    background: #e2e8f0;
    color: #475569;
    font-size: 9.5px;
    font-weight: 800;
    display: flex;
    align-items: center;
    justify-content: center;
}
.ord-pk-th {
    width: 26px;
    height: 26px;
    border-radius: 5px;
    object-fit: cover;
    flex: 0 0 auto;
    background: #f1f5f9;
}
.ord-pk-n {
    flex: 1;
    min-width: 0;
    overflow-wrap: anywhere;
}
.ord-pk-c {
    flex: 0 0 auto;
    font-weight: 800;
    color: #475569;
    font-variant-numeric: tabular-nums;
}
.ord-pk-f {
    margin: 8px 0 0;
    padding-top: 7px;
    border-top: 1px solid #eef2f7;
    font-size: 11px;
    color: #94a3b8;
    line-height: 1.4;
}

/* ── La tarjeta del asomo ───────────────────────────────────────
   Vive colgada del <body>. Esta hoja NO es `scoped` —justo por lo que se
   pinta fuera del componente: el cajon, los dialogos y ahora esto— y por eso
   reutiliza tal cual el `.ord-pk-*` de arriba. Si algun dia se le pone
   `scoped`, esta tarjeta se queda sin estilos y nadie sabra por que. */
.ord-peek {
    position: fixed;
    z-index: 2010;
    width: 320px;
    padding: 12px;
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    box-shadow: 0 20px 48px -16px rgba(15, 23, 42, 0.4);
    color: #1e293b;
    /* No captura el mouse: si lo hiciera, al pasar por encima la fila
       recibiria `mouseleave` y la tarjeta se cerraria sola. */
    pointer-events: none;
    opacity: 0;
    visibility: hidden;
    transform: translateX(-6px);
    transition: opacity 0.12s ease-out, transform 0.12s ease-out;
}
.ord-peek.is-on {
    opacity: 1;
    visibility: visible;
    transform: none;
}
/* La fila que se esta asomando se resalta: liga la tarjeta con su origen. */
.orders tr.ord-peek-on > td {
    background: #f8fafc;
}

/* Pedido anulado. Antes solo cambiaba el chip de estado y la fila seguia
   igual de viva que las demas: en un listado de veinte, el rojo de un chip
   pequeno se pierde y se sigue operando sobre un pedido que ya no existe.
   Se apaga la fila entera pero NO se oculta —hace falta consultarla— y el
   chip se queda a plena opacidad, que es lo que explica por que esta gris. */
/* Entregado: proceso terminado. A diferencia del anulado NO se apaga —una
   entrega es un exito, no un descarte— pero se marca el final con una linea
   verde a la izquierda y un fondo apenas teñido, para que en un listado se
   distinga de un vistazo lo que todavia espera trabajo. */
.orders tr.ord-row-done > td {
    background: #d8f0e2;
    color: #14532d;
}
.orders tr.ord-row-done > td:first-child {
    box-shadow: inset 4px 0 0 #1f7a4a;
}

/* Etapa del envio. */
.ord-sh-est.is-work    { color: #b45309; }
.ord-sh-est.is-transit { color: #1e40af; }
.ord-sh-est.is-wait    { color: #7c3aed; }
.ord-sh-est.is-done    { color: #15803d; font-weight: 600; }
.ord-sh-est.is-void    { color: #94a3b8; text-decoration: line-through; }
/* Cuando ademas se puede cambiar. La flecha es lo que lo dice: sin ella
   parece texto y nadie lo pulsa. */
.ord-sh-est.is-click { cursor: pointer; }
.ord-sh-est.is-click i { margin-left: 3px; font-size: 10px; opacity: .6; }
.ord-sh-est.is-click:hover { text-decoration: underline; }

/* Enviado: ya salio de la tienda. Azul, el mismo tono que el chip `is-ship`
   y que la etapa `is-transit` del envio: en esta pantalla el azul ya significa
   "en transito" y repetirlo en la fila no anade un idioma nuevo.
   No se apaga —el pedido sigue vivo— pero se distingue de lo que espera trabajo. */
.orders tr.ord-row-sent > td {
    background: #dce9fb;
    color: #1c3d66;
}
.orders tr.ord-row-sent > td:first-child {
    box-shadow: inset 4px 0 0 #2563a8;
}

/* Por confirmar: es donde HAY que trabajar —cargar el monto, el pago, el
   detalle— y por eso es el unico de los cuatro que llama la atencion.
   Ambar y no el gris del chip `is-pend`: ese gris es casi el del anulado, y
   confundir "hay que revisarlo" con "esta muerto" es justo lo que se quiere
   evitar al teclear un cobro. */
.orders tr.ord-row-review > td {
    background: #fdecd0;
    color: #6b4410;
}
.orders tr.ord-row-review > td:first-child {
    box-shadow: inset 4px 0 0 #b06f0c;
}

/* Anulado. Antes se apagaba la fila con `opacity: .55`, y eso dejaba el texto
   en 3.46:1 de contraste —por debajo del minimo AA— justo en la fila que hay
   que leer con mas cuidado antes de teclear nada. Ahora se marca con rojo
   claro en vez de atenuarse: se distingue igual y se lee. */
/* Tercer ajuste del tinte. Los cuatro tonos eran tan palidos —4% de
   desviacion sobre el blanco— que en pantalla se leian todos como «fila
   blanca» y no habia forma de distinguir un anulado de un entregado sin mirar
   el chip. Ahora rondan el 12%, que es lo que hace falta para que el color
   diga algo a un metro de la pantalla.
   Medido, no estimado: el texto queda entre 6.8:1 y 9:1 sobre su fondo (AA
   pide 4.5) incluso en hover, y cada franja lateral pasa de 3:1 sobre el suyo,
   que es el minimo para un elemento grafico. */
.orders tr.ord-row-void > td {
    background: #fbcfca;
    color: #7a2a22;
}
.orders tr.ord-row-void > td:first-child {
    box-shadow: inset 4px 0 0 #b02a1c;
}

/* ── Pedido recien guardado ──────────────────────────────────────────────
   Marca la fila que el operador acaba de tocar durante unos segundos, para que
   no tenga que buscarla entre las otras diecinueve despues de que la tabla se
   recargue.

   Va con MAS especificidad que los tonos por estado (`table tbody tr` frente a
   `tr` a secas) porque tiene que ganarles: un pedido anulado que se acaba de
   restaurar es exactamente el caso en que hace falta ver cual es. El ambar no
   colisiona con ninguno de los cinco tonos de estado (rojo, ambar palido, azul,
   verde, gris), y el pulso lo hace visible aunque la fila ya tuviera color.

   Dos pulsos y para: una animacion que no termina deja de ser un aviso y pasa a
   ser ruido en pantalla. */
.orders table tbody tr.ord-row-focus > td {
    background: #ffe9a8;
    color: #4a3a12;
    animation: ordFocusPulse 1.1s ease-out 2;
}
.orders table tbody tr.ord-row-focus > td:first-child {
    box-shadow: inset 4px 0 0 #9a6a05;
}
@keyframes ordFocusPulse {
    0%   { background: #ffd868; }
    100% { background: #ffe9a8; }
}

/* ── Hover de las filas con color de estado ──────────────────────────────
   Una fila con tono lleva `.row-tone`, y eso la saca del hover gris general
   (ver `erp-redesign.scss`): si no, apuntar a un pedido ANULADO lo dejaba
   blanco, que es exactamente lo contrario de lo que el rojo esta diciendo.

   Pero quitarle el hover sin mas tampoco vale: sin respuesta al pasar por
   encima la fila parece muerta y en una tabla de veinte se pierde cual se esta
   mirando. Asi que cada estado oscurece SU PROPIO tono. El color sigue
   significando lo mismo y el hover sigue confirmando donde esta el cursor:
   son dos preguntas distintas y ahora cada una tiene su respuesta.

   El anulado se oscurece igual que los demas —sigue siendo rojo, solo un poco
   mas— porque «se mantiene el rojo» no significa «no reacciona». */
.orders table tbody tr.ord-row-void:hover > td   { background: #f7bab3; }
.orders table tbody tr.ord-row-sent:hover > td   { background: #c9dcf7; }
.orders table tbody tr.ord-row-review:hover > td { background: #fbe0b3; }
.orders table tbody tr.ord-row-done:hover > td   { background: #c3e8d4; }
.orders table tbody tr.ord-row-focus:hover > td  { background: #ffdd80; }
/* El hover de la columna de acciones tiene su propia regla por estado; sin
   esta, pasar el mouse por encima borraba el resaltado justo en la celda que
   se va a pulsar. */
.orders table tbody tr.ord-row-focus > td.ord-td-act { background: #ffe9a8; }
.orders table tbody tr.ord-row-focus:hover > td.ord-td-act { background: #ffdd80; }

/* Aviso del boton de Envios. Un punto y no un numero: el detalle esta en el
   titulo y dentro del menu, y en la cabecera lo que hace falta es saber si hay
   algo que mirar, no cuanto. */
.ord-head-dot {
    display: inline-block;
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: #dc2626;
    margin-left: 5px;
    vertical-align: 3px;
}
.ord-head-badge {
    margin-left: 8px;
    font-size: 10.5px;
    font-weight: 700;
    padding: 1px 6px;
    border-radius: 999px;
    background: #f1f5f9;
    color: #475569;
}
.ord-head-badge.is-bad {
    background: #fee2e2;
    color: #b91c1c;
}

/* ── Envio: como y donde se entrega ─────────────────────────────── */
.ord-sh-l1 {
    display: flex;
    align-items: center;
    gap: 5px;
    flex-wrap: wrap;
}
/* El estado del traslado. Va en gris y en tercer renglon a proposito: la
   etapa del PEDIDO ya la dice su propia columna, y esta es la del paquete.
   Dos estados a la misma altura se leerian como uno contradiciendo al otro. */
.ord-sh-est {
    color: #64748b;
    font-size: 11px;
    margin-top: 2px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

/* ── Cobro ──────────────────────────────────────────────────────── */
.ord-p-total {
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    color: #0f172a;
    white-space: nowrap;
}
/* El importe como boton: sin marco ni relleno para que la columna se siga
   leyendo como una cifra y no como una barra de botones. El subrayado al
   posarse es lo que dice que se puede pulsar. */
.ord-p-btn {
    border: 0;
    background: none;
    padding: 0;
    font: inherit;
    color: inherit;
    cursor: pointer;
    text-align: right;
}
.ord-p-btn:hover { color: #4f46e5; text-decoration: underline; }
.ord-p-btn:focus-visible { outline: 2px solid #4f46e5; outline-offset: 2px; }

/* El chip conserva su color de estado: solo gana el cursor y un realce al
   posarse, para no convertir la columna en una fila de botones de colores. */
.ord-p-chip-btn {
    cursor: pointer;
    font: inherit;
    font-size: 10px;
    font-weight: 700;
    border: 0;
}
.ord-p-chip-btn:hover { filter: brightness(0.94); }
.ord-p-chip-btn:focus-visible { outline: 2px solid #4f46e5; outline-offset: 2px; }

/* La caja, cuando ademas se puede tocar. */
.ord-pk.is-editable { cursor: pointer; }
.ord-pk.is-editable:hover { color: #4f46e5; }
.ord-pk.is-editable:hover .ord-pk-t { text-decoration: underline; }
/* Estado economico del cobro. Los cuatro tonos siguen al dinero, no al
   estado comercial: un pedido puede estar «En preparacion» y sin cobrar. */
.ord-p-chip {
    display: inline-block;
    font-size: 10px;
    font-weight: 700;
    padding: 1px 7px;
    border-radius: 3px;
    margin-top: 2px;
    white-space: nowrap;
}
.ord-p-chip.is-pagado    { background: #dcfce7; color: #166534; }
.ord-p-chip.is-parcial   { background: #fef3c7; color: #92400e; }
.ord-p-chip.is-pendiente { background: #f1f5f9; color: #64748b; }
/* Un encargo al que nadie le cargo el importe. No es «pendiente»: no se sabe
   cuanto se debe, y decirlo seria inventarse una deuda. */
/* Marketplace: el dinero lo cobro el canal y no pasa por la tienda. Se
   distingue del «pagado» propio a proposito — no es lo mismo cobrar que
   confiar en que el canal cobro. */
.ord-p-chip.is-canal {
    background: #ede9fe;
    color: #5b21b6;
}
.ord-p-chip.is-canal_anulado {
    background: #fee2e2;
    color: #b91c1c;
}
.ord-p-chip.is-sin_monto {
    background: transparent;
    color: #94a3b8;
    border: 1px dashed #cbd5e1;
    font-weight: 600;
}
.ord-p-saldo {
    color: #b91c1c;
    font-size: 11px;
    font-variant-numeric: tabular-nums;
    font-weight: 600;
}
.ord-p-medio {
    color: #94a3b8;
    font-size: 11px;
    text-transform: capitalize;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
/* Marketplace: el dinero no paso por caja. Distinguirlo importa al cuadrar. */
.ord-p-medio.is-mp {
    display: inline-block;
    background: #fef3c7;
    color: #92400e;
    font-weight: 600;
    border-radius: 3px;
    padding: 0 6px;
    max-width: 100%;
}

/* ── Estado ─────────────────────────────────────────────────────── */
.ord-st {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 3px;
}
.ord-st-chip {
    display: inline-block;
    font-size: 10.5px;
    font-weight: 700;
    padding: 2px 8px;
    border-radius: 4px;
    border: 1px solid transparent;
    white-space: nowrap;
    max-width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
}
/* Los cinco estados comerciales. El color avanza con el flujo: gris al
   entrar, verde al cobrar, ambar mientras se trabaja, azul en camino. */
.ord-st-chip.is-pend    { background: #f1f5f9; color: #475569; }
.ord-st-chip.is-ok      { background: #dcfce7; color: #166534; }
.ord-st-chip.is-work    { background: #fef3c7; color: #92400e; }
.ord-st-chip.is-ship    { background: #dbeafe; color: #1e40af; }
.ord-st-chip.is-done    { background: #e0e7ff; color: #3730a3; }
.ord-st-chip.is-neutral { background: #f1f5f9; color: #64748b; }
.ord-st-chip.is-cancel  { background: #fee2e2; color: #b91c1c; }
/* Envio anulado y sin envio son cosas distintas: decir «sin envio» sobre
   un pedido cuyo envio se anulo seria falso. */
.ord-st-chip.is-void {
    background: #fff7ed;
    color: #9a3412;
    border-color: #fed7aa;
}
.ord-st-chip.is-none {
    background: transparent;
    color: #94a3b8;
    border: 1px dashed #cbd5e1;
    font-weight: 600;
}
.ord-st-ship {
    display: flex;
    align-items: center;
    gap: 5px;
    max-width: 100%;
}
/* Destino del envio. Se recorta: el ancho lo manda la columna, no el
   nombre de la agencia. El completo va en el tooltip. */
.ord-st-dest-w {
    display: flex;
    align-items: center;
    gap: 5px;
    min-width: 0;
    margin-top: 2px;
}
/* Los colores los pone el modelo por estilo en linea: son los mismos tres
   de Envios y tenerlos aqui repetidos es como acaban divergiendo. */
.ord-st-mod {
    flex: 0 0 auto;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 0.02em;
    padding: 1px 6px;
    border: 1px solid;
    border-radius: 999px;
    white-space: nowrap;
}
.ord-st-dest {
    color: #94a3b8;
    font-size: 11px;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.ord-st-warn {
    color: #b45309;
    font-size: 11px;
    flex: 0 0 auto;
}
.ord-ask-office {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    margin-top: 3px;
    padding: 2px 8px;
    font-size: 11px;
    font-weight: 600;
    color: #15803d;
    background: #f0fdf4;
    border: 1px solid #bbf7d0;
    border-radius: 999px;
    cursor: pointer;
}
.ord-ask-office:hover { background: #dcfce7; }

/* ── Prioridad y vencidos ────────────────────────────────────────── */
.ord-overdue {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    background: #fef2f2;
    border: 1px solid #fecaca;
    border-radius: 8px;
    padding: 9px 14px;
    margin-bottom: 10px;
    color: #991b1b;
    font-size: 13px;
}
.ord-overdue i {
    margin-right: 6px;
}
.ord-overdue-cta {
    border: 1px solid #fca5a5;
    background: #fff;
    color: #b91c1c;
    border-radius: 6px;
    font-size: 12px;
    font-weight: 600;
    padding: 4px 11px;
    cursor: pointer;
    white-space: nowrap;
}
.ord-overdue-cta:hover {
    background: #fee2e2;
}
.ord-prio {
    display: flex;
    align-items: center;
    gap: 7px;
    flex-wrap: wrap;
    margin-bottom: 12px;
}
.ord-prio-lbl {
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.05em;
    text-transform: uppercase;
    color: #94a3b8;
}
.ord-prio-btn {
    border: 1px solid #e2e8f0;
    background: #fff;
    color: #475569;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 600;
    padding: 4px 12px;
    cursor: pointer;
    white-space: nowrap;
}
.ord-prio-btn b {
    margin-left: 4px;
    font-variant-numeric: tabular-nums;
}
.ord-prio-btn:hover {
    border-color: #94a3b8;
}
.ord-prio-btn.is-warn { color: #92400e; border-color: #fde68a; background: #fffbeb; }
.ord-prio-btn.is-bad  { color: #b91c1c; border-color: #fecaca; background: #fef2f2; }
.ord-prio-btn.is-hold { color: #6d28d9; border-color: #ddd6fe; background: #f5f3ff; }
.ord-prio-btn.is-on {
    border-color: #4f46e5;
    background: #eef2ff;
    color: #4338ca;
}
.ord-prio-clear {
    border: 0;
    background: transparent;
    color: #64748b;
    font-size: 12px;
    cursor: pointer;
    text-decoration: underline;
}

.ord-counts-error {
    display: flex;
    align-items: center;
    gap: 8px;
    background: #fef2f2;
    border: 1px solid #fecaca;
    color: #b91c1c;
    border-radius: 10px;
    padding: 8px 12px;
    font-size: 13px;
    margin-bottom: 10px;
}
.ord-counts-retry {
    margin-left: auto;
    border: 1px solid #fecaca;
    background: #fff;
    color: #b91c1c;
    border-radius: 8px;
    padding: 3px 10px;
    font-size: 12px;
    cursor: pointer;
}
.ord-chip-more {
    border-style: dashed;
}
.ord-chip-more .el-icon-arrow-down {
    margin-left: 4px;
    font-size: 11px;
}
.ord-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-bottom: 14px;
}
.ord-chip {
    border: 1px solid #e2e8f0;
    background: #fff;
    border-radius: 999px;
    padding: 6px 16px;
    font-size: 13px;
    font-weight: 600;
    color: #475569;
    cursor: pointer;
    transition: all 0.15s;
}
.ord-chip:hover {
    border-color: #c7d2fe;
    color: #4f46e5;
}
.ord-chip.active {
    background: #4f46e5;
    border-color: #4f46e5;
    color: #fff;
}
.ord-chip-n {
    display: inline-block;
    min-width: 18px;
    text-align: center;
    background: rgba(0, 0, 0, 0.08);
    border-radius: 999px;
    padding: 0 6px;
    font-size: 11px;
    margin-left: 4px;
}
.ord-chip.active .ord-chip-n {
    background: rgba(255, 255, 255, 0.25);
}
/* ══════════════════════════════════════════════════════════════════
   Origen del pedido: dos botones y su desglose
   ══════════════════════════════════════════════════════════════════ */
/* Va ENCIMA de los chips de estado y se lee distinto a proposito: los chips
   son «en que punto esta el pedido» y esto es «de donde viene». Con la misma
   forma de pastilla, los once controles de la cabecera se volvian una sola
   mancha y no se sabia cual acotaba cual. */
.ord-franja {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px 14px;
    margin-bottom: 12px;
}
/* La linea que separa «de donde viene» de «en que punto esta». Sin ella los
   dos grupos de botones se leen como una sola tira de once filtros iguales. */
.ord-franja-sep {
    width: 1px;
    align-self: stretch;
    min-height: 26px;
    background: #e2e8f0;
}
/* Dentro de la franja los chips ya no ponen su propio margen ni se llevan el
   ancho entero: conviven con el segmentado a su izquierda. */
.ord-franja .ord-chips {
    margin-bottom: 0;
    flex: 1 1 auto;
    min-width: 0;
}
.ord-orig-grp {
    display: inline-flex;
    /* Segmentado, no tres botones sueltos: son excluyentes, y pegados se lee
       que elegir uno suelta el otro. */
    border: 1px solid #dbe2ea;
    border-radius: 9px;
    background: #f8fafc;
    padding: 3px;
    gap: 2px;
}
.ord-origb {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    border: 0;
    background: transparent;
    border-radius: 7px;
    padding: 6px 13px;
    font-size: 13px;
    font-weight: 600;
    color: #475569;
    cursor: pointer;
    transition: background 0.15s, color 0.15s;
}
.ord-origb > i {
    font-size: 12px;
    color: #94a3b8;
}
.ord-origb:hover {
    background: #eef2f7;
    color: #334155;
}
.ord-origb.active {
    background: #fff;
    color: #0f172a;
    box-shadow: 0 1px 2px rgba(15, 23, 42, 0.12);
}
.ord-origb.active > i {
    color: #4f46e5;
}
/* Un grupo sin pedidos no es un boton: pulsarlo solo vacia la tabla. Se deja
   visible —el cero es informacion— pero apagado. */
.ord-origb.vacio {
    opacity: 0.45;
    cursor: default;
}
.ord-origb.vacio:hover {
    background: transparent;
    color: #475569;
}
.ord-origb-n {
    min-width: 18px;
    text-align: center;
    background: #e8edf4;
    border-radius: 999px;
    padding: 1px 7px;
    font-size: 11px;
    font-weight: 700;
    color: #475569;
}
.ord-origb.active .ord-origb-n {
    background: #eef2ff;
    color: #4338ca;
}
/* Segundo nivel: mas discreto que el primero, porque es un detalle DENTRO de
   lo ya elegido. Si pesara lo mismo, los dos niveles competirian. */
.ord-orig-sub {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
    margin: -4px 0 12px;
}
.ord-orig-lbl {
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    color: #94a3b8;
    margin-right: 2px;
}
.ord-origc-x {
    border-style: solid;
    border-color: #e2e8f0;
    color: #94a3b8;
}
.ord-origc-x:hover {
    border-color: #fecaca;
    color: #dc2626;
}
.ord-origc {
    border: 1px dashed #d6dee8;
    background: #fff;
    border-radius: 999px;
    padding: 4px 11px;
    font-size: 12px;
    font-weight: 600;
    color: #64748b;
    cursor: pointer;
}
.ord-origc:hover {
    border-style: solid;
    border-color: #c7d2fe;
    color: #4f46e5;
}
.ord-origc.active {
    border-style: solid;
    background: #eef2ff;
    border-color: #c7d2fe;
    color: #3730a3;
}
.ord-origc-n {
    margin-left: 5px;
    font-size: 11px;
    color: #94a3b8;
}
.ord-origc.active .ord-origc-n {
    color: #6366f1;
}

/* ══════════════════════════════════════════════════════════════════
   Barra de filtros
   ══════════════════════════════════════════════════════════════════ */
.ord-bar {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    margin-bottom: 12px;
}
/* La busqueda se lleva el espacio sobrante: es el control que mas se usa
   y el unico donde el ancho cambia lo que se puede escribir. */
.ord-search {
    display: flex;
    align-items: center;
    gap: 6px;
    flex: 1 1 320px;
    min-width: 240px;
    border: 1px solid #dbe2ea;
    border-radius: 8px;
    background: #fff;
    padding: 0 6px 0 10px;
    height: 34px;
}
.ord-search:focus-within {
    border-color: #4f46e5;
    box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
}
.ord-search > i {
    color: #94a3b8;
    font-size: 14px;
    flex: 0 0 auto;
}
.ord-search input {
    flex: 1 1 auto;
    min-width: 0;
    border: 0;
    outline: 0;
    background: transparent;
    font-size: 13px;
    color: #1e293b;
    /* 16px es el minimo que evita que iOS haga zoom al enfocar. Por debajo
       de eso el navegador amplia la pagina y el operador se queda con la
       tabla descuadrada; por eso el tamaño solo baja en escritorio. */
    height: 100%;
}
.ord-search input::placeholder {
    color: #a8b2c1;
}
.ord-search-x {
    border: 0;
    background: transparent;
    color: #94a3b8;
    cursor: pointer;
    padding: 2px 4px;
    line-height: 1;
}
.ord-search-x:hover {
    color: #475569;
}
.ord-search-wait {
    font-size: 11.5px;
    color: #94a3b8;
    white-space: nowrap;
    padding: 0 4px;
}
.ord-fchips-n {
    font-size: 12.5px;
    color: #475569;
    margin-right: 2px;
}
.ord-fchips-n b {
    color: #0f172a;
}
.ord-search-go {
    border: 0;
    border-radius: 6px;
    background: #eef2ff;
    color: #4338ca;
    font-weight: 600;
    font-size: 12px;
    padding: 5px 12px;
    cursor: pointer;
    white-space: nowrap;
}
.ord-search-go:hover {
    background: #e0e7ff;
}
.ord-sort {
    display: flex;
    align-items: stretch;
    gap: 0;
    flex: 0 1 190px;
    min-width: 160px;
}
.ord-sort-sel {
    flex: 1 1 auto;
    min-width: 0;
}
.ord-sort-dir {
    border: 1px solid #dbe2ea;
    border-left: 0;
    border-radius: 0 8px 8px 0;
    background: #fff;
    color: #475569;
    cursor: pointer;
    padding: 0 9px;
    flex: 0 0 auto;
}
.ord-sort-dir:hover {
    color: #4f46e5;
    border-color: #4f46e5;
}
.ord-bar-more {
    border: 1px solid #dbe2ea;
    background: #fff;
    color: #475569;
    border-radius: 8px;
    font-size: 12.5px;
    font-weight: 600;
    padding: 7px 12px;
    cursor: pointer;
    white-space: nowrap;
    display: inline-flex;
    align-items: center;
    gap: 6px;
}
.ord-bar-more:hover {
    border-color: #4f46e5;
    color: #4f46e5;
}
.ord-bar-more.is-on {
    border-color: #4f46e5;
    color: #4338ca;
    background: #eef2ff;
}
/* Un filtro escondido que sigue activo es la forma mas facil de que alguien
   crea que faltan pedidos. El numero lo dice sin abrir el panel. */
/* ── Chips de lo que se esta filtrando ───────────────────────────── */
.ord-fchips {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
    margin: -4px 0 12px;
}
.ord-fchip {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    background: #eef2ff;
    color: #3730a3;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 600;
    padding: 3px 6px 3px 11px;
    max-width: 260px;
}
.ord-fchip button {
    border: 0;
    background: rgba(55, 48, 163, 0.12);
    color: #3730a3;
    border-radius: 50%;
    width: 16px;
    height: 16px;
    line-height: 15px;
    font-size: 13px;
    cursor: pointer;
    padding: 0;
    flex: 0 0 auto;
}
.ord-fchip button:hover {
    background: #3730a3;
    color: #fff;
}
.ord-fchips-clear {
    border: 0;
    background: transparent;
    color: #64748b;
    font-size: 11.5px;
    cursor: pointer;
    text-decoration: underline;
}

/* ── Cajon de filtros ────────────────────────────────────────────── */
.ord-fd {
    display: flex;
    flex-direction: column;
    height: 100%;
}
.ord-fd-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 15px 18px;
    border-bottom: 1px solid #e2e8f0;
    font-weight: 700;
    color: #0f172a;
    flex: 0 0 auto;
}
.ord-fd-x {
    border: 0;
    background: transparent;
    color: #64748b;
    font-size: 18px;
    cursor: pointer;
    line-height: 1;
}
.ord-fd-body {
    flex: 1 1 auto;
    overflow-y: auto;
    padding: 4px 18px 18px;
}
.ord-fd-sec {
    padding: 14px 0;
    border-bottom: 1px solid #eef2f7;
}
.ord-fd-sec:last-child {
    border-bottom: 0;
}
.ord-fd-sec h5 {
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    color: #94a3b8;
    margin: 0 0 8px;
}
.ord-fd-sec .el-select {
    width: 100% !important;
}
.ord-fd-lbl {
    display: block;
    font-size: 11px;
    color: #94a3b8;
    margin: 10px 0 4px;
}
.ord-fd-foot {
    flex: 0 0 auto;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 13px 18px;
    border-top: 1px solid #e2e8f0;
    background: #f8fafc;
}
.ord-fd-clear {
    border: 0;
    background: transparent;
    color: #475569;
    font-size: 12.5px;
    font-weight: 600;
    cursor: pointer;
    text-decoration: underline;
}
.ord-fd-clear:disabled {
    color: #cbd5e1;
    cursor: default;
    text-decoration: none;
}

.ord-bar-badge {
    background: #4338ca;
    color: #fff;
    border-radius: 999px;
    font-size: 10.5px;
    font-weight: 700;
    min-width: 16px;
    text-align: center;
    padding: 0 5px;
    line-height: 16px;
}

/* El DataTable trae su propio buscador: un boton «Mostrar filtros» y un
   desplegable donde hay que elegir la columna antes de escribir. Con la
   barra de arriba serian dos buscadores para lo mismo, y el de abajo es
   el peor de los dos. Se oculta SOLO en esta pantalla: el componente lo
   comparten muchos modulos y no se toca. */
.orders .filter-container .btn-filter-content,
.orders .filter-container .filter-content {
    display: none;
}

/* Cada control lleva su etiqueta: sin ella, cuatro desplegables seguidos no
   dicen qué filtran y la barra se lee como piezas sueltas. */

@media (max-width: 640px) {
}
/* KPIs */
.ord-kpis {
    display: grid;
    /* La quinta columna es `auto`: el boton ocupa lo que mide y los cuatro
       indicadores siguen repartiendose el resto. Con repeat(4,1fr) a secas
       caeria a una segunda fila el solo. */
    grid-template-columns: repeat(4, 1fr) auto;
    gap: 10px;
    margin-bottom: 14px;
    align-items: stretch;
}
.ord-kpis .ord-new-btn {
    align-self: stretch;
    padding-left: 18px;
    padding-right: 18px;
}
.ord-new-group { display: flex; flex-direction: column; gap: 6px; }
.ord-new-group .ord-new-btn { flex: 1; }
.ord-link-btn {
    border: 1px solid #99f6e4;
    border-radius: 6px;
    background: #f0fdfa;
    color: #0f766e;
    font-weight: 600;
    font-size: 12.5px;
    padding: 6px 14px;
    cursor: pointer;
    white-space: nowrap;
}
.ord-link-btn:hover { background: #ccfbf1; }
.ord-kpi {
    border: 1px solid #eef2f7;
    border-radius: 12px;
    padding: 12px 14px;
    background: #fff;
    box-shadow: 0 1px 2px rgba(0, 0, 0, 0.04);
}
.ord-kpi-label {
    font-size: 12px;
    color: #64748b;
    font-weight: 600;
}
.ord-kpi-val {
    font-size: 22px;
    font-weight: 700;
    color: #1e293b;
    margin-top: 2px;
}
.ord-kpi-warn .ord-kpi-val {
    color: #b45309;
}
.ord-kpi-ok .ord-kpi-val {
    color: #166534;
}
.ord-kpi-rev .ord-kpi-val {
    color: #4f46e5;
}
.ord-kpi-btn { text-align: left; font: inherit; cursor: pointer; transition: border-color .15s, box-shadow .15s; }
.ord-kpi-btn:hover { border-color: #c7d2fe; box-shadow: 0 2px 8px rgba(79, 70, 229, 0.12); }
.ord-kpi-ico { margin-left: 6px; color: #4f46e5; font-size: 12px; }
/* Barra de acciones masivas */
.ord-bulkbar {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    background: #eef2ff;
    border: 1px solid #c7d2fe;
    border-radius: 10px;
    padding: 8px 12px;
    margin-bottom: 12px;
}
.ord-bulk-count {
    font-weight: 700;
    color: #3730a3;
    margin-right: 6px;
}
/* Cabecera: lo que no se toca en cada consulta. */
.ord-head-actions {
    display: flex;
    align-items: center;
    gap: 8px;
}
.ord-head-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    border: 1px solid #e2e8f0;
    background: #fff;
    color: #475569;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 600;
    padding: 7px 13px;
    cursor: pointer;
    white-space: nowrap;
}
.ord-head-btn:hover {
    border-color: #94a3b8;
    color: #1e293b;
}

/* Fecha, en la barra. */
.ord-date {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
}
/* El icono hace que la pareja se lea como un filtro de fecha de un vistazo.
   Sin el, el desplegable dice «Todo el historico» y no parece de fechas. */
.ord-date-ico {
    color: #94a3b8;
    font-size: 14px;
}
.ord-date-sel { width: 152px; }
.ord-date-range { max-width: 235px; }
/* Aviso de que NO se esta mirando la fecha del pedido. */
.ord-date-kind {
    padding: 2px 8px;
    border-radius: 999px;
    background: #eef2ff;
    color: #4338ca;
    font-size: 11px;
    font-weight: 700;
    white-space: nowrap;
}

/* Panel de columnas: agrupado, porque diecinueve casillas seguidas no se
   leen. Los grupos responden a para que se enciende cada columna. */
.ord-cols-menu { padding: 0; }
.ord-cols-panel {
    display: grid;
    grid-template-columns: repeat(2, minmax(150px, 1fr));
    gap: 4px 18px;
    padding: 12px 14px 8px;
    max-height: 60vh;
    overflow-y: auto;
}
.ord-cols-grp h6 {
    margin: 6px 0 4px;
    font-size: 10.5px;
    font-weight: 700;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    color: #94a3b8;
}
.ord-cols-item {
    display: flex;
    align-items: center;
    gap: 7px;
    padding: 3px 0;
    font-size: 12.5px;
    font-weight: 500;
    color: #334155;
    cursor: pointer;
    margin: 0;
}
.ord-cols-item input { cursor: pointer; margin: 0; }
.ord-cols-item:hover { color: #4f46e5; }
.ord-cols-empty {
    margin-left: auto;
    padding: 0 6px;
    border-radius: 999px;
    background: #f1f5f9;
    color: #94a3b8;
    font-size: 10px;
    font-style: normal;
    font-weight: 600;
    white-space: nowrap;
}
.ord-cols-foot {
    display: flex;
    gap: 6px;
    border-top: 1px solid #eef2f7;
    padding: 8px 14px;
    background: #f8fafc;
}
.ord-cols-foot button {
    flex: 1;
    border: 1px solid #e2e8f0;
    background: #fff;
    color: #475569;
    border-radius: 6px;
    font-size: 11.5px;
    font-weight: 600;
    padding: 4px 8px;
    cursor: pointer;
    white-space: nowrap;
}
.ord-cols-foot button:hover { border-color: #4f46e5; color: #4f46e5; }

/* Columnas, pegado al borde derecho de la franja de prioridad. */
.ord-prio-cols {
    margin-left: auto;
}
.ord-cols-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    border: 1px solid #e2e8f0;
    background: #fff;
    color: #475569;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 600;
    padding: 4px 12px;
    cursor: pointer;
    white-space: nowrap;
}
.ord-cols-btn:hover {
    border-color: #94a3b8;
}

.ord-new-btn {
    border: 0;
    border-radius: 6px;
    background: #0f766e;
    color: #fff;
    font-weight: 600;
    font-size: 13px;
    padding: 8px 16px;
    cursor: pointer;
    white-space: nowrap;
}
.ord-new-btn:hover {
    background: #115e59;
}
.ord-bulk-btn {
    border: 1px solid #c7d2fe;
    background: #fff;
    color: #4f46e5;
    border-radius: 8px;
    padding: 5px 12px;
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;
}
.ord-bulk-btn:hover {
    background: #4f46e5;
    color: #fff;
}
.ord-bulk-btn.ghost {
    border-color: #e2e8f0;
    color: #64748b;
}
/* Vista móvil: tabla → tarjetas */
/* ══════════════════════════════════════════════════════════════════
   TABLETA — 768 a 1199 px
   ══════════════════════════════════════════════════════════════════
   Se ocultan las dos columnas que el operador consulta menos a menudo
   y que ya tienen su detalle a un clic. No se comprime nada: una tabla
   de seis columnas apretadas en 900 px se lee peor que una de cuatro.

   Productos sigue accesible desde el menu (el popover) y Docs desde el
   panel de documentos, asi que no se pierde el acceso, solo la columna. */
@media (min-width: 992px) and (max-width: 1199px) {
    .orders th.ord-c-docs,
    .orders td[data-label="Docs"],
    .orders th.ord-c-cli,
    .orders td[data-label="Cliente"] {
        display: none;
    }
    /* El cliente se va porque su nombre ya esta en el tooltip del pedido y
       en el cajon. Docs, porque el panel completo esta a un clic. Envio se
       queda: en una tableta de almacen es la pregunta del dia. */
    .orders th.ord-c-order { width: 30%; }
    .orders th.ord-c-pay   { width: 17%; }
    .orders th.ord-c-state { width: 21%; }
    .orders th.ord-c-ship  { width: 20%; }
    .orders th.ord-c-act   { width: 12%; }
}

/* ══════════════════════════════════════════════════════════════════
   MOVIL — menos de 768 px
   ══════════════════════════════════════════════════════════════════
   Aqui la tabla deja de ser una tabla. Antes se apilaba con la etiqueta
   de cada celda delante («Cliente: …», «Cobro: …»), que es el patron
   correcto para una tabla de tres columnas pero con diez producia diez
   renglones por pedido y en la pantalla entraba uno y medio.

   Ahora cada fila es una tarjeta maquetada con grid. Se reutiliza el
   MISMO markup —no hay una segunda plantilla que mantener en paralelo—
   y solo cambia la colocacion:

        [☐]  #001245                      S/ 170.00
             Juan Perez · 07 set 14:35    saldo S/ 20
             3 productos
        [Pago verificado] [Agencia · Pendiente]
        NV B GR                                  [⋮]

   Las etiquetas `data-label` se ocultan: en esta disposicion el
   contenido ya se explica solo y repetir «Cobro:» delante del importe
   solo gasta linea. */
/* Tarjetas hasta 991px: en una tableta vertical (768) el menú lateral deja
   ~480px y la tabla de escritorio se cortaba. */
/* ═══ Pedidos en el celular — ajustes del 2026-12-06 ═══════════════════ */
@media (max-width: 991px) {
    /* 1. La columna del pedido NO se aplasta: con `1fr` a secas el importe y
          su chip («S/ 3599.90 Pago pendiente») se quedaban con el ancho y la
          fecha salía letra por letra. El importe va en columna, a la derecha. */
    body .orders table tbody tr {
        grid-template-columns: auto minmax(0, 1fr) auto;
        grid-template-areas:
            "chk pedido cobro"
            "chk cli    act"
            "est est    est"
            "shp shp    shp"
            "doc doc    doc";
        cursor: pointer;
    }
    .orders td[data-label="Pedido"] .ord-o-top,
    .orders td[data-label="Pedido"] .ord-o-fecha { white-space: nowrap; }
    body .orders td[data-label="Cobro"] {
        display: flex; flex-direction: column; align-items: flex-end; gap: 3px;
        max-width: 42vw;
    }
    .orders td[data-label="Cobro"] .ord-p-total { white-space: nowrap; }
    .orders td[data-label="Cobro"] .ord-p-chip { white-space: nowrap; font-size: 10.5px; }
    .orders .ord-o-cli { white-space: normal; overflow-wrap: anywhere; }

    /* 2. «⋮» en la fila del estado, compacto: ya no gasta un renglón solo. */
    body .orders td[data-label="Acciones"] { margin-top: 6px; align-self: end; }
    .orders td[data-label="Acciones"] .ord-actions-btn { width: 36px; height: 32px; padding: 0; }

    /* 3. Indicadores en UNA fila compacta: la lista empieza antes. */
    body .orders .ord-kpis { grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 6px; margin-bottom: 10px; }
    .orders .ord-kpis .ord-kpi { padding: 8px 8px; min-height: 0; }
    .orders .ord-kpis .ord-kpi-label { font-size: 10.5px; line-height: 1.2; white-space: normal; }
    body .orders .ord-kpis .ord-kpi-val { font-size: 15px; white-space: nowrap; }
    body .orders .ord-kpis .ord-new-group { grid-column: 1 / -1; }

    /* 6. Los estados («Todos», «Nuevos», «Por preparar»…): uno de ellos se
          partía en dos líneas y la fila entera se estiraba a 68 px. */
    body .orders .ord-chips { align-items: center; }
    body .orders .ord-chip { white-space: nowrap; align-self: center; }
}

/* 4. El menú «⋮» en el celular es una hoja desde abajo: abierto hacia arriba
      se cortaba y «Ver / editar pedido», la opción más usada, quedaba fuera. */
@media (max-width: 767px) {
    .el-dropdown-menu.ord-menu {
        position: fixed !important;
        left: 0 !important; right: 0 !important; top: auto !important; bottom: 0 !important;
        max-height: 78vh; overflow-y: auto;
        margin: 0 !important; border-radius: 16px 16px 0 0;
        padding: 8px 0 calc(10px + env(safe-area-inset-bottom, 0px));
        box-shadow: 0 -10px 30px rgba(15, 23, 42, .25);
    }
    .el-dropdown-menu.ord-menu .popper__arrow { display: none !important; }
    .el-dropdown-menu.ord-menu .el-dropdown-menu__item { line-height: 1.35; padding: 10px 18px; }

    /* 5. El botón de WhatsApp de soporte (ws-flotante) pasa a la izquierda y
          más chico: a la derecha tapaba el «⋮» de las tarjetas. */
    body .ws-flotante { left: 12px !important; right: auto !important; transform: scale(.8); transform-origin: bottom left; }
}

@media (max-width: 991px) {
    /* ── Movil: caben trece chips, dos barras de filtros, el semaforo y los
       indicadores ANTES del primer pedido. En una pantalla de 640px eso son
       varias pasadas de dedo para llegar a lo unico que se venia a ver.
       Nada se quita: lo que se apilaba en siete filas ahora se recorre de
       lado, que es como se navegan las pestanas en un movil. ── */

    /* Los dos botones de origen ocupan el ancho entero y se reparten a
       medias: en el movil son el primer control de la pantalla y el pulgar
       llega a los dos sin apuntar. El desglose de canales sigue debajo, en
       una fila que se arrastra como los chips. */
    .orders .ord-franja {
        gap: 8px;
    }
    /* La linea divisoria no aporta nada cuando los dos bloques se apilan:
       en vertical la separacion ya la da el salto de fila. */
    .orders .ord-franja-sep {
        display: none;
    }
    .orders .ord-orig-grp {
        display: flex;
        width: 100%;
    }
    .orders .ord-origb {
        flex: 1 1 0;
        justify-content: center;
        padding: 8px 6px;
        font-size: 12.5px;
    }
    .orders .ord-origb > i {
        display: none;
    }
    .orders .ord-orig-sub {
        flex-wrap: nowrap;
        overflow-x: auto;
        scrollbar-width: none;
        width: 100%;
        padding: 2px;
    }
    .orders .ord-orig-sub::-webkit-scrollbar { display: none; }
    .orders .ord-origc {
        flex: 0 0 auto;
    }

    /* Los chips en UNA fila que se arrastra. Trece elementos envueltos
       ocupaban siete renglones; asi ocupan uno. */
    .orders .ord-chips {
        flex-wrap: nowrap;
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
        scrollbar-width: none;
        margin-left: -2px;
        padding: 2px;
    }
    .orders .ord-chips::-webkit-scrollbar { display: none; }
    .orders .ord-chip {
        flex: 0 0 auto;
        /* Mas estrechos: en una fila que se arrastra, cuantos se vean de
           entrada decide si el operador sabe que hay mas a la derecha. */
        padding: 5px 11px;
        font-size: 12.5px;
    }

    /* El calendario solo cuando se ha pedido «Personalizado». Con un rango
       rapido puesto no decide nada y se come una fila entera. */
    .orders .ord-date-range.is-libre { display: none !important; }
    .orders .ord-date { width: 100%; }
    .orders .ord-date-sel { flex: 1 1 auto; width: auto; }
    .orders .ord-date-range { width: 100% !important; max-width: none; }

    /* La franja de prioridad, tambien de lado. */
    .orders .ord-prio {
        flex-wrap: nowrap;
        overflow-x: auto;
        scrollbar-width: none;
    }
    .orders .ord-prio::-webkit-scrollbar { display: none; }
    .orders .ord-prio-btn,
    .orders .ord-prio-lbl,
    .orders .ord-prio-cols { flex: 0 0 auto; }
    /* `margin-left:auto` empujaria «Columnas» fuera del alcance del dedo en
       una fila que ya se desplaza. */
    .orders .ord-prio-cols { margin-left: 0; }

    /* El panel de columnas cabe en una sola lista. */
    .ord-cols-panel { grid-template-columns: 1fr; max-height: 50vh; }
    .ord-cols-foot { flex-wrap: wrap; }

    /* Menos aire entre bloques: son seis seguidos. */
    .orders .ord-chips,
    .orders .ord-bar,
    .orders .ord-prio { margin-bottom: 8px; }

    /* El aviso de vencidos en una linea, no en tres. */
    .orders .ord-overdue {
        flex-wrap: nowrap;
        gap: 8px;
        padding: 7px 10px;
        font-size: 12px;
    }
    .orders .ord-overdue-cta { flex: 0 0 auto; white-space: nowrap; }

    .orders .ord-kpis {
        grid-template-columns: repeat(2, 1fr);
    }
    /* Dos indicadores por fila y el boton cruzando las dos columnas: en una
       celda `auto` de un grid de 2 quedaria un boton de medio ancho. */
    .orders .ord-kpis .ord-new-btn {
        grid-column: 1 / -1;
        padding-top: 10px;
        padding-bottom: 10px;
    }
    .orders .ord-kpis .ord-new-group { grid-column: 1 / -1; flex-direction: row; }
    .orders .ord-kpis .ord-new-group > * { flex: 1; }
    /* La cabecera es estrecha: los dos botones se reparten la linea. */
    .ord-head-actions {
        width: 100%;
        margin-top: 8px;
    }
    .ord-head-actions .el-dropdown,
    .ord-head-actions .ord-head-btn {
        flex: 1 1 0;
    }
    .ord-head-actions .ord-head-btn {
        width: 100%;
        justify-content: center;
    }
    /* 16px es el umbral por debajo del cual Safari amplia la pagina al
       enfocar un campo. Con 13px el operador acaba con la tabla
       descuadrada y teniendo que alejar a mano en cada busqueda. */
    .ord-search input {
        font-size: 16px;
    }
    .ord-search {
        flex: 1 1 100%;
        height: 38px;
    }
    /* Los dos desplegables se reparten la linea siguiente. */
    .ord-sort,
    .ord-bar-more {
        flex: 1 1 calc(50% - 4px);
        justify-content: center;
        text-align: center;
    }
    .orders table thead {
        display: none;
    }
    /* En la tarjeta cada celda tiene su sitio asignado por `grid-area`. Las
       opcionales no lo tienen, asi que se ocultan en lugar de amontonarse al
       final: en un movil la tarjeta ya dice lo que hace falta, y las extras
       son para analizar en pantalla grande.
       El sticky tampoco aplica —no hay scroll horizontal— y dejarlo puesto
       sacaria el menu de la tarjeta. */
    .orders table tbody td[data-label="Canal"],
    .orders table tbody td[data-label="Tienda"],
    .orders table tbody td[data-label="Vendedor"],
    .orders table tbody td[data-label="Motorizado"],
    .orders table tbody td[data-label="Pagado"],
    .orders table tbody td[data-label="Saldo"],
    .orders table tbody td[data-label="Método"],
    .orders table tbody td[data-label="F. pago"],
    .orders table tbody td[data-label="Entrega"],
    .orders table tbody td[data-label="Destino"],
    .orders table tbody td[data-label="Agencia"],
    .orders table tbody td[data-label="Tracking"],
    .orders table tbody td[data-label="Prioridad"],
    .orders table tbody td[data-label="Antigüedad"],
    .orders table tbody td[data-label="F. despacho"],
    .orders table tbody td[data-label="F. entrega"] {
        display: none;
    }
    .orders table td.ord-td-act {
        position: static;
        box-shadow: none;
    }
    .orders table tbody tr {
        display: grid;
        grid-template-columns: auto 1fr auto;
        grid-template-areas:
            "chk pedido cobro"
            "chk cli    cobro"
            "est est    est"
            "shp shp    shp"
            "doc doc    act";
        column-gap: 8px;
        row-gap: 2px;
        align-items: start;
        border: 1px solid #e7ebf1;
        border-radius: 12px;
        margin-bottom: 9px;
        padding: 10px 12px;
        box-shadow: 0 1px 2px rgba(15, 23, 42, 0.05);
        background: #fff;
    }
    /* ── El color de estado, en tarjeta ──────────────────────────────
       En escritorio el fondo va en las `td` porque ahi cada celda tiene el
       suyo. En tarjeta no: la `tr` es la que lleva fondo blanco y borde, y
       tintar las celdas una a una deja el color a parches sobre ese blanco.
       Asi que aqui se tinta la tarjeta y la franja pasa a ser su borde
       izquierdo. La opacidad del anulado NO se toca: sigue apagandose. */
    .orders table tbody tr.ord-row-void > td,
    .orders table tbody tr.ord-row-done > td,
    .orders table tbody tr.ord-row-sent > td,
    .orders table tbody tr.ord-row-review > td {
        background: transparent;
        box-shadow: none;
    }
    .orders table tbody tr.ord-row-review { background: #fdecd0; border-left: 5px solid #b06f0c; }
    .orders table tbody tr.ord-row-sent   { background: #dce9fb; border-left: 5px solid #2563a8; }
    .orders table tbody tr.ord-row-done   { background: #d8f0e2; border-left: 5px solid #1f7a4a; }
    .orders table tbody tr.ord-row-void   { background: #fbcfca; border-left: 5px solid #b02a1c; }
    /* En movil la tarjeta es el TR y los TD van sin fondo: el resaltado tiene
       que ir aqui o no se veria nada. */
    .orders table tbody tr.ord-row-focus  { background: #ffe9a8; border-left: 5px solid #9a6a05; }

    .orders table tbody td {
        border: none !important;
        padding: 0;
        text-align: left;
    }
    /* El relleno de escritorio (9px arriba y abajo) le ganaba a la regla de
       arriba y se colaba en las 7 celdas: ~120px de aire por tarjeta. */
    .orders table tbody tr > td { padding-top: 0 !important; padding-bottom: 0 !important; }
    .orders table tbody tr { row-gap: 0; padding: 10px 12px 8px; }
    /* Sin documentos, el guion no merece su renglón. */
    .orders td[data-label="Docs"] .ord-doc-nada { display: none; }
    .orders .ord-pk { margin-top: 3px; }
    /* Celular y clave de recojo en la misma línea. */
    .orders .ord-o-tel { display: flex; align-items: center; flex-wrap: wrap; gap: 4px 6px; }
    .orders .ord-o-tel .ord-o-clave { margin-left: 0; }
    /* El contenido se explica solo en esta disposicion. */
    .orders table tbody td::before {
        content: none;
    }

    .orders table tbody td:first-child { grid-area: chk; padding-top: 2px; }
    .orders td[data-label="Pedido"]    { grid-area: pedido; min-width: 0; }
    .orders td[data-label="Cliente"]   { grid-area: cli; min-width: 0; }
    .orders td[data-label="Cobro"]     { grid-area: cobro; text-align: right; }
    .orders td[data-label="Estado"]    { grid-area: est; margin-top: 8px; }
    .orders td[data-label="Envío"]     { grid-area: shp; margin-top: 6px; }
    .orders td[data-label="Docs"]      { grid-area: doc; margin-top: 6px; align-self: center; }
    .orders td[data-label="Acciones"] { grid-area: act; margin-top: 6px; text-align: right; align-self: center; }

    /* En la tarjeta el envio se lee en una sola linea: modalidad, destino y
       estado seguidos. En columna gastaria tres renglones para tres datos
       cortos. */
    .orders td[data-label="Envío"] {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
    }
    .orders td[data-label="Envío"] .ord-sh-l1 { display: contents; }
    .orders td[data-label="Envío"] .ord-st-dest { max-width: 55%; }

    /* En la tarjeta, el estado y su «Cambiar» caben en la misma linea. */
    .orders td[data-label="Estado"] .ord-st {
        flex-direction: row;
        align-items: center;
        flex-wrap: wrap;
        gap: 5px;
    }
    /* «Cambiar» pasa a la derecha del todo para no partir la linea. */
    .orders .ord-status-editbar {
        margin-top: 0;
        margin-left: auto;
    }
    /* El nombre y el producto se recortan; el ancho lo manda la tarjeta,
       no el texto. Sin esto una direccion larga desborda la pantalla. */
    .orders .ord-o-cli,
    .orders .ord-p-medio {
        max-width: 100%;
    }

    /* El detalle a pantalla completa: 480px en un telefono deja una franja
       de fondo inutil a un lado. El `!important` es necesario porque
       el-drawer fija el ancho en linea, y una regla de hoja de estilos con
       !important si gana a un style inline sin el. Va en el bloque NO
       scoped del padre: el cajon se pinta fuera del ambito del componente. */
    .od-drawer,
    .ord-fdrawer {
        width: 100% !important;
    }

    /* El ancho lo fija Element UI en linea, asi que solo un max-width
       puede encogerlo por debajo de los 320 px que pide. */
    .ord-pk-pop {
        max-width: calc(100vw - 24px) !important;
    }
}
.ord-status-editbar {
    display: flex;
    align-items: center;
    gap: 4px;
    margin-top: 4px;
}
.ord-saga-status {
    display: block;
    color: #64748b;
    font-size: 11px;
    margin-top: 5px;
}
.ord-lock-btn {
    border: 1px solid #e2e8f0;
    background: #fff;
    color: #64748b;
    border-radius: 6px;
    font-size: 11.5px;
    font-weight: 600;
    padding: 3px 8px;
    cursor: pointer;
    transition: all 0.15s;
}
.ord-lock-btn:hover {
    border-color: #4f46e5;
    color: #4f46e5;
}
.ord-lock-btn i {
    margin-right: 3px;
}
.ord-lock-btn.cancel {
    color: #b91c1c;
}
.ord-lock-btn.cancel i {
    margin-right: 0;
}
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
</style>
<script>
import DataTable from "../../../components/DataTable.vue";
import queryString from "query-string";
import OptionsForm from "../pos/partials/options.vue";
import DocumentForm from "./partials/document_form.vue";
import SaleNoteForm from "./partials/sale_note_form.vue";
import ShipmentForm from "./partials/shipment_form.vue";
import OrderTimeline from "./partials/order_timeline.vue";
import RecordPayments from "../partials/record_payments.vue";
import ManualOrder from "./partials/manual_order.vue";
import OrderDetail from "./partials/order_detail.vue";
import ShipmentGuide from "./partials/shipment_guide.vue";
import ShalomGuide from "./partials/shalom_guide.vue";
import SalesSummary from "./partials/sales_summary.vue";
import PrintDialog from "./partials/print_dialog.vue";
import StoreShippingSettings from "../../../components/StoreShippingSettings.vue";
import BillingType from "./partials/billing_type.vue";
import NotaVentaRevision from "./partials/nota_venta_revision.vue";
import FeatureTour from "../../../components/FeatureTour.vue";
import SaleNoteGenerate from "../sale_notes/partials/option_documents.vue";
import DocumentsPanel from "./partials/documents_panel.vue";
import OrderDrawer from "./partials/order_drawer.vue";
import PaymentVerification from "./partials/payment_verification.vue";

export default {
    props: {
        user: { type: Object, default: null },
        /** ¿El tenant tiene el módulo de Envíos? Decide si hay configuración. */
        shipping: { type: Boolean, default: false },
        /** ¿El tenant exige verificar los cobros? Decide si se ofrece la acción. */
        verification: { type: Boolean, default: false },
        /**
         * Los dos avisos que vivían en el menú lateral: paquetes sin guía y
         * lotes de impresión abiertos.
         *
         * Al retirarse «Registro de Envíos» del menú se habrían perdido, y son
         * señal real: un paquete sin guía es uno que la agencia ya tiene y del
         * que no se puede dar razón al cliente.
         */
        shipAlerts: { type: Object, default: () => ({ sin_guia: 0, lotes: 0, shalom_sin_entregar: 0 }) },
    },

    components: {
        SalesSummary,
        ShipmentGuide,
        ShalomGuide,
        PrintDialog,
        StoreShippingSettings,
        BillingType,
        NotaVentaRevision,
        FeatureTour,
        SaleNoteGenerate,
        DocumentsPanel,
        OrderDrawer,
        PaymentVerification,
        ManualOrder,
        OrderDetail,
        DataTable,
        OptionsForm,
        DocumentForm,
        SaleNoteForm,
        ShipmentForm,
        OrderTimeline,
        RecordPayments,
    },
    data() {
        return {
            showDialog: false,
            showImportDialog: false,
            showImageDetail: false,
            resource: "orders",
            recordId: null,
            options: [],
            // Id del pedido cuyo estado está desbloqueado para editar (candado).
            editingStatusId: null,
            // Estado del pedido antes de tocar el desplegable, para devolverlo
            // si el servidor rechaza el cambio.
            estadoPrevio: null,
            // Chips de filtro rápido (estilo Saga).
            mpFilter: "all",
            // Evita mezclar la cola de facturacion de Saga con pedidos propios.
            orderSource: "all",
            // Segundo nivel: el canal concreto dentro del grupo elegido. Es el
            // filtro `channel_id` que el backend ya aceptaba y que no tenia
            // ningun control en pantalla.
            channelFilter: null,
            // { all, system, external, channels: [...] } — ver
            // `OrderController::sourceCounts`.
            sourceCounts: {},
            // Rango que se usa para seleccionar el lote de pedidos a facturar.
            invoiceDateRange: [],
            chipCounts: {},
            countsError: null,
            stats: {},
            selectedIds: [],
            currentRecords: [],

            // ── Volver a poner el ojo sobre el pedido que se acaba de tocar ──
            //
            // `enfoque.id` es el pedido que hay que encontrar en cuanto la
            // tabla vuelva del servidor; `resaltadoId` es el que se esta
            // pintando ahora mismo. Son dos cosas distintas: entre guardar y
            // encontrar puede haber un salto de pagina de por medio.
            //
            // `intentos` corta el bucle: si tras saltar a la pagina que dijo el
            // servidor el pedido sigue sin aparecer, se avisa y se deja de
            // buscar en vez de recargar sin fin.
            enfoque: { id: null, intentos: 0 },
            resaltadoId: null,
            resaltadoTimer: null,
            // Envío del pedido (pestaña logística unificada).
            showShipmentDialog: false,
            shipmentOrderId: null,
            // Modalidad con la que se abre el formulario de envio cuando viene
            // encadenado desde el alta manual. null = que decida el formulario.
            shipmentDeliveryType: null,
            // Historial unificado (comercial + logístico).
            showTimelineDialog: false,
            timelineOrderId: null,
            // Chips = preguntas de trabajo, en el orden del flujo real:
            // confirmar → preparar → imprimir → embalar → despachar → tránsito
            // → entregar. Los tres últimos son de control, no de cola.
            // `diario: true` = se queda arriba, a la vista. El resto entra en
            // «Mas estados». Eran TRECE botones en fila, cada uno con su
            // contador: para encontrar uno habia que leerlos todos, y los que
            // de verdad se pulsan cada dia son cuatro.
            orderChips: [
                { key: "all", label: "Todos", diario: true },
                // «Nuevos» es el buzon de entrada: el cliente acaba de
                // registrar su envio y nadie lo ha revisado. Es la misma
                // pestaña que abre por defecto el panel de Envios, y no tenia
                // equivalente aqui: «Por confirmar» suena parecido pero filtra
                // por el PAGO sin verificar, que es otra cosa.
                { key: "nuevos", label: "Nuevos", diario: true },
                { key: "por_confirmar", label: "Por confirmar" },
                { key: "por_preparar", label: "Por preparar", diario: true },
                { key: "por_imprimir", label: "Por imprimir" },
                { key: "por_embalar", label: "Por embalar" },
                { key: "por_despachar", label: "Por despachar" },
                { key: "en_transito", label: "En tránsito" },
                { key: "listos_recojo", label: "Listos para recojo" },
                { key: "en_espera", label: "En espera / postergados" },
                { key: "entregados", label: "Entregados" },
                { key: "anulados", label: "Anulados" },
                { key: "sin_envio", label: "Sin envío" },
                { key: "no_invoice", label: "Falta emitir", diario: true },
            ],
            // Filtros logísticos de la barra superior.
            deliveryTypeFilter: "",
            agingFilter: "",
            // Periodo y fecha a considerar. Existían en el backend (`range` y
            // `date_type`) desde el primer commit, pero ninguna pantalla los
            // ofrecía: por eso Pedidos no filtraba como Registro de Envíos.
            dateRange: "",
            dateType: "order",
            rangeOptions: [
                { value: "", label: "Todo el histórico" },
                { value: "hoy", label: "Hoy" },
                { value: "ayer", label: "Ayer" },
                { value: "7dias", label: "Últimos 7 días" },
                { value: "30dias", label: "Últimos 30 días" },
                { value: "mes", label: "Este mes" },
                { value: "mes_pasado", label: "Mes pasado" },
                { value: "custom", label: "Personalizado…" },
            ],
            // Deben coincidir con OrderController::DATE_FIELDS.
            dateTypeOptions: [
                { value: "order", label: "Fecha del pedido" },
                { value: "paid", label: "Fecha de pago" },
                { value: "prepared", label: "Fecha de preparación" },
                { value: "printed", label: "Fecha de impresión" },
                { value: "dispatched", label: "Fecha de despacho" },
                { value: "delivered", label: "Fecha de entrega" },
                { value: "pickup", label: "Fecha de recojo" },
            ],
            deliveryTypeOptions: [
                { value: "", label: "Toda modalidad" },
                { value: "domicilio", label: "Lima / Callao" },
                { value: "agencia", label: "Provincia" },
                { value: "tienda", label: "Recojo en tienda" },
            ],
            agingOptions: [
                { value: "", label: "Cualquier antigüedad" },
                { value: "urgentes", label: "Urgentes" },
                { value: "vencidos", label: "Vencidos" },
                { value: "espera", label: "En espera o postergados" },
            ],
            // Ruta lineal del pedido para el stepper (Cancelado=5 va aparte).
            statusSteps: [
                { id: 1, label: "Pendiente" },
                { id: 2, label: "Pago verificado" },
                { id: 3, label: "En preparación" },
                { id: 4, label: "Despachado" },
                { id: 6, label: "Entregado" },
            ],
            warehouses: [],
            estableciment_id: "",
            totalProduct: [], // items_id
            form: [],
            record: "", // record orders
            stocks: "",
            showDialogOptions: false,
            documentNewId: null,
            invoicing: null,   // mp_order_id que se esta emitiendo
            statusDocument: {},
            resource_options: null,
            loading_submit: false,
            document_types: [],
            order_id: null,
            dataSaleNote: {},
            showDialogSaleNote: false,
            showPaymentsDialog: false,
            paymentsOrderId: null,
            showManualDialog: false,
            showGuideDialog: false,
            guideOrderId: null,
            guideCode: "",
            showShalomDialog: false,
            // Diálogo de impresión: el rótulo se imprime sin salir de Pedidos.
            impresion: { visible: false, url: "", title: "Imprimir" },
            shippingSettingsVisible: false,
            shalomOrderId: null,
            // Claves de recojo que el operador destapó (por pedido).
            clavesVisibles: {},
            showVentas: false,
            ventasMes: null,
            shalomShipmentId: null,
            shalomInfo: null,
            shalomBultos: 1,
            shalomTracking: null,
            // Busqueda unica. Se manda al DataTable como la columna `search`,
            // que en el backend es «buscar en todo».
            q: "",
            estadoPago: "",
            showFiltersDrawer: false,
            // Que columnas ve el operador. «Pedido» y «Acciones» no se pueden
            // apagar: sin la primera no se sabe que fila es y sin la segunda no
            // se puede hacer nada con ella.
            // Catalogo de columnas. `base: true` = de las que vienen puestas;
            // el resto son extras que el operador enciende si las necesita.
            //
            // Solo se ofrece lo que la fila TRAE de verdad. Quedaron fuera a
            // proposito: «Vendedor» (seller_id esta en la tabla pero
            // OrderCollection no lo expone), «Motorizado» (vive en el envio y
            // tampoco se expone) y «Zona de envio», que no existe como dato.
            // Una columna vacia es peor que no tenerla: parece un fallo.
            columnasOpcionales: [
                { key: "cliente",  label: "Cliente",    grupo: "Principales", base: true },
                { key: "cobro",    label: "Cobro",      grupo: "Principales", base: true },
                { key: "estado",   label: "Estado",     grupo: "Principales", base: true },
                { key: "envio",    label: "Envío",      grupo: "Principales", base: true, log: true },
                { key: "docs",     label: "Documentos", grupo: "Principales", base: true },

                { key: "canal",    label: "Canal de venta", grupo: "Comercial" },
                { key: "tienda",   label: "Tienda / almacén", grupo: "Comercial" },
                { key: "vendedor", label: "Vendedor", grupo: "Comercial" },

                { key: "pagado",   label: "Monto pagado",  grupo: "Cobro" },
                { key: "saldo",    label: "Saldo pendiente", grupo: "Cobro" },
                { key: "medio",    label: "Método de pago", grupo: "Cobro" },
                { key: "fpago",    label: "Fecha de pago",  grupo: "Cobro" },

                { key: "entrega",  label: "Tipo de entrega", grupo: "Logística", log: true },
                { key: "destino",  label: "Destino",   grupo: "Logística", log: true },
                { key: "agencia",  label: "Agencia",   grupo: "Logística", log: true },
                { key: "motorizado", label: "Motorizado", grupo: "Logística", log: true },
                { key: "tracking", label: "Tracking",  grupo: "Logística", log: true },
                { key: "prioridad", label: "Prioridad", grupo: "Logística", log: true },
                { key: "antiguedad", label: "Antigüedad", grupo: "Logística", log: true },

                { key: "fdespacho", label: "Fecha de despacho", grupo: "Operación" },
                { key: "fentrega",  label: "Fecha de entrega",  grupo: "Operación" },
            ],
            // «Productos» ya no es columna: la caja vive bajo el codigo del
            // pedido. Un tenant que la tuviera apagada de antes no pierde
            // nada — `cargarColumnas` solo lee las claves que existen hoy.
            // Las cinco de siempre puestas; las catorce extras, apagadas. La
            // tabla arranca igual que hasta ahora.
            columnas: {
                cliente: true,
                cobro: true,
                estado: true,
                envio: true,
                docs: true,
                canal: false,
                tienda: false,
                vendedor: false,
                pagado: false,
                saldo: false,
                medio: false,
                fpago: false,
                entrega: false,
                destino: false,
                agencia: false,
                motorizado: false,
                tracking: false,
                prioridad: false,
                antiguedad: false,
                fdespacho: false,
                fentrega: false,
            },
            // Orden del listado. `fecha` reproduce el `latest()` de siempre,
            // asi que arrancar con el no cambia lo que el operador ya conoce.
            orden: "fecha",
            ordenDir: "desc",
            ordenOptions: [
                { value: "fecha", label: "Más recientes" },
                { value: "pedido", label: "N° de pedido" },
                { value: "cliente", label: "Cliente" },
                { value: "total", label: "Importe" },
                { value: "estado", label: "Estado" },
                { value: "actualizado", label: "Última actualización" },
            ],
            showVerifyDialog: false,
            verifyTipo: "order",
            verifyRecordId: null,
            showDrawer: false,
            drawerRow: null,
            showDocsDialog: false,
            docsRow: null,
            showCpeDialog: false,
            cpeSaleNoteId: null,
            showBillingDialog: false,
            showNvRevision: false,
            // Total de la consulta filtrada (lo da la paginación de la tabla).
            totalFiltrado: null,
            buscando: false,
            tourSteps: [
                {
                    target: ".ord-kpi-warn",
                    title: "Ahora también cuentan los pedidos del enlace",
                    body: "Los pedidos que tus clientes registran por el enlace, con los productos escritos a mano, ya se pueden documentar. Si están cobrados y sin comprobante, aparecen aquí.",
                },
                {
                    target: ".ord-doc-chips",
                    title: "Nota de venta, boleta o factura",
                    body: "Toca los documentos del pedido y elige «Emitir nota de venta». Verás los productos con su precio para revisarlos antes de emitir; el envío no se incluye. Desde la nota sale la boleta o la factura, como siempre.",
                },
            ],
            nvRevisionRow: null,
            billingOrderId: null,
            billingData: null,
            // null = alta; con id, el mismo dialogo edita ese pedido.
            manualOrderId: null,
            // Pedido del que se copian los datos al duplicar (ver manual_order).
            manualCopyOf: null,
            // El modal de «solo el detalle» que abre la caja del listado.
            showDetalleDialog: false,
            detalleOrderId: null,
            // A donde apunta el panel de pagos. Un encargo logistico cobra
            // contra su ENVIO (shipping_payments); el resto, contra el pedido.
            paymentsResource: "order_payments",
            paymentsForeignKey: "order_id",
            paymentsFileType: "orders",
            paymentsRecordId: null,
            paymentsTitle: "Pagos del pedido",

            /** El asomo: una sola tarjeta para toda la tabla. */
            peek: { on: false, id: null, x: 0, y: 0, lineas: [], meta: "", origen: "" },
        };
    },
    mounted() {
        this.cargarVentasMes();
        // Llegada desde un aviso (Tienda virtual: «pedidos sin atender»):
        // ?chip=por_confirmar abre la lista ya filtrada.
        try {
            const chip = new URLSearchParams(window.location.search).get("chip");
            if (chip && this.orderChips.some(c => c.key === chip)) {
                this.$nextTick(() => this.applyMpFilter(chip));
            }
        } catch (e) {}
        // Entrar a Pedidos es casi siempre para buscar uno: el cursor ya en
        // la búsqueda. Solo con ratón: en el celular abriría el teclado y
        // taparía media pantalla cada vez que se entra.
        if (window.matchMedia && window.matchMedia("(pointer: fine)").matches && this.$refs.buscador) {
            this.$refs.buscador.focus({ preventScroll: true });
        }
        // Al <body>: dentro de `.table-responsive` el overflow la recortaria.
        // Es el mismo motivo por el que Envios la cuelga alli y por el que
        // el-dialog trae `append-to-body`.
        if (this.$refs.peekCard) document.body.appendChild(this.$refs.peekCard);

        // Al desplazar quedaria flotando donde estaba, apuntando a una fila
        // que ya no esta ahi. En captura: el scroll puede ser del contenedor
        // de la tabla y no de la ventana, y ese no burbujea.
        this.cerrarAsomo = () => {
            clearTimeout(this.peekTimer);
            this.peek.on = false;
            this.peek.id = null;
        };
        window.addEventListener("scroll", this.cerrarAsomo, true);
        window.addEventListener("resize", this.cerrarAsomo);
    },
    beforeDestroy() {
        // Vue ya no la limpia: la saco yo del arbol al que la mude.
        const c = this.$refs.peekCard;
        if (c && c.parentNode) c.parentNode.removeChild(c);
        clearTimeout(this.peekTimer);
        // El resaltado se apaga con un temporizador: si la pantalla se
        // desmonta antes, el callback escribiria sobre un componente muerto.
        clearTimeout(this.resaltadoTimer);
        window.removeEventListener("scroll", this.cerrarAsomo, true);
        window.removeEventListener("resize", this.cerrarAsomo);

        // El aviso de «rotulo impreso» que manda la pestaña del rotulo.
        if (this.alImprimirRotulo) {
            window.removeEventListener("message", this.alImprimirRotulo);
        }
    },
    async created() {
        this.cargarColumnas();

        // La pestaña del rotulo avisa cuando el papel salio por la impresora.
        // Sin esto, la columna «Docs» seguia diciendo que no se habia impreso
        // hasta que alguien recargaba la pagina a mano.
        this.alImprimirRotulo = ev => {
            const d = ev && ev.data;
            if (!d || d.tipo !== "rotulo-impreso") return;
            this.refreshAfterPayment();
        };
        window.addEventListener("message", this.alImprimirRotulo);
        this.$http.get(`/statusOrder/records`).then(response => {
            this.options = response.data;
        });
        this.loadChipCounts();
        this.loadStats();
        this.loadSourceCounts();
        this.events();
    },
    watch: {
        // Busca mientras se escribe (nombre, DNI, dirección, guía…): esperar
        // al Enter o al botón hacía parecer que la búsqueda no filtraba. Se
        // espera a que deje de teclear para no lanzar una consulta por letra.
        q(v) {
            clearTimeout(this.buscarTimer);
            if (v === this.ultimaBusqueda) return;   // ya aplicada (limpiar filtros, Enter)
            this.buscando = true;
            this.buscarTimer = setTimeout(() => this.applySearch(), 450);
        },
    },
    computed: {
        origenTienda() {
            return window.location.origin;
        },
        /**
         * Los chips que se quedan arriba: los de uso diario, mas el que este
         * activo aunque no lo sea.
         *
         * Esa excepcion no es un adorno: si el operador filtra por «Anulados»
         * --que vive en el desplegable-- y arriba no se ve nada activo, la
         * pantalla parece estar mostrando todo cuando no lo esta. Lo que se
         * filtra tiene que verse siempre.
         */
        chipsVisibles() {
            return this.orderChips.filter(
                c => c.diario || c.key === this.mpFilter
            );
        },
        /** El resto, detras de «Mas estados», con su contador. */
        chipsOcultos() {
            return this.orderChips.filter(
                c => !c.diario && c.key !== this.mpFilter
            );
        },
        /** Cuantos pedidos hay en los estados que quedaron guardados. */
        totalOcultos() {
            return this.chipsOcultos.reduce(
                (a, c) => a + (Number(this.chipCounts[c.key]) || 0), 0
            );
        },

        /**
         * Columnas por grupo para el panel.
         *
         * Sin el modulo de Envios se caen las logisticas: ofrecer «Agencia» a
         * quien no tiene envios es prometer una columna que saldria vacia.
         */
        gruposColumnas() {
            const grupos = [];
            this.columnasOpcionales.forEach(col => {
                if (col.log && !this.shipping) return;
                let g = grupos.find(x => x.nombre === col.grupo);
                if (!g) {
                    g = { nombre: col.grupo, cols: [] };
                    grupos.push(g);
                }
                g.cols.push(col);
            });
            return grupos;
        },

        /** ¿Alguno de los seleccionados es de Saga? */
        haySagaSeleccionado() {
            return this.selectedRows().some(r => this.isSagaOrder(r));
        },

        /** Nombre de la fecha que se esta mirando, para el aviso de la barra. */
        etiquetaDateType() {
            const opt = this.dateTypeOptions.find(o => o.value === this.dateType);
            return opt ? opt.label : "";
        },

        /**
         * Los dos botones de origen.
         *
         * El contador es `null` —y no 0— mientras no ha llegado la respuesta:
         * un cero pintado donde todavia no se ha contado nada se lee como «no
         * hay pedidos de este origen».
         */
        gruposOrigen() {
            const c = this.sourceCounts || {};
            const n = k => (c[k] === undefined ? null : c[k]);

            // Sin «Todos»: era el mismo numero que el chip «Todos» de los
            // estados, pegado a el y con la misma forma. Ninguno de los dos
            // hundido ya significa todos, y soltar el activo vuelve ahi.
            return [
                {
                    key: "system",
                    label: "Del sistema",
                    icon: "fas fa-store",
                    hint: "Link de envio, tienda virtual, marketplace ebaemy y altas manuales",
                    n: n("system"),
                },
                {
                    key: "external",
                    label: "Otros canales",
                    icon: "fas fa-shop",
                    hint: "Saga Falabella, MercadoLibre, TikTok Shop: el portal manda su estado",
                    n: n("external"),
                },
            ];
        },

        /**
         * Canales del grupo elegido, para el segundo nivel.
         *
         * Vacio mientras el grupo es «Todos»: seria la lista entera de canales y
         * el segundo nivel dejaria de significar «dentro de esto». Vacio tambien
         * con los valores heredados `saga`/`other`, que no son grupos.
         */
        canalesDelGrupo() {
            if (this.orderSource !== "system" && this.orderSource !== "external") {
                return [];
            }

            return (this.sourceCounts.channels || []).filter(
                c => c.group === this.orderSource
            );
        },

        /**
         * Lo que se esta filtrando ahora mismo, para pintarlo como chips.
         *
         * Cada uno lleva la etiqueta que el operador reconoce —no el valor
         * interno— y la clave con la que se quita. La busqueda entra tambien:
         * es el filtro que mas se olvida puesto.
         */
        /**
         * Atajos dentro del calendario.
         *
         * Son los MISMOS de siempre y siguen resolviéndose en el servidor
         * (`resolveQuickRange`): aquí solo se ofrecen desde el otro control,
         * para quien abre el calendario buscando «hoy» y no piensa en mirar el
         * desplegable de al lado. Calcular las fechas en el navegador sería
         * pedir un desfase de un día a las once de la noche.
         */
        opcionesCalendario() {
            const atajo = (label, value) => ({
                text: label,
                onClick: () => {
                    this.invoiceDateRange = [];
                    this.dateRange = value;
                    this.applyDateFilters();
                },
            });

            return {
                firstDayOfWeek: 1,
                shortcuts: this.rangeOptions
                    .filter(o => o.value && o.value !== "custom")
                    .map(o => atajo(o.label, o.value)),
            };
        },

        /**
         * Que hay pendiente detras del boton de Envios.
         *
         * Devuelve el texto o cadena vacia: se usa a la vez como condicion del
         * punto y como titulo, para que no haya un punto sin explicacion.
         */
        avisoEnvios() {
            const a = this.shipAlerts || {};
            const partes = [];

            if (a.sin_guia) partes.push(a.sin_guia + " paquete(s) sin guía");
            if (a.lotes) partes.push(a.lotes + " lote(s) de impresión abierto(s)");
            if (a.shalom_sin_entregar) partes.push(a.shalom_sin_entregar + " guía(s) de Shalom sin entregar en la agencia");
            if (a.shalom_destino_listo) partes.push(a.shalom_destino_listo + " cambio(s) de destino de Shalom listos para hacer");

            return partes.join(" · ");
        },

        filtrosActivos() {
            const et = (lista, v) => (lista.find(o => o.value === v) || {}).label || v;
            const chips = [];

            if (this.q) chips.push({ key: "q", label: '«' + this.q + '»' });

            if (this.estadoPago) {
                const pagos = {
                    pendiente: "Pago pendiente",
                    parcial: "Pago parcial",
                    pagado: "Pagado",
                    canal: "Cobrado por el canal",
                };
                chips.push({ key: "estadoPago", label: pagos[this.estadoPago] });
            }

            if (this.orderSource !== "all") {
                const etiquetas = {
                    system: "Del sistema",
                    external: "Otros canales",
                    saga: "Solo Saga",
                    other: "Sin Saga",
                };
                chips.push({
                    key: "orderSource",
                    label: etiquetas[this.orderSource] || this.orderSource,
                });
            }

            if (this.channelFilter) {
                const canal = (this.sourceCounts.channels || []).find(
                    c => c.channel_id === this.channelFilter
                );
                chips.push({ key: "channelFilter", label: canal ? canal.name : "Un canal" });
            }

            // Con la fecha del pedido también se dice: «Mes pasado» por fecha
            // del pedido y por fecha de pago dan listas muy distintas.
            if (this.dateRange) chips.push({
                key: "dateRange",
                label: (this.dateRange === "custom" && (this.invoiceDateRange || []).length
                    ? this.invoiceDateRange.map(d => d.split("-").reverse().join("/")).join(" a ")
                    : et(this.rangeOptions, this.dateRange))
                    + (this.dateType === "order" ? " · fecha del pedido" : ""),
            });
            if (this.dateType !== "order") chips.push({ key: "dateType", label: et(this.dateTypeOptions, this.dateType) });
            if (this.deliveryTypeFilter) chips.push({ key: "deliveryTypeFilter", label: et(this.deliveryTypeOptions, this.deliveryTypeFilter) });
            if (this.agingFilter) chips.push({ key: "agingFilter", label: et(this.agingOptions, this.agingFilter) });

            return chips;
        },

        hasActiveFilters() {
            return (
                !!this.dateRange ||
                this.dateType !== "order" ||
                !!this.channelFilter ||
                !!this.deliveryTypeFilter ||
                !!this.agingFilter ||
                this.orderSource !== "all" ||
                !!this.estadoPago ||
                !!this.q
            );
        },
        allSelected() {
            return (
                this.currentRecords.length > 0 &&
                this.currentRecords.every(r =>
                    this.selectedIds.includes(r.id)
                )
            );
        },
    },
    methods: {
        onRecordsChanged(records) {
            this.currentRecords = records || [];
            const pag = this.$refs.ordersTable && this.$refs.ordersTable.pagination;
            this.totalFiltrado = pag && pag.total !== undefined ? Number(pag.total) : null;
            this.buscando = false;
            this.selectedIds = []; // limpia selección al cambiar de página/filtro

            // Cualquier recarga que NO venga de guardar algo apaga el
            // resaltado: si el operador cambio de filtro, de pagina o de
            // busqueda, seguir marcando una fila de antes es mentirle sobre que
            // acaba de pasar.
            if (!this.enfoque.id) {
                this.apagarResaltado();
            } else {
                // `$nextTick` no es opcional: la fila que hay que buscar todavia
                // no esta en el DOM cuando esto corre.
                this.$nextTick(() => this.localizarEnfoque());
            }

            // Chips y KPI se recalculan CADA vez que la tabla se recarga, no
            // solo desde pushFilters(): la busqueda del DataTable recarga por
            // su cuenta y antes dejaba los tres numeros desincronizados.
            this.loadChipCounts();
            this.loadStats();
            this.loadSourceCounts();
        },
        toggleAll(e) {
            if (e.target.checked) {
                this.selectedIds = this.currentRecords.map(r => r.id);
            } else {
                this.selectedIds = [];
            }
        },
        selectedRows() {
            return this.currentRecords.filter(r =>
                this.selectedIds.includes(r.id)
            );
        },
        /**
         * Devuelve a la vida un pedido anulado.
         *
         * Se confirma antes porque el pedido cambia de estado y vuelve a
         * aparecer como trabajo pendiente: no es una consulta, es una decision.
         */
        restaurarPedido(row) {
            this.$confirm(
                'El pedido volverá a «Por confirmar» para que lo revises. ' +
                'El stock NO se reserva ahora: se compromete al pasarlo a ' +
                '«Listo para preparar», y ahí se verá si el producto todavía alcanza.',
                'Restaurar pedido',
                { confirmButtonText: 'Restaurar', cancelButtonText: 'Cancelar', type: 'warning' }
            ).then(() => {
                this.$http.post(`/orders/${row.id}/restaurar`)
                    .then(({ data }) => {
                        if (data.success === false) {
                            return this.$message.warning(data.message);
                        }
                        this.$message.success(data.message);
                        // El ref de la tabla es `ordersTable`. Decia
                        // `this.$refs.DataTable`, que no existe, asi que
                        // restaurar un pedido no refrescaba NADA: el operador
                        // veia el aviso de exito sobre una fila que seguia
                        // diciendo «anulado» hasta recargar la pagina a mano.
                        this.recargar(row.id);
                    })
                    .catch((err) => {
                        const m = ((err.response || {}).data || {}).message;
                        this.$message.error(m || 'No se pudo restaurar el pedido.');
                    });
            }).catch(() => {});
        },

        runAction(cmd, row) {
            // Un pedido anulado se consulta, no se opera. Ocultar las
            // entradas del menu no basta: quedan abiertas las que llegan por
            // otro camino —seleccion multiple, un menu ya desplegado cuando
            // otro operador anulo— y ninguna de estas tiene sentido sobre un
            // pedido que ya no existe.
            // Auditado el 2026-09-15: faltaban seis. `payments` es el mas
            // grave —abre el panel de cobros, donde se registra el pago y el
            // monto a cobrar— y era justo lo que el operador podia teclear
            // sobre un pedido muerto sin que nada se lo impidiera. El servidor
            // ya los rechaza; esto evita que se llegue a intentarlo.
            //
            // `cancelShipment` se QUITA a proposito: anular el envio de un
            // pedido anulado es limpieza. Bloquearlo dejaba al pedido muerto
            // con un envio vigente para siempre, sin forma de cerrarlo.
            const soloLectura = [
                "invoice", "upload", "markExternal", "label", "sagaLabel",
                "shippingLink", "edit", "uploadGuide",
                "payments", "verifyPayments", "shipment", "motorizado",
                "lotes", "deliverPickup",
                // Documentos: ver, generar, imprimir y descargar. Generar ya lo
                // rechazaba el servidor (OrderDocuments::motivoBloqueo); lo que
                // faltaba era que tampoco se pudieran ABRIR.
                "documents", "viewGuide",
            ];
            // Con el envio anulado se cierra lo comercial pero NO rehacer la
            // logistica: configurar un envio nuevo o restaurar el anulado es
            // justo como se corrige un envio mal hecho.
            const logistica = ["shipment", "restoreShipment", "cancelShipment"];

            if (this.estaCerrado(row) && soloLectura.indexOf(cmd) !== -1
                && !(this.soloLogisticaAbierta(row) && logistica.indexOf(cmd) !== -1)) {
                return this.$message.warning(
                    this.esAnulado(row)
                        ? "Este pedido está anulado y no puede modificarse."
                        : "El envío de este pedido está anulado. Restáuralo o configura uno nuevo."
                );
            }

            // Entregado no es lo mismo que anulado: el pedido existio y se
            // cumplio, asi que se consultan sus documentos y sus cobros. Lo
            // que no tiene sentido es la operativa de un paquete que ya esta
            // en manos del cliente.
            const trasEntrega = [
                "label", "sagaLabel", "shippingLink", "edit",
                "uploadGuide", "cancelShipment", "deliverPickup",
            ];
            if (this.esEntregado(row) && trasEntrega.indexOf(cmd) !== -1) {
                return this.$message.warning(
                    "El pedido ya se entregó: esa acción ya no aplica."
                );
            }

            const acciones = {
                ver: () => this.verPedido(row),
                documents: () => this.abrirDocumentos(row),
                deliverPickup: () => this.entregarEnTienda(row),
                invoice: () => this.generateInvoice(row),
                // Subir a Saga, «ya la emiti», las opciones de la nota de
                // venta y las del comprobante se despachan desde el panel de
                // documentos, que llama a estos mismos metodos por evento.
                sagaLabel: () => this.downloadLabel(row),
                shippingLink: () => this.copyShippingLink(row),
                cancelOrder: () => this.anularPedido(row),
                cancelAny: () => this.anular(row),
                holdOn: () => this.cambiarEspera(row, true),
                holdOff: () => this.cambiarEspera(row, false),
                holdPostpone: () => this.postergarDespacho(row),
                cancelShipmentKeep: () => this.anularEnvio(row),
                postponeAfterCancel: () => this.postergarTrasAnular(row),
                trackingLink: () => this.copyTrackingLink(row),
                timeline: () => this.openTimeline(row),
                edit: () => this.editarPedido(row.id),
                duplicate: () => this.duplicarPedido(row.id),
                cancelShipment: () => this.anularEnvio(row),
                payments: () => this.clickPayments(row.id),
                verifyPayments: () => this.verificarCobros(row),
                shipment: () => this.openShipment(row),
                restoreShipment: () => this.restaurarEnvio(row),
                restoreOrder: () => this.restaurarPedido(row),
                // Emitir nota de venta, comprobante y guia de remision ya no
                // se despachan desde aqui: el panel de documentos llama a
                // `emitirNotaVenta`, `emitirComprobante` y
                // `generarGuiaRemision` por evento, que son los mismos metodos.
                // Los metodos siguen vivos; lo que se fue es la entrada de menu.
                // OJO: `label` (rotulo del envio) y `sagaLabel` (hoja de
                // despacho de Saga) son acciones DISTINTAS. Estaban las dos
                // bajo la clave `label`, y en un objeto literal la segunda
                // pisa a la primera sin error: "Rotulo de Saga" acababa
                // imprimiendo el rotulo del envio.
                label: () => this.printLabel(row),
                // Mismo caso que `label`/`sagaLabel`, y volvio a pasar: SUBIR la
                // guia de la agencia y VERLA son acciones distintas, y las dos
                // se llamaban `guide`. En un objeto literal la segunda pisa a la
                // primera sin error, asi que «Subir guia» llamaba a `openGuide`,
                // que sin URL no hace nada. El boton estaba muerto.
                uploadGuide: () => this.subirGuia(row),
                shalomGuide: () => this.crearGuiaShalom(row),
                viewGuide: () => this.openGuide(row)
            };
            if (acciones[cmd]) acciones[cmd]();
        },
        async uploadInvoice(row) {
            try {
                const { data } = await this.$http.post(
                    `/ecommerce/marketplace/channels/${row.mp_channel_id}/orders/${row.mp_order_id}/upload-invoice`
                );
                this.$message.success(data.message || "Boleta subida a Saga.");
                this.recargar(row.id);
            } catch (e) {
                const msg =
                    (e.response && e.response.data && (e.response.data.error || e.response.data.message)) ||
                    "No se pudo subir la boleta a Saga.";
                this.$message({ type: "error", message: msg, duration: 8000 });
            }
        },
        async markOneExternal(row) {
            if (!confirm("¿Marcar este pedido como ya facturado en el sistema de Saga?")) return;
            try {
                await this.$http.post(
                    `/ecommerce/marketplace/channels/${row.mp_channel_id}/orders/${row.mp_order_id}/mark-invoiced`
                );
                this.$message.success("Marcado.");
                this.recargar(row.id);
                this.loadChipCounts();
            } catch (e) {
                this.$message.error("No se pudo marcar.");
            }
        },
        canGenerateInvoice(row) {
            // Solo pedidos ENTREGADOS o en camino. Un cancelado/devuelto no se
            // factura: en Peru esa boleta solo se deshace con nota de credito.
            return (
                this.isSagaOrder(row) &&
                !row.number_document &&
                row.mp_invoice_state === "pending" &&
                ["delivered", "shipped"].indexOf(row.mp_status) !== -1
            );
        },
        // 'shipped' = viajando: se puede facturar, pero el cliente todavia
        // puede rechazar el paquete. Se avisa antes.
        invoiceIsRisky(row) {
            return row.mp_status === "shipped";
        },
        invoiceButtonLabel(row) {
            return this.invoiceIsRisky(row) ? "Boleta ⚠" : "Boleta";
        },
        async generateInvoice(row) {
            // Es un comprobante ante SUNAT: se confirma con el monto a la vista
            // porque no se deshace con un boton.
            if (
                !confirm(
                    "Se emitira la boleta del pedido " +
                        (row.mp_external_order_id || row.mp_order_id) +
                        " por S/ " +
                        this.formatMoney(row.total) +
                        ". " +
                        (this.invoiceIsRisky(row)
                            ? "OJO: Saga todavia NO confirma la entrega. Si el cliente rechaza el paquete, la boleta quedaria emitida y habria que anularla con nota de credito. "
                            : "") +
                        "Es un comprobante ante SUNAT y no se puede deshacer. ¿Continuar?"
                )
            )
                return;

            this.invoicing = row.mp_order_id;
            try {
                const extra = this.invoiceIsRisky(row)
                    ? "?allow_undelivered=1"
                    : "";
                const { data } = await this.$http.post(
                    `/ecommerce/marketplace/channels/${row.mp_channel_id}/orders/${row.mp_order_id}/invoice${extra}`
                );
                this.$message.success(data.message || "Boleta generada.");
                this.recargar(row.id);
                this.loadChipCounts();
            } catch (e) {
                // El motivo importa: casi siempre es un dato que falta (serie,
                // documento del cliente). Tragarselo dejaria al operador sin
                // saber que corregir.
                const msg =
                    (e.response && e.response.data && (e.response.data.error || e.response.data.message)) ||
                    "No se pudo generar la boleta.";
                this.$message({ type: "error", message: msg, duration: 8000 });
            } finally {
                this.invoicing = null;
            }
        },
        async bulkMarkInvoiced() {
            var rows = this.selectedRows().filter(r => this.isSagaOrder(r));
            if (!rows.length) {
                return this.$message.warning(
                    "Selecciona pedidos de marketplace."
                );
            }
            if (
                !confirm(
                    "¿Marcar " +
                        rows.length +
                        " pedido(s) como 'ya tiene boleta' (emitida fuera de EBAEMY)?"
                )
            )
                return;
            // Antes el catch estaba vacio y SIEMPRE decia "Listo: N marcados",
            // aunque fallaran todos. Se cuenta lo que de verdad se aplico.
            let ok = 0;
            let fallaron = 0;
            for (const r of rows) {
                try {
                    await this.$http.post(
                        `/ecommerce/marketplace/channels/${r.mp_channel_id}/orders/${r.mp_order_id}/mark-invoiced`
                    );
                    ok++;
                } catch (e) {
                    fallaron++;
                }
            }
            if (fallaron) {
                this.$message({
                    type: ok ? "warning" : "error",
                    message: `Marcados: ${ok}. No se pudo con ${fallaron}.`,
                    duration: 8000
                });
            } else {
                this.$message.success("Listo: " + ok + " marcados.");
            }
            this.selectedIds = [];
            this.$refs.ordersTable.getRecords();
        },
        bulkDownloadLabels() {
            var rows = this.selectedRows().filter(r => this.canDownloadLabel(r));
            if (!rows.length) {
                return this.$message.warning(
                    "Ninguno de los pedidos de Saga seleccionados está todavía "
                        + "listo para despacho, que es cuando Saga genera el rótulo."
                );
            }
            rows.forEach(r => this.downloadLabel(r));
        },
        loadChipCounts() {
            this.$http
                .get(`/orders/status-counts`, { params: this.countsParams() })
                .then(response => {
                    this.chipCounts = response.data || {};
                    this.countsError = null;
                })
                .catch(error => {
                    // El `catch` vacío que había aquí convertía cualquier fallo
                    // en "los chips salen sin número", que es indistinguible de
                    // "no hay nada que contar". Se perdía media hora antes de
                    // saber siquiera que la petición se estaba cayendo.
                    this.chipCounts = {};
                    this.countsError = this.describeError(error);
                    console.error("[pedidos] fallo al cargar los contadores", error);
                });
        },
        loadStats() {
            this.$http
                .get(`/orders/stats`, { params: this.countsParams() })
                .then(response => {
                    this.stats = response.data || {};
                })
                .catch(error => {
                    console.error("[pedidos] fallo al cargar los indicadores", error);
                });
        },
        /** Mensaje corto y accionable a partir de un error de axios. */
        /**
         * Que decirle al operador cuando algo falla.
         *
         * PRIMERO el motivo que manda el servidor. Nacio para los contadores y
         * solo traducia codigos HTTP, asi que un 422 —que es como el modulo
         * rechaza por una regla: «Confirma primero el pago de ENV-000004 para
         * cambiar su estado»— se veia como «El servidor respondio 422». El
         * motivo venia escrito y se tiraba a la basura.
         *
         * Los seis sitios que la llaman muestran su texto tal cual, asi que
         * los genericos tampoco pueden seguir hablando de contadores.
         */
        describeError(error) {
            const res = error && error.response;
            if (!res) return "Sin respuesta del servidor (¿se cortó la conexión?).";

            const d = res.data || {};

            // Validacion de campos: el primer motivo concreto.
            if (d.errors) {
                const primero = Object.values(d.errors)[0];
                if (primero && primero.length) return primero[0];
            }

            if (typeof d.message === "string" && d.message.trim() !== "") {
                return d.message;
            }

            if (res.status === 419) return "La sesión expiró. Recarga la página.";
            if (res.status === 403) return "No tienes permiso para hacer eso.";
            if (res.status === 500) return "Error del servidor. Vuelve a intentarlo.";
            if (res.status === 504) return "El servidor tardó demasiado en responder.";

            return "El servidor respondió " + res.status + ".";
        },
        formatMoney(v) {
            return Number(v || 0).toLocaleString("es-PE", {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2,
            });
        },
        /**
         * ¿Este pedido viene de Saga/Falabella?
         *
         * Se llamaba desde cinco sitios —el menu de acciones de la fila,
         * `canGenerateInvoice`, `canDownloadLabel` y el
         * marcado masivo— y NUNCA estuvo definida: entro asi en `0aee854e`.
         * No se notaba porque la tabla no llegaba a pintar ni una fila (el
         * filtro fantasma de almacen la dejaba siempre vacia), de modo que la
         * plantilla de fila jamas se ejecutaba. Al arreglar los datos, el
         * `TypeError` tumbaba el render y la pantalla se quedaba en la mascara
         * de carga: un bug tapaba al otro.
         *
         * Se exige la plataforma `falabella` y no solo «tiene pedido de
         * marketplace externo» porque estas acciones dicen literalmente «Subir
         * boleta a Saga» y «Marcar boleta hecha en Saga». Un pedido de otro
         * canal externo no debe verlas: el endpoint las rechazaria igual, pero
         * el operador ya habria leido una etiqueta que le miente. Cuando entre
         * en produccion una segunda plataforma habra que generalizar los
         * textos, y entonces esta condicion, no antes.
         */
        isSagaOrder(row) {
            return !!row.mp_order_id
                && String(row.mp_platform || "").toLowerCase() === "falabella";
        },

        // ── Columna «Documentos» ──────────────────────────────────────
        //
        // Estos tres metodos SOLO traducen a pixeles lo que ya viene resuelto
        // desde PHP. No deciden si un documento corresponde, ni si se puede
        // emitir, ni por que no: eso son reglas de SUNAT y viven en
        // `OrderDocuments`. Duplicarlas aqui garantizaria que un dia la
        // pantalla y el servidor digan cosas distintas.

        /**
         * Color del chip. Cuatro tonos, no siete: el operador necesita saber
         * si algo esta hecho, en curso, mal o pendiente — el detalle exacto lo
         * lee al abrir el panel.
         */
        /**
         * Los documentos que EXISTEN, no los que se podrian emitir.
         *
         * Medido sobre 75 pedidos reales: 98 chips pintados y cero documentos
         * emitidos. La columna hablaba de posibilidades y por eso no servia
         * para saber que falta despachar.
         *
         * Se suman el rotulo y la guia de la agencia, que vienen del ENVIO y
         * no de `OrderDocuments` porque son suyos, con su propio registro de
         * impresion. En la columna van juntos: para el operador que prepara un
         * paquete, todo lo que se imprime es un documento del pedido.
         */
        docsReales(row) {
            const d = row.documents || {};

            const emitidos = ["nota_venta", "boleta", "factura", "guia"]
                .map(k => d[k])
                .filter(x => x && x.existe);

            return emitidos.concat(row.prints || []);
        },

        /**
         * Que decir cuando no hay nada impreso.
         *
         * La raya sola no explica si es que falta emitir algo o si este pedido
         * no genera documentos. Lo pendiente se cuenta AQUI y no como un chip
         * apagado en la fila: la columna es de hechos, no de recordatorios.
         */
        tituloSinDocs(row) {
            const d = row.documents || {};
            const sugerido = ["boleta", "factura", "nota_venta"]
                .map(k => d[k])
                .find(x => x && !x.existe && x.sugerido);

            if (sugerido) {
                return "Todavía no se ha impreso nada. Corresponde emitir: " + sugerido.nombre + ".";
            }

            return "Todavía no se ha impreso nada de este pedido.";
        },

        docTone(s) {
            // El rotulo y la guia no pasan por SUNAT: no tienen `estado` ni
            // `existe`, y su unico hecho relevante es que se imprimieron.
            if (s.tipo === "rotulo" || s.tipo === "guia_agencia") return "ok";

            if (!s.existe) {
                // Sin bloqueo = listo para emitir; con bloqueo = falta algo.
                return s.bloqueo ? "off" : "ready";
            }

            switch (s.estado) {
                case "aceptado":
                case "emitido":
                    return "ok";
                case "registrado":
                case "enviado":
                    return "pend";
                case "observado":
                case "por_anular":
                    return "warn";
                case "rechazado":
                case "anulado":
                    return "err";
                default:
                    return "ok";
            }
        },

        /** El tooltip del chip: lo mismo que el panel, en una linea. */
        docTitle(s) {
            if (s.tipo === "rotulo") {
                // Una reimpresion no es un detalle: significa que la primera
                // etiqueta se perdio o iba mal, y exige motivo.
                const veces = s.veces > 1 ? " · impreso " + s.veces + " veces" : " · impreso";

                return s.nombre + veces + (s.fecha ? " el " + s.fecha : "");
            }

            if (s.tipo === "guia_agencia") {
                return s.nombre + " · cargada. El paquete se entregó al transportista.";
            }

            if (s.existe) {
                const impresion = s.impreso
                    ? " · impreso" + (s.veces > 1 ? " " + s.veces + " veces" : "") +
                      (s.impreso_at ? " el " + s.impreso_at : "")
                    : " · sin imprimir";

                return s.nombre + " " + s.numero + " · " + s.estado_label + impresion;
            }

            return s.bloqueo || s.nombre + ": se puede emitir.";
        },

        /**
         * Abre la correccion del comprobante.
         *
         * Se le pasa el bloque `billing` de la fila tal cual: el dialogo no
         * recalcula nada, solo muestra lo que el servidor ya resolvio.
         */
        corregirComprobante(row) {
            this.billingOrderId = row.id;
            this.billingData = row.billing;
            this.showBillingDialog = true;
        },

        // ── Emision de documentos (Fase D) ────────────────────────────
        //
        // Ninguna de estas acciones emite nada por su cuenta. Reenvian al
        // servicio o a la pantalla que ya lo hacia:
        //   nota de venta  -> OrderToSaleNoteService
        //   comprobante    -> option_documents.vue, el MISMO modal de Notas de
        //                     Venta, reutilizado sin tocarle una linea
        //   guia           -> el formulario de Guia de Remision, precargado
        // La condicion para ofrecerlas la decide `OrderDocuments` en PHP.

        /**
         * Abre el detalle del pedido.
         *
         * Se guarda la fila entera: el cajon lee de ella y no consulta nada.
         * Toda la informacion que muestra ya viajaba en el payload — antes se
         * pintaba de golpe en la tabla y por eso no cabia.
         */
        verPedido(row) {
            this.drawerRow = row;
            this.showDrawer = true;
        },
        /**
         * Celular / tableta (≤ 991 px, donde la fila es una tarjeta): tocar
         * la tarjeta abre el pedido, como en cualquier app. Antes había que
         * abrir «⋮» y elegir «Ver / editar», que además quedaba cortada
         * arriba. No se dispara si el toque cae en algo que ya hace otra
         * cosa (casilla, botones, enlaces, menús, desplegables).
         */
        tocarTarjeta(row, ev) {
            if (!window.matchMedia || !window.matchMedia('(max-width: 991px)').matches) return;
            const t = ev && ev.target;
            if (t && t.closest && t.closest('input, button, a, select, textarea, label, .el-dropdown, .el-select, .el-popover, .el-tag, [role="button"]')) return;
            this.verPedido(row);
        },

        /**
         * Abre el panel de documentos.
         *
         * Se guarda la fila entera, no una copia: el panel necesita `documents`,
         * `billing` y `shipment`, y las acciones se emiten de vuelta con ella.
         */
        /**
         * Opciones del documento ya emitido, desde el panel.
         *
         * Reparte a las dos pantallas que ya existian detras de las entradas
         * «Nota de venta / convertir» y «Ver comprobante» del menu: la nota de
         * venta abre las suyas —incluida la conversion a comprobante— y el
         * resto abre las del documento electronico. No emite nada nuevo.
         */
        abrirOpcionesDocumento({ row, doc }) {
            if (!doc) return;

            if (doc.tipo === "nota_venta" && row.sale_note_id) {
                return this.clickOptions(row.sale_note_id);
            }

            if (row.document_external_id) {
                return this.clickDownload(row.document_external_id);
            }

            this.$message.info("Este documento todavía no tiene opciones disponibles.");
        },

        abrirDocumentos(row) {
            // El guard va AQUI y no solo en la lista de `runAction`: el panel se
            // abre tambien desde los chips de la columna Docs, que llaman al
            // metodo directo. Con el guard solo en la lista, ese camino quedaba
            // abierto.
            if (this.estaCerrado(row)) {
                return this.$message.warning(
                    this.esAnulado(row)
                        ? "Este pedido está anulado: sus documentos no se consultan desde aquí."
                        : "El envío de este pedido está anulado: sus documentos no se consultan desde aquí."
                );
            }
            this.docsRow = row;
            this.showDocsDialog = true;
        },

        // ── Maqueta de la fila ────────────────────────────────────────
        //
        // Estos ayudantes solo formatean lo que la fila YA trae. No consultan
        // nada ni derivan reglas de negocio: cuando algo hay que decidir —que
        // documento corresponde, si un envio puede rotularse— viene resuelto
        // del servidor.

        /**
         * Fecha corta para la celda de Pedido: «07 sep · 14:35».
         *
         * La completa sigue disponible en el tooltip. Tenia una columna entera
         * para si con formato «DD-MM-YYYY h:mmA», que es mas largo y se lee
         * peor de un vistazo.
         */
        fechaCorta(v) {
            if (!v) return "";
            const d = moment(v);
            if (!d.isValid()) return "";

            // El mes se traduce a mano en vez de con `moment.locale('es')`:
            // `moment` es global (`window.moment`) y cambiarle el idioma aqui
            // se lo cambiaria a todas las pantallas del panel.
            const meses = ["ene","feb","mar","abr","may","jun",
                           "jul","ago","set","oct","nov","dic"];

            return d.format("DD") + " " + meses[d.month()] + " · " + d.format("HH:mm");
        },

        /**
         * Asomar el contenido al recorrer la tabla con el mouse.
         *
         * Mismo comportamiento que Envios y, sobre todo, mismo motivo: el
         * operador barre la lista buscando un pedido y necesita ir viendo que
         * lleva cada uno. Si hay que apuntar a un chip, deja de ser un barrido.
         *
         * El posicionamiento tambien copia el orden de preferencia de alla
         * —derecha, izquierda, debajo— con un limite: NUNCA invadir el menu
         * lateral. Lo que no se copia son las 170 lineas del partial: aquello
         * es JS suelto sobre Blade y esto vive dentro del componente.
         */
        asomarPaquete(row, ev) {
            clearTimeout(this.peekTimer);

            const lineas = this.paquete(row);

            // Sin contenido no hay nada que asomar, y una tarjeta vacia
            // siguiendo al mouse solo estorba.
            if (!lineas.length) return this.ocultarPaquete();

            this.peek.lineas = lineas;
            this.peek.meta   = this.metaPaquete(row);
            this.peek.origen = this.paqueteOrigen(row);
            this.peek.id     = row.id;
            this.peek.on     = true;

            const tr = ev.currentTarget;

            // Tras pintar: el alto real solo se conoce con el contenido puesto.
            this.$nextTick(() => this.colocarPaquete(tr));
        },

        /** Coloca la tarjeta junto a la fila, sin pisar el menu ni salirse. */
        colocarPaquete(tr) {
            const el = this.$refs.peekCard;
            if (!el || !tr || !tr.isConnected) return;

            const GAP = 12;
            const EDGE = 10;
            const r = tr.getBoundingClientRect();
            const cw = el.offsetWidth;
            const ch = el.offsetHeight;
            const vw = window.innerWidth;
            const vh = window.innerHeight;

            // Borde izquierdo permitido: el area de contenido, no el viewport.
            // Sin este limite la tarjeta acaba montada sobre la navegacion.
            const panel = document.querySelector(".orders") || document.querySelector(".table-responsive");
            const minL = panel ? Math.max(EDGE, panel.getBoundingClientRect().left) : EDGE;

            let left;
            let top;
            let lado = null;

            if (r.right + GAP + cw <= vw - EDGE) {
                left = r.right + GAP;
                lado = "r";
            } else if (r.left - GAP - cw >= minL) {
                left = r.left - GAP - cw;
                lado = "l";
            } else {
                left = Math.min(Math.max(minL, r.left), vw - cw - EDGE);
            }

            if (lado) {
                top = r.top + r.height / 2 - ch / 2;
            } else {
                top = r.bottom + GAP + ch <= vh - EDGE ? r.bottom + GAP : r.top - GAP - ch;
            }

            this.peek.x = Math.round(left);
            this.peek.y = Math.round(Math.min(Math.max(EDGE, top), Math.max(EDGE, vh - ch - EDGE)));
        },

        /**
         * Esconder, con un respiro.
         *
         * `mouseleave` salta tambien al cruzar de una fila a la siguiente: sin
         * el retardo, la tarjeta parpadearia en cada salto.
         */
        ocultarPaquete() {
            clearTimeout(this.peekTimer);
            this.peekTimer = setTimeout(() => {
                this.peek.on = false;
                this.peek.id = null;
            }, 90);
        },

        /**
         * El contenido del pedido, como una lista con UNA forma.
         *
         * De donde sale, por orden:
         *
         *   1. `paquete` — lo que normalizo el servidor a partir de `items`.
         *      Son lineas de venta: llevan cantidad, precio y a veces foto.
         *   2. El detalle del ENVIO, y solo si no hay lineas propias. El
         *      espejo de un encargo nace con `items` vacio porque el envio
         *      guarda su contenido como TEXTO libre, escrito por el almacen.
         *
         * Un pedido con lineas de venta manda sobre el envio: si tiene
         * productos del catalogo, esos son los productos.
         */
        paquete(row) {
            const lineas = row.paquete || [];
            if (lineas.length) return lineas;

            // Texto libre: sin cantidad y sin precio, porque no los tiene.
            // Inventar un «x1» aqui seria afirmar algo que nadie escribio.
            return ((row.shipment && row.shipment.content_lines) || []).map(t => ({
                nombre: t,
                cant: null,
                img: null,
            }));
        },

        /** `venta`, `envio` o `vacio`. Decide el vocabulario de la celda. */
        paqueteOrigen(row) {
            if ((row.paquete || []).length) return "venta";
            if (((row.shipment && row.shipment.content_lines) || []).length) return "envio";

            return "vacio";
        },

        /** Unidades, no lineas: 3 productos pueden ser 7 cosas en la caja. */
        unidadesPaquete(row) {
            return (row.paquete || []).reduce((t, l) => t + (Number(l.cant) || 0), 0);
        },

        /**
         * Lo que dice el chip.
         *
         * «items» y no «productos» cuando el detalle sale del envio: es texto
         * libre y no una linea del catalogo. Llamarlo igual haria creer que se
         * puede facturar, y no se puede.
         */
        resumenProductos(row) {
            const n = this.paquete(row).length;

            if (!n) return "Sin detalle";

            if (this.paqueteOrigen(row) === "envio") {
                return n + (n === 1 ? " ítem" : " ítems");
            }

            return n + (n === 1 ? " producto" : " productos");
        },

        /** La cabecera del asomo: lineas y, si difieren, unidades. */
        metaPaquete(row) {
            const n = this.paquete(row).length;
            const u = this.unidadesPaquete(row);

            // Con una unidad por linea el total no aporta nada y solo compite
            // con el numero que ya se leyo en la fila.
            if (this.paqueteOrigen(row) !== "venta" || u === n) return this.resumenProductos(row);

            return this.resumenProductos(row) + " · " + this.entero(u) + " unidades";
        },

        /** Hasta tres miniaturas. Mas no caben sin hacer crecer la fila. */
        miniaturas(row) {
            return this.paquete(row)
                .filter(l => l.img)
                .slice(0, 3)
                .map(l => l.img);
        },

        /** Cuantas quedan fuera de las miniaturas. */
        restantes(row) {
            return Math.max(0, this.paquete(row).length - this.miniaturas(row).length);
        },

        /** El titulo nativo: por que esta vacio, o que hay dentro. */
        tituloPaquete(row) {
            const o = this.paqueteOrigen(row);

            if (o === "vacio") {
                // Los 120 pedidos «vacios» de alasitas son espejos de encargos
                // a los que nadie les escribio el contenido. No es un fallo del
                // pedido, y el operador tiene que saber donde se arregla.
                return row.shipment
                    ? "El envío no tiene el contenido cargado. Se escribe al editar el envío."
                    : "Este pedido no tiene productos cargados.";
            }

            return this.metaPaquete(row) + " — clic para ver el detalle";
        },

        /** Sin decimales cuando son enteros: «x2», no «x2.00». */
        entero(v) {
            const n = Number(v) || 0;

            return Number.isInteger(n) ? String(n) : n.toFixed(2);
        },

        /**
         * Una miniatura que no carga se esconde.
         *
         * El nombre del archivo viaja dentro del JSON del pedido y puede
         * apuntar a una imagen que ya se borro del catalogo. El hueco roto del
         * navegador es peor que no poner nada.
         */
        sinImagen(ev) {
            ev.target.style.display = "none";
        },

        /**
         * Telefono y direccion del cliente.
         *
         * Se pintaban SIEMPRE, en dos renglones fijos, y son el texto mas largo
         * de la fila. Solo importan al despachar, asi que pasan al tooltip; el
         * detalle completo sigue en el popover de productos, que ya los traia.
         */
        clienteTitulo(row) {
            const partes = [row.customer];
            if (row.customer_telefono) partes.push("Tel. " + row.customer_telefono);
            if (row.customer_direccion) partes.push(row.customer_direccion);

            // El separador es un salto de linea escrito con su codigo y no
            // con la secuencia de escape: al generar este archivo desde una
            // herramienta la barra invertida se pierde y el literal queda
            // abierto, y el build muere con un error de parseo a 600 lineas
            // de distancia. Ya paso dos veces.
            return partes.filter(Boolean).join(String.fromCharCode(10));
        },

        /** Color del punto de canal. Gris cuando el pedido no declara canal. */
        canalColor(row) {
            const porTipo = {
                ecommerce: "#4f46e5",
                marketplace: "#b45309",
                pos: "#0f766e",
                other: "#64748b",
            };

            return porTipo[row.channel_type] || "#94a3b8";
        },

        canalTitulo(row) {
            return row.channel_name || "Sin canal declarado";
        },

        /**
         * Medio de pago. Absorbe la columna «Medio Pago», que pintaba
         * `reference_payment` en crudo y en mayusculas.
         */
        medioPago(row) {
            if (this.isMarketplace(row)) return this.marketplaceLabel(row);

            return row.reference_payment || "—";
        },

        /**
         * Importe a cobrar. En un encargo logistico vive en el ENVIO: el pedido
         * espejo nace con total 0 y una copia en el pedido se quedaria vieja
         * sin avisar.
         */
        importeCobro(row) {
            if (this.pagoEnElEnvio(row)) {
                return row.shipment && row.shipment.has_amount
                    ? "S/ " + this.formatMoney(row.shipment.amount_to_collect)
                    : "—";
            }

            return "S/ " + row.total;
        },

        /** Cuanto falta. Solo cuando falta algo: si no, el chip ya lo dice. */
        saldoCobro(row) {
            const s = row.shipment || {};
            // En marketplace no hay saldo: el cobro lo hizo el canal y aqui no
            // hay contra que compararlo.
            if (row.payment_state === "canal" || row.payment_state === "canal_anulado") {
                return "";
            }

            const pend = this.pagoEnElEnvio(row) ? s.pending_total : row.pending_total;

            return pend > 0 ? "saldo S/ " + this.formatMoney(pend) : "";
        },

        tituloCobro(row) {
            const s = row.shipment || {};
            const pagado = this.pagoEnElEnvio(row) ? s.paid_total : row.paid_total;

            return "Cobrado S/ " + this.formatMoney(pagado || 0);
        },

        /**
         * Etiqueta OPERATIVA del pedido.
         *
         * El catalogo `status_orders` bautizo los dos primeros estados con
         * lenguaje de dinero —«Pago pendiente» y «Pago verificado»— y eso hacia
         * que la columna Estado pareciera hablar del cobro. En alasitas son 212
         * de 298 pedidos diciendo «Pago verificado», y la mayoria son espejos de
         * encargos donde no hay NADA que cobrar en el pedido: la etiqueta mentia
         * dos veces.
         *
         * Ahora el dinero tiene su propia columna con su propio estado, asi que
         * aqui se dice en que ETAPA esta la operacion. Es un cambio de
         * presentacion: los ids del catalogo no se tocan —1.045 pedidos se
         * apoyan en ellos y otros modulos los leen—, solo la palabra que ve el
         * operador en esta pantalla.
         */
        etiquetaOperativa(id) {
            const propias = {
                1: "Por confirmar",
                2: "Listo para preparar",
                3: "En preparación",
                4: "Enviado",
                5: "Cancelado",
                6: "Entregado",
            };

            // Si un tenant añade un estado al catalogo, se muestra el suyo en
            // vez de quedarse en blanco.
            return propias[Number(id)] || this.statusLabel(id);
        },

        /**
         * Color de la FILA. Un solo tono por fila, resuelto aqui y no con
         * cuatro condiciones en el template: asi no depende del orden en que
         * esten escritas las reglas CSS para decidir quien gana.
         *
         * El envio anulado pinta rojo aunque el pedido siga activo, y es el
         * caso que de verdad ocurre: en produccion las dos anulaciones no se
         * solapan nunca —los pedidos en estado 5 no tienen envio, y los envios
         * anulados tienen el pedido vivo—, asi que mirando solo
         * `status_order_id` la fila no se pintaba en ninguno de los registros
         * que el operador mira.
         */
        tonoFila(row) {
            if (Number(row.status_order_id) === 5) return 'void';
            if (row.shipment_cancelled) return 'void';
            if (Number(row.status_order_id) === 4) return 'sent';
            if (Number(row.status_order_id) === 6) return 'done';
            if (Number(row.status_order_id) === 1) return 'review';

            return null;
        },

        /** Tono del chip de estado comercial. */
        estadoTono(id) {
            switch (Number(id)) {
                case 1:
                    return "pend";
                case 2:
                    return "ok";
                case 3:
                    return "work";
                case 4:
                    return "ship";
                case 6:
                    return "done";
                default:
                    return "neutral";
            }
        },

        /**
         * A donde va el paquete, segun la modalidad.
         *
         * Antes esta celda pintaba «agencia · ciudad» y nada mas, asi que un
         * envio a domicilio y un recojo en tienda —que no tienen agencia— se
         * quedaban con la ciudad suelta o con la direccion cruda, sin que
         * nada dijera de que modalidad se trataba.
         *
         * Es la MISMA regla que usa Envios en su columna de destino:
         *
         *   agencia    → el nombre de la agencia, y la ciudad detras
         *   domicilio  → la direccion de entrega
         *   tienda     → nada: el cliente pasa a recogerlo
         *
         * La modalidad no se deduce del texto: viaja aparte, en el chip.
         */
        destinoEnvio(row) {
            const s = row.shipment || {};

            if (s.delivery_type === "tienda") return "";

            if (s.delivery_type === "domicilio") {
                return s.address || s.destination_city || "";
            }

            const agencia = s.agency && s.shalom && s.shalom.air ? s.agency + " ✈ aéreo" : s.agency;
            const partes = [agencia, s.destination_city].filter(Boolean);

            if (partes.length) return partes.join(" · ");

            return s.destination && s.destination !== "—" ? s.destination : "";
        },

        /**
         * La modalidad, con las palabras y los colores de Envios.
         *
         * `delivery_mode` («Agencia», «Domicilio», «Recojo en tienda») y
         * `delivery_meta` salen del MODELO. No se inventan aqui: dos pantallas
         * llamando distinto al mismo hecho es como el operador termina
         * creyendo que son cosas distintas.
         *
         * Y es `delivery_mode`, no `delivery_short`: el corto es geografico
         * —«Lima»— y aqui el chip queda pegado a la direccion de entrega, con
         * lo que se leen como dos destinos que no coinciden.
         */
        modalidadEnvio(row) {
            const s = row.shipment || {};

            if (!s.delivery_type) return null;

            const meta = s.delivery_meta || {};

            return {
                texto: s.delivery_mode || s.delivery_short || "",
                titulo: s.delivery_label || "",
                color: meta.color || "#475569",
                fondo: meta.bg || "#f1f5f9",
                linea: meta.line || "#e2e8f0",
            };
        },

        /**
         * Destino, agencia y tracking, que perdieron su sitio en la fila.
         *
         * Van al tooltip del chip de envio. El dato completo sigue estando en
         * la ficha del envio, a un clic desde el menu.
         */
        envioTitulo(row) {
            const s = row.shipment || {};
            const partes = [s.delivery_label || s.delivery_short, s.status_label];

            const destino = this.shipmentDestination(row);
            if (destino) partes.push(destino);
            if (s.tracking_number) partes.push("Guía " + s.tracking_number);

            return partes.filter(Boolean).join(" · ");
        },

        /** ¿El servidor dice que este tipo se puede emitir ya? */
        puedeEmitir(row, tipo) {
            const s = (row.documents || {})[tipo];

            return !!s && !s.existe && !s.bloqueo;
        },

        /** Boleta o factura, la que corresponda y no este bloqueada. */
        comprobanteEmitible(row) {
            const d = row.documents || {};

            return ["boleta", "factura"].find(
                t => d[t] && !d[t].existe && !d[t].bloqueo
            );
        },

        puedeEmitirComprobante(row) {
            // Sin nota de venta no hay comprobante: todo el grafo de documentos
            // cuelga de ella, y el modal que se reutiliza lee de `/sale-notes`.
            return !!row.sale_note_id && !!this.comprobanteEmitible(row);
        },

        nombreComprobante(row) {
            const t = this.comprobanteEmitible(row);

            return t ? (row.documents[t].nombre || "").toLowerCase() : "comprobante";
        },

        emitirNotaVenta(row) {
            const nv = (row.documents || {}).nota_venta;
            if (nv && nv.revisar) {
                this.nvRevisionRow = row;
                this.showNvRevision = true;
                return;
            }
            this.$confirm(
                "Se emitira la nota de venta del pedido " +
                    row.order_id +
                    " por S/ " +
                    row.total +
                    ". Queda como cancelada.",
                "Emitir nota de venta",
                { confirmButtonText: "Emitir", cancelButtonText: "Cancelar" }
            )
                .then(() =>
                    this.$http.post(`/orders/${row.id}/nota-venta`).then(r => {
                        this.$message.success(r.data.message);
                        this.onNotaVentaEmitida(row.id, r.data.sale_note_id);
                    })
                )
                .catch(e => {
                    // El `catch` recoge tambien el «Cancelar» del confirm, que
                    // llega como la cadena 'cancel' y no es un error.
                    if (e === "cancel") return;
                    const d = (e.response && e.response.data) || {};
                    this.$message.error(d.message || "No se pudo emitir.");
                });
        },

        /**
         * Abre el modal de comprobante de Notas de Venta.
         *
         * Se le pasa el `sale_note_id` y el componente se encarga del resto: es
         * literalmente el mismo que usa esa pantalla, sin parametrizar ni
         * clonar. Por eso el pedido necesita la NV primero.
         */
        emitirComprobante(row) {
            this.cpeSaleNoteId = row.sale_note_id;
            this.showCpeDialog = true;
        },

        /**
         * Abre el formulario de Guia de Remision precargado.
         *
         * Dos puntos de partida, y la diferencia importa: si el pedido tiene
         * envio se entra por el, porque `ShipmentDispatchPrefill` resuelve
         * destinatario, direccion de llegada y transportista desde los datos del
         * encargo. Sin envio se entra por la nota de venta, que trae los items.
         *
         * No es una pantalla nuestra y no emite: el operador valida y corrige
         * antes de mandar a SUNAT, que es donde debe estar esa decision.
         */
        generarGuiaRemision(row) {
            const url =
                row.shipment && row.shipment.id
                    ? `/orders/envio/${row.shipment.id}/guia-remision`
                    : `/dispatches/create_new/sale_note/${row.sale_note_id}`;

            window.open(url, "_blank");
        },
        /** El estado lo manda un portal de fuera (misma regla que el servidor). */
        esExterno(row) {
            return row.is_external === undefined ? this.isMarketplace(row) : !!row.is_external;
        },

        textoAnular(row) {
            const pedido = this.puedeAnularPedido(row);
            const envio = !!(row.shipment && !this.esEntregado(row));
            return pedido && envio ? "Anular…" : pedido ? "Anular pedido" : "Anular envío";
        },

        /**
         * Anular pedido o solo su envío. Son cosas distintas: el pedido entero
         * deja de existir y libera stock; el envío se anula para rehacerlo (por
         * ejemplo, si pasa de motorizado a agencia) y el pedido sigue.
         */
        anular(row) {
            const pedido = this.puedeAnularPedido(row);
            const envio = !!(row.shipment && !this.esEntregado(row));
            if (pedido && !envio) return this.anularPedido(row);
            if (envio && !pedido) return this.anularEnvio(row);
            this.$confirm(
                "«Anular pedido»: el pedido completo deja de existir, se libera su stock y se anula su envío si aún no salió. " +
                    "«Solo el envío»: el pedido sigue y se anula su envío para configurarlo de nuevo " +
                    "(por ejemplo, si cambia de motorizado a agencia).",
                "¿Qué quieres anular del pedido #" + (row.order_id || row.id) + "?",
                {
                    confirmButtonText: "Anular pedido",
                    cancelButtonText: "Solo el envío",
                    distinguishCancelAndClose: true,
                    type: "warning",
                }
            )
                .then(() => this.anularPedido(row, true))
                .catch(accion => { if (accion === "cancel") this.anularEnvio(row); });
        },

        puedeAnularPedido(row) {
            return !this.esAnulado(row) && !this.esEntregado(row) && !this.esExterno(row);
        },

        /** Anula el pedido entero: el servidor libera stock y deja la bitácora. */
        anularPedido(row, yaElegido = false) {
            const pagado = Number(row.paid_total || 0) > 0;
            const confirmar = yaElegido && !pagado ? Promise.resolve() : this.$confirm(
                (pagado
                    ? "Este pedido tiene pagos registrados: revísalos o devuélvelos después de anularlo. "
                    : "El pedido no tiene pagos. ") +
                    "Se anula el pedido completo, se libera su stock y se anula su envío si aún no salió. Se puede restaurar después desde el mismo menú.",
                "Anular pedido #" + (row.order_id || row.id),
                { confirmButtonText: "Anular pedido", cancelButtonText: "Cancelar", type: "warning" }
            );
            confirmar
                .then(() => this.$http.post(`/statusOrder/update`, { record: { id: row.id, status_order_id: 5 } }))
                .then(r => {
                    this.$message.success((r.data && r.data.message) || "Pedido anulado.");
                    this.refreshAfterPayment(row.id);
                })
                .catch(e => {
                    if (e === "cancel" || e === "close") return;
                    const m = ((e && e.response && e.response.data) || {}).message;
                    this.$message.error(m || "No se pudo anular el pedido.");
                });
        },

        isMarketplace(row) {
            const ref = (row.reference_payment || "").toUpperCase();
            return ref.startsWith("MARKETPLACE") || row.channel_type === "marketplace";
        },
        marketplaceLabel(row) {
            const ref = (row.reference_payment || "").toUpperCase();
            if (ref.indexOf("FALABELLA") !== -1) return "Saga Falabella";
            if (ref.indexOf("MERCADOLIBRE") !== -1) return "MercadoLibre";
            if (ref.indexOf("TIKTOK") !== -1) return "TikTok Shop";
            if (ref.indexOf("META") !== -1) return "Meta";
            return row.channel_name || "Marketplace";
        },
        formatDate(date) {
            if (!date) return null;
            const parsedDate = moment(date);
            return parsedDate.isValid()
                ? parsedDate.format("DD-MM-YYYY h:mmA")
                : null;
        },
        /**
         * ¿El dinero de este pedido vive en el envío y no en el pedido?
         *
         * Los encargos de `/registro-envio` se espejan como pedido sin líneas y
         * sin importe: su monto (`amount_due`) y sus cobros viven en el ENVÍO,
         * en `shipping_payments`, que es el módulo de pagos bueno. Abrirles el
         * panel de `order_payments` mostraba un formulario vacío mientras había
         * cobros reales del otro lado.
         */
        pagoEnElEnvio(row) {
            return !!(row.shipment && row.shipment.id)
                && (!row.items || !row.items.length)
                && Number(row.total || 0) === 0;
        },
        /**
         * Texto de la accion de rotulado: dice lo que va a pasar de verdad.
         *
         * Un recojo en tienda no lleva rotulo —el servidor redirige al
         * comprobante de entrega— y una segunda impresion es una reimpresion
         * que va a pedir motivo. Llamarlas todas «Imprimir rotulo» hacia que el
         * operador descubriera la diferencia despues de abrir la pestaña.
         */
        openGuide(row) {
            if (this.estaCerrado(row)) {
                return this.$message.warning("Este registro está anulado y no puede modificarse.");
            }
            const url = row.shipment && row.shipment.guide_url;
            if (!url) return;
            window.open(url, "_blank");
        },
        labelActionText(row) {
            const s = row.shipment || {};
            // No va apagado: al tocarlo, printLabel dice qué falta.
            if (s.print_block) return "Rótulo no disponible (ver por qué)";
            if (s.label_kind === "receipt") return "Comprobante de recojo";
            return s.needs_reason
                ? `Reimprimir rótulo (${s.print_count})`
                : "Imprimir rótulo";
        },

        /**
         * Imprime el rotulo del envio del pedido.
         *
         * Reutiliza `printLabel` del modulo de Envios en vez de duplicarlo: ahi
         * viven el conteo de impresiones, el historial, la bitacora, el bloqueo
         * por estado y los formatos. Aqui solo se decide que URL abrir.
         */
        /**
         * Abre la pantalla de impresión DENTRO de Pedidos, como la Nota de
         * Venta: se imprime y se sigue trabajando, sin pestañas sueltas.
         */
        imprimirAqui(url, title) {
            this.impresion = { visible: true, url, title: title || "Imprimir" };
        },

        printLabel(row) {
            const s = row.shipment;
            if (!s) return;

            if (s.print_block) {
                this.$message.warning(s.print_block);
                return;
            }

            // El servidor NO bloquea por datos incompletos: imprime un rotulo
            // igualmente. Por eso se avisa aqui, que es el ultimo momento util
            // — despues el paquete ya sale con una etiqueta sin destino.
            if (s.missing_data && s.missing_data.length) {
                // El mensaje se arma por lineas y se une con un salto real:
                // asi no depende de secuencias de escape, que es donde se
                // rompio la primera version de este aviso.
                const lineas = ["Al envio " + s.code + " le faltan datos para rotular:", ""]
                    .concat(s.missing_data.map(d => "  · " + d))
                    .concat(["", "El rotulo se imprimira igual, pero saldra incompleto. ¿Continuar?"]);

                if (!window.confirm(lineas.join(String.fromCharCode(10)))) return;
            }

            let url = `/orders/envio/${s.id}/rotulo`;

            // La reimpresion exige motivo y queda en el historial. Se pide
            // ANTES de abrir la pestaña: el servidor lo rechazaria igual, pero
            // el operador se encontraria el error en una ventana nueva.
            if (s.needs_reason) {
                const motivo = window.prompt(
                    `El rótulo de ${s.code} ya se imprimió ${s.print_count} vez/veces.
` +
                    `Indica el motivo de la reimpresión (queda registrado):`
                );
                if (motivo === null) return;
                if (!motivo.trim()) {
                    this.$message.warning("Sin motivo no se puede reimprimir.");
                    return;
                }
                url += `?motivo=${encodeURIComponent(motivo.trim())}`;
            }

            this.imprimirAqui(url, "Rótulo " + ((row.shipment && row.shipment.code) || ""));

            // El conteo de impresiones cambia del lado del servidor: sin
            // refrescar, el siguiente clic seguiria creyendo que es la primera.
            this.recargar(row.id);
        },

        /**
         * Tras crear un pedido a mano hay que refrescar todo: la fila nueva, los
         * contadores de los chips y los indicadores. Es la misma recarga que
         * usa cualquier otro cambio, no una especial.
         */
        /**
         * Refresco tras una accion del envio hecha en su propio dialogo.
         * No anuncia nada: el dialogo ya dijo lo que paso, y dos avisos
         * seguidos para la misma accion se leen como si hubieran pasado dos
         * cosas.
         */
        refrescarTrasEnvio(id = null) {
            this.recargar(id);
            this.loadChipCounts();
        },

        /** Devuelve a la vida un envio anulado, con su motivo en la bitacora. */
        restaurarEnvio(row) {
            const c = row.shipment_cancelled;
            if (!c) return;

            this.$prompt(
                "Motivo de la restauración (queda en la bitácora). El envío vuelve " +
                    "al estado en que estaba antes de anularse.",
                "Restaurar envío " + (c.code || ""),
                { confirmButtonText: "Restaurar", cancelButtonText: "Cancelar" }
            )
                .then(({ value }) =>
                    this.$http.post(`/orders/${row.id}/envio/restaurar`, { reason: value || null })
                )
                .then(r => this.trasAccionDeEnvio(r, false, row.id))
                .catch(e => this.trasAccionDeEnvio(e, true));
        },

        /**
         * Quita la guía de Shalom que no se llevó a la agencia. Pide motivo
         * (va a la bitácora) y recuerda anularla en pro.shalom.pe: el API de
         * Shalom no permite anularla.
         */
        /** Lo cobrado del mes para el KPI «Vendido del mes». */
        cargarVentasMes() {
            const d = new Date();
            const hoy = new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
            this.$http
                .get("/orders/ventas", { params: { desde: hoy.slice(0, 8) + "01", hasta: hoy } })
                .then(r => { this.ventasMes = r.data ? r.data.total : null; })
                .catch(() => {});
        },
        alCargarVentas(datos) {
            const hoy = new Date();
            if (datos && datos.desde && datos.desde.slice(8) === "01" && datos.desde.slice(0, 7) === datos.hasta.slice(0, 7)
                && Number(datos.hasta.slice(0, 4)) === hoy.getFullYear() && Number(datos.hasta.slice(5, 7)) === hoy.getMonth() + 1) {
                this.ventasMes = datos.total;
            }
        },
        claveShalom(row) {
            const sh = row.shipment && row.shipment.shalom;
            return sh && sh.has_guide && sh.clave ? sh.clave : null;
        },
        crearGuiaShalom(row) {
            this.shalomOrderId = row.id;
            this.shalomShipmentId = row.shipment ? row.shipment.id : null;
            this.shalomInfo = row.shipment ? row.shipment.shalom : null;
            this.shalomBultos = (row.shipment && row.shipment.package_count) || 1;
            this.shalomTracking = (row.shipment && row.shipment.tracking_number) || null;
            this.showShalomDialog = true;
        },

        subirGuia(row) {
            this.guideOrderId = row.id;
            this.guideCode = row.shipment ? row.shipment.code : "";
            this.showGuideDialog = true;
        },

        /** Anula el envio. El pedido NO se anula: son cosas distintas. */
        anularEnvio(row) {
            this.$prompt(
                "Motivo de la anulación (queda en la bitácora). El pedido no se anula: " +
                    "solo su envío, y puede restaurarse después.",
                "Anular envío " + (row.shipment ? row.shipment.code : ""),
                { confirmButtonText: "Anular envío", cancelButtonText: "Cancelar" }
            )
                .then(({ value }) =>
                    this.$http.post(`/orders/${row.id}/envio/anular`, { reason: value || null, conservar_pedido: true })
                )
                .then(r => this.trasAccionDeEnvio(r, false, row.id))
                .catch(e => this.trasAccionDeEnvio(e, true));
        },

        /**
         * Respuesta comun de las acciones del envio.
         *
         * El servidor responde 200 incluso cuando rechaza —lleva `success:
         * false` y el motivo— porque son reglas de negocio, no errores. Un
         * `cancel` del dialogo llega aqui como rechazo sin respuesta: eso no se
         * anuncia, el operador ya sabe que cancelo.
         */
        trasAccionDeEnvio(r, esError = false, id = null) {
            if (esError) {
                if (!r || !r.response) return;   // cancelo el dialogo
                const d = r.response.data || {};
                this.$message.error(d.message || "No se pudo completar la acción.");
                return;
            }

            const d = (r && r.data) || {};

            if (d.success === false) {
                this.$message({ type: "warning", message: d.message, duration: 7000 });
                return;
            }

            this.$message.success(d.message || "Hecho.");
            this.recargar(id);
            this.loadChipCounts();
        },

        editarPedido(orderId) {
            this.manualCopyOf = null;
            this.manualOrderId = orderId;
            this.showManualDialog = true;
        },
        /** Abre el alta con los datos del pedido copiados: el original no se toca. */
        duplicarPedido(orderId) {
            this.manualOrderId = null;
            this.manualCopyOf = orderId;
            this.showManualDialog = true;
        },
        /**
         * Alta y edicion manual comparten dialogo, y los dos caminos devuelven
         * el pedido: `id` llega siempre. Es lo que permite que un pedido RECIEN
         * CREADO tampoco haya que buscarlo a mano — aunque el orden lo mande a
         * la pagina 3.
         */
        /**
         * El pedido manual ya existe.
         *
         * El alta rehecha pregunta el destino DENTRO de su propio formulario y
         * lo guarda ella contra `POST /orders/{order}/envio` —el mismo
         * endpoint, el mismo buscador de ubigeo y el mismo catalogo de
         * agencias que «Configurar envio», no una segunda forma de
         * registrarlo—, asi que llega con `envio` en null y no hay nada que
         * encadenar.
         *
         * El parametro se conserva porque otros caminos si lo usan: un pedido
         * creado sin destino se sigue pudiendo mandar a ese formulario.
         */
        onManualCreated(id = null, envio = null) {
            this.manualOrderId = null;
            this.manualCopyOf = null;
            this.recargar(id);
            this.loadChipCounts();
            this.loadStats();

            if (id && envio) {
                this.shipmentOrderId = id;
                this.shipmentDeliveryType = envio.delivery_type || null;
                this.showShipmentDialog = true;
            }
        },

        clickPayments(orderId) {
            const row = (this.currentRecords || []).find(r => r.id === orderId);

            // El guard va AQUI y no solo en la lista de `runAction`: los dos
            // chips de la columna Cobro llaman a este metodo directo con
            // `@click.stop`, asi que por ahi el panel se abria igual. Es el
            // mismo patron que ya habia pasado con los chips de Docs.
            if (row && this.estaCerrado(row)) {
                return this.$message.warning(
                    this.esAnulado(row)
                        ? "Este pedido está anulado: no admite cobros."
                        : "El envío de este pedido está anulado: no admite cobros. Restáuralo o configura uno nuevo."
                );
            }

            // Antes esto abria la pantalla de Envios en otra pestaña. Era
            // correcto en cuanto a la fuente de verdad —el dinero del encargo
            // vive en shipping_payments— pero sacaba al operador del listado y
            // le hacia perder filtros, pagina y posicion.
            //
            // Ahora se queda aqui: el panel es el mismo, solo cambia a donde
            // apunta. Detras, `shipment_payments` es un ADAPTADOR que reenvia
            // al modulo de Envios, asi que las reglas de cobro —codigo de
            // operacion, duplicados, tope contra el saldo, Finanzas— siguen
            // estando en un unico sitio.
            if (row && this.pagoEnElEnvio(row)) {
                this.paymentsResource   = "shipment_payments";
                this.paymentsForeignKey = "shipment_id";
                this.paymentsFileType   = "shipments";
                this.paymentsRecordId   = row.shipment.id;
                this.paymentsTitle      = `Pagos del encargo ${row.shipment.code || ""}`.trim();
            } else {
                this.paymentsResource   = "order_payments";
                this.paymentsForeignKey = "order_id";
                this.paymentsFileType   = "orders";
                this.paymentsRecordId   = orderId;
                this.paymentsTitle      = "Pagos del pedido";
            }

            this.paymentsOrderId    = orderId;
            this.showPaymentsDialog = true;
        },
        // El saldo cambio: se refresca la fila y tambien los contadores, que
        // dependen del estado de pago (un pedido que se salda deja de estar
        // "por confirmar").
        /**
         * Un cobro cambio. Se refresca ESA fila, no la tabla.
         *
         * Antes esto llamaba a `refreshAfterPayment()`, que dispara tres
         * peticiones —filas, chips y KPI— y devuelve la tabla a la primera
         * pagina perdiendo el scroll. Registrar el cobro de un pedido no tiene
         * por que mover los otros diecinueve de la pantalla.
         *
         * Los contadores SI se recargan cuando el pedido AVANZO de estado: ahi
         * los chips cambian de verdad. Si solo cambio el dinero, no.
         */
        onPaymentsUpdated(respuesta) {
            const id = respuesta && respuesta.order_id;

            if (!id) {
                // Cobro de un envio sin pedido identificable: se cae al
                // comportamiento de antes en vez de no refrescar nada.
                this.refreshAfterPayment();
                return;
            }

            this.refrescarFila(id);

            if (respuesta.advanced) {
                this.loadChipCounts();
                this.loadStats();
            }
        },

        /** Tras verificar o rechazar: la misma fila, no la tabla entera. */
        onVerificationChanged(respuesta) {
            this.onPaymentsUpdated(respuesta);
        },

        /**
         * Recarga la tabla y deja el ojo puesto en un pedido concreto.
         *
         * Es el reemplazo de `this.$refs.ordersTable.getRecords()` a secas en
         * todos los sitios donde se acaba de tocar UN pedido. La recarga ya
         * conservaba filtros, orden y pagina —los guarda el DataTable—, pero
         * repinta las 20 filas y el pedido editado puede haberse movido de
         * sitio: si cambio el estado y el listado esta ordenado por estado, sale
         * en otra posicion y el operador no tiene forma de saber cual era.
         *
         * Sin `id` se comporta exactamente como antes (recargas de bloque, como
         * las acciones masivas, donde no hay una fila que destacar).
         */
        recargar(id = null) {
            if (id) this.enfocar(id);

            const dt = this.$refs.ordersTable;
            if (dt) dt.getRecords();
        },

        /** Marca que pedido hay que buscar en cuanto vuelvan las filas. */
        enfocar(id) {
            this.enfoque = { id: Number(id), intentos: 0 };
        },

        /**
         * Busca el pedido enfocado y decide que hacer con el.
         *
         * Tres desenlaces, y los tres tienen que ser distinguibles para el
         * operador:
         *
         *   · esta en esta pagina  → se va a el y se resalta
         *   · esta en otra pagina  → se salta a esa pagina y se vuelve a entrar
         *   · ya no cumple filtros → se dice con esas palabras
         *
         * El tercero es el que importa: sin el, un pedido que sale del filtro al
         * guardarlo simplemente desaparece de la pantalla y parece que el cambio
         * no se guardo.
         */
        localizarEnfoque() {
            const id = this.enfoque.id;
            if (!id) return;

            // Se busca por ID y nunca por posicion: el orden es justo lo que
            // puede haber cambiado al guardar.
            if ((this.currentRecords || []).some(r => Number(r.id) === id)) {
                this.enfoque = { id: null, intentos: 0 };
                this.irAFila(id);
                return;
            }

            const dt = this.$refs.ordersTable;

            // Ya se salto de pagina una vez y sigue sin aparecer. Puede pasar si
            // otro usuario movio pedidos entre las dos consultas. Se corta aqui
            // para no recargar en bucle.
            if (!dt || this.enfoque.intentos >= 1) {
                this.enfoque = { id: null, intentos: 0 };
                this.$message({
                    type: "warning",
                    duration: 7000,
                    message: "El pedido se guardó, pero no se pudo ubicar en los resultados actuales.",
                });
                return;
            }

            // La posicion solo la sabe el servidor: el navegador tiene una
            // pagina de 20 filas y no puede distinguir «esta en la pagina 4» de
            // «ya no cumple el filtro». Se le mandan los MISMOS parametros con
            // los que el DataTable acaba de pedir las filas.
            this.$http
                .get(`/orders/locate/${id}?${dt.getQueryParameters()}`)
                .then(r => {
                    const d = (r && r.data) || {};

                    if (!d.found) {
                        this.enfoque = { id: null, intentos: 0 };
                        this.$message({
                            type: "warning",
                            duration: 9000,
                            message:
                                "El pedido se actualizó correctamente, pero ya no cumple " +
                                "con los filtros seleccionados.",
                        });
                        return;
                    }

                    this.enfoque.intentos += 1;
                    dt.pagination.current_page = d.page;
                    // Al volver, `onRecordsChanged` entra aqui otra vez y esta
                    // vez el pedido SI esta entre las filas.
                    dt.getRecords();
                })
                .catch(() => {
                    // El pedido se guardo igual; lo unico que se pierde es el
                    // salto. No se molesta al operador con un error por eso.
                    this.enfoque = { id: null, intentos: 0 };
                });
        },

        /**
         * Lleva la pantalla hasta la fila y la resalta unos segundos.
         *
         * `inline: "nearest"` no es decoracion: la tabla vive dentro de un
         * contenedor con scroll horizontal y sin eso el navegador tambien la
         * desplaza de lado, que es otro salto que nadie pidio.
         */
        irAFila(id) {
            const fila = document.querySelector(`tr[data-order-id="${id}"]`);
            if (!fila) return;

            if (fila.scrollIntoView) {
                fila.scrollIntoView({ behavior: "smooth", block: "center", inline: "nearest" });
            }

            this.resaltar(id);
        },

        /** Resaltado temporal. Se apaga solo, o con la siguiente recarga. */
        resaltar(id) {
            clearTimeout(this.resaltadoTimer);
            this.resaltadoId = Number(id);
            this.resaltadoTimer = setTimeout(() => {
                this.resaltadoId = null;
            }, 6000);
        },

        apagarResaltado() {
            clearTimeout(this.resaltadoTimer);
            this.resaltadoId = null;
        },

        /**
         * Sustituye una fila del listado por su version fresca.
         *
         * La fila se pide al servidor y no se parchea a mano: los documentos,
         * el estado economico y el bloque logistico los resuelve PHP, y
         * recalcularlos aqui seria tener dos verdades. Si la peticion falla no
         * se toca nada — mejor una fila vieja que una fila en blanco.
         */
        refrescarFila(id) {
            const dt = this.$refs.ordersTable;
            if (!dt) return;

            this.$http
                .get(`/orders/row/${id}`)
                .then(r => {
                    const fila = r.data && r.data.data;
                    if (!fila) return;

                    const reemplazar = lista => {
                        const i = (lista || []).findIndex(x => x.id === fila.id);
                        // `splice` y no asignacion por indice: Vue 2 no detecta
                        // `arr[i] = x` y la fila no se repintaria.
                        if (i !== -1) lista.splice(i, 1, fila);
                    };

                    reemplazar(dt.records);
                    reemplazar(this.currentRecords);

                    // La fila no se movio —aqui no se recarga la tabla— pero el
                    // operador igual necesita ver CUAL cambio, sobre todo si el
                    // panel de cobros le tapaba media pantalla.
                    this.$nextTick(() => this.irAFila(fila.id));
                })
                .catch(() => {
                    // Silencio a proposito: el cobro SI se guardo, y un fallo
                    // aqui solo significa que la fila no se refresco.
                });
        },
        /**
         * Tras emitir la nota de venta desde el pedido se abre el modal de
         * imprimir/descargar (el mismo de Notas de Venta), como pasa al
         * emitirla desde esa pantalla. Antes solo salía el mensaje y había que
         * ir a buscarla.
         */
        onNotaVentaEmitida(orderId, saleNoteId) {
            this.refrescarTrasEnvio(orderId);
            if (saleNoteId) this.clickOptions(saleNoteId);
        },
        clickOptions(recordId) {
            this.documentNewId = recordId;
            this.statusDocument.send = "";
            this.resource_options = "sale-notes";
            this.showDialogOptions = true;
        },
        async clickDownload(row) {
            await this.$http
                .get(`/documents/search/externalId/${row}`)
                .then(response => {
                    this.documentNewId = response.data.id;
                });
            this.statusDocument.send = "";
            this.resource_options = "documents";
            this.showDialogOptions = true;
        },
        applyMpFilter(key) {
            this.mpFilter = key;
            var dt = this.$refs.ordersTable;
            if (!dt) return;
            // Inyecta el filtro en la consulta del DataTable (se hace spread de
            // search en getQueryParameters) y recarga desde el server.
            // `chip` es el parámetro unificado; `mp_filter` se limpia para que
            // un chip antiguo guardado no se quede aplicado por debajo.
            dt.search.chip = key === "all" ? null : key;
            dt.search.mp_filter = null;
            dt.pagination.current_page = 1;
            dt.getRecords();
        },

        /**
         * Filtros logísticos (modalidad y antigüedad).
         * Se recalculan los contadores porque acotan la base de los chips.
         */
        applyLogisticFilters() {
            this.pushFilters();
        },

        /**
         * Crea un lote de impresión con los pedidos seleccionados.
         *
         * El backend traduce pedidos → envíos y descarta los que no son
         * elegibles; aquí solo se informa el resultado, incluido qué pedidos
         * quedaron fuera por no tener envío configurado (que es accionable:
         * hay que configurárselo).
         */
        async bulkCreatePrintBatch() {
            if (!this.selectedIds.length) return;

            try {
                const { data } = await this.$http.post("/orders/print-batch", {
                    order_ids: this.selectedIds,
                    format: "a4",
                });

                if (data.print_url) {
                    // En el diálogo de impresión de Pedidos: no hay ventana que
                    // el navegador pueda bloquear, y el operador no sale de aquí.
                    this.imprimirAqui(data.print_url, "Lote " + (data.batch_code || ""));
                }

                // El aviso va ANTES de recargar: lee los códigos de pedido de
                // las filas que se ven ahora.
                if (this.batchLeftovers(data)) {
                    this.showBatchLeftovers(data.message, data, "warning");
                } else {
                    this.$message.success(data.message);
                }

                this.selectedIds = [];
                this.$refs.ordersTable.getRecords();
                this.loadChipCounts();
            } catch (e) {
                const body = (e.response && e.response.data) || {};
                if (this.batchLeftovers(body)) {
                    this.showBatchLeftovers("No se pudo crear el lote.", body, "error");
                } else {
                    this.$message.error(body.message || "No se pudo crear el lote.");
                }
            }
        },

        /** ¿La respuesta del lote trae pedidos que quedaron fuera? */
        batchLeftovers(data) {
            return (
                Object.keys(data.skipped || {}).length > 0 ||
                (data.orders_without_shipment || []).length > 0 ||
                data.over_limit > 0
            );
        },

        /**
         * Lista, uno por uno, los pedidos que no entraron al lote y por qué.
         * Antes el aviso decía «creado con 2 envío(s)» cuando se habían
         * elegido 10, sin explicar los otros 8.
         */
        showBatchLeftovers(title, data, type) {
            const h = this.$createElement;
            const lines = [];

            Object.keys(data.skipped || {}).forEach(code => {
                lines.push(code + ": " + data.skipped[code]);
            });

            const sinEnvio = data.orders_without_shipment || [];
            if (sinEnvio.length) {
                const codes = sinEnvio.map(id => {
                    const row = (this.currentRecords || []).find(r => Number(r.id) === Number(id));
                    return "#" + (row && row.order_id ? row.order_id : id);
                });
                lines.push(
                    "Sin envío configurado (" + sinEnvio.length + "): " + codes.join(", ") +
                        ". Configúrale el envío o pide al cliente que llene sus datos."
                );
            }

            if (data.over_limit > 0) {
                lines.push(
                    data.over_limit + " pedido(s) no se procesaron: el lote admite 200 como máximo."
                );
            }

            this.$alert(
                h("div", [
                    h("p", { style: "margin:0 0 8px" }, data.success ? data.message : title),
                    h("p", { style: "margin:0 0 6px;font-weight:600" }, "Quedaron fuera:"),
                    h(
                        "ul",
                        { style: "margin:0;padding-left:18px;max-height:260px;overflow:auto" },
                        lines.map(l => h("li", l))
                    ),
                ]),
                data.success ? "Lote creado" : "Lote no creado",
                { confirmButtonText: "Entendido", type }
            );
        },

        /**
         * Copia el enlace público para que el cliente complete sus datos de
         * entrega. El token es el `external_id` del pedido, así que el enlace
         * cae SIEMPRE sobre ese pedido y no puede crear uno nuevo.
         */
        /** Solo antes de que salga de la tienda (el servidor lo vuelve a comprobar). */
        puedeEsperar(row) {
            return [1, 2, 3].indexOf(Number(row.status_order_id)) !== -1;
        },

        /**
         * En espera = el cliente sigue agregando productos: los días hábiles no
         * corren y no se rotula. «Listo para enviar» arranca el reloj desde hoy.
         */
        cambiarEspera(row, hold) {
            const pedir = hold
                ? this.$confirm(
                    "El cliente seguirá agregando productos. Mientras tanto los días hábiles no corren " +
                        "y no se imprime el rótulo. Cuando avise que ya no pide más, márcalo «Listo para enviar».",
                    "Acumular productos",
                    { confirmButtonText: "Poner en espera", cancelButtonText: "Cancelar" }
                )
                : this.$confirm(
                    "El cliente ya no agrega más productos. Los días hábiles empiezan a contar desde hoy " +
                        "y ya se puede preparar y rotular.",
                    "Listo para enviar",
                    { confirmButtonText: "Listo para enviar", cancelButtonText: "Cancelar" }
                );
            pedir
                .then(() => this.$http.post(`/orders/${row.id}/envio/espera`, { hold }))
                .then(r => this.trasAccionDeEnvio(r, false, row.id))
                .catch(e => this.trasAccionDeEnvio(e, true));
        },

        /** El paquete ya salió de la tienda: nada que postergar. */
        yaSalio(row) {
            const st = (row.shipment && row.shipment.status) || "";
            return ["despachado", "en_agencia", "en_ruta", "en_camino", "entregado", "listo_recojo", "anulado", "enviado"].indexOf(st) !== -1;
        },

        /**
         * Postergar: pagado y rotulado, pero se despacha más adelante (p. ej.
         * «de aquí a 15 días»). Los días hábiles no corren hasta reanudarlo.
         */
        postergarDespacho(row) {
            this.$prompt(
                "El pedido queda en espera hasta nuevo aviso: no cuenta como vencido. "
                    + "Cuando toque enviarlo, usa «Reanudar despacho».",
                "Postergar despacho",
                {
                    confirmButtonText: "Postergar",
                    cancelButtonText: "Cancelar",
                    inputPlaceholder: "Motivo (opcional). Ej.: el cliente lo pide para el 15/11",
                    inputValidator: v => !v || v.length <= 200 || "Máximo 200 caracteres.",
                }
            )
                .then(({ value }) => this.$http.post(`/orders/${row.id}/envio/espera`, { hold: true, postergar: true, motivo: value || null }))
                .then(r => this.trasAccionDeEnvio(r, false, row.id))
                .catch(e => { if (e !== "cancel") this.trasAccionDeEnvio(e, true); });
        },

        postergarTrasAnular(row) {
            this.$prompt(
                "El envío anulado se reabre en espera, sin rótulo ni guía, con los datos y pagos del cliente. "
                    + "Cuando toque enviarlo, usa «Reanudar despacho».",
                "Postergar (hasta nuevo aviso)",
                {
                    confirmButtonText: "Postergar",
                    cancelButtonText: "Cancelar",
                    inputPlaceholder: "Motivo (opcional). Ej.: el cliente lo quiere para diciembre",
                    inputValidator: v => !v || v.length <= 200 || "Máximo 200 caracteres.",
                }
            )
                .then(({ value }) => this.$http.post(`/orders/${row.id}/envio/postergar`, { motivo: value || null }))
                .then(r => this.trasAccionDeEnvio(r, false, row.id))
                .catch(e => { if (e !== "cancel") this.trasAccionDeEnvio(e, true); });
        },

        // Envío por Shalom que llegó sin oficina: en vez de elegirla el
        // supervisor, se le manda al cliente un enlace donde solo la toca.
        // Con teléfono abre WhatsApp con el mensaje listo; sin él, copia.
        pedirOficina(row) {
            const s = row.shipment || {};
            const url = window.location.origin + "/pedido/" + row.external_id + "/oficina";
            const texto = "Hola, para enviar tu pedido " + (s.code || "") + " por Shalom necesitamos "
                + "que elijas la oficina donde lo recogerás. Tócala aquí: " + url;
            let tel = String(s.phone || "").replace(/\D/g, "");
            if (tel.length === 9) tel = "51" + tel;
            if (tel.length >= 11) {
                window.open("https://wa.me/" + tel + "?text=" + encodeURIComponent(texto), "_blank");
                return;
            }
            return this.copyLink(url, "Enlace para elegir oficina");
        },

        /** Dónde está el paquete, en palabras del cliente (ShipmentTimeline). */
        copyTrackingLink(row) {
            return this.copyLink(
                window.location.origin + "/envio/seguimiento?code=" + encodeURIComponent(row.shipment.code),
                "Enlace de seguimiento"
            );
        },

        copyShippingLink(row) {
            return this.copyLink(
                window.location.origin + "/pedido/" + row.external_id + "/datos-envio",
                "Enlace de datos de envío"
            );
        },

        async copyLink(url, titulo) {
            try {
                // `clipboard` no existe fuera de HTTPS/localhost: sin el
                // fallback el operador se queda sin enlace y sin explicación.
                if (navigator.clipboard && window.isSecureContext) {
                    await navigator.clipboard.writeText(url);
                } else {
                    const helper = document.createElement("textarea");
                    helper.value = url;
                    helper.style.position = "fixed";
                    helper.style.opacity = "0";
                    document.body.appendChild(helper);
                    helper.select();
                    document.execCommand("copy");
                    document.body.removeChild(helper);
                }
                this.$message.success("Enlace copiado. Envíaselo al cliente.");
            } catch (e) {
                this.$alert(url, titulo, {
                    confirmButtonText: "Cerrar",
                });
            }
        },

        /** Abre el historial unificado del pedido. */
        openTimeline(row) {
            this.timelineOrderId = row.id;
            this.showTimelineDialog = true;
        },

        /** Abre la pestaña de envío del pedido. */
        openShipment(row) {
            this.shipmentOrderId = row.id;
            // Desde el listado no se impone modalidad: la trae el envio, o la
            // elige el operador en el formulario.
            this.shipmentDeliveryType = null;
            this.showShipmentDialog = true;
        },

        /** Tras configurar el envío, la fila debe reflejarlo sin recargar. */
        onShipmentSaved() {
            this.recargar(this.shipmentOrderId || null);
            this.loadChipCounts();
        },

        /** Texto del destino para la columna de entrega. */
        shipmentDestination(row) {
            const s = row.shipment;
            if (!s) return "";
            return s.destination || "—";
        },
        /**
         * Filtros que POSEE esta pantalla: periodo, origen y logistica. Son los
         * que pushFilters() vuelca sobre `dt.search`. Los chips y los KPI NO
         * los consumen directamente — para eso esta countsParams().
         */
        invoiceDateParams() {
            const custom = this.dateRange === "custom";
            return {
                range: custom ? null : this.dateRange || null,
                date_type: this.dateType,
                date_from: custom ? (this.invoiceDateRange || [])[0] || null : null,
                date_to: custom ? (this.invoiceDateRange || [])[1] || null : null,
                order_source: this.orderSource,
                channel_id: this.channelFilter || null,
                delivery_type: this.deliveryTypeFilter || null,
                aging: this.agingFilter || null,
            };
        },

        /**
         * Filtros de los chips y los KPI: EXACTAMENTE los de la tabla, menos el
         * chip activo (el numero de un chip debe ser lo que veras al pulsarlo).
         *
         * Se leen de `dt.search`, que es donde vive el estado real de la
         * consulta, y no solo de los filtros de esta pantalla: la busqueda del
         * DataTable tambien acota la tabla, y contarla aparte hacia que los
         * chips siguieran mostrando el histórico completo mientras la tabla
         * mostraba un cliente.
         *
         * `chip`/`mp_filter` se excluyen a proposito. `warehouse_id` viaja
         * porque la tabla lo manda: si los dos no mandan lo mismo, el numero
         * del chip vuelve a mentir.
         */
        countsParams() {
            const dt = this.$refs.ordersTable;
            const propios = this.invoiceDateParams();
            if (!dt) return propios;

            const heredados = Object.assign({}, dt.search);
            delete heredados.chip;
            delete heredados.mp_filter;

            return Object.assign(heredados, propios, {
                warehouse_id: dt.warehouse_id,
            });
        },

        /** Vuelca los filtros actuales en la tabla y recarga todo. */
        pushFilters() {
            this.ultimaBusqueda = this.q;
            const dt = this.$refs.ordersTable;
            if (!dt) return;

            Object.assign(dt.search, this.invoiceDateParams());

            // La busqueda viaja por el mismo canal que usaba el buscador del
            // DataTable: la columna `search` es «buscar en todo» en
            // `OrderController::columns()`. No se inventa un parametro nuevo.
            dt.search.column = "search";
            dt.search.value = this.q ? this.q.trim() : null;

            // Parametros propios y no `sort_field`: ese lo manda el DataTable
            // siempre con `id`, y honrarlo cambiaria el orden por defecto sin
            // que nadie lo hubiera pedido. Ver `OrderController::applyOrderSort`.
            dt.search.estado_pago = this.estadoPago || null;
            dt.search.orden = this.orden;
            dt.search.orden_dir = this.ordenDir;

            dt.pagination.current_page = 1;
            dt.getRecords();
            this.loadChipCounts();
            this.loadStats();
        },

        applyDateFilters() {
            // Al elegir "personalizado" todavía no hay fechas: no se recarga
            // hasta que el usuario elija el rango, o se perdería el filtro
            // anterior mostrando el histórico completo sin haberlo pedido.
            if (this.dateRange === "custom" && !(this.invoiceDateRange || []).length) return;
            this.pushFilters();
        },

        /**
         * Eligió un rango rápido: manda ese y se vacían los días.
         *
         * Los dos controles están siempre a la vista, así que hay que dejar
         * claro cuál manda. Vaciar el calendario lo dice sin escribirlo:
         * mientras muestre «Desde / Hasta», no está filtrando por días.
         */
        cambiarRangoRapido() {
            if (this.dateRange !== "custom") this.invoiceDateRange = [];

            this.applyDateFilters();
        },

        /**
         * Eligió días concretos: manda eso, aunque sean el mismo dos veces.
         *
         * El desplegable pasa a «Personalizado…» solo, para que no se quede
         * diciendo «Este mes» mientras la tabla muestra un martes. Y al
         * limpiar el calendario vuelve al histórico, que es lo que el aspa
         * promete.
         */
        cambiarDias(valor) {
            this.dateRange = (valor || []).length ? "custom" : "";

            this.applyDateFilters();
        },

        clearFilters() {
            this.dateRange = "";
            this.dateType = "order";
            this.invoiceDateRange = [];
            this.deliveryTypeFilter = "";
            this.agingFilter = "";
            this.orderSource = "all";
            this.channelFilter = null;
            this.q = "";
            this.estadoPago = "";
            this.orden = "fecha";
            this.ordenDir = "desc";
            this.pushFilters();
        },

        /**
         * Abre la verificacion de cobros.
         *
         * Apunta a la tabla donde vive el dinero de ESTE pedido: en un encargo
         * logistico son los cobros del envio, no los del pedido. Misma regla
         * que usa el panel de pagos.
         */
        verificarCobros(row) {
            const enElEnvio = this.pagoEnElEnvio(row);
            this.verifyTipo = enElEnvio ? "shipment" : "order";
            this.verifyRecordId = enElEnvio ? row.shipment.id : row.id;
            this.showVerifyDialog = true;
        },

        /**
         * Enciende o apaga una columna, y lo recuerda.
         *
         * Va a `localStorage` y no al servidor: es una preferencia de quien
         * mira, no un dato del negocio, y guardarla en la base obligaria a una
         * tabla, una migracion y un endpoint para algo que solo importa en este
         * navegador. Se lee dentro de un try: en una ventana privada o con las
         * cookies bloqueadas, `localStorage` LANZA en vez de devolver null, y
         * eso tumbaria el arranque del componente entero.
         */
        alternarColumna(clave) {
            this.$set(this.columnas, clave, !this.columnas[clave]);
            this.guardarColumnas();
        },

        /**
         * De donde sale el valor de cada columna opcional.
         *
         * Lo usa el aviso «sin datos». La celda no lo comparte porque cada
         * una formatea lo suyo —etiqueta, importe, semaforo—, asi que al
         * anadir una columna hay que tocar los dos sitios: la celda y este
         * mapa. Si se olvida el mapa, el aviso no aparece; si se olvida al
         * reves, el aviso miente. La segunda es la que hace dano.
         */
        valorColumna(row, clave) {
            const s = row.shipment || {};

            switch (clave) {
                case "canal":      return row.channel_name;
                case "tienda":     return row.warehouse_description;
                case "vendedor":   return row.seller_name;
                case "pagado":     return row.paid_total > 0 ? row.paid_total : null;
                case "saldo":      return row.pending_total;
                case "medio":      return row.reference_payment;
                case "fpago":      return row.paid_at;
                case "entrega":    return s.delivery_short;
                case "destino":    return s.destination;
                case "agencia":    return s.agency;
                case "motorizado": return s.courier_name;
                case "tracking":   return s.tracking_number;
                case "prioridad":  return s.priority_label;
                case "antiguedad": return s.aging_days;
                case "fdespacho":  return row.dispatched_at;
                case "fentrega":   return row.delivered_at;
                default:           return undefined;
            }
        },

        /**
         * ¿Esta columna saldria vacia con lo que hay en pantalla?
         *
         * Se mira la PAGINA cargada, no la base entera: preguntarselo al
         * servidor por cada una de las diecinueve columnas seria mucho pedir
         * para un aviso. Con la lista vacia no se afirma nada — no hay filas
         * de las que deducirlo.
         */
        columnaSinDatos(clave) {
            const filas = this.currentRecords || [];
            if (!filas.length) return false;

            const v = this.valorColumna(filas[0], clave);
            if (v === undefined) return false;   // columna sin dato mapeado

            return !filas.some(row => {
                const val = this.valorColumna(row, clave);
                return val !== null && val !== undefined && val !== "";
            });
        },

        /** Un unico sitio que escribe la preferencia. */
        guardarColumnas() {
            try {
                window.localStorage.setItem(
                    "ord.columnas",
                    JSON.stringify(this.columnas)
                );
            } catch (e) {
                // Sin persistencia, pero la sesion actual sigue funcionando.
            }
        },

        /**
         * Los tres atajos del panel.
         *
         * «Mostrar todas» respeta el modulo: encender las logisticas en un
         * tenant sin envios llenaria la tabla de columnas vacias.
         */
        columnasTodas() {
            this.columnasOpcionales.forEach(col => {
                if (col.log && !this.shipping) return;
                this.$set(this.columnas, col.key, true);
            });
            this.guardarColumnas();
        },

        /** Deja solo las que vienen puestas de fabrica. */
        columnasSoloBase() {
            this.columnasOpcionales.forEach(col => {
                this.$set(this.columnas, col.key, !!col.base);
            });
            this.guardarColumnas();
        },

        /** Como Ocultar opcionales, pero ademas OLVIDA lo guardado. */
        columnasReset() {
            this.columnasSoloBase();
            try {
                window.localStorage.removeItem("ord.columnas");
            } catch (e) {
                // Nada que limpiar si el navegador no deja leer.
            }
        },

        /** Recupera las columnas guardadas, si las hay y si se pueden leer. */
        cargarColumnas() {
            try {
                const guardado = window.localStorage.getItem("ord.columnas");
                if (!guardado) return;

                const datos = JSON.parse(guardado);

                // Solo se aceptan las claves que EXISTEN hoy: un `localStorage`
                // viejo con una columna que ya se quito no debe resucitarla.
                this.columnasOpcionales.forEach(c => {
                    if (typeof datos[c.key] === "boolean") {
                        this.$set(this.columnas, c.key, datos[c.key]);
                    }
                });
            } catch (e) {
                // Se queda con todas visibles, que es el valor por defecto.
            }
        },

        /**
         * Descarga el listado filtrado.
         *
         * Se navega en vez de pedirlo por axios: la respuesta es un fichero y
         * el navegador ya sabe guardarlo. Con axios habria que montar un blob y
         * un enlace temporal para acabar en lo mismo.
         */
        exportar() {
            const dt = this.$refs.ordersTable;
            const params = new URLSearchParams();

            if (dt && dt.search) {
                Object.keys(dt.search).forEach(k => {
                    const v = dt.search[k];
                    if (v !== null && v !== undefined && v !== "") params.append(k, v);
                });
            }

            params.append("warehouse_id", (dt && dt.warehouse_id) || "all");

            window.open("/orders/export?" + params.toString(), "_blank");
        },

        /**
         * Abre una de las cuatro pantallas de apoyo del envio.
         *
         * Las URL cuelgan de `orders/` y ya no de `registro-envio/`: mismo
         * controlador y mismas vistas, lo que cambia es la puerta. Cuando el
         * prefijo viejo desaparezca, estas cuatro no se enteran.
         */
        irA(destino) {
            const rutas = {
                tienda: "/orders/config-envios",
                motorizado: "/orders/reparto-domicilio",
                tablero: "/orders/tablero-logistico",
                lotes: "/orders/print-batches",
            };

            if (destino === "shalom") {
                this.shippingSettingsVisible = true;
                return;
            }
            if (rutas[destino]) window.open(rutas[destino], "_blank");
        },

        /**
         * Ordena por el que lleva mas tiempo esperando.
         *
         * Es el orden que pide la operacion: lo urgente no es lo ultimo que
         * entro, es lo que lleva mas dias sin salir. Un segundo clic lo
         * devuelve a «mas recientes».
         */
        masAntiguosPrimero() {
            const yaEsta = this.orden === "fecha" && this.ordenDir === "asc";
            this.orden = "fecha";
            this.ordenDir = yaEsta ? "desc" : "asc";
            this.pushFilters();
        },

        /** Filtra por antiguedad. Un segundo clic en el mismo lo quita. */
        verAntiguedad(cual) {
            this.agingFilter = this.agingFilter === cual ? "" : cual;
            this.applyLogisticFilters();
        },

        /**
         * Quita un filtro desde su chip.
         *
         * Cada uno vuelve a su valor NEUTRO, que no siempre es la cadena vacia
         * —`orderSource` es «all» y `dateType` es «order»—; ponerlos a "" los
         * dejaria en un estado que el backend no reconoce.
         */
        quitarFiltro(clave) {
            const neutro = {
                q: "",
                estadoPago: "",
                orderSource: "all",
                channelFilter: null,
                dateRange: "",
                dateType: "order",
                deliveryTypeFilter: "",
                agingFilter: "",
            };

            if (!(clave in neutro)) return;

            this[clave] = neutro[clave];

            // Quitar «personalizado» tiene que llevarse las fechas con el, o
            // seguirian filtrando sin que nada lo diga.
            if (clave === "dateRange") this.invoiceDateRange = [];

            // Y quitar el grupo se lleva el canal: el segundo nivel no existe
            // sin el primero, y quedaria filtrando un canal invisible.
            if (clave === "orderSource") this.channelFilter = null;

            this.pushFilters();
        },

        /** Buscar. Vuelve siempre a la pagina 1: buscar en la 4 no tiene sentido. */
        applySearch() {
            clearTimeout(this.buscarTimer);
            this.pushFilters();
        },
        applyOrderSource() {
            this.pushFilters();
        },

        /**
         * Cambia de grupo de origen.
         *
         * Pulsar el grupo que ya esta activo lo suelta y vuelve a «Todos»: es lo
         * que el operador espera de un boton que se queda hundido, y evita tener
         * que buscar «Todos» para deshacer.
         */
        elegirOrigen(clave) {
            this.orderSource = this.orderSource === clave && clave !== "all" ? "all" : clave;
            // El canal pertenece al grupo: al cambiar de grupo deja de aplicar.
            this.channelFilter = null;
            this.pushFilters();
        },

        /** Segundo nivel: un canal concreto del grupo, o todos (null). */
        elegirCanal(id) {
            this.channelFilter = this.channelFilter === id ? null : id;
            this.pushFilters();
        },

        /**
         * Contadores de los botones de origen.
         *
         * Se piden SIN `order_source` ni `channel_id`: los numeros tienen que
         * decir cuantos pedidos hay en cada origen con los demas filtros puestos,
         * no cuantos quedan del origen ya elegido —eso dejaria el otro boton a
         * cero, que se lee como «aqui no hay nada». El backend tambien ignora
         * `order_source` por si acaso; la doble guarda es barata.
         */
        loadSourceCounts() {
            const params = Object.assign({}, this.countsParams());
            delete params.order_source;
            delete params.channel_id;

            this.$http
                .get(`/orders/source-counts`, { params })
                .then(response => {
                    this.sourceCounts = response.data || {};
                })
                .catch(error => {
                    // Los botones siguen funcionando sin contador: lo que no se
                    // puede hacer es dejarlos con el numero anterior, que
                    // afirmaria algo falso sobre los filtros de ahora.
                    this.sourceCounts = {};
                    console.error("[pedidos] fallo al contar los origenes", error);
                });
        },
        canDownloadLabel(row) {
            // Solo pedidos de Saga ya despachables tienen rótulo en Saga.
            return (
                this.isSagaOrder(row) &&
                ["ready_to_ship", "shipped", "delivered"].indexOf(
                    row.mp_status
                ) !== -1
            );
        },
        downloadLabel(row) {
            this.imprimirAqui(
                "/ecommerce/marketplace/channels/" +
                    row.mp_channel_id +
                    "/orders/" +
                    row.mp_order_id +
                    "/document/shippingLabel",
                "Rótulo de Saga"
            );
        },
        statusIndex(statusId) {
            // Posición en la ruta lineal; -1 si no está (ej. Cancelado=5).
            return this.statusSteps.findIndex(function (s) {
                return String(s.id) === String(statusId);
            });
        },
        stepDone(statusId, i) {
            var cur = this.statusIndex(statusId);
            return cur >= 0 && i <= cur;
        },
        stepClass(statusId, i) {
            var cur = this.statusIndex(statusId);
            if (cur < 0) return "pending";
            if (i < cur) return "done";
            if (i === cur) return "current";
            return "pending";
        },
        statusLabel(statusId) {
            var found = this.options.find(function (o) {
                return String(o.id) === String(statusId);
            });
            if (found) return found.description;
            var step = this.statusSteps.find(function (s) {
                return String(s.id) === String(statusId);
            });
            return step ? step.label : "";
        },
        subtotal(item) {
            var subtotal;
            if (item.currency_type_id === "USD") {
                subtotal = Number(
                    item.cantidad *
                        item.exchange_rate_sale *
                        parseFloat(item.sale_unit_price)
                ).toFixed(2);
                if (isNaN(subtotal)) {
                    return "-";
                } else {
                    return subtotal;
                }
            } else {
                return parseFloat(item.cantidad * item.sale_unit_price);
            }
        },
        optionDisable(product, stock) {
            for (var i = 0; i < this.record.items.length; i++) {
                if (product === this.record.items[i].id) {
                    return stock >= this.record.items[i].cantidad
                        ? false
                        : true;
                }
            }
        },
        openDialogSaleNote(sale_note) {
            this.dataSaleNote = sale_note;
            this.showDialogSaleNote = true;
        },
        /**
         * Estados a los que ESTE pedido puede pasar, mas el suyo actual.
         *
         * `allowed_status` lo manda el servidor desde OrderPolicy, que es
         * quien decide. Antes se ofrecia el catalogo entero: el operador
         * elegia «Enviado» estando en «Listo para preparar» y recibia un 422
         * seco, porque el flujo obliga a pasar por «En preparacion».
         *
         * Si un pedido viejo llega sin el campo se ofrece todo, como antes:
         * es mejor un 422 ocasional que un desplegable vacio que no deja
         * mover nada.
         */
        estadosPosibles(row) {
            const permitidos = row.allowed_status;
            if (!Array.isArray(permitidos)) return this.options;

            const actual = Number(row.status_order_id);
            return this.options.filter(
                o => Number(o.id) === actual || permitidos.includes(Number(o.id))
            );
        },

        /**
         * ¿Se puede cerrar la entrega de este pedido desde aqui?
         *
         * Solo el recojo en tienda: el cliente se lleva el paquete del
         * mostrador y no hay despacho, agencia ni motorizado que esperar. Para
         * agencia y domicilio la entrega la confirma el transporte, asi que
         * ahi se sigue moviendo por su flujo.
         */
        puedeEntregarEnTienda(row) {
            const s = row.shipment;
            return !!s
                && !!s.is_pickup
                && s.status !== "entregado"
                && s.status !== "anulado"
                && !this.esAnulado(row);
        },

        /** Cierra la entrega del recojo en tienda. */
        entregarEnTienda(row) {
            const s = row.shipment;
            if (!s) return;

            this.$confirm(
                "El cliente ya se llevó el pedido. Se marcará como entregado y "
                    + "se le avisará por WhatsApp si está configurado.",
                "¿Marcar como entregado?",
                {
                    confirmButtonText: "Sí, entregado",
                    cancelButtonText: "Cancelar",
                    type: "success",
                }
            )
                .then(() => {
                    const fd = new FormData();
                    fd.append("status", "entregado");

                    // Se reutiliza el endpoint de estado del envio: es quien
                    // sella `picked_up_at`, avisa al cliente, escribe la
                    // bitacora y sincroniza el pedido a «Entregado». Un atajo
                    // que escribiera el estado por su cuenta se saltaria las
                    // cuatro cosas.
                    // `Accept` explicito: de el depende que `expectsJson()`
                    // sea cierto en el servidor y la respuesta sea JSON en vez
                    // de un redirect que el navegador seguiria por detras.
                    return this.$http.post(`/registro-envio/${s.id}/estado`, fd, {
                        headers: { Accept: "application/json" },
                    });
                })
                .then(response => {
                    if (!response) return;
                    this.$message.success(
                        (response.data && response.data.message) || "Pedido entregado."
                    );
                    this.refreshAfterPayment(row.id);
                })
                .catch(error => {
                    // `$confirm` rechaza con 'cancel' cuando el operador dice
                    // que no: eso no es un fallo y no debe pintar un error.
                    if (error === "cancel" || error === "close") return;
                    this.$message.error(
                        this.describeError(error) || "No se pudo marcar como entregado."
                    );
                });
        },

        /**
         * Entregado = el pedido llego a su destino.
         *
         * Se mira el PEDIDO y no el envio: es el que manda —el encargo
         * logistico sin productos tambien se entrega— y ademas
         * `OrderShipmentLinker` ya sincroniza el estado 6 en cuanto el envio
         * pasa a entregado, asi que preguntarle al envio seria dar un rodeo
         * para llegar al mismo sitio.
         */
        // ¿Hay algo que imprimir o adjuntar? Sin esto el título «Rótulo y
        // guía» quedaba suelto encima de nada.
        // El panel «Guía de Shalom» se ofrece con el plan que crea guías, o
        // si el envío ya tiene una creada desde ebaemy (para verla o quitarla).
        usaPanelShalom(row) {
            const sh = (row.shipment && row.shipment.shalom) || null;
            return !!(sh && !this.esAnulado(row) && (sh.enabled || sh.can_remove));
        },
        tieneAccionesRotulo(row) {
            const s = row.shipment;
            if (!s) return this.canDownloadLabel(row);
            const sh = s.shalom || {};
            return !!(this.usaPanelShalom(row) || s.guide_url
                || this.canDownloadLabel(row)
                || (!this.esAnulado(row) && !this.esEntregado(row) && !sh.replaces_label)
                // La guía es de la agencia: el motorizado y el recojo no tienen.
                || (s.delivery_type === "agencia" && !s.has_guide && !sh.has_guide));
        },
        esEntregado(row) {
            return Number(row.status_order_id) === 6;
        },

        /**
         * Etapa del envio, para pintarla. Agrupa los trece estados en las
         * cinco fases que le importan al operador: lo que espera trabajo, lo
         * que ya salio, lo que espera al cliente, lo cerrado y lo anulado.
         */
        faseEnvio(status) {
            if (status === "anulado") return "void";
            if (status === "entregado") return "done";
            if (status === "listo_recojo") return "wait";
            if (
                ["despachado", "en_agencia", "en_ruta", "en_camino", "asignado_motorizado"]
                    .indexOf(status) !== -1
            ) {
                return "transit";
            }
            return "work";
        },

        /**
         * ¿Se le pueden tocar los productos a este pedido?
         *
         * Los mismos estados que acepta el servidor —1 y 2—, para que la caja
         * no invite a algo que `updateManual` va a rechazar. Los pedidos de un
         * canal externo tampoco: sus lineas las manda el portal.
         */
        puedeEditarLineas(row) {
            return [1, 2].indexOf(Number(row.status_order_id)) !== -1
                && !this.isSagaOrder(row);
        },

        /**
         * Clic en la caja: abre SOLO el detalle del pedido.
         *
         * Antes llevaba al formulario completo —canal, cliente, destino,
         * productos—, que es mucho formulario para responder una sola
         * pregunta: el operador venia a decir que hay dentro de la caja y se
         * encontraba pidiendole otra vez el documento del cliente.
         *
         * El editor completo no se pierde: sigue en el menu de la fila y en
         * el drawer, que es donde se va cuando hay que cambiar algo mas.
         *
         * El guard va DENTRO del metodo: la caja es un `span` con `@click`,
         * no pasa por `runAction()`, y dejarlo fuera seria dejarlo sin poner.
         */
        editarProductos(row) {
            if (!this.puedeEditarLineas(row)) return;

            this.detalleOrderId = row.id;
            this.showDetalleDialog = true;
        },

        /** El detalle cambio: la fila tiene que repintarse con lo nuevo. */
        onDetalleGuardado(id) {
            this.detalleOrderId = null;
            this.recargar(id);
            this.loadStats();
        },

        /**
         * Cuanto lleva esperando el pedido, listo para pintar.
         *
         * Sale del envio, que es quien tiene el plazo y el semaforo ya
         * resueltos en PHP con los dias habiles de la tienda. `aging_meta` es
         * null cuando el reloj ya paro —entregado, anulado— y entonces no se
         * muestra nada: un contador que sigue corriendo en un pedido cerrado
         * es ruido.
         */
        antiguedad(row) {
            const s = row.shipment;
            // Anulado manda sobre «en espera»: un pedido cerrado no espera nada.
            if (this.esAnulado(row)) return null;
            // En espera: el cliente sigue agregando productos; el reloj está
            // detenido y lo que importa es desde cuándo.
            if (s && s.on_hold) {
                const d = s.hold_days || 0;
                const cuando = d === 0 ? "desde hoy" : d === 1 ? "hace 1 día" : "hace " + d + " días";
                return {
                    texto: (s.printed_once ? "Postergado · " : "En espera · ") + cuando,
                    color: "#6d28d9",
                    titulo: s.printed_once
                        ? "Despacho postergado hasta nuevo aviso: los días hábiles no corren. Cuando toque enviarlo, «Reanudar despacho»."
                        : "El cliente sigue agregando productos: los días hábiles no corren. "
                            + "Cuando avise que ya no pide más, márcalo «Listo para enviar».",
                    estilo: { color: "#6d28d9", background: "#ede9fe" },
                };
            }
            if (!s || !s.aging_meta || s.aging_days === null || s.aging_days === undefined) {
                return null;
            }

            const m = s.aging_meta;

            return {
                texto: s.aging_days + " d háb · " + m.label,
                color: m.color,
                titulo: m.label + " · " + s.aging_days
                    + " día(s) hábil(es) desde que entró el pedido",
                estilo: { color: m.color, background: m.bg },
            };
        },

        /** ¿Se puede mover el estado logistico de este envio? */
        puedeMoverEnvio(row) {
            const s = row.shipment;
            return !!s
                && Array.isArray(s.status_flow)
                && s.status_flow.length > 0
                && s.status !== "anulado"
                && !this.esAnulado(row);
        },

        /**
         * Cambia el estado del ENVIO desde la fila del pedido.
         *
         * Reutiliza el endpoint del modulo, que es quien sella las fechas
         * (`sent_at`, `picked_up_at`), avisa al cliente, escribe la bitacora y
         * sincroniza el pedido. Si la tienda exige pago confirmado y falta, el
         * servidor lo rechaza con su motivo: aqui no se repite esa regla.
         */
        moverEstadoEnvio(row, estado) {
            const s = row.shipment;
            if (!s || estado === s.status) return;

            const etiqueta = (s.status_flow.find(e => e.value === estado) || {}).label || estado;
            const fd = new FormData();
            fd.append("status", estado);

            this.$http
                .post(`/registro-envio/${s.id}/estado`, fd, {
                    headers: { Accept: "application/json" },
                })
                .then(r => {
                    const d = (r && r.data) || {};

                    // Una respuesta que no trae `success: true` NO es un
                    // exito. Las guardas del modulo respondian con un redirect
                    // que el navegador sigue por detras, asi que llegaba un
                    // 200 con HTML y esto cantaba «Envío en Entregado» sobre
                    // un envio que no se habia movido. El servidor ya responde
                    // 422, pero la pantalla no vuelve a dar por bueno lo que
                    // no puede leer.
                    if (d.success !== true) {
                        return this.$message({
                            type: "error",
                            duration: 8000,
                            message: d.message
                                || "El envío no cambió de estado. Vuelve a intentarlo.",
                        });
                    }

                    this.$message.success(d.message || `Envío en «${etiqueta}».`);
                    this.refreshAfterPayment(row.id);
                })
                .catch(error => {
                    const d = (error.response && error.response.data) || {};

                    this.$message({
                        type: "error",
                        duration: 8000,
                        message: this.describeError(error)
                            || "No se pudo cambiar el estado del envío.",
                    });

                    // Falta el cobro: se abre donde se arregla. Decirle que
                    // confirme el pago y dejarlo buscando el sitio es media
                    // respuesta.
                    if (d.reason === "payment_required") {
                        this.clickPayments(row.id);
                    }
                });
        },

        esAnulado(row) {
            return Number(row.status_order_id) === 5;
        },

        /**
         * ¿Esta fila esta cerrada para operar?
         *
         * Cubre los DOS casos, porque en la practica el que ocurre es el
         * segundo: el pedido anulado, y el pedido vivo cuyo envio se anulo. Lo
         * usa la lista de solo lectura, asi que un envio anulado deshabilita
         * las mismas acciones que un pedido anulado.
         */
        estaCerrado(row) {
            return this.esAnulado(row) || !!row.shipment_cancelled;
        },

        /** Lo que SI se puede hacer con el envio anulado: rehacerlo. */
        soloLogisticaAbierta(row) {
            return !this.esAnulado(row) && !!row.shipment_cancelled;
        },

        /** ¿Le queda algun estado al que ir? */
        puedeCambiarEstado(row) {
            const permitidos = row.allowed_status;
            // Sin el campo (pedido viejo) se deja como estaba: decidir que no
            // se puede mover por un dato que falta seria peor.
            if (!Array.isArray(permitidos)) return true;
            return permitidos.length > 0;
        },

        /** Abre el candado recordando donde estaba, para poder deshacer. */
        abrirEstado(row) {
            this.estadoPrevio = Number(row.status_order_id);
            this.editingStatusId = row.id;
        },

        async updateStatus(record) {
            this.record = record;
            // Re-bloquea (candado) tras intentar el cambio.
            this.editingStatusId = null;

            if (record.status_order_id === 2) {
                this.order_id = record.id;

                if (record.purchase.codigo_tipo_documento == "80") {
                    if (record.has_sale_note)
                        return this.$message.success(
                            "Ya existe una nota de venta"
                        );
                    this.openDialogSaleNote(record.purchase);
                } else {
                    if (record.document_external_id) {
                        return this.$message.success(
                            "Ya existe un comprobante."
                        );
                    }
                    this.$refs.document_form.sendPreview(record.purchase);
                }
            } else if (record.status_order_id === 3) {
                this.totalProduct = await this.products(record);
                await this.$http
                    .post(`/orders/warehouse`, { item_id: this.totalProduct })
                    .then(response => {
                        this.warehouses = response.data.data;
                        this.showDialog = true;
                    });
                return;
            } else {
                this.saveUpdateStatus();
            }
        },
        saveUpdateStatus() {
            this.$http
                .post(`/statusOrder/update`, { record: this.record })
                .then(response => {
                    this.$message.success(response.data.message);
                    // Verificar el pago registra los pagos y genera la nota de
                    // venta, pero antes no se refrescaba nada: la fila seguia
                    // mostrando el estado viejo y habia que recargar la pagina
                    // a mano para verlo.
                    this.refreshAfterPayment(this.record && this.record.id);
                })
                .catch(error => {
                    // Sin este catch, un fallo se veia igual que un exito: no
                    // pasaba nada en pantalla y el pago quedaba sin registrar.
                    this.$message.error(this.describeError(error) || 'No se pudo actualizar el pedido');

                    // El desplegable escribe en la fila ANTES de preguntar al
                    // servidor. Si este dice que no, la pantalla se quedaba
                    // mostrando el estado nuevo sobre un pedido que seguia en
                    // el viejo, y solo recargar lo delataba.
                    if (this.record && this.estadoPrevio !== null) {
                        this.record.status_order_id = this.estadoPrevio;
                    }
                })
                .then(() => { this.estadoPrevio = null; });
        },

        /**
         * Refresca solo lo que cambia al registrar un pago: la fila del
         * listado, los contadores de los chips y las metricas de arriba.
         *
         * getRecords() conserva la pagina, el orden, la busqueda y los filtros
         * activos, asi que el operador no pierde el contexto.
         */
        refreshAfterPayment(id = null) {
            this.recargar(id);
            this.loadChipCounts();
            this.loadStats();
        },
        async save() {
            var save = [];

            for (var i = 0; i < this.record.items.length; i++) {
                if (this.totalProduct[i] === this.record.items[i].id) {
                    save.push({
                        id: this.form[this.totalProduct[i]],
                        cantidad: this.record.items[i].cantidad
                    });
                }
            }

            await this.$http
                .post(`/statusOrder/update`, {
                    record: this.record,
                    discount: save
                })
                .then(response => {
                    const editado = this.record && this.record.id;
                    this.$message.success(response.data.message);
                    this.close();
                    this.refreshAfterPayment(editado);
                })
                .catch(error => {
                    this.$message.error(this.describeError(error) || 'No se pudo guardar el pedido');
                });
        },
        close() {
            this.form = [];
            this.showDialog = false;
            this.recoard = "";
        },
        products(products) {
            let listProduct = [];

            for (var i = 0; i <= products.items.length - 1; i++) {
                listProduct.push(products.items[i].id);
            }
            return listProduct;
        },
        async events() {
            await this.$eventHub.$on("cancelSale", () => {
                this.showDialogOptions = false;
            });
        },

        getHeaderConfig() {
            let token = this.user.api_token;
            let httpConfig = {
                headers: {
                    "Content-Type": "application/json",
                    Authorization: `Bearer ${token}`
                }
            };
            return httpConfig;
        }
    }
};
</script>
