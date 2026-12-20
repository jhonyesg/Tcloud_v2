{{--
Módulo de Soporte y Tiempos de Respuesta (change `soporte-tiempos-respuesta`).

Recibe del controller:
  $syncState  array   frescura del espejo (last_ok_at, is_stale, totals)
  $isAdmin    bool    el admin ve las pestañas de Control y Sincronización
  $username   string  etiqueta visible (users.username, NO el nombre remoto)

Contrato de la vista:
  1. El módulo NO habla con el microservicio: todo sale de `tk_*`.
  2. La pestaña de Control y la de Sincronización solo existen para admin
     (patrón `solicitud-puntual/index.blade.php:46`).
  3. Cada cifra agregada va acompañada de su COBERTURA. Un 40 min sobre 99 de
     1.686 tickets no es "el tiempo de respuesta del cliente".
  4. `first_response_seconds` del origen se muestra rotulado aparte, nunca
     como reloj del módulo.
  5. Estado vacío honesto: si el cliente está mapeado pero su chat no tiene
     mensajes, se dice, no se muestra un tablero en ceros.
--}}
@extends('layouts.app')

@section('title', 'Soporte y Tiempos de Respuesta - Tcloud')

@section('content')
<div class="p-3 sm:p-6 pb-24 sm:pb-8"
     x-data="soporteManager()"
     x-init="init()"
     data-admin="{{ $isAdmin ? '1' : '0' }}"
     data-stale-after="{{ (int) config('soporte.stale_after_minutes', 90) }}"
     data-last-ok="{{ $syncState['last_ok_at'] ?? '' }}"
     data-is-stale="{{ $syncState['is_stale'] ? '1' : '0' }}">

    {{-- ── Encabezado ────────────────────────────────────────────── --}}
    <div class="mb-4 sm:mb-6 flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <h1 class="text-lg sm:text-2xl font-bold text-slate-800">Soporte y Tiempos de Respuesta</h1>
            <p class="text-xs sm:text-sm text-slate-500 mt-0.5">
                Novedades reportadas por WhatsApp y cuánto se tarda en entregar el material.
                <span class="text-slate-400">·</span>
                <span class="font-medium text-slate-600" x-text="username"></span>
            </p>
        </div>

        {{-- Frescura del espejo: visible en TODAS las pantallas --}}
        <div class="flex items-center gap-2 text-xs shrink-0">
            <span class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border"
                  :class="syncState.is_stale
                        ? 'bg-amber-50 border-amber-200 text-amber-700'
                        : 'bg-slate-50 border-slate-200 text-slate-600'">
                <i class="fas" :class="syncState.is_stale ? 'fa-triangle-exclamation' : 'fa-rotate'"></i>
                <span x-text="freshnessLabel()"></span>
            </span>
        </div>
    </div>

    {{-- Aviso de datos viejos (no bloquea) --}}
    <div x-cloak x-show="syncState.is_stale" x-transition
         class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
        <i class="fas fa-triangle-exclamation mr-1.5"></i>
        Los datos pueden estar desactualizados.
        <span x-show="syncState.last_ok_at">
            Última sincronización exitosa: <strong x-text="fmtDateTime(syncState.last_ok_at)"></strong>.
        </span>
        <span x-show="!syncState.last_ok_at" class="font-medium">
            Todavía no hay una sincronización exitosa.
        </span>
    </div>

    {{-- ── Pestañas ──────────────────────────────────────────────── --}}
    <div class="mb-5 flex flex-wrap items-center gap-1 border-b border-slate-200">
        <button @click="tab='tablero'; loadDashboard()"
                class="px-4 py-2.5 text-sm font-medium border-b-2 -mb-px transition-colors"
                :class="tab === 'tablero' ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-700'">
            <i class="fas fa-gauge-high mr-1.5"></i>Tablero
        </button>
        <button @click="tab='tickets'; loadTickets()"
                class="px-4 py-2.5 text-sm font-medium border-b-2 -mb-px transition-colors"
                :class="tab === 'tickets' ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-700'">
            <i class="fas fa-list-check mr-1.5"></i>Tickets
        </button>
        <button @click="tab='reportes'; loadReports()"
                class="px-4 py-2.5 text-sm font-medium border-b-2 -mb-px transition-colors"
                :class="tab === 'reportes' ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-700'">
            <i class="fas fa-chart-column mr-1.5"></i>Reportes
        </button>

        @if($isAdmin)
        {{-- Solo admin: el cliente NO ve ni la pestaña ni el endpoint --}}
        <button @click="tab='control'; loadControl()"
                class="px-4 py-2.5 text-sm font-medium border-b-2 -mb-px transition-colors"
                :class="tab === 'control' ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-700'">
            <i class="fas fa-table-columns mr-1.5"></i>Control por cliente
        </button>
        <button @click="tab='sync'; loadSyncStatus()"
                class="px-4 py-2.5 text-sm font-medium border-b-2 -mb-px transition-colors"
                :class="tab === 'sync' ? 'border-brand-600 text-brand-700' : 'border-transparent text-slate-500 hover:text-slate-700'">
            <i class="fas fa-database mr-1.5"></i>Sincronización
        </button>
        @endif
    </div>

    {{-- ══════════════════ TABLERO ══════════════════ --}}
    <section x-show="tab === 'tablero'" x-cloak>
        <div x-show="loading.dashboard" class="text-sm text-slate-500 py-8 text-center">
            <i class="fas fa-circle-notch fa-spin mr-2"></i>Cargando tablero…
        </div>

        <template x-if="!loading.dashboard && dashboard">
            <div>
                {{-- ── Período: presets + "testigo" de cobertura ──────── --}}
                {{--
                  El operador elige un CORTE con un clic. Cada botón son meses
                  calendario, no días móviles: "últimos 3 meses" cuenta desde
                  el día 1 del mes de hace 3.

                  El "testigo" (línea de abajo) dice desde cuándo hay registro
                  para ESTE alcance. Es importante porque los clientes tienen
                  historias distintas (uno empezó hace 5 meses, otro hace 2
                  días): sin ese dato, un botón de "último año" parece roto.
                --}}
                <div class="mb-4 rounded-xl border border-slate-200 bg-white p-3">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide mr-1">Corte</span>

                        {{-- Segmentación por cliente: SOLO admin. El cliente no
                             ve el selector porque su alcance ya está acotado en
                             el servidor (y `?client=` ajeno le da 403). --}}
                        <template x-if="isAdmin">
                            <select x-model="filters.client" @change="onClientChange()"
                                    class="border border-slate-300 rounded-lg px-2 py-1.5 text-xs font-medium text-slate-700 bg-white">
                                <option value="">Todos los clientes</option>
                                <template x-for="c in filterOptions.clients" :key="'dash-' + c.code">
                                    <option :value="c.code" x-text="c.name"></option>
                                </template>
                            </select>
                        </template>

                        <span class="w-px h-5 bg-slate-200 mx-0.5" x-show="isAdmin"></span>

                        <template x-for="p in periodPresets" :key="p.key">
                            <button @click="applyPreset(p.key)"
                                    class="px-2.5 py-1.5 rounded-lg text-xs font-medium border transition-colors"
                                    :class="dashboard.period.preset === p.key
                                          ? 'bg-brand-600 border-brand-600 text-white'
                                          : 'bg-white border-slate-300 text-slate-600 hover:bg-slate-50'"
                                    :title="p.hint">
                                <span x-text="p.label"></span>
                                <span x-show="p.disabled"
                                      class="ml-1 text-[10px] opacity-60"
                                      title="El registro no cubre ese período">·</span>
                            </button>
                        </template>

                        <div class="ml-auto flex items-center gap-1.5">
                            <input type="date" x-model="range.from"
                                   class="border border-slate-300 rounded-lg px-2 py-1 text-xs">
                            <span class="text-xs text-slate-400">–</span>
                            <input type="date" x-model="range.to"
                                   class="border border-slate-300 rounded-lg px-2 py-1 text-xs">
                            <button @click="applyCustomRange()"
                                    class="px-2.5 py-1.5 rounded-lg bg-slate-700 text-white text-xs font-medium hover:bg-slate-800">
                                Aplicar
                            </button>

                            {{-- Actualización manual (SOLO admin): refresca el
                                 espejo y recalcula los tres relojes en el
                                 servidor. El cron automático hace el sync cada
                                 15 min, pero NO recalcula relojes; este botón
                                 expone `soporte:recompute-clocks` al operador
                                 para ver al instante el efecto en la mediana
                                 de entrega. --}}
                            <template x-if="isAdmin">
                                <button @click="triggerRecompute()"
                                        :disabled="recomputeRunning"
                                        class="px-2.5 py-1.5 rounded-lg text-xs font-medium border transition-colors bg-white border-slate-300 text-slate-600 hover:bg-slate-50 disabled:opacity-50"
                                        title="Refresca el espejo y recalcula los relojes (acuse, entrega, cierre) en el servidor">
                                    <i class="fas fa-rotate" :class="recomputeRunning ? 'fa-spin' : ''"></i>
                                    <span x-text="recomputeRunning ? 'Recalculando…' : 'Actualizar datos'"></span>
                                </button>
                            </template>
                        </div>
                    </div>

                    {{-- Testigo: desde cuándo hay registro ─────────────── --}}
                    <div class="mt-2.5 pt-2.5 border-t border-slate-100 flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px]">
                        <span class="text-slate-500">
                            <i class="fas fa-database text-slate-400 mr-1"></i>
                            Registro disponible:
                            <template x-if="dashboard.period.coverage.first">
                                <strong class="text-slate-700"
                                        x-text="fmtDate(dashboard.period.coverage.first) + ' → ' + fmtDate(dashboard.period.coverage.last)"></strong>
                            </template>
                            <template x-if="!dashboard.period.coverage.first">
                                <span class="italic">sin datos</span>
                            </template>
                        </span>

                        <span class="text-slate-400">·</span>
                        <span class="text-slate-500">
                            <strong class="text-slate-700" x-text="dashboard.period.coverage.months_available"></strong>
                            <span x-text="dashboard.period.coverage.months_available === 1 ? ' mes de registro' : ' meses de registro'"></span>
                            <span class="text-slate-400" x-text="'(' + dashboard.period.coverage.tickets + ' tickets)'"></span>
                        </span>

                        <span class="text-slate-400">·</span>
                        <span class="text-slate-500">
                            Mostrando:
                            <strong class="text-brand-700" x-text="dashboard.period.label"></strong>
                            <span class="text-slate-400" x-text="'(' + fmtDate(dashboard.period.from) + ' → ' + fmtDate(dashboard.period.to) + ')'"></span>
                        </span>

                        {{-- Segmento activo (solo admin): deja claro que el
                             número no es el global. --}}
                        <span x-show="isAdmin && filters.client"
                              class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-brand-50 text-brand-700 border border-brand-200">
                            <i class="fas fa-filter text-[9px]"></i>
                            <span x-text="clientLabel()"></span>
                        </span>

                        {{-- Aviso: el preset pedía más historia de la que existe --}}
                        <span x-show="dashboard.period.clamped"
                              class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-amber-50 text-amber-700 border border-amber-200">
                            <i class="fas fa-circle-info text-[9px]"></i>
                            se ajustó al inicio del registro
                        </span>
                    </div>
                </div>

                {{-- ── Pulso del período: el veredicto en una tarjeta ── --}}
                {{--
                  El operador quiere saber "¿cómo estuvo?" sin leer la
                  minucia. Una tarjeta con semáforo, las señales del
                  período con su variación vs. el período anterior de
                  misma longitud, y la lectura en una frase.

                  Las mismas reglas del resto del tablero:
                   - avisos de prensa fuera (lo dice la tarjeta),
                   - toda mediana declara su cobertura,
                   - sin período anterior comparable, la señal lo dice en
                     vez de inventar una comparación.
                --}}
                <template x-if="dashboard.pulse">
                    <div class="mb-5 rounded-xl border bg-white shadow-sm overflow-hidden"
                         :class="{
                             'border-emerald-200': dashboard.pulse.tone === 'good',
                             'border-amber-200': dashboard.pulse.tone === 'warn',
                             'border-red-200': dashboard.pulse.tone === 'bad',
                             'border-slate-200': dashboard.pulse.tone === 'none',
                         }">
                        <div class="px-5 py-3.5 border-b border-slate-100 flex flex-wrap items-center gap-x-3 gap-y-1"
                             :class="{
                                 'bg-emerald-50/70': dashboard.pulse.tone === 'good',
                                 'bg-amber-50/70': dashboard.pulse.tone === 'warn',
                                 'bg-red-50/70': dashboard.pulse.tone === 'bad',
                                 'bg-slate-50': dashboard.pulse.tone === 'none',
                             }">
                            <span class="flex items-center gap-2">
                                <i class="fas text-lg"
                                   :class="{
                                       'fa-circle-check text-emerald-600': dashboard.pulse.tone === 'good',
                                       'fa-triangle-exclamation text-amber-600': dashboard.pulse.tone === 'warn',
                                       'fa-circle-exclamation text-red-600': dashboard.pulse.tone === 'bad',
                                       'fa-inbox text-slate-400': dashboard.pulse.tone === 'none',
                                   }"></i>
                                <span class="text-xs font-bold text-slate-700 uppercase tracking-wide">Pulso del período</span>
                            </span>

                            <span class="text-xs text-slate-500"
                                  x-text="fmtDate(dashboard.pulse.period.from) + ' → ' + fmtDate(dashboard.pulse.period.to)
                                          + ' · ' + dashboard.pulse.period.days
                                          + (dashboard.pulse.period.days === 1 ? ' día' : ' días')"></span>

                            <span x-show="dashboard.pulse.period.prev_available"
                                  class="text-[11px] text-slate-400"
                                  x-text="'vs. ' + fmtDate(dashboard.pulse.period.prev_from) + ' → ' + fmtDate(dashboard.pulse.period.prev_to)"></span>
                            <span x-show="!dashboard.pulse.period.prev_available"
                                  class="text-[11px] text-slate-400 italic">sin período anterior comparable</span>

                            <span class="ml-auto text-[11px] text-slate-400">avisos de prensa fuera</span>
                        </div>

                        <div class="px-5 py-4">
                            {{-- La lectura: una frase que resume el período --}}
                            <p class="text-sm text-slate-700 leading-relaxed mb-3.5 flex items-start gap-2">
                                <i class="fas fa-quote-left text-slate-300 mt-0.5"></i>
                                <span x-text="dashboard.pulse.read"></span>
                            </p>

                            {{-- Señales: valor + variación vs. el período anterior --}}
                            <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-2">
                                <template x-for="(s, i) in dashboard.pulse.signals" :key="'pulse-' + i">
                                    <div class="rounded-lg border border-slate-100 bg-slate-50/60 px-3 py-2">
                                        <div class="text-[10px] font-semibold text-slate-500 uppercase tracking-wide leading-tight"
                                             x-text="s.label"></div>
                                        <div class="text-base font-bold text-slate-800 mt-0.5"
                                             x-text="s.value ?? 'sin medición'"></div>
                                        <div class="text-[11px] font-medium mt-0.5 flex items-center gap-1"
                                             :class="{
                                                 'text-emerald-600': s.tone === 'good',
                                                 'text-red-600': s.tone === 'bad',
                                                 'text-slate-400': s.tone === 'flat',
                                             }">
                                            <i class="fas text-[9px]"
                                               :class="{
                                                   'fa-arrow-up': s.arrow === 'up',
                                                   'fa-arrow-down': s.arrow === 'down',
                                                   'fa-minus': s.arrow === 'flat',
                                               }"></i>
                                            <span x-text="s.delta ?? 'sin comparación'"></span>
                                        </div>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>
                </template>

                {{-- Estado vacío honesto --}}
                <template x-if="dashboard.totals.tickets === 0">
                    <div class="rounded-xl border border-slate-200 bg-white p-8 text-center">
                        <i class="fas fa-inbox text-3xl text-slate-300 mb-3"></i>
                        <p class="text-sm font-medium text-slate-700">Tu consulta está configurada pero no tiene tickets en este período.</p>
                        <p class="text-xs text-slate-500 mt-1">
                            Si esperabas datos, revisa el estado de sincronización del chat en
                            <span class="font-medium">Administración → Soporte</span>.
                        </p>
                    </div>
                </template>

                <template x-if="dashboard.totals.tickets > 0">
                    <div>
                        {{-- KPIs del tablero del origen (mismos valores que la plataforma) --}}
                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 mb-5">
                            <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                                <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-1">Tickets de soporte</p>
                                <p class="text-2xl font-bold text-slate-800" x-text="dashboard.totals.tickets"></p>
                                <p class="text-[11px] text-slate-400 mt-1"
                                   x-text="(dashboard.totals.press_notices || 0) + ' avisos de prensa (no son soporte)'"></p>
                                <p class="text-[11px] text-slate-400"
                                   x-text="(dashboard.totals.confirmed ?? 0) + ' confirmados · ' + (dashboard.totals.pending_review ?? 0) + ' por revisar (IA)'"></p>
                            </div>

                            <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                                <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-1">Efectividad</p>
                                <p class="text-2xl font-bold text-slate-800"
                                   x-text="(dashboard.totals.efectividad ?? '—') + '%'"></p>
                                <p class="text-[11px] text-slate-400 mt-1"
                                   x-text="(dashboard.totals.entregados ?? 0) + ' entregados de ' + (dashboard.totals.base ?? 0) + ' tickets de soporte'"></p>
                            </div>

                            <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                                <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-1">1ª respuesta (mediana)</p>
                                <p class="text-2xl font-bold text-slate-800"
                                   x-text="fmtSeconds(dashboard.totals.origin?.first_response?.median_s)"></p>
                                <p class="text-[11px] text-slate-400 mt-1">
                                    medida en <span x-text="dashboard.totals.origin?.first_response?.samples ?? 0"></span> tickets
                                    · p90 <span x-text="fmtSeconds(dashboard.totals.origin?.first_response?.p90_s)"></span>
                                </p>
                            </div>

                            <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                                <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-1">Cierre (mediana)</p>
                                <p class="text-2xl font-bold text-slate-800"
                                   x-text="fmtSeconds(dashboard.totals.origin?.resolution?.median_s)"></p>
                                <p class="text-[11px] text-slate-400 mt-1">
                                    medida en <span x-text="dashboard.totals.origin?.resolution?.samples ?? 0"></span> tickets
                                    · p90 <span x-text="fmtSeconds(dashboard.totals.origin?.resolution?.p90_s)"></span>
                                </p>
                            </div>

                            <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                                <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-1">Solicitudes de material</p>
                                <p class="text-2xl font-bold text-slate-800" x-text="dashboard.totals.solicitudes_material ?? 0"></p>
                                <p class="text-[11px] text-slate-400 mt-1">piden grabaciones / BK / configuración</p>
                            </div>

                            <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                                <p class="text-xs font-semibold text-rose-600 uppercase tracking-wide mb-1">Incidencias</p>
                                <p class="text-2xl font-bold text-rose-600" x-text="dashboard.totals.incidencias ?? 0"></p>
                                <p class="text-[11px] text-slate-400 mt-1">grabación cascada, sin cobertura o sin acceso</p>
                            </div>

                            <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                                <p class="text-xs font-semibold text-amber-600 uppercase tracking-wide mb-1">Margen de pérdida</p>
                                <p class="text-2xl font-bold text-amber-600"
                                   x-text="(dashboard.loss?.margen?.perdidas_sobre_capturas_pct ?? '—') + '%'"></p>
                                <p class="text-[11px] text-slate-400 mt-1">
                                    <span x-text="dashboard.loss?.incidencias?.perdidas_reportadas ?? 0"></span> pérdidas sobre
                                    <span x-text="Number(dashboard.loss?.volumen_esperado?.capturas_esperadas_periodo || 0).toLocaleString('es-CO')"></span> capturas
                                </p>
                            </div>

                            <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                                <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-1">Entrega verificada Tcloud</p>
                                <p class="text-2xl font-bold text-slate-800"
                                   x-text="fmtSeconds(dashboard.totals.delivery_median_s)"></p>
                                <p class="text-[11px] text-slate-400 mt-1">
                                    reloj propio por enlaces · <span x-text="dashboard.totals.delivery_samples ?? 0"></span> de
                                    <span x-text="dashboard.totals.tickets ?? 0"></span> (<span x-text="dashboard.totals.coverage_pct ?? 0"></span>%)
                                </p>
                            </div>
                        </div>

                        {{-- Gráficos del tablero del origen --}}
                        <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5 mb-5">
                            <div class="flex items-start justify-between gap-3 mb-3">
                                <div>
                                    <h2 class="text-sm font-semibold text-slate-700">Comportamiento por mes</h2>
                                    <p class="text-xs text-slate-400 mt-0.5">
                                        Barras: tickets por tipo de requerimiento · Línea: efectividad (tickets de soporte)
                                    </p>
                                </div>
                            </div>
                            <div x-html="dashboard.charts?.monthly"></div>
                            <div x-html="dashboard.charts?.legend"></div>
                        </div>

                        <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 mb-5">
                            <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                                <h2 class="text-sm font-semibold text-slate-700 mb-3">Tipo de requerimiento</h2>
                                <div x-html="dashboard.charts?.mix"></div>
                            </div>
                            <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                                <h2 class="text-sm font-semibold text-slate-700 mb-3">Estado de los tickets</h2>
                                <div x-html="dashboard.charts?.states"></div>
                            </div>
                        </div>

                        {{-- Por cliente ─────────────────────────────── --}}
                        <div class="bg-white rounded-xl shadow-sm border border-slate-200 mb-5 overflow-hidden">
                            <div class="px-5 py-3 border-b border-slate-100">
                                <h2 class="text-sm font-semibold text-slate-700">Por cliente</h2>
                            </div>
                            <div class="overflow-x-auto">
                                <table class="w-full text-sm">
                                    <thead class="bg-slate-50 text-xs text-slate-500 uppercase">
                                        <tr>
                                            <th class="px-4 py-2 text-left font-medium">Cliente</th>
                                            <th class="px-4 py-2 text-right font-medium">Tickets</th>
                                            <th class="px-4 py-2 text-right font-medium">Mediana</th>
                                            <th class="px-4 py-2 text-right font-medium">Cobertura</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="c in dashboard.by_client" :key="c.client_code || 'none'">
                                            <tr class="border-t border-slate-100">
                                                <td class="px-4 py-2 font-medium text-slate-700" x-text="c.label"></td>
                                                <td class="px-4 py-2 text-right text-slate-600" x-text="c.tickets"></td>
                                                <td class="px-4 py-2 text-right">
                                                    <span x-show="c.delivery_median_s !== null" class="font-medium text-slate-800"
                                                          x-text="fmtSeconds(c.delivery_median_s)"></span>
                                                    <span x-show="c.delivery_median_s === null" class="text-xs text-slate-400 italic">sin evidencia</span>
                                                </td>
                                                <td class="px-4 py-2 text-right">
                                                    <span class="text-xs px-1.5 py-0.5 rounded"
                                                          :class="c.coverage_pct >= 60 ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-700'"
                                                          x-text="c.coverage_pct + '%'"></span>
                                                </td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        {{-- Por canal ────────────────────────────────── --}}
                        <div class="bg-white rounded-xl shadow-sm border border-slate-200 mb-5 overflow-hidden">
                            <div class="px-5 py-3 border-b border-slate-100">
                                <h2 class="text-sm font-semibold text-slate-700">Por canal</h2>
                                <p class="text-xs text-slate-400 mt-0.5">Un canal con tickets y ninguna entrega se marca «sin evidencia»: nunca como canal de 0 min.</p>
                            </div>
                            <div class="overflow-x-auto">
                                <table class="w-full text-sm">
                                    <thead class="bg-slate-50 text-xs text-slate-500 uppercase">
                                        <tr>
                                            <th class="px-4 py-2 text-left font-medium">Canal</th>
                                            <th class="px-4 py-2 text-right font-medium">Tickets</th>
                                            <th class="px-4 py-2 text-right font-medium">Mediana</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <template x-for="ch in dashboard.by_channel" :key="ch.medium_norm">
                                            <tr class="border-t border-slate-100">
                                                <td class="px-4 py-2 text-slate-700" x-text="ch.medium || ch.medium_norm"></td>
                                                <td class="px-4 py-2 text-right text-slate-600" x-text="ch.tickets"></td>
                                                <td class="px-4 py-2 text-right">
                                                    <span x-show="!ch.no_evidence" class="font-medium text-slate-800"
                                                          x-text="fmtSeconds(ch.delivery_median_s)"></span>
                                                    <span x-show="ch.no_evidence" class="text-xs text-slate-400 italic">sin evidencia</span>
                                                </td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        {{-- Por estado ───────────────────────────────── --}}
                        <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                            <h2 class="text-sm font-semibold text-slate-700 mb-3">Por estado</h2>
                            <div class="flex flex-wrap gap-2">
                                <template x-for="s in dashboard.by_state" :key="s.state">
                                    <div class="flex items-center gap-2 px-3 py-1.5 rounded-lg border border-slate-200 bg-slate-50">
                                        <span class="w-2 h-2 rounded-full" :style="'background:' + (s.color || '#94a3b8')"></span>
                                        <span class="text-xs text-slate-700" x-text="s.label"></span>
                                        <span class="text-xs font-semibold text-slate-900" x-text="s.tickets"></span>
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>
                </template>
            </div>
        </template>
    </section>

    {{-- ══════════════════ BANDEJA ══════════════════ --}}
    <section x-show="tab === 'tickets'" x-cloak>
        <div class="mb-3 flex flex-wrap items-center gap-2">
            <input type="text" x-model="filters.q" @keydown.enter="loadTickets(1)"
                   placeholder="Buscar en el requerimiento, código o medio…"
                   class="flex-1 min-w-[220px] border border-slate-300 rounded-lg px-3 py-2 text-sm">

            <select x-model="filters.state" @change="loadTickets(1)"
                    class="border border-slate-300 rounded-lg px-2.5 py-2 text-sm">
                <option value="">Todos los estados</option>
                <template x-for="s in filterOptions.states" :key="s.value">
                    <option :value="s.value" x-text="s.label"></option>
                </template>
            </select>

            {{-- Bandeja: cambiarlo aca tambien alinea el tablero y los
                 reportes, para que el operador no tenga que repetir el
                 segmento en cada pestana. --}}
            <select x-model="filters.client" @change="onClientChange()"
                    class="border border-slate-300 rounded-lg px-2.5 py-2 text-sm">
                <option value="">Todos los clientes</option>
                <template x-for="c in filterOptions.clients" :key="c.code">
                    <option :value="c.code" x-text="c.name"></option>
                </template>
            </select>

            {{-- Mismo corte que el tablero y los reportes: alinear la
                 bandeja alinea las tres pestañas (patrón de la línea 371). --}}
            <div class="flex flex-wrap items-center gap-1.5">
                <span class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide">Corte</span>
                <template x-for="p in periodPresets" :key="'tk-' + p.key">
                    <button @click="applyPreset(p.key)"
                            class="px-2.5 py-1.5 rounded-lg text-xs font-medium border transition-colors"
                            :class="activePreset === p.key
                                  ? 'bg-brand-600 border-brand-600 text-white'
                                  : 'bg-white border-slate-300 text-slate-600 hover:bg-slate-50'"
                            :title="p.hint">
                        <span x-text="p.label"></span>
                        <span x-show="p.disabled" class="ml-1 text-[10px] opacity-60"
                              title="El registro no cubre ese período">·</span>
                    </button>
                </template>
            </div>

            <label class="flex items-center gap-1.5 text-xs text-slate-600">
                <input type="checkbox" x-model="filters.only_linked" @change="loadTickets(1)" class="rounded">
                Solo con vínculo de canal
            </label>
        </div>

        <div x-show="loading.tickets" class="text-sm text-slate-500 py-8 text-center">
            <i class="fas fa-circle-notch fa-spin mr-2"></i>Cargando…
        </div>

        <template x-if="!loading.tickets && tickets">
            <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        {{--
                          Encabezados ordenables. El orden va al SERVIDOR
                          (`?sort=&dir=`), no se hace en el navegador: la lista
                          está paginada, así que ordenar sólo la página visible
                          repetiría y omitiría filas al pasar de página.

                          La clave (`sortKey`) es una de la lista blanca del
                          backend; el icono refleja el estado y la dirección.
                        --}}
                        <thead class="bg-slate-50 text-xs text-slate-500 uppercase">
                            <tr>
                                <th class="px-3 py-2 text-left font-medium">
                                    <button @click="toggleSort('code')"
                                            class="inline-flex items-center gap-1 hover:text-brand-600 transition-colors"
                                            :class="sortKey === 'code' ? 'text-brand-700' : ''">
                                        Código
                                        <i class="fas text-[10px]" :class="sortIcon('code')"></i>
                                    </button>
                                </th>
                                <th class="px-3 py-2 text-left font-medium">
                                    <button @click="toggleSort('fecha')"
                                            class="inline-flex items-center gap-1 hover:text-brand-600 transition-colors"
                                            :class="sortKey === 'fecha' ? 'text-brand-700' : ''">
                                        Fecha
                                        <i class="fas text-[10px]" :class="sortIcon('fecha')"></i>
                                    </button>
                                </th>
                                <th class="px-3 py-2 text-left font-medium">
                                    <button @click="toggleSort('medium')"
                                            class="inline-flex items-center gap-1 hover:text-brand-600 transition-colors"
                                            :class="sortKey === 'medium' ? 'text-brand-700' : ''">
                                        Medio
                                        <i class="fas text-[10px]" :class="sortIcon('medium')"></i>
                                    </button>
                                </th>
                                <th class="px-3 py-2 text-left font-medium">
                                    <button @click="toggleSort('client')"
                                            class="inline-flex items-center gap-1 hover:text-brand-600 transition-colors"
                                            :class="sortKey === 'client' ? 'text-brand-700' : ''">
                                        Cliente
                                        <i class="fas text-[10px]" :class="sortIcon('client')"></i>
                                    </button>
                                </th>
                                <th class="px-3 py-2 text-left font-medium">
                                    <button @click="toggleSort('state')"
                                            class="inline-flex items-center gap-1 hover:text-brand-600 transition-colors"
                                            :class="sortKey === 'state' ? 'text-brand-700' : ''">
                                        Estado
                                        <i class="fas text-[10px]" :class="sortIcon('state')"></i>
                                    </button>
                                </th>
                                <th class="px-3 py-2 text-right font-medium">
                                    <button @click="toggleSort('delivery')"
                                            class="inline-flex items-center gap-1 hover:text-brand-600 transition-colors"
                                            :class="sortKey === 'delivery' ? 'text-brand-700' : ''">
                                        Entrega
                                        <i class="fas text-[10px]" :class="sortIcon('delivery')"></i>
                                    </button>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="r in tickets.data" :key="r.id">
                                <tr class="border-t border-slate-100 hover:bg-slate-50 cursor-pointer" @click="openTicket(r.id)">
                                    <td class="px-3 py-2 font-mono text-xs text-slate-600" x-text="r.code"></td>
                                    <td class="px-3 py-2 text-slate-600 whitespace-nowrap" x-text="fmtDateTime(r.fecha)"></td>
                                    <td class="px-3 py-2 text-slate-700" x-text="r.medium || '—'"></td>
                                    <td class="px-3 py-2 text-slate-600" x-text="r.client_label || '—'"></td>
                                    <td class="px-3 py-2">
                                        <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-xs border border-slate-200 bg-slate-50">
                                            <span class="w-1.5 h-1.5 rounded-full" :style="'background:' + (r.state_color || '#94a3b8')"></span>
                                            <span x-text="r.state_label"></span>
                                        </span>
                                    </td>
                                    <td class="px-3 py-2 text-right">
                                        <span x-show="r.delivery_seconds !== null" class="font-medium text-emerald-700"
                                              x-text="fmtSeconds(r.delivery_seconds)"></span>
                                        <span x-show="r.delivery_seconds === null" class="text-xs text-slate-400 italic">sin evidencia</span>
                                    </td>
                                </tr>
                            </template>
                            <tr x-show="tickets.data.length === 0">
                                <td colspan="6" class="px-3 py-8 text-center text-sm text-slate-500">
                                    No hay tickets con esos filtros.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                {{-- Paginación --}}
                <div class="flex items-center justify-between gap-3 px-4 py-3 border-t border-slate-100 text-xs text-slate-500">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <span x-text="tickets.meta.total + ' tickets'"></span>

                        {{-- Corte aplicado (heredado de tablero/reportes) ── --}}
                        <span x-show="tickets.meta.period"
                              class="inline-flex items-center gap-1 text-slate-600">
                            <i class="fas fa-calendar-days text-slate-400 text-[10px]"></i>
                            <span x-text="tickets.meta.period.label"></span>
                            <span class="text-slate-400"
                                  x-text="'(' + fmtDate(tickets.meta.period.from) + ' → ' + fmtDate(tickets.meta.period.to) + ')'"></span>
                            <span x-show="tickets.meta.period.clamped"
                                  class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-amber-50 text-amber-700 border border-amber-200">
                                <i class="fas fa-circle-info text-[9px]"></i>
                                se ajustó al inicio del registro
                            </span>
                        </span>
                    </div>
                    <div class="flex items-center gap-2">
                        <button @click="loadTickets(tickets.meta.page - 1)"
                                :disabled="tickets.meta.page <= 1"
                                class="px-2 py-1 rounded border border-slate-300 disabled:opacity-40">Anterior</button>
                        <span x-text="'Página ' + tickets.meta.page + ' de ' + (tickets.meta.pages || 1)"></span>
                        <button @click="loadTickets(tickets.meta.page + 1)"
                                :disabled="tickets.meta.page >= tickets.meta.pages"
                                class="px-2 py-1 rounded border border-slate-300 disabled:opacity-40">Siguiente</button>
                    </div>
                </div>
            </div>
        </template>
    </section>

    {{-- ══════════════════ REPORTES ══════════════════ --}}
    {{--
      Los gráficos llegan YA RENDERIZADOS como SVG del servidor (`charts.*`).
      No hay librería JS ni estado de carga por gráfico: el payload trae el
      markup listo. Con 9 meses de serie son ~40 rects por gráfico.

      Los paneles replican el reporte del microservicio de tickets, pero con
      DOS diferencias deliberadas:
        1. La tendencia usa la ENTREGA VERIFICADA (shares), no
           `first_response_seconds` (heurística de texto del origen).
        2. Las series respetan el alcance por cliente del usuario; el origen
           necesita un `client_id` explícito y no filtra por canal.
    --}}
    <section x-show="tab === 'reportes'" x-cloak>
        {{-- Mismo selector de corte que el tablero: las dos pestañas hablan
             del mismo período, para que el operador no compare peras con
             manzanas. --}}
        <div class="mb-4 rounded-xl border border-slate-200 bg-white p-3">
            <div class="flex flex-wrap items-center gap-1.5">
                <span class="text-[11px] font-semibold text-slate-500 uppercase tracking-wide mr-1">Corte</span>

                {{-- El reporte hereda el cliente elegido en el tablero: las dos
                     pestañas miran el mismo segmento. --}}
                <template x-if="isAdmin">
                    <select x-model="filters.client" @change="loadReports()"
                            class="border border-slate-300 rounded-lg px-2 py-1.5 text-xs font-medium text-slate-700 bg-white">
                        <option value="">Todos los clientes</option>
                        <template x-for="c in filterOptions.clients" :key="'rep-cli-' + c.code">
                            <option :value="c.code" x-text="c.name"></option>
                        </template>
                    </select>
                </template>

                <span class="w-px h-5 bg-slate-200 mx-0.5" x-show="isAdmin"></span>

                <template x-for="p in periodPresets" :key="'rep-' + p.key">
                    <button @click="applyPreset(p.key)"
                            class="px-2.5 py-1.5 rounded-lg text-xs font-medium border transition-colors"
                            :class="activePreset === p.key
                                  ? 'bg-brand-600 border-brand-600 text-white'
                                  : 'bg-white border-slate-300 text-slate-600 hover:bg-slate-50'"
                            :title="p.hint">
                        <span x-text="p.label"></span>
                        <span x-show="p.disabled" class="ml-1 text-[10px] opacity-60">·</span>
                    </button>
                </template>

                <div class="ml-auto flex items-center gap-1.5">
                    <input type="date" x-model="range.from" class="border border-slate-300 rounded-lg px-2 py-1 text-xs">
                    <span class="text-xs text-slate-400">–</span>
                    <input type="date" x-model="range.to" class="border border-slate-300 rounded-lg px-2 py-1 text-xs">
                    <button @click="applyCustomRange()"
                            class="px-2.5 py-1.5 rounded-lg bg-slate-700 text-white text-xs font-medium hover:bg-slate-800">
                        Aplicar
                    </button>
                </div>
            </div>

            <div x-show="reports" class="mt-2.5 pt-2.5 border-t border-slate-100 flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px]">
                <span class="text-slate-500">
                    <i class="fas fa-database text-slate-400 mr-1"></i>
                    Serie calculada sobre:
                    <strong class="text-slate-700" x-text="fmtDate(reports.period.from) + ' → ' + fmtDate(reports.period.to)"></strong>
                </span>
                <span class="text-slate-400">·</span>
                <span class="text-slate-500" x-text="reports.series.length + ' meses'"></span>
                <span class="text-slate-400" x-show="reports.series_notes?.undated > 0">·</span>
                <span class="text-slate-400" x-show="reports.series_notes?.undated > 0"
                      x-text="reports.series_notes?.undated + ' tickets sin fecha fuera de la serie'"></span>
            </div>
        </div>

        <div x-show="loading.reports" class="text-sm text-slate-500 py-10 text-center">
            <i class="fas fa-circle-notch fa-spin mr-2"></i>Calculando reportes…
        </div>

        <template x-if="!loading.reports && reports">
            <div class="space-y-5">

                {{-- KPIs de efectividad y margen de pérdida ─────────── --}}
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                    <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                        <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-1">Efectividad</p>
                        <p class="text-2xl font-bold text-slate-800" x-text="effectivenessPct()"></p>
                        <p class="text-[11px] text-slate-400 mt-1"
                           x-text="reports.totals.entregados + ' entregados de ' + reports.totals.base + ' tickets de soporte'"></p>
                    </div>

                    <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                        <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-1">Incidencias</p>
                        <p class="text-2xl font-bold text-rose-600" x-text="reports.loss.incidencias.total"></p>
                        <p class="text-[11px] text-slate-400 mt-1"
                           x-text="reports.loss.incidencias.perdidas_reportadas + ' con resultado adverso'"></p>
                    </div>

                    <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                        <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-1">Margen de pérdida</p>
                        <p class="text-2xl font-bold text-amber-600"
                           x-text="reports.loss.margen.perdidas_sobre_capturas_pct.toFixed(4) + '%'"></p>
                        <p class="text-[11px] text-slate-400 mt-1"
                           x-text="'1 de cada ' + (reports.loss.margen.perdidas_por_captura || '—') + ' capturas'"></p>
                    </div>

                    <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                        <p class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-1">Proyección anual</p>
                        <p class="text-2xl font-bold text-slate-800"
                           x-text="reports.loss.margen.proyeccion_anual_pct.toFixed(3) + '%'"></p>
                        <p class="text-[11px] text-slate-400 mt-1">manteniendo el ritmo del período</p>
                    </div>
                </div>

                {{-- Combo mensual ─────────────────────────────────── --}}
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                    <div class="flex items-start justify-between gap-3 mb-3">
                        <div>
                            <h2 class="text-sm font-semibold text-slate-700">Comportamiento por mes</h2>
                            <p class="text-xs text-slate-400 mt-0.5">
                                Barras: tickets por tipo de requerimiento · Línea: efectividad
                                <span class="text-slate-400">(sin avisos de prensa)</span>
                            </p>
                        </div>
                    </div>
                    <div x-html="reports.charts.monthly"></div>
                    <div x-html="reports.charts.legend"></div>
                    {{-- Los tickets sin fecha no entran en una serie mensual. Se
                         declara en vez de desaparecerlos en silencio. --}}
                    <p class="text-[11px] text-slate-400 mt-2" x-show="reports.series_notes?.undated > 0">
                        <i class="fas fa-circle-info mr-1"></i>
                        <span x-text="reports.series_notes?.undated"></span> tickets sin fecha no aparecen en la serie mensual.
                    </p>
                </div>

                {{-- Tendencia de tiempos ───────────────────────────── --}}
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                    <h2 class="text-sm font-semibold text-slate-700">Evolución de los tiempos</h2>
                    <p class="text-xs text-slate-400 mt-0.5 mb-3">
                        Minutos por mes, sistema de origen: <strong class="text-emerald-700">1ª respuesta</strong>
                        y <strong class="text-amber-700">cierre</strong> (mediana de tickets de soporte).
                        Un mes sin puntos no tiene medición: no es cero.
                    </p>
                    <div x-html="reports.charts.trend"></div>
                </div>

                {{-- Mezcla y estados ───────────────────────────────── --}}
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
                    <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                        <h2 class="text-sm font-semibold text-slate-700 mb-3">Tipo de requerimiento</h2>
                        <div x-html="reports.charts.mix"></div>
                    </div>
                    <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                        <h2 class="text-sm font-semibold text-slate-700 mb-3">Estado de los tickets</h2>
                        <div x-html="reports.charts.states"></div>
                    </div>
                </div>

                {{-- Medios con más tickets ─────────────────────────── --}}
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
                    <div class="px-5 py-4 border-b border-slate-100">
                        <h2 class="text-sm font-semibold text-slate-700">Medios con más tickets</h2>
                        <p class="text-xs text-slate-400 mt-0.5">
                            «Fallos» = negativo + fallido + parcial. El ícono de cadena indica si el medio
                            tiene almacenamiento declarado.
                        </p>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="bg-slate-50 text-xs text-slate-500 uppercase">
                                <tr>
                                    <th class="px-4 py-2 text-left font-medium">Medio</th>
                                    <th class="px-4 py-2 text-right font-medium">Tickets</th>
                                    <th class="px-4 py-2 text-right font-medium">Fallos</th>
                                    <th class="px-4 py-2 text-right font-medium">% fallo</th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="m in reports.top_media" :key="m.medium_norm">
                                    <tr class="border-t border-slate-100">
                                        <td class="px-4 py-2 text-slate-700">
                                            <i class="fas fa-link text-[10px] text-emerald-600 mr-1" x-show="m.linked"></i>
                                            <span x-text="m.medium"></span>
                                        </td>
                                        <td class="px-4 py-2 text-right text-slate-600" x-text="m.total"></td>
                                        <td class="px-4 py-2 text-right text-rose-600" x-text="m.fallos"></td>
                                        <td class="px-4 py-2 text-right">
                                            <span class="text-xs px-1.5 py-0.5 rounded"
                                                  :class="m.tasa >= 15 ? 'bg-rose-50 text-rose-700' : (m.tasa >= 8 ? 'bg-amber-50 text-amber-700' : 'bg-slate-50 text-slate-600')"
                                                  x-text="m.tasa + '%'"></span>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </div>

                {{-- Margen de pérdida: el detalle del cálculo ──────── --}}
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                    <h2 class="text-sm font-semibold text-slate-700 mb-1">Cómo se calcula el margen de pérdida</h2>
                    <p class="text-xs text-slate-500 mb-4" x-text="reports.loss.margen.nota"></p>

                    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-2">
                        <div class="rounded-lg bg-slate-50 border border-slate-200 p-3">
                            <p class="text-[10px] text-slate-500 uppercase">Canales</p>
                            <p class="text-lg font-semibold text-slate-800" x-text="reports.loss.volumen_esperado.canales"></p>
                        </div>
                        <div class="rounded-lg bg-slate-50 border border-slate-200 p-3">
                            <p class="text-[10px] text-slate-500 uppercase">Cortes/día/canal</p>
                            <p class="text-lg font-semibold text-slate-800" x-text="reports.loss.volumen_esperado.cortes_por_dia_por_canal"></p>
                        </div>
                        <div class="rounded-lg bg-slate-50 border border-slate-200 p-3">
                            <p class="text-[10px] text-slate-500 uppercase">Capturas esperadas</p>
                            <p class="text-lg font-semibold text-slate-800"
                               x-text="Number(reports.loss.volumen_esperado.capturas_esperadas_periodo).toLocaleString('es-CO')"></p>
                        </div>
                        <div class="rounded-lg bg-slate-50 border border-slate-200 p-3">
                            <p class="text-[10px] text-slate-500 uppercase">Pérdidas reportadas</p>
                            <p class="text-lg font-semibold text-rose-600" x-text="reports.loss.incidencias.perdidas_reportadas"></p>
                        </div>
                        <div class="rounded-lg bg-slate-50 border border-slate-200 p-3">
                            <p class="text-[10px] text-slate-500 uppercase">Medios afectados</p>
                            <p class="text-lg font-semibold text-slate-800" x-text="reports.loss.incidencias.medios_con_incidencia"></p>
                        </div>
                    </div>

                    <p class="text-[11px] text-slate-400 mt-3">
                        Solicitudes de material: <strong x-text="reports.loss.incidencias.solicitudes"></strong>
                        (<span x-text="reports.loss.incidencias.solicitudes_no_satisfechas"></span> sin material).
                        Corregidas: <strong x-text="reports.loss.incidencias.corregidas"></strong>.
                        Período: <span x-text="reports.loss.periodo.dias + ' días'"></span>.
                    </p>
                </div>
            </div>
        </template>
    </section>

    {{-- ══════════════════ CONTROL (solo admin) ══════════════════ --}}
    @if($isAdmin)
    <section x-show="tab === 'control'" x-cloak>
        <div class="mb-3 flex items-center justify-between">
            <p class="text-xs text-slate-500">Reporte agregado por cliente. Solo lectura.</p>
            <a :href="'/soporte/control/exportar?from=' + range.from + '&to=' + range.to"
               class="px-3 py-1.5 rounded-lg bg-slate-700 text-white text-xs font-medium hover:bg-slate-800">
                <i class="fas fa-download mr-1"></i>Exportar TXT
            </a>
        </div>

        <div x-show="loading.control" class="text-sm text-slate-500 py-8 text-center">
            <i class="fas fa-circle-notch fa-spin mr-2"></i>Cargando…
        </div>

        <template x-if="!loading.control && control">
            <div class="space-y-5">
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
                    <table class="w-full text-sm">
                        <thead class="bg-slate-50 text-xs text-slate-500 uppercase">
                            <tr>
                                <th class="px-4 py-2 text-left font-medium">Cliente</th>
                                <th class="px-4 py-2 text-right font-medium">Tickets</th>
                                <th class="px-4 py-2 text-right font-medium">OK</th>
                                <th class="px-4 py-2 text-right font-medium">Fallos</th>
                                <th class="px-4 py-2 text-right font-medium">Mediana entrega</th>
                                <th class="px-4 py-2 text-right font-medium">Cobertura</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="c in control.clients" :key="c.client_code || 'none'">
                                <tr class="border-t border-slate-100">
                                    <td class="px-4 py-2 font-medium text-slate-700" x-text="c.label"></td>
                                    <td class="px-4 py-2 text-right" x-text="c.tickets"></td>
                                    <td class="px-4 py-2 text-right text-emerald-700" x-text="c.ok"></td>
                                    <td class="px-4 py-2 text-right text-rose-600" x-text="c.failed"></td>
                                    <td class="px-4 py-2 text-right">
                                        <span x-show="c.delivery_median_s !== null" x-text="fmtSeconds(c.delivery_median_s)"></span>
                                        <span x-show="c.delivery_median_s === null" class="text-xs text-slate-400 italic">sin evidencia</span>
                                    </td>
                                    <td class="px-4 py-2 text-right text-xs" x-text="c.coverage_pct + '%'"></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>

                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                    <h2 class="text-sm font-semibold text-slate-700 mb-3">Demanda por canal</h2>
                    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-2">
                        <template x-for="ch in control.channels" :key="ch.medium_norm">
                            <div class="flex items-center justify-between px-2.5 py-1.5 rounded-lg bg-slate-50 border border-slate-200">
                                <span class="text-xs text-slate-700 truncate" x-text="ch.medium || ch.medium_norm"></span>
                                <span class="text-xs font-semibold text-slate-900 ml-2" x-text="ch.tickets"></span>
                            </div>
                        </template>
                    </div>
                </div>
            </div>
        </template>
    </section>

    {{-- ══════════════════ SINCRONIZACIÓN (solo admin) ══════════════════ --}}
    <section x-show="tab === 'sync'" x-cloak>
        <div class="mb-3 flex items-center justify-between">
            <p class="text-xs text-slate-500">
                El espejo local evita que las pantallas consulten el microservicio.
                La huella (20 ms) corta la corrida cuando no hay cambios.
            </p>
            <button @click="triggerSync()" :disabled="syncRunning"
                    class="px-3 py-1.5 rounded-lg bg-brand-600 text-white text-xs font-medium hover:bg-brand-700 disabled:opacity-50">
                <i class="fas fa-rotate" :class="syncRunning ? 'fa-spin' : ''"></i>
                <span x-text="syncRunning ? 'Sincronizando…' : 'Sincronizar ahora'"></span>
            </button>
        </div>

        <div x-show="loading.sync" class="text-sm text-slate-500 py-8 text-center">
            <i class="fas fa-circle-notch fa-spin mr-2"></i>Cargando…
        </div>

        <template x-if="!loading.sync && syncInfo">
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                    <h2 class="text-sm font-semibold text-slate-700 mb-3">Estado</h2>
                    <dl class="space-y-2 text-sm">
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Última corrida</dt>
                            <dd class="font-medium text-slate-700" x-text="fmtDateTime(syncInfo.state.last_run_at)"></dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Última exitosa</dt>
                            <dd class="font-medium" :class="syncInfo.state.is_stale ? 'text-amber-700' : 'text-emerald-700'"
                                x-text="fmtDateTime(syncInfo.state.last_ok_at)"></dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Resultado</dt>
                            <dd class="font-medium text-slate-700" x-text="syncInfo.state.status || '—'"></dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Duración</dt>
                            <dd class="font-medium text-slate-700" x-text="syncInfo.state.last_duration_ms ? syncInfo.state.last_duration_ms + ' ms' : '—'"></dd>
                        </div>
                        <div class="flex justify-between" x-show="syncInfo.live">
                            <dt class="text-slate-500">Huella del origen</dt>
                            <dd class="font-mono text-xs text-slate-600" x-text="syncInfo.live?.hash + (syncInfo.live?.matches_stored ? ' (sin cambios)' : ' (cambió)')"></dd>
                        </div>
                    </dl>
                    <div x-show="syncInfo.state.last_error" class="mt-3 p-2.5 rounded-lg bg-rose-50 border border-rose-200">
                        <p class="text-xs text-rose-700 break-words" x-text="syncInfo.state.last_error"></p>
                    </div>
                    <div x-show="syncInfo.live_error" class="mt-3 p-2.5 rounded-lg bg-amber-50 border border-amber-200">
                        <p class="text-xs text-amber-700 break-words">Origen: <span x-text="syncInfo.live_error"></span></p>
                    </div>
                </div>

                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-5">
                    <h2 class="text-sm font-semibold text-slate-700 mb-3">Contenido del espejo</h2>
                    <dl class="space-y-2 text-sm">
                        <template x-for="(v, k) in syncInfo.counts" :key="k">
                            <div class="flex justify-between">
                                <dt class="text-slate-500 capitalize" x-text="k.replace('_', ' ')"></dt>
                                <dd class="font-medium text-slate-700" x-text="Number(v).toLocaleString('es-CO')"></dd>
                            </div>
                        </template>
                    </dl>
                    <h3 class="text-xs font-semibold text-slate-500 uppercase mt-4 mb-2">Relojes calculados</h3>
                    <dl class="space-y-2 text-sm">
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Con entrega verificada</dt>
                            <dd class="font-medium text-emerald-700" x-text="syncInfo.clocks.delivery"></dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Con acuse (estimado)</dt>
                            <dd class="font-medium text-slate-700" x-text="syncInfo.clocks.ack"></dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Con cierre</dt>
                            <dd class="font-medium text-slate-700" x-text="syncInfo.clocks.closed"></dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-slate-500">Cerrados en consolidación</dt>
                            <dd class="font-medium text-amber-700" x-text="syncInfo.clocks.batch_closed"></dd>
                        </div>
                    </dl>
                </div>
            </div>
        </template>
    </section>
    @endif

    {{-- ══════════════════ DETALLE (modal) ══════════════════ --}}
    <div x-cloak x-show="detailOpen" x-transition.opacity
         class="fixed inset-0 z-40 bg-slate-900/50" @click="detailOpen = false"></div>

    <div x-cloak x-show="detailOpen" x-transition
         class="fixed inset-y-0 right-0 z-50 w-full max-w-2xl bg-white shadow-2xl overflow-y-auto">
        <template x-if="detail">
            <div>
                <div class="sticky top-0 bg-white border-b border-slate-200 px-5 py-3 flex items-start justify-between gap-3 z-10">
                    <div class="min-w-0">
                        <div class="flex items-center gap-2">
                            <span class="font-mono text-xs text-slate-500" x-text="detail.ticket.code"></span>
                            <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded text-xs border border-slate-200 bg-slate-50">
                                <span class="w-1.5 h-1.5 rounded-full" :style="'background:' + stateColor(detail.ticket.state)"></span>
                                <span x-text="detail.ticket.state_label"></span>
                            </span>
                        </div>
                        <h2 class="text-base font-semibold text-slate-800 mt-0.5" x-text="detail.ticket.medium || 'Sin medio identificado'"></h2>
                        <p class="text-xs text-slate-500" x-text="fmtDateTime(detail.ticket.fecha) + ' · ' + (detail.ticket.client_label || 'sin cliente')"></p>
                    </div>
                    <button @click="detailOpen = false" class="text-slate-400 hover:text-slate-600 shrink-0">
                        <i class="fas fa-xmark text-lg"></i>
                    </button>
                </div>

                <div class="p-5 space-y-5">
                    {{-- Los tres relojes ─────────────────────────── --}}
                    <div>
                        <h3 class="text-xs font-semibold text-slate-500 uppercase mb-2">Los tres relojes</h3>
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                            {{-- Acuse: corregido a mano o estimado del chat --}}
                            <div class="rounded-lg border p-3"
                                 :class="detail.correction?.is_manual
                                       ? 'border-brand-300 bg-brand-50'
                                       : 'border-slate-200 bg-slate-50'">
                                <div class="flex items-center gap-1.5 mb-1">
                                    <i class="fas fa-comment-dots text-xs"
                                       :class="detail.correction?.is_manual ? 'text-brand-600' : 'text-slate-400'"></i>
                                    <span class="text-[11px] font-medium uppercase"
                                          :class="detail.correction?.is_manual ? 'text-brand-700' : 'text-slate-500'">Acuse</span>

                                    {{-- El badge cambia según el origen del valor --}}
                                    <span x-show="!detail.correction?.is_manual"
                                          class="text-[10px] px-1 rounded bg-slate-200 text-slate-600">estimado</span>
                                    <span x-show="detail.correction?.is_manual"
                                          class="text-[10px] px-1 rounded bg-brand-600 text-white">corregido</span>
                                </div>
                                <div class="text-sm font-semibold"
                                     :class="detail.correction?.is_manual ? 'text-brand-800' : 'text-slate-700'"
                                     x-text="detail.clocks.ack.seconds !== null ? fmtSeconds(detail.clocks.ack.seconds) : 'no disponible'"></div>

                                <p class="text-[10px] mt-1 leading-tight"
                                   :class="detail.correction?.is_manual ? 'text-brand-600' : 'text-slate-400'">
                                    <span x-show="!detail.correction?.is_manual">Del chat. Sin remitente confiable.</span>
                                    <span x-show="detail.correction?.is_manual"
                                          x-text="'Corregido por el operador · ' + (detail.correction?.sync_status === 'synced' ? 'replicado al origen' : (detail.correction?.sync_status === 'failed' ? 'sin replicar (se reintentará)' : 'solo local'))"></span>
                                </p>

                                {{-- Solo admin: corregir / quitar --}}
                                @if($isAdmin)
                                <div class="mt-2 flex items-center gap-1">
                                    <button @click="openCorrection()"
                                            class="px-2 py-0.5 rounded text-[10px] font-medium bg-white border border-slate-300 text-slate-600 hover:bg-slate-50">
                                        <i class="fas fa-pen text-[9px] mr-0.5"></i>Corregir
                                    </button>
                                    <button x-show="detail.correction?.is_manual"
                                            @click="clearCorrection()"
                                            class="px-2 py-0.5 rounded text-[10px] font-medium text-rose-600 hover:bg-rose-50">
                                        quitar
                                    </button>
                                </div>
                                @endif
                            </div>

                            {{-- Entrega: el principal, con evidencia --}}
                            <div class="rounded-lg border-2 border-emerald-200 bg-emerald-50 p-3">
                                <div class="flex items-center gap-1.5 mb-1">
                                    <i class="fas fa-truck-fast text-emerald-600 text-xs"></i>
                                    <span class="text-[11px] font-medium text-emerald-700 uppercase">Entrega</span>
                                    <span class="text-[10px] px-1 rounded bg-emerald-200 text-emerald-800">verificado</span>
                                </div>
                                <div class="text-sm font-semibold text-emerald-800"
                                     x-text="detail.clocks.delivery.seconds !== null ? fmtSeconds(detail.clocks.delivery.seconds) : 'sin evidencia'"></div>
                                <p class="text-[10px] text-emerald-600 mt-1 leading-tight">Enlace creado en Tcloud.</p>
                            </div>

                            {{-- Cierre --}}
                            <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
                                <div class="flex items-center gap-1.5 mb-1">
                                    <i class="fas fa-flag-checkered text-slate-400 text-xs"></i>
                                    <span class="text-[11px] font-medium text-slate-500 uppercase">Cierre</span>
                                    <span x-show="detail.clocks.closed.is_batch"
                                          class="text-[10px] px-1 rounded bg-amber-200 text-amber-800">lote</span>
                                </div>
                                <div class="text-sm font-semibold text-slate-700"
                                     x-text="detail.clocks.closed.seconds !== null ? fmtSeconds(detail.clocks.closed.seconds) : 'abierto'"></div>
                                <p class="text-[10px] text-slate-400 mt-1 leading-tight"
                                   x-text="detail.clocks.closed.is_batch ? 'Consolidación de curación.' : 'De la bitácora.'"></p>
                            </div>
                        </div>
                    </div>

                    {{-- Valor del origen, separado y rotulado ──────── --}}
                    <template x-if="detail.ticket.origin_first_response_seconds !== null">
                        <div class="rounded-lg border border-slate-200 bg-white p-3">
                            <p class="text-[11px] text-slate-500">
                                <span class="font-medium">Sistema de origen</span> reporta
                                <span class="font-mono" x-text="fmtSeconds(detail.ticket.origin_first_response_seconds)"></span>
                                <span x-show="detail.ticket.origin_response_time_text"
                                      x-text="'(' + detail.ticket.origin_response_time_text + ')'"></span>.
                            </p>
                            <p class="text-[10px] text-slate-400 mt-1 leading-tight">
                                Calculado por reglas de texto sobre los mensajes. No es un reloj de este módulo:
                                coincide con el chat, no con la entrega.
                            </p>
                        </div>
                    </template>

                    {{-- Requerimiento ────────────────────────────── --}}
                    <template x-if="detail.ticket.requirement">
                        <div>
                            <h3 class="text-xs font-semibold text-slate-500 uppercase mb-1.5">Requerimiento</h3>
                            <p class="text-sm text-slate-700 whitespace-pre-line" x-text="detail.ticket.requirement"></p>
                        </div>
                    </template>

                    {{-- Evidencia de entrega ─────────────────────── --}}
                    <template x-if="detail.evidence">
                        <div>
                            <h3 class="text-xs font-semibold text-slate-500 uppercase mb-1.5">Evidencia de entrega</h3>
                            <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm space-y-1">
                                <div class="flex justify-between">
                                    <span class="text-emerald-700">Enlace creado</span>
                                    <span class="font-medium text-emerald-800" x-text="fmtDateTime(detail.evidence.created_at)"></span>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-emerald-700">Por</span>
                                    <span class="font-medium text-emerald-800" x-text="detail.evidence.actor_username || '—'"></span>
                                </div>
                                <div class="flex justify-between gap-3" x-show="detail.evidence.file_path">
                                    <span class="text-emerald-700 shrink-0">Archivo</span>
                                    <span class="font-mono text-xs text-emerald-800 break-all text-right" x-text="detail.evidence.file_path"></span>
                                </div>
                                <div class="flex justify-between" x-show="detail.evidence.storage_name">
                                    <span class="text-emerald-700">Almacenamiento</span>
                                    <span class="text-emerald-800" x-text="detail.evidence.storage_name"></span>
                                </div>
                            </div>
                        </div>
                    </template>

                    {{-- Hilo ────────────────────────────────────── --}}
                    <div>
                        <h3 class="text-xs font-semibold text-slate-500 uppercase mb-1.5">
                            Conversación <span class="font-normal normal-case text-slate-400" x-text="'(' + detail.thread.length + ' mensajes)'"></span>
                        </h3>
                        <p class="text-[10px] text-slate-400 mb-2">
                            El origen no expone el remitente de cada mensaje, así que el hilo se muestra sin atribución de autor.
                        </p>
                        <div class="space-y-1.5 max-h-80 overflow-y-auto pr-1">
                            <template x-for="m in detail.thread" :key="m.message_id">
                                <div class="rounded-lg px-3 py-2 text-sm"
                                     :class="m.direction === 'outbound' ? 'bg-brand-50 border border-brand-100 ml-6' : 'bg-slate-50 border border-slate-100 mr-6'">
                                    <p class="text-slate-700 whitespace-pre-line" x-text="m.text || '(sin texto)'"></p>
                                    <p class="text-[10px] text-slate-400 mt-1" x-text="fmtDateTime(m.datetime)"></p>
                                </div>
                            </template>
                        </div>
                    </div>

                    {{-- Bitácora ────────────────────────────────── --}}
                    <div x-show="detail.changes.length">
                        <h3 class="text-xs font-semibold text-slate-500 uppercase mb-1.5">Bitácora</h3>
                        <div class="space-y-1 text-xs">
                            <template x-for="(c, i) in detail.changes" :key="i">
                                <div class="flex gap-2 py-1 border-b border-slate-100 last:border-0">
                                    <span class="text-slate-400 shrink-0 w-28" x-text="fmtDateTime(c.at)"></span>
                                    <span class="text-slate-600">
                                        <strong x-text="c.field"></strong>:
                                        <span x-text="(c.old || '∅') + ' → ' + (c.new || '∅')"></span>
                                        <span x-show="c.note" class="text-slate-400" x-text="' · ' + c.note"></span>
                                    </span>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>
            </div>
        </template>
    </div>

    {{-- ══════════════════ CORRECCIÓN DEL TIEMPO (solo admin) ══════════════════ --}}
    {{--
      El operador revisa el chat y corrige el acuse a mano. El caso típico
      (verificado en datos reales): el segmentador agrupó el ticket con una
      mención anterior, el "inicio" quedó después del primer mensaje, y el
      ticket reporta 48 h cuando fueron 2 minutos.

      La corrección se guarda en el espejo Y se replica al origen. Si el origen
      falla, se guarda igual y queda pendiente de reintento.
    --}}
    @if($isAdmin)
    <div x-cloak x-show="correctionOpen" x-transition.opacity
         class="fixed inset-0 z-[55] bg-slate-900/50" @click="correctionOpen = false"></div>

    <div x-cloak x-show="correctionOpen" x-transition
         class="fixed inset-0 z-[56] flex items-center justify-center p-4 pointer-events-none">
        <div class="bg-white rounded-xl shadow-2xl w-full max-w-lg pointer-events-auto">
            <div class="px-5 py-4 border-b border-slate-200">
                <h2 class="text-sm font-semibold text-slate-800">
                    Corregir el tiempo de acuse
                    <span class="font-mono text-xs text-slate-500 ml-1" x-text="detail?.ticket.code"></span>
                </h2>
                <p class="text-xs text-slate-500 mt-0.5">
                    Revisaste el chat y el tiempo calculado no corresponde. Escribe el tiempo real
                    desde que se hizo la solicitud hasta que se respondió.
                </p>
            </div>

            <div class="p-5 space-y-4">
                {{-- Contexto: qué dice el sistema hoy --}}
                <div class="rounded-lg bg-slate-50 border border-slate-200 p-3 text-xs space-y-1">
                    <div class="flex justify-between">
                        <span class="text-slate-500">Solicitud creada</span>
                        <span class="font-medium text-slate-700" x-text="fmtDateTime(detail?.ticket.fecha)"></span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-slate-500">Acuse actual</span>
                        <span class="font-medium text-slate-700"
                              x-text="detail?.clocks.ack.seconds !== null ? fmtSeconds(detail.clocks.ack.seconds) : 'no disponible'"></span>
                    </div>
                    <div class="flex justify-between" x-show="detail?.ticket.origin_first_response_seconds !== null">
                        <span class="text-slate-500">Reportado por el origen</span>
                        <span class="font-medium text-slate-500"
                              x-text="fmtSeconds(detail?.ticket.origin_first_response_seconds)"></span>
                    </div>
                </div>

                {{-- El tiempo, en minutos. Entero o decimal. --}}
                <div>
                    <label class="block text-xs font-medium text-slate-600 mb-1">
                        Tiempo real del acuse <span class="text-rose-500">*</span>
                    </label>
                    <div class="flex items-center gap-2">
                        <input type="number" x-model.number="correctionForm.minutes"
                               min="0.1" step="0.1" placeholder="2"
                               class="flex-1 border border-slate-300 rounded-lg px-3 py-2 text-sm">
                        <span class="text-sm text-slate-500">minutos</span>
                    </div>
                    <p class="text-[11px] text-slate-400 mt-1">
                        Si fueron 2 minutos, escribe <strong>2</strong>. Si fueron 1 minuto y 30 segundos, <strong>1.5</strong>.
                    </p>
                    <p class="text-[11px] mt-1" x-show="correctionPreview()">
                        El acuse quedará en <strong x-text="correctionPreview()"></strong>.
                    </p>
                </div>

                {{-- Motivo obligatorio --}}
                <div>
                    <label class="block text-xs font-medium text-slate-600 mb-1">
                        Motivo de la corrección <span class="text-rose-500">*</span>
                    </label>
                    <textarea x-model="correctionForm.note" rows="3"
                              placeholder="Ej: el ticket tomó como inicio una mención anterior; la solicitud real salió a las 14:32 y se respondió a las 14:34."
                              class="w-full border border-slate-300 rounded-lg px-3 py-2 text-sm"></textarea>
                    <p class="text-[11px] text-slate-400 mt-1"
                       x-show="correctionForm.note.length > 0 && correctionForm.note.length < 5">
                        Mínimo 5 caracteres.
                    </p>
                </div>

                {{-- Push al origen --}}
                <label class="flex items-start gap-2 cursor-pointer">
                    <input type="checkbox" x-model="correctionForm.push_to_origin" class="rounded mt-0.5">
                    <span class="text-xs text-slate-600">
                        Replicar al sistema de tickets
                        <span class="block text-slate-400">
                            Corrige también el "tiempo de primera respuesta" del panel del 8080.
                            Si el servicio no responde, la corrección se guarda igual y se reintenta.
                        </span>
                    </span>
                </label>

                <div x-show="correctionError" class="p-2.5 rounded-lg bg-rose-50 border border-rose-200">
                    <p class="text-xs text-rose-700" x-text="correctionError"></p>
                </div>
            </div>

            <div class="px-5 py-3 border-t border-slate-200 flex justify-end gap-2">
                <button @click="correctionOpen = false"
                        class="px-3 py-1.5 rounded-lg border border-slate-300 text-sm text-slate-700 hover:bg-slate-50">
                    Cancelar
                </button>
                <button @click="saveCorrection()"
                        :disabled="savingCorrection || !correctionForm.minutes || correctionForm.note.length < 5"
                        class="px-3 py-1.5 rounded-lg bg-brand-600 text-white text-sm font-medium hover:bg-brand-700 disabled:opacity-50">
                    <i class="fas" :class="savingCorrection ? 'fa-circle-notch fa-spin' : 'fa-check'"></i>
                    <span>Guardar corrección</span>
                </button>
            </div>
        </div>
    </div>
    @endif

    {{-- Toast ─────────────────────────────────────────────────── --}}
    <div x-cloak x-show="toast" x-transition
         :class="toast?.type === 'error' ? 'bg-rose-600' : 'bg-emerald-600'"
         class="fixed top-4 right-4 z-[60] px-4 py-3 rounded-xl text-white shadow-lg text-sm font-medium max-w-sm">
        <span x-text="toast?.msg"></span>
    </div>
</div>

<script>
function soporteManager() {
    return {
        tab: 'tablero',
        username: @js($username),
        isAdmin: document.querySelector('[data-admin]')?.dataset.admin === '1',

        range: { from: '', to: '' },
        // Preset activo del tablero. '3m' es el default del servidor; acá se
        // declara para que los botones pinten el seleccionado desde el primer
        // render (antes de la respuesta del servidor).
        activePreset: '3m',
        periodPresets: [
            { key: '1m',  label: 'Último mes',      months: 1,  hint: 'Desde el día 1 de este mes' },
            { key: '3m',  label: 'Últimos 3 meses', months: 3,  hint: 'Desde el día 1 del mes de hace 3' },
            { key: '6m',  label: 'Últimos 6 meses', months: 6,  hint: 'Desde el día 1 del mes de hace 6' },
            { key: '12m', label: 'Último año',      months: 12, hint: 'Desde el día 1 del mes de hace 12' },
            { key: 'all', label: 'Todo el registro', months: null, hint: 'Desde el primer ticket registrado' },
        ],
        syncState: @js($syncState),
        syncRunning: false,
        recomputeRunning: false,

        loading: { dashboard: true, tickets: false, control: false, sync: false, reports: false },
        dashboard: null,
        tickets: null,
        control: null,
        syncInfo: null,
        reports: null,
        filterOptions: { states: [], clients: [], chats: [], channels: [] },

        filters: {
            q: '', state: '', client: '', requirement_type: '', kind: '',
            medium: '', chat_id: '', only_linked: false,
        },

        // Orden del listado de tickets. Se manda al SERVIDOR porque la lista
        // está paginada: ordenar en el navegador sólo reordenaría la página
        // visible y las filas se repetirían o faltarían al cambiar de página.
        // El default reproduce el comportamiento previo (fecha descendente).
        sortKey: 'fecha',
        sortDir: 'desc',

        detailOpen: false,
        detail: null,
        toast: null,

        // Correccion manual del tiempo (solo admin)
        correctionOpen: false,
        savingCorrection: false,
        correctionError: '',
        correctionForm: { minutes: null, note: '', push_to_origin: true },

        async init() {
            await this.loadFilters();
            await this.loadDashboard();
        },

        // ── Helpers de presentación ────────────────────────────────
        fmtSeconds(s) {
            if (s === null || s === undefined) return '—';
            s = Number(s);
            if (s < 60) return s + ' s';
            if (s < 3600) return Math.round(s / 60) + ' min';
            if (s < 86400) return (s / 3600).toFixed(1) + ' h';
            return (s / 86400).toFixed(1) + ' d';
        },
        fmtDate(d) {
            if (!d) return '—';
            const [y, m, day] = String(d).slice(0, 10).split('-');
            return `${day}/${m}/${y}`;
        },
        fmtDateTime(d) {
            if (!d) return '—';
            try {
                return new Date(d).toLocaleString('es-CO', {
                    day: '2-digit', month: 'short', year: 'numeric',
                    hour: '2-digit', minute: '2-digit',
                });
            } catch { return d; }
        },
        stateColor(state) {
            const s = (this.filterOptions.states || []).find(x => x.value === state);
            return s?.color || '#94a3b8';
        },
        freshnessLabel() {
            if (!this.syncState.last_ok_at) return 'Sin sincronizar';
            const diff = Math.floor((Date.now() - new Date(this.syncState.last_ok_at)) / 60000);
            if (diff < 1) return 'Actualizado ahora';
            if (diff < 60) return `Actualizado hace ${diff} min`;
            const h = Math.floor(diff / 60);
            if (h < 24) return `Actualizado hace ${h} h`;
            return `Actualizado hace ${Math.floor(h / 24)} d`;
        },

        showToast(msg, type = 'success') {
            this.toast = { msg, type };
            setTimeout(() => { this.toast = null; }, 4000);
        },

        async get(url) {
            const res = await apiFetch(url, {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' },
            });

            if (res.status === 403) {
                throw new Error('No tienes acceso a esos datos.');
            }
            if (!res.ok) {
                const body = await res.json().catch(() => ({}));
                throw new Error(body.error || ('Error ' + res.status));
            }
            return res.json();
        },

        // ── Cargas ─────────────────────────────────────────────────
        async loadFilters() {
            try {
                this.filterOptions = await this.get('/soporte/filtros');
            } catch (e) {
                this.showToast(e.message, 'error');
            }
        },

        async loadDashboard() {
            this.loading.dashboard = true;
            try {
                const qs = new URLSearchParams();

                // Prioridad: rango explícito > preset. Si el operador tocó las
                // fechas a mano, mandan las fechas.
                if (this.range.from || this.range.to) {
                    if (this.range.from) qs.set('from', this.range.from);
                    if (this.range.to) qs.set('to', this.range.to);
                } else if (this.activePreset) {
                    qs.set('preset', this.activePreset);
                }

                // Segmentacion por cliente (admin). El cliente comun no lo ve
                // y el backend le fuerza el suyo.
                if (this.isAdmin && this.filters.client) qs.set('client', this.filters.client);

                this.dashboard = await this.get('/soporte/tablero?' + qs.toString());
                if (this.dashboard.sync) this.syncState = this.dashboard.sync;

                // El servidor es la verdad sobre el preset efectivo (pudo
                // ajustarlo a la cobertura): se sincroniza el estado local.
                if (this.dashboard.period?.preset) {
                    this.activePreset = this.dashboard.period.preset;
                }
                this.markUnavailablePresets();
            } catch (e) {
                this.showToast(e.message, 'error');
            } finally {
                this.loading.dashboard = false;
            }
        },

        /**
         * Cambia el segmento de cliente (solo admin).
         *
         * Recarga el tablero y, si ya se abrieron, también los reportes y la
         * bandeja: el operador elige un cliente UNA vez y todas las pestañas
         * quedan alineadas. Antes había que cambiarlo en cada una.
         */
        onClientChange() {
            this.loadDashboard();
            if (this.reports !== null) this.loadReports();
            // La bandeja se recarga solo si ya se habia abierto: evita pagar
            // una consulta que el operador no pidio.
            if (this.tickets !== null) this.loadTickets(1);
        },

        /**
         * Etiqueta legible del cliente activo, para el "testigo" y los títulos.
         */
        clientLabel() {
            if (!this.filters.client) return null;
            const c = (this.filterOptions.clients || []).find(x => x.code === this.filters.client);
            return c ? c.name : this.filters.client;
        },

        /**
         * Aplica un preset de corte. Limpia las fechas manuales para que el
         * preset mande.
         */
        applyPreset(key) {
            this.activePreset = key;
            this.range.from = '';
            this.range.to = '';
            this.loadDashboard();
            // Los reportes hablan del mismo período que el tablero.
            if (this.reports !== null) this.loadReports();
            // Y la bandeja de tickets también.
            if (this.tickets !== null) this.loadTickets(1);
        },

        /**
         * Aplica un rango manual. Limpia el preset para que las fechas manden.
         */
        applyCustomRange() {
            if (!this.range.from && !this.range.to) {
                this.showToast('Elige al menos una fecha.', 'error');
                return;
            }
            this.activePreset = null;
            this.loadDashboard();
            if (this.reports !== null) this.loadReports();
            if (this.tickets !== null) this.loadTickets(1);
        },

        /**
         * Marca los presets que piden más historia de la que existe.
         *
         * No los deshabilita: al hacer clic, el servidor devuelve el rango
         * ajustado y el aviso "se ajustó al inicio del registro". Deshabilitar
         * el botón confundiría más que informar.
         */
        markUnavailablePresets() {
            const monthsAvailable = this.dashboard?.period?.coverage?.months_available ?? 0;
            this.periodPresets = this.periodPresets.map(p => ({
                ...p,
                disabled: p.months !== null && monthsAvailable > 0 && p.months > monthsAvailable,
            }));
        },

        /**
         * Cambia el orden del listado.
         *
         * Mismo campo: alterna ascendente/descendente.
         * Campo distinto: empieza en ascendente (excepto fecha, que es más
         * útil con lo reciente primero).
         */
        toggleSort(key) {
            if (this.sortKey === key) {
                this.sortDir = this.sortDir === 'asc' ? 'desc' : 'asc';
            } else {
                this.sortKey = key;
                this.sortDir = key === 'fecha' ? 'desc' : 'asc';
            }

            // Vuelve a la página 1: la fila que estabas viendo en la página 4
            // ya no está en el mismo lugar después de reordenar.
            this.loadTickets(1);
        },

        sortIcon(key) {
            if (this.sortKey !== key) return 'fa-sort text-slate-300';
            return this.sortDir === 'asc' ? 'fa-sort-up' : 'fa-sort-down';
        },

        async loadTickets(page = 1) {
            this.loading.tickets = true;
            try {
                const qs = new URLSearchParams({ page: page || 1 });
                for (const [k, v] of Object.entries(this.filters)) {
                    if (v !== '' && v !== false && v !== null) qs.set(k, v === true ? 1 : v);
                }

                // Mismo corte que el tablero y los reportes: fechas manuales
                // > preset. La bandeja quedaba afuera del corte compartido.
                if (this.range.from || this.range.to) {
                    if (this.range.from) qs.set('from', this.range.from);
                    if (this.range.to) qs.set('to', this.range.to);
                } else if (this.activePreset) {
                    qs.set('preset', this.activePreset);
                }

                // Orden: viaja al servidor, que lo aplica a TODO el conjunto
                // antes de paginar.
                qs.set('sort', this.sortKey);
                qs.set('dir', this.sortDir);

                this.tickets = await this.get('/soporte/tickets?' + qs.toString());

                // El servidor es la verdad sobre el corte efectivo (pudo
                // ajustarlo a la cobertura): se refleja en el estado local
                // para que los tres botones pinten lo que se está viendo.
                if (this.tickets.meta?.period?.preset) {
                    this.activePreset = this.tickets.meta.period.preset;
                    this.markUnavailablePresets();
                }
            } catch (e) {
                this.showToast(e.message, 'error');
            } finally {
                this.loading.tickets = false;
            }
        },

        async openTicket(id) {
            this.detailOpen = true;
            this.detail = null;
            try {
                this.detail = await this.get('/soporte/tickets/' + id);
            } catch (e) {
                this.showToast(e.message, 'error');
                this.detailOpen = false;
            }
        },

        // ── Corrección del tiempo (admin) ─────────────────────────
        openCorrection() {
            const ack = this.detail?.clocks?.ack;
            this.correctionForm = {
                // Pre-cargar el valor actual en minutos, para ajustarlo en vez
                // de escribirlo desde cero.
                minutes: ack?.seconds != null ? Math.round(ack.seconds / 6) / 10 : null,
                note: '',
                push_to_origin: true,
            };
            this.correctionError = '';
            this.correctionOpen = true;
        },

        /**
         * Vista previa del instante del acuse, para que el operador confirme
         * antes de guardar. No calcula nada que el servidor no vaya a repetir:
         * es solo confirmación visual.
         */
        correctionPreview() {
            const m = Number(this.correctionForm.minutes);
            if (!m || !this.detail?.ticket?.fecha) return null;
            try {
                const base = new Date(this.detail.ticket.fecha);
                const at = new Date(base.getTime() + m * 60000);
                return at.toLocaleString('es-CO', {
                    day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit',
                });
            } catch { return null; }
        },

        async saveCorrection() {
            if (this.savingCorrection) return;
            this.savingCorrection = true;
            this.correctionError = '';

            try {
                const res = await apiFetch('/soporte/tickets/' + this.detail.ticket.id + '/correccion', {
                    method: 'PATCH',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                    },
                    body: JSON.stringify({
                        ack_minutes: Number(this.correctionForm.minutes),
                        note: this.correctionForm.note,
                        push_to_origin: this.correctionForm.push_to_origin,
                    }),
                });

                const data = await res.json();

                if (!res.ok) {
                    this.correctionError = data.error || data.message || 'No se pudo guardar la corrección.';
                    return;
                }

                this.correctionOpen = false;
                this.showToast(data.message || 'Corrección guardada.');

                // Recargar el detalle para que el reloj y el badge reflejen el
                // valor nuevo (no se parchea el objeto local: el servidor es la
                // verdad, y el ack_at recalculado puede diferir del preview).
                await this.openTicket(this.detail.ticket.id);

                // El tablero y los reportes usan el acuse: refrescarlos.
                if (this.dashboard) this.loadDashboard();
                if (this.reports !== null) this.loadReports();
            } catch (e) {
                this.correctionError = e.message || 'Error de red.';
            } finally {
                this.savingCorrection = false;
            }
        },

        async clearCorrection() {
            if (!confirm('¿Quitar la corrección y volver al valor calculado por el sistema?')) return;

            try {
                const res = await apiFetch('/soporte/tickets/' + this.detail.ticket.id + '/correccion', {
                    method: 'DELETE',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                    },
                });

                if (!res.ok) throw new Error('No se pudo quitar la corrección.');

                this.showToast('Corrección eliminada.');
                await this.openTicket(this.detail.ticket.id);
                if (this.dashboard) this.loadDashboard();
            } catch (e) {
                this.showToast(e.message, 'error');
            }
        },

        async loadReports() {
            this.loading.reports = true;
            try {
                const qs = new URLSearchParams();

                // Mismo criterio que el tablero: fechas manuales > preset.
                if (this.range.from || this.range.to) {
                    if (this.range.from) qs.set('from', this.range.from);
                    if (this.range.to) qs.set('to', this.range.to);
                } else if (this.activePreset) {
                    qs.set('preset', this.activePreset);
                }

                if (this.filters.client) qs.set('client', this.filters.client);

                const data = await this.get('/soporte/reportes?' + qs.toString());
                this.reports = data;

                // Totales de efectividad del backend: filtro de soporte del
                // origen (coincide con /api/v1/metrics/effectiveness).
                if (!data.totals) {
                    const base = data.series.reduce((a, m) => a + (m.support_total ?? m.base), 0);
                    const entregados = data.series.reduce((a, m) => a + (m.support_entregados ?? m.entregados), 0);
                    data.totals = { base, entregados };
                }
                this.reports.totals = data.totals;
            } catch (e) {
                this.showToast(e.message, 'error');
            } finally {
                this.loading.reports = false;
            }
        },

        effectivenessPct() {
            if (!this.reports?.totals?.base) return '—';
            return (this.reports.totals.entregados * 100 / this.reports.totals.base).toFixed(1) + '%';
        },

        async loadControl() {
            this.loading.control = true;
            try {
                const qs = new URLSearchParams();
                if (this.range.from) qs.set('from', this.range.from);
                if (this.range.to) qs.set('to', this.range.to);
                this.control = await this.get('/soporte/control?' + qs.toString());
            } catch (e) {
                this.showToast(e.message, 'error');
            } finally {
                this.loading.control = false;
            }
        },

        async loadSyncStatus() {
            this.loading.sync = true;
            try {
                this.syncInfo = await this.get('/soporte/sync-status');
                if (this.syncInfo.state) this.syncState = this.syncInfo.state;
            } catch (e) {
                this.showToast(e.message, 'error');
            } finally {
                this.loading.sync = false;
            }
        },

        async triggerSync() {
            this.syncRunning = true;
            try {
                const res = await apiFetch('/admin/soporte/sincronizar', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                    },
                    body: JSON.stringify({ full: false }),
                });
                const data = await res.json();
                if (!res.ok) throw new Error(data.error || 'No se pudo lanzar el sync.');

                this.showToast('Sincronización lanzada.');
                this.pollSync(data.runId);
            } catch (e) {
                this.showToast(e.message, 'error');
                this.syncRunning = false;
            }
        },

        pollSync(runId, tries = 0) {
            if (tries > 60) { this.syncRunning = false; return; }
            setTimeout(async () => {
                try {
                    const data = await this.get('/admin/soporte/sincronizar/' + runId);
                    if (data.run?.status === 'running') {
                        this.pollSync(runId, tries + 1);
                        return;
                    }
                    this.syncRunning = false;
                    await this.loadSyncStatus();
                    this.showToast('Sincronización terminada.');
                } catch {
                    this.pollSync(runId, tries + 1);
                }
            }, 2000);
        },

        /**
         * Botón «Actualizar datos» del tablero (solo admin): lanza
         * soporte:sync (+ soporte:recompute-clocks) en el servidor y hace
         * polling hasta que termine. Al terminar recarga el tablero (y las
         * demás pestañas ya abiertas) para que la mediana de entrega se lea
         * con los relojes recién calculados.
         */
        async triggerRecompute() {
            this.recomputeRunning = true;
            try {
                const res = await apiFetch('/soporte/recompute', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                    },
                    body: JSON.stringify({ full: false }),
                });
                const data = await res.json();
                if (!res.ok) throw new Error(data.error || 'No se pudo lanzar el recálculo.');

                this.showToast('Recálculo lanzado. Actualizando datos en el servidor…');
                this.pollRecompute(data.runId);
            } catch (e) {
                this.showToast(e.message, 'error');
                this.recomputeRunning = false;
            }
        },

        pollRecompute(runId, tries = 0) {
            if (tries > 90) {
                this.recomputeRunning = false;
                this.showToast('El recálculo sigue en curso. Recarga el tablero en unos minutos.', 'error');
                return;
            }
            setTimeout(async () => {
                try {
                    const data = await this.get('/soporte/recompute/' + runId);
                    if (data.run?.status === 'running') {
                        this.pollRecompute(runId, tries + 1);
                        return;
                    }

                    this.recomputeRunning = false;

                    if (data.run?.status === 'error') {
                        this.showToast('El recálculo terminó con error. Revisa soporte-recompute.log.', 'error');
                        return;
                    }

                    // Recargar lo que ya está abierto: el tablero SIEMPRE;
                    // reportes, bandeja y sincronización sólo si el operador
                    // los abrió (mismo criterio que onClientChange).
                    await this.loadDashboard();
                    if (this.reports !== null) this.loadReports();
                    if (this.tickets !== null) this.loadTickets(1);
                    if (this.syncInfo !== null) this.loadSyncStatus();
                    this.showToast('Datos actualizados.');
                } catch {
                    this.pollRecompute(runId, tries + 1);
                }
            }, 2000);
        },
    };
}
</script>
@endsection
