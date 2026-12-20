{{--
  Guía interactiva del dashboard — change `guia-plataforma-interactiva`,
  narración por paso en `guia-plataforma-narracion`.

  Recibe $guia: ['modulos' => [...], 'autoplay_ms' => int, 'autoplay_default' => bool,
                  'cola_ms' => int, 'fallback_ms' => int, 'narracion_autoplay' => bool].
  Reglas:
    1. Renderiza siempre que haya módulos disponibles; el filtro por capacidades ya viene del service.
    2. Nunca muestra módulos que el usuario no tiene (la fuente es GuiaPlataformaService).
    3. Selector estable para tours: data-dashboard-partial="guia-plataforma".
    4. «Abrir guía» muestra primero un panel con TODOS los módulos; desde ahí se elige uno
       o se hace el recorrido completo, módulo por módulo, hasta cerrar al finalizar.
    5. Narración: cada paso puede traer `audio` (mp3 pregrabado con ElevenLabs, generado por
       `php scripts/guia-narracion-generar.php`). El elemento <audio> es persistente y lo maneja
       el reproductor: NO se usa síntesis del navegador y el guion no viaja en el payload.
       Sin audio en el paso, el reproductor se comporta como antes (lectura + capturas).
    6. El ritmo lo manda la narración: en modo automático el punto avanza al terminar el audio
       más una cola; un paso sin audio (o silenciado) cae al temporizador. El avance manual
       por defecto sigue intacto.
--}}
@php
    $guia = $guia ?? ['modulos' => [], 'autoplay_ms' => 16000, 'autoplay_default' => false];
    $hayNarracion = false;
    foreach (($guia['modulos'] ?? []) as $m) {
        foreach (($m['steps'] ?? []) as $s) {
            if (!empty($s['audio'])) { $hayNarracion = true; break 2; }
        }
    }
@endphp

@if(count($guia['modulos']) > 0)
<div class="mb-6" data-dashboard-partial="guia-plataforma"
     x-data="guiaPlataforma(JSON.parse(document.getElementById('guia-plataforma-data').textContent))"
     x-init="$nextTick(() => atarAudio($refs.narracion))">
    <script type="application/json" id="guia-plataforma-data">@json($guia)</script>

    <section class="relative overflow-hidden rounded-2xl bg-gradient-to-r from-brand-800 via-brand-600 to-indigo-600 shadow-lg text-white">
        <div class="pointer-events-none absolute -right-16 -top-24 w-72 h-72 rounded-full bg-white/10"></div>
        <div class="pointer-events-none absolute right-24 -bottom-28 w-56 h-56 rounded-full bg-white/10"></div>

        <div class="relative grid grid-cols-1 lg:grid-cols-5 gap-5 p-6">
            <div class="lg:col-span-3">
                <div class="inline-flex items-center gap-2 rounded-full bg-white/15 px-3 py-1 text-[11px] font-semibold uppercase tracking-wider">
                    <i class="fas fa-sparkles"></i>
                    Guía interactiva · hecha para tu perfil
                </div>
                <h2 class="mt-3 text-2xl sm:text-3xl font-bold leading-tight">Aprende a manejar Tcloud en minutos</h2>
                <p class="mt-2 text-sm text-indigo-100 max-w-2xl">
                    Pulsa «Abrir guía»: verás todos tus módulos disponibles y eliges cuál quieres aprender.
                    También puedes recorrerlos todos desde el inicio, uno por uno.
                </p>

                <div class="mt-4 flex flex-wrap items-center gap-2 text-xs">
                    <span class="inline-flex items-center gap-1.5 rounded-lg bg-white/15 px-2.5 py-1">
                        <i class="fas fa-th-large"></i>
                        <span x-text="modulos.length"></span> módulos
                    </span>
                    <span class="inline-flex items-center gap-1.5 rounded-lg bg-white/15 px-2.5 py-1">
                        <i class="fas fa-images"></i> Capturas reales
                    </span>
                    <span class="inline-flex items-center gap-1.5 rounded-lg bg-white/15 px-2.5 py-1">
                        <i class="fas fa-closed-captioning"></i> Paso a paso
                    </span>
                    @if($hayNarracion)
                    <span class="inline-flex items-center gap-1.5 rounded-lg bg-white/15 px-2.5 py-1">
                        <i class="fas fa-volume-high"></i> Narrado por voz
                    </span>
                    @endif
                </div>

                <div class="mt-5 flex flex-wrap items-center gap-3">
                    <button @click="abrir()"
                            class="inline-flex items-center gap-2 rounded-xl bg-white text-brand-700 hover:bg-indigo-50 px-5 py-3 text-sm font-semibold shadow-md transition-colors">
                        <i class="fas fa-play-circle text-lg"></i>
                        Abrir guía
                    </button>
                    <button @click="iniciarCompleto()"
                            class="inline-flex items-center gap-2 rounded-xl border border-white/40 bg-white/10 hover:bg-white/20 px-4 py-3 text-sm font-medium transition-colors">
                        <i class="fas fa-list-ol"></i>
                        Ver desde el inicio
                    </button>
                </div>
            </div>

            <div class="lg:col-span-2 rounded-xl bg-white/10 border border-white/20 p-4" data-guia-preview>
                <p class="text-[11px] uppercase tracking-wider font-semibold text-indigo-100 mb-3">
                    Lo que aprenderás · <span x-text="modulos.length"></span> módulos
                </p>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 max-h-[230px] overflow-y-auto pr-1">
                    <template x-for="m in modulos" :key="m.id">
                        <div class="flex items-center gap-2.5 rounded-lg bg-white/10 px-3 py-2">
                            <i class="fas text-sm shrink-0" :class="m.icon" :style="`color:${m.color}`"></i>
                            <span class="text-xs font-medium truncate" x-text="m.title"></span>
                            <span class="ml-auto shrink-0 text-[10px] text-indigo-100" x-text="m.steps.length + ' pasos'"></span>
                        </div>
                    </template>
                </div>
                <p class="mt-3 text-[11px] text-indigo-100">
                    Aquí están todos. «Abrir guía» para elegir uno o «Ver desde el inicio» para recorrerlos todos. Cada punto espera tu «Siguiente punto»; <kbd class="rounded bg-white/20 px-1">Esc</kbd> sale.
                </p>
            </div>
        </div>
    </section>

    <div x-show="abierto"
         x-cloak
         class="fixed inset-0 z-[10001] flex items-center justify-center bg-slate-950/75 backdrop-blur-sm p-3 sm:p-6"
         role="dialog" aria-modal="true" aria-label="Guía interactiva de la plataforma"
         x-transition:enter="transition ease-out duration-200" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100">

        {{-- Panel de elección de módulos --}}
        <div x-show="chooser" class="w-full max-w-5xl max-h-[94vh] overflow-y-auto rounded-2xl bg-white shadow-2xl p-6" x-cloak>
            <div class="flex items-start gap-3 border-b border-slate-200 pb-4 mb-5">
                <div class="w-11 h-11 rounded-xl bg-brand-100 flex items-center justify-center">
                    <i class="fas fa-th-large text-brand-600 text-lg"></i>
                </div>
                <div>
                    <h3 class="text-xl font-semibold text-slate-800">¿Qué quieres aprender?</h3>
                    <p class="text-sm text-slate-500">Elige un módulo o recorre todos desde el inicio. Solo ves lo que tu usuario tiene habilitado.</p>
                </div>
                <button @click="cerrar()" class="ml-auto w-9 h-9 rounded-lg hover:bg-slate-100 text-slate-500" title="Cerrar (Esc)">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <button @click="iniciarCompleto()"
                    class="mb-5 w-full flex items-center gap-4 rounded-xl bg-gradient-to-r from-brand-700 to-indigo-600 text-white p-5 text-left hover:from-brand-800 hover:to-indigo-700 transition-colors">
                <div class="w-12 h-12 rounded-xl bg-white/20 flex items-center justify-center shrink-0">
                    <i class="fas fa-route text-xl"></i>
                </div>
                <div class="min-w-0">
                    <p class="font-semibold text-base">Ver desde el inicio</p>
                    <p class="text-xs text-indigo-100">Recorre los <span x-text="modulos.length"></span> módulos uno a uno. Al terminar se cierra la ventana.</p>
                </div>
                <i class="fas fa-arrow-right ml-auto"></i>
            </button>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                <template x-for="m in modulos" :key="m.id">
                    <button @click="iniciar(m.id, false)"
                            class="group flex items-start gap-3 rounded-xl border border-slate-200 bg-white hover:border-brand-300 hover:shadow-md p-4 text-left transition-all">
                        <div class="w-10 h-10 rounded-lg flex items-center justify-center shrink-0"
                             :style="`background:${m.color}1a`">
                            <i class="fas text-lg" :class="m.icon" :style="`color:${m.color}`"></i>
                        </div>
                        <div class="min-w-0">
                            <p class="font-semibold text-sm text-slate-800" x-text="m.title"></p>
                            <p class="text-xs text-slate-500 mt-0.5 line-clamp-2" x-text="m.summary"></p>
                            <p class="text-[11px] text-brand-600 font-medium mt-2">
                                <span x-text="m.steps.length"></span> pasos · <i class="fas fa-play"></i> Ver módulo
                            </p>
                        </div>
                    </button>
                </template>
            </div>
        </div>

        {{-- Reproductor de un módulo --}}
        <div x-show="!chooser" class="w-full max-w-6xl max-h-[94vh] overflow-hidden rounded-2xl bg-white shadow-2xl flex flex-col" x-cloak>
            <div class="flex items-center gap-3 border-b border-slate-200 px-5 py-4">
                <div class="w-10 h-10 rounded-xl flex items-center justify-center" :style="`background:${modulo ? modulo.color + '1a' : '#eef2ff'}`">
                    <i class="fas text-lg" :class="modulo ? modulo.icon : 'fa-circle-info'" :style="`color:${modulo ? modulo.color : '#4654a8'}`"></i>
                </div>
                <div class="min-w-0">
                    <h3 class="font-semibold text-slate-800 truncate" x-text="modulo ? modulo.title : ''"></h3>
                    <p class="text-xs text-slate-500 truncate" x-text="modulo ? modulo.summary : ''"></p>
                </div>
                <span class="ml-auto shrink-0 rounded-full bg-brand-50 text-brand-700 px-3 py-1 text-xs font-medium"
                      x-text="'Paso ' + (indice + 1) + ' de ' + total"></span>
                <button @click="volver()" class="shrink-0 rounded-lg border border-slate-200 px-3 py-2 text-xs text-slate-600 hover:bg-slate-50" title="Volver a la lista de módulos">
                    <i class="fas fa-th-large mr-1"></i> Módulos
                </button>
                <button @click="cerrar()" class="shrink-0 w-9 h-9 rounded-lg hover:bg-slate-100 text-slate-500" title="Cerrar guía (Esc)">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-0 flex-1 min-h-0 overflow-y-auto">
                <div class="lg:col-span-2 p-5 border-r border-slate-100">
                    <h4 class="text-lg font-semibold text-slate-800" x-text="paso ? paso.title : ''"></h4>
                    <p class="mt-2 text-sm leading-relaxed text-slate-600" x-text="paso ? paso.text : ''"></p>

                    <div class="mt-4 relative rounded-xl overflow-hidden border border-slate-200 bg-slate-50">
                        <template x-if="paso && paso.image">
                            <img :src="paso.image" :alt="paso ? paso.title : 'Captura de la guía'" class="w-full h-auto object-top block">
                        </template>
                        <div x-show="paso && paso.highlight" x-cloak
                             class="absolute rounded-lg border-4 border-amber-400 pointer-events-none shadow-[0_0_0_9999px_rgba(15,23,42,0.18)]"
                             :style="highlightStyle">
                            <span class="absolute left-0 whitespace-nowrap rounded-md bg-amber-400 text-slate-900 text-[10px] font-bold px-1.5 py-0.5 shadow"
                                  :class="paso && paso.highlight && (paso.highlight.y + paso.highlight.h > 78) ? 'bottom-full mb-1' : 'top-full mt-1'"
                                  x-text="paso && paso.highlight ? paso.highlight.label : ''"></span>
                        </div>
                        <div class="absolute inset-x-0 bottom-0 bg-slate-950/85 text-white text-xs sm:text-sm px-4 py-3"
                             x-show="paso && paso.caption" x-transition:enter="transition duration-300"
                             x-text="paso ? paso.caption : ''"></div>
                    </div>

                    {{-- Narración del punto. Elemento persistente: el reproductor le ata
                         ended/error/playing una sola vez y cambia el src al moverse de paso.
                         Solo se muestra cuando el mp3 existe en disco (el service resuelve
                         `audio` a null mientras la generación esté pendiente). --}}
                    <div x-show="paso && paso.audio" x-cloak class="mt-4 rounded-xl border border-brand-200 bg-brand-50/60 p-3">
                        <div class="flex items-center gap-2 mb-2">
                            <i class="fas fa-volume-high text-brand-600 text-xs"></i>
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-brand-700">Narración de este punto</p>
                            <span class="ml-auto text-[11px] text-slate-500" x-text="etiquetaAudio"></span>
                        </div>
                        <audio x-ref="narracion" data-guia-narracion controls preload="metadata"
                               class="w-full" style="height:36px"
                               @click.stop></audio>
                        <div class="mt-2 flex flex-wrap items-center gap-2">
                            <button @click="repetirNarracion()"
                                    class="rounded-lg border border-brand-200 bg-white px-2.5 py-1.5 text-xs text-brand-700 hover:bg-brand-100">
                                <i class="fas fa-rotate-left mr-1"></i> Repetir narración
                            </button>
                            <button @click="toggleSilencio()"
                                    class="rounded-lg border px-2.5 py-1.5 text-xs"
                                    :class="silenciado ? 'border-amber-300 bg-amber-50 text-amber-700' : 'border-brand-200 bg-white text-brand-700 hover:bg-brand-100'"
                                    title="Apaga la voz y deja el punto avanzando por temporizador (tecla m)">
                                <i class="fas mr-1" :class="silenciado ? 'fa-volume-xmark' : 'fa-volume-low'"></i>
                                <span x-text="silenciado ? 'Voz apagada' : 'Silenciar'"></span>
                            </button>
                            <p class="text-[11px] text-slate-500">
                                <i class="fas fa-info-circle mr-1"></i>
                                Puedes leer mientras escuchas: el punto no cambia hasta que tú lo digas
                                <span x-show="reproduciendo">o hasta que la narración termine</span>.
                            </p>
                        </div>
                    </div>

                    <template x-if="paso && paso.link">
                        <a :href="paso.link"
                           class="mt-3 inline-flex items-center gap-2 rounded-lg bg-brand-600 hover:bg-brand-700 text-white px-4 py-2 text-sm font-medium">
                            <i class="fas fa-external-link-alt"></i>
                            Probar este ejemplo
                        </a>
                    </template>
                </div>

                <div class="bg-slate-50 p-4">
                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500 mb-3">Contenido del módulo</p>
                    <div class="space-y-1.5">
                        <template x-for="(m, i) in (modulo ? modulo.steps : [])" :key="i">
                            <button @click="irA(i)"
                                    class="w-full flex items-start gap-2.5 rounded-lg px-3 py-2.5 text-left text-sm transition-colors"
                                    :class="i === indice ? 'bg-white shadow-sm border border-brand-200 text-brand-700 font-medium' : 'hover:bg-white/80 text-slate-600'">
                                <span class="shrink-0 w-5 h-5 rounded-full flex items-center justify-center text-[10px]"
                                      :class="i === indice ? 'bg-brand-600 text-white' : 'bg-slate-200 text-slate-600'"
                                      x-text="i + 1"></span>
                                <span x-text="m.title"></span>
                            </button>
                        </template>
                    </div>
                    <p x-show="recorridoCompleto" x-cloak class="mt-4 rounded-lg bg-indigo-50 text-indigo-700 text-xs p-3">
                        <i class="fas fa-route mr-1"></i> Recorrido completo: al terminar este módulo pasas al siguiente automáticamente.
                    </p>
                </div>
            </div>

            <div class="border-t border-slate-200 px-5 py-3">
                <div class="h-1.5 w-full rounded-full bg-slate-200 overflow-hidden mb-2">
                    <div class="h-full rounded-full bg-brand-600 transition-all duration-300" :style="`width:${progreso}%`"></div>
                </div>
                <p class="text-[11px] text-slate-500 mb-2">
                    <span x-text="tieneNarracion && !silenciado
                        ? 'Cada punto se narra. Vas al siguiente cuando lo decidas; en modo automático avanza al terminar la narración.'
                        : 'Vas al siguiente punto cuando lo decidas. Los puntos sin narración avanzan por temporizador en modo automático.'"></span>
                </p>
                <div class="flex flex-wrap items-center gap-2">
                    <button @click="anterior()"
                            class="rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-600 hover:bg-slate-50 disabled:opacity-40">
                        <i class="fas fa-arrow-left mr-1"></i> Anterior
                    </button>
                    <button @click="togglePlay()"
                            class="rounded-lg border border-slate-200 px-3 py-2 text-sm text-slate-600 hover:bg-slate-50">
                        <i class="fas mr-1" :class="reproduciendo ? 'fa-pause' : 'fa-play'"></i>
                        <span x-text="reproduciendo ? 'Pausar' : 'Reproducir'"></span>
                    </button>
                    <button @click="togglePlay()"
                            class="rounded-lg border px-3 py-2 text-sm"
                            :class="reproduciendo ? 'border-brand-300 bg-brand-50 text-brand-700' : 'border-slate-200 text-slate-600 hover:bg-slate-50'"
                            title="El ritmo lo marca la narración del punto; sin narración, 16 segundos">
                        <i class="fas fa-forward mr-1"></i>
                        <span x-text="etiquetaAuto"></span>
                    </button>
                    <button @click="abrirModulo()"
                            class="rounded-lg border border-brand-200 bg-brand-50 px-3 py-2 text-sm text-brand-700 hover:bg-brand-100">
                        <i class="fas fa-external-link-alt mr-1"></i> Ir al módulo
                    </button>
                    <button @click="siguiente()"
                            class="ml-auto rounded-lg bg-brand-600 hover:bg-brand-700 text-white px-4 py-2 text-sm font-medium">
                        <span x-text="etiquetaSiguiente"></span>
                        <i class="fas fa-arrow-right ml-1"></i>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>
@endif
