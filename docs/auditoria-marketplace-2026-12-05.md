# Auditoría integral del marketplace ebaemy.com — 2026-12-05

Solo lectura en código (HEAD `82c02acb5`) y en producción (SSH + SELECT + curl + Lighthouse).
Cinco frentes revisados en paralelo: cara pública, pedidos y pagos, feeds e integraciones,
administración (SuperAdmin y panel de tienda) y rendimiento.

## 1. Resumen ejecutivo

**Lo que está bien.** El marketplace es sólido en estructura: 73 rutas públicas, 0 handlers
rotos, 0 botones huérfanos en el front; checkout con validación servidor, lock pesimista y
dispatcher idempotente; pasarela apagada por decisión; Lighthouse móvil 95-99; CLS 0; cero
scripts de terceros bloqueantes; colas y cron vivos; 0 jobs fallidos en 30 días; Saga
Falabella operativa con 2.500 pedidos reales entre dos tiendas.

**Lo que está mal, de verdad.** El problema no es el código, es que **el pedido entra y
nadie se entera**:

1. **Ningún aviso llega a nadie.** SMTP Gmail en 535 desde septiembre; WhatsApp de
   plataforma nunca configurado; el WhatsApp de la tienda se usa desde el contexto tenant y
   está desconectado en todas (alasitas apunta a un gateway muerto). En toda la historia se
   entregó **1 correo** de pedido. 358 jobs «WhatsApp not configured».
2. **10 pedidos del marketplace llevan entre 39 y 227 días «Por confirmar»** en 5 tiendas.
   El recordatorio a la tienda existe pero nunca envió nada (mismos canales rotos). No hay
   vencimiento: las reservas de stock de pedidos MKP01 nunca se liberan.
3. **El comprador pierde su pedido.** El enlace del correo exige la sesión del navegador
   (120 min, driver file); 30 de 31 pedidos son invitados. La columna `session_token` se
   genera y no se usa.
4. **0 de 10 tiendas tiene «¿Cómo te pagan?» rellenado** y 2 tiendas (157 listings)
   publican sin política de envío confirmada. El comprador no sabe ni cómo pagar ni cuánto
   cuesta el envío.
5. **Google Merchant no existe** por falta de cuenta, no de feed; y el feed tiene tres
   defectos que lo harían rechazar (identifier_exists contradictorio, sin envío, fotos del
   HTML bloqueadas por robots desde el 03-12).
6. **Velocidad:** PHP responde en ~120 ms pero el comprador en Perú espera ~800 ms por byte:
   es la distancia a Arizona. Sin CDN y sin caché de HTML (cada anónimo abre sesión) ese
   techo no se mueve.

**Oferta.** 616 productos están en tienda y no en el marketplace (importacionesdeywa 361 con
envío ya confirmado y 0 publicados; carolayimport 171; alasitas 84). Solo 5 de 10 tiendas
activas publican. 97 % de las ofertas del día son de una sola tienda.

Ventas: 27 pedidos confirmados históricos, **último real el 2026-11-02**. 33 días sin venta.

## 2. Hallazgos críticos y altos (consolidados)

| # | Sev. | Hallazgo | Dónde | Corrección |
|---|---|---|---|---|
| C1 | Crítico | Ningún aviso de pedido llega (SMTP 535, WA plataforma sin número, WA tienda desconectado, jobs en contexto tenant) | `MarketplaceMultiOrderDispatcher.php:319-332,:632,:716`; `MarketplaceCheckoutService.php:437`; `.env` MAIL_*; config system `qr_api_url NULL` | Canal de PLATAFORMA: Evolution propio (127.0.0.1:8091) + SMTP transaccional propio; despachar fuera del contexto tenant, encolado; tabla `marketplace_notifications` |
| C2 | Crítico | 10 pedidos MKP01 sin atender 39-227 días; recordatorio nunca envió; sin vencimiento ni liberación de `stock_committed` | `RemindPendingTenantOrders.php:61-74`; `ReleaseExpiredStockReservations.php:143` | SLA escalonado 24 h → SuperAdmin, 72 h → comprador, N días → cancelar + liberar; rama MKP01 en `stock:release-expired`; limpiar los 10 |
| A1 | Alto | Enlace de seguimiento del correo da 403 fuera de la sesión | `MarketplaceCheckoutController.php:638-646`; `MarketplaceOrderConfirmationMail.php:38` | `/marketplace/order/{n}?t={session_token}` con hash_equals; «Buscar mi pedido» por número + teléfono |
| A2 | Alto | 500 público en buscador y sugerencias con UTF-8 inválido (`?q=arbol%F1`), 4 veces hoy | `MarketplaceListing.php:255-261`; `MarketplaceController.php:36,:970` | `mb_convert_encoding($q,'UTF-8','UTF-8')` o `preg_split(...) ?: []` |
| A3 | Alto | `throttle:N,1` sin prefijo comparte contador entre 44 rutas: un comprador activo recibe 429 al opinar, escribir al vendedor, suscribirse o pedir magic link | `routes/web.php:1744-2060` | Prefijo por ruta (`throttle:5,1,mp-review`) o `RateLimiter::for` |
| A4 | Alto | Fotos de producto bloqueadas para Google desde 03-12: el middleware reescribe a `ebaemy.com/storage/uploads/` y robots lo tiene en Disallow (62 por ficha, incl. JSON-LD) | `CentralizeMarketplaceImages.php:59-65`; robots.txt | `Allow: /storage/uploads/items/` y `/logos/` |
| A5 | Alto | Guardar producto con MP activado sin envíos/cupo **pierde toda la edición** (el gate corta antes del save) | `ItemController.php:698-716`; `form.vue:3208` | Guardar primero, responder `saved:true, needs_shipping:true`, abrir Envíos |
| A6 | Alto | Switch Marketplace queda encendido cuando el servidor dice no (salvo `needs_shipping`) | `items_ecommerce/index.vue:1094-1120` | Revertir en todo `success:false` y en `.catch` |
| A7 | Alto | 157 listings (carolayimport, lia) publicados sin política de envío; 0 tiendas con medio de pago | `MarketplaceListingSyncService`; StoreHealth | Repausar en cron + aviso forzado; checklist de 3 pasos en el Inicio |
| A8 | Alto | Dos contabilidades de stock sin compensación (listing.stock vs stock_committed); cancelar desde SuperAdmin no repone; alasitas con 33 u. comprometidas huérfanas | `MarketplaceCartService.php:438`; `Dispatcher.php:145,:561`; `System/MarketplaceOrderController.php:150` | `stock_committed` como única verdad + refresco inmediato del listing; comando `stock:reconcile-committed` |
| A9 | Alto | Aprobar una **activación** de seller siempre da 422 (precheck de RUC duplicado antes de bifurcar) | `SellerApplicationController.php:117`; `SellerApplicationService.php:1413-1438` | Bifurcar por `isActivationRequest()` antes del precheck |
| A10 | Alto | Feed central: `g:brand`+`identifier_exists=no`+`mpn` a la vez (282/289) → Google marca todo; 0 `g:shipping` | `ProductFeedController.php:96-101`; `MarketplaceController` productFeedItemXml | Replicar regla de `variantFeedItemXml`; emitir envío real por zona desde `listing.shipping` |
| A11 | Alto | CSV cron de Meta roto y público: 14 filas, links a `ebaemy.com/ecommerce/item/*` que dan **500**, un archivo para todos los tenants | `MetaFeedService.php:28,:139,:196`; `Handler` | Apagar el job o escribir por tenant; `ecommerce*` sin tenant → 404 |
| A12 | Alto | `.well-known/assetlinks.json` → 403 de openresty (verificación TWA Android imposible) | NPM / nginx | Permitir `.well-known/` |
| A13 | Alto | Trabajo sin commit de otra sesión: videos para vendedores externos (coherente, pero su migración no está en prod → PUT externo con `video_url` daría 500 tras guardar) + migraciones de cupo de rótulos de septiembre sin código consumidor | working tree | try/catch en `syncVideo`; desplegar código+migración juntos; decidir las de 2026_09_21 |

## 3. Hallazgos medios (resumen)

- Detalle de pedido MP en SuperAdmin: 3 formularios reciben JSON crudo (`marketplace_orders/show.blade.php:121,137,143`).
- Enlace «Pedidos del marketplace» de Salud de tiendas no filtra por tienda (`stores.blade.php:100`, `index.vue:167`).
- Cupón «Asignar» muestra «Asignados: undefined» ante 422; `unique` valida el código crudo y guarda normalizado (posible 500).
- Destacados sin UI (`toggleListingFeatured` huérfano, 0 destacados); ofertas del día no curables (una tienda = 142 de 171 ofertas).
- Activar/pausar listing, categorías y videos no invalidan la caché de portada (10-30 min de desfase).
- Tooltip «Cobrado por el canal, fuera de EBAEMY» en pedidos MKP01 es falso (el comprador paga a la tienda).
- `refreshShipping` toca `updated_at` de todos los listings → lastmod falso; igual el upsert de externos (`ExternalListingUpsertService.php:95`).
- Correo y WhatsApp a tienda y comprador se envían **sincrónicamente** en el POST de checkout.
- Estado del pedido para el comprador: sync horario, nunca muestra «Enviado», sin guía ni tracking Shalom en `tenant_marketplace_orders`.
- Devoluciones (7 días) y Libro de Reclamaciones sin flujo propio del marketplace: solo texto legal que remite a la tienda.
- `content_id` del píxel sin variante en fichas `?variant=` (19 items no emparejan con el catálogo).
- Feeds de tenant sin `sale_price` (27 ofertas de alasitas salen sin tachado); BOM en CSV.
- JSON-LD Product sin `brand`, `priceValidUntil`, `shippingDetails`; `Organization.sameAs` vacío.
- Catálogo: 62 descripciones = título, 66 < 20 caracteres, 129 sin marca, 38 títulos > 65, 7 sin categoría oficial.
- `lookup-document` público, 4,8 s, pega a apiperu sin sesión.
- 404 en JSON crudo fuera de `/marketplace` (`ebaemy.com/carrito`).
- «Mis pedidos» del comprador sin ninguna acción (ni detalle, ni WhatsApp de la tienda, ni devolución).
- `alert()` nativos en la ficha; botones de color sin `aria-label`; tildes ausentes en pantallas de cuenta.
- Service worker `mp-v2` precachea `marketplace.css`, que ya no es la hoja principal.
- Tokens CAPI impresos en el `value` del HTML del panel SEO.
- Magic link depende del SMTP roto; Google Sign-In sin `GOOGLE_CLIENT_ID`.
- Ventana HMAC de la API externa 300 s sin nonce.
- Colas administrativas sin dueño: 1 seller en `requires_review` desde mayo, 1 solicitud de publicidad desde 27-oct, 82 `failed_jobs` viejos.

## 4. Rendimiento: medición y cuellos de botella

| Medida | Valor |
|---|---|
| PHP home / ficha / buscador (en el servidor) | 123 / 116 / 224 ms |
| TTFB real desde Perú (home / ficha / buscador) | 801 / 783 / 943 ms |
| De ese TTFB, red (TCP+TLS+1 RTT) | ≈ 560 ms |
| Lighthouse móvil home / ficha / búsqueda | 95-96 / 97-99 / 98 |
| LCP home / ficha / búsqueda | 2,5-2,7 / 2,0-2,6 / 2,1 s |
| Peso primera visita home / ficha / búsqueda | 903 KB / 681 KB / 1.265 KB (imágenes 709 / 498 / 1.100 KB) |
| Salto `/ → /marketplace` | 548 ms reales, 950 ms LH, sin Cache-Control |
| Consultas SQL home / ficha / `_vitrina` | 8 / 16 (3 duplicadas + 1 INSERT) / 22 (15 repetidas) |
| Servidor | 2 vCPU, 3,9 GB, **1 GB de swap en uso (565 MB de mysqld)**, FPM max_children=12 alcanzado 2 veces en 6 días, InnoDB buffer 128 MB por defecto, JIT off, sin brotli, sin HTTP/3 |

Cuellos por impacto: (1) distancia Perú→Arizona en cada petición; (2) HTML no cacheable
porque cada anónimo abre sesión (800 ficheros de sesión); (3) preload de la home precarga la
foto equivocada (Load Delay 1,0-1,2 s); (4) la ficha pide el original de 106 KB como LCP, sin
preload y 0 imágenes eager; (5) tarjetas de variantes de 52-60 KB en búsqueda; (6) salto de
la raíz; (7) buscador con 4 REGEXP por fila y 4 consultas con el mismo WHERE (escala lineal);
(8) 43-47 KB de JS inline por página (asistente 18,8 KB en todas); (9) swap de MySQL.

## 5. Plan priorizado: más potente y más rápido para el cliente

### Fase 0 — Esta semana, sin decisiones (correcciones de 2 líneas a medio día)
1. Sanear `q` a UTF-8 (A2). 2. Prefijo en cada throttle (A3). 3. `Allow` de fotos en robots (A4).
4. `.well-known` en openresty (A12). 5. Switch MP revierte y guardar producto no pierde la
edición (A5, A6). 6. Activación de seller (A9). 7. Formularios del detalle de pedido MP (JSON crudo).
8. Enlace de seguimiento con token (A1). 9. Preload correcto del LCP en home y ficha + tamaño
`_detail` en vez del original. 10. Cabecera `Cache-Control` en el 301 de la raíz.
11. Resolver el trabajo sin commit (A13).

### Fase 1 — Que el pedido se atienda (lo que más vende)
1. **Canal de avisos de plataforma**: número propio en Evolution + SMTP transaccional (contraseña
   de aplicación o Brevo/Resend), jobs fuera del contexto tenant, tabla de notificaciones (C1).
2. **SLA con escalado y vencimiento** de pedidos MKP01 + conciliación de reservas (C2, A8).
3. **Confirmación en un toque** desde el WhatsApp a la tienda (enlace firmado «Confirmar» /
   «No tengo stock»).
4. **Estado en tiempo real para el comprador**: hooks en `OrderService` → confirmado,
   preparando, enviado con guía Shalom, entregado; aviso en cada paso.
5. **Checklist de 3 pasos en el Inicio de la tienda** (envíos → cómo te pagan → publicar) y
   repausar a quien publica sin envíos (A7).
6. «Mis pedidos» accionable + postventa centralizada (devolución / reclamo con número MP).

### Fase 2 — Captación
1. **Abrir Google Merchant Center** (cuenta + envío + devoluciones) tras arreglar A10 y A4;
   caché del feed + `X-Robots-Tag: noindex`.
2. Meta Commerce: conectar el feed, `content_id` por variante, títulos ≤ 65, apagar el CSV roto (A11).
3. Completar catálogo guiado (descripción, marca, categoría, foto por variante) desde `/items/completar`.
4. JSON-LD completo (brand, shippingDetails, priceValidUntil, sameAs).
5. Curaduría: botón ★ Destacar, tope de ofertas por tienda, CRUD de campañas.
6. Activar `promo_videos` a las 5 tiendas que publican; «Publicar todos» proactivo a
   importacionesdeywa (361 productos listos).
7. Reconectar WhatsApp de las tiendas (QR Evolution) y campañas por productos.

### Fase 3 — Velocidad
1. **Cloudflare delante de ebaemy.com** (TLS en Lima, HTTP/3, brotli, caché de estáticos):
   TTFB de estáticos 600-800 → 30-80 ms; −1,0 a −1,5 s de LCP real. Requiere decisión:
   cert comodín y verificación CNAME de dominios propios se reconfiguran.
2. **Caché de página para anónimos** (sin Set-Cookie, `s-maxage=300`, bypass por cookie de
   sesión): HTML 800 → ~100 ms desde el borde; capacidad ×20. El guardián
   `marketplace:cache-check` ya está en verde.
3. Imágenes a demanda (variante `_card` 384 px, AVIF/WebP): −300 a −800 KB por página.
4. Buscador: caché por término, una consulta de ids, FULLTEXT como prefiltro al pasar de ~1.500 listings.
5. Memoizar consultas repetidas de `_vitrina` y ficha; INSERT de vistas tras la respuesta.
6. Sacar asistente y selector de variantes a archivos `defer`; sprite SVG; purgar CSS.
7. Servidor: MySQL fuera del swap (buffer pool 512 MB si se libera RAM), FPM 16-18 hijos con
   status y slowlog, OPcache `interned_strings_buffer=32` + JIT.

## 6. Cifras de producción (2026-12-05 ~21:00)

- Tiendas: 16 clients, 6 bloqueadas, 10 activas; publican 5 propias + 1 externa (PRO 9).
- Listings: 361 en tabla, 277 visibles (carolayimport 147, alasitas 95, floristería 14, motalvan 10, lia 10, malle 1), 64 pausados.
- Envío confirmado: 4 de 10 activas. Medio de pago: 0 de 10. WhatsApp conectado: 0 de 10.
- Pedidos MP: 31 históricos (27 confirmed, 3 cancelled, 1 parcial); últimos 90 días: oct 8, nov 1, dic 2 (pruebas). 30 de 31 invitados.
- Subpedidos: 28 dispatched, 4 cancelled, 0 failed, 0 huérfanos.
- Pedidos MKP01 «Por confirmar» > 7 días: 10 (alasitas 5, floristería 2, carolayimport 1, motalvan 1, mitienda 1).
- Reservas vivas: alasitas 33 u. en 20 ítems + 7 u. en 4 variantes; importacionesdeywa 4 u.
- Compradores registrados: 6. Cupones ebaemy: 0. Videos: 1 (alasitas). Destacados: 0.
- Asistente Claude: 4 conversaciones / 44 mensajes en 30 días.
- Feed central: 289 items (270 simples + 19 variantes), 17 agotados, 187 con oferta, 0 gtin, 0 shipping.
- Sitemap: 373 URLs (277 fichas, 84 categorías, 6 tiendas).
- Colas: 2 workers vivos, 0 jobs pendientes, 0 failed en 30 días. Cron vivo.
- Saga Falabella: carolayimport 2.194 pedidos, importacionesdeywa 306. Mercado Libre en pausa.

## 7. Evidencia

HTML, cabeceras, feeds, JSON de Lighthouse y scripts de medición en el scratchpad de la sesión
(`...\scratchpad\{live,perf,lh}\`). Dos acciones del auditor del front fueron bloqueadas por
permisos (leer el log por SSH y una ráfaga de POST para demostrar el 429); el 429 se verificó
en código y con una ocurrencia real en sesión.
