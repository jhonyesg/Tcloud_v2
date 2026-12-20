{{--
Administración del módulo de soporte (`/admin/soporte`).

Recibe:
  $syncState  frescura del espejo

CONTRATO (spec `tenant-scope`):
  - El eje de la tabla es el USUARIO de Tcloud, no el cliente remoto. El
    nombre visible es `users.username`; nunca el `client.name` del origen.
  - La habilitación ES el mapeo: no hay un flag separado. Deshabilitar deja la
    fila con su nota; borrar la elimina.
  - Las sugerencias por nombre son INFORMATIVAS. Ningún mapeo se escribe sin
    confirmación explícita. Precedente: `backup_folder_name`.
  - Un usuario mapeado con cero tickets NO se oculta: se explica (su chat no
    tiene mensajes sincronizados).
--}}
@extends('layouts.app')

@section('title', 'Administración de Soporte - Tcloud')

@section('content')
<div class="p-3 sm:p-6 pb-24 sm:pb-8"
     x-data="soporteAdmin()"
     x-init="init()"
     data-last-ok="{{ $syncState['last_ok_at'] ?? '' }}"
     data-is-stale="{{ $syncState['is_stale'] ? '1' : '0' }}">

    <div class="mb-4 sm:mb-6 flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <h1 class="text-lg sm:text-2xl font-bold text-slate-800">Administración de Soporte</h1>
            <p class="text-xs sm:text-sm text-slate-500 mt-0.5">
                Qué usuarios ven el módulo de soporte y a qué cliente de WhatsApp corresponden.
            </p>
        </div>
        <div class="flex items-center gap-2 shrink-0">
            <a href="/soporte" class="px-3 py-2 rounded-lg border border-slate-300 text-sm font-medium text-slate-700 hover:bg-slate-50">
                <i class="fas fa-arrow-up-right-from-square mr-1.5"></i>Ver módulo
            </a>
            <button @click="syncNow()" :disabled="syncing"
                    class="px-3 py-2 rounded-lg bg-brand-600 text-white text-sm font-medium hover:bg-brand-700 disabled:opacity-50">
                <i class="fas fa-rotate" :class="syncing ? 'fa-spin' : ''"></i>
                <span x-text="syncing ? 'Sincronizando…' : 'Sincronizar'"></span>
            </button>
        </div>
    </div>

    {{-- Aviso de frescura --}}
    <div x-cloak x-show="sync.is_stale" class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
        <i class="fas fa-triangle-exclamation mr-1.5"></i>
        Datos posiblemente desactualizados.
        <span x-show="sync.last_ok_at">
            Última sincronización exitosa: <strong x-text="fmtDateTime(sync.last_ok_at)"></strong>.
        </span>
        <span x-show="!sync.last_ok_at">Sin sincronización exitosa todavía.</span>
    </div>

    <div x-show="loading" class="text-sm text-slate-500 py-10 text-center">
        <i class="fas fa-circle-notch fa-spin mr-2"></i>Cargando…
    </div>

    <template x-if="!loading">
        <div class="space-y-6">

            {{-- Resumen ────────────────────────────────────────── --}}
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                <div class="bg-white rounded-xl border border-slate-200 p-4">
                    <p class="text-xs text-slate-500 mb-1">Usuarios con soporte</p>
                    <p class="text-2xl font-bold text-slate-800" x-text="users.filter(u => u.enabled).length"></p>
                </div>
                <div class="bg-white rounded-xl border border-slate-200 p-4">
                    <p class="text-xs text-slate-500 mb-1">Sin módulo</p>
                    <p class="text-2xl font-bold text-slate-400" x-text="users.filter(u => !u.enabled && u.role === 'user').length"></p>
                </div>
                <div class="bg-white rounded-xl border border-slate-200 p-4">
                    <p class="text-xs text-slate-500 mb-1">Tickets sin cliente</p>
                    <p class="text-2xl font-bold text-amber-600" x-text="unassigned"></p>
                    <p class="text-[10px] text-slate-400 mt-0.5">Solo visibles para admin</p>
                </div>
                <div class="bg-white rounded-xl border border-slate-200 p-4">
                    <p class="text-xs text-slate-500 mb-1">Medios sin vínculo</p>
                    <p class="text-2xl font-bold text-amber-600" x-text="media.filter(m => !m.is_linked).length"></p>
                    <p class="text-[10px] text-slate-400 mt-0.5">Siguen visibles en el filtro</p>
                </div>
            </div>

            {{-- ══ Asignaciones de usuario ══════════════════════ --}}
            <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
                <div class="px-5 py-4 border-b border-slate-100">
                    <h2 class="text-sm font-semibold text-slate-700">Usuarios y su cliente de soporte</h2>
                    <p class="text-xs text-slate-400 mt-0.5">
                        La asignación <strong>es</strong> el permiso: sin fila habilitada, el usuario no ve el módulo.
                        Los administradores siempre tienen acceso.
                    </p>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-slate-50 text-xs text-slate-500 uppercase">
                            <tr>
                                <th class="px-4 py-2 text-left font-medium">Usuario</th>
                                <th class="px-4 py-2 text-left font-medium">Soporte</th>
                                <th class="px-4 py-2 text-left font-medium">Cliente remoto</th>
                                <th class="px-4 py-2 text-right font-medium">Tickets</th>
                                <th class="px-4 py-2 text-left font-medium">Nota</th>
                                <th class="px-4 py-2 text-right font-medium">Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="u in sortedUsers" :key="u.id">
                                <tr class="border-t border-slate-100" :class="u.role === 'admin' ? 'bg-slate-50/50' : ''">
                                    <td class="px-4 py-2.5">
                                        <div class="flex items-center gap-2">
                                            <span class="font-medium text-slate-800" x-text="u.username"></span>
                                            <span x-show="u.role === 'admin'"
                                                  class="text-[10px] px-1.5 py-0.5 rounded bg-slate-200 text-slate-600">admin</span>
                                        </div>
                                        <p class="text-[11px] text-slate-400" x-text="u.email"></p>
                                    </td>

                                    <td class="px-4 py-2.5">
                                        {{-- Administrador: acceso total, no se edita --}}
                                        <template x-if="u.role === 'admin'">
                                            <span class="inline-flex items-center gap-1 text-xs text-slate-500">
                                                <i class="fas fa-infinity"></i>siempre
                                            </span>
                                        </template>

                                        {{-- Cliente: el estado real de su(s) fila(s) --}}
                                        <template x-if="u.role !== 'admin'">
                                            <span class="inline-flex items-center gap-1.5 text-xs">
                                                <span class="w-2 h-2 rounded-full"
                                                      :class="u.enabled ? 'bg-emerald-500' : (u.tickets_reachable > 0 ? 'bg-amber-400' : 'bg-slate-300')"></span>
                                                <span :class="u.enabled ? 'text-emerald-700 font-medium' : 'text-slate-500'"
                                                      x-text="u.enabled ? 'activo' : (u.tickets_reachable > 0 ? 'sin permiso' : 'sin módulo')"></span>
                                            </span>
                                        </template>
                                    </td>

                                    <td class="px-4 py-2.5">
                                        <template x-if="u.role !== 'admin'">
                                            <div class="space-y-1">
                                                <template x-for="m in u.mappings" :key="m.id">
                                                    <span class="inline-flex items-center gap-1 text-xs px-2 py-0.5 rounded bg-slate-100 text-slate-700 font-mono">
                                                        <span x-text="m.remote_code"></span>
                                                    </span>
                                                </template>
                                                <span x-show="u.mappings.length === 0" class="text-xs text-slate-400 italic">sin asignar</span>
                                            </div>
                                        </template>
                                        <template x-if="u.role === 'admin'">
                                            <span class="text-xs text-slate-400">todos los clientes</span>
                                        </template>
                                    </td>

                                    <td class="px-4 py-2.5 text-right">
                                        <template x-if="u.role !== 'admin'">
                                            <div>
                                                <span class="font-medium" :class="u.tickets_reachable > 0 ? 'text-slate-800' : 'text-slate-400'"
                                                      x-text="u.tickets_reachable"></span>
                                                {{-- Cero con explicación: chat sin sincronizar --}}
                                                <p x-show="u.mappings.length > 0 && u.tickets_reachable === 0"
                                                   class="text-[10px] text-amber-600 leading-tight"
                                                   x-text="emptyReason(u)"></p>
                                            </div>
                                        </template>
                                        <template x-if="u.role === 'admin'">
                                            <span class="text-xs text-slate-400" x-text="totalTickets"></span>
                                        </template>
                                    </td>

                                    <td class="px-4 py-2.5">
                                        <template x-for="m in u.mappings" :key="'n' + m.id">
                                            <p class="text-[11px] text-slate-500 max-w-[220px] truncate" :title="m.note" x-text="m.note"></p>
                                        </template>
                                    </td>

                                    <td class="px-4 py-2.5 text-right">
                                        <template x-if="u.role !== 'admin'">
                                            <div class="flex items-center justify-end gap-1">
                                                <button @click="openAssign(u)"
                                                        class="px-2 py-1 rounded text-xs text-brand-700 hover:bg-brand-50 font-medium">
                                                    <i class="fas fa-pen"></i>
                                                </button>
                                                <template x-if="u.enabled && u.mappings.length > 0">
                                                    <button @click="toggleEnabled(u)"
                                                            class="px-2 py-1 rounded text-xs text-amber-700 hover:bg-amber-50"
                                                            title="Deshabilitar (conserva la fila y su nota)">
                                                        <i class="fas fa-toggle-on"></i>
                                                    </button>
                                                </template>
                                                <template x-if="!u.enabled && u.mappings.length > 0">
                                                    <button @click="toggleEnabled(u)"
                                                            class="px-2 py-1 rounded text-xs text-slate-500 hover:bg-slate-100"
                                                            title="Habilitar">
                                                        <i class="fas fa-toggle-off"></i>
                                                    </button>
                                                </template>
                                            </div>
                                        </template>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- ══ Sugerencias ══════════════════════════════════ --}}
            <div class="bg-white rounded-xl border border-slate-200 p-5">
                <div class="flex items-start justify-between gap-3 mb-3">
                    <div>
                        <h2 class="text-sm font-semibold text-slate-700">Sugerencias por nombre</h2>
                        <p class="text-xs text-slate-400 mt-0.5">
                            Sólo informativo. Un mapeo se crea con un clic explícito:
                            los nombres no siempre coinciden (<code class="text-[10px]">siglo-data</code> es
                            <code class="text-[10px]">sigloprensa</code>).
                        </p>
                    </div>
                </div>

                <div x-show="suggestions.length === 0" class="text-xs text-slate-400 italic py-3">
                    Sin sugerencias: todos los clientes ya están asignados.
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                    <template x-for="s in suggestions" :key="s.client_code">
                        <div class="flex items-center gap-3 px-3 py-2 rounded-lg border border-slate-200 bg-slate-50">
                            <div class="min-w-0 flex-1">
                                <p class="text-sm font-medium text-slate-700 truncate" x-text="s.client_name"></p>
                                <p class="text-[11px] text-slate-500">
                                    <span class="font-mono" x-text="s.client_code"></span>
                                    <span class="text-slate-400" x-text="' · ' + s.tickets + ' tickets'"></span>
                                </p>
                                <p class="text-[11px] mt-0.5"
                                   :class="s.score >= 95 ? 'text-emerald-600' : 'text-amber-600'"
                                   x-text="'→ ' + (s.suggested_username || 'sin coincidencia') + ' · ' + s.reason"></p>
                            </div>
                            <button x-show="s.suggested_user_id && s.already_mapped_to_user_id === null"
                                    @click="applySuggestion(s)"
                                    class="shrink-0 px-2.5 py-1 rounded-lg bg-brand-600 text-white text-xs font-medium hover:bg-brand-700">
                                Asignar
                            </button>
                            <span x-show="s.already_mapped_to_user_id !== null"
                                  class="shrink-0 text-[10px] px-2 py-1 rounded bg-emerald-100 text-emerald-700">
                                ya asignado
                            </span>
                        </div>
                    </template>
                </div>
            </div>

            {{-- ══ Vínculos de medios ═══════════════════════════ --}}
            <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
                <div class="px-5 py-4 border-b border-slate-100 flex items-start justify-between gap-3">
                    <div>
                        <h2 class="text-sm font-semibold text-slate-700">Vínculo de medios con almacenamientos</h2>
                        <p class="text-xs text-slate-400 mt-0.5">
                            Declarado, no deducido. Un medio sin vínculo sigue apareciendo en los filtros del módulo:
                            es una lente opcional, nunca un muro.
                        </p>
                    </div>
                    <label class="flex items-center gap-1.5 text-xs text-slate-600 shrink-0">
                        <input type="checkbox" x-model="showOnlyUnlinked" class="rounded">
                        Sólo sin vínculo
                    </label>
                </div>

                <div class="overflow-x-auto max-h-96">
                    <table class="w-full text-sm">
                        <thead class="bg-slate-50 text-xs text-slate-500 uppercase sticky top-0">
                            <tr>
                                <th class="px-4 py-2 text-left font-medium">Medio</th>
                                <th class="px-4 py-2 text-right font-medium">Tickets</th>
                                <th class="px-4 py-2 text-left font-medium">Almacenamiento</th>
                                <th class="px-4 py-2 text-right font-medium">Acción</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="m in filteredMedia" :key="m.medium_norm">
                                <tr class="border-t border-slate-100">
                                    <td class="px-4 py-1.5">
                                        <span class="text-slate-700" x-text="m.medium"></span>
                                        <span class="text-[10px] text-slate-400 font-mono ml-1" x-text="m.medium_norm"></span>
                                    </td>
                                    <td class="px-4 py-1.5 text-right text-slate-600" x-text="m.tickets"></td>
                                    <td class="px-4 py-1.5">
                                        <template x-if="m.is_linked">
                                            <span class="text-xs text-emerald-700">
                                                <i class="fas fa-link mr-1"></i>
                                                <span x-text="storageName(m.declared_storage_id)"></span>
                                            </span>
                                        </template>
                                        <template x-if="!m.is_linked">
                                            <select @change="linkMedia(m, $event.target.value)"
                                                    class="text-xs border border-slate-300 rounded px-1.5 py-0.5">
                                                <option value="">— declarar —</option>
                                                <template x-for="s in storages" :key="s.id">
                                                    <option :value="s.id" x-text="s.name"></option>
                                                </template>
                                            </select>
                                        </template>
                                    </td>
                                    <td class="px-4 py-1.5 text-right">
                                        <template x-if="m.is_linked">
                                            <button @click="unlinkMedia(m)"
                                                    class="text-xs text-rose-600 hover:underline">quitar</button>
                                        </template>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </template>

    {{-- ══ Modal de asignación ══════════════════════════════ --}}
    <div x-cloak x-show="modalOpen" x-transition.opacity
         class="fixed inset-0 z-40 bg-slate-900/50" @click="modalOpen = false"></div>

    <div x-cloak x-show="modalOpen" x-transition
         class="fixed inset-0 z-50 flex items-center justify-center p-4 pointer-events-none">
        <div class="bg-white rounded-xl shadow-2xl w-full max-w-md pointer-events-auto">
            <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
                <h2 class="text-sm font-semibold text-slate-800">
                    Asignar soporte a <span class="font-bold" x-text="form.username"></span>
                </h2>
                <button @click="modalOpen = false" class="text-slate-400 hover:text-slate-600">
                    <i class="fas fa-xmark"></i>
                </button>
            </div>

            <div class="p-5 space-y-4">
                <div>
                    <label class="block text-xs font-medium text-slate-600 mb-1">Cliente de WhatsApp</label>
                    <select x-model="form.remote_code"
                            class="w-full border border-slate-300 rounded-lg px-3 py-2 text-sm">
                        <option value="">— seleccionar —</option>
                        <template x-for="c in availableClients" :key="c.code">
                            <option :value="c.code" x-text="c.name + ' (' + c.tickets + ' tickets)'"></option>
                        </template>
                    </select>
                </div>

                {{-- La nota es OBLIGATORIA: un mapeo sin motivo es deuda de
                     auditoría. El caso `siglo-data` → `sigloprensa` la exige. --}}
                <div>
                    <label class="block text-xs font-medium text-slate-600 mb-1">
                        Motivo <span class="text-rose-500">*</span>
                    </label>
                    <textarea x-model="form.note" rows="3"
                              placeholder="Ej: el nombre del cliente no coincide con el canal; verificado por contenido de los chats."
                              class="w-full border border-slate-300 rounded-lg px-3 py-2 text-sm"></textarea>
                    <p class="text-[11px] text-slate-400 mt-1" x-show="form.note.length > 0 && form.note.length < 5">
                        Mínimo 5 caracteres.
                    </p>
                </div>

                <div x-show="formError" class="p-2.5 rounded-lg bg-rose-50 border border-rose-200">
                    <p class="text-xs text-rose-700" x-text="formError"></p>
                </div>
            </div>

            <div class="px-5 py-3 border-t border-slate-200 flex justify-end gap-2">
                <button @click="modalOpen = false"
                        class="px-3 py-1.5 rounded-lg border border-slate-300 text-sm text-slate-700 hover:bg-slate-50">
                    Cancelar
                </button>
                <button @click="saveAssignment()" :disabled="saving || form.note.length < 5 || !form.remote_code"
                        class="px-3 py-1.5 rounded-lg bg-brand-600 text-white text-sm font-medium hover:bg-brand-700 disabled:opacity-50">
                    <i class="fas fa-check" :class="saving ? 'fa-spin fa-circle-notch' : ''"></i> Asignar
                </button>
            </div>
        </div>
    </div>

    {{-- Toast --}}
    <div x-cloak x-show="toast" x-transition
         :class="toast?.type === 'error' ? 'bg-rose-600' : 'bg-emerald-600'"
         class="fixed top-4 right-4 z-[60] px-4 py-3 rounded-xl text-white shadow-lg text-sm font-medium max-w-sm">
        <span x-text="toast?.msg"></span>
    </div>
</div>

<script>
function soporteAdmin() {
    return {
        loading: true,
        syncing: false,

        users: [],
        clients: [],
        suggestions: [],
        media: [],
        storages: [],
        unassigned: 0,
        totalTickets: 0,
        sync: @js($syncState),

        showOnlyUnlinked: true,

        modalOpen: false,
        saving: false,
        formError: '',
        form: { userId: null, username: '', remote_code: '', note: '' },

        toast: null,

        async init() {
            await this.reload();
        },

        async reload() {
            this.loading = true;
            try {
                const [data, sug, med] = await Promise.all([
                    this.get('/admin/soporte/data'),
                    this.get('/admin/soporte/sugerencias'),
                    this.get('/admin/soporte/medios'),
                ]);

                this.users = data.users;
                this.clients = data.clients;
                this.unassigned = data.unassigned_tickets;
                this.sync = data.sync;
                this.totalTickets = data.users.reduce((a, u) => a + (u.tickets_reachable || 0), 0);

                this.suggestions = sug.suggestions.filter(s => s.already_mapped_to_user_id === null);
                this.media = med.media;
                this.storages = med.storages;
            } catch (e) {
                this.showToast(e.message, 'error');
            } finally {
                this.loading = false;
            }
        },

        // ── Orden: mapeados primero, luego con datos, luego el resto ──
        get sortedUsers() {
            const rank = u => {
                if (u.role === 'admin') return 3;
                if (u.enabled) return 0;
                if (u.tickets_reachable > 0) return 1;
                return 2;
            };
            return [...this.users].sort((a, b) => {
                const ra = rank(a), rb = rank(b);
                if (ra !== rb) return ra - rb;
                return String(a.username).localeCompare(String(b.username));
            });
        },

        get availableClients() {
            const assigned = new Set(
                this.users.flatMap(u => u.mappings.map(m => m.remote_code))
                    .filter(c => c !== this.form.remote_code)
            );
            return this.clients.filter(c => !assigned.has(c.code));
        },

        get filteredMedia() {
            return this.showOnlyUnlinked
                ? this.media.filter(m => !m.is_linked)
                : this.media;
        },

        emptyReason(u) {
            const st = (u.chat_status || [])[0];
            if (!st) return 'sin chat';
            if (st.messages === 0) {
                return 'chat sin mensajes (' + (st.status || 'sin sincronizar') + ')';
            }
            return 'sin tickets en el espejo';
        },

        storageName(id) {
            const s = this.storages.find(x => x.id === Number(id));
            return s ? s.name : ('#' + id);
        },

        fmtDateTime(d) {
            if (!d) return '—';
            try {
                return new Date(d).toLocaleString('es-CO', {
                    day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit',
                });
            } catch { return d; }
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
            if (!res.ok) {
                const b = await res.json().catch(() => ({}));
                throw new Error(b.error || ('Error ' + res.status));
            }
            return res.json();
        },

        csrf() {
            return document.querySelector('meta[name=csrf-token]').content;
        },

        // ── Asignación ─────────────────────────────────────────────
        openAssign(u) {
            this.form = {
                userId: u.id,
                username: u.username,
                remote_code: u.mappings[0]?.remote_code || '',
                note: u.mappings[0]?.note || '',
            };
            this.formError = '';
            this.modalOpen = true;
        },

        applySuggestion(s) {
            const u = this.users.find(x => x.id === s.suggested_user_id);
            if (!u) return;
            this.form = {
                userId: u.id,
                username: u.username,
                remote_code: s.client_code,
                note: s.score >= 95
                    ? 'Asignado: nombre de usuario idéntico al cliente.'
                    : 'Asignado por sugerencia de nombre; verificar por contenido.',
            };
            this.formError = '';
            this.modalOpen = true;
        },

        async saveAssignment() {
            this.saving = true;
            this.formError = '';
            try {
                const res = await apiFetch('/admin/soporte/asignaciones', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': this.csrf(),
                    },
                    body: JSON.stringify({
                        user_id: this.form.userId,
                        remote_code: this.form.remote_code,
                        note: this.form.note,
                        enabled: true,
                    }),
                });

                const data = await res.json();
                if (!res.ok) {
                    this.formError = data.error || data.message || 'No se pudo asignar.';
                    return;
                }

                this.modalOpen = false;
                this.showToast('Asignación guardada.');
                await this.reload();
            } catch (e) {
                this.formError = e.message;
            } finally {
                this.saving = false;
            }
        },

        async toggleEnabled(u) {
            const m = u.mappings[0];
            if (!m) return;

            try {
                const res = await apiFetch('/admin/soporte/asignaciones/' + m.id, {
                    method: 'PATCH',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': this.csrf(),
                    },
                    body: JSON.stringify({ enabled: !m.enabled }),
                });

                if (!res.ok) throw new Error('No se pudo cambiar el estado.');
                this.showToast(m.enabled ? 'Módulo deshabilitado.' : 'Módulo habilitado.');
                await this.reload();
            } catch (e) {
                this.showToast(e.message, 'error');
            }
        },

        // ── Medios ─────────────────────────────────────────────────
        async linkMedia(m, storageId) {
            if (!storageId) return;
            try {
                const res = await apiFetch('/admin/soporte/medios', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': this.csrf(),
                    },
                    body: JSON.stringify({
                        medium_norm: m.medium_norm,
                        storage_provider_id: Number(storageId),
                    }),
                });
                if (!res.ok) throw new Error('No se pudo guardar el vínculo.');
                this.showToast('Vínculo declarado.');
                await this.reload();
            } catch (e) {
                this.showToast(e.message, 'error');
            }
        },

        async unlinkMedia(m) {
            try {
                const res = await apiFetch('/admin/soporte/medios/' + encodeURIComponent(m.medium_norm), {
                    method: 'DELETE',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': this.csrf(),
                    },
                });
                if (!res.ok) throw new Error('No se pudo quitar el vínculo.');
                this.showToast('Vínculo eliminado.');
                await this.reload();
            } catch (e) {
                this.showToast(e.message, 'error');
            }
        },

        // ── Sync ───────────────────────────────────────────────────
        async syncNow() {
            this.syncing = true;
            try {
                const res = await apiFetch('/admin/soporte/sincronizar', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': this.csrf(),
                    },
                    body: JSON.stringify({ full: false }),
                });
                const data = await res.json();
                if (!res.ok) throw new Error(data.error || 'No se pudo lanzar el sync.');

                this.showToast('Sincronización lanzada.');
                this.poll(data.runId);
            } catch (e) {
                this.showToast(e.message, 'error');
                this.syncing = false;
            }
        },

        poll(runId, tries = 0) {
            if (tries > 60) { this.syncing = false; return; }
            setTimeout(async () => {
                try {
                    const data = await this.get('/admin/soporte/sincronizar/' + runId);
                    if (data.run?.status === 'running') {
                        this.poll(runId, tries + 1);
                        return;
                    }
                    this.syncing = false;
                    this.showToast('Sincronización terminada.');
                    await this.reload();
                } catch {
                    this.poll(runId, tries + 1);
                }
            }, 2000);
        },
    };
}
</script>
@endsection
