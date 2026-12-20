@extends('layouts.app')

@section('title', 'Grabación a demanda - Tcloud')

@section('content')
@php
    $esAdmin = session('user_role') === 'admin';
    $periodosControl = [
        '45d' => 'Últimos 45 días',
        '3m' => 'Últimos 3 meses',
        '6m' => 'Últimos 6 meses',
        '1a' => 'Último año',
        'todo' => 'Todo el registro',
    ];
@endphp
<div class="p-6" x-data="grabacionManager()" x-init="init()" data-admin="{{ $esAdmin ? '1' : '0' }}">

    <div class="mb-4 sm:mb-6 flex items-start justify-between gap-3">
        <div class="min-w-0">
            <h1 class="text-lg sm:text-2xl font-bold text-slate-800">Grabación a demanda</h1>
            <p class="text-xs sm:text-sm text-slate-500 mt-0.5">
                Pega la <strong>página donde se emite</strong> el medio. Encuentra el stream, te dice si es grabable
                y reserva una franja en un slot libre. Recibes enlaces de solo lectura del rango pedido (3 días).
            </p>
        </div>
        <button onclick="startGrabacionTour()"
                class="shrink-0 flex items-center gap-2 px-4 py-2 bg-purple-600 hover:bg-purple-700 text-white rounded-xl text-sm font-medium transition-colors"
                title="Guía interactiva">
            <i class="fas fa-map-marked-alt"></i>
            <span class="hidden sm:inline">Guía</span>
        </button>
    </div>

    <!-- Toast -->
    <div x-cloak x-show="toast" x-transition
         :class="toast?.type === 'success' ? 'bg-green-600' : 'bg-red-600'"
         class="fixed top-4 right-4 z-50 px-4 py-3 rounded-xl text-white shadow-lg text-sm font-medium">
        <span x-text="toast?.msg"></span>
    </div>

    <!-- ================= PESTAÑAS ================= -->
    <div class="flex items-center gap-1 mb-5 border-b border-slate-200" data-grabacion-tour="tabs">
        <button @click="irANueva()"
                class="px-4 py-2.5 text-sm font-medium border-b-2 -mb-px transition-colors"
                :class="tab === 'nueva' ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-700'">
            <i class="fas fa-record-vinyl mr-1.5"></i>Nueva grabación
        </button>
        <button @click="tab = 'mias'; loadHistorial()"
                class="px-4 py-2.5 text-sm font-medium border-b-2 -mb-px transition-colors"
                :class="tab === 'mias' ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-700'">
            <i class="fas fa-list-check mr-1.5"></i>Mis grabaciones
            <span class="ml-1 text-xs text-slate-400" x-text="'(' + (historial.total || 0) + ')'"></span>
        </button>
        @if($esAdmin)
        <button @click="tab = 'control'; if (!control) loadControl()"
                data-grabacion-tour="control"
                class="px-4 py-2.5 text-sm font-medium border-b-2 -mb-px transition-colors"
                :class="tab === 'control' ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-700'">
            <i class="fas fa-chart-column mr-1.5"></i>Control por cliente
        </button>
        <button @click="tab = 'config'; loadConfig(); cargarNodos()"
                data-grabacion-tour="config-tab"
                class="px-4 py-2.5 text-sm font-medium border-b-2 -mb-px transition-colors"
                :class="tab === 'config' ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-700'">
            <i class="fas fa-sliders mr-1.5"></i>Configuración del módulo
        </button>
        @endif
    </div>

    <!-- ================= NUEVA (4 pasos) ================= -->
    <section x-show="tab === 'nueva'">

        <div class="flex items-center gap-2 mb-5 flex-wrap" data-grabacion-tour="pasos">
            <div class="flex items-center gap-1.5 text-xs font-semibold px-3 py-1.5 rounded-full border"
                 :class="paso >= 1 ? 'bg-brand-50 border-brand-200 text-brand-700' : 'bg-white border-slate-200 text-slate-500'">
                <span x-text="paso > 1 ? '✓' : '1'"></span> Enlace
            </div>
            <div class="flex items-center gap-1.5 text-xs font-semibold px-3 py-1.5 rounded-full border"
                 :class="paso >= 2 ? 'bg-brand-50 border-brand-200 text-brand-700' : 'bg-white border-slate-200 text-slate-500'">
                <span x-text="paso > 2 ? '✓' : '2'"></span> Ventana y slot
            </div>
            <div class="flex items-center gap-1.5 text-xs font-semibold px-3 py-1.5 rounded-full border"
                 :class="paso >= 3 ? 'bg-brand-50 border-brand-200 text-brand-700' : 'bg-white border-slate-200 text-slate-500'">
                <span x-text="paso > 3 ? '✓' : '3'"></span> Confirmar
            </div>
            <div class="flex items-center gap-1.5 text-xs font-semibold px-3 py-1.5 rounded-full border"
                 :class="paso >= 4 ? 'bg-green-50 border-green-200 text-green-700' : 'bg-white border-slate-200 text-slate-500'">
                <span x-text="paso > 3 ? '✓' : '4'"></span> Listo
            </div>
        </div>

        <!-- PASO 1: enlace + panel derecho fijo de historial -->
        <div x-show="paso === 1" class="grid grid-cols-1 xl:grid-cols-[minmax(0,1fr)_380px] gap-5 items-start mb-5">
        <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5" data-grabacion-tour="enlace">
            <h2 class="text-sm font-semibold text-slate-500 uppercase tracking-wider mb-1">¿De dónde quieres grabar?</h2>
            <p class="text-xs text-slate-500 mb-4">No necesitas el link de stream: pega la <strong>página del medio</strong>.
                Si el medio ya está en <a href="/solicitud-puntual" class="text-brand-600 hover:underline">Solicitud Puntual</a>, use ese camino — el material ya existe.</p>

            <div class="flex flex-col lg:flex-row gap-3">
                <div class="flex-1 relative">
                    <i class="fas fa-link absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-xs"></i>
                    <input type="url" x-ref="urlInput" x-model="form.url" @keydown.enter="analizar()"
                           name="grabacion_demanda_url" autocomplete="off" autocorrect="off" autocapitalize="off"
                           spellcheck="false" readonly
                           @pointerdown="$el.removeAttribute('readonly')"
                           @focus="$el.removeAttribute('readonly')"
                           placeholder="Ej: https://www.radiocandelaria.com"
                           class="w-full pl-9 pr-3 py-2.5 border border-slate-300 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                </div>
                <button @click="analizar()" :disabled="analizando || !(form.url || '').trim()"
                        class="px-5 py-2.5 bg-brand-600 hover:bg-brand-700 disabled:opacity-40 text-white rounded-xl text-sm font-semibold whitespace-nowrap">
                    <i class="fas fa-wand-magic-sparkles mr-1.5" :class="analizando && 'animate-spin'"></i>
                    <span x-text="analizando ? 'Analizando…' : 'Analizar'"></span>
                </button>
            </div>

            <!-- Chips demo para probar rápido -->
            <div class="flex flex-wrap gap-2 mt-3">
                <button type="button" @click="form.url = 'https://www.radiocandelaria.com'; analizar()" class="text-[11px] px-2.5 py-1 rounded-full border border-dashed border-slate-300 text-slate-500 hover:border-brand-400 hover:text-brand-600">demo radio</button>
                <button type="button" @click="form.url = 'https://canalcncmedellin.com'; analizar()" class="text-[11px] px-2.5 py-1 rounded-full border border-dashed border-slate-300 text-slate-500 hover:border-brand-400 hover:text-brand-600">demo TV</button>
                <button type="button" @click="form.url = 'https://www.netflix.com/watch'; analizar()" class="text-[11px] px-2.5 py-1 rounded-full border border-dashed border-slate-300 text-slate-500 hover:border-brand-400 hover:text-brand-600">demo no grabable</button>
            </div>

            <!-- Progreso del análisis (paso a paso) -->
            <div x-show="pasos.length > 0 && paso === 1" x-cloak
                 class="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-3">
                <div class="space-y-1.5">
                    <template x-for="p in pasos" :key="p.id">
                        <div class="flex items-start gap-2 text-xs">
                            <span class="mt-0.5 shrink-0">
                                <i class="fas fa-check-circle text-green-600" x-show="p.estado === 'ok'"></i>
                                <i class="fas fa-times-circle text-red-600" x-show="p.estado === 'error'"></i>
                                <i class="fas fa-circle-notch animate-spin text-brand-600"
                                   x-show="p.estado !== 'ok' && p.estado !== 'error'"></i>
                            </span>
                            <span :class="p.estado === 'error' ? 'text-red-700' : (p.estado === 'ok' ? 'text-slate-700' : 'text-slate-500')"
                                  x-text="p.texto"></span>
                        </div>
                    </template>
                </div>
            </div>

            <!-- ¿El medio ya está en cobertura? (Solicitud Puntual) -->
            <div x-show="analisis && analisis.puntual_sugerencia && analisis.puntual_sugerencia.coincidencias && analisis.puntual_sugerencia.coincidencias.length > 0"
                 x-cloak
                 class="mt-4 relative overflow-hidden rounded-2xl border-2 border-blue-400 bg-gradient-to-br from-blue-600 via-indigo-600 to-brand-700 p-4 md:p-5 text-white shadow-xl">
                <div class="absolute -right-10 -top-10 w-44 h-44 rounded-full bg-white/10 blur-2xl pointer-events-none"></div>
                <div class="absolute -left-12 -bottom-16 w-44 h-44 rounded-full bg-cyan-300/20 blur-2xl pointer-events-none"></div>
                <div class="relative flex items-start gap-3">
                    <div class="relative shrink-0">
                        <span class="absolute inline-flex h-full w-full rounded-full bg-white/50 animate-ping"></span>
                        <span class="relative flex h-11 w-11 items-center justify-center rounded-2xl bg-white/20 border border-white/30">
                            <i class="fas fa-satellite-dish text-lg"></i>
                        </span>
                    </div>
                    <div class="flex-1 min-w-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-base md:text-lg font-extrabold tracking-tight">Este medio ya está en cobertura</span>
                            <span class="text-[10px] uppercase tracking-wider font-bold px-2 py-0.5 rounded-full bg-white/20 border border-white/30">
                                Cobertura disponible
                            </span>
                        </div>
                        <p class="mt-1 text-xs md:text-sm text-blue-50 leading-snug">
                            No es necesario que pidas grabación a demanda: este medio lo tenemos dentro de nuestra cobertura, lo puedes pedir en <strong class="font-bold text-white">Solicitud Puntual</strong>.
                        </p>

                        <div class="mt-3 space-y-2">
                            <template x-for="m in (analisis && analisis.puntual_sugerencia && analisis.puntual_sugerencia.coincidencias) || []" :key="m.medio_id">
                                <div class="flex flex-wrap items-center gap-3 rounded-xl bg-white/10 border border-white/25 px-3 py-2.5 backdrop-blur-sm">
                                    <div class="min-w-0 flex-1">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="text-sm md:text-base font-bold truncate" x-text="m.name"></span>
                                            <span x-show="m.asignado" class="text-[10px] font-bold px-1.5 py-0.5 rounded-full bg-emerald-400/25 border border-emerald-200/40 text-emerald-50">
                                                Ya lo tienes en Mis Archivos
                                            </span>
                                        </div>
                                        <div class="text-[11px] text-blue-100"
                                             x-text="(m.media_kind === 'tv' ? 'TV' : 'Radio') + (m.region ? ' · ' + m.region : '') + (m.storage ? ' · ' + m.storage : '')"></div>
                                    </div>
                                    <a :href="m.url_destino"
                                       class="inline-flex items-center gap-2 rounded-xl bg-white text-blue-700 hover:bg-blue-50 px-4 py-2 text-xs font-extrabold shadow-lg animate-pulse">
                                        <span x-text="m.asignado ? 'Ir a Mis Archivos' : 'Ir a Solicitud Puntual'"></span>
                                        <i class="fas fa-arrow-right"></i>
                                    </a>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Veredicto -->
            <div x-show="analisis && paso === 1" class="mt-5">
                <div class="rounded-xl border p-4" :class="veredictoClase()">
                    <div class="flex items-center gap-2 font-semibold text-sm mb-3">
                        <span x-show="veredictoEstado() === 'grabable'" class="w-2.5 h-2.5 rounded-full bg-green-500"></span>
                        <span x-show="veredictoEstado() === 'transcodificar'" class="w-2.5 h-2.5 rounded-full bg-amber-500"></span>
                        <span x-show="veredictoEstado() === 'no_grabable'" class="w-2.5 h-2.5 rounded-full bg-red-500"></span>
                        <span x-text="veredictoTexto()"></span>
                    </div>

                    <div x-show="veredictoEstado() === 'no_grabable'" class="text-xs text-slate-600" x-text="analisis ? analisis.veredicto_motivo : ''"></div>

                    <div x-show="veredictoEstado() !== 'no_grabable'" class="grid sm:grid-cols-2 gap-3">
                        <div class="{{ $esAdmin ? '' : 'sm:col-span-2' }}">
                            <label class="text-xs font-semibold text-slate-500">Nombre del medio</label>
                            <input type="text" x-model="form.nombre"
                                   class="mt-1 w-full border border-slate-300 rounded-xl px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                            @unless($esAdmin)
                            <p class="mt-1 text-[11px] text-slate-400">Puedes cambiarlo por el nombre que quieras; así quedará guardado en tus grabaciones.</p>
                            @endunless
                        </div>
                        @if($esAdmin)
                        <div>
                            <label class="text-xs font-semibold text-slate-500">Tipo</label>
                            <input type="text" :value="analisis && analisis.media_kind === 'tv' ? 'TV' : 'Radio'" readonly
                                   class="mt-1 w-full border border-slate-300 rounded-xl px-3 py-2 text-sm bg-slate-50">
                        </div>
                        <div class="sm:col-span-2">
                            <button type="button" @click="verLinkStream = !verLinkStream"
                                    class="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-500 hover:text-brand-700">
                                <i class="fas" :class="verLinkStream ? 'fa-chevron-down' : 'fa-chevron-right'"></i>
                                <span>Link de streaming detectado</span>
                                <span class="text-[10px] font-normal text-slate-400" x-text="verLinkStream ? '(ocultar)' : '(mostrar)'"></span>
                            </button>
                            <div x-show="verLinkStream" x-cloak
                                 class="mt-1 font-mono text-xs bg-slate-50 border border-slate-200 rounded-lg px-2.5 py-2 break-all"
                                 x-text="analisis ? analisis.url_stream : ''"></div>
                        </div>
                        @endif
                        <div class="sm:col-span-2">
                            <label class="text-xs font-semibold text-slate-500"
                                   x-text="esTv() ? 'Verifica la señal de video antes de continuar' : 'Escucha la señal en vivo antes de continuar'"></label>
                            <div class="mt-1 rounded-xl border border-slate-200 bg-white p-3">
                                <div x-show="esTv()" class="flex flex-col items-start gap-2">
                                    <div class="w-full max-w-[320px] aspect-video rounded-xl overflow-hidden bg-black border border-slate-200 shadow-sm">
                                        <video x-ref="previewVideo"
                                               controls
                                               playsinline
                                               preload="none"
                                               class="w-full h-full object-contain bg-black"
                                               :src="esHls() ? null : previewUrl()"
                                               x-on:error="audioError = true"
                                               x-on:playing="audioError = false"></video>
                                    </div>
                                    <span class="text-[10px] text-slate-400">Vista previa de video · se carga solo al pulsar play</span>
                                </div>
                                <audio x-show="!esTv()"
                                       x-ref="previewAudio"
                                       controls
                                       preload="none"
                                       class="w-full h-10"
                                       :src="esHls() ? null : previewUrl()"
                                       x-on:error="audioError = true"
                                       x-on:playing="audioError = false"></audio>
                                <p x-show="audioError" class="mt-2 text-[11px] text-amber-700">
                                    El navegador no pudo reproducir este stream. No te preocupes: la señal ya fue validada por el grabador y puedes continuar para grabar igual.
                                </p>
                                <div class="mt-3 flex flex-wrap items-center gap-2">
                                    <span class="text-xs text-slate-500" x-text="esTv() ? '¿Se ve la señal?' : '¿Se escucha la señal?'"></span>
                                    <button type="button" @click="confirmarSenal('si')"
                                            class="px-3 py-1.5 rounded-lg border text-xs font-semibold transition-colors"
                                            :class="confirmacionSenal === 'si' ? 'bg-green-600 border-green-600 text-white' : 'border-green-300 text-green-700 hover:bg-green-50'">
                                        <i class="fas fa-check mr-1"></i><span x-text="esTv() ? 'Sí, se ve' : 'Sí, se escucha'"></span>
                                    </button>
                                    <button type="button" @click="confirmarSenal('no')"
                                            class="px-3 py-1.5 rounded-lg border text-xs font-semibold transition-colors"
                                            :class="confirmacionSenal === 'no' ? 'bg-amber-500 border-amber-500 text-white' : 'border-amber-300 text-amber-700 hover:bg-amber-50'">
                                        <i class="fas fa-times mr-1"></i><span x-text="esTv() ? 'No se ve' : 'No se escucha'"></span>
                                    </button>
                                </div>
                                <p x-show="confirmacionSenal === 'no'" class="mt-2 text-xs text-amber-700 font-medium">
                                    No hay problema: el grabador ya validó que el streaming tiene contenido. Si confías, puedes continuar.
                                </p>
                                <div class="mt-3 flex items-start gap-2 rounded-xl border border-blue-200 bg-blue-50 p-3 text-[11px] text-blue-900">
                                    <i class="fas fa-circle-info text-blue-600 mt-0.5"></i>
                                    <p>
                                        <strong>Aviso:</strong> el 80 % de los medios se reproducen en el navegador. Si aquí no se reproduce,
                                        no hay problema: el grabador ya validó que el streaming tiene contenido. Esta comprobación es solo
                                        una validación humana; <strong>si confías, puedes continuar</strong>.
                                    </p>
                                </div>
                            </div>
                        </div>
                        <div class="sm:col-span-2 text-xs text-slate-500"
                             x-text="veredictoEstado() === 'transcodificar' ? 'El origen requiere transcodificación: la grabación tarda un poco más en iniciar.' : ''"></div>
                    </div>
                </div>

                <div x-show="veredictoEstado() === 'no_grabable'" class="mt-3 text-xs text-slate-500 bg-blue-50 border border-blue-200 rounded-xl p-3">
                    ¿El medio ya lo graba alguien más? Búscalo en <a href="/solicitud-puntual" class="text-brand-600 hover:underline">Solicitud Puntual</a> — ahí el material existe y la entrega es inmediata.
                </div>

                <div x-show="analisis && analisis.reservable" class="flex items-center justify-end gap-3 mt-4">
                    <span class="text-xs text-slate-500">Si confías en la señal validada por el grabador, dale continuar.</span>
                    <button @click="paso2()"
                            class="px-5 py-2.5 bg-brand-600 hover:bg-brand-700 text-white rounded-xl text-sm font-semibold">
                        Continuar
                    </button>
                </div>
            </div>
        </div>

        <!-- Panel derecho fijo: historial de búsquedas -->
        <aside class="bg-white rounded-xl shadow-sm border border-slate-200 flex flex-col overflow-hidden xl:sticky xl:top-4 xl:max-h-[calc(100vh-6rem)]"
               data-grabacion-tour="historial">
            <div class="flex items-center justify-between px-4 py-3 border-b border-slate-200 bg-slate-50">
                <div class="flex items-center gap-2.5">
                    <span class="w-9 h-9 rounded-xl bg-brand-50 text-brand-600 flex items-center justify-center">
                        <i class="fas fa-clock-rotate-left text-sm"></i>
                    </span>
                    <div>
                        <div class="text-sm font-bold text-slate-800">Historial de búsquedas</div>
                        <div class="text-[11px] text-slate-400">Últimas 30 · haz clic para reutilizar el medio</div>
                    </div>
                </div>
                <button type="button" @click="cargarBusquedas()" title="Actualizar historial"
                        class="w-8 h-8 rounded-lg text-slate-400 hover:text-brand-600 hover:bg-brand-50 flex items-center justify-center">
                    <i class="fas" :class="busqCargando ? 'fa-circle-notch animate-spin' : 'fa-rotate-right'"></i>
                </button>
            </div>
            <div class="flex items-center gap-1.5 px-3 py-2 border-b border-slate-100 bg-white">
                <button type="button" @click="histCategoria = ''"
                        class="text-[10px] font-bold px-2.5 py-1 rounded-full border transition-colors"
                        :class="histCategoria === '' ? 'bg-brand-600 border-brand-600 text-white' : 'bg-white border-slate-200 text-slate-600 hover:border-brand-300'">Todos</button>
                <button type="button" @click="histCategoria = 'radio'"
                        class="text-[10px] font-bold px-2.5 py-1 rounded-full border transition-colors"
                        :class="histCategoria === 'radio' ? 'bg-blue-600 border-blue-600 text-white' : 'bg-white border-slate-200 text-slate-600 hover:border-blue-300'">Radio</button>
                <button type="button" @click="histCategoria = 'tv'"
                        class="text-[10px] font-bold px-2.5 py-1 rounded-full border transition-colors"
                        :class="histCategoria === 'tv' ? 'bg-purple-600 border-purple-600 text-white' : 'bg-white border-slate-200 text-slate-600 hover:border-purple-300'">TV</button>
            </div>
            <div class="flex-1 overflow-y-auto p-3 space-y-1.5">
                <template x-for="b in historialFiltrado()" :key="b.url">
                    <button type="button" @click="usarBusqueda(b)"
                            class="w-full text-left rounded-xl border border-slate-200 hover:border-brand-300 hover:bg-brand-50/60 p-3 transition-colors">
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="flex items-center gap-1.5">
                                    <span x-show="b.media_kind" class="text-[9px] font-bold uppercase px-1.5 py-0.5 rounded-full border shrink-0"
                                          :class="b.media_kind === 'tv' ? 'bg-purple-100 text-purple-700 border-purple-200' : 'bg-blue-100 text-blue-700 border-blue-200'"
                                          x-text="b.media_kind === 'tv' ? 'TV' : 'Radio'"></span>
                                    <div class="text-sm font-semibold text-slate-800 truncate" x-text="b.nombre"></div>
                                </div>
                                <div class="text-[11px] text-slate-400 truncate" x-text="b.url"></div>
                            </div>
                            <div class="flex items-center gap-1 shrink-0">
                                <span x-show="b.veces > 1" class="text-[10px] font-semibold px-1.5 py-0.5 rounded-full bg-slate-100 text-slate-500" x-text="b.veces + '×'"></span>
                                <i class="fas fa-arrow-right text-[10px] text-slate-300"></i>
                            </div>
                        </div>
                        <div class="mt-1.5 flex items-center gap-1.5 text-[10px]">
                            <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-full border"
                                  :class="(b.veredicto === 'grabable' || b.veredicto === 'transcodificar') ? 'border-green-200 text-green-700 bg-green-50' : (b.veredicto === 'no_grabable' ? 'border-red-200 text-red-600 bg-red-50' : 'border-slate-200 text-slate-500 bg-slate-50')">
                                <i class="fas"
                                   :class="(b.veredicto === 'grabable' || b.veredicto === 'transcodificar') ? 'fa-check-circle' : (b.veredicto === 'no_grabable' ? 'fa-times-circle' : 'fa-clock')"></i>
                                <span x-text="(b.veredicto === 'grabable' || b.veredicto === 'transcodificar') ? 'Grabable' : (b.veredicto === 'no_grabable' ? 'No grabable' : 'Buscado')"></span>
                            </span>
                            <span x-show="b.tecnica" class="text-slate-400" x-text="'· ' + b.tecnica"></span>
                        </div>
                    </button>
                </template>
                <div x-show="!historialFiltrado().length" class="p-8 text-center text-xs text-slate-400">
                    <span x-show="busqCargando">Cargando…</span>
                    <span x-show="!busqCargando"
                          x-text="histCategoria ? ('No hay búsquedas de ' + (histCategoria === 'tv' ? 'TV' : 'Radio') + '.') : 'Aún no hay búsquedas recientes. Analiza un enlace y aparecerá aquí.'"></span>
                </div>

                <template x-if="dominiosFiltrados().length > 0">
                    <div class="pt-3 mt-3 border-t border-slate-200">
                        <div class="px-1 pb-2 text-[11px] font-bold uppercase tracking-wide text-slate-400">
                            Dominios registrados (guía)
                        </div>
                        <div class="space-y-1">
                            <template x-for="g in dominiosFiltrados()" :key="g.host">
                                <button type="button" @click="usarDominioGuia(g)"
                                        class="w-full text-left rounded-xl border border-slate-200 hover:border-brand-300 hover:bg-brand-50/60 px-3 py-2">
                                    <div class="flex items-center justify-between gap-2">
                                        <div class="flex items-center gap-1.5 min-w-0">
                                            <span x-show="g.media_kind" class="text-[9px] font-bold uppercase px-1.5 py-0.5 rounded-full border shrink-0"
                                                  :class="g.media_kind === 'tv' ? 'bg-purple-100 text-purple-700 border-purple-200' : 'bg-blue-100 text-blue-700 border-blue-200'"
                                                  x-text="g.media_kind === 'tv' ? 'TV' : 'Radio'"></span>
                                            <span class="text-xs font-semibold text-slate-700 truncate" x-text="g.nombre"></span>
                                        </div>
                                        <span class="text-[10px] text-slate-400 shrink-0" x-text="g.veces + ' usos'"></span>
                                    </div>
                                    <div class="text-[11px] text-slate-400 truncate" x-text="g.host"></div>
                                </button>
                            </template>
                        </div>
                    </div>
                </template>
            </div>
        </aside>
        </div>

        <!-- PASO 2: ventana y slot -->
        <div x-show="paso === 2" class="bg-white rounded-xl shadow-sm border border-slate-200 p-5 mb-5" data-grabacion-tour="ventana">
            <h2 class="text-sm font-semibold text-slate-500 uppercase tracking-wider mb-1">¿Cuándo y en qué slot?</h2>
            <p class="text-xs text-slate-500 mb-4">Los slots se administran solos: si no hay uno libre se crea uno temporal y se libera al terminar.</p>

            <div class="grid lg:grid-cols-2 gap-4">
                <div class="rounded-2xl border border-slate-200 bg-gradient-to-br from-slate-50 via-white to-brand-50/40 p-4">
                    <div class="flex items-center gap-2.5 mb-3">
                        <span class="w-9 h-9 rounded-xl bg-brand-600 text-white flex items-center justify-center shadow-sm">
                            <i class="fas fa-calendar-days text-sm"></i>
                        </span>
                        <div>
                            <div class="text-sm font-bold text-slate-800">Fecha y franja horaria</div>
                            <div class="text-[11px] text-slate-400">Haz clic en la fecha para abrir el calendario</div>
                        </div>
                    </div>

                    <label class="text-xs font-semibold text-slate-500">Fecha personalizada</label>
                    <div class="mt-1 relative">
                        <input type="date" x-ref="fechaInput" x-model="fechaPicker" :min="hoyIso()"
                               @change="fechaDesdePicker()" @click="abrirCalendario()"
                               class="w-full appearance-none border border-slate-300 rounded-xl px-3 py-2.5 pr-11 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-brand-500 cursor-pointer">
                        <button type="button" @click="abrirCalendario()" title="Abrir calendario"
                                class="absolute right-2 top-1/2 -translate-y-1/2 w-8 h-8 rounded-lg bg-brand-50 text-brand-600 hover:bg-brand-100 flex items-center justify-center">
                            <i class="fas fa-calendar-days text-xs"></i>
                        </button>
                    </div>
                    <div class="flex flex-wrap gap-2 mt-2">
                        <button type="button" @click="fechaRapida(1)"
                                class="text-[11px] font-semibold px-3 py-1.5 rounded-full border transition-colors"
                                :class="esFechaRapida(1) ? 'bg-brand-600 border-brand-600 text-white shadow-sm' : 'bg-white border-slate-300 text-slate-600 hover:border-brand-400 hover:text-brand-700'">Hoy</button>
                        <button type="button" @click="fechaRapida(2)"
                                class="text-[11px] font-semibold px-3 py-1.5 rounded-full border transition-colors"
                                :class="esFechaRapida(2) ? 'bg-brand-600 border-brand-600 text-white shadow-sm' : 'bg-white border-slate-300 text-slate-600 hover:border-brand-400 hover:text-brand-700'">Mañana</button>
                        <button type="button" @click="fechaRapida(3)"
                                class="text-[11px] font-semibold px-3 py-1.5 rounded-full border transition-colors"
                                :class="esFechaRapida(3) ? 'bg-brand-600 border-brand-600 text-white shadow-sm' : 'bg-white border-slate-300 text-slate-600 hover:border-brand-400 hover:text-brand-700'">Pasado mañana</button>
                    </div>

                    <div class="grid grid-cols-2 gap-3 mt-4">
                        <div>
                            <label class="text-xs font-semibold text-slate-500">Desde</label>
                            <div class="relative mt-1">
                                <i class="fas fa-clock absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-xs"></i>
                                <input type="time" x-model="form.desde" step="300" @change="cambioDesde()"
                                       :min="minHoraDesdeInput() || null"
                                       class="w-full pl-8 pr-3 border border-slate-300 rounded-xl py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-brand-500">
                            </div>
                        </div>
                        <div>
                            <label class="text-xs font-semibold text-slate-500">Hasta</label>
                            <div class="relative mt-1">
                                <i class="fas fa-clock absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-xs"></i>
                                <input type="time" x-model="form.hasta" step="300" @change="cambioHasta()"
                                       :min="form.desde || null"
                                       class="w-full pl-8 pr-3 border border-slate-300 rounded-xl py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-brand-500">
                            </div>
                        </div>
                    </div>

                    <p x-show="fechaPicker === hoyMas(1) && minHoraHoy()" class="mt-2 text-[11px] text-slate-500"
                       x-text="'Hoy solo puedes agendar desde las ' + (minHoraHoy() || '') + ' en adelante.'"></p>

                    <div class="mt-3 flex flex-wrap items-center gap-2">
                        <span class="text-xs font-semibold text-slate-500">Duración:</span>
                        <button type="button" @click="aplicarDuracion(60)"
                                class="text-[11px] font-semibold px-3 py-1.5 rounded-full border transition-colors"
                                :class="esDuracion(60) ? 'bg-brand-600 border-brand-600 text-white shadow-sm' : 'bg-white border-slate-300 text-slate-600 hover:border-brand-400 hover:text-brand-700'">1 hora</button>
                        <button type="button" @click="aplicarDuracion(120)"
                                class="text-[11px] font-semibold px-3 py-1.5 rounded-full border transition-colors"
                                :class="esDuracion(120) ? 'bg-brand-600 border-brand-600 text-white shadow-sm' : 'bg-white border-slate-300 text-slate-600 hover:border-brand-400 hover:text-brand-700'">2 horas</button>
                        <button type="button" @click="aplicarDuracion(180)"
                                class="text-[11px] font-semibold px-3 py-1.5 rounded-full border transition-colors"
                                :class="esDuracion(180) ? 'bg-brand-600 border-brand-600 text-white shadow-sm' : 'bg-white border-slate-300 text-slate-600 hover:border-brand-400 hover:text-brand-700'">3 horas</button>
                    </div>

                    <p x-show="ventanaError()" class="mt-2 text-[11px] text-red-600 font-medium" x-text="ventanaError()"></p>

                    <div x-show="resumenVentana" class="mt-3 text-xs bg-brand-50 border border-brand-200 rounded-xl p-3 text-brand-900"
                         x-html="resumenVentana"></div>
                </div>

                <div class="rounded-2xl border border-slate-200 bg-white p-4" data-grabacion-tour="slots">
                    <div class="flex items-center justify-between gap-2 mb-3">
                        <div class="flex items-center gap-2.5">
                            <span class="w-9 h-9 rounded-xl bg-green-100 text-green-700 flex items-center justify-center">
                                <i class="fas fa-layer-group text-sm"></i>
                            </span>
                            <div>
                                <div class="text-sm font-bold text-slate-800">
                                    Slots disponibles
                                    <span class="normal-case text-slate-400 font-normal text-xs" x-text="analisis?.media_kind === 'tv' ? '(TV)' : '(radio)'"></span>
                                </div>
                                <div class="text-[11px] text-slate-400">Se asigna automáticamente el primero libre</div>
                            </div>
                        </div>
                        <span x-show="disponibilidad" class="text-[11px] font-bold px-2.5 py-1 rounded-full border shrink-0"
                              :class="disponibilidad && (disponibilidad.libres || 0) > 0 ? 'bg-green-50 text-green-700 border-green-200' : 'bg-amber-50 text-amber-700 border-amber-200'"
                              x-text="(disponibilidad ? (disponibilidad.libres || 0) : 0) + ' libres'"></span>
                    </div>
                    <div class="space-y-2 max-h-96 overflow-y-auto pr-1">
                        <template x-for="slot in (disponibilidad && disponibilidad.slots) || []" :key="slot.canal_id">
                            <div class="rounded-xl border p-3 flex items-center gap-3"
                                 :class="slot.libre ? ((disponibilidad && slot.canal_id === disponibilidad.asignado) ? 'border-green-500 ring-2 ring-green-200 bg-green-50' : 'border-green-200 bg-green-50/60') : 'bg-slate-50 opacity-95'">
                                <div class="flex-1 min-w-0">
                                    <div class="flex items-center gap-2">
                                        <span class="text-sm font-semibold text-slate-700" x-text="slot.slot_nombre"></span>
                                        <span x-show="slot.pool_rol === 'extra'" class="text-[9px] font-bold uppercase px-1.5 py-0.5 rounded-full bg-amber-100 text-amber-700 border border-amber-200">Extra</span>
                                        <span x-show="slot.temporal" class="text-[9px] font-bold uppercase px-1.5 py-0.5 rounded-full bg-purple-100 text-purple-700 border border-purple-200">Temporal</span>
                                    </div>
                                    <div class="text-[11px] text-slate-500"
                                         x-text="slot.libre ? ((disponibilidad && slot.canal_id === disponibilidad.asignado) ? 'Libre · seleccionado automáticamente para tu franja' : 'Libre en esta franja') : ('Ocupado ' + slot.ocupado.map(o => o.inicio + '–' + o.fin).join(', ') + ' por otra solicitud')"></div>
                                </div>
                                <span class="text-[11px] font-semibold px-2 py-0.5 rounded-full border shrink-0"
                                      :class="slot.libre ? ((disponibilidad && slot.canal_id === disponibilidad.asignado) ? 'text-white bg-green-600 border-green-600' : 'text-green-700 border-green-200') : 'text-red-600 border-red-200'"
                                      x-text="slot.libre ? ((disponibilidad && slot.canal_id === disponibilidad.asignado) ? 'Asignado auto' : 'Libre') : 'Ocupado'"></span>
                            </div>
                        </template>
                        <div x-show="disponibilidad && !(disponibilidad.slots || []).length"
                             class="text-xs text-slate-500 border border-dashed border-slate-300 rounded-xl p-3 text-center">
                            No hay slots configurados para ese tipo. Pidele al administrador incorporarlos en el pool.
                        </div>
                    </div>

                    <!-- Sin slots libres: alternativas -->
                    <div x-show="disponibilidad && !!(disponibilidad.alternativas || []).length"
                         class="mt-3 text-xs bg-amber-50 border border-amber-200 rounded-xl p-3 text-amber-900">
                        <strong>No hay slots libres</strong> para esa franja. Primeras ventanas libres: 
                        <template x-for="(a, i) in (disponibilidad && disponibilidad.alternativas) || []" :key="'alt' + i">
                            <button type="button" @click="usarAlternativa(a)"
                                    class="ml-1 mr-2 underline underline-offset-2 text-brand-600 hover:text-brand-700"
                                    x-text="toDisplay(a.fecha) + ' ' + a.inicio + '–' + a.fin"></button>
                        </template>
                    </div>

                    <div x-show="disponibilidad && ((disponibilidad.libres || 0) > 0)"
                         class="mt-3 text-xs bg-green-50 border border-green-200 rounded-xl p-3 text-green-900">
                        <strong>Se puede.</strong> Slot asignado automáticamente:
                        <span class="font-semibold" x-text="slotAsignadoNombre() || '—'"></span>.
                    </div>
                    <div x-show="disponibilidad && ((disponibilidad.libres || 0) === 0) && disponibilidad.puede_crear_temporal"
                         class="mt-3 text-xs bg-amber-50 border border-amber-200 rounded-xl p-3 text-amber-900">
                        No hay slots libres en esta franja; se creará un <strong>slot temporal</strong> automáticamente para tu solicitud.
                    </div>
                </div>
            </div>

            <div class="flex justify-between mt-5">
                <button @click="volverPaso1()" class="px-4 py-2 border border-slate-300 text-slate-600 rounded-xl text-sm font-medium">Volver</button>
                <button @click="paso = 3" :disabled="!puedePasoTres"
                        class="px-5 py-2 bg-brand-600 hover:bg-brand-700 disabled:opacity-40 text-white rounded-xl text-sm font-semibold">Continuar</button>
            </div>
        </div>

        <!-- PASO 3: confirmar -->
        <div x-show="paso === 3" class="bg-white rounded-xl shadow-sm border border-slate-200 p-5 mb-5" data-grabacion-tour="confirmar">
            <h2 class="text-sm font-semibold text-slate-500 uppercase tracking-wider mb-1">Confirma la grabación</h2>
            <p class="text-xs text-slate-500 mb-4">Revisa lo que se va a grabar y en qué condiciones vas a recibirlo.</p>

            <div class="grid lg:grid-cols-2 gap-4">
                <dl class="divide-y divide-dashed divide-slate-200 text-sm">
                    <div class="flex justify-between py-2"><dt class="text-slate-500">Medio</dt><dd class="font-semibold text-right" x-text="form.nombre"></dd></div>
                    <div class="flex justify-between py-2"><dt class="text-slate-500">Tipo</dt><dd class="font-semibold" x-text="analisis?.media_kind === 'tv' ? 'TV' : 'Radio'"></dd></div>
                    <div class="flex justify-between py-2"><dt class="text-slate-500">Ventana</dt><dd class="font-semibold" x-text="form.fecha + ' ' + (form.desde || '—') + ' – ' + (form.hasta || '—')"></dd></div>
                    <div class="flex justify-between py-2"><dt class="text-slate-500">Cobertura real estimada</dt><dd class="font-semibold text-right" x-text="disponibilidad ? (disponibilidad.cobertura_desde + ' – ' + disponibilidad.cobertura_hasta + ' · ≈ ' + (disponibilidad.bloques || 1) + ' bloques') : '—'"></dd></div>
                    <div class="flex justify-between py-2"><dt class="text-slate-500">Formato de salida</dt><dd class="font-semibold" x-text="analisis?.formato_salida || '—'"></dd></div>
                    <div class="flex justify-between py-2"><dt class="text-slate-500">Entrega</dt><dd class="font-semibold text-right">enlaces de solo lectura · 3 días</dd></div>
                </dl>
                <div class="space-y-3">
                    <div class="text-xs bg-amber-50 border border-amber-200 rounded-xl p-3 text-amber-900">
                        <strong>La grabación corre en bloques de ~20 min</strong> (el cron del grabador recorre los canales cada ~15 min).
                        El material real puede empezar antes de tu hora inicial y terminar después de la final; los enlaces se entregan sobre el rango pedido.
                    </div>
                    <div>
                        <label class="text-xs font-semibold text-slate-500">Motivo (opcional)</label>
                        <input type="text" x-model="form.motivo" placeholder="Ej: respaldo de la emisión del martes"
                               class="mt-1 w-full border border-slate-300 rounded-xl px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                    </div>
                </div>
            </div>

            <div class="flex justify-between mt-5">
                <button @click="paso = 2" class="px-4 py-2 border border-slate-300 text-slate-600 rounded-xl text-sm font-medium">Volver</button>
                <button @click="crear()" :disabled="creando"
                        class="px-5 py-2 bg-green-600 hover:bg-green-700 disabled:opacity-40 text-white rounded-xl text-sm font-semibold">
                    <span x-text="creando ? 'Reservando…' : 'Confirmar grabación'"></span>
                </button>
            </div>
        </div>

        <!-- PASO 4: listo -->
        <div x-show="paso === 4" class="bg-white rounded-xl shadow-sm border border-slate-200 p-5 mb-5">
            <div class="rounded-xl border border-green-200 bg-green-50 p-4">
                <div class="flex items-center gap-2 font-semibold text-sm text-green-800">
                    <span class="w-2.5 h-2.5 rounded-full bg-green-500"></span> Grabación programada
                </div>
                <p class="text-xs text-green-900 mt-2">
                    Quedó reservada en el slot <strong x-text="creada?.slot_nombre"></strong>.
                    Vas a encontrar los enlaces en <strong>Mis grabaciones</strong> cuando termine.
                </p>
            </div>
            <div class="grid sm:grid-cols-4 gap-3 mt-4 text-center text-xs">
                <div class="rounded-xl border border-slate-200 p-3">
                    <div class="text-slate-400 uppercase tracking-wide text-[10px]">Programada</div>
                    <div class="font-semibold mt-1" x-text="creada ? (creada.inicio_iso.slice(0,10) + ' ' + creada.inicio) : '—'"></div>
                </div>
                <div class="rounded-xl border border-slate-200 p-3">
                    <div class="text-slate-400 uppercase tracking-wide text-[10px]">Empieza a grabar</div>
                    <div class="font-semibold mt-1" x-text="creada ? '≈ ' + (disponibilidad?.cobertura_desde ?? creada.inicio) : '—'"></div>
                </div>
                <div class="rounded-xl border border-slate-200 p-3">
                    <div class="text-slate-400 uppercase tracking-wide text-[10px]">Material listo</div>
                    <div class="font-semibold mt-1">≈ fin + 25 min</div>
                </div>
                <div class="rounded-xl border border-slate-200 p-3">
                    <div class="text-slate-400 uppercase tracking-wide text-[10px]">Enlaces</div>
                    <div class="font-semibold mt-1">3 días de vigencia</div>
                </div>
            </div>
            <div class="flex justify-end gap-2 mt-5">
                <button @click="reset()" class="px-4 py-2 border border-slate-300 text-slate-600 rounded-xl text-sm font-medium">Pedir otra grabación</button>
                <button @click="reset(); tab = 'mias'; loadHistorial()" class="px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white rounded-xl text-sm font-semibold">Ver mis grabaciones</button>
            </div>
        </div>
    </section>

    <!-- ================= MIS GRABACIONES ================= -->
    <section x-show="tab === 'mias'" data-grabacion-tour="mias">
        <div class="flex items-center justify-between flex-wrap gap-3 mb-3">
            <h2 class="text-sm font-semibold text-slate-500 uppercase tracking-wider">Mis grabaciones</h2>
            <div class="flex items-center gap-2">
                <input type="search" x-model="histSearch" @input.debounce.350ms="loadHistorial(1)"
                       placeholder="Buscar por medio o página…"
                       class="w-64 px-3 py-2 border border-slate-300 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                <select x-model="histEstado" @change="loadHistorial(1)"
                        class="px-3 py-2 border border-slate-300 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                    <option value="">Todos los estados</option>
                    <option value="programada">Programadas</option>
                    <option value="grabando">Grabando</option>
                    <option value="lista">Listas</option>
                    <option value="parcial">Parciales</option>
                    <option value="revocada">Revocadas</option>
                    <option value="fallida">Fallidas</option>
                    <option value="liberada">Liberadas</option>
                </select>
            </div>
        </div>

        <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-slate-50 text-xs uppercase tracking-wider text-slate-500">
                        <tr>
                            <th class="px-4 py-2 text-left font-semibold">Fecha</th>
                            <th class="px-4 py-2 text-left font-semibold">Medio</th>
                            <th class="px-4 py-2 text-left font-semibold">Horario</th>
                            <th class="px-4 py-2 text-right font-semibold">Archivos</th>
                            <th class="px-4 py-2 text-right font-semibold">Tamaño</th>
                            <th class="px-4 py-2 text-left font-semibold">Estado</th>
                            <th class="px-4 py-2 text-right font-semibold">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <template x-for="r in historial.reservas || []" :key="r.id">
                            <tr>
                                <td class="px-4 py-2 text-slate-700 whitespace-nowrap" x-text="fmtFecha(r.fecha)"></td>
                                <td class="px-4 py-2">
                                    <button type="button" @click="copiarLineaGestion(lineaGestionReserva(r))"
                                            class="mr-1.5 inline-flex items-center justify-center px-1 py-0.5 rounded text-slate-400 hover:text-brand-700 hover:bg-slate-100"
                                            title="Copiar resumen de gestión"
                                            aria-label="Copiar resumen de gestión de esta grabación">
                                        <i class="fas fa-copy text-[10px]"></i>
                                    </button>
                                    <span class="font-medium text-slate-800" x-text="r.nombre_medio"></span>
                                    <span class="ml-1 px-1.5 py-0.5 rounded text-xs font-semibold"
                                          :class="r.media_kind === 'tv' ? 'bg-blue-100 text-blue-700' : 'bg-purple-100 text-purple-700'"
                                          x-text="r.media_kind === 'tv' ? 'TV' : 'RADIO'"></span>
                                </td>
                                <td class="px-4 py-2 text-slate-600">
                                    <span x-text="r.inicio + ' → ' + r.fin"></span>
                                    <span class="text-xs text-slate-400 ml-1" x-text="'(' + r.duracion_minutos + ' min)'"></span>
                                    <span class="block text-xs text-slate-400" x-text="'slot ' + r.slot_nombre"></span>
                                </td>
                                <td class="px-4 py-2 text-slate-600 text-right" x-text="r.archivos_total || 0"></td>
                                <td class="px-4 py-2 text-slate-600 text-right" x-text="humanBytes(r.bytes_total || 0)"></td>
                                <td class="px-4 py-2">
                                    <span class="px-2 py-0.5 rounded-full text-xs font-semibold border"
                                          :class="claseEstado(r.estado)" x-text="textoEstado(r.estado)"></span>
                                    <span x-show="r.status === 'fallida' && r.falla_motivo" class="block text-[10px] text-red-500 mt-0.5"
                                          x-text="r.falla_motivo"></span>
                                </td>
                                <td class="px-4 py-2 text-right whitespace-nowrap space-x-1">
                                    <button @click="verDetalleReserva(r)"
                                            class="px-2 py-1 rounded-lg text-xs font-medium text-brand-700 hover:bg-brand-50">Ver</button>
                                    <button x-show="r.ampliable" @click="abrirAmpliar(r)"
                                            class="px-2 py-1 rounded-lg text-xs font-medium text-slate-600 hover:bg-slate-100"
                                            title="Ampliar la grabación">Ampliar</button>
                                    <button x-show="r.ampliable" @click="revocar(r)"
                                            class="px-2 py-1 rounded-lg text-xs font-medium text-red-600 hover:bg-red-50"
                                            title="Revocar la grabación">Revocar</button>
                                </td>
                            </tr>
                        </template>
                        <template x-if="(historial.reservas || []).length === 0">
                            <tr>
                                <td colspan="7" class="px-4 py-8 text-center text-slate-400">
                                    Aún no tienes grabaciones a demanda. Empieza en <strong>Nueva grabación</strong>.
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <div x-show="(historial.paginas || 1) > 1" class="px-4 py-3 border-t border-slate-100 flex items-center justify-between">
                <span class="text-xs text-slate-500" x-text="historial.total + ' grabaciones'"></span>
                <div class="flex items-center gap-1">
                    <template x-for="p in pageNumbersHistorial()" :key="p">
                        <button @click="loadHistorial(p)"
                                class="px-2.5 py-1 rounded-lg text-xs font-medium"
                                :class="p === (historial.pagina || 1) ? 'bg-brand-600 text-white' : 'text-slate-600 hover:bg-slate-100'"
                                x-text="p"></button>
                    </template>
                </div>
            </div>
        </div>

        <!-- Ampliar modal -->
        <div x-show="ampliarModal" x-cloak class="fixed inset-0 z-40 flex items-center justify-center p-4"
             style="background: rgba(15,23,42,.45);" @click.self="ampliarModal = false">
            <div class="bg-white rounded-2xl shadow-xl w-full max-w-md p-5">
                <h3 class="text-sm font-semibold text-slate-800 mb-1">Ampliar la grabación</h3>
                <p class="text-xs text-slate-500 mb-4">
                    <strong>Hacia adelante</strong> extiende el horario de grabación (requiere que el slot siga libre).
                    <strong>Hacia atrás</strong> recoge más material ya grabado del mismo día.
                </p>
                <div class="space-y-3">
                    <div x-show="ampliarHacia === 'atras'">
                        <label class="text-xs font-semibold text-slate-500">Nueva hora inicial (más temprano)</label>
                        <input type="time" x-model="ampliarDesde" step="300"
                               class="mt-1 w-full border border-slate-300 rounded-xl px-3 py-2 text-sm">
                    </div>
                    <div x-show="ampliarHacia === 'adelante'">
                        <label class="text-xs font-semibold text-slate-500">Nueva hora final (más tarde)</label>
                        <input type="time" x-model="ampliarHasta" step="300"
                               class="mt-1 w-full border border-slate-300 rounded-xl px-3 py-2 text-sm">
                    </div>
                    <div class="bg-slate-50 border border-slate-200 rounded-xl p-2.5">
                        <label class="flex items-center gap-2 text-xs">
                            <input type="radio" x-model="ampliarHacia" value="adelante" class="accent-brand-600"> Hacia adelante (más ventana)
                        </label>
                        <label class="flex items-center gap-2 text-xs mt-1.5">
                            <input type="radio" x-model="ampliarHacia" value="atras" class="accent-brand-600"> Hacia atrás (más material del mismo día)
                        </label>
                    </div>
                </div>
                <div class="flex justify-end gap-2 mt-4">
                    <button @click="ampliarModal = false" class="px-4 py-2 text-xs rounded-lg border border-slate-300 text-slate-600">Cancelar</button>
                    <button @click="aplicarAmpliar()" :disabled="ampliarEnviando" class="px-4 py-2 text-xs rounded-lg bg-brand-600 text-white font-semibold">Aplicar</button>
                </div>
            </div>
        </div>
    </section>

    <!-- ================= CONTROL (admin) ================= -->
    @if($esAdmin)
    <section x-show="tab === 'control'" data-grabacion-tour="panel">
        <div class="flex items-center justify-between flex-wrap gap-3 mb-4">
            <div>
                <h2 class="text-sm font-semibold text-slate-500 uppercase tracking-wider">Control de grabaciones por cliente</h2>
                <p class="text-xs text-slate-400 mt-0.5">Para el control manual del cobro. Exportable a TXT para imprimir o archivar.</p>
            </div>
            <div class="flex items-center gap-2 flex-wrap">
                <select x-model="ctlPreset" @change="aplicarPresetControl()"
                        class="px-3 py-2 border border-slate-300 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                    @foreach($periodosControl as $clave => $label)
                    <option value="{{ $clave }}">{{ $label }}</option>
                    @endforeach
                    <option value="">Personalizado</option>
                </select>
                <input type="date" x-model="ctlDesde" @change="periodoPersonalizadoControl()"
                       class="px-3 py-2 border border-slate-300 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                <span class="text-slate-400 text-xs">a</span>
                <input type="date" x-model="ctlHasta" @change="periodoPersonalizadoControl()"
                       class="px-3 py-2 border border-slate-300 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                <select x-model="ctlEstado" @change="loadControl()"
                        class="px-3 py-2 border border-slate-300 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                    <option value="todas">Todas</option>
                    <option value="lista">Listas</option>
                    <option value="parcial">Parciales</option>
                    <option value="programada">Programadas</option>
                    <option value="grabando">Grabando</option>
                    <option value="revocada">Revocadas</option>
                    <option value="fallida">Fallidas</option>
                    <option value="liberada">Liberadas</option>
                </select>
                <select x-model="ctlCliente" @change="loadControl()"
                        class="px-3 py-2 border border-slate-300 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                    <option value="">Todos los clientes</option>
                    <template x-for="c in clientes" :key="c.id"><option :value="c.id" x-text="c.nombre + ' (' + c.username + ')'"></option></template>
                </select>
                <a :href="'/grabacion-a-demanda/control/exportar?' + queryControl()"
                   class="px-4 py-2 bg-brand-600 hover:bg-brand-700 text-white rounded-xl text-sm font-medium transition-colors">
                    <i class="fas fa-file-arrow-down mr-1"></i>Exportar TXT
                </a>
            </div>
        </div>

        <div x-show="control && !ctlLoading" class="flex items-start gap-2 rounded-xl bg-slate-50 border border-slate-200 px-3 py-2 mb-4">
            <i class="fas fa-clock-rotate-left mt-0.5 text-slate-400"></i>
            <p class="text-xs text-slate-600 leading-relaxed">
                <span class="font-semibold text-slate-700">Registro completo:</span>
                <span x-text="(control?.cobertura?.registro_desde_legible || '—') + ' → ' + (control?.cobertura?.registro_hasta_legible || '—')"></span>
                <span class="text-slate-300">·</span>
                <span x-text="(control?.cobertura?.reservas_totales || 0) + ' reservas en total'"></span>
                <span class="text-slate-300">·</span>
                <span class="font-semibold text-slate-700">Mostrando:</span>
                <span x-text="control?.ventana?.etiqueta || '—'"></span>
            </p>
        </div>

        <div x-show="ctlLoading" class="text-sm text-slate-400 py-8 text-center">
            <i class="fas fa-spinner fa-spin mr-2"></i>Cargando reporte…
        </div>

        <div x-show="control && !ctlLoading">
            <div class="grid grid-cols-2 sm:grid-cols-5 gap-3 mb-5">
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-4">
                    <p class="text-2xl font-bold text-slate-800" x-text="control?.totales?.reservas ?? 0"></p>
                    <p class="text-xs text-slate-500 mt-0.5">Reservas</p>
                </div>
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-4">
                    <p class="text-2xl font-bold text-slate-800" x-text="control?.totales?.clientes ?? 0"></p>
                    <p class="text-xs text-slate-500 mt-0.5">Clientes</p>
                </div>
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-4">
                    <p class="text-2xl font-bold text-slate-800" x-text="control?.totales?.minutos ?? 0"></p>
                    <p class="text-xs text-slate-500 mt-0.5">Minutos</p>
                </div>
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-4">
                    <p class="text-2xl font-bold text-slate-800" x-text="control?.totales?.archivos ?? 0"></p>
                    <p class="text-xs text-slate-500 mt-0.5">Archivos</p>
                </div>
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-4">
                    <p class="text-2xl font-bold text-slate-800" x-text="humanBytes(control?.totales?.bytes || 0)"></p>
                    <p class="text-xs text-slate-500 mt-0.5">Entregado</p>
                </div>
            </div>

            <div class="space-y-4">
                <template x-for="c in control?.clientes || []" :key="c.user_id">
                    <div class="rounded-xl border border-slate-200 overflow-hidden bg-slate-50/40">
                        <div class="px-4 py-3 border-b border-slate-200 flex items-start justify-between flex-wrap gap-2 bg-white">
                            <div class="min-w-0">
                                <p class="font-semibold text-slate-800 text-sm">
                                    <span x-text="c.nombre"></span>
                                    <span class="text-slate-400 font-normal" x-text="'(' + c.username + ')'"></span>
                                </p>
                                <p class="text-xs text-slate-400" x-text="c.email || ''"></p>
                            </div>
                            <div class="flex items-center gap-2 text-[11px] text-slate-600 flex-wrap">
                                <span><strong x-text="c.reservas"></strong> reservas</span>
                                <span class="text-slate-300">·</span>
                                <span><strong x-text="c.minutos"></strong> min</span>
                                <span class="text-slate-300">·</span>
                                <span><strong x-text="c.archivos"></strong> archivos</span>
                                <span class="text-slate-300">·</span>
                                <span><strong x-text="humanBytes(c.bytes)"></strong></span>
                                <span class="text-slate-300">·</span>
                                <span class="text-green-700" x-text="c.vigentes + ' vigentes'"></span>
                                <span x-show="c.revocadas > 0" class="text-red-600" x-text="'· ' + c.revocadas + ' revocadas'"></span>
                                <span x-show="c.expiradas > 0" class="text-slate-500" x-text="'· ' + c.expiradas + ' expiradas'"></span>
                            </div>
                        </div>
                        <div x-show="!c.detalle_completo" class="px-4 py-2 bg-amber-50 border-b border-amber-200 text-[11px] text-amber-800">
                            Mostrando <span x-text="c.detalle_mostrado"></span> de <span x-text="c.detalle_total"></span> reservas de este cliente.
                            Los totales de arriba cubren todas; acota el período o exporta el TXT para ver el resto.
                        </div>
                        <div class="overflow-x-auto bg-white">
                            <table class="w-full text-xs">
                                <thead class="bg-slate-50 text-[10px] uppercase tracking-wide text-slate-400">
                                    <tr>
                                        <th class="px-3 py-1.5 text-left">Fecha</th>
                                        <th class="px-3 py-1.5 text-left">Medio</th>
                                        <th class="px-3 py-1.5 text-left">Horario</th>
                                        <th class="px-3 py-1.5 text-right">Min</th>
                                        <th class="px-3 py-1.5 text-right">Archivos</th>
                                        <th class="px-3 py-1.5 text-right">Tamaño</th>
                                        <th class="px-3 py-1.5 text-left">Estado</th>
                                        <th class="px-3 py-1.5 text-left">Enlaces</th>
                                        <th class="px-3 py-1.5 text-right">Acciones</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100">
                                    <template x-for="d in c.detalle || []" :key="d.id">
                                        <tr>
                                            <td class="px-3 py-2 whitespace-nowrap text-slate-600" x-text="fmtFecha(d.fecha)"></td>
                                            <td class="px-3 py-2">
                                                <button type="button" @click="copiarLineaGestion(d.linea_gestion)"
                                                        class="mr-1.5 inline-flex items-center justify-center px-1 py-0.5 rounded text-slate-400 hover:text-brand-700 hover:bg-slate-100"
                                                        title="Copiar resumen de gestión"
                                                        aria-label="Copiar resumen de gestión de esta grabación">
                                                    <i class="fas fa-copy text-[10px]"></i>
                                                </button>
                                                <span class="font-semibold text-slate-700" x-text="d.medio"></span>
                                                <span class="ml-1.5 text-[9px] font-bold uppercase px-1.5 py-0.5 rounded-full border"
                                                      :class="d.tipo === 'tv' ? 'bg-blue-100 text-blue-700 border-blue-200' : 'bg-purple-100 text-purple-700 border-purple-200'"
                                                      x-text="d.tipo === 'tv' ? 'TV' : 'RADIO'"></span>
                                            </td>
                                            <td class="px-3 py-2 whitespace-nowrap text-slate-600"
                                                x-text="(d.inicio || '').slice(0,5) + ' → ' + (d.fin || '').slice(0,5)"></td>
                                            <td class="px-3 py-2 text-right text-slate-600" x-text="d.minutos"></td>
                                            <td class="px-3 py-2 text-right text-slate-600" x-text="d.archivos"></td>
                                            <td class="px-3 py-2 text-right text-slate-600" x-text="humanBytes(d.bytes)"></td>
                                            <td class="px-3 py-2">
                                                <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold border"
                                                      :class="claseEstado(d.estado)" x-text="textoEstado(d.estado)"></span>
                                            </td>
                                            <td class="px-3 py-2">
                                                <div class="flex items-center gap-1 flex-wrap max-w-xs">
                                                    <template x-for="(l, li) in (d.links || [])" :key="li">
                                                        <a x-show="l.url" :href="l.url" target="_blank" rel="noopener"
                                                           class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-slate-100 hover:bg-brand-50 text-slate-600 hover:text-brand-700 text-[10px] font-medium"
                                                           :title="l.nombre">
                                                            <i class="fas fa-link text-[9px]"></i><span x-text="l.inicio || 'bloque'"></span>
                                                        </a>
                                                    </template>
                                                    <span x-show="!(d.links || []).some(l => l.url)" class="text-slate-400">—</span>
                                                </div>
                                                <p x-show="d.motivo" class="text-[10px] text-slate-400 mt-0.5 truncate max-w-xs"
                                                   :title="d.motivo" x-text="d.motivo"></p>
                                            </td>
                                            <td class="px-3 py-2 text-right whitespace-nowrap space-x-1">
                                                <button @click="verDetalleControl(d)"
                                                        class="px-2 py-1 rounded-lg text-[11px] font-medium text-brand-700 hover:bg-brand-50">Ver</button>
                                                <button x-show="d.estado !== 'revocada'" @click="revocarDesdeControl(d, c)"
                                                        class="px-2 py-1 rounded-lg text-[11px] font-medium text-red-600 hover:bg-red-50"
                                                        title="Revocar: los enlaces dejan de servir el material, el registro queda">Revocar</button>
                                                <span x-show="d.estado === 'revocada'" class="text-[11px] text-slate-400">revocada</span>
                                            </td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </template>
                <div x-show="(control?.clientes || []).length === 0" class="text-xs text-slate-500 text-center py-6">Sin reservas en el período.</div>
            </div>

            <!-- Salud del pool -->
            <div class="mt-6 pt-4 border-t border-slate-200">
                <h3 class="text-sm font-semibold text-slate-500 uppercase tracking-wider mb-3">Salud del pool</h3>
                <div class="grid sm:grid-cols-2 gap-3 text-xs">
                    <div class="rounded-xl border border-slate-200 p-3" x-text="'Slots radio: ' + (control?.pool?.por_tipo?.radio?.total ?? 0) + ' (' + (control?.pool?.por_tipo?.radio?.activos_ahora ?? 0) + ' activos ahora)'"></div>
                    <div class="rounded-xl border border-slate-200 p-3" x-text="'Slots TV: ' + (control?.pool?.por_tipo?.tv?.total ?? 0) + ' (' + (control?.pool?.por_tipo?.tv?.activos_ahora ?? 0) + ' activos ahora)'"></div>
                </div>
                <div x-show="(control?.pool?.fallidas || []).length" class="mt-3">
                    <div class="text-[10px] uppercase text-slate-400 mb-1">Reservas fallidas</div>
                    <template x-for="f in control?.pool?.fallidas || []" :key="'f' + f.id">
                        <div class="text-xs text-red-600" x-text="'#' + f.id + ' · ' + f.cliente + ' · ' + f.medio + ' · ' + f.motivo"></div>
                    </template>
                </div>
            </div>
        </div>
    </section>
    @endif

    <!-- ================= CONFIGURACIÓN (admin) ================= -->
    @if($esAdmin)
    <section x-show="tab === 'config'" data-grabacion-tour="config">
        <div class="grid lg:grid-cols-2 gap-4">

            <!-- Gateway / modelos -->
            <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5" data-grabacion-tour="gateway">
                <div class="flex items-start justify-between gap-3 mb-1">
                    <div>
                        <h2 class="text-sm font-semibold text-slate-500 uppercase tracking-wider mb-1">Gateway de IA</h2>
                        <p class="text-xs text-slate-500">Se usa para extraer el link de streaming cuando la página no lo expone de forma simple.</p>
                    </div>
                    <button type="button" @click="loadConfig()"
                            class="px-3 py-1.5 rounded-lg border border-slate-300 text-xs font-medium text-slate-600 hover:bg-slate-50 whitespace-nowrap">
                        <i class="fas fa-rotate-right mr-1"></i>Recargar guardada
                    </button>
                </div>
                <p class="text-[11px] text-slate-400 mb-4" x-show="iaConfig.actualizado_at">
                    Última configuración guardada:
                    <span class="font-medium text-slate-500"
                          x-text="iaConfig.actualizado_at ? new Date(iaConfig.actualizado_at).toLocaleString('es-CO') : ''"></span>
                </p>

                <div class="space-y-3">
                    <div>
                        <label class="text-xs font-semibold text-slate-500">URL del gateway</label>
                        <input type="text" x-model="iaConfig.gateway_url" placeholder="https://base.mediaserver.com.co"
                               class="mt-1 w-full border border-slate-300 rounded-xl px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                    </div>
                    <div>
                        <label class="text-xs font-semibold text-slate-500">
                            Virtual key
                            <span class="normal-case text-slate-400" x-show="iaConfig.virtual_key_set"
                                  x-text="'(guardada: ' + (iaConfig.virtual_key_mascara || '') + ')'"></span>
                        </label>
                        <input type="password" x-model="iaConfig.virtual_key" placeholder="sk-…"
                               class="mt-1 w-full border border-slate-300 rounded-xl px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                        <p class="text-[11px] text-slate-400 mt-1">Déjala vacía para conservar la guardada. Nunca se muestra en claro.</p>
                    </div>
                    <div class="grid sm:grid-cols-2 gap-3">
                        <div>
                            <label class="text-xs font-semibold text-slate-500">Modelo principal</label>
                            <select x-model="iaConfig.model_primary" @change="iaConfig.model_fallback = iaConfig.model_fallback || iaConfig.model_primary"
                                    class="mt-1 w-full border border-slate-300 rounded-xl px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                                <template x-for="m in modelos" :key="'p'+m">
                                    <option :value="m" x-text="m"></option>
                                </template>
                                <option x-show="!modelos.includes(iaConfig.model_primary)" :value="iaConfig.model_primary" x-text="iaConfig.model_primary"></option>
                            </select>
                        </div>
                        <div>
                            <label class="text-xs font-semibold text-slate-500">Modelo fallback</label>
                            <select x-model="iaConfig.model_fallback"
                                    class="mt-1 w-full border border-slate-300 rounded-xl px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                                <option value="">Sin fallback</option>
                                <template x-for="m in modelos" :key="'f'+m">
                                    <option :value="m" x-text="m"></option>
                                </template>
                            </select>
                        </div>
                    </div>
                    <div class="flex items-center gap-2 flex-wrap">
                        <button @click="cargarModelos()" class="px-3 py-1.5 rounded-lg border border-slate-300 text-xs font-medium text-slate-600">Cargar modelos del gateway</button>
                        <button @click="probarConexion()" :disabled="probando"
                                class="px-3 py-1.5 rounded-lg border border-brand-300 text-xs font-medium text-brand-700 disabled:opacity-40">
                            <span x-text="probando ? 'Probando…' : 'Probar conexión'"></span>
                        </button>
                        <span x-show="pruebaConexion" class="text-xs" :class="pruebaConexion?.ok ? 'text-green-600' : 'text-red-600'"
                              x-text="pruebaConexion?.ok ? ('OK · ' + pruebaConexion.modelo + ' · ' + pruebaConexion.duracion_ms + ' ms') : ('Falló: ' + (pruebaConexion?.error || 'error'))"></span>
                    </div>
                    <div class="grid sm:grid-cols-3 gap-3 pt-1">
                        <div>
                            <label class="text-xs font-semibold text-slate-500">Timeout (s)</label>
                            <input type="number" min="5" max="300" x-model.number="iaConfig.tiempo_max_seg"
                                   class="mt-1 w-full border border-slate-300 rounded-xl px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="text-xs font-semibold text-slate-500">Máx. tokens de entrada</label>
                            <input type="number" min="2000" step="1000" x-model.number="iaConfig.max_tokens_input"
                                   class="mt-1 w-full border border-slate-300 rounded-xl px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="text-xs font-semibold text-slate-500">Fallos para revisar skill</label>
                            <input type="number" min="1" max="50" x-model.number="iaConfig.skill_umbral_fallos"
                                   class="mt-1 w-full border border-slate-300 rounded-xl px-3 py-2 text-sm">
                        </div>
                    </div>
                    <label class="flex items-center gap-2 text-xs">
                        <input type="checkbox" x-model="iaConfig.ia_activa" class="accent-brand-600">
                        Extracción con IA activada
                    </label>
                </div>
            </div>

            <!-- Tecnologías -->
            <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                <h2 class="text-sm font-semibold text-slate-500 uppercase tracking-wider mb-1">Tecnologías de extracción</h2>
                <p class="text-xs text-slate-500 mb-4">Orden en que se intentan. La IA decide cuál usar; si falta el runner, se salta con motivo.</p>

                <div class="space-y-2">
                    <template x-for="t in ['html','playwright','selenium']" :key="t">
                        <label class="flex items-center gap-2 text-sm border border-slate-200 rounded-xl px-3 py-2">
                            <input type="checkbox" :value="t" x-model="iaConfig.tecnologias" class="accent-brand-600">
                            <span class="font-medium" x-text="t === 'html' ? 'HTML crudo (IA sobre el HTML)' : (t === 'playwright' ? 'Playwright (navegador headless)' : 'Selenium (navegador headless)')"></span>
                        </label>
                    </template>
                </div>

                <div class="mt-4">
                    <label class="text-xs font-semibold text-slate-500">Comando Playwright (opcional)</label>
                    <input type="text" x-model="iaConfig.browser_cmd_playwright" placeholder="Vacío = script del sistema"
                           class="mt-1 w-full border border-slate-300 rounded-xl px-3 py-2 text-sm font-mono text-xs">
                </div>
                <div class="mt-3">
                    <label class="text-xs font-semibold text-slate-500">Comando Selenium (opcional)</label>
                    <input type="text" x-model="iaConfig.browser_cmd_selenium" placeholder="Vacío = sin runner"
                           class="mt-1 w-full border border-slate-300 rounded-xl px-3 py-2 text-sm font-mono text-xs">
                </div>

                <div class="mt-4 text-xs bg-slate-50 border border-slate-200 rounded-xl p-3"
                     x-show="iaBrowser">
                    <div><b>Navegador headless:</b>
                        <span x-text="iaBrowser ? (iaBrowser.disponible ? 'disponible' : ('no disponible — ' + (iaBrowser.motivo || ''))) : 'cargando…'"></span>
                    </div>
                    <div class="muted mt-1" x-show="iaBrowser?.script" x-text="iaBrowser?.script || ''"></div>
                </div>

                <div class="flex justify-end mt-5">
                    <button @click="guardarConfig()" :disabled="guardandoConfig"
                            class="px-5 py-2 bg-brand-600 hover:bg-brand-700 disabled:opacity-40 text-white rounded-xl text-sm font-semibold">
                        <span x-text="guardandoConfig ? 'Guardando…' : 'Guardar configuración'"></span>
                    </button>
                </div>
            </div>
        </div>

        <!-- Skills -->
        <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5 mt-4" data-grabacion-tour="skills">
            <h2 class="text-sm font-semibold text-slate-500 uppercase tracking-wider mb-1">Patrones aprendidos (skills)</h2>
            <p class="text-xs text-slate-500 mb-4">
                Cuando la IA resuelve una plataforma, guarda aquí el patrón de extracción. La siguiente emisora de esa
                plataforma se resuelve <strong>sin gastar tokens</strong>. Si el patrón deja de servir, pasa a revisión y se re-entrena.
            </p>

            <div class="grid sm:grid-cols-4 gap-3 mb-4">
                <div class="rounded-xl border border-slate-200 p-3 text-center"><div class="text-[10px] uppercase text-slate-400">Llamadas IA</div><div class="text-lg font-bold" x-text="iaConsumo?.llamadas ?? 0"></div></div>
                <div class="rounded-xl border border-slate-200 p-3 text-center"><div class="text-[10px] uppercase text-slate-400">Tokens entrada</div><div class="text-lg font-bold" x-text="iaConsumo?.tokens_in ?? 0"></div></div>
                <div class="rounded-xl border border-slate-200 p-3 text-center"><div class="text-[10px] uppercase text-slate-400">Resuelto por skill</div><div class="text-lg font-bold text-green-600" x-text="(iaConsumo?.pct_skill ?? 0) + '%'"></div></div>
                <div class="rounded-xl border border-slate-200 p-3 text-center"><div class="text-[10px] uppercase text-slate-400">Skills</div><div class="text-lg font-bold" x-text="(iaSkills || []).length"></div></div>
            </div>

            <table class="w-full text-xs">
                <thead>
                    <tr class="text-left text-slate-400 uppercase tracking-wide text-[10px]">
                        <th class="py-2">Plataforma</th><th class="py-2">Estrategia</th><th class="py-2">Estado</th>
                        <th class="py-2">Usos</th><th class="py-2">Aciertos</th><th class="py-2">Fallos</th><th class="py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <template x-for="s in iaSkills || []" :key="s.host_norm + '|' + s.path_patron">
                        <tr>
                            <td class="py-2">
                                <div class="font-semibold text-slate-700" x-text="s.host_norm"></div>
                                <div class="text-[11px] text-slate-400" x-text="s.path_patron || '(todas las rutas)'"></div>
                            </td>
                            <td class="py-2" x-text="s.strategy"></td>
                            <td class="py-2">
                                <span class="text-[11px] font-semibold px-2 py-0.5 rounded-full border"
                                      :class="s.estado === 'activo' ? 'text-green-700 border-green-200' : (s.estado === 'revision' ? 'text-amber-700 border-amber-200' : 'text-slate-500 border-slate-200')"
                                      x-text="s.estado"></span>
                            </td>
                            <td class="py-2" x-text="s.usos"></td>
                            <td class="py-2" x-text="s.aciertos"></td>
                            <td class="py-2" x-text="s.fallos"></td>
                            <td class="py-2 text-right space-x-1">
                                <button @click="reentrenarSkill(s)" class="px-2 py-1 rounded-lg border border-slate-300 text-[11px] text-slate-600">Re-entrenar</button>
                                <button @click="desactivarSkill(s)" class="px-2 py-1 rounded-lg border border-red-200 text-[11px] text-red-600">Desactivar</button>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
            <div x-show="(iaSkills || []).length === 0" class="text-xs text-slate-500 text-center py-6">
                Todavía no hay patrones aprendidos. aparecerán cuando la IA resuelva una plataforma.
            </div>
        </div>

        <!-- Nodos del pool -->
        <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5 mt-4" data-grabacion-tour="nodos">
            <div class="flex items-start justify-between gap-3 mb-4">
                <div>
                    <h2 class="text-sm font-semibold text-slate-500 uppercase tracking-wider mb-1">Nodos del pool</h2>
                    <p class="text-xs text-slate-500">
                        Slots de radio y TV. En radio se mantienen los <strong>6 últimos usados</strong> grabando
                        (<code class="text-[10px]">activo = 1</code>); en TV cada reserva sigue grabando <strong>3 h</strong>
                        tras su ventana y también puede activarse/desactivarse manualmente aquí.
                    </p>
                </div>
                <button type="button" @click="cargarNodos()"
                        class="px-3 py-1.5 rounded-lg border border-slate-300 text-xs font-medium text-slate-600 whitespace-nowrap">
                    Actualizar
                </button>
            </div>

            <div class="flex items-center gap-2 flex-wrap mb-3">
                <div class="relative flex-1 min-w-[220px] max-w-md">
                    <i class="fas fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-xs"></i>
                    <input type="search" x-model="nodoSearch" @input="nodoPagina = 1"
                           placeholder="Buscar nodo por nombre, link, tipo, rol…"
                           class="w-full pl-9 pr-3 py-2 border border-slate-300 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                </div>
                <span class="text-[11px] text-slate-400"
                      x-text="nodosFiltrados().length + ' de ' + (nodosPool || []).length + ' nodos'"></span>
            </div>

            <div class="overflow-x-auto rounded-xl border border-slate-200">
                <table class="w-full text-xs">
                    <thead class="bg-slate-50 text-[10px] uppercase tracking-wide text-slate-400">
                        <tr>
                            <th class="px-3 py-2 text-left font-semibold">Nodo</th>
                            <th class="px-3 py-2 text-left font-semibold">Tipo</th>
                            <th class="px-3 py-2 text-left font-semibold">Rol</th>
                            <th class="px-3 py-2 text-left font-semibold">Estado</th>
                            <th class="px-3 py-2 text-left font-semibold">Link de streaming</th>
                            <th class="px-3 py-2 text-left font-semibold">Ruta</th>
                            <th class="px-3 py-2 text-left font-semibold">Última reserva</th>
                            <th class="px-3 py-2 text-right font-semibold">Acciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <template x-for="n in nodosPaginaActual()" :key="n.id">
                            <tr :class="n.activo ? 'bg-green-50/40' : 'bg-white'">
                                <td class="px-3 py-2 whitespace-nowrap">
                                    <span class="text-sm font-bold text-slate-800" x-text="n.slot_nombre"></span>
                                    <span x-show="n.temporal" class="ml-1 text-[9px] font-bold uppercase px-1.5 py-0.5 rounded-full bg-purple-100 text-purple-700 border border-purple-200">Temporal</span>
                                </td>
                                <td class="px-3 py-2 whitespace-nowrap">
                                    <span class="text-[9px] font-bold uppercase px-1.5 py-0.5 rounded-full border"
                                          :class="n.tipo === 'tv' ? 'bg-blue-100 text-blue-700 border-blue-200' : 'bg-purple-100 text-purple-700 border-purple-200'"
                                          x-text="n.tipo === 'tv' ? 'TV' : 'Radio'"></span>
                                </td>
                                <td class="px-3 py-2 whitespace-nowrap">
                                    <span class="text-[10px] font-semibold px-2 py-0.5 rounded-full border"
                                          :class="n.pool_rol === 'extra' ? 'bg-amber-100 text-amber-700 border-amber-200' : (n.temporal ? 'bg-purple-100 text-purple-700 border-purple-200' : 'bg-slate-100 text-slate-600 border-slate-200')"
                                          x-text="n.pool_rol === 'extra' ? 'Extra' : (n.temporal ? 'Temporal' : 'Base')"></span>
                                </td>
                                <td class="px-3 py-2 whitespace-nowrap">
                                    <span class="text-[10px] font-bold px-2 py-0.5 rounded-full"
                                          :class="n.activo ? 'bg-green-600 text-white' : 'bg-slate-200 text-slate-600'"
                                          x-text="n.activo ? 'Activo · grabando' : 'Inactivo'"></span>
                                    <span x-show="n.pool_mantener_hasta" class="block text-[10px] text-amber-600 mt-0.5"
                                          x-text="'TV extra hasta ' + new Date(n.pool_mantener_hasta).toLocaleTimeString('es-CO', {hour:'2-digit', minute:'2-digit'})"></span>
                                </td>
                                <td class="px-3 py-2 max-w-xs">
                                    <span class="font-mono text-[10px] text-slate-600 break-all" x-text="n.link_origen || '—'"></span>
                                </td>
                                <td class="px-3 py-2 max-w-[220px]">
                                    <span class="text-[10px] text-slate-400 break-all" x-text="n.ruta_destino || '—'"></span>
                                </td>
                                <td class="px-3 py-2 whitespace-nowrap">
                                    <template x-if="n.ultima_reserva">
                                        <div>
                                            <div class="font-semibold text-slate-700" x-text="n.ultima_reserva.nombre_medio"></div>
                                            <div class="text-[10px] text-slate-400"
                                                 x-text="n.ultima_reserva.status + (n.ultima_reserva.usuario ? ' · ' + n.ultima_reserva.usuario : '')"></div>
                                        </div>
                                    </template>
                                    <span x-show="!n.ultima_reserva" class="text-slate-400">Sin reservas</span>
                                </td>
                                <td class="px-3 py-2 text-right whitespace-nowrap">
                                    <button type="button" x-show="!n.activo" @click="activarNodo(n)"
                                            :disabled="!n.puede_activar || nodoProcesando === n.id"
                                            class="px-2.5 py-1 rounded-lg border border-green-300 text-[11px] font-semibold text-green-700 hover:bg-green-50 disabled:opacity-40">
                                        <span x-text="nodoProcesando === n.id ? 'Activando…' : 'Activar'"></span>
                                    </button>
                                    <button type="button" x-show="n.activo" @click="desactivarNodo(n)"
                                            :disabled="nodoProcesando === n.id"
                                            class="px-2.5 py-1 rounded-lg border border-red-300 text-[11px] font-semibold text-red-600 hover:bg-red-50 disabled:opacity-40">
                                        <span x-text="nodoProcesando === n.id ? 'Desactivando…' : 'Desactivar'"></span>
                                    </button>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <div x-show="!nodosFiltrados().length" class="text-xs text-slate-500 text-center py-6"
                 x-text="(nodosPool || []).length ? 'Ningún nodo coincide con la búsqueda.' : 'No hay nodos en el pool.'"></div>

            <div x-show="nodosPaginas() > 1" class="flex items-center justify-between mt-4 pt-3 border-t border-slate-100">
                <span class="text-[11px] text-slate-400"
                      x-text="'Mostrando ' + ((nodoPaginaActualNumero() - 1) * nodosPorPagina() + 1) + '–' + Math.min(nodoPaginaActualNumero() * nodosPorPagina(), nodosFiltrados().length) + ' de ' + nodosFiltrados().length"></span>
                <div class="flex items-center gap-1">
                    <button type="button" @click="nodoPagina = Math.max(1, nodoPaginaActualNumero() - 1)"
                            :disabled="nodoPaginaActualNumero() === 1"
                            class="px-2 py-1 rounded-lg text-xs text-slate-600 hover:bg-slate-100 disabled:opacity-30">‹</button>
                    <template x-for="p in pageNumbersNodos()" :key="p">
                        <button type="button" @click="nodoPagina = p"
                                class="px-2.5 py-1 rounded-lg text-xs font-medium"
                                :class="p === nodoPaginaActualNumero() ? 'bg-brand-600 text-white' : 'text-slate-600 hover:bg-slate-100'"
                                x-text="p"></button>
                    </template>
                    <button type="button" @click="nodoPagina = Math.min(nodosPaginas(), nodoPaginaActualNumero() + 1)"
                            :disabled="nodoPaginaActualNumero() === nodosPaginas()"
                            class="px-2 py-1 rounded-lg text-xs text-slate-600 hover:bg-slate-100 disabled:opacity-30">›</button>
                </div>
            </div>
        </div>
    </section>
    @endif

    <!-- ================= DETALLE DE RESERVA (cliente/admin) ================= -->
    <div x-cloak x-show="detalleReservaModal" x-transition.opacity
         class="fixed inset-0 z-[110] flex items-center justify-center p-4 bg-slate-900/50"
         @keydown.escape.window="cerrarDetalleReserva()">
        <div class="bg-white rounded-2xl shadow-xl w-full max-w-2xl max-h-[90vh] flex flex-col">
            <div class="px-6 py-4 border-b border-slate-200 flex items-start justify-between gap-3">
                <div class="min-w-0">
                    <div class="flex items-center gap-2 flex-wrap">
                        <h3 class="text-lg font-bold text-slate-800 truncate" x-text="detalleReservaModal?.nombre_medio || ''"></h3>
                        <span class="text-[10px] font-bold uppercase px-2 py-0.5 rounded-full border"
                              :class="detalleReservaModal?.media_kind === 'tv' ? 'bg-purple-100 text-purple-700 border-purple-200' : 'bg-blue-100 text-blue-700 border-blue-200'"
                              x-text="detalleReservaModal?.media_kind === 'tv' ? 'TV' : 'Radio'"></span>
                    </div>
                    <p class="text-xs text-slate-500 mt-1"
                       x-text="fmtFecha(detalleReservaModal?.fecha) + ' · ' + (detalleReservaModal?.inicio || '—') + ' → ' + (detalleReservaModal?.fin || '—') + ' · ' + (detalleReservaModal?.duracion_minutos ?? 0) + ' min' + (detalleReservaModal?.slot_nombre ? ' · ' + detalleReservaModal.slot_nombre : '')"></p>
                </div>
                <button type="button" @click="cerrarDetalleReserva()"
                        class="w-8 h-8 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100 flex items-center justify-center">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="flex-1 overflow-y-auto px-6 py-4 space-y-4">
                <div class="flex items-center justify-between gap-3 flex-wrap">
                    <span class="px-2.5 py-1 rounded-full text-xs font-semibold border"
                          :class="claseEstado(detalleReservaModal?.estado)"
                          x-text="textoEstado(detalleReservaModal?.estado)"></span>
                    <span class="text-xs text-slate-400" x-show="detalleReservaModal?.link_expires_at"
                          x-text="detalleReservaModal?.link_expires_at ? 'Enlaces vencen el ' + new Date(detalleReservaModal.link_expires_at).toLocaleString('es-CO') : ''"></span>
                </div>
                <div class="grid grid-cols-3 gap-3 text-center">
                    <div class="rounded-xl bg-slate-50 py-3">
                        <p class="text-lg font-bold text-slate-800" x-text="detalleReservaModal?.archivos_total ?? 0"></p>
                        <p class="text-xs text-slate-500">Archivos</p>
                    </div>
                    <div class="rounded-xl bg-slate-50 py-3">
                        <p class="text-lg font-bold text-slate-800" x-text="humanBytes(detalleReservaModal?.bytes_total ?? 0)"></p>
                        <p class="text-xs text-slate-500">Tamaño</p>
                    </div>
                    <div class="rounded-xl bg-slate-50 py-3">
                        <p class="text-lg font-bold text-slate-800" x-text="detalleReservaModal?.links_total ?? 0"></p>
                        <p class="text-xs text-slate-500">Enlaces</p>
                    </div>
                </div>
                <div class="rounded-xl border border-slate-200 px-4 py-3">
                    <p class="text-xs font-semibold text-slate-500 mb-1">Motivo</p>
                    <p class="text-sm text-slate-700" :class="detalleReservaModal?.motivo ? '' : 'italic text-slate-400'"
                       x-text="detalleReservaModal?.motivo || 'Sin motivo'"></p>
                </div>
                <div x-show="(detalleReservaModal?.items || []).length">
                    <p class="text-xs font-semibold text-slate-500 mb-2">Material y enlaces de entrega</p>
                    <div class="divide-y divide-slate-100 rounded-xl border border-slate-200">
                        <template x-for="(it, idx) in detalleReservaModal?.items || []" :key="idx">
                            <div class="px-4 py-2.5 flex items-center justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="text-sm text-slate-700 truncate" x-text="it.name"></p>
                                    <p class="text-[11px] text-slate-400"
                                       x-text="(it.capture_inicio ? it.capture_inicio.slice(11, 16) + ' · ' : '') + (it.size != null ? humanBytes(it.size) : '')"></p>
                                </div>
                                <div class="shrink-0">
                                    <a x-show="it.url" :href="it.url" target="_blank" rel="noopener"
                                       class="px-3 py-1.5 bg-brand-600 hover:bg-brand-700 text-white rounded-lg text-xs font-medium">Abrir</a>
                                    <span x-show="!it.url && it.disponible" class="text-[11px] text-slate-400">Expirado</span>
                                    <span x-show="!it.url && !it.disponible" class="text-[11px] text-amber-600">No disponible</span>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>
                <div x-show="!(detalleReservaModal?.items || []).length" class="text-sm text-slate-500 text-center py-6">
                    Sin enlaces disponibles todavía.
                </div>
            </div>
            <div class="px-6 py-4 border-t border-slate-200 flex justify-end">
                <button type="button" @click="cerrarDetalleReserva()"
                        class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl text-sm font-medium">Cerrar</button>
            </div>
        </div>
    </div>
</div>

{{--
    Motor de la vista: Alpine store local + tour. HLS (m3u8) con hls.js local.
--}}
<script src="/js/hls.light.min.js?v={{ filemtime(public_path('js/hls.light.min.js')) }}"></script>
<script>
function grabacionManager() {
    return {
        tab: 'nueva',
        paso: 1,
        toast: null,
        csrf() {
            return document.querySelector('meta[name="csrf-token"]')?.content ?? '';
        },
        form: { url: '', nombre: '', fecha: '', desde: '', hasta: '', motivo: '' },
        fechaPicker: '',
        duracionSeleccionada: 60,
        analizando: false,
        analisis: null,
        verLinkStream: false,
        pasos: [],
        historialBusquedas: [],
        dominiosGuias: [],
        histCategoria: '',
        busqCargando: false,
        confirmacionSenal: null,
        audioError: false,
        disponibilidad: null,
        creando: false,
        creada: null,
        historial: { reservas: [], total: 0, pagina: 1, paginas: 1 },
        histSearch: '',
        histEstado: '',
        ampliarModal: false,
        ampliarReserva: null,
        ampliarHacia: 'adelante',
        ampliarDesde: '',
        ampliarHasta: '',
        ampliarEnviando: false,
        control: null,
        clientes: [],
        iaConfig: {},
        iaSkills: [],
        nodosPool: [],
        nodoSearch: '',
        nodoPagina: 1,
        nodoProcesando: null,
        detalleReservaModal: null,
        iaConsumo: null,
        iaBrowser: null,
        modelos: [],
        probando: false,
        pruebaConexion: null,
        guardandoConfig: false,
        ctlPreset: '45d', ctlDesde: '', ctlHasta: '', ctlEstado: 'todas', ctlCliente: '', ctlLoading: false,
        resumenVentana: '',

        get puedePasoTres() {
            return !!(
                this.fechaValida()
                && !this.ventanaError()
                && this.form.desde
                && this.form.hasta
                && this.disponibilidad
                && ((this.disponibilidad.libres > 0) || this.disponibilidad.puede_crear_temporal)
            );
        },

        init() {
            this.fechaPicker = this.hoyMas(1);
            this.form.fecha = this.toDisplay(this.fechaPicker);
            this.form.desde = '07:00';
            this.form.hasta = '08:00';
            this.duracionSeleccionada = 60;
            this.ajustarHorasMinimas();
            const guiaUrl = new URLSearchParams(window.location.search).get('url');
            if (guiaUrl) {
                this.form.url = guiaUrl;
                setTimeout(() => this.analizar(), 150);
            }
            this.limpiarAutofillUrl();
            this.cargarBusquedas();
        },

        limpiarAutofillUrl() {
            const limpiar = () => {
                const el = this.$refs.urlInput;
                if (el && !(this.form.url || '').trim() && el.value !== '') {
                    el.value = '';
                }
            };
            setTimeout(limpiar, 50);
            setTimeout(limpiar, 400);
            setTimeout(limpiar, 1200);
        },

        ahoraBogota() {
            const parts = new Intl.DateTimeFormat('en-CA', {
                timeZone: 'America/Bogota',
                year: 'numeric',
                month: '2-digit',
                day: '2-digit',
                hour: '2-digit',
                minute: '2-digit',
                hourCycle: 'h23',
            }).formatToParts(new Date());
            const mapa = {};
            parts.forEach(p => { mapa[p.type] = p.value; });

            return {
                fecha: `${mapa.year}-${mapa.month}-${mapa.day}`,
                hora: `${mapa.hour}:${mapa.minute}`,
                minutos: parseInt(mapa.hour, 10) * 60 + parseInt(mapa.minute, 10),
            };
        },

        hoyMas(dias) {
            const [y, m, d] = this.ahoraBogota().fecha.split('-').map(Number);
            const dt = new Date(Date.UTC(y, m - 1, d));
            dt.setUTCDate(dt.getUTCDate() + dias - 1);
            const mm = String(dt.getUTCMonth() + 1).padStart(2, '0');
            const dd = String(dt.getUTCDate()).padStart(2, '0');
            return `${dt.getUTCFullYear()}-${mm}-${dd}`;
        },

        minutosDeHora(hora) {
            if (!hora || typeof hora !== 'string') return null;
            const [h, m] = hora.split(':').map(Number);
            if (Number.isNaN(h) || Number.isNaN(m)) return null;
            return h * 60 + m;
        },

        horaDeMinutos(min) {
            const m = Math.max(0, Math.min(23 * 60 + 59, min));
            return String(Math.floor(m / 60)).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0');
        },

        // Próximo bloque de 5 min en el futuro (hora Bogotá). null si hoy ya no
        // queda una hora válida (después de 23:55).
        minHoraHoy() {
            const now = this.ahoraBogota();
            const total = Math.ceil((now.minutos + 1) / 5) * 5;
            if (total >= 24 * 60) return null;
            return this.horaDeMinutos(total);
        },

        minHoraDesdeInput() {
            if (this.fechaPicker !== this.hoyMas(1)) return null;
            return this.minHoraHoy() || '23:59';
        },

        ajustarHorasMinimas(mostrarAviso = false) {
            let ajusto = false;

            if (this.fechaPicker === this.hoyMas(1)) {
                const min = this.minHoraHoy();

                if (!min) {
                    this.fechaPicker = this.hoyMas(2);
                    this.form.fecha = this.toDisplay(this.fechaPicker);
                    this.form.desde = '07:00';
                    this.form.hasta = '08:00';
                    this.duracionSeleccionada = 60;
                    if (mostrarAviso) this.showToast('Hoy ya no quedan horas disponibles; se seleccionó mañana.', 'info');
                    return;
                }

                if (!this.form.desde || this.minutosDeHora(this.form.desde) < this.minutosDeHora(min)) {
                    this.form.desde = min;
                    ajusto = true;
                }
            }

            if (!this.form.desde) this.form.desde = '07:00';

            const inicio = this.minutosDeHora(this.form.desde);
            const fin = this.minutosDeHora(this.form.hasta);
            const dur = Math.max(5, Number(this.duracionSeleccionada) || 60);

            if (inicio !== null && (fin === null || fin <= inicio)) {
                this.form.hasta = this.horaDeMinutos(Math.min(23 * 60 + 59, inicio + dur));
            }

            if (ajusto && mostrarAviso) {
                this.showToast('No se puede seleccionar una hora anterior a la actual; se ajustó a las ' + this.form.desde + '.', 'error');
            }
        },

        esDuracion(minutos) {
            return Number(this.duracionSeleccionada) === Number(minutos);
        },

        aplicarDuracion(minutos) {
            this.duracionSeleccionada = minutos;
            const inicio = this.minutosDeHora(this.form.desde);

            if (inicio !== null) {
                this.form.hasta = this.horaDeMinutos(Math.min(23 * 60 + 59, inicio + minutos));
            }

            this.cargarDisponibilidad();
        },

        cambioDesde() {
            let ajustada = false;

            if (this.fechaPicker === this.hoyMas(1)) {
                const min = this.minHoraHoy();

                if (min && this.minutosDeHora(this.form.desde) < this.minutosDeHora(min)) {
                    this.form.desde = min;
                    ajustada = true;
                }
            }

            if (ajustada) {
                this.showToast('No se puede seleccionar una hora anterior a la actual; se ajustó a las ' + this.form.desde + '.', 'error');
            }

            const inicio = this.minutosDeHora(this.form.desde);

            if (inicio !== null) {
                const dur = Math.max(5, Number(this.duracionSeleccionada) || 60);
                this.form.hasta = this.horaDeMinutos(Math.min(23 * 60 + 59, inicio + dur));
            }

            this.cargarDisponibilidad();
        },

        cambioHasta() {
            const inicio = this.minutosDeHora(this.form.desde);
            const fin = this.minutosDeHora(this.form.hasta);

            if (inicio !== null && fin !== null && fin > inicio) {
                this.duracionSeleccionada = fin - inicio;
            }

            this.cargarDisponibilidad();
        },

        ventanaError() {
            if (!this.form.fecha) return 'Selecciona una fecha.';

            const inicio = this.minutosDeHora(this.form.desde);
            const fin = this.minutosDeHora(this.form.hasta);

            if (inicio === null || fin === null) return 'Indica la hora inicial y final.';
            if (fin <= inicio) return 'La hora final debe ser posterior a la inicial.';

            if (this.fechaPicker === this.hoyMas(1)) {
                const min = this.minHoraHoy();
                if (!min) return 'Hoy ya no quedan horas disponibles; elige mañana.';
                if (inicio < this.minutosDeHora(min)) return 'La hora de inicio debe ser posterior a la hora actual.';
            }

            if (fin - inicio > 720) return 'La franja no puede superar 720 minutos.';

            return null;
        },



        async api(url, opciones = {}) {
            const res = await fetch(url, {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...(opciones.body ? { 'Content-Type': 'application/json' } : {}),
                    'X-CSRF-TOKEN': this.csrf(),
                },
                ...opciones,
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
                throw new Error(data.error || ('respuesta ' + res.status));
            }
            return data;
        },

        showToast(msg, type = 'success') {
            this.toast = { msg, type };
            setTimeout(() => this.toast = null, 4200);
        },

        async cargarBusquedas() {
            this.busqCargando = true;
            try {
                const d = await this.api('/grabacion-a-demanda/busquedas');
                this.historialBusquedas = d.data || [];
                this.dominiosGuias = d.dominios || [];
            } catch (e) {
                // El historial es una ayuda: si falla no rompe la pantalla.
            } finally {
                this.busqCargando = false;
            }
        },

        historialFiltrado() {
            const cat = this.histCategoria;
            return (this.historialBusquedas || []).filter(b => !cat || (b.media_kind || '') === cat);
        },

        dominiosFiltrados() {
            const cat = this.histCategoria;
            return (this.dominiosGuias || []).filter(g => !cat || (g.media_kind || '') === cat);
        },

        usarBusqueda(b) {
            this.form.url = b.url || '';
            this.analizar();
        },

        usarDominioGuia(g) {
            this.form.url = g.url || ('https://' + (g.host || ''));
            this.analizar();
        },

        slotAsignadoNombre() {
            if (!this.disponibilidad) return null;
            const s = (this.disponibilidad.slots || []).find(slot => slot.canal_id === this.disponibilidad.asignado);
            return s ? s.slot_nombre : null;
        },

        async analizar() {
            if (!(this.form.url || '').trim()) return;
            this.analizando = true;
            this.analisis = null;
            this.verLinkStream = false;
            this.pasos = [];
            this.form.nombre = '';
            this.confirmacionSenal = null;
            this.audioError = false;
            this.detenerAudio();
            this.destruirHls();
            try {
                const res = await fetch('/grabacion-a-demanda/analizar-progreso', {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/x-ndjson',
                        'X-Requested-With': 'XMLHttpRequest',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': this.csrf(),
                    },
                    body: JSON.stringify({ url: this.form.url }),
                });
                if (!res.ok || !res.body) {
                    const data = await res.json().catch(() => ({}));
                    throw new Error(data.error || ('respuesta ' + res.status));
                }
                const reader = res.body.getReader();
                const decoder = new TextDecoder();
                let buffer = '';
                let resultado = null;
                const procesarLinea = (line) => {
                    if (!line) return;
                    let ev;
                    try { ev = JSON.parse(line); } catch (e) { return; }
                    if (ev.type === 'paso') {
                        this.registrarPaso(ev);
                    } else if (ev.type === 'resultado') {
                        resultado = ev.analisis;
                    } else if (ev.type === 'error') {
                        throw new Error(ev.error || 'No se pudo analizar el enlace.');
                    }
                };
                while (true) {
                    const { value, done } = await reader.read();
                    if (done) break;
                    buffer += decoder.decode(value, { stream: true });
                    let idx;
                    while ((idx = buffer.indexOf('\n')) >= 0) {
                        const line = buffer.slice(0, idx).trim();
                        buffer = buffer.slice(idx + 1);
                        procesarLinea(line);
                    }
                }
                buffer += decoder.decode();
                if (buffer.trim()) procesarLinea(buffer.trim());
                if (!resultado) throw new Error('El análisis no devolvió resultado.');
                this.analisis = resultado;
                this.prepararReproductorHls();
                this.cargarBusquedas();
                if (this.analisis.reservable) {
                    if (!this.form.nombre) {
                        this.form.nombre = this.analisis.nombre_sugerido;
                    }
                    this.cargarDisponibilidad();
                }
            } catch (e) {
                this.analisis = null;
                this.showToast(e.message, 'error');
            } finally {
                this.analizando = false;
            }
        },

        registrarPaso(ev) {
            const id = ev.id || ('paso-' + (this.pasos.length + 1));
            const item = { id, estado: ev.estado || 'info', texto: ev.texto || '' };
            const i = this.pasos.findIndex(p => p.id === id);
            if (i >= 0) this.pasos.splice(i, 1, item);
            else this.pasos.push(item);
        },

        esTv() {
            return !!(this.analisis && this.analisis.media_kind === 'tv');
        },

        mediaEl() {
            return this.esTv() ? this.$refs.previewVideo : this.$refs.previewAudio;
        },

        detenerAudio() {
            [this.$refs.previewAudio, this.$refs.previewVideo].forEach(el => {
                if (!el) return;
                el.pause();
                try { el.currentTime = 0; } catch (e) {}
            });
        },

        previewUrl() {
            if (!this.analisis) return null;
            return this.analisis.preview_url || this.analisis.url_stream || null;
        },

        esHls() {
            if (!this.analisis) return false;
            if (typeof this.analisis.es_hls === 'boolean') return this.analisis.es_hls;
            const url = (this.analisis.url_stream || '').toLowerCase();
            return url.includes('.m3u8');
        },

        destruirHls() {
            [this.$refs.previewAudio, this.$refs.previewVideo].forEach(el => {
                if (el && el._hls) {
                    try { el._hls.destroy(); } catch (e) {}
                    el._hls = null;
                }
            });
        },

        prepararReproductorHls() {
            this.$nextTick(() => {
                this.destruirHls();
                const media = this.mediaEl();
                const url = this.previewUrl();
                if (!media || !this.analisis || !this.esHls() || !url) return;

                if (window.Hls && window.Hls.isSupported()) {
                    const hls = new window.Hls({ enableWorker: true, lowLatencyMode: true });
                    media._hls = hls;
                    hls.on(window.Hls.Events.MANIFEST_PARSED, () => { this.audioError = false; });
                    hls.on(window.Hls.Events.ERROR, (evt, data) => {
                        if (data && data.fatal) this.audioError = true;
                    });
                    hls.loadSource(url);
                    hls.attachMedia(media);
                    return;
                }

                if (media.canPlayType('application/vnd.apple.mpegurl')) {
                    media.src = url;
                    return;
                }

                this.audioError = true;
            });
        },

        confirmarSenal(valor) {
            this.confirmacionSenal = valor;
            if (valor === 'no') {
                this.detenerAudio();
                this.showToast('Sin problema: el grabador ya validó la señal; puedes continuar si confías.', 'info');
            }
        },

        veredictoEstado() {
            if (!this.analisis) return '';
            return this.analisis.veredicto === 'transcodificar' ? 'transcodificar'
                : (this.analisis.veredicto === 'grabable' && this.analisis.reservable ? 'grabable' : 'no_grabable');
        },

        veredictoTexto() {
            const e = this.veredictoEstado();
            return e === 'grabable' ? 'Se puede grabar'
                : e === 'transcodificar' ? 'Se puede grabar con ajuste'
                : e === 'no_grabable' ? 'No se puede grabar' : '';
        },

        veredictoClase() {
            const e = this.veredictoEstado();
            return e === 'grabable' ? 'border-green-200 bg-green-50'
                : e === 'transcodificar' ? 'border-amber-200 bg-amber-50'
                : 'border-red-200 bg-red-50';
        },

        paso2() {
            if (!this.analisis || !this.analisis.reservable) {
                this.showToast('La señal aún no está validada para grabar.', 'error');
                return;
            }
            this.detenerAudio();
            this.destruirHls();
            this.paso = 2;
            this.ajustarHorasMinimas(true);
            this.cargarDisponibilidad();
        },

        volverPaso1() {
            this.paso = 1;
            this.prepararReproductorHls();
        },

        async cargarDisponibilidad() {
            if (this.paso !== 2) return;
            if (!this.fechaValida() || !this.form.desde || !this.form.hasta) return;

            if (this.ventanaError()) {
                this.disponibilidad = null;
                this.resumenVentana = '';
                return;
            }

            try {
                const d = await this.api(`/grabacion-a-demanda/disponibilidad?tipo=${this.analisis?.media_kind || 'radio'}&fecha=${encodeURIComponent(this.form.fecha)}&desde=${this.form.desde}&hasta=${this.form.hasta}`);
                this.disponibilidad = d;
                this.resumenVentana = `Ventana pedida: <strong>${this.form.desde}–${this.form.hasta}</strong> · cobertura real ≈ <strong>${d.cobertura_desde}–${d.cobertura_hasta}</strong> · material real ≈ <strong>${d.bloques} bloques</strong> · enlaces con 3 días de vigencia.`;
            } catch (e) {
                this.showToast(e.message, 'error');
            }
        },

        duracion() {
            const [h1, m1] = (this.form.desde || '0:0').split(':').map(Number);
            const [h2, m2] = (this.form.hasta || '0:0').split(':').map(Number);
            return Math.max(0, h2 * 60 + m2 - (h1 * 60 + m1));
        },

        fechaValida() {
            return /^\d{2}\/\d{2}\/\d{4}$/.test(this.form.fecha.trim());
        },

        toDisplay(iso) {
            if (!iso) return '';
            const [a, m, dd] = iso.split('-');
            return `${dd}/${m}/${a}`;
        },

        toIso(display) {
            if (!display) return '';
            const [dd, m, a] = display.split('/');
            return `${a}-${m.padStart(2, '0')}-${dd.padStart(2, '0')}`;
        },

        hoyIso() {
            return this.hoyMas(1);
        },

        esFechaRapida(dias) {
            return this.form.fecha === this.toDisplay(this.hoyMas(dias));
        },

        abrirCalendario() {
            const el = this.$refs.fechaInput;
            if (!el) return;

            if (typeof el.showPicker === 'function') {
                try {
                    el.showPicker();
                    return;
                } catch (e) {
                    // fallback: foco normal del input
                }
            }

            el.focus();
        },

        fechaDesdePicker() {
            if (!this.fechaPicker) return;
            this.form.fecha = this.toDisplay(this.fechaPicker);
            this.ajustarHorasMinimas(true);
            this.cargarDisponibilidad();
        },

        fechaRapida(dias) {
            this.fechaPicker = this.hoyMas(dias);
            this.form.fecha = this.toDisplay(this.fechaPicker);
            this.ajustarHorasMinimas(true);
            this.cargarDisponibilidad();
        },

        usarAlternativa(a) {
            this.fechaPicker = a.fecha;
            this.form.fecha = this.toDisplay(a.fecha);
            this.form.desde = a.inicio;
            this.form.hasta = a.fin;
            const minutos = this.minutosDeHora(a.fin) - this.minutosDeHora(a.inicio);
            if (minutos > 0) this.duracionSeleccionada = minutos;
            this.ajustarHorasMinimas();
            this.cargarDisponibilidad();
        },

        async crear() {
            if (!this.fechaValida()) {
                this.showToast('La fecha debe venir en formato dd/mm/yyyy.', 'error');
                return;
            }
            this.creando = true;
            try {
                const data = await this.api('/grabacion-a-demanda/reservas', {
                    method: 'POST',
                    body: JSON.stringify({
                        url: this.form.url,
                        nombre: this.form.nombre,
                        fecha: this.form.fecha,
                        desde: this.form.desde,
                        hasta: this.form.hasta,
                        motivo: this.form.motivo,
                    }),
                });
                this.creada = data.reserva;
                this.resumenVentana = '';
                this.paso = 4;
                this.showToast(`Grabación #${this.creada.id} programada en ${this.creada.slot_nombre}.`, 'success');
            } catch (e) {
                this.showToast('No se pudo reservar: ' + e.message, 'error');
                this.cargarDisponibilidad();
            } finally {
                this.creando = false;
            }
        },

        irANueva() {
            if (this.tab !== 'nueva' || this.paso > 1 || this.creada) {
                this.reset();
            }
            this.tab = 'nueva';
        },

        reset() {
            this.paso = 1;
            this.fechaPicker = this.hoyMas(1);
            this.duracionSeleccionada = 60;
            this.form = { url: '', nombre: '', fecha: this.toDisplay(this.fechaPicker), desde: '07:00', hasta: '08:00', motivo: '' };
            this.ajustarHorasMinimas();
            this.analisis = null;
            this.verLinkStream = false;
            this.pasos = [];
            this.confirmacionSenal = null;
            this.audioError = false;
            this.detenerAudio();
            this.destruirHls();
            this.disponibilidad = null;
            this.creada = null;
            this.resumenVentana = '';
        },

        // ---------------------------------------------------------------
        // Historial
        // ---------------------------------------------------------------
        async loadHistorial(page = 1) {
            try {
                const params = new URLSearchParams();
                if (this.histSearch) params.set('q', this.histSearch);
                if (this.histEstado) params.set('estado', this.histEstado);
                params.set('page', String(Math.max(1, parseInt(page) || 1)));
                this.historial = await this.api(`/grabacion-a-demanda/reservas?${params}`);
            } catch (e) {
                this.showToast('No se pudo cargar el historial: ' + e.message, 'error');
            }
        },

        pageNumbersHistorial() {
            const total = this.historial?.paginas ?? 1;
            const current = this.historial?.pagina ?? 1;
            const out = [];
            const from = Math.max(1, current - 2);
            const to = Math.min(total, from + 4);
            for (let p = from; p <= to; p++) out.push(p);
            return out;
        },

        lineaGestionReserva(r) {
            const fecha = r.fecha ? this.toDisplay(r.fecha) : '—';
            return 'Grabación a demanda #' + r.id
                + ' · ' + ((r.media_kind === 'tv') ? 'TV' : 'Radio')
                + ' · ' + (r.nombre_medio || '')
                + ' · ' + fecha + ' ' + (r.inicio || '') + '-' + (r.fin || '')
                + ' · ' + (r.archivos_total || 0) + ' archivos'
                + ' · ' + this.humanBytes(r.bytes_total || 0)
                + ' · ' + this.textoEstado(r.estado || r.status)
                + ((r.motivo || '').trim() ? ' · motivo: ' + String(r.motivo).trim() : '');
        },

        async copiarLineaGestion(texto) {
            if (!texto) {
                this.showToast('Esta grabación no tiene línea de gestión.', 'error');
                return;
            }

            try {
                if (!navigator.clipboard || !navigator.clipboard.writeText) {
                    throw new Error('el navegador no expone el portapapeles (requiere HTTPS)');
                }
                await navigator.clipboard.writeText(texto);
                this.showToast('Línea de gestión copiada.', 'success');
            } catch (e) {
                this.showToast('No se pudo copiar la línea: ' + (e?.message || 'error desconocido'), 'error');
            }
        },

        abrirAmpliar(r) {
            this.ampliarReserva = r;
            this.ampliarHacia = 'adelante';
            this.ampliarDesde = '';
            this.ampliarHasta = '';
            this.ampliarModal = true;
        },

        async aplicarAmpliar() {
            if (!this.ampliarReserva) return;
            this.ampliarEnviando = true;
            try {
                const cuerpo = { hacia: this.ampliarHacia };
                if (this.ampliarHacia === 'atras') cuerpo.desde = this.ampliarDesde;
                else cuerpo.hasta = this.ampliarHasta;

                const data = await this.api(`/grabacion-a-demanda/reservas/${this.ampliarReserva.id}/ampliar`, {
                    method: 'POST',
                    body: JSON.stringify(cuerpo),
                });
                this.ampliarModal = false;
                this.ampliarReserva = null;
                this.showToast('Ampliación aplicada.', 'success');
                this.loadHistorial();
            } catch (e) {
                this.showToast('No se pudo ampliar: ' + e.message, 'error');
            } finally {
                this.ampliarEnviando = false;
            }
        },

        async revocar(r) {
            try {
                await this.api(`/grabacion-a-demanda/reservas/${r.id}`, { method: 'DELETE' });
                this.showToast('La solicitud se revocó: sus enlaces dejaron de servir el material.', 'success');
                this.loadHistorial();
            } catch (e) {
                this.showToast('No se pudo revocar: ' + e.message, 'error');
            }
        },

        bordeEstado(r) {
            if (r.status === 'lista') return 'border-l-green-500';
            if (r.status === 'parcial') return 'border-l-amber-500';
            if (r.status === 'fallida') return 'border-l-red-500';
            if (r.status === 'programada' || r.status === 'grabando') return 'border-l-brand-500';
            return 'border-l-slate-300';
        },

        claseEstado(e) {
            return {
                programada: 'text-brand-700 border-brand-200 bg-brand-50',
                grabando: 'text-brand-700 border-brand-300 bg-brand-50',
                lista: 'text-green-700 border-green-200 bg-green-50',
                parcial: 'text-amber-700 border-amber-200 bg-amber-50',
                expirada: 'text-slate-500 border-slate-200 bg-slate-50',
                revocada: 'text-slate-600 border-slate-300 bg-slate-100',
                fallida: 'text-red-600 border-red-200 bg-red-50',
                liberada: 'text-slate-400 border-slate-200 bg-slate-50',
                sin_material: 'text-amber-700 border-amber-200 bg-amber-50',
            }[e] || 'text-slate-600 border-slate-300 bg-slate-50';
        },

        textoEstado(e) {
            return {
                programada: 'Programada',
                grabando: 'Grabando',
                lista: 'Lista',
                parcial: 'Parcial',
                expirada: 'Expirada',
                revocada: 'Revocada',
                fallida: 'Fallida',
                liberada: 'Liberada',
                sin_material: 'Sin material',
            }[e] || e;
        },

        // ---------------------------------------------------------------
        // Control admin
        // ---------------------------------------------------------------
        async loadControl() {
            this.ctlLoading = true;
            try {
                const params = new URLSearchParams(this.queryControl());
                this.control = await this.api(`/grabacion-a-demanda/control?${params}`);
                if (!this.clientes.length) {
                    const c = await this.api('/grabacion-a-demanda/control/clientes');
                    this.clientes = c.clientes || [];
                }
                const ventana = this.control?.ventana || {};
                this.ctlDesde = ventana.desde || '';
                this.ctlHasta = ventana.hasta || '';
            } catch (e) {
                this.showToast('No se pudo cargar el control: ' + e.message, 'error');
            } finally {
                this.ctlLoading = false;
            }
        },

        aplicarPresetControl() {
            this.ctlDesde = '';
            this.ctlHasta = '';
            this.loadControl();
        },

        periodoPersonalizadoControl() {
            this.ctlPreset = '';
            this.loadControl();
        },

        queryControl() {
            const p = new URLSearchParams();
            if (this.ctlPreset) {
                p.set('preset', this.ctlPreset);
            } else {
                if (this.ctlDesde) p.set('desde', this.ctlDesde);
                if (this.ctlHasta) p.set('hasta', this.ctlHasta);
            }
            if (this.ctlEstado && this.ctlEstado !== 'todas') p.set('estado', this.ctlEstado);
            if (this.ctlCliente) p.set('user_id', this.ctlCliente);
            return p.toString();
        },

        async revocarDesdeControl(d, c) {
            if (!confirm('¿Revocar la grabación #' + d.id + ' de ' + c.username + '? Sus enlaces dejarán de servir el material.')) {
                return;
            }

            try {
                await this.api(`/grabacion-a-demanda/reservas/${d.id}`, { method: 'DELETE' });
                this.showToast('Grabación #' + d.id + ' revocada.', 'success');
                this.loadControl();
            } catch (e) {
                this.showToast('No se pudo revocar: ' + e.message, 'error');
            }
        },

        verDetalleReserva(r) {
            const items = (r.items || []).map(i => ({
                name: i.name,
                capture_inicio: i.capture_inicio,
                size: i.size,
                url: i.url,
                disponible: i.disponible,
                vence: i.vence,
            }));

            this.detalleReservaModal = {
                nombre_medio: r.nombre_medio,
                media_kind: r.media_kind,
                fecha: r.fecha,
                inicio: r.inicio,
                fin: r.fin,
                duracion_minutos: r.duracion_minutos,
                slot_nombre: r.slot_nombre,
                estado: r.estado || r.status,
                motivo: r.motivo || '',
                archivos_total: r.archivos_total ?? items.length,
                bytes_total: r.bytes_total ?? 0,
                links_total: r.links_total ?? items.filter(i => i.url).length,
                link_expires_at: r.link_expires_at || null,
                items,
            };
        },

        verDetalleControl(d) {
            const items = (d.links || []).map((l, idx) => ({
                name: l.nombre || ('Bloque ' + (idx + 1)),
                capture_inicio: l.inicio ? ((d.fecha || '') + ' ' + l.inicio) : null,
                size: null,
                url: l.url,
                disponible: !!l.url,
                vence: l.vence || null,
            }));

            this.detalleReservaModal = {
                nombre_medio: d.medio,
                media_kind: d.tipo || d.media_kind,
                fecha: d.fecha,
                inicio: (d.inicio || '').slice(0, 5),
                fin: (d.fin || '').slice(0, 5),
                duracion_minutos: d.minutos,
                slot_nombre: d.slot_nombre || '',
                estado: d.estado || d.status,
                motivo: d.motivo || '',
                archivos_total: d.archivos ?? 0,
                bytes_total: d.bytes ?? 0,
                links_total: d.enlaces ?? (d.links || []).length,
                link_expires_at: d.link_expires_at || null,
                items,
            };
        },

        cerrarDetalleReserva() {
            this.detalleReservaModal = null;
        },

        // ---------------------------------------------------------------
        // Configuración del módulo (admin)
        // ---------------------------------------------------------------
        async loadConfig() {
            try {
                const d = await this.api('/grabacion-a-demanda/config');
                this.iaConfig = d.config || {};
                this.iaSkills = d.skills || [];
                this.iaConsumo = d.consumo || null;
                this.iaBrowser = d.browser || null;
                this.cargarModelos();
            } catch (e) {
                this.showToast('No se pudo cargar la configuración: ' + e.message, 'error');
            }
        },

        async cargarNodos() {
            try {
                const d = await this.api('/grabacion-a-demanda/config/nodos');
                this.nodosPool = d.nodos || [];
                if (this.nodoPagina > this.nodosPaginas()) this.nodoPagina = this.nodosPaginas();
            } catch (e) {
                this.showToast('No se pudieron cargar los nodos: ' + e.message, 'error');
            }
        },

        nodosPorPagina() {
            return 9;
        },

        nodosFiltrados() {
            const q = (this.nodoSearch || '').trim().toLowerCase();
            const lista = this.nodosPool || [];

            if (!q) return lista;

            return lista.filter(n => {
                const texto = [
                    n.slot_nombre, n.tipo, n.pool_rol,
                    n.activo ? 'activo grabando' : 'inactivo',
                    n.link_origen, n.ruta_destino,
                    n.ultima_reserva?.nombre_medio, n.ultima_reserva?.usuario, n.ultima_reserva?.status,
                ].filter(Boolean).join(' ').toLowerCase();

                return texto.includes(q);
            });
        },

        nodosPaginas() {
            return Math.max(1, Math.ceil(this.nodosFiltrados().length / this.nodosPorPagina()));
        },

        nodoPaginaActualNumero() {
            return Math.min(Math.max(1, parseInt(this.nodoPagina, 10) || 1), this.nodosPaginas());
        },

        nodosPaginaActual() {
            const page = this.nodoPaginaActualNumero();
            const start = (page - 1) * this.nodosPorPagina();
            return this.nodosFiltrados().slice(start, start + this.nodosPorPagina());
        },

        pageNumbersNodos() {
            const total = this.nodosPaginas();
            const current = this.nodoPaginaActualNumero();
            const out = [];
            const from = Math.max(1, current - 2);
            const to = Math.min(total, from + 4);
            for (let p = from; p <= to; p++) out.push(p);
            return out;
        },

        async activarNodo(n) {
            this.nodoProcesando = n.id;
            try {
                const d = await this.api(`/grabacion-a-demanda/config/nodos/${n.id}/activar`, { method: 'POST' });
                this.nodosPool = d.nodos || this.nodosPool;
                if (d.warning) {
                    this.showToast('Nodo activado con aviso: ' + d.warning, 'info');
                } else {
                    this.showToast('Nodo ' + n.slot_nombre + ' activado.', 'success');
                }
            } catch (e) {
                this.showToast(e.message, 'error');
            } finally {
                this.nodoProcesando = null;
            }
        },

        async desactivarNodo(n) {
            this.nodoProcesando = n.id;
            try {
                const d = await this.api(`/grabacion-a-demanda/config/nodos/${n.id}/desactivar`, { method: 'POST' });
                this.nodosPool = d.nodos || this.nodosPool;
                this.showToast('Nodo ' + n.slot_nombre + ' desactivado.', 'success');
            } catch (e) {
                this.showToast(e.message, 'error');
            } finally {
                this.nodoProcesando = null;
            }
        },

        async cargarModelos() {
            try {
                const d = await this.api('/grabacion-a-demanda/config/modelos');
                this.modelos = d.modelos || [];
                if (!d.ok) {
                    this.showToast('El gateway no respondió: ' + (d.error || 'error'), 'error');
                }
            } catch (e) {
                this.showToast('No se pudieron cargar los modelos: ' + e.message, 'error');
            }
        },

        async probarConexion() {
            this.probando = true;
            this.pruebaConexion = null;
            try {
                const d = await this.api('/grabacion-a-demanda/config/probar', {
                    method: 'POST',
                    body: JSON.stringify({ modelo: this.iaConfig.model_primary }),
                });
                this.pruebaConexion = d;
            } catch (e) {
                this.pruebaConexion = { ok: false, error: e.message };
            } finally {
                this.probando = false;
            }
        },

        async guardarConfig() {
            this.guardandoConfig = true;
            try {
                const d = await this.api('/grabacion-a-demanda/config', {
                    method: 'POST',
                    body: JSON.stringify(this.iaConfig),
                });
                this.iaConfig = d.config || this.iaConfig;
                this.showToast('Configuración guardada.', 'success');
                this.loadConfig();
            } catch (e) {
                this.showToast('No se pudo guardar: ' + e.message, 'error');
            } finally {
                this.guardandoConfig = false;
            }
        },

        async desactivarSkill(s) {
            try {
                await this.api(`/grabacion-a-demanda/skills/${encodeURIComponent(s.host_norm)}/desactivar`, {
                    method: 'POST',
                    body: JSON.stringify({ path_patron: s.path_patron }),
                });
                this.showToast('Patrón desactivado: la próxima URL de esa plataforma volverá a usar IA.', 'success');
                this.loadConfig();
            } catch (e) {
                this.showToast('No se pudo desactivar: ' + e.message, 'error');
            }
        },

        async reentrenarSkill(s) {
            try {
                await this.api(`/grabacion-a-demanda/skills/${encodeURIComponent(s.host_norm)}/re-entrenar`, {
                    method: 'POST',
                    body: JSON.stringify({ path_patron: s.path_patron }),
                });
                this.showToast('Patrón marcado para re-entrenamiento.', 'success');
                this.loadConfig();
            } catch (e) {
                this.showToast('No se pudo marcar: ' + e.message, 'error');
            }
        },

        fmtFecha(yyyyMMdd) {
            if (!yyyyMMdd) return '—';
            const [a, m, dd] = yyyyMMdd.split('-');
            return `${dd}/${m}/${a}`;
        },

        humanBytes(n) {
            n = Number(n) || 0;
            if (n < 1024) return n + ' B';
            if (n < 1048576) return (n / 1024).toFixed(1) + ' KB';
            if (n < 1073741824) return (n / 1048576).toFixed(1) + ' MB';
            return (n / 1073741824).toFixed(2) + ' GB';
        },
    };
}
</script>
<script src="/js/interactive-tour.js?v=21"></script>
<script>
function startGrabacionTour() {
    if (typeof TcloudTour === 'undefined') {
        alert('La guía no está disponible en este momento. Recarga la página e intenta de nuevo.');
        return;
    }

    const esAdmin = @json($esAdmin);

    function grabacionTourData() {
        const el = document.querySelector('[x-data="grabacionManager()"]');
        if (!el) return null;
        if (window.Alpine && typeof window.Alpine.$data === 'function') {
            try { return window.Alpine.$data(el); } catch (e) {}
        }
        return el._x_dataStack && el._x_dataStack[0] ? el._x_dataStack[0] : null;
    }

    let tourBackup = null;

    function grabacionTourBackupState() {
        if (tourBackup) return;
        const d = grabacionTourData();
        if (!d) return;
        try {
            tourBackup = {
                tab: d.tab,
                paso: d.paso,
                analisis: d.analisis,
                form: JSON.parse(JSON.stringify(d.form || {})),
                fechaPicker: d.fechaPicker,
                duracionSeleccionada: d.duracionSeleccionada,
                disponibilidad: d.disponibilidad,
                resumenVentana: d.resumenVentana,
                historial: JSON.parse(JSON.stringify(d.historial || {})),
            };
        } catch (e) {
            tourBackup = null;
        }
    }

    function grabacionTourRestore() {
        const d = grabacionTourData();
        if (!d || !tourBackup) return;
        Object.assign(d, tourBackup);
    }

    function grabacionTourDemoState(d) {
        const manana = d.hoyMas(2);
        return {
            fechaPicker: manana,
            duracionSeleccionada: 60,
            form: {
                url: 'https://onlineradiobox.com/co/elsol1054/',
                nombre: 'Radio Ejemplo',
                fecha: d.toDisplay(manana),
                desde: '10:00',
                hasta: '11:00',
                motivo: 'Respaldo de emisión',
            },
            analisis: {
                reservable: true,
                media_kind: 'radio',
                nombre_sugerido: 'Radio Ejemplo',
                veredicto: 'grabable',
                formato_salida: '.mp3',
                url_stream: 'https://stream.ejemplo/radio',
            },
            disponibilidad: {
                slots: [
                    { canal_id: 1, slot_nombre: 'Solicitudes_01', libre: true, ocupado: [], pool_rol: 'base', temporal: false },
                    { canal_id: 2, slot_nombre: 'Solicitudes_02', libre: true, ocupado: [], pool_rol: 'base', temporal: false },
                    { canal_id: 3, slot_nombre: 'Solicitudes_03', libre: false, ocupado: [{ inicio: '10:20', fin: '10:40' }], pool_rol: 'base', temporal: false },
                    { canal_id: 4, slot_nombre: 'Solicitudes_07', libre: true, ocupado: [], pool_rol: 'extra', temporal: false },
                ],
                libres: 3,
                asignado: 1,
                alternativas: [],
                puede_crear_temporal: true,
            },
            resumenVentana: '<strong>Ventana:</strong> ' + d.toDisplay(manana) + ' 10:00–11:00 · 60 min',
        };
    }

    function grabacionTourGo(patch, wait = 500) {
        return new Promise(resolve => {
            const d = grabacionTourData();
            if (d) {
                if (patch.tab === 'mias' || patch.tab === 'control' || patch.tab === 'config') {
                    grabacionTourRestore();
                }
                if (patch.paso === 2 || patch.paso === 3) {
                    grabacionTourBackupState();
                    Object.assign(d, grabacionTourDemoState(d));
                }
                Object.assign(d, patch);
                if (patch.tab === 'mias' && !(d.historial && d.historial.reservas && d.historial.reservas.length)) {
                    const m2 = d.hoyMas(2);
                    d.historial = {
                        total: 2,
                        pagina: 1,
                        paginas: 1,
                        reservas: [
                            { id: 101, nombre_medio: 'Radio Ejemplo', media_kind: 'radio', fecha: m2, inicio: '10:00', fin: '11:00', duracion_minutos: 60, slot_nombre: 'Solicitudes_01', archivos_total: 3, bytes_total: 18500000, estado: 'lista', status: 'lista', motivo: 'Respaldo de emisión', ampliable: false },
                            { id: 102, nombre_medio: 'Gamarra TV', media_kind: 'tv', fecha: d.hoyMas(1), inicio: '15:00', fin: '16:00', duracion_minutos: 60, slot_nombre: 'Solicitudes_TV_01', archivos_total: 4, bytes_total: 420000000, estado: 'parcial', status: 'parcial', motivo: '', ampliable: true },
                        ],
                    };
                }
                if (patch.tab === 'control' && typeof d.loadControl === 'function') d.loadControl();
                if (patch.tab === 'config') {
                    if (typeof d.loadConfig === 'function') d.loadConfig();
                    if (typeof d.cargarNodos === 'function') d.cargarNodos();
                }
            }
            setTimeout(resolve, wait);
        });
    }

    const baseSteps = [
            {
                title: 'Bienvenido a Grabación a demanda',
                content: 'Aquí grabás un medio <strong>a partir de la página donde se emite</strong>, sin saber su link de streaming. ' +
                         'El sistema extrae el link, te dice si es grabable, reserva un slot y te entrega los enlaces del rango pedido.',
                icon: 'fa-record-vinyl',
                color: '#6366f1',
                selector: null,
                position: 'center',
            },
            {
                title: 'Paso 1: pega la página del medio',
                content: 'Pegá la URL del sitio (por ejemplo <code>radiocandelaria.com</code>). El sistema extrae el stream y propone el nombre. ' +
                         'Si el medio ya lo graba el catálogo, el módulo te manda a <strong>Solicitud Puntual</strong>',
                icon: 'fa-link',
                color: '#3b82f6',
                selector: '[data-grabacion-tour="enlace"]',
                position: 'bottom',
            },
            {
                title: 'Paso 2: fecha, franja y slots',
                content: 'Elegís fecha y franja; el sistema muestra los <strong>slots del grabador</strong> con la franja ocupada de cada uno (sin decirle qué cliente). ' +
                         'Un slot ocupado solo bloquea su franja: fuera de ella vuelve a estar libre. Si ningún slot sirve, se puede crear uno temporal.',
                icon: 'fa-calendar-day',
                color: '#8b5cf6',
                selector: '[data-grabacion-tour="ventana"]',
                position: 'bottom',
            },
            {
                title: 'Paso 3: la confirmación',
                content: 'Mira la <strong>cobertura real estimada</strong> antes de confirmar: la grabación corre en bloques de ~20 min; el material puede empezar antes y terminar después de tu hora.',
                icon: 'fa-circle-check',
                color: '#16a34a',
                selector: '[data-grabacion-tour="confirmar"]',
                position: 'bottom',
            },
            {
                title: 'Mis grabaciones y ampliaciones',
                content: 'Desde la pestaña <strong>Mis grabaciones</strong> ves los bloques con sus enlaces. <strong>Ampliar</strong> suma material ya grabado (retro) o extiende la ventana (adelante, si el slot sigue libre).',
                icon: 'fa-list-check',
                color: '#6366f1',
                selector: '[data-grabacion-tour="mias"]',
                position: 'bottom',
            },
            {
                title: 'Control por cliente',
                content: 'El administrador lleva aquí el control contable: ventana de 45 días por defecto, totales exactos y <strong>exportación TXT</strong>, igual que Solicitud puntual.',
                icon: 'fa-chart-column',
                color: '#f59e0b',
                selector: '[data-grabacion-tour="control"]',
                position: 'bottom',
            },
            {
                title: 'Configuración del módulo',
                content: 'Aquí (solo admin) se configura el <strong>gateway de IA</strong> que extrae los links de streaming: modelo principal y '
                    + 'fallback, timeout y tecnologías (HTML, Playwright, Selenium). La IA solo se usa cuando el patrón de la plataforma no está '
                    + 'aprendido; por eso la pestaña muestra los <strong>patrones aprendidos</strong> y el consumo de tokens.',
                icon: 'fa-sliders',
                color: '#6366f1',
                selector: '[data-grabacion-tour="config"]',
                position: 'bottom',
            },
            {
                title: 'Patrones aprendidos (skills)',
                content: 'Cada plataforma resuelta por la IA deja aquí su patrón de extracción. La próxima emisora de esa plataforma se resuelve '
                    + '<strong>sin gastar tokens</strong>. Si el sitio cambia, el patrón pasa a revisión y se re-entrena solo; puedes desactivarlo o '
                    + 'forzar el re-entrenamiento desde esta tabla.',
                icon: 'fa-graduation-cap',
                color: '#6366f1',
                selector: '[data-grabacion-tour="skills"]',
                position: 'top',
            },
    ];

    const soloAdmin = ['[data-grabacion-tour="control"]', '[data-grabacion-tour="config"]', '[data-grabacion-tour="skills"]'];
    const steps = baseSteps.filter(s => esAdmin || !soloAdmin.includes(s.selector));

    steps.forEach(step => {
        switch (step.selector) {
            case '[data-grabacion-tour="enlace"]':
                step.onShow = () => grabacionTourGo({ tab: 'nueva', paso: 1 }, 450);
                step.image = '/images/guides/grabacion/enlace.png';
                step.content = 'Pega la <strong>página donde se emite</strong> el medio y pulsa Analizar. Verás el progreso paso a paso en vivo, ' +
                    'un mini player para confirmar la señal (audio o video pequeño en TV), el aviso del 80 % y la validación humana. ' +
                    'Si el link coincide con un medio en cobertura, aparece la tarjeta para ir a <strong>Solicitud Puntual</strong>.';
                break;
            case '[data-grabacion-tour="ventana"]':
                step.onShow = () => grabacionTourGo({ tab: 'nueva', paso: 2 }, 600);
                step.image = '/images/guides/grabacion/ventana.png';
                step.content = 'Elige la <strong>fecha en el calendario</strong> (solo horas futuras; si eliges hoy, el mínimo es la hora actual), ' +
                    'la franja y la <strong>duración</strong> (1, 2 o 3 horas; por defecto 1 h, «Hasta» se recalcula solo). ' +
                    'Los slots se asignan automáticamente al primero libre.';
                break;
            case '[data-grabacion-tour="confirmar"]':
                step.onShow = () => grabacionTourGo({ tab: 'nueva', paso: 3 }, 500);
                step.image = '/images/guides/grabacion/confirmar.png';
                step.content = 'Revisa la cobertura estimada y escribe el <strong>motivo</strong> si quieres: viaja como ' +
                    '<code>detalle</code> al canal del grabador. Al confirmar se reserva el slot y se envía el arranque manual por API.';
                break;
            case '[data-grabacion-tour="mias"]':
                step.onShow = () => grabacionTourGo({ tab: 'mias' }, 900);
                step.image = '/images/guides/grabacion/mis-grabaciones.png';
                step.content = '«Mis grabaciones» usa la misma tabla que Solicitud Puntual: búsqueda, filtro de estado, paginación, ' +
                    'copiar línea de gestión, <strong>Ver</strong> (detalle con lo pedido, archivos y enlaces), <strong>Ampliar</strong> y <strong>Revocar</strong>.';
                break;
            case '[data-grabacion-tour="control"]':
                step.onShow = () => grabacionTourGo({ tab: 'control' }, 1000);
                step.image = '/images/guides/grabacion/control.png';
                step.content = 'El administrador lleva el control contable con el mismo estándar de Solicitud Puntual: período con presets, ' +
                    'testigo de cobertura, 5 totales, tarjetas por cliente con detalle, enlaces, <strong>Ver</strong>, <strong>Revocar</strong> y exportación TXT.';
                break;
            case '[data-grabacion-tour="config"]':
                step.onShow = () => grabacionTourGo({ tab: 'config' }, 900);
                step.content = 'Configura el <strong>gateway de IA</strong> (modelos, timeout, tecnologías HTML/Playwright/Selenium). ' +
                    'Al abrir la pestaña se cargan los valores guardados, la última fecha de guardado y los patrones aprendidos.';
                break;
            case '[data-grabacion-tour="skills"]':
                step.onShow = () => grabacionTourGo({ tab: 'config' }, 450);
                step.image = '/images/guides/grabacion/skills.png';
                break;
            default:
                if (step.selector === null) {
                    step.onShow = () => { grabacionTourRestore(); return grabacionTourGo({ tab: 'nueva', paso: 1 }, 250); };
                }
                break;
        }
    });

    const indexOf = sel => steps.findIndex(s => s.selector === sel);

    const histStep = {
        title: 'Historial de búsquedas a la derecha',
        content: 'El panel derecho queda siempre desplegado. Muestra las últimas 30 búsquedas con filtro <strong>Todos / Radio / TV</strong>; ' +
            'al hacer clic rellena el enlace y re-analiza. Si eres admin también ves los <strong>dominios registrados (guía)</strong>.',
        icon: 'fa-clock-rotate-left',
        color: '#3b82f6',
        selector: '[data-grabacion-tour="historial"]',
        position: 'left',
        image: '/images/guides/grabacion/historial.png',
        onShow: () => grabacionTourGo({ tab: 'nueva', paso: 1 }, 450),
    };
    steps.splice(indexOf('[data-grabacion-tour="enlace"]') + 1, 0, histStep);

    if (esAdmin) {
        const gatewayStep = {
            title: 'Gateway de IA',
            content: 'Aquí se ven los valores realmente guardados (<code>gateway_url</code>, key enmascarada, modelos, timeout, tokens). ' +
                'Muestra la <strong>última configuración guardada</strong>, permite <strong>Recargar guardada</strong>, probar conexión y cambiar/guardar.',
            icon: 'fa-key',
            color: '#6366f1',
            selector: '[data-grabacion-tour="gateway"]',
            position: 'bottom',
            image: '/images/guides/grabacion/gateway.png',
            onShow: () => grabacionTourGo({ tab: 'config' }, 450),
        };
        steps.splice(indexOf('[data-grabacion-tour="config"]') + 1, 0, gatewayStep);

        const nodesStep = {
            title: 'Nodos del pool',
            content: 'Tabla de nodos de radio y TV con búsqueda y paginación: estado, link, ruta y última reserva. ' +
                'Puedes <strong>activar/desactivar</strong> un nodo; radio mantiene los 6 últimos usados grabando y TV sigue 3 h extra tras cada reserva.',
            icon: 'fa-server',
            color: '#0ea5e9',
            selector: '[data-grabacion-tour="nodos"]',
            position: 'top',
            image: '/images/guides/grabacion/nodos.png',
            onShow: () => grabacionTourGo({ tab: 'config' }, 500),
        };
        steps.splice(indexOf('[data-grabacion-tour="skills"]') + 1, 0, nodesStep);
    }

    steps.push({
        title: 'Listo',
        content: esAdmin
            ? '<ul class="text-left list-disc pl-4 space-y-1">' +
              '<li>Radio mantiene 6 nodos grabando el último stream usado (LRU); TV graba solo a demanda y 3 h extra.</li>' +
              '<li>Los patrones aprendidos y el gateway se ven en <strong>Configuración del módulo</strong>.</li>' +
              '<li>Los enlaces vencen a los 3 días; el material se entrega en <strong>Mis grabaciones</strong> y se controla en <strong>Control por cliente</strong>.</li>' +
              '</ul><br>Puedes reabrir esta guía con el botón <strong>Guía</strong>.'
            : '<ul class="text-left list-disc pl-4 space-y-1">' +
              '<li>Escucha o mira la señal; si no se reproduce en tu navegador no pasa nada: el grabador ya validó el contenido y puedes continuar.</li>' +
              '<li>Elige fecha futura, duración (1/2/3 h) y confirma el motivo si lo deseas.</li>' +
              '<li>Revisa tus enlaces en <strong>Mis grabaciones</strong>; vencen a los 3 días.</li>' +
              '</ul><br>Puedes reabrir esta guía con el botón <strong>Guía</strong>.',
        icon: 'fa-circle-check',
        color: '#10b981',
        selector: null,
        position: 'center',
        onShow: () => { grabacionTourRestore(); tourBackup = null; return grabacionTourGo({ tab: 'nueva', paso: 1 }, 250); },
    });

    grabacionTourBackupState();
    TcloudTour.start({ steps, onDismiss: grabacionTourRestore });
}
</script>
@endsection
