/* Generado desde las vistas del marketplace (2026-12-03): scripts que iban inline.
   Se carga con defer; cada bloque va en su try para que un fallo no pare a los demás.
   Rutas en window.MP (layout). */
/* ── show (línea 339) ── */
try {
(function () {
        var mainImgEl = document.getElementById('mpGalleryMain');
        var mainSrcset = mainImgEl ? mainImgEl.getAttribute('srcset') : null;
        var galleryEl = document.querySelector('.mp-gallery');
        // Las miniaturas se leen del DOM cada vez: al elegir una variante se
        // reemplazan por las de esa variante (window.mpSetGallery).
        function thumbList() {
            return document.querySelectorAll('.mp-gallery .mp-gallery-thumb');
        }

        function showMain(url) {
            if (!mainImgEl || !url) return;
            mainImgEl.style.transition = 'opacity .15s ease, transform .15s ease';
            mainImgEl.style.opacity = '0';
            mainImgEl.style.transform = 'scale(1)';
            mainImgEl.style.transformOrigin = 'center center';
            setTimeout(function () {
                // Con srcset el navegador ignora `src`: se quita para otra
                // foto y se repone al volver a la del producto.
                if (mainSrcset && url === productMainSrc) {
                    mainImgEl.setAttribute('srcset', mainSrcset);
                } else {
                    mainImgEl.removeAttribute('srcset');
                }
                mainImgEl.src = url;
                if (mainImgEl.dataset.zoomImage !== undefined) mainImgEl.dataset.zoomImage = url;
                mainImgEl.style.opacity = '1';
            }, 80);
        }

        // ── Video como miniatura: se reproduce EN el visor principal ──
        // El reproductor (iframe del proveedor o <video>) se crea aquí, al
        // elegir la miniatura; al volver a una foto se destruye (corta el
        // video y libera memoria). mp4 propio: silenciado y en bucle, como
        // una foto que se mueve; con enlace manda el proveedor.
        var mainBox = document.querySelector('.mp-gallery-main');
        var videoStage = null;
        function stopVideo() {
            if (!videoStage) return;
            videoStage.remove();
            videoStage = null;
            if (mainImgEl) mainImgEl.style.visibility = '';
            if (mainBox) mainBox.classList.remove('is-video', 'is-vertical');
        }
        function playVideo(btn) {
            if (!mainBox || !window.mpVideoPlayer) return false;
            var kind = btn.getAttribute('data-mp-video-kind');
            var player = window.mpVideoPlayer(btn.getAttribute('data-mp-video'), {
                kind: kind,
                title: btn.getAttribute('data-mp-video-title'),
                muted: kind === 'file',
                loop: kind === 'file'
            });
            if (!player) return false;
            stopVideo();
            var vertical = btn.getAttribute('data-mp-video-orientation') !== 'horizontal';
            // Proporción medida del archivo (ancho/alto) cuando la tenemos:
            // el reproductor la toma tal cual y el video se ve entero.
            var ratio = btn.getAttribute('data-mp-video-ratio');
            if (ratio && /^\d+\/\d+$/.test(ratio)) player.style.aspectRatio = ratio;
            videoStage = document.createElement('div');
            videoStage.className = 'mp-gallery-video mp-gallery-video--' + (vertical ? 'vertical' : 'horizontal')
                + ' mp-gallery-video--' + (btn.getAttribute('data-mp-video-provider') || 'file');
            videoStage.appendChild(player);
            if (mainImgEl) mainImgEl.style.visibility = 'hidden';
            mainBox.classList.add('is-video');
            mainBox.classList.toggle('is-vertical', vertical);
            mainBox.appendChild(videoStage);
            return true;
        }

        // ── Thumbs clickeables → cambian la imagen principal ── (delegado)
        if (galleryEl && !galleryEl.dataset.mpBound) {
            galleryEl.dataset.mpBound = '1';
            galleryEl.addEventListener('click', function (e) {
                var btn = e.target.closest('.mp-gallery-thumb');
                if (!btn || !galleryEl.contains(btn)) return;
                e.preventDefault();
                // Miniatura «puerta» de una variante: elegirla (el bloque de
                // variantes pone precio, stock y SU galería). Sin ese bloque,
                // al menos se ve la foto.
                if (btn.hasAttribute('data-variant-id') && window.mpSelectVariant) {
                    window.mpSelectVariant(parseInt(btn.getAttribute('data-variant-id'), 10));
                    return;
                }
                if (btn.hasAttribute('data-mp-video')) {
                    if (!playVideo(btn)) return;
                } else {
                    var thumbImg = btn.querySelector('img');
                    if (!thumbImg) return;
                    stopVideo();
                    showMain(thumbImg.dataset.fullImage || thumbImg.src);
                }
                thumbList().forEach(function (b) { b.classList.remove('is-active'); });
                btn.classList.add('is-active');
            });
        }

        // ── Galería de una variante ──
        // items: [{thumb, full}]; null/vacío = vuelve la del producto. Cada foto
        // sale UNA vez: antes se pisaban todas las imágenes grandes con la de la
        // variante.
        var thumbsBox = document.querySelector('.mp-gallery .mp-gallery-thumbs');
        var productThumbsHtml = thumbsBox ? thumbsBox.innerHTML : '';
        var videoThumbEl = thumbsBox ? thumbsBox.querySelector('.mp-gallery-thumb--video') : null;
        var videoThumbHtml = videoThumbEl ? videoThumbEl.outerHTML : '';
        var productMainSrc = mainImgEl ? mainImgEl.getAttribute('src') : null;
        var currentKey = 'product';
        // Puertas de las variantes (una miniatura por variante con foto): con
        // una variante elegida se muestran las de LAS DEMÁS tras su galería,
        // para seguir comparando sin volver atrás.
        var doorHtmlById = {};
        if (thumbsBox) {
            thumbsBox.querySelectorAll('.mp-gallery-thumb--variant').forEach(function (b) {
                doorHtmlById[b.getAttribute('data-variant-id')] = b.outerHTML;
            });
        }
        function otherDoorsHtml(currentId) {
            return Object.keys(doorHtmlById).filter(function (id) {
                return String(id) !== String(currentId);
            }).map(function (id) { return doorHtmlById[id]; }).join('');
        }
        function esc(s) {
            return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/"/g, '&quot;')
                .replace(/</g, '&lt;').replace(/>/g, '&gt;');
        }
        window.mpSetGallery = function (items, currentVariantId) {
            var key = (items && items.length) ? items.map(function (i) { return i.full; }).join('|') : 'product';
            key += '#' + (currentVariantId || '');
            if (key === currentKey) return;
            currentKey = key;
            if (key.indexOf('product#') === 0) key = 'product';
            if (!mainImgEl) return;
            stopVideo();
            if (key === 'product') {
                if (thumbsBox) thumbsBox.innerHTML = productThumbsHtml;
                thumbList().forEach(function (b, i) { b.classList.toggle('is-active', i === 0); });
                showMain(productMainSrc);
                return;
            }
            if (thumbsBox) {
                thumbsBox.innerHTML = items.map(function (it, i) {
                    return '<button type="button" class="mp-gallery-thumb' + (i === 0 ? ' is-active' : '') + '" aria-label="Vista ' + (i + 1) + '">'
                        + '<img src="' + esc(it.thumb || it.full) + '" alt="" data-full-image="' + esc(it.full) + '"'
                        + ' onerror="this.onerror=null;this.src=this.dataset.fullImage"></button>';
                }).join('');
                // El video es del producto: sigue estando con cualquier variante.
                if (videoThumbHtml) {
                    var first = thumbsBox.firstElementChild;
                    if (first) first.insertAdjacentHTML('afterend', videoThumbHtml);
                    else thumbsBox.insertAdjacentHTML('beforeend', videoThumbHtml);
                }
                thumbsBox.insertAdjacentHTML('beforeend', otherDoorsHtml(currentVariantId));
            }
            showMain(items[0].full);
        };

        if (mainImgEl) {
            mainImgEl.style.cursor = 'zoom-in';

            var lb = document.createElement('div');
            lb.className = 'mp-lightbox';
            lb.innerHTML =
                '<button type="button" class="mp-lightbox__close" aria-label="Cerrar">&times;</button>' +
                '<button type="button" class="mp-lightbox__nav mp-lightbox__prev" aria-label="Anterior">&#8249;</button>' +
                '<img class="mp-lightbox__img" alt="">' +
                '<button type="button" class="mp-lightbox__nav mp-lightbox__next" aria-label="Siguiente">&#8250;</button>';
            document.body.appendChild(lb);

            var lbImg  = lb.querySelector('.mp-lightbox__img');
            var lbPrev = lb.querySelector('.mp-lightbox__prev');
            var lbNext = lb.querySelector('.mp-lightbox__next');
            var lbIndex = 0;

            // Fotos del visor: las miniaturas que haya EN ESE MOMENTO (las del
            // producto o las de la variante elegida).
            var galleryImgs = [];
            function collect() {
                galleryImgs = [];
                thumbList().forEach(function (b) {
                    // Ni el video ni las puertas de otras variantes: el visor
                    // recorre las fotos de lo que se está viendo.
                    if (b.hasAttribute('data-mp-video') || b.hasAttribute('data-variant-id')) return;
                    var im = b.querySelector('img');
                    if (im) galleryImgs.push(im.dataset.fullImage || im.src);
                });
                if (!galleryImgs.length && mainImgEl) galleryImgs.push(mainImgEl.src);
            }
            function currentThumbIndex() {
                var list = thumbList();
                var active = document.querySelector('.mp-gallery .mp-gallery-thumb.is-active');
                var idx = Array.prototype.indexOf.call(list, active);
                return idx >= 0 ? idx : 0;
            }
            function render() {
                lbImg.src = galleryImgs[lbIndex];
                var multi = galleryImgs.length > 1;
                lbPrev.style.display = multi ? '' : 'none';
                lbNext.style.display = multi ? '' : 'none';
            }
            function openAt(i) {
                lbIndex = i; render();
                lb.classList.add('is-open');
                document.body.style.overflow = 'hidden';
            }
            function close() {
                lb.classList.remove('is-open');
                document.body.style.overflow = '';
            }
            function step(d) {
                lbIndex = (lbIndex + d + galleryImgs.length) % galleryImgs.length;
                render();
            }

            mainImgEl.addEventListener('click', function () { if (videoStage) return; collect(); openAt(currentThumbIndex()); });
            lb.querySelector('.mp-lightbox__close').addEventListener('click', close);
            lbPrev.addEventListener('click', function (e) { e.stopPropagation(); step(-1); });
            lbNext.addEventListener('click', function (e) { e.stopPropagation(); step(1); });
            // Click en el fondo (no en la imagen ni en los botones) cierra.
            lb.addEventListener('click', function (e) { if (e.target === lb) close(); });
            document.addEventListener('keydown', function (e) {
                if (!lb.classList.contains('is-open')) return;
                if (e.key === 'Escape') close();
                else if (e.key === 'ArrowLeft') step(-1);
                else if (e.key === 'ArrowRight') step(1);
            });
        }
    })();
} catch (e) { console.error('[mp-ui] show@339', e); }

/* ── show (línea 623) ── */
try {
(function(){
            var btn = document.getElementById('mpDetailFavBtn');
            if (!btn) return;
            var lid = btn.dataset.listing;
            function readFavs(){
                try { return JSON.parse(localStorage.getItem('mp_favs') || '[]'); } catch(e){ return []; }
            }
            function paint(isFav){
                if (isFav) {
                    btn.style.background = '#fee2e2'; btn.style.borderColor = '#ef4444'; btn.style.color = '#ef4444';
                    btn.querySelector('svg').setAttribute('fill', 'currentColor');
                } else {
                    btn.style.background = '#fff'; btn.style.borderColor = '#e5e7eb'; btn.style.color = '#6b7280';
                    btn.querySelector('svg').setAttribute('fill', 'none');
                }
            }
            paint(readFavs().includes(lid));
            btn.addEventListener('click', function(){
                var favs = readFavs();
                var idx = favs.indexOf(lid);
                if (idx >= 0) favs.splice(idx, 1); else favs.push(lid);
                localStorage.setItem('mp_favs', JSON.stringify(favs));
                paint(idx < 0);
            });
        })();
} catch (e) { console.error('[mp-ui] show@623', e); }

/* ── show (línea 961) ── */
try {
(function () {
                var dataNode = document.getElementById('mpVariantMapData');
                var optsBox  = document.getElementById('mpOptions');
                if (!dataNode || !optsBox) return;

                var variantMap = {};
                try { variantMap = JSON.parse(dataNode.textContent || '{}'); } catch (_) {}

                // Estado: option_id (string) → value_id (number) seleccionado.
                // Empieza VACÍO: al entrar no hay variante elegida.
                var selected = {};
                var optionCount = optsBox.querySelectorAll('.mp-option-group').length;

                function isComplete() {
                    return Object.keys(selected).length === optionCount;
                }

                function valueIdsArr() {
                    return Object.keys(selected)
                        .map(function (k) { return selected[k]; })
                        .filter(function (v) { return !!v; })
                        .sort(function (a, b) { return a - b; });
                }
                function variantForCombo(combo) {
                    if (!combo.length) return null;
                    return variantMap[combo.join('-')] || null;
                }
                function findCurrentVariant() {
                    if (!isComplete()) return null;
                    return variantForCombo(valueIdsArr());
                }

                // Marcar como out-of-stock las opciones cuya combinación final
                // resulta en stock=0. Iteramos cada value de cada option y
                // probamos qué pasaría si el cliente lo eligiera.
                function refreshAvailability() {
                    optsBox.querySelectorAll('.mp-option-group').forEach(function (group) {
                        var optId = group.dataset.optionId;
                        group.querySelectorAll('.mp-opt-value').forEach(function (btn) {
                            var hypothetical = Object.assign({}, selected);
                            hypothetical[optId] = parseInt(btn.dataset.valueId, 10);
                            var ids = Object.keys(hypothetical)
                                .map(function (k) { return hypothetical[k]; })
                                .sort(function (a, b) { return a - b; });
                            // Solo marcamos out si con este valor quedan TODAS las
                            // opciones elegidas (sino no se sabe si existe)
                            if (Object.keys(hypothetical).length === optionCount) {
                                var v = variantForCombo(ids);
                                // Combinación inexistente → is-na (apagado pero
                                // pulsable); existente sin stock → is-out.
                                if (!v) {
                                    btn.classList.add('is-na');
                                    btn.classList.remove('is-out');
                                } else {
                                    btn.classList.remove('is-na');
                                    if (v.stock <= 0) btn.classList.add('is-out');
                                    else btn.classList.remove('is-out');
                                }
                            } else {
                                btn.classList.remove('is-out');
                                btn.classList.remove('is-na');
                            }
                        });
                    });
                }

                // Variante elegida → input oculto + botones de compra. Sin
                // variante (combinación inexistente) el id se LIMPIA y los
                // botones se desactivan: antes quedaba el id de la variante
                // anterior y se añadía esa al carrito.
                var hidden = document.getElementById('mpHiddenVariantId');
                if (!hidden) {
                    hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.id = 'mpHiddenVariantId';
                    hidden.name = 'variant_id';
                    document.body.appendChild(hidden);
                }
                var skuMap = {};
                var skuNode = document.getElementById('mpVariantSkuData');
                try { skuMap = JSON.parse((skuNode && skuNode.textContent) || '{}'); } catch (_) {}

                function updateSku(v) {
                    var chip = document.getElementById('mpSkuChip');
                    var txt  = document.getElementById('mpSkuText');
                    if (!chip || !txt) return;
                    var base = chip.dataset.baseSku || '';
                    var sku = (v && skuMap[v.tenant_variant_id]) ? skuMap[v.tenant_variant_id] : base;
                    txt.textContent = sku;
                    chip.style.display = sku ? '' : 'none';
                }

                // Texto del botón principal: «Elige un modelo» mientras falte
                // elegir; al completarse vuelve el suyo. Solo se toca en ese
                // cambio, para no pisar «✓ Añadido» ni «Añadiendo…».
                function setBuyLabel(btnEl, choosing, readyText) {
                    if (!btnEl) return;
                    var lab = btnEl.querySelector('.mp-buy-label');
                    if (!lab) return;
                    if (choosing) {
                        btnEl.dataset.choosing = '1';
                        lab.textContent = arguments[3] || 'Elige un modelo';
                    } else if (btnEl.dataset.choosing === '1') {
                        btnEl.dataset.choosing = '';
                        lab.textContent = readyText;
                    }
                }

                function setBuyState(v) {
                    var ok = !!(v && v.stock > 0);
                    var choosing = !isComplete();
                    hidden.value = v ? v.tenant_variant_id : '';
                    var cartBtn = document.getElementById('mpAddToCartBtn');
                    if (cartBtn) {
                        cartBtn.dataset.variantId = v ? v.tenant_variant_id : '';
                        cartBtn.dataset.comboInvalid = v ? '' : '1';
                        cartBtn.disabled = !ok;
                        cartBtn.style.opacity = ok ? '' : '.55';
                        setBuyLabel(cartBtn, choosing, 'Añadir al carrito');
                    }
                    var buyBtn = document.getElementById('mpBuyNowBtn');
                    if (buyBtn) {
                        buyBtn.disabled = !ok;
                        buyBtn.style.opacity = ok ? '' : '.55';
                    }
                    var stickyBtn = document.getElementById('mpMobileStickyBtn');
                    if (stickyBtn) {
                        // Mientras falta elegir, el botón fijo NO se desactiva:
                        // «Elige un modelo ↑» lleva al selector (antes quedaba
                        // gris y no respondía, 2026-11-19). Sin combinación
                        // válida o sin stock sí se desactiva: nunca añade.
                        stickyBtn.disabled = !ok && !choosing;
                        stickyBtn.style.opacity = (ok || choosing) ? '' : '.55';
                        setBuyLabel(stickyBtn, choosing, 'Agregar', 'Elige un modelo ↑');
                        stickyBtn.setAttribute('aria-label', choosing ? 'Elige un modelo' : 'Agregar al carrito');
                    }
                    // «Comprar ahora» de la barra fija: se esconde mientras falta
                    // elegir (manda «Elige un modelo ↑») y nunca compra sin stock.
                    var stickyBuy = document.getElementById('mpStickyBuyBtn');
                    if (stickyBuy) {
                        stickyBuy.hidden = choosing;
                        stickyBuy.disabled = !ok && !choosing;
                        stickyBuy.style.opacity = (ok || choosing) ? '' : '.55';
                    }
                    var msg = document.getElementById('mpComboMsg');
                    if (msg) msg.style.display = (v || choosing) ? 'none' : '';
                    var choose = document.getElementById('mpChooseMsg');
                    if (choose) choose.style.display = choosing ? '' : 'none';
                }

                // Precio/stock del producto sin variante elegida («Desde»).
                var priceElInit = document.getElementById('mpDisplayPrice');
                var basePriceHtml = priceElInit ? priceElInit.innerHTML : '';
                var stockBoxInit = document.getElementById('mpStockBox');
                var baseStockHtml = stockBoxInit ? stockBoxInit.innerHTML : '';
                function resetToProduct() {
                    if (priceElInit) priceElInit.innerHTML = basePriceHtml;
                    if (stockBoxInit) stockBoxInit.innerHTML = baseStockHtml;
                    ['mpOldPrice', 'mpOfferBadge', 'mpPriceSaving'].forEach(function (id) {
                        var el = document.getElementById(id);
                        if (el) el.style.display = 'none';
                    });
                    var boxEl = document.getElementById('mpPriceBox');
                    if (boxEl) boxEl.classList.remove('mp-price-box--offer');
                    var labelEl = document.getElementById('mpPriceLabel');
                    if (labelEl) labelEl.textContent = 'Precio';
                    var stickyPriceEl = document.getElementById('mpStickyPrice');
                    if (stickyPriceEl && stickyPriceEl.dataset.base) stickyPriceEl.textContent = stickyPriceEl.dataset.base;
                    var stickyOldEl = document.getElementById('mpStickyOld');
                    if (stickyOldEl) stickyOldEl.style.display = 'none';
                }

                // Galería mientras se elige: con una selección a medias (p. ej.
                // solo el color) las fotos de la primera variante que encaje y
                // tenga galería propia; sin nada elegido, las del producto.
                function partialGallery() {
                    var keys = Object.keys(selected);
                    if (!keys.length || !window.mpSetGallery) return null;
                    var ids = keys.map(function (k) { return selected[k]; });
                    for (var combo in variantMap) {
                        var v = variantMap[combo];
                        if (!v || !v.gallery || !v.gallery.length) continue;
                        var parts = combo.split('-').map(function (x) { return parseInt(x, 10); });
                        if (ids.every(function (id) { return parts.indexOf(id) !== -1; })) return v.gallery;
                    }
                    return null;
                }

                function applyVariant(v) {
                    updateSku(v);
                    if (!v) {
                        setBuyState(null);
                        if (!isComplete()) {
                            resetToProduct();
                            if (window.mpSetGallery) window.mpSetGallery(partialGallery());
                            return;
                        }
                        if (window.mpSetGallery) window.mpSetGallery(partialGallery());
                        var sb = document.getElementById('mpStockBox');
                        if (sb) sb.innerHTML = '<div class="mp-stock mp-stock--none"><span class="mp-stock-dot"></span>Combinación no disponible</div>';
                        return;
                    }
                    // Precio
                    var priceEl = document.getElementById('mpDisplayPrice');
                    if (priceEl) priceEl.textContent = 'S/ ' + Number(v.price).toFixed(2);
                    // Estado de oferta de la variante → actualiza precio tachado,
                    // badge de %, ahorro y el acento del recuadro.
                    var varOnOffer = !!(v.is_on_offer && v.original_price && v.original_price > v.price);
                    var varPct  = varOnOffer ? Math.round((1 - v.price / v.original_price) * 100) : 0;
                    var varSave = varOnOffer ? (v.original_price - v.price) : 0;
                    var oldEl    = document.getElementById('mpOldPrice');
                    var badgeEl  = document.getElementById('mpOfferBadge');
                    var savingEl = document.getElementById('mpPriceSaving');
                    var boxEl    = document.getElementById('mpPriceBox');
                    var labelEl  = document.getElementById('mpPriceLabel');
                    if (oldEl) {
                        oldEl.textContent = 'S/ ' + Number(v.original_price || 0).toFixed(2);
                        oldEl.style.display = varOnOffer ? '' : 'none';
                    }
                    if (badgeEl) {
                        badgeEl.textContent = '-' + varPct + '%';
                        badgeEl.style.display = varOnOffer ? '' : 'none';
                    }
                    if (savingEl) {
                        savingEl.textContent = 'Ahorras S/ ' + Number(varSave).toFixed(2);
                        savingEl.style.display = varOnOffer ? '' : 'none';
                    }
                    if (boxEl) boxEl.classList.toggle('mp-price-box--offer', varOnOffer);
                    if (labelEl) labelEl.textContent = varOnOffer ? 'Precio de oferta' : 'Precio';
                    // Stock
                    var stockBox = document.getElementById('mpStockBox');
                    if (stockBox) {
                        var s = v.stock;
                        if (s <= 0) {
                            stockBox.innerHTML = '<div class="mp-stock mp-stock--none"><span class="mp-stock-dot"></span>Sin stock disponible</div>';
                        } else if (s < 5) {
                            stockBox.innerHTML = '<div class="mp-stock mp-stock--low"><span class="mp-stock-dot"></span>¡Últimas ' + s + ' unidades!</div>';
                        } else {
                            stockBox.innerHTML = '<div class="mp-stock"><span class="mp-stock-dot"></span>En stock (' + s + ' disponibles)</div>';
                        }
                    }
                    // Galería: la de ESTA variante (principal + adicionales, cada
                    // foto una vez). Sin galería propia: su foto sola si la
                    // tiene, o las del producto. Antes se pisaban TODAS las
                    // imágenes grandes de la página con la foto de la variante.
                    if (window.mpSetGallery) {
                        if (v.gallery && v.gallery.length) {
                            window.mpSetGallery(v.gallery, v.id);
                        } else if (v.own_image_url) {
                            window.mpSetGallery([{ thumb: v.own_image_url, full: v.own_image_url }], v.id);
                        } else {
                            window.mpSetGallery(null);
                        }
                    }
                    // Botón Comprar — habilitar/deshabilitar por stock
                    setBuyState(v);
                    // Mobile sticky CTA: sincronizar precio + estado al cambiar variante.
                    var stickyPriceEl = document.getElementById('mpStickyPrice');
                    if (stickyPriceEl) stickyPriceEl.textContent = 'S/ ' + Number(v.price).toFixed(2);
                    var stickyOldEl = document.getElementById('mpStickyOld');
                    if (stickyOldEl) {
                        if (v.is_on_offer && v.original_price && v.original_price > v.price) {
                            stickyOldEl.textContent = 'S/ ' + Number(v.original_price).toFixed(2);
                            stickyOldEl.style.display = '';
                        } else {
                            stickyOldEl.style.display = 'none';
                        }
                    }
                }

                function choose(btn, force) {
                    var optId = btn.dataset.optionId;
                    var currentTxt = btn.closest('.mp-option-group').querySelector('.mp-option-group__current');
                    // Tocar el valor ya elegido lo QUITA: vuelve el producto
                    // completo (sus fotos y el precio «Desde»).
                    if (!force && btn.classList.contains('is-selected')) {
                        btn.classList.remove('is-selected');
                        btn.setAttribute('aria-pressed', 'false');
                        delete selected[optId];
                        if (currentTxt) currentTxt.textContent = 'Elige una opción';
                    } else {
                        btn.parentElement.querySelectorAll('.mp-opt-value.is-selected').forEach(function (b) {
                            b.classList.remove('is-selected');
                            b.setAttribute('aria-pressed', 'false');
                        });
                        btn.classList.add('is-selected');
                        btn.setAttribute('aria-pressed', 'true');
                        selected[optId] = parseInt(btn.dataset.valueId, 10);
                        if (currentTxt) currentTxt.textContent = btn.dataset.valueLabel || '';
                    }
                    refreshAvailability();
                    applyVariant(findCurrentVariant());
                }

                optsBox.addEventListener('click', function (e) {
                    var btn = e.target.closest('.mp-opt-value');
                    if (!btn) return;
                    if (btn.classList.contains('is-out') && !btn.classList.contains('is-selected')) return;
                    choose(btn, false);
                });

                // Enlace profundo ?variant=<marketplace_listing_variants.id>: el
                // buscador muestra cada variante como tarjeta propia y enlaza
                // aquí. Un id que no es de este producto (o de una variante
                // inactiva, que no está en el mapa) se ignora y se entra sin
                // selección. La variante agotada también se marca, para que el
                // comprador vea por qué no la puede comprar.
                function selectVariantById(wanted) {
                    for (var combo in variantMap) {
                        if (!variantMap[combo] || variantMap[combo].id !== wanted) continue;
                        combo.split('-').forEach(function (valId) {
                            var b = optsBox.querySelector('.mp-opt-value[data-value-id="' + valId + '"]');
                            if (b) choose(b, true);
                        });
                        return true;
                    }
                    return false;
                }
                // Las miniaturas «puerta» de la galería eligen la variante desde aquí.
                window.mpSelectVariant = selectVariantById;

                function preselectFromUrl() {
                    var m = /[?&]variant=(\d+)/.exec(window.location.search);
                    if (!m) return;
                    selectVariantById(parseInt(m[1], 10));
                }

                // Init: SIN selección (o la de ?variant=).
                refreshAvailability();
                applyVariant(null);
                preselectFromUrl();

                // Nota: el binding de thumbs clickeables + zoom hover se movió a
                // un script standalone justo después de la galería (corre para
                // TODOS los productos, con/sin variantes). El guard data-mpBound
                // de ese script ya evita el doble-binding.

                // Exponer al script existente del botón Comprar (que ya leía
                // `variant_id` desde un input radio). Mantenemos compatibilidad:
                // creamos un input radio oculto si no existe, con el valor actual.
                // El input oculto (#mpHiddenVariantId) lo mantiene setBuyState().
                // Este script corre ANTES de que existan los botones de compra
                // (están más abajo): al terminar de cargar el DOM se reaplica
                // el estado para que la combinación inicial también los
                // active/desactive.
                document.addEventListener('DOMContentLoaded', function () {
                    setBuyState(findCurrentVariant());
                });
            })();
} catch (e) { console.error('[mp-ui] show@961', e); }

/* ── show (línea 2175) ── */
try {
(function () {
        var rail = document.getElementById('mpRelatedRail');
        if (!rail) return;
        var prev = document.querySelector('[data-rel-prev]');
        var next = document.querySelector('[data-rel-next]');
        function scrollBy(dir) {
            var card = rail.querySelector('.mp-related__card');
            var step = card ? card.offsetWidth + 14 : 220;
            rail.scrollBy({ left: dir * step * 2, behavior: 'smooth' });
        }
        if (prev) prev.addEventListener('click', function () { scrollBy(-1); });
        if (next) next.addEventListener('click', function () { scrollBy(1); });

        // Habilitar/deshabilitar botones segun posicion de scroll
        function syncNav() {
            if (!prev || !next) return;
            prev.disabled = rail.scrollLeft <= 4;
            next.disabled = rail.scrollLeft + rail.clientWidth >= rail.scrollWidth - 4;
        }
        rail.addEventListener('scroll', syncNav, { passive: true });
        window.addEventListener('resize', syncNav);
        syncNav();
    })();
} catch (e) { console.error('[mp-ui] show@2175', e); }

/* ── show (línea 2330) ── */
try {
(function () {
    function snap() {
        document.querySelectorAll('.mp-related__rail, .mp-show-offers__scroll').forEach(function (r) { r.classList.add('is-snappy'); });
    }
    if (document.readyState === 'complete') setTimeout(snap, 200);
    else window.addEventListener('load', function () { setTimeout(snap, 200); }, { once: true });
})();
} catch (e) { console.error('[mp-ui] show@2330', e); }
