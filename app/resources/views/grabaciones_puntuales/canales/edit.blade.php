@extends('layouts.app')

@section('title', 'Editar Canal - Tcloud')

@section('content')
<div class="p-3 sm:p-6 pb-24 sm:pb-8">
    @include('partials.flash-toast')

    <!-- Page Header -->
    <div class="flex items-center gap-3 mb-4 sm:mb-6">
        <a href="{{ route('canales.index') }}" class="w-9 h-9 sm:w-10 sm:h-10 bg-slate-100 rounded-xl flex items-center justify-center hover:bg-slate-200 transition-colors flex-shrink-0">
            <i class="fas fa-arrow-left text-slate-600 text-sm sm:text-base"></i>
        </a>
        <div class="min-w-0">
            <h1 class="text-lg sm:text-2xl font-bold text-gray-800 flex items-center gap-2 sm:gap-3">
                <div class="w-9 h-9 sm:w-10 sm:h-10 bg-sky-100 rounded-xl flex items-center justify-center flex-shrink-0">
                    <i class="fas fa-edit text-sky-600"></i>
                </div>
                Editar Canal
            </h1>
            <p class="text-xs sm:text-sm text-gray-500 mt-1 truncate">Modifica la configuración del canal <span class="font-medium text-slate-700">{{ $canal->slot_nombre }}</span></p>
        </div>
    </div>

    <!-- Toast de feedback -->
    <div id="toast" class="fixed top-6 right-6 z-50 hidden max-w-sm px-4 py-3 rounded-xl shadow-lg text-white text-sm font-medium transition-all">
        <span id="toast-msg"></span>
    </div>

    <!-- API Status Banner (actualizable vía JS) -->
    <div id="api-status-banner">
        @if($canal->api_canal_id)
            <div class="bg-green-50 border border-green-200 rounded-xl p-4 mb-5 flex items-center gap-3">
                <div class="w-8 h-8 bg-green-100 rounded-full flex items-center justify-center">
                    <i class="fas fa-check text-green-600 text-sm"></i>
                </div>
                <div>
                    <p class="text-sm font-medium text-green-800">Registrado en la API del grabador</p>
                    <p class="text-xs text-green-600">API Canal ID: <span class="font-mono font-medium">{{ $canal->api_canal_id }}</span></p>
                </div>
            </div>
        @else
            <div class="bg-amber-50 border border-amber-200 rounded-xl p-4 mb-5 flex items-center gap-3">
                <div class="w-8 h-8 bg-amber-100 rounded-full flex items-center justify-center">
                    <i class="fas fa-exclamation-triangle text-amber-600 text-sm"></i>
                </div>
                <div>
                    <p class="text-sm font-medium text-amber-800">No registrado en la API</p>
                    <p class="text-xs text-amber-600">Agrega el Link de Origen para crear el canal en el grabador remoto</p>
                </div>
            </div>
        @endif
    </div>

    <!-- Form -->
    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden max-w-2xl">
        <form id="form-canal" action="{{ route('canales.update', $canal) }}" method="POST" class="p-6">
            @csrf @method('PUT')

            <div class="space-y-5">
                <div>
                    <label class="block text-sm font-medium text-slate-700 mb-1.5">Grabador</label>
                    @php($tipo = $canal->grabador->tipo ?? null)
                    <div class="w-full border border-slate-200 rounded-xl px-4 py-2.5 text-sm bg-slate-50 text-slate-600 flex items-center gap-2">
                        <i class="fas {{ $tipo === 'tv' ? 'fa-tv text-purple-600' : ($tipo === 'radio' ? 'fa-radio text-emerald-600' : 'fa-server text-slate-400') }} text-xs"></i>
                        {{ $canal->grabador->nombre }} ({{ $canal->grabador->ip }})
                        @if($tipo === 'tv' || $tipo === 'radio')
                            <span class="inline-flex ml-auto px-2 py-0.5 rounded-full text-[10px] font-medium {{ $tipo === 'tv' ? 'bg-purple-100 text-purple-700' : 'bg-emerald-100 text-emerald-700' }}">{{ $tipo === 'tv' ? 'TV' : 'Radio' }}</span>
                        @endif
                    </div>
                </div>

                <div>
                    <label class="block text-sm font-medium text-slate-700 mb-1.5">Nombre del Slot</label>
                    <input type="text" name="slot_nombre" value="{{ $canal->slot_nombre }}" required
                           class="w-full border border-slate-300 rounded-xl px-4 py-2.5 text-sm focus:ring-2 focus:ring-sky-400 focus:border-sky-400 outline-none transition-all">
                </div>

                <div>
                    <label class="block text-sm font-medium text-slate-700 mb-1.5">
                        Link de Origen <span class="text-slate-400 font-normal">(URL del stream)</span>
                    </label>
                    <input type="url" name="link_origen" value="{{ $canal->link_origen }}"
                           class="w-full border border-slate-300 rounded-xl px-4 py-2.5 text-sm font-mono focus:ring-2 focus:ring-sky-400 focus:border-sky-400 outline-none transition-all"
                           placeholder="http://ejemplo.com/stream.mp3">
                    <p class="text-xs text-slate-400 mt-1">
                        @if($canal->api_canal_id)
                            Actualiza el link para cambiar la fuente del stream
                        @else
                            Al guardar con un link válido, el canal se creará automáticamente en el grabador
                        @endif
                    </p>
                </div>

                <div class="rounded-xl border border-dashed border-sky-200 bg-sky-50/50 p-4">
                    <div class="flex flex-wrap items-center gap-2 mb-1.5">
                        <label for="pagina_medio_url" class="block text-sm font-medium text-slate-700">
                            ¿Solo tienes la página del medio? <span class="text-slate-400 font-normal">(opcional)</span>
                        </label>
                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-semibold uppercase tracking-wide bg-indigo-100 text-indigo-700">
                            <i class="fas fa-wand-magic-sparkles text-[9px]"></i> Apoyo con IA
                        </span>
                    </div>
                    <p class="text-xs text-slate-500 mb-2">
                        @if($tipo === 'tv')
                            Pega aquí el link de la página donde se ve el canal y la IA te ayuda a extraer el link del streaming.
                            Aplica solo para televisión (aproximadamente el 80 % de los medios de streaming que se pueden ver desde Internet).
                        @else
                            Pega aquí el link de la página donde se escucha la emisora y la IA te ayuda a extraer el link del streaming.
                            Aplica solo para emisoras.
                        @endif
                    </p>
                    <div class="flex flex-col sm:flex-row gap-2">
                        <input type="text" id="pagina_medio_url" autocomplete="off" inputmode="url"
                               data-url="{{ route('canales.extraer-link', $canal) }}"
                               class="flex-1 border border-slate-300 rounded-xl px-4 py-2.5 text-sm font-mono bg-white focus:ring-2 focus:ring-sky-400 focus:border-sky-400 outline-none transition-all"
                               placeholder="https://www.emisorascolombianas.co/emisora/...">
                        <button type="button" id="btn-extraer-link"
                                class="inline-flex items-center justify-center gap-2 bg-sky-600 hover:bg-sky-700 text-white px-4 py-2.5 rounded-xl font-medium text-sm transition-colors shadow-sm disabled:opacity-60 disabled:cursor-not-allowed">
                            <i class="fas fa-wand-magic-sparkles text-xs"></i>
                            <span id="btn-extraer-link-texto">Extraer link</span>
                        </button>
                    </div>
                    <div id="extraer-link-pasos" class="hidden mt-3 space-y-1.5 text-xs"></div>
                    <div id="extraer-link-confirmar" class="hidden mt-3 rounded-lg border border-amber-200 bg-amber-50 p-3">
                        <p class="text-xs font-medium text-amber-800">Streaming detectado</p>
                        <p id="extraer-link-detectado" class="text-xs font-mono text-slate-700 break-all mt-0.5"></p>
                        <p id="extraer-link-confirmar-texto" class="text-xs text-amber-700 mt-1">¿Quieres actualizar el Link de Origen con este link?</p>
                        <div class="flex flex-wrap items-center gap-2 mt-2">
                            <button type="button" id="btn-aplicar-link"
                                    class="inline-flex items-center gap-1.5 bg-green-600 hover:bg-green-700 text-white px-3 py-1.5 rounded-lg text-xs font-medium transition-colors">
                                <i class="fas fa-check text-[10px]"></i> Actualizar link
                            </button>
                            <button type="button" id="btn-mantener-link"
                                    class="inline-flex items-center gap-1.5 bg-white hover:bg-slate-50 text-slate-700 border border-slate-300 px-3 py-1.5 rounded-lg text-xs font-medium transition-colors">
                                Mantener el actual
                            </button>
                        </div>
                    </div>
                    <p id="extraer-link-error" class="hidden mt-2 text-xs text-red-600"></p>
                    <p id="extraer-link-ok" class="hidden mt-2 text-xs text-green-700"></p>
                </div>

                <div>
                    <label class="block text-sm font-medium text-slate-700 mb-1.5">
                        Detalle <span class="text-slate-400 font-normal">(descripción del canal)</span>
                    </label>
                    <textarea name="detalle" rows="2"
                              class="w-full border border-slate-300 rounded-xl px-4 py-2.5 text-sm focus:ring-2 focus:ring-sky-400 focus:border-sky-400 outline-none transition-all resize-none"
                              placeholder="Ej: Canal principal de noticias, frecuencia 99.1 FM...">{{ $canal->detalle }}</textarea>
                </div>

                <div>
                    <label class="flex items-center gap-3 cursor-pointer group">
                        <div class="relative">
                            <input type="checkbox" name="activo" value="1"
                                   {{ $canal->activo ? 'checked' : '' }}
                                   class="sr-only peer">
                            <div class="w-10 h-6 bg-slate-200 peer-checked:bg-sky-600 rounded-full transition-colors"></div>
                            <div class="absolute left-0.5 top-0.5 w-5 h-5 bg-white rounded-full shadow-sm transition-transform peer-checked:translate-x-4"></div>
                        </div>
                        <div>
                            <span class="text-sm font-medium text-slate-700 group-hover:text-slate-900 transition-colors">Activo</span>
                            <p class="text-xs text-slate-400">Permitir ejecutar grabaciones en este canal</p>
                        </div>
                    </label>
                </div>
            </div>

            <div class="flex items-center gap-3 mt-8 pt-6 border-t border-slate-200">
                <button id="btn-guardar" type="submit"
                        class="flex items-center gap-2 bg-sky-600 hover:bg-sky-700 text-white px-6 py-2.5 rounded-xl font-medium transition-colors shadow-sm">
                    <i class="fas fa-save text-sm"></i>
                    <span id="btn-guardar-texto">{{ $canal->api_canal_id ? 'Guardar y Sincronizar' : 'Guardar y Registrar en API' }}</span>
                </button>
                <a href="{{ route('canales.index') }}"
                   class="px-6 py-2.5 rounded-xl border border-slate-300 text-slate-700 hover:bg-slate-50 font-medium transition-colors">
                    Cancelar
                </a>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    const form = document.getElementById('form-canal');
    const btnGuardar = document.getElementById('btn-guardar');
    const btnTexto = document.getElementById('btn-guardar-texto');
    const toastEl = document.getElementById('toast');
    const toastMsg = document.getElementById('toast-msg');
    let toastTimer = null;

    function mostrarToast(mensaje, exito) {
        toastEl.classList.remove('hidden', 'bg-green-600', 'bg-red-600');
        toastEl.classList.add(exito ? 'bg-green-600' : 'bg-red-600');
        toastMsg.textContent = mensaje;
        if (toastTimer) clearTimeout(toastTimer);
        toastTimer = setTimeout(() => toastEl.classList.add('hidden'), 5000);
    }

    const linkOrigen = form.querySelector('[name="link_origen"]');
    const detalle = form.querySelector('[name="detalle"]');
    const paginaInput = document.getElementById('pagina_medio_url');
    const btnExtraer = document.getElementById('btn-extraer-link');
    const btnExtraerTexto = document.getElementById('btn-extraer-link-texto');
    const pasosEl = document.getElementById('extraer-link-pasos');
    const errorEl = document.getElementById('extraer-link-error');
    const okEl = document.getElementById('extraer-link-ok');
    const confirmarEl = document.getElementById('extraer-link-confirmar');
    const detectadoEl = document.getElementById('extraer-link-detectado');
    const confirmarTexto = document.getElementById('extraer-link-confirmar-texto');
    const btnAplicar = document.getElementById('btn-aplicar-link');
    const btnMantener = document.getElementById('btn-mantener-link');
    let extrayendo = false;
    let linkExtraido = null;
    let linkAnterior = null;

    function limpiarMensajesExtraccion() {
        errorEl.classList.add('hidden');
        okEl.classList.add('hidden');
        confirmarEl.classList.add('hidden');
        errorEl.textContent = '';
        okEl.textContent = '';
        detectadoEl.textContent = '';
        linkExtraido = null;
    }

    function mostrarErrorExtraccion(mensaje) {
        errorEl.textContent = mensaje;
        errorEl.classList.remove('hidden');
    }

    function registrarPasoExtraccion(ev) {
        const id = ev.id || ('paso-' + (pasosEl.children.length + 1));
        const estado = ev.estado || 'info';
        const icono = estado === 'ok' ? 'fa-circle-check text-green-600'
            : estado === 'error' ? 'fa-circle-xmark text-red-500'
            : 'fa-circle-info text-sky-500';
        let item = pasosEl.querySelector('[data-paso="' + id + '"]');
        if (!item) {
            item = document.createElement('div');
            item.dataset.paso = id;
            item.className = 'flex items-start gap-2 text-slate-600';
            const icon = document.createElement('i');
            icon.className = 'fas ' + icono + ' mt-0.5';
            const texto = document.createElement('span');
            texto.className = 'paso-texto';
            item.appendChild(icon);
            item.appendChild(texto);
            pasosEl.appendChild(item);
        } else {
            item.querySelector('i').className = 'fas ' + icono + ' mt-0.5';
        }
        item.querySelector('.paso-texto').textContent = ev.texto || '';
    }

    function mostrarConfirmacionExtraccion(res) {
        linkExtraido = res;
        detectadoEl.textContent = res.url_stream;
        const actual = (linkOrigen.value || '').trim();
        confirmarTexto.textContent = actual !== ''
            ? 'El Link de Origen actual solo se reemplazará si confirmas.'
            : '¿Quieres usar este link en Link de Origen?';
        okEl.classList.add('hidden');
        confirmarEl.classList.remove('hidden');
    }

    function aplicarLinkExtraido() {
        if (!linkExtraido || !linkExtraido.url_stream) return;

        const actual = (linkOrigen.value || '').trim();
        linkAnterior = actual !== '' ? actual : null;
        linkOrigen.value = linkExtraido.url_stream;
        if (detalle && detalle.value.trim() === '' && linkExtraido.nombre_sugerido) {
            detalle.value = linkExtraido.nombre_sugerido;
        }

        confirmarEl.classList.add('hidden');
        okEl.textContent = '';
        const texto = document.createElement('span');
        texto.textContent = 'Link de Origen actualizado' + (linkExtraido.tecnica ? ' (' + linkExtraido.tecnica + ')' : '') + '. Revisa y pulsa Guardar y Sincronizar.';
        okEl.appendChild(texto);
        if (linkAnterior !== null) {
            const btnRestaurar = document.createElement('button');
            btnRestaurar.type = 'button';
            btnRestaurar.id = 'btn-restaurar-link';
            btnRestaurar.className = 'ml-2 underline font-medium hover:text-green-900';
            btnRestaurar.textContent = 'Restaurar link anterior';
            btnRestaurar.addEventListener('click', function () {
                if (linkAnterior === null) return;
                linkOrigen.value = linkAnterior;
                linkAnterior = null;
                okEl.textContent = 'Link anterior restaurado. No se cambió el campo.';
            });
            okEl.appendChild(btnRestaurar);
        }
        okEl.classList.remove('hidden');
        linkExtraido = null;
    }

    function mantenerLinkActual() {
        linkExtraido = null;
        confirmarEl.classList.add('hidden');
        okEl.textContent = 'Se mantuvo el Link de Origen actual.';
        okEl.classList.remove('hidden');
    }

    function extraerLink() {
        if (extrayendo) return;

        const url = (paginaInput.value || '').trim();
        limpiarMensajesExtraccion();

        if (url === '') {
            mostrarErrorExtraccion('Pega primero el link de la página del medio.');
            return;
        }
        if (!/^https?:\/\//i.test(url)) {
            mostrarErrorExtraccion('El link debe comenzar con http:// o https://');
            return;
        }

        extrayendo = true;
        const textoOriginal = btnExtraerTexto.textContent;
        btnExtraer.disabled = true;
        btnExtraerTexto.textContent = 'Extrayendo…';
        pasosEl.innerHTML = '';
        pasosEl.classList.remove('hidden');

        const tokenInput = form.querySelector('input[name="_token"]');
        const token = tokenInput ? tokenInput.value : '';

        fetch(paginaInput.dataset.url, {
            method: 'POST',
            headers: {
                'Accept': 'application/x-ndjson',
                'X-Requested-With': 'XMLHttpRequest',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': token,
            },
            body: JSON.stringify({ url: url }),
        })
        .then(function (res) {
            if (!res.ok || !res.body) {
                return res.json().catch(function () { return {}; }).then(function (data) {
                    throw new Error(data.error || data.message || ('respuesta ' + res.status));
                });
            }

            const reader = res.body.getReader();
            const decoder = new TextDecoder();
            let buffer = '';
            let resultado = null;
            let error = null;

            function procesarLinea(line) {
                if (!line) return;
                let ev;
                try { ev = JSON.parse(line); } catch (e) { return; }
                if (ev.type === 'paso') {
                    registrarPasoExtraccion(ev);
                } else if (ev.type === 'resultado') {
                    resultado = ev.resultado;
                } else if (ev.type === 'error') {
                    error = ev.error || 'No se pudo extraer el link.';
                }
            }

            function leer() {
                return reader.read().then(function (chunk) {
                    if (chunk.done) {
                        buffer += decoder.decode();
                        if (buffer.trim()) procesarLinea(buffer.trim());
                        if (error) throw new Error(error);
                        return;
                    }
                    buffer += decoder.decode(chunk.value, { stream: true });
                    let idx;
                    while ((idx = buffer.indexOf('\n')) >= 0) {
                        const line = buffer.slice(0, idx).trim();
                        buffer = buffer.slice(idx + 1);
                        procesarLinea(line);
                    }
                    if (error) throw new Error(error);
                    return leer();
                });
            }

            return leer().then(function () {
                if (error) throw new Error(error);
                if (!resultado) throw new Error('La extracción no devolvió resultado.');
                return resultado;
            });
        })
        .then(function (res) {
            if (!res || !res.url_stream) {
                throw new Error('No se encontró un stream grabable en esa página.');
            }
            mostrarConfirmacionExtraccion(res);
        })
        .catch(function (e) {
            mostrarErrorExtraccion((e && e.message) ? e.message : 'No se pudo extraer el link.');
        })
        .finally(function () {
            extrayendo = false;
            btnExtraer.disabled = false;
            btnExtraerTexto.textContent = textoOriginal;
        });
    }

    btnExtraer.addEventListener('click', extraerLink);
    paginaInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            extraerLink();
        }
    });
    paginaInput.addEventListener('paste', function () {
        setTimeout(function () {
            const v = (paginaInput.value || '').trim();
            if (/^https?:\/\//i.test(v)) extraerLink();
        }, 60);
    });
    btnAplicar.addEventListener('click', aplicarLinkExtraido);
    btnMantener.addEventListener('click', mantenerLinkActual);
    linkOrigen.addEventListener('input', function () {
        if (!confirmarEl.classList.contains('hidden')) {
            confirmarEl.classList.add('hidden');
            linkExtraido = null;
        }
    });

    form.addEventListener('submit', function (e) {
        e.preventDefault();

        const textoOriginal = btnTexto.textContent.trim();
        btnGuardar.disabled = true;
        btnTexto.textContent = 'Guardando...';

        const formData = new FormData(form);

        apiFetch(form.action, {
            method: 'POST',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json',
            },
            body: formData,
        })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            if (data.success) {
                mostrarToast(data.message || 'Canal guardado', true);
                setTimeout(function () {
                    window.location.href = '{{ route('canales.index') }}';
                }, 1800);
            } else {
                mostrarToast(data.message || 'Error al guardar', false);
                btnTexto.textContent = textoOriginal;
                btnGuardar.disabled = false;
            }
        })
        .catch(function () {
            mostrarToast('No se pudo conectar con el servidor', false);
            btnTexto.textContent = textoOriginal;
        })
        .finally(function () {
            btnGuardar.disabled = false;
        });
    });
})();
</script>
@endsection
