@extends('layouts.app')

@section('title', 'Catálogo de medios - Tcloud')

@section('content')
<div class="p-6" x-data="mediosAdmin()" x-init="init()">

    <div class="mb-6 flex items-center justify-between flex-wrap gap-3">
        <div>
            <h1 class="text-2xl font-bold text-slate-800">Catálogo de medios</h1>
            <p class="text-slate-500 mt-0.5">
                Fuentes de emisión de la plataforma: televisión, radio y prensa.
                <span class="text-slate-400" x-text="totalMedios + ' declarados'"></span>
            </p>
        </div>
    </div>

    <!-- Toast -->
    <div x-cloak x-show="toast" x-transition
         :class="toast?.type === 'success' ? 'bg-green-600' : 'bg-red-600'"
         class="fixed top-4 right-4 z-50 px-4 py-3 rounded-xl text-white shadow-lg text-sm font-medium">
        <span x-text="toast?.msg"></span>
    </div>

    <!-- Familias: el selector de tipo, como botones -->
    <div class="mb-6">
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <button type="button" @click="setKind('')"
                    class="text-left rounded-xl border px-4 py-3 transition-colors"
                    :class="kind === '' ? 'border-brand-500 bg-brand-50' : 'border-slate-200 bg-white hover:border-slate-300'">
                <div class="flex items-center gap-2">
                    <i class="fas fa-layer-group text-slate-400"></i>
                    <span class="font-semibold text-slate-800">Todas</span>
                </div>
                <p class="text-xs text-slate-500 mt-1">
                    <span x-text="totalMedios"></span> medios · <span x-text="roots.length"></span> raíces
                </p>
            </button>

            <template x-for="f in families" :key="f.kind">
                <button type="button" @click="setKind(f.kind)"
                        class="text-left rounded-xl border px-4 py-3 transition-colors"
                        :class="kind === f.kind ? 'border-brand-500 bg-brand-50' : 'border-slate-200 bg-white hover:border-slate-300'">
                    <div class="flex items-center gap-2">
                        <i class="fas" :class="f.kind === 'tv' ? 'fa-tv text-blue-500' : (f.kind === 'radio' ? 'fa-radio text-purple-500' : 'fa-newspaper text-amber-500')"></i>
                        <span class="font-semibold text-slate-800" x-text="f.label"></span>
                    </div>
                    <p class="text-xs text-slate-500 mt-1">
                        <span x-text="f.medios"></span> medios · <span x-text="f.raices"></span> raíces
                        <span x-show="f.pendientes > 0" class="text-amber-600 font-medium">
                            · <span x-text="f.pendientes"></span> pendientes
                        </span>
                    </p>
                </button>
            </template>
        </div>
    </div>

    <!-- Raíces por mapear: panel plegable, encogido por defecto -->
    <div class="mb-6">
        <button type="button" @click="raicesAbierto = !raicesAbierto"
                :aria-expanded="raicesAbierto ? 'true' : 'false'"
                class="w-full flex items-center gap-3 text-left px-1 py-1.5 rounded-lg hover:bg-slate-50 transition-colors">
            <i class="fas fa-chevron-down text-xs text-slate-400 transition-transform duration-200"
               :class="raicesAbierto ? 'rotate-180' : ''"></i>
            <h2 class="text-sm font-semibold text-slate-500 uppercase tracking-wider">Raíces por mapear</h2>
            <span class="text-xs text-slate-400"
                  x-text="visibleRoots.length + (visibleRoots.length === 1 ? ' raíz' : ' raíces') + (pendientesVisibles > 0 ? ' · ' + pendientesVisibles + ' pendientes' : ' · todo al día')"></span>
        </button>

        <div x-show="raicesAbierto" x-transition.opacity.duration.200ms class="pt-3">
            <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                <template x-for="r in visibleRoots" :key="r.clave">
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-4">
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="font-semibold text-slate-800 truncate" x-text="r.nombre"></p>
                            <p class="text-xs text-slate-400 truncate mt-0.5" :title="r.base_path" x-text="r.base_path"></p>
                        </div>
                        <span class="shrink-0 px-2 py-0.5 rounded-full text-xs font-semibold"
                              :class="r.pendientes > 0 ? 'bg-amber-100 text-amber-700' : 'bg-green-100 text-green-700'"
                              x-text="r.pendientes > 0 ? r.pendientes + ' pendientes' : 'al dia'"></span>
                    </div>

                    <div class="mt-2 flex items-center gap-2 flex-wrap">
                        <template x-for="t in r.tipos" :key="t">
                            <span class="px-2 py-0.5 rounded-full text-xs font-semibold"
                                  :class="t === 'tv' ? 'bg-blue-100 text-blue-700' : (t === 'radio' ? 'bg-purple-100 text-purple-700' : 'bg-amber-100 text-amber-700')"
                                  x-text="t.toUpperCase()"></span>
                        </template>
                        <span class="text-xs text-slate-500">
                            <span x-text="r.detectados"></span> medios detectados
                        </span>
                    </div>

                    <!-- Canales con material pero sin storage -->
                    <div x-show="r.huerfanos.length > 0" class="mt-3 rounded-lg bg-amber-50 border border-amber-200 px-3 py-2">
                        <p class="text-xs font-semibold text-amber-800">
                            <i class="fas fa-triangle-exclamation mr-1"></i>
                            <span x-text="r.huerfanos.length"></span> sin storage: no se pueden declarar
                        </p>
                        <ul class="mt-1 space-y-0.5">
                            <template x-for="h in r.huerfanos" :key="h.path">
                                <li class="text-xs text-amber-700 font-mono truncate" :title="h.path" x-text="h.nombre"></li>
                            </template>
                        </ul>
                        <p class="text-xs text-amber-700 mt-1">
                            Requieren un storage propio: dales de alta en <a href="/admin/storages" class="underline">Administración → Storages</a>.
                        </p>
                    </div>

                    <div class="mt-3 flex items-center justify-between">
                        <span class="text-xs text-slate-400" x-text="r.origen === 'contenedor' ? 'contenedor' : 'raíz derivada'"></span>
                        <button x-show="r.storage_id" @click="openDetect(r)"
                                :disabled="r.pendientes === 0"
                                class="px-3 py-1.5 bg-brand-600 hover:bg-brand-700 disabled:opacity-40 disabled:cursor-not-allowed text-white rounded-lg text-xs font-medium transition-colors">
                            Remapear
                        </button>
                        <button x-show="!r.storage_id" @click="declarePending(r)"
                                :disabled="r.pendientes === 0 || declaring"
                                class="px-3 py-1.5 bg-brand-600 hover:bg-brand-700 disabled:opacity-40 disabled:cursor-not-allowed text-white rounded-lg text-xs font-medium transition-colors">
                            <span x-text="declaring ? 'Declarando…' : 'Declarar pendientes'"></span>
                        </button>
                    </div>
                </div>
            </template>
            </div>

            <p x-show="visibleRoots.length === 0" class="text-sm text-slate-400">
                No hay raíces de esa familia.
            </p>
        </div>
    </div>

    <!-- Medios declarados -->
    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <!-- Barra superior: búsqueda, rango y navegación de páginas -->
        <div class="px-4 py-3 flex items-center justify-between flex-wrap gap-3 border-b border-slate-100">
            <div class="min-w-0">
                <h2 class="font-semibold text-slate-800">
                    Medios declarados
                    <span class="font-normal text-slate-400" x-show="kind" x-text="'— ' + (families.find(f => f.kind === kind)?.label ?? '')"></span>
                </h2>
                <p class="text-xs text-slate-500 mt-0.5" x-text="'Mostrando ' + rango.desde + '-' + rango.hasta + ' de ' + mediosOrdenados.length"></p>
            </div>

            <div class="flex items-center gap-2 flex-wrap">
                <div class="relative">
                    <i class="fas fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-xs"></i>
                    <input type="search" x-model="search" @input.debounce.400ms="reload()"
                           placeholder="Buscar medio, región o ruta…"
                           class="w-72 pl-9 pr-3 py-2 border border-slate-300 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                </div>

                <div class="flex items-center gap-1">
                    <button @click="pagina = Math.max(1, paginaActual - 1)" :disabled="paginaActual <= 1"
                            class="px-2 py-1 rounded-lg text-xs font-medium text-slate-600 hover:bg-slate-100 disabled:opacity-30 disabled:cursor-not-allowed">
                        <i class="fas fa-chevron-left"></i>
                    </button>
                    <template x-for="p in paginas" :key="'top' + p">
                        <button @click="pagina = p"
                                class="px-2.5 py-1 rounded-lg text-xs font-medium"
                                :class="p === paginaActual ? 'bg-brand-600 text-white' : 'text-slate-600 hover:bg-slate-100'"
                                x-text="p"></button>
                    </template>
                    <button @click="pagina = Math.min(totalPaginas, paginaActual + 1)" :disabled="paginaActual >= totalPaginas"
                            class="px-2 py-1 rounded-lg text-xs font-medium text-slate-600 hover:bg-slate-100 disabled:opacity-30 disabled:cursor-not-allowed">
                        <i class="fas fa-chevron-right"></i>
                    </button>
                </div>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-slate-50 text-xs uppercase tracking-wider text-slate-500">
                    <tr>
                        <th class="px-4 py-2 text-left font-semibold">
                            <button @click="ordenarPor('name')" class="inline-flex items-center gap-1 hover:text-slate-700" title="Ordenar por medio">
                                Medio
                                <i class="fas" :class="iconoOrden('name') + ' text-[10px]'"></i>
                            </button>
                        </th>
                        <th class="px-4 py-2 text-left font-semibold">
                            <button @click="ordenarPor('region')" class="inline-flex items-center gap-1 hover:text-slate-700" title="Ordenar por región">
                                Región
                                <i class="fas" :class="iconoOrden('region') + ' text-[10px]'"></i>
                            </button>
                        </th>
                        <th class="px-4 py-2 text-left font-semibold">
                            <button @click="ordenarPor('media_kind')" class="inline-flex items-center gap-1 hover:text-slate-700" title="Ordenar por tipo">
                                Tipo
                                <i class="fas" :class="iconoOrden('media_kind') + ' text-[10px]'"></i>
                            </button>
                        </th>
                        <th class="px-4 py-2 text-left font-semibold">
                            <button @click="ordenarPor('storage')" class="inline-flex items-center gap-1 hover:text-slate-700" title="Ordenar por storage">
                                Storage
                                <i class="fas" :class="iconoOrden('storage') + ' text-[10px]'"></i>
                            </button>
                        </th>
                        <th class="px-4 py-2 text-left font-semibold">
                            <button @click="ordenarPor('subpath')" class="inline-flex items-center gap-1 hover:text-slate-700" title="Ordenar por ruta interna">
                                Ruta interna
                                <i class="fas" :class="iconoOrden('subpath') + ' text-[10px]'"></i>
                            </button>
                        </th>
                        <th class="px-4 py-2 text-left font-semibold">
                            <button @click="ordenarPor('activo')" class="inline-flex items-center gap-1 hover:text-slate-700" title="Ordenar por estado">
                                Estado
                                <i class="fas" :class="iconoOrden('activo') + ' text-[10px]'"></i>
                            </button>
                        </th>
                        <th class="px-4 py-2 text-right font-semibold">Acciones</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    <template x-for="m in mediosPagina" :key="m.id">
                        <tr :class="m.activo ? '' : 'opacity-50'">
                            <td class="px-4 py-2 font-medium text-slate-800" x-text="m.name"></td>
                            <td class="px-4 py-2 text-slate-600" x-text="m.region || '—'"></td>
                            <td class="px-4 py-2">
                                <span class="px-2 py-0.5 rounded-full text-xs font-semibold"
                                      :class="m.media_kind === 'tv' ? 'bg-blue-100 text-blue-700' : (m.media_kind === 'radio' ? 'bg-purple-100 text-purple-700' : 'bg-amber-100 text-amber-700')"
                                      x-text="m.media_kind.toUpperCase()"></span>
                            </td>
                            <td class="px-4 py-2 text-slate-600" x-text="m.storage?.name || '—'"></td>
                            <td class="px-4 py-2 text-slate-400 font-mono text-xs" x-text="m.subpath || '(raíz)'"></td>
                            <td class="px-4 py-2">
                                <span class="px-2 py-0.5 rounded-full text-xs font-semibold"
                                      :class="m.activo ? 'bg-green-100 text-green-700' : 'bg-slate-100 text-slate-500'"
                                      x-text="m.activo ? 'activo' : 'inactivo'"></span>
                            </td>
                            <td class="px-4 py-2 text-right">
                                <button @click="toggleActivo(m)"
                                        class="text-xs font-medium px-2 py-1 rounded-lg"
                                        :class="m.activo ? 'text-slate-600 hover:bg-slate-100' : 'text-brand-600 hover:bg-brand-50'">
                                    <span x-text="m.activo ? 'Dar de baja' : 'Reactivar'"></span>
                                </button>
                            </td>
                        </tr>
                    </template>
                    <tr x-show="mediosPagina.length === 0">
                        <td colspan="7" class="px-4 py-8 text-center text-slate-400">
                            No hay medios que coincidan.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- Barra inferior: buscador y navegación duplicados -->
        <div class="px-4 py-3 border-t border-slate-100 flex items-center justify-between flex-wrap gap-3">
            <span class="text-xs text-slate-500" x-text="'Mostrando ' + rango.desde + '-' + rango.hasta + ' de ' + mediosOrdenados.length"></span>

            <div class="flex items-center gap-2 flex-wrap">
                <div class="relative">
                    <i class="fas fa-magnifying-glass absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 text-xs"></i>
                    <input type="search" x-model="search" @input.debounce.400ms="reload()"
                           placeholder="Buscar medio, región o ruta…"
                           class="w-64 pl-9 pr-3 py-1.5 border border-slate-300 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-brand-500">
                </div>

                <div class="flex items-center gap-1">
                    <button @click="pagina = Math.max(1, paginaActual - 1)" :disabled="paginaActual <= 1"
                            class="px-2 py-1 rounded-lg text-xs font-medium text-slate-600 hover:bg-slate-100 disabled:opacity-30 disabled:cursor-not-allowed">
                        <i class="fas fa-chevron-left"></i>
                    </button>
                    <template x-for="p in paginas" :key="'bot' + p">
                        <button @click="pagina = p"
                                class="px-2.5 py-1 rounded-lg text-xs font-medium"
                                :class="p === paginaActual ? 'bg-brand-600 text-white' : 'text-slate-600 hover:bg-slate-100'"
                                x-text="p"></button>
                    </template>
                    <button @click="pagina = Math.min(totalPaginas, paginaActual + 1)" :disabled="paginaActual >= totalPaginas"
                            class="px-2 py-1 rounded-lg text-xs font-medium text-slate-600 hover:bg-slate-100 disabled:opacity-30 disabled:cursor-not-allowed">
                        <i class="fas fa-chevron-right"></i>
                    </button>
                </div>
            </div>
        </div>
    </div>
        </div>
    </div>

    <!-- Modal: previsualización del remapeo -->
    <div x-cloak x-show="detectOpen" x-transition.opacity
         class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/50"
         @keydown.escape.window="detectOpen = false">
        <div class="bg-white rounded-2xl shadow-xl w-full max-w-4xl max-h-[85vh] flex flex-col">
            <div class="px-6 py-4 border-b border-slate-200 flex items-start justify-between">
                <div>
                    <h3 class="text-lg font-bold text-slate-800">Remapear sub-canales</h3>
                    <p class="text-sm text-slate-500 mt-0.5" x-text="detectTarget ? detectTarget.nombre : ''"></p>
                </div>
                <button @click="detectOpen = false" class="text-slate-400 hover:text-slate-600">
                    <i class="fas fa-xmark"></i>
                </button>
            </div>

            <div class="px-6 py-3 bg-amber-50 border-b border-amber-200 text-sm text-amber-800">
                <i class="fas fa-circle-info mr-1"></i>
                Se declararán medios en el catálogo. No se crean storages ni se tocan las filas de <code>files</code>.
            </div>

            <div class="flex-1 overflow-y-auto px-6 py-4">
                <div x-show="detectLoading" class="text-sm text-slate-400 py-6 text-center">
                    <i class="fas fa-spinner fa-spin mr-2"></i> Leyendo el disco…
                </div>

                <table x-show="!detectLoading" class="w-full text-sm">
                    <thead class="text-xs uppercase tracking-wider text-slate-500">
                        <tr>
                            <th class="px-2 py-2 text-left font-semibold">Canal</th>
                            <th class="px-2 py-2 text-left font-semibold">Nombre</th>
                            <th class="px-2 py-2 text-left font-semibold">Región</th>
                            <th class="px-2 py-2 text-left font-semibold">Tipo</th>
                            <th class="px-2 py-2 text-left font-semibold">Medio sobre</th>
                            <th class="px-2 py-2 text-left font-semibold">Estado</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <template x-for="p in proposals" :key="p.subpath">
                            <tr :class="p.declared ? 'opacity-50' : ''">
                                <td class="px-2 py-1.5 font-mono text-xs text-slate-600" x-text="p.subpath"></td>
                                <td class="px-2 py-1.5 text-slate-800" x-text="p.name"></td>
                                <td class="px-2 py-1.5 text-slate-600" x-text="p.region || '—'"></td>
                                <td class="px-2 py-1.5">
                                    <span class="px-1.5 py-0.5 rounded text-xs font-semibold"
                                          :class="p.media_kind === 'tv' ? 'bg-blue-100 text-blue-700' : (p.media_kind === 'radio' ? 'bg-purple-100 text-purple-700' : 'bg-amber-100 text-amber-700')"
                                          x-text="p.media_kind.toUpperCase()"></span>
                                </td>
                                <td class="px-2 py-1.5 text-slate-600" x-text="p.target_storage_name"></td>
                                <td class="px-2 py-1.5">
                                    <span class="text-xs"
                                          :class="p.declared ? 'text-slate-400' : 'text-green-600 font-medium'"
                                          x-text="p.declared ? 'ya declarado' : 'nuevo'"></span>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>

            <div class="px-6 py-4 border-t border-slate-200 flex items-center justify-between">
                <span class="text-sm text-slate-500">
                    <span x-text="pendingCount"></span> por declarar de <span x-text="proposals.length"></span> detectados
                </span>
                <div class="flex items-center gap-2">
                    <button @click="detectOpen = false"
                            class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-xl text-sm font-medium transition-colors">
                        Cancelar
                    </button>
                    <button @click="applyDetect()" :disabled="pendingCount === 0 || applying"
                            class="px-4 py-2 bg-brand-600 hover:bg-brand-700 disabled:opacity-40 disabled:cursor-not-allowed text-white rounded-xl text-sm font-medium transition-colors">
                        <i class="fas fa-check mr-1" :class="applying ? 'fa-spin' : ''"></i>
                        <span x-text="applying ? 'Declarando…' : 'Declarar ' + pendingCount"></span>
                    </button>
                </div>
            </div>
        </div>
    </div>

</div>
@endsection

@push('scripts')
<script>
function mediosAdmin() {
    return {
        medios: @json($mediosJson ?? []),
        roots: @json($roots ?? []),
        families: @json($families ?? []),
        totalMedios: {{ $totalMedios ?? 0 }},
        search: '{{ $search ?? '' }}',
        kind: '{{ $kind ?? '' }}',
        toast: null,
        detectOpen: false,
        detectLoading: false,
        detectTarget: null,
        proposals: [],
        applying: false,
        declaring: false,

        // El bloque de raíces arranca ENCOGIDO: la pantalla se lee de un
        // vistazo y las raíces se despliegan cuando hacen falta.
        raicesAbierto: false,

        // Orden y paginación de la tabla de medios declarados.
        sort: 'name',
        dir: 'asc',
        pagina: 1,
        porPagina: 25,

        get pendingCount() {
            return this.proposals.filter(p => !p.declared).length;
        },

        /**
         * Medios de la familia seleccionada, ordenados.
         *
         * El orden es de CLIENTE: el catálogo son ~300 filas, no da para
         * pedir una página al servidor por cada clic en un encabezado.
         */
        get mediosOrdenados() {
            const dir = this.dir === 'desc' ? -1 : 1;

            return [...this.medios].sort((a, b) => {
                const va = this.valorOrden(a, this.sort);
                const vb = this.valorOrden(b, this.sort);

                if (va < vb) return -1 * dir;
                if (va > vb) return 1 * dir;

                return 0;
            });
        },

        /**
         * Valor comparable de un medio para la columna pedida.
         *
         * Los valores vacíos van AL FINAL en ascendente, como los NULL de
         * PostgreSQL: un medio sin región o sin ruta interna no es lo
         * primero que el operador quiere ver.
         */
        valorOrden(m, columna) {
            const vacio = '￿';

            switch (columna) {
                case 'region':
                    return (m.region || vacio).toLowerCase();
                case 'media_kind':
                    return (m.media_kind || vacio).toLowerCase();
                case 'storage':
                    return (m.storage?.name || vacio).toLowerCase();
                case 'subpath':
                    return (m.subpath || vacio).toLowerCase();
                case 'activo':
                    return m.activo ? 1 : 0;
                default:
                    return (m.name || vacio).toLowerCase();
            }
        },

        /**
         * Página actual, acotada al rango real.
         *
         * Sin el acotado, quedarse en la última página y que el catálogo
         * cambie deja la vista vacía con un rango imposible («Mostrando
         * 2451-61 de 61»).
         */
        get paginaActual() {
            return Math.min(Math.max(1, this.pagina), this.totalPaginas);
        },

        /**
         * Medios de la página actual.
         */
        get mediosPagina() {
            const desde = (this.paginaActual - 1) * this.porPagina;

            return this.mediosOrdenados.slice(desde, desde + this.porPagina);
        },

        /**
         * Ventana de páginas a mostrar en el panel de navegación.
         */
        get paginas() {
            const total = this.totalPaginas;
            const desde = Math.max(1, this.paginaActual - 2);
            const hasta = Math.min(total, desde + 4);
            const out = [];

            for (let p = desde; p <= hasta; p++) {
                out.push(p);
            }

            return out;
        },

        get totalPaginas() {
            return Math.max(1, Math.ceil(this.mediosOrdenados.length / this.porPagina));
        },

        /**
         * «Mostrando X-Y de Z».
         */
        get rango() {
            const total = this.mediosOrdenados.length;

            if (total === 0) {
                return { desde: 0, hasta: 0 };
            }

            const desde = (this.paginaActual - 1) * this.porPagina + 1;

            return { desde, hasta: Math.min(desde + this.mediosPagina.length - 1, total) };
        },

        /**
         * Ordena por una columna. Un click ordena ascendente; otro click
         * sobre la misma columna invierte el sentido.
         */
        ordenarPor(columna) {
            if (this.sort === columna) {
                this.dir = this.dir === 'asc' ? 'desc' : 'asc';
            } else {
                this.sort = columna;
                this.dir = 'asc';
            }

            this.pagina = 1;
        },

        /**
         * El icono del encabezado: flecha arriba, abajo o ninguna.
         */
        iconoOrden(columna) {
            if (this.sort !== columna) {
                return 'fa-sort';
            }

            return this.dir === 'asc' ? 'fa-arrow-up-long' : 'fa-arrow-down-long';
        },

        /**
         * Raíces de la familia seleccionada. Sin filtro, todas.
         */
        get visibleRoots() {
            if (!this.kind) return this.roots;

            return this.roots.filter(r => (r.tipos ?? []).includes(this.kind));
        },

        /**
         * Pendientes de la familia seleccionada: lo que el título del panel
         * muestra aunque esté encogido.
         */
        get pendientesVisibles() {
            return this.visibleRoots.reduce((total, r) => total + (r.pendientes ?? 0), 0);
        },

        init() {
            this.load();
        },

        load() {
            this.reload();
        },

        /**
         * El filtro por familia vive en el servidor: la lista de medios
         * depende de él.
         */
        setKind(kind) {
            this.kind = kind;
            this.reload();
        },

        async reload() {
            const params = new URLSearchParams();
            if (this.search) params.set('q', this.search);
            if (this.kind) params.set('kind', this.kind);

            // Un filtro nuevo deja la página actual sin sentido: se vuelve
            // a la primera.
            this.pagina = 1;

            try {
                const res = await fetch(`/admin/medios?${params}`, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });

                if (!res.ok) throw new Error('respuesta ' + res.status);

                const data = await res.json();
                this.medios = data.medios ?? [];
                this.roots = data.roots ?? [];
                this.families = data.families ?? [];
                this.totalMedios = data.total ?? this.medios.length;
            } catch (e) {
                this.showToast('No se pudo cargar el catálogo: ' + e.message, 'error');
            }
        },

        /**
         * Declara los pendientes de una raíz derivada.
         *
         * Una raíz derivada no es un storage: sus pendientes son canales
         * planos que sí lo son, y cada uno se declara con el alta que el
         * módulo ya tenía (`POST /admin/medios`).
         */
        async declarePending(root) {
            const pendientes = root.pendientes_detalle ?? [];

            if (pendientes.length === 0) return;

            this.declaring = true;
            let escritos = 0;

            try {
                for (const p of pendientes) {
                    const res = await fetch('/admin/medios', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                        },
                        body: JSON.stringify({
                            storage_id: p.storage_id,
                            subpath: '',
                            name: p.nombre,
                            region: null,
                            media_kind: p.media_kind,
                        }),
                    });

                    if (!res.ok) throw new Error('respuesta ' + res.status);

                    escritos++;
                }

                this.showToast(`${escritos} medios declarados`, 'success');
                this.reload();
            } catch (e) {
                this.showToast('No se pudieron declarar los medios: ' + e.message, 'error');
            } finally {
                this.declaring = false;
            }
        },

        async openDetect(container) {
            this.detectTarget = container;
            this.proposals = [];
            this.detectOpen = true;
            this.detectLoading = true;

            try {
                const res = await fetch(`/admin/medios/detect?storage_id=${container.storage_id}`, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });

                if (!res.ok) throw new Error('respuesta ' + res.status);

                const data = await res.json();
                this.proposals = data.canales ?? [];
            } catch (e) {
                this.showToast('No se pudo leer el contenedor: ' + e.message, 'error');
                this.detectOpen = false;
            } finally {
                this.detectLoading = false;
            }
        },

        async applyDetect() {
            if (!this.detectTarget) return;

            this.applying = true;

            try {
                const res = await fetch('/admin/medios/remapear', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    },
                    body: JSON.stringify({ storage_id: this.detectTarget.storage_id }),
                });

                if (!res.ok) throw new Error('respuesta ' + res.status);

                const data = await res.json();
                this.detectOpen = false;
                this.showToast(`${data.escritos} medios declarados`, 'success');
                this.reload();
            } catch (e) {
                this.showToast('No se pudieron declarar los medios: ' + e.message, 'error');
            } finally {
                this.applying = false;
            }
        },

        async toggleActivo(m) {
            try {
                const res = await fetch(`/admin/medios/${m.id}`, {
                    method: m.activo ? 'DELETE' : 'PUT',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    },
                    body: m.activo ? undefined : JSON.stringify({ activo: true }),
                });

                if (!res.ok) throw new Error('respuesta ' + res.status);

                this.showToast(m.activo ? 'Medio dado de baja' : 'Medio reactivado', 'success');
                this.reload();
            } catch (e) {
                this.showToast('No se pudo actualizar el medio: ' + e.message, 'error');
            }
        },

        showToast(msg, type = 'success') {
            this.toast = { msg, type };
            setTimeout(() => { this.toast = null; }, 4000);
        },
    };
}
</script>
@endpush
