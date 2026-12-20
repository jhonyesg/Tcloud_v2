(function () {
    'use strict';

    /*
     * Reproductor de la guía interactiva del dashboard.
     *
     * Change `guia-plataforma-narracion`: el ritmo de un punto lo gobierna su
     * narración, no un temporizador plano.
     *
     *  - Modo manual (por defecto): el usuario pulsa «Siguiente punto». La narración
     *    se reproduce al mostrar el punto, pero NO avanza sola.
     *  - Modo automático: avanza cuando termina el audio del punto más una cola
     *    (`cola_ms`). Un punto sin audio cae a `autoplay_ms`/`fallback_ms`, y un audio
     *    que no se puede cargar tampoco cuelga el recorrido (perro guardiano).
     *  - Silenciar: apaga el audio y deja el punto a temporizador, para quien prefiere
     *    leer en paz.
     *
     * No hay síntesis en el navegador: el audio es un mp3 pregrabado por ElevenLabs
     * (`php artisan guia:narracion --generate`). Cerrar la guía detiene el audio y
     * limpia los temporizadores — nunca queda narrando de fondo.
     */
    function factory(config) {
        var cfg = config || {};
        var modulos = cfg.modulos || [];
        var api = {
            modulos: modulos,
            seleccionado: modulos.length ? modulos[0].id : '',
            indice: 0,
            abierto: false,
            chooser: false,
            recorridoCompleto: false,
            reproduciendo: Boolean(cfg.autoplay_default),
            autoplayMs: Math.max(6000, parseInt(cfg.autoplay_ms, 10) || 16000),
            colaMs: Math.max(0, parseInt(cfg.cola_ms, 10) || 1500),
            fallbackMs: Math.max(6000, parseInt(cfg.fallback_ms, 10) || 16000),
            narracionAutoplay: cfg.narracion_autoplay !== false,
            silenciado: false,
            /**
             * Estado del audio del punto: sin_audio | cargando | sonando | pausado |
             * terminado | error.
             *
             * No puede ser un booleano. La versión anterior usaba `audioListo`, que el
             * evento `playing` ponía en true y el watchdog leía como «ya terminó, la cola
             * se encarga». Una pausa del usuario apenas arrancaba el mp3 (currentTime 0)
             * dejaba la bandera en true, el watchdog se auto-suprimía y `ended` nunca
             * llegaba: el recorrido automático quedaba COLGADO y en silencio. Con estados
             * explícitos, «pausado» se respeta y se muestra, y solo «cargando»/«error»
             * (el audio nunca llegó a sonar) disparan el avance de contingencia.
             */
            estadoAudio: 'sin_audio',
            _timer: null,
            _cola: null,
            _key: null,
            _audioSrcActual: null,
            _audioEl: null,
            _audioAtado: false,

            get moduloIndex() {
                var self = this;
                for (var i = 0; i < this.modulos.length; i++) {
                    if (this.modulos[i].id === self.seleccionado) return i;
                }
                return -1;
            },
            get modulo() {
                return this.modulos[this.moduloIndex] || null;
            },
            get paso() {
                var m = this.modulo;
                return m && m.steps[this.indice] ? m.steps[this.indice] : null;
            },
            get total() {
                var m = this.modulo;
                return m ? m.steps.length : 0;
            },
            get progreso() {
                if (!this.total) return 0;
                return Math.round(((this.indice + 1) / this.total) * 100);
            },
            get esUltimoPaso() {
                return this.indice >= this.total - 1;
            },
            get esUltimoModulo() {
                return this.moduloIndex >= this.modulos.length - 1;
            },
            get etiquetaSiguiente() {
                if (this.recorridoCompleto && this.esUltimoPaso && this.esUltimoModulo) return 'Finalizar y cerrar';
                if (this.recorridoCompleto && this.esUltimoPaso) return 'Siguiente módulo';
                if (this.esUltimoPaso) return 'Finalizar';
                return 'Siguiente punto';
            },
            get highlightStyle() {
                var h = this.paso && this.paso.highlight;
                if (!h) return '';
                return 'left:' + h.x + '%;top:' + h.y + '%;width:' + h.w + '%;height:' + h.h + '%;';
            },
            get tieneNarracion() {
                return Boolean(this.paso && this.paso.audio);
            },
            get etiquetaAuto() {
                if (!this.reproduciendo) return 'Modo automático';
                return this.tieneNarracion && !this.silenciado ? 'Auto: sigue al terminar de narrar' : 'Auto activo';
            },
            /** Etiqueta honesta del estado: nunca dice «sonando» si está pausado o muerto. */
            get etiquetaAudio() {
                if (!this.tieneNarracion) return 'sin narración';
                if (this.silenciado) return 'silenciada · avanza sola';
                switch (this.estadoAudio) {
                    case 'sonando': return 'sonando';
                    case 'pausado': return 'pausado · el punto espera';
                    case 'terminado': return 'narración terminada';
                    case 'error': return 'no se pudo cargar · avanza solo';
                    default: return 'preparando';
                }
            },

            abrir: function (id) {
                if (id) { this.iniciar(id, false); return; }
                this.chooser = true;
                this.recorridoCompleto = false;
                this.abierto = true;
                this._stopTimer();
                this._pararAudio();
                this._bloquearScroll();
            },

            iniciarCompleto: function () {
                if (!this.modulos.length) return;
                this.iniciar(this.modulos[0].id, true);
            },

            iniciar: function (id, completo) {
                this.seleccionado = id;
                this.indice = 0;
                this.chooser = false;
                this.recorridoCompleto = Boolean(completo);
                this.abierto = true;
                this._bloquearScroll();
                this._montarPaso();
            },

            volver: function () {
                this._stopTimer();
                this._pararAudio();
                this.chooser = true;
                this.indice = 0;
            },

            cerrar: function () {
                this._stopTimer();
                this._pararAudio();
                this.abierto = false;
                this.chooser = false;
                this.recorridoCompleto = false;
                this.reproduciendo = false;
                document.body.style.overflow = '';
                if (this._key) {
                    window.removeEventListener('keydown', this._key);
                    this._key = null;
                }
            },

            irA: function (i) {
                if (!this.total) return;
                this.indice = Math.max(0, Math.min(this.total - 1, parseInt(i, 10) || 0));
                this._montarPaso();
            },

            siguiente: function () {
                if (this.indice < this.total - 1) { this.irA(this.indice + 1); return; }
                if (!this.recorridoCompleto) {
                    // El botón se llama «Finalizar»: tiene que cerrar la ventana. Antes
                    // solo paraba el timer y el diálogo se quedaba abierto en el último
                    // punto, prometiendo algo que no hacía (contrato del panel, S11).
                    this.cerrar();
                    return;
                }
                var siguienteModulo = this.modulos[this.moduloIndex + 1];
                if (siguienteModulo) {
                    this.iniciar(siguienteModulo.id, true);
                } else {
                    this.cerrar();
                }
            },

            anterior: function () {
                if (this.indice > 0) { this.irA(this.indice - 1); return; }
                if (this.recorridoCompleto && this.moduloIndex > 0) {
                    var anterior = this.modulos[this.moduloIndex - 1];
                    this.seleccionado = anterior.id;
                    this.indice = Math.max(0, anterior.steps.length - 1);
                    this._montarPaso();
                }
            },

            togglePlay: function () {
                this.reproduciendo = !this.reproduciendo;
                if (this.reproduciendo) {
                    if (this.esUltimoPaso && this.recorridoCompleto) {
                        var siguienteModulo = this.modulos[this.moduloIndex + 1];
                        if (siguienteModulo) this.iniciar(siguienteModulo.id, true);
                        else this.indice = 0;
                    }
                    this._montarPaso();
                } else {
                    this._stopTimer();
                    this._pararAudio();
                }
            },

            /** Apaga la narración y deja el punto a temporizador (para leer en paz). */
            toggleSilencio: function () {
                this.silenciado = !this.silenciado;
                if (this.silenciado) {
                    this._pararAudio();
                }
                this._reiniciarTimer();
            },

            /** Reproduce la narración del punto desde el principio, aunque ya haya sonado. */
            repetirNarracion: function () {
                var el = this._elemento();
                if (!el || !this.tieneNarracion) return;
                this.silenciado = false;
                el.currentTime = 0;
                this._reproducir(el);
                this._reiniciarTimer();
            },

            abrirModulo: function () {
                var m = this.modulo;
                if (!m || !m.route || m.route === '#') return;
                this.cerrar();
                window.location.href = m.route;
            },

            onKeydown: function (e) {
                if (!this.abierto) return;
                // Esc cierra SIEMPRE que la guía está abierta, incluido el panel de
                // elección de módulos: el botón de ese panel dice «Cerrar (Esc)» y antes
                // el handler devolvía temprano con chooser=true, prometiendo lo que no hacía.
                if (e.key === 'Escape') { e.preventDefault(); this.cerrar(); return; }
                if (this.chooser) return;
                if (e.key === 'ArrowRight') { e.preventDefault(); this.siguiente(); }
                else if (e.key === 'ArrowLeft') { e.preventDefault(); this.anterior(); }
                else if (e.key === 'm' || e.key === 'M') { e.preventDefault(); this.toggleSilencio(); }
            },

            /**
             * Cambio de punto: suelta el audio anterior, carga el del punto nuevo y
             * rearma el avance. Es el único camino para entrar a un punto, así que el
             * ritmo nunca queda heredado del punto previo.
             */
            _montarPaso: function () {
                this._stopTimer();
                this._pararAudio();
                this._cargarAudio();
                this._reiniciarTimer();
            },

            _bloquearScroll: function () {
                document.body.style.overflow = 'hidden';
                if (!this._key) {
                    var self = this;
                    this._key = function (e) { self.onKeydown(e); };
                    window.addEventListener('keydown', this._key);
                }
            },

            _elemento: function () {
                if (this._audioEl && document.body.contains(this._audioEl)) return this._audioEl;
                var raiz = this.$el || null;
                var el = raiz && typeof raiz.querySelector === 'function'
                    ? raiz.querySelector('audio[data-guia-narracion]')
                    : document.querySelector('audio[data-guia-narracion]');
                this._audioEl = el || null;
                return this._audioEl;
            },

            /** Enlazado de los eventos del <audio>. Se llama desde x-init del partial. */
            atarAudio: function (el) {
                if (!el) return;
                this._audioEl = el;
                if (this._audioAtado) return;
                this._audioAtado = true;
                var self = this;
                el.addEventListener('ended', function () { self.estadoAudio = 'terminado'; self._alTerminarNarracion(); });
                el.addEventListener('error', function () { self.estadoAudio = 'error'; self._alFallarAudio(); });
                el.addEventListener('loadstart', function () { self.estadoAudio = 'cargando'; });
                el.addEventListener('playing', function () { self.estadoAudio = 'sonando'; });
                el.addEventListener('pause', function () {
                    // `pause` también dispara al terminar en algunos navegadores, y este
                    // método lo llama programáticamente. Si ya terminó, manda `ended`.
                    if (el.ended) { self.estadoAudio = 'terminado'; return; }
                    self.estadoAudio = 'pausado';
                });
            },

            _cargarAudio: function () {
                var el = this._elemento();
                var paso = this.paso;
                if (!el) { this.estadoAudio = 'sin_audio'; return; }
                if (!paso || !paso.audio) {
                    this.estadoAudio = 'sin_audio';
                    this._audioSrcActual = null;
                    el.removeAttribute('src');
                    try { el.load(); } catch (err) { /* sin src que cargar */ }
                    return;
                }
                this._audioSrcActual = paso.audio;
                this.estadoAudio = 'cargando';
                if (el.getAttribute('src') !== paso.audio) {
                    el.setAttribute('src', paso.audio);
                    try { el.load(); } catch (err) { /* el navegador ya lo hará */ }
                }
                if (this.narracionAutoplay && !this.silenciado && this.abierto && !this.chooser) {
                    this._reproducir(el);
                }
            },

            _reproducir: function (el) {
                if (!el) return;
                try {
                    var p = el.play();
                    if (p && typeof p.catch === 'function') {
                        p.catch(function () {
                            // Autoplay bloqueado: el punto queda en «cargando» y el perro
                            // guardiano lo avanza tras el fallback. Nunca se cuelga.
                            if (api.estadoAudio === 'sonando') return;
                            api.estadoAudio = 'cargando';
                        });
                    }
                } catch (err) {
                    if (api.estadoAudio !== 'sonando') api.estadoAudio = 'cargando';
                }
            },

            _pararAudio: function () {
                var el = this._audioEl;
                if (!el) return;
                try { el.pause(); } catch (err) { /* ya estaba parado */ }
            },

            /** La narración terminó: en modo automático se avanza tras la cola. */
            _alTerminarNarracion: function () {
                if (!this.reproduciendo || !this.abierto || this.chooser) return;
                var self = this;
                this._stopTimer();
                if (this._cola) clearTimeout(this._cola);
                this._cola = setTimeout(function () {
                    self._cola = null;
                    self.siguiente();
                }, this.colaMs);
            },

            /** El mp3 no se pudo cargar: el punto no puede quedar esperando un audio muerto. */
            _alFallarAudio: function () {
                this._audioSrcActual = null;
                this._reiniciarTimer();
            },

            _stopTimer: function () {
                if (this._timer) { clearInterval(this._timer); this._timer = null; }
                if (this._cola) { clearTimeout(this._cola); this._cola = null; }
            },

            /**
             * Arma el avance del punto.
             *
             *  - Sin narración (o silenciada): temporizador plano, el de siempre.
             *  - Con narración: el avance lo decide `ended` + cola. El intervalo que se
             *    deja aquí es SOLO el perro guardiano de un audio que nunca llegó a sonar
             *    (404, formato, autoplay bloqueado, red caída): sin él el recorrido quedaría
             *    colgado en un punto para siempre, que es el defecto que este modo promueve.
             *
             * Los estados que ESPERAN (no avanzan) son `sonando` —sigue la narración—,
             * `pausado` —el usuario pausó a propósito y hay que respetarlo, con la
             * etiqueta diciéndolo— y `terminado` —la cola tiene su propio timeout—.
             * Los estados que AVANZAN al vencer el fallback son `cargando`, `error` y
             * `sin_audio`: ahí no hay nada que esté esperando de verdad.
             */
            _reiniciarTimer: function () {
                var self = this;
                this._stopTimer();
                if (!this.reproduciendo || !this.abierto || this.chooser) return;

                var conAudio = this.tieneNarracion && !this.silenciado;
                var ms = conAudio
                    ? this.fallbackMs + this.colaMs
                    : this.autoplayMs;

                this._timer = setInterval(function () {
                    if (!self.abierto || self.chooser) { self._stopTimer(); return; }
                    if (conAudio) {
                        if (self.estadoAudio === 'sonando' || self.estadoAudio === 'pausado') return;
                        if (self.estadoAudio === 'terminado' || self._cola) return;
                    }
                    self.siguiente();
                }, ms);
            }
        };

        return api;
    }

    window.guiaPlataforma = factory;
})();
