<?php

namespace App\Services\MisArchivos;

use App\Models\Medio;
use App\Models\StorageProvider;
use App\Models\User;
use App\Services\MountGuard;
use App\Support\Utf8;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Catálogo de medios (TV, Radio y Prensa): qué medios existen, cuáles puede pedir
 * cada usuario y cómo se detectan los sub-canales de los contenedores
 * Emisoras 01/02/03/04.
 *
 * Un medio es un índice `(storage_id, subpath)` sobre la tabla `medios`, NO
 * un `storage_providers`. Motivo (design.md D1): los sub-canales de RD1,
 * RD4, RD6 y Radios/Bogota viven DENTRO del `base_path` del storage
 * contenedor. Crearles un storage propio hace que el cron
 * `storage:sync --all` los vuelva a catalogar bajo el contenedor: el mismo
 * archivo en dos catálogos paralelos y la navegación BD-first huérfana.
 *
 * Dos primitivas:
 *
 *  1. `availableFor()` — el COMPLEMENTO de lo que el usuario tiene
 *     asignado. Un medio cuenta como asignado si el usuario tiene lectura
 *     sobre su storage o sobre cualquier ancestro suyo por ruta física: en
 *     ese caso ya puede entrar al canal en Mis Archivos y el medio no le
 *     aparece en el módulo.
 *
 *  2. `detectSubchannels()` — la detección física de los canales dentro de
 *     un storage contenedor, en los dos layouts que existen:
 *       - plano: el canal es hijo directo del storage (`Radios/Bogota/CANDELA`).
 *       - agrupado por subcarpeta: el canal cuelga de una región
 *         (`RD1/Antioquia/BLU`).
 */
class MedioCatalogService
{
    /**
     * Carpetas que nunca son un canal.
     *
     * Son metadatos del sistema de archivos o del sistema operativo: se
     * detectan por nombre porque su contenido es identico al de un canal
     * (`$RECYCLE.BIN` de un disco Windows recycle un directorio de sistema
     * con subcarpetas de fecha).
     */
    /**
     * Regiones conocidas. Si la carpeta padre es una de estas, es la REGIÓN
     * y la hoja es la emisora, aunque el nombre del archivo empiece por el
     * padre ("11_cundinamarca_punto5" es Punto5, de Cundinamarca, no una
     * marca llamada "Cundinamarca").
     *
     * @var list<string>
     */
    public const REGIONES = [
        'antioquia', 'atlantico', 'bolivar', 'boyaca', 'caldas', 'caqueta', 'casanare',
        'cauca', 'cesar', 'choco', 'cordoba', 'cundinamarca', 'guainia', 'guaviare',
        'huila', 'laguajira', 'guajira', 'magdalena', 'meta', 'narino', 'nortesantander',
        'norsantander', 'putumayo', 'quindio', 'risaralda', 'sanandres', 'santander',
        'sucre', 'tolima', 'vallecauca', 'valle', 'vaupes', 'vichada', 'arauca',
        'amazonas', 'bogota', 'manizales', 'popayan', 'santamarta', 'pereira',
        'armenia', 'neiva', 'ibague', 'pasto', 'monteria', 'villavicencio', 'cucuta',
        'barranquilla', 'cartagena', 'bucaramanga', 'sincelejo', 'medellin', 'cali',
    ];

    public const DENYLIST = [
        'System Volume Information',
        '$RECYCLE.BIN',
        '.Recycle_bin',
        'lost+found',
    ];

    /** Extensiones que delatan un medio de TV. */
    private const VIDEO_EXTENSIONS = [
        'mp4', 'mkv', 'avi', 'mov', 'm4v', 'webm', 'mpg', 'mpeg', 'ts', 'm2ts',
    ];

    /**
     * Profundidad máxima de búsqueda de canales dentro de un contenedor.
     *
     * 1 = canal directo (`Radios/Bogota/CANDELA`), 2 = canal tras una región
     * (`RD1/Antioquia/BLU`), 3 = familia de variantes
     * (`Radios/Bogota/TROPICANA_REGIONAL/barranquilla`).
     */
    private const MAX_DEPTH = 3;

    /** Extensiones que delatan un medio de radio. */
    private const AUDIO_EXTENSIONS = [
        'mp3', 'm4a', 'aac', 'wav', 'flac', 'ogg', 'oga', 'opus', 'wma', 'amr',
    ];

    /**
     * Extensiones que delatan un medio de PRENSA.
     *
     * La prensa son diarios y revistas: el material es un PDF del día, las
     * imágenes del escaneo o el texto plano de la edición. No hay grilla de
     * emisión, no hay cadencia: por eso es un tipo de CATÁLOGO y no de
     * entrega (ver `Medio::KINDS_SOLICITABLES`).
     */
    private const DOCUMENT_EXTENSIONS = [
        'pdf', 'jpg', 'jpeg', 'png', 'txt', 'doc', 'docx',
    ];

    /**
     * Segmentos de ruta que NO son material de emisión.
     *
     * `Aplicaciones` guarda los scripts de emisión, la documentación, los
     * tutoriales, la carpeta `99_Multimedia` y la configuración de los
     * puntuales: es software y soporte, no material que la plataforma emite
     * o cataloga. El proyecto ya lo clasifica así en
     * `BackupMappingService::EXCLUDED_PATH_SEGMENTS`.
     *
     * Sin esta exclusión, `Aplicaciones/Radios/scripts/Puntuales/Puntual_conf`
     * (que tiene `Puntual_01.txt`, `Readme.md`) entraría al catálogo como
     * medio de prensa.
     */
    private const EXCLUDED_MEDIA_SEGMENTS = ['Aplicaciones'];

    /**
     * Cuántas carpetas-día se abren un nivel más adentro al muestrear.
     *
     * Acota el costo del nivel anidado (`imagenes/`, `pdf_paginas_ocr/`),
     * que es el único nivel nuevo. El nivel de las carpetas-día NO se
     * acota: recorrerlo entero es lo que garantiza que un canal con
     * carpetas vacías al principio no se pierda del catálogo.
     */
    private const SAMPLE_NESTED_DAY_LIMIT = 3;

    /**
     * Cache del ESCANEO de las raíces (qué outlets hay en disco).
     *
     * Es lo caro —recorrer los árboles de los siete contenedores y las
     * raíces derivadas cuesta ~1 s de disco— y el material no cambia
     * seguido. Los CONTEO no van aquí: se calculan frescos contra la
     * tabla `medios`, así el operador nunca ve un número viejo.
     */
    private const ROOTS_SCAN_CACHE_KEY = 'medios:roots:scan';

    /** TTL del escaneo de raíces, en segundos. */
    private const ROOTS_SCAN_TTL = 1800;

    /** Ruta del árbol de producción cacheada en la instancia (null = no configurado). */
    private ?string $productionRoot = null;

    /** ¿La raíz del árbol de producción ya se consultó? */
    private bool $productionRootResolved = false;

    /** @var array<string,StorageProvider>|null índice de storages por ruta normalizada */
    private ?array $storagePathIndex = null;

    /** @var array<int,StorageProvider>|null storages locales por id */
    private ?array $storagesById = null;

    /** @var array<string,bool>|null medios declarados, por «storage_id|subpath» */
    private ?array $declaredTargets = null;

    /** @var array<string,bool>|null rutas que cubre otro mecanismo de detección */
    private ?array $coveredStoragePaths = null;

    /** @var array<string,list<array<string,mixed>>>|null canales planos por directorio */
    private ?array $flatChannelsByParent = null;

    /** @var Collection<int,StorageProvider>|null storages que son canal plano */
    private ?Collection $flatChannelStorages = null;

    /** @var list<array<string,mixed>>|null propuestas de canales planos */
    private ?array $bootstrapProposals = null;

    /** @var array<string,?string> extensión muestreada por ruta */
    private array $sampleExtensionCache = [];

    /** @var array<string,?string> prefijo de archivo muestreado por ruta */
    private array $sampleFilePrefixCache = [];

    public function __construct(private readonly MountGuard $mountGuard) {}

    // ------------------------------------------------------------------
    // Canales planos (semilla del catálogo)
    // ------------------------------------------------------------------

    /**
     * Storages que son un canal plano: sus carpetas-día cuelgan
     * DIRECTAMENTE del `base_path`, o su material documental cuelga
     * directamente de la raíz.
     *
     * Es una prueba ESTRUCTURAL, no de nombre: el árbol de producción
     * (`30 Television Bk`) tiene carpetas de canal y no días, así que no
     * entra; las aplicaciones y la configuración tampoco. Y evita por
     * completo agregar `mime_type` sobre 1,2 M filas de `files` (medido:
     * 18,9 s).
     *
     * EXCLUYE el árbol de producción del backup (`Disco_D/backup`): es un
     * maestro DISTINTO del que se sirve el módulo (otra bitrate, otra
     * grilla, 13 días de retención y montaje NFS `hard`), y el design lo
     * descarta explícitamente como fuente. `35 Red Mas BK` (storage 131)
     * cuelga de ese árbol y no puede ser un medio.
     *
     * EXCLUYE las rutas bajo `Aplicaciones`: ahí viven los scripts, la
     * documentación y la configuración de los puntuales, que no son
     * material de emisión.
     *
     * @return Collection<int,StorageProvider>
     */
    public function flatChannelStorages(): Collection
    {
        if ($this->flatChannelStorages !== null) {
            return $this->flatChannelStorages;
        }

        return $this->flatChannelStorages = StorageProvider::query()
            ->where('kind', 'local')
            ->where('enabled', true)
            ->where('is_personal', false)
            ->orderBy('name')
            ->get()
            ->filter(function (StorageProvider $storage) {
                $base = rtrim((string) $storage->base_path, '/');

                if ($base === '' || ! is_dir($base)) {
                    return false;
                }

                if ($this->isProductionTree($storage)) {
                    return false;
                }

                if ($this->isExcludedPath($base)) {
                    return false;
                }

                if ($this->mountGuard->isNetworkMountDown($base)) {
                    return false;
                }

                return $this->looksLikeMediaFolder($base);
            })
            ->values();
    }

    /**
     * ¿Este storage vive dentro del árbol de producción del backup?
     *
     * La raíz del árbol es el storage declarado en
     * `config('backups.root_storage_id')` (`30 Television Bk`, base_path
     * `Tcloud/Disco_D/backup`). Todo storage cuya ruta cuelgue de ahí es
     * material de producción: otro maestro, otra cadencia y otra ventana de
     * retención. Este módulo sirve el árbol de ORIGEN.
     */
    public function isProductionTree(StorageProvider $storage): bool
    {
        $rootPath = $this->productionRootPath();
        $base = rtrim((string) $storage->base_path, '/');

        if ($rootPath === null || $base === '') {
            return false;
        }

        return $base === $rootPath || str_starts_with($base . '/', $rootPath . '/');
    }

    /**
     * Ruta base del árbol de producción del backup, o null si no está
     * configurado.
     */
    private function productionRootPath(): ?string
    {
        if ($this->productionRootResolved) {
            return $this->productionRoot;
        }

        // 1) La raíz declarada por configuración (`BACKUP_ROOT_STORAGE_ID`).
        $rootId = config('backups.root_storage_id');
        $root = $rootId === null ? null : StorageProvider::find((int) $rootId);

        // 2) Si no está declarada, se deriva de los datos: la raíz del
        //    árbol de producción es el storage al que apuntan los
        //    `backup_storage_id` de los canales mapeados.
        if ($root === null) {
            $derived = StorageProvider::query()
                ->select('backup_storage_id')
                ->whereNotNull('backup_storage_id')
                ->groupBy('backup_storage_id')
                ->orderByDesc(\Illuminate\Support\Facades\DB::raw('COUNT(*)'))
                ->value('backup_storage_id');

            $root = $derived === null ? null : StorageProvider::find((int) $derived);
        }

        $this->productionRoot = $root === null
            ? null
            : (rtrim((string) $root->base_path, '/') ?: null);
        $this->productionRootResolved = true;

        return $this->productionRoot;
    }

    /**
     * Propuesta de medios para los canales planos.
     *
     * Un canal plano es el storage completo: el medio va con `subpath`
     * vacío. El tipo (TV o radio) se deduce de la extensión de un archivo
     * real del canal.
     *
     * @return list<array{storage_id:int,subpath:string,name:string,region:?string,media_kind:string,declared:bool}>
     */
    public function bootstrapProposals(): array
    {
        if ($this->bootstrapProposals !== null) {
            return $this->bootstrapProposals;
        }

        $declared = $this->declaredTargets();
        $out = [];

        foreach ($this->flatChannelStorages() as $storage) {
            $extension = $this->sampleExtension(rtrim((string) $storage->base_path, '/'));

            if ($extension === null) {
                continue;
            }

            if (in_array($extension, self::AUDIO_EXTENSIONS, true)) {
                $kind = Medio::KIND_RADIO;
            } elseif (in_array($extension, self::VIDEO_EXTENSIONS, true)) {
                $kind = Medio::KIND_TV;
            } elseif (in_array($extension, self::DOCUMENT_EXTENSIONS, true)) {
                $kind = Medio::KIND_PRENSA;
            } else {
                // Material que no es de audio, video ni documento: no es un
                // medio.
                continue;
            }

            $out[] = [
                'storage_id' => $storage->id,
                'subpath' => '',
                'name' => Utf8::repair((string) $storage->name),
                'region' => null,
                'media_kind' => $kind,
                'declared' => isset($declared[$storage->id . '|']),
            ];
        }

        return $this->bootstrapProposals = $out;
    }

    // ------------------------------------------------------------------
    // Raíces de material
    // ------------------------------------------------------------------

    /**
     * Raíces de material: dónde hay medios y qué falta declarar.
     *
     * Hay dos clases de raíz:
     *
     *   - el CONTENEDOR declarado (`folder_layout = grouped_by_subfolder`):
     *     su subárbol lo recorre el escaneo de contenedor, y sus outlets
     *     cuelgan de él con `subpath`;
     *   - la RAÍZ DERIVADA: el directorio que agrupa a los canales planos
     *     de una familia (`Disco_C/television`, `Disco_A/television`…). No
     *     es un storage y no se crea uno: hacerlo indexaría el árbol
     *     completo una segunda vez en `files` (~400.000 filas por los cuatro
     *     directorios de TV).
     *
     * Una raíz derivada solo existe si el directorio NO vive dentro del
     * árbol de un contenedor: las carpetas regionales de un contenedor
     * (`Disco_H/Emisoras/Cundinamarca`) ya están cubiertas por él.
     *
     * LA CACHE ESTÁ PARTIDA EN DOS, y esa es la clave del rendimiento:
     *
     *   - el ESCANEO (qué outlets hay en disco, de qué familia y qué
     *     carpetas quedan huérfanas) es lo caro: ~1 s de disco. Va cacheado
     *     con TTL largo, porque el material no cambia seguido.
     *   - los CONTEO (cuántos están declarados y cuántos pendientes) se
     *     calculan FRESCOS contra la tabla `medios`, que es una consulta
     *     de milisegundos. Así el número que ve el operador nunca está
     *     viejo, aunque el escaneo sí lo esté.
     *
     * `forgetRoots()` invalida el escaneo cuando cambia el terreno (se da de
     * alta un storage, se renombra, se deshabilita).
     *
     * @return list<array{clave:string,storage_id:?int,nombre:string,base_path:string,tipos:list<string>,detectados:int,pendientes:int,pendientes_detalle:list<array<string,mixed>>,huerfanos:list<array{nombre:string,path:string}>,origen:string}>
     */
    public function roots(): array
    {
        $scan = $this->rootsScan();
        $declarados = $this->declaredTargets();

        $out = [];

        foreach ($scan as $root) {
            $pendientes = 0;

            foreach ($root['outlets'] as $outlet) {
                if (! isset($declarados[$outlet[0] . '|' . $outlet[1]])) {
                    $pendientes++;
                }
            }

            $out[] = [
                'clave' => $root['clave'],
                'storage_id' => $root['storage_id'],
                'nombre' => $root['nombre'],
                'base_path' => $root['base_path'],
                'tipos' => $root['tipos'],
                'detectados' => count($root['outlets']),
                'pendientes' => $pendientes,
                'pendientes_detalle' => $this->pendientesDetalle($root),
                'huerfanos' => $root['huerfanos'],
                'origen' => $root['origen'],
            ];
        }

        return $out;
    }

    /**
     * El escaneo de las raíces: qué outlets hay en disco.
     *
     * Cacheado con TTL largo porque es lo caro (~1 s de disco, y hasta
     * decenas de segundos cuando los contenedores están en NFS hard) y el
     * material no cambia seguido.
     *
     * @return list<array{clave:string,storage_id:?int,nombre:string,base_path:string,tipos:list<string>,outlets:list<array{0:int,1:string}>,huerfanos:list<array{nombre:string,path:string}>,origen:string}>
     */
    private function rootsScan(): array
    {
        return Cache::remember(self::ROOTS_SCAN_CACHE_KEY, self::ROOTS_SCAN_TTL, fn () => $this->scanRoots());
    }

    /**
     * Calcula el escaneo de las raíces (toca el disco).
     *
     * @return list<array{clave:string,storage_id:?int,nombre:string,base_path:string,tipos:list<string>,outlets:list<array{0:int,1:string}>,huerfanos:list<array{nombre:string,path:string}>,origen:string}>
     */
    public function scanRoots(): array
    {
        $roots = $this->containerRoots();

        foreach ($this->derivedRoots() as $root) {
            $roots[] = $root;
        }

        return $roots;
    }

    /**
     * Recalcula el escaneo y publica la cache.
     *
     * Lo llama el comando `medios:refresh-roots`, que corre en background:
     * dos de los contenedores están en NFS **hard**, donde un `scandir()`
     * no falla sino que ESPERA, y la pantalla de administración no puede
     * pagar eso.
     *
     * @return list<array<string,mixed>>|null
     */
    public function refreshRoots(): ?array
    {
        $scan = $this->scanRoots();

        Cache::put(self::ROOTS_SCAN_CACHE_KEY, $scan, self::ROOTS_SCAN_TTL);

        return $scan;
    }

    /**
     * Detalle de los outlets pendientes de una raíz derivada.
     *
     * Solo las derivadas lo necesitan: en un contenedor, el botón "Remapear"
     * abre la previsualización que ya los lista.
     *
     * @param array<string,mixed> $root
     * @return list<array<string,mixed>>
     */
    private function pendientesDetalle(array $root): array
    {
        if (($root['origen'] ?? '') !== 'derivada') {
            return [];
        }

        $declarados = $this->declaredTargets();
        $storages = $this->storagesById();
        $out = [];

        foreach ($root['outlets'] as $outlet) {
            [$storageId, $subpath] = $outlet;

            if (isset($declarados[$storageId . '|' . $subpath])) {
                continue;
            }

            $storage = $storages[$storageId] ?? null;

            if ($storage === null) {
                continue;
            }

            $out[] = [
                'storage_id' => (int) $storageId,
                'nombre' => (string) $storage->name,
                'media_kind' => (string) ($root['tipos'][0] ?? Medio::KIND_TV),
                'path' => rtrim((string) $storage->base_path, '/'),
            ];
        }

        return $out;
    }

    /**
     * Invalida la cache de raíces.
     *
     * Se llama cuando cambia el terreno: se declara o se da de baja un
     * medio, y también cuando se crea, renombra o deshabilita un storage
     * (eso cambia qué raíces hay y qué carpetas quedan huérfanas).
     */
    public function forgetRoots(): void
    {
        Cache::forget(self::ROOTS_SCAN_CACHE_KEY);
    }

    /**
     * Raíces que son un storage contenedor.
     *
     * @return list<array{clave:string,storage_id:?int,nombre:string,base_path:string,tipos:list<string>,detectados:int,pendientes:int,pendientes_detalle:list<array<string,mixed>>,huerfanos:list<array{nombre:string,path:string}>,origen:string}>
     */
    private function containerRoots(): array
    {
        $out = [];
        $flatByParent = $this->flatChannelsByParent();

        foreach (StorageProvider::query()
            ->where('kind', 'local')
            ->where('folder_layout', 'grouped_by_subfolder')
            ->orderBy('name')
            ->get() as $container) {
            $base = rtrim((string) $container->base_path, '/');
            $proposals = $this->detectSubchannels($container);

            // Los canales planos que cuelgan de este mismo directorio son
            // outlets de la raíz: el escaneo de contenedor los salta (tiene
            // storage propio) pero el operador los tiene que ver aquí.
            $planos = $flatByParent[$base] ?? [];

            $todos = array_merge(
                array_column($proposals, 'media_kind'),
                array_column($planos, 'media_kind'),
            );

            // Lo que la raíz ya propone como outlet no es un huérfano: lo
            // que queda son carpetas con material que no tienen storage.
            $cubiertos = [];
            $storages = $this->storagesById();

            foreach ($proposals as $propuesta) {
                $target = $storages[$propuesta['target_storage_id']] ?? null;

                if ($target === null) {
                    continue;
                }

                $cubiertos[] = rtrim((string) $target->base_path, '/')
                    . ($propuesta['target_subpath'] === '' ? '' : '/' . $propuesta['target_subpath']);
            }

            $out[] = [
                'clave' => 'contenedor:' . $container->id,
                'storage_id' => (int) $container->id,
                'nombre' => (string) $container->name,
                'base_path' => (string) $container->base_path,
                'tipos' => array_values(array_unique($todos)),
                'outlets' => array_merge(
                    array_map(
                        fn (array $p) => [(int) $p['target_storage_id'], (string) $p['target_subpath']],
                        $proposals,
                    ),
                    array_map(
                        fn (array $p) => [(int) $p['storage_id'], (string) $p['subpath']],
                        $planos,
                    ),
                ),
                'huerfanos' => $this->orphanChannels($base, $cubiertos),
                'origen' => 'contenedor',
            ];
        }

        return $out;
    }

    /**
     * Raíces derivadas: directorios que agrupan canales planos.
     *
     * @return list<array{clave:string,storage_id:?int,nombre:string,base_path:string,tipos:list<string>,outlets:list<array{0:int,1:string}>,huerfanos:list<array{nombre:string,path:string}>,origen:string}>
     */
    private function derivedRoots(): array
    {
        $porPadre = $this->flatChannelsByParent();
        $contenedores = $this->containerBasePaths();
        $out = [];

        foreach ($porPadre as $padre => $propuestas) {
            // Dentro del árbol de un contenedor: ese contenedor ya lo cubre.
            if ($this->isInsideAny($padre, $contenedores)) {
                continue;
            }

            $out[] = [
                'clave' => 'derivada:' . $padre,
                'storage_id' => null,
                'nombre' => basename($padre),
                'base_path' => $padre,
                'tipos' => array_values(array_unique(array_column($propuestas, 'media_kind'))),
                'outlets' => array_map(
                    fn (array $p) => [(int) $p['storage_id'], (string) $p['subpath']],
                    $propuestas,
                ),
                'huerfanos' => $this->orphanChannels($padre),
                'origen' => 'derivada',
            ];
        }

        return $out;
    }

    /**
     * Canales planos agrupados por el directorio que los contiene.
     *
     * @return array<string,list<array<string,mixed>>>
     */
    private function flatChannelsByParent(): array
    {
        if ($this->flatChannelsByParent !== null) {
            return $this->flatChannelsByParent;
        }

        $porPadre = [];
        $storages = $this->storagesById();

        foreach ($this->bootstrapProposals() as $propuesta) {
            $storage = $storages[$propuesta['storage_id']] ?? null;
            $base = rtrim((string) ($storage?->base_path ?? ''), '/');

            if ($base === '') {
                continue;
            }

            $porPadre[dirname($base)][] = $propuesta;
        }

        return $this->flatChannelsByParent = $porPadre;
    }

    /**
     * Carpetas con material de medio que NO son un storage y NO son un
     * outlet de esta raíz.
     *
     * Es el caso de los canales que existen en disco pero no se pueden
     * declarar: sin storage no hay dónde anclarlos. El sistema NO los crea
     * —quién ve un storage nuevo es una decisión de negocio— pero los
     * reporta con su path exacto para que el operador decida.
     *
     * @param list<string> $excluded rutas físicas que la raíz ya cubre
     * @return list<array{nombre:string,path:string}>
     */
    private function orphanChannels(string $dir, array $excluded = []): array
    {
        if (! is_dir($dir)) {
            return [];
        }

        $index = $this->storagePathIndex();
        $excluded = array_map('strtolower', $excluded);
        $out = [];

        foreach ($this->childDirectories($dir) as $child) {
            if ($this->isDenied($child)) {
                continue;
            }

            $full = $dir . '/' . $child;

            // Es un storage: no es un huérfano.
            if (isset($index[strtolower($full)])) {
                continue;
            }

            // La raíz ya lo propone como outlet: no es un huérfano.
            if (in_array(strtolower($full), $excluded, true)) {
                continue;
            }

            if (! $this->looksLikeMediaFolder($full)) {
                continue;
            }

            $out[] = ['nombre' => $child, 'path' => $full];
        }

        return $out;
    }

    /**
     * Rutas base de los storages contenedor.
     *
     * @return array<string,bool>
     */
    private function containerBasePaths(): array
    {
        return StorageProvider::query()
            ->where('kind', 'local')
            ->where('folder_layout', 'grouped_by_subfolder')
            ->get(['base_path'])
            ->mapWithKeys(function (StorageProvider $storage) {
                $base = rtrim((string) $storage->base_path, '/');

                return $base === '' ? [] : [$base => true];
            })
            ->all();
    }

    /**
     * ¿La ruta está dentro de (o es) alguna de las rutas dadas?
     *
     * @param array<string,bool> $paths
     */
    private function isInsideAny(string $path, array $paths): bool
    {
        $path = rtrim($path, '/');

        foreach (array_keys($paths) as $base) {
            if ($path === $base || str_starts_with($path . '/', $base . '/')) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------
    // Complemento no asignado
    // ------------------------------------------------------------------

    /**
     * Medios que el usuario NO tiene asignados: el catálogo del módulo.
     *
     * EXCEPCIÓN: el ADMIN ve el catálogo COMPLETO. Tiene por definición
     * acceso a todo (y de hecho `00 Discos`, la raíz del árbol, entre sus
     * permisos), así que el filtro de complemento le dejaría el catálogo
     * vacío — un módulo que no muestra nada. Para el admin el módulo es una
     * herramienta de emisión de entregas con registro contable, no una
     * petición de material ajeno.
     *
     * EL FILTRO DE TIPO SE APLICA ANTES DE LA EXCEPCIÓN DEL ADMIN: la
     * prensa no es solicitable para nadie, admin incluido. Es material
     * atómico —un PDF fechado o una carpeta de día— y la entrega de este
     * módulo se valida contra una grilla de slots que la prensa no tiene.
     *
     * @return Collection<int,Medio>
     */
    public function availableFor(User $user): Collection
    {
        $medios = Medio::query()
            ->with('storage')
            ->solicitables()
            ->orderBy('name')
            ->get();

        if ($medios->isEmpty()) {
            return $medios;
        }

        if ($user->isAdmin()) {
            return $medios->values();
        }

        $assigned = $this->assignedBasePaths($user);

        if ($assigned === []) {
            return $medios->values();
        }

        return $medios
            ->reject(fn (Medio $medio) => $this->isAssignedTo($medio, $assigned))
            // El árbol de producción no es fuente de este módulo: ni
            // siquiera debe aparecer en el catálogo del cliente.
            ->reject(function (Medio $medio) {
                $storage = $medio->storage;

                return $storage !== null && $this->isProductionTree($storage);
            })
            ->values();
    }

    /**
     * Rutas base de los storages donde el usuario tiene lectura.
     *
     * Los storages con `base_path` vacío se descartan: son rutas rotas y no
     * deben hacer de ancestro universal (el prefijo vacío matchearía todo).
     *
     * @return list<string>
     */
    public function assignedBasePaths(User $user): array
    {
        return $user->userStorages()
            ->with('storageProvider')
            ->get()
            ->map(function ($userStorage) {
                $path = (string) ($userStorage->storageProvider?->base_path ?? '');
                return $path === '' ? null : rtrim($path, '/');
            })
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * ¿El usuario ya tiene este medio?
     *
     * Un medio está asignado si algún storage donde el usuario tiene lectura
     * es el medio mismo o un ANCESTRO de su ruta física. El caso inverso
     * (el usuario tiene un sub-canal, no el medio completo) NO cuenta: el
     * medio completo sigue siendo material que no tiene.
     *
     * @param list<string> $assignedPaths
     */
    public function isAssignedTo(Medio $medio, array $assignedPaths): bool
    {
        $path = $medio->physicalPath();

        if ($path === '') {
            return false;
        }

        foreach ($assignedPaths as $base) {
            if ($path === $base) {
                return true;
            }

            // La comparación exige la barra final: `/discos/canal` no puede
            // hacer de ancestro de `/discos/canal2`.
            if (str_starts_with($path . '/', $base . '/')) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------
    // Detección de sub-canales
    // ------------------------------------------------------------------

    /**
     * Propuesta de medio para un sub-canal detectado.
     *
     * El destino NO es necesariamente el contenedor. Si el canal ya tiene un
     * storage propio (`Antioquia/BLU` → storage 72 "12 Blu Medellin"), ese
     * storage es el dueño de la ruta física y de sus filas en `files`: el
     * medio se declara sobre él, no sobre el contenedor. Declararlo sobre el
     * contenedor crearía una TERCERA identidad para el mismo árbol.
     *
     * @param array<string,bool> $declared
     * @return array{subpath:string,target_storage_id:int,target_subpath:string,name:string,region:?string,media_kind:string,declared:bool,is_storage:bool}
     */
    private function proposal(StorageProvider $storage, string $subpath, array $declared): array
    {
        $channelPath = rtrim((string) $storage->base_path, '/') . '/' . trim($subpath, '/');
        [$targetStorageId, $targetSubpath, $isStorage] = $this->resolveTarget($storage, $subpath);
        $clave = $targetStorageId . '|' . $targetSubpath;
        $yaDeclarado = $declared[$clave] ?? null;

        // El nombre propuesto sale de leer un archivo del canal (el prefijo
        // del nombre: `06_blu_medellin`). Eso es un recorrido de disco.
        //
        // Si el outlet YA está declarado, el nombre ya está en la base de
        // datos: se usa ese y se ahorra el recorrido. Solo los outlets
        // pendientes —los pocos que el operador va a declarar— lo pagan.
        if ($yaDeclarado !== null && isset($yaDeclarado['name'])) {
            $proposed = ['name' => $yaDeclarado['name'], 'region' => $yaDeclarado['region']];
        } else {
            $proposed = $this->proposeName($subpath, $this->sampleFilePrefix($channelPath));
        }

        $mediaKind = $this->detectKind($storage, $subpath);

        // La prensa no tiene región: la carpeta que agrupa a los outlets es
        // una categoría editorial (`Revista`), no un departamento. Ponerla
        // como región haría que el catálogo mostrara "Prensa: Espectador" o
        // "Revista: Semana", que no significan nada.
        if ($mediaKind === Medio::KIND_PRENSA) {
            $proposed['region'] = null;
        }

        return [
            'subpath' => $subpath,
            'target_storage_id' => $targetStorageId,
            'target_subpath' => $targetSubpath,
            'name' => $proposed['name'],
            'region' => $proposed['region'],
            'media_kind' => $mediaKind,
            'declared' => $yaDeclarado !== null,
            'is_storage' => $isStorage,
        ];
    }

    /**
     * Resuelve el storage donde debe declararse el medio de un sub-canal.
     *
     * Tres casos, en orden de precisión:
     *
     *   1. El outlet ES un storage: ese storage es el dueño de la ruta
     *      física y de sus filas en `files`. El medio va sobre él, con
     *      `subpath` vacío.
     *   2. El outlet está DENTRO de otro storage: ese storage es el dueño
     *      de la ruta física y el medio va sobre él con la ruta interna
     *      RELATIVA. Sin este caso, `Revista/Semana` visto desde la raíz
     *      `Disco_C/Prensa` y `Semana` visto desde la raíz `Revista`
     *      serían dos medios distintos para la misma carpeta.
     *   3. Ninguno de los dos: el medio va sobre el contenedor con la ruta
     *      interna completa.
     *
     * @return array{0:int,1:string,2:bool} [storage_id, subpath, ¿era storage propio?]
     */
    public function resolveTarget(StorageProvider $container, string $subpath): array
    {
        $subpath = trim($subpath, '/');

        if ($subpath === '') {
            return [$container->id, '', false];
        }

        $physical = rtrim((string) $container->base_path, '/') . '/' . $subpath;
        $owner = $this->storagePathIndex()[strtolower($physical)] ?? null;

        if ($owner !== null && $owner->id !== $container->id) {
            // El canal ya es un storage: ese storage es el dueño de la ruta
            // física y de sus filas en `files`.
            return [$owner->id, '', true];
        }

        $ancestor = $this->owningAncestor($container, $physical);

        if ($ancestor !== null) {
            return [$ancestor[0], $ancestor[1], false];
        }

        return [$container->id, $subpath, false];
    }

    /**
     * Storage que CONTIENE la ruta física, con la ruta interna relativa.
     *
     * Busca el ancestro más profundo (el de prefijo más largo) que sea un
     * storage declarado. Devuelve `[storage_id, ruta_relativa]`.
     *
     * Solo se consideran los ancestros que están DENTRO del contenedor: un
     * ancestro del contenedor no es dueño de lo que hay dentro de él. Si
     * `Disco_C/Prensa` contiene al storage `Revista`, el outlet `Semana`
     * que cuelga de `Revista` se declara sobre `Revista` (no sobre
     * `Disco_C/Prensa`), y `Semana` que cuelga directamente de `Disco_C/Prensa`
     * se declara sobre `Disco_C/Prensa`.
     *
     * @return array{0:int,1:string}|null
     */
    private function owningAncestor(StorageProvider $container, string $physical): ?array
    {
        $containerBase = strtolower(rtrim((string) $container->base_path, '/'));
        $normalized = strtolower(rtrim($physical, '/'));
        $segments = explode('/', $normalized);
        $index = $this->storagePathIndex();

        // De más largo a más corto: gana el ancestro más específico.
        for ($i = count($segments) - 1; $i > 0; $i--) {
            $prefix = implode('/', array_slice($segments, 0, $i));

            if (! str_starts_with($prefix, $containerBase . '/')) {
                continue;
            }

            $owner = $index[$prefix] ?? null;

            if ($owner === null || $owner->id === (int) $container->id) {
                continue;
            }

            $relative = trim(substr(rtrim($physical, '/'), strlen($prefix)), '/');

            return [$owner->id, $relative];
        }

        return null;
    }

    /**
     * Índice de storages locales por ruta física normalizada.
     *
     * Se arma UNA vez por instancia y se reutiliza: la resolución de
     * destino la consulta por cada outlet detectado. Antes se llamaba a
     * `StorageProvider::findByNormalizedPath()` en cada outlet, y eso eran
     * 158 consultas en una sola carga de la pantalla.
     *
     * Es EQUIVALENTE a `findByNormalizedPath()`: mismo `kind`, mismo filtro
     * de `duplicate_of_storage_id` y, cuando hay varios storages con la
     * misma ruta, gana el de MENOR `id` (orden de inserción). Sin el
     * `orderBy` el resultado dependía del plan de PostgreSQL.
     *
     * @return array<string,StorageProvider>
     */
    private function storagePathIndex(): array
    {
        if ($this->storagePathIndex !== null) {
            return $this->storagePathIndex;
        }

        $index = [];

        $storages = StorageProvider::query()
            ->where('kind', 'local')
            ->whereNull('duplicate_of_storage_id')
            ->whereNotNull('base_path')
            ->orderBy('id')
            ->get();

        foreach ($storages as $storage) {
            $base = strtolower(rtrim((string) $storage->base_path, '/'));

            if ($base === '') {
                continue;
            }

            // El de menor id gana: `orderBy('id')` + no sobrescribir.
            $index[$base] ??= $storage;
        }

        return $this->storagePathIndex = $index;
    }

    /**
     * Storages locales por id, para no consultarlos uno por uno.
     *
     * @return array<int,StorageProvider>
     */
    private function storagesById(): array
    {
        if ($this->storagesById !== null) {
            return $this->storagesById;
        }

        $this->storagesById = StorageProvider::query()
            ->where('kind', 'local')
            ->get()
            ->keyBy('id')
            ->all();

        return $this->storagesById;
    }

    /**
     * Rutas cuyo contenido lo cubre otro mecanismo de detección.
     *
     * Son las rutas que el escaneo de un contenedor NO debe proponer,
     * porque otro mecanismo ya las proposes con la MISMA identidad:
     *
     *   - los contenedores (`folder_layout = grouped_by_subfolder`): su
     *     subárbol lo recorre su propio escaneo de contenedor;
     *   - los canales planos con material: los propone el bootstrap.
     *
     * Un canal con storage propio pero SIN material (carpetas de día
     * vacías) NO está en este conjunto: nadie más lo propone, y saltarlo
     * lo haría desaparecer del catálogo.
     *
     * @return array<string,bool> ruta normalizada => true
     */
    private function coveredStoragePaths(): array
    {
        if ($this->coveredStoragePaths !== null) {
            return $this->coveredStoragePaths;
        }

        $covered = [];

        foreach (StorageProvider::query()
            ->where('kind', 'local')
            ->where('folder_layout', 'grouped_by_subfolder')
            ->get() as $storage) {
            $base = strtolower(rtrim((string) $storage->base_path, '/'));

            if ($base !== '') {
                $covered[$base] = true;
            }
        }

        foreach ($this->flatChannelStorages() as $storage) {
            $base = rtrim((string) $storage->base_path, '/');

            if ($base === '' || $this->sampleExtension($base) === null) {
                continue;
            }

            $covered[strtolower($base)] = true;
        }

        return $this->coveredStoragePaths = $covered;
    }

    /**
     * Detecta los canales que viven dentro de un storage contenedor.
     *
     * Recorre el árbol del contenedor buscando carpetas cuyas subcarpetas
     * directas sean días `DDMMYYYY` válidos: eso es un canal. Lo que no es un
     * canal se sigue bajando, porque puede ser una región (`RD1/Antioquia`)
     * o una familia de variantes (`Radios/Bogota/TROPICANA_REGIONAL`).
     *
     * La profundidad está acotada a propósito: los layouts conocidos son de
     * 1 y 2 niveles, y el tercer nivel aparece en `TROPICANA_REGIONAL`.
     *
     * @return list<array{subpath:string,target_storage_id:int,target_subpath:string,name:string,region:?string,media_kind:string,declared:bool,is_storage:bool}>
     */
    public function detectSubchannels(StorageProvider $storage): array
    {
        $base = rtrim((string) $storage->base_path, '/');

        if ($base === '' || ! is_dir($base)) {
            return [];
        }

        // Los exports son `hard`: un `stat()` sobre un montaje caído deja el
        // proceso esperando. La guarda va ANTES de tocar el disco.
        if ($this->mountGuard->isNetworkMountDown($base)) {
            Log::warning('medios.detect_mount_detached', [
                'storage_id' => $storage->id,
                'base_path' => $base,
                'mount_point' => $this->mountGuard->enclosingNetworkMount($base),
            ]);

            return [];
        }

        $declared = $this->declaredTargets();
        $out = [];

        $this->collectChannels($storage, $base, '', 1, $declared, $out, $this->coveredStoragePaths());

        return $out;
    }

    /**
     * Recorre un nivel del contenedor y acumula los canales que encuentre.
     *
     * @param array<string,bool> $declared
     * @param array<string,bool> $coveredPaths rutas que cubre otro mecanismo
     * @param list<array{subpath:string,target_storage_id:int,target_subpath:string,name:string,region:?string,media_kind:string,declared:bool,is_storage:bool}> $out
     */
    private function collectChannels(
        StorageProvider $storage,
        string $base,
        string $relative,
        int $depth,
        array $declared,
        array &$out,
        array $coveredPaths = [],
    ): void {
        if ($depth > self::MAX_DEPTH) {
            return;
        }

        foreach ($this->childDirectories($base . '/' . $relative) as $child) {
            if ($this->isDenied($child)) {
                continue;
            }

            $childPath = $relative === '' ? $child : $relative . '/' . $child;
            $childFull = $base . '/' . $childPath;

            // El subárbol lo cubre otro mecanismo (su propio escaneo de
            // contenedor o el bootstrap de canales planos). Proponerlo desde
            // acá daría una segunda identidad para la misma carpeta física.
            if (isset($coveredPaths[strtolower($childFull)])) {
                continue;
            }

            if ($this->looksLikeMediaFolder($childFull)) {
                $out[] = $this->proposal($storage, $childPath, $declared);
                continue;
            }

            // No es un canal: puede ser una región o una familia de
            // variantes. Se sigue bajando.
            $this->collectChannels($storage, $base, $childPath, $depth + 1, $declared, $out, $coveredPaths);
        }
    }

    /**
     * ¿La carpeta padre es la MARCA (y la hoja el dial), o es la REGIÓN?
     *
     * La evidencia es el NOMBRE DEL ARCHIVO que escribe el grabador, que es
     * la única fuente que dice qué es cada cosa:
     *
     *     Antioquia/La_Fm      -> 09_la_fm_antioquia      padre al FINAL  -> REGION
     *     TROPICANA_REGIONAL/  -> tropicanabarranquilla    padre al INICIO -> MARCA
     *       barranquilla
     *
     * Cuando el padre está al final del prefijo, la hoja es la emisora y el
     * padre la región ("La Fm de Antioquia"). Cuando el padre está al
     * principio, la hoja es el DIAL y el padre la marca ("Tropicana
     * Barranquilla"): el nombre visible debe llevar la marca, o doce
     * emisoras distintas se leerían como departamentos sueltos.
     */
    private function parentLooksLikeBrand(string $parent, string $leaf, string $prefijoArchivo): bool
    {
        $limpiar = function (string $texto): string {
            $texto = $this->normalizarParaComparar($texto);

            return preg_replace('/^[0-9]+/', '', $texto) ?? $texto;
        };

        $padre = $limpiar($parent);
        $hoja = $limpiar($leaf);
        $prefijo = $limpiar($prefijoArchivo);

        if ($padre === '' || $prefijo === '') {
            return false;
        }

        // 0) Si el padre es una región conocida, NO es marca. Es la señal
        //    más fuerte: "Cundinamarca/Punto5" es Punto5 de Cundinamarca,
        //    por más que el archivo se llame "11_cundinamarca_punto5".
        $marcaSinSufijo = preg_replace('/(regional|nacional)$/', '', $padre) ?? $padre;

        if (in_array($marcaSinSufijo, self::REGIONES, true)) {
            return false;
        }

        // 1) El padre aparece al FINAL del prefijo: es la REGIÓN que el
        //    grabador puso detrás del nombre del canal.
        //    ("11_cundinamarca_punto5" termina en "cundinamarca")
        if (str_ends_with($prefijo, $padre)) {
            return false;
        }

        // 2) El padre ABRE el prefijo y la hoja lo cierra: MARCA + dial.
        //    ("tropicanabarranquilla": abre "tropicana", cierra "barranquilla")
        $marca = preg_replace('/(regional|nacional)$/', '', $padre) ?? $padre;

        if ($marca !== '' && str_starts_with($prefijo, $marca) && str_ends_with($prefijo, $hoja)) {
            return true;
        }

        // 3) El padre abre el prefijo pero la hoja no lo cierra
        //    ("tropicana" + "barranquilla" con la hoja en otro orden): se
        //    exige que el padre no sea un departamento conocido para no
        //    inventar marcas.
        if ($marca !== '' && str_starts_with($prefijo, $marca) && ! str_ends_with($prefijo, $marca)) {
            return true;
        }

        return false;
    }

    /**
     * Nombre visible de una emisora cuya carpeta padre es la marca.
     *
     * `TROPICANA_REGIONAL/barranquilla` -> "Tropicana Barranquilla".
     * La marca sale de la carpeta con una grafía legible y el dial se
     * capitaliza palabra por palabra.
     */
    private function nombreDeMarca(string $parent, string $leaf): string
    {
        $marca = $this->humanize($parent);

        // "REGIONAL" y "NACIONAL" describen el alcance de la carpeta, no la
        // marca: "TROPICANA REGIONAL" se lee "Tropicana".
        $marca = preg_replace('/\b(REGIONAL|NACIONAL)\b/i', '', $marca) ?? $marca;
        $marca = trim(preg_replace('/\s+/', ' ', $marca) ?? $marca);

        if ($marca === '') {
            return $this->titulo($leaf);
        }

        // El nombre del archivo ya trae la marca: si el dial la repite, no
        // se duplica.
        $dial = $this->titulo($leaf);

        if (mb_stripos($this->normalizarParaComparar($dial), $this->normalizarParaComparar($marca)) === 0) {
            return $this->titulo($dial);
        }

        return $this->titulo($marca) . ' ' . $dial;
    }

    /**
     * Capitaliza cada palabra sin cambiar las mayúsculas internas.
     */
    private function titulo(string $texto): string
    {
        $texto = trim($this->humanize($texto));

        if ($texto === '') {
            return '';
        }

        // Si el nombre ya tiene mayúsculas mezcladas (una marca como
        // "BLURADIO"), se respeta tal cual.
        if (preg_match('/[A-Z]/', $texto) && ! preg_match('/^[A-Z\s]+$/', $texto)) {
            return $texto;
        }

        return mb_convert_case(mb_strtolower($texto), MB_CASE_TITLE, 'UTF-8');
    }

    /**
     * Región por defecto de un medio que no la trae de su ruta.
     *
     * Tres casos reales del sistema, deducibles de la ruta física del
     * storage:
     *
     *  1. Emisora de la capital: su storage vive bajo `Radios/Bogota`
     *     (`01 Radio FM Bogota`, y los sub-canales de `01 Emisoras 01` como
     *     CANDELA, LA X, LOS 40). La carpeta Bogotá ES la sectorización.
     *  2. Canal de TV nacional: su storage es un canal suelto de
     *     `television` (`01 Caracol Tv`, `02 RCN Tv`). Son señales de
     *     cobertura nacional, no de un departamento.
     *  3. Canal suelto dentro de un contenedor regional
     *     (`RD1/Antioquia/CamaraFm`): la región es el segmento anterior.
     *
     * Los CONTENEDORES (`folder_layout = grouped_by_subfolder`) quedan
     * fuera: un contenedor de regionales no es "de Colombia".
     */
    public function regionPorDefecto(StorageProvider $storage, string $subpath = ''): ?string
    {
        $base = (string) $storage->base_path;

        if ($base === '') {
            return null;
        }

        // 1) Emisora de Bogotá.
        if (preg_match('#/Radios/Bogota(/|$)#i', $base) === 1) {
            return 'Bogotá';
        }

        // 1b) Canal suelto dentro de un contenedor regional.
        if (trim($subpath, '/') === ''
            && preg_match('#/(RD\d+|Emisoras)/([^/]+)/[^/]+$#i', rtrim($base, '/'), $m) === 1) {
            return $this->nombreRegion($m[2]);
        }

        // 2) Canal de TV nacional.
        $esContenedor = $storage->folder_layout === 'grouped_by_subfolder';

        if (trim($subpath, '/') === ''
            && ! $esContenedor
            && preg_match('#/television/[^/]+$#i', rtrim($base, '/')) === 1
            && preg_match('#/(RD\d+|Emisoras|Radios)(/|$)#i', $base) !== 1) {
            return 'Colombia';
        }

        return null;
    }

    /**
     * Nombre legible de una región a partir del nombre de la carpeta.
     *
     * `Valle_Cauca` -> "Valle del Cauca".
     */
    private function nombreRegion(string $carpeta): string
    {
        $region = $this->humanize($carpeta);
        $clave = $this->normalizarParaComparar($region);

        $conocidas = [
            'vallecauca' => 'Valle del Cauca',
            'nortedesantander' => 'Norte de Santander',
            'norsantander' => 'Norte de Santander',
            'santamarta' => 'Santa Marta',
            'bogota' => 'Bogotá',
            'narino' => 'Nariño',
            'choco' => 'Chocó',
            'caqueta' => 'Caquetá',
            'guajira' => 'La Guajira',
            'laguajira' => 'La Guajira',
            'boyaca' => 'Boyacá',
            'cordoba' => 'Córdoba',
        ];

        if (isset($conocidas[$clave])) {
            return $conocidas[$clave];
        }

        return $this->titulo($region);
    }

    /**
     * Normaliza para comparar nombres de carpeta con prefijos de archivo:
     * sin acentos, sin números de orden, sin separadores.
     */
    private function normalizarParaComparar(string $texto): string
    {
        $texto = mb_strtolower(trim($texto));

        // "é" -> "e": los nombres de archivo del grabador a veces traen
        // acentos y la carpeta no, o al revés.
        $texto = strtr($texto, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        ]);

        $texto = preg_replace('/[^a-z0-9]+/', '', $texto) ?? $texto;

        // El prefijo numérico de orden ("09_la_fm") no es parte del nombre.
        return preg_replace('/^[0-9]+/', '', $texto) ?? $texto;
    }

    /**
     * Prefijo del nombre de archivo que escribe el grabador en un canal.
     *
     * Devuelve, por ejemplo, `09_la_fm_antioquia` o `tropicanabarranquilla`.
     * Es la evidencia de qué es cada carpeta.
     */
    private function sampleFilePrefix(string $channelPath): ?string
    {
        if (array_key_exists($channelPath, $this->sampleFilePrefixCache)) {
            return $this->sampleFilePrefixCache[$channelPath];
        }

        return $this->sampleFilePrefixCache[$channelPath] = $this->readSampleFilePrefix($channelPath);
    }

    /**
     * Prefijo del nombre del primer archivo con formato de grabación.
     *
     * Devuelve, por ejemplo, `09_la_fm_antioquia` o `tropicanabarranquilla`.
     * Es la evidencia de qué es cada cosa.
     */
    private function readSampleFilePrefix(string $channelPath): ?string
    {
        if (! is_dir($channelPath)) {
            return null;
        }

        $days = array_values(array_filter($this->childDirectories($channelPath), fn (string $d) => preg_match('/^\d{8}$/', $d)));
        sort($days);

        foreach ($days as $day) {
            $dir = $channelPath . '/' . $day;
            $entries = @scandir($dir);

            if ($entries === false) {
                continue;
            }

            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || ! is_file($dir . '/' . $entry)) {
                    continue;
                }

                if (preg_match('/^(.*?)_([0-9]{8})_([0-9]{6})\.[a-z0-9]+$/i', $entry, $m)) {
                    return $m[1];
                }
            }
        }

        return null;
    }

    /**
     * Nombre y región propuestos para un sub-canal.
     *
     * La región desambigua los homónimos: `Antioquia/Caracol` y
     * `Radios/Bogota/CARACOL` son dos emisoras distintas. Sin carpeta
     * regional no hay región que inferir: el nombre queda como el de la
     * carpeta y el administrador lo edita si hace falta.
     *
     * @return array{name:string,region:?string}
     */
    public function proposeName(string $subpath, ?string $prefijoArchivo = null): array
    {
        $subpath = trim($subpath, '/');

        // Sin subpath el medio ES el storage: no hay carpeta que interpretar
        // y el nombre lo pone quien declara (el nombre del storage).
        if ($subpath === '') {
            return ['name' => '', 'region' => null];
        }

        $segments = array_values(array_filter(explode('/', $subpath)));
        $channel = (string) array_pop($segments);
        $parent = $segments === [] ? null : (string) end($segments);

        // Sin padre no hay nada que decidir: la hoja es el canal.
        if ($parent === null) {
            return [
                'name' => $this->humanize($channel),
                'region' => null,
            ];
        }

        // Con evidencia del archivo y padre que parece la MARCA, la hoja es
        // el dial y el nombre visible lleva la marca: "Tropicana
        // Barranquilla". Si no hay evidencia, se mantiene el criterio de
        // región (el padre es el departamento).
        if ($prefijoArchivo !== null && $this->parentLooksLikeBrand($parent, $channel, $prefijoArchivo)) {
            // La marca es el padre sin el sufijo de la carpeta
            // ("TROPICANA_REGIONAL" -> "Tropicana") y con la grafía del
            // nombre de la emisora, que es la que el cliente reconoce.
            return [
                'name' => $this->nombreDeMarca($parent, $channel),
                'region' => null,
            ];
        }

        return [
            'name' => $this->humanize($channel),
            'region' => $parent,
        ];
    }

    /**
     * Declara un medio. No toca `storage_providers` ni `files`.
     *
     * Si el medio ya existe y está dado de baja, se reactiva: el índice
     * único es parcial (`activo = true`), así que una fila apagada no
     * bloquea el alta.
     */
    public function declare(
        StorageProvider $storage,
        string $subpath,
        ?string $name = null,
        ?string $region = null,
        ?string $mediaKind = null,
    ): Medio {
        $subpath = trim($subpath, '/');
        $proposed = $this->proposeName($subpath);

        if ($this->isProductionTree($storage)) {
            throw new \InvalidArgumentException(
                'Un medio no puede declararse sobre el árbol de producción del backup.'
            );
        }

        if ($storage->is_personal) {
            throw new \InvalidArgumentException(
                'Un medio no puede declararse sobre un storage personal.'
            );
        }

        if (! $storage->enabled) {
            throw new \InvalidArgumentException(
                'Un medio no puede declararse sobre un storage deshabilitado.'
            );
        }

        $medio = Medio::query()
            ->where('storage_id', $storage->id)
            ->where('subpath', $subpath)
            ->first();

        if ($medio === null) {
            $medio = new Medio();
            $medio->storage_id = $storage->id;
            $medio->subpath = $subpath;
        }

        $medio->name = $name !== null && trim($name) !== '' ? trim($name) : $proposed['name'];
        $medio->region = $region !== null ? $region : $proposed['region'];
        $medio->media_kind = $mediaKind !== null && in_array($mediaKind, Medio::KINDS, true)
            ? $mediaKind
            : ($medio->media_kind ?? $this->detectKind($storage, $subpath));
        $medio->activo = true;
        $medio->save();

        // NO se invalida la cache de raíces: el escaneo es lo que hay en
        // DISCO (qué outlets existen), no lo que está declarado. Los
        // pendientes se calculan frescos contra la tabla `medios`.

        return $medio->refresh();
    }

    /**
     * ¿Este sub-canal ya está declarado como medio?
     *
     * La clave es el DESTINO del medio (`storage_id|subpath`), no el
     * subpath dentro del contenedor: un canal que ya tiene storage propio se
     * declara sobre ese storage, con subpath vacío.
     */
    public function isDeclared(StorageProvider $storage, string $subpath): bool
    {
        [$targetId, $targetSubpath] = $this->resolveTarget($storage, $subpath);

        return isset($this->declaredTargets()[$targetId . '|' . $targetSubpath]);
    }

    /**
     * Medios ya declarados, indexados por su destino.
     *
     * @return array<string,bool> "storage_id|subpath" => declarado
     */
    /**
     * Medios declarados, por «storage_id|subpath».
     *
     * El valor lleva el nombre y la región del medio declarado: un outlet
     * ya declarado no necesita que se vuelva a leer el disco para saber
     * cómo se llama.
     *
     * @return array<string,array{name:string,region:?string}>
     */
    private function declaredTargets(): array
    {
        if ($this->declaredTargets !== null) {
            return $this->declaredTargets;
        }

        return $this->declaredTargets = Medio::query()
            ->where('activo', true)
            ->get(['storage_id', 'subpath', 'name', 'region'])
            ->mapWithKeys(fn (Medio $medio) => [
                $medio->storage_id . '|' . $medio->subpath => [
                    'name' => (string) $medio->name,
                    'region' => $medio->region,
                ],
            ])
            ->all();
    }

    /**
     * Deduce la familia del medio: TV, radio o prensa.
     *
     * La señal primaria es la EXTENSIÓN de un archivo real del canal: el
     * disco es la verdad, y un `.m4a` no es un `.mp4` por mucho que el
     * catálogo diga otra cosa. Si no hay archivo que muestre (canal recién
     * creado, por ejemplo), se cae al mime dominante del storage.
     */
    private function detectKind(StorageProvider $storage, string $subpath): string
    {
        $base = rtrim((string) $storage->base_path, '/');
        $channelPath = $subpath === '' ? $base : $base . '/' . trim($subpath, '/');

        $extension = $this->sampleExtension($channelPath);

        if ($extension !== null) {
            if (in_array($extension, self::AUDIO_EXTENSIONS, true)) {
                return Medio::KIND_RADIO;
            }

            if (in_array($extension, self::VIDEO_EXTENSIONS, true)) {
                return Medio::KIND_TV;
            }

            if (in_array($extension, self::DOCUMENT_EXTENSIONS, true)) {
                return Medio::KIND_PRENSA;
            }
        }

        // Sin archivo que muestre: si la carpeta tiene material documental,
        // es prensa aunque el archivo no se haya podido leer.
        if ($this->hasDirectDocuments($channelPath)) {
            return Medio::KIND_PRENSA;
        }

        return $this->dominantKind($storage);
    }

    /**
     * Extensión del primer archivo encontrado en un canal.
     *
     * Recorre TRES niveles, en este orden:
     *
     *   1. los archivos de las carpetas-día — donde vive el material de
     *      emisión (`Telecaribe/31102026/telecaribe_31102026_000131.mp4`);
     *   2. un nivel dentro de la carpeta-día — donde vive el material de
     *      prensa escaneada (`Espectador/20261120/pdf_paginas_ocr/01.pdf`);
     *   3. los archivos sueltos en la raíz del outlet — el layout de prensa
     *      sin carpeta-día (`Opinion/Opinion_20261118.pdf`).
     *
     * El orden importa: el nivel 1 es el que define TV y radio, y se
     * consulta primero para no cambiar el comportamiento que ya funciona.
     * Los niveles 2 y 3 son los que hacen visible la prensa, cuyo material
     * nunca cuelga directamente de una carpeta-día.
     */
    private function sampleExtension(string $channelPath): ?string
    {
        if (array_key_exists($channelPath, $this->sampleExtensionCache)) {
            return $this->sampleExtensionCache[$channelPath];
        }

        return $this->sampleExtensionCache[$channelPath] = $this->readSampleExtension($channelPath);
    }

    /**
     * Lee la extensión del primer archivo encontrado en un canal.
     *
     * Recorre TRES niveles, en este orden:
     *
     *   1. los archivos de las carpetas-día — donde vive el material de
     *      emisión (`Telecaribe/31102026/telecaribe_31102026_000131.mp4`);
     *   2. un nivel dentro de la carpeta-día — donde vive el material de
     *      prensa escaneada (`Espectador/20261120/pdf_paginas_ocr/01.pdf`);
     *   3. los archivos sueltos en la raíz del outlet — el layout de prensa
     *      sin carpeta-día (`Opinion/Opinion_20261118.pdf`).
     *
     * El orden importa: el nivel 1 es el que define TV y radio, y se
     * consulta primero para no cambiar el comportamiento que ya funciona.
     * Los niveles 2 y 3 son los que hacen visible la prensa, cuyo material
     * nunca cuelga directamente de una carpeta-día.
     */
    private function readSampleExtension(string $channelPath): ?string
    {

        $days = array_values(array_filter(
            $this->childDirectories($channelPath),
            fn (string $d) => (bool) preg_match('/^\d{8}$/', $d),
        ));
        sort($days);

        // Las carpetas-día se recorren TODAS, en orden: un canal puede tener
        // carpetas vacías al principio (las crea el grabador por adelantado)
        // y material solo en las últimas. Cortar el recorrido perdería el
        // canal entero del catálogo.
        $nestedExamined = 0;

        foreach ($days as $day) {
            $dayPath = $channelPath . '/' . $day;

            $extension = $this->firstFileExtension($dayPath);

            if ($extension !== null) {
                return $extension;
            }

            // Un nivel dentro de la carpeta-día: `imagenes/`,
            // `pdf_paginas_ocr/`. Este nivel es más caro de recorrer (una
            // lista por subcarpeta), así que se acota a las primeras
            // carpetas-día que lo tienen.
            if ($nestedExamined < self::SAMPLE_NESTED_DAY_LIMIT) {
                foreach ($this->childDirectories($dayPath) as $sub) {
                    $extension = $this->firstFileExtension($dayPath . '/' . $sub);

                    if ($extension !== null) {
                        return $extension;
                    }
                }

                $nestedExamined++;
            }
        }

        // Material suelto en la raíz del outlet: el layout de prensa.
        return $this->firstFileExtension($channelPath);
    }

    /**
     * Extensión del primer archivo de un directorio.
     *
     * Los archivos OCULTOS se ignoran: un rsync o un backup en curso deja
     * archivos `.fuse_hidden*` en el directorio, y `pathinfo` de ese nombre
     * devuelve una extensión de adorno (`fuse_hidden00030577000000a9`) que
     * no corresponde a ningún formato real. Con esos archivos primero, la
     * muestra del canal no encontraba su material.
     */
    private function firstFileExtension(string $dir): ?string
    {
        $entries = @scandir($dir);

        if ($entries === false) {
            return null;
        }

        foreach ($entries as $entry) {
            if ($entry === '' || $entry[0] === '.') {
                continue;
            }

            if (! is_file($dir . '/' . $entry)) {
                continue;
            }

            $extension = strtolower((string) pathinfo($entry, PATHINFO_EXTENSION));

            if ($extension !== '') {
                return $extension;
            }
        }

        return null;
    }

    /**
     * ¿La carpeta tiene material documental SUELTO en su raíz?
     *
     * Es la prueba del outlet de prensa sin carpeta-día: `Opinion/` tiene
     * `Opinion_20261118.pdf` y `Opinion_20261118_texto_validacion.pdf` en la
     * raíz, sin ninguna subcarpeta de día.
     */
    private function hasDirectDocuments(string $path): bool
    {
        if (! is_dir($path)) {
            return false;
        }

        $entries = @scandir($path);

        if ($entries === false) {
            return false;
        }

        foreach ($entries as $entry) {
            if ($entry === '' || $entry[0] === '.') {
                continue;
            }

            if (! is_file($path . '/' . $entry)) {
                continue;
            }

            if (in_array(strtolower((string) pathinfo($entry, PATHINFO_EXTENSION)), self::DOCUMENT_EXTENSIONS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * ¿La carpeta parece un medio (de cualquier familia)?
     *
     * Dos pruebas, porque el material vive en lugares distintos:
     *
     *   - tiene carpetas-día (`DDMMYYYY`): es el layout de TV y radio, y
     *     también el de prensa escaneada (`Espectador/20261120/`);
     *   - tiene documentos sueltos en la raíz: es el layout de prensa sin
     *     carpeta-día (`Opinion/Opinion_20261118.pdf`).
     *
     * La segunda prueba es la que hace visible la prensa, y por eso lleva
     * su propio filtro: la configuración de los puntuales también tiene
     * `.txt` y `.md` en la raíz y NO es material de emisión.
     */
    private function looksLikeMediaFolder(string $path): bool
    {
        if ($this->hasDayFolders($path)) {
            return true;
        }

        return $this->hasDirectDocuments($path);
    }

    /**
     * ¿La ruta vive en una carpeta excluida del catálogo de medios?
     */
    private function isExcludedPath(string $path): bool
    {
        $normalized = str_replace('\\', '/', $path);

        foreach (self::EXCLUDED_MEDIA_SEGMENTS as $segment) {
            if (in_array($segment, explode('/', $normalized), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tipo dominante de un storage, leído del catálogo.
     */
    private function dominantKind(StorageProvider $storage): string
    {
        $mime = \Illuminate\Support\Facades\DB::table('files')
            ->where('storage_provider_id', $storage->id)
            ->where('is_folder', false)
            ->whereNotNull('mime_type')
            ->value('mime_type');

        if (is_string($mime) && str_starts_with($mime, 'audio/')) {
            return Medio::KIND_RADIO;
        }

        return Medio::KIND_TV;
    }

    /**
     * @return list<string> nombres de subdirectorios
     */
    private function childDirectories(string $path): array
    {
        $entries = @scandir($path);

        if ($entries === false) {
            return [];
        }

        $out = [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            if (! is_dir($path . '/' . $entry)) {
                continue;
            }

            $out[] = $entry;
        }

        return $out;
    }

    /**
     * ¿La carpeta tiene subcarpetas de día válidas?
     */
    private function hasDayFolders(string $path): bool
    {
        foreach ($this->childDirectories($path) as $child) {
            if (preg_match('/^\d{8}$/', $child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * ¿El nombre está en la lista de exclusión?
     *
     * Además de la lista explícita, todo lo que empiece por punto queda
     * fuera: son directorios ocultos del sistema, no canales.
     */
    private function isDenied(string $name): bool
    {
        if (in_array($name, self::DENYLIST, true)) {
            return true;
        }

        if (str_starts_with($name, '.')) {
            return true;
        }

        if (str_starts_with(strtoupper($name), '$RECYCLE')) {
            return true;
        }

        return false;
    }

    /**
     * Nombre de carpeta → nombre legible.
     *
     * `Alerta_Bogota` → `Alerta Bogota`. No se cambian las mayúsculas: los
     * acrónimos (`LA_W`, `BLU`) se leen mejor como están.
     */
    private function humanize(string $folder): string
    {
        $name = trim(str_replace('_', ' ', $folder));
        $name = preg_replace('/\s+/', ' ', $name) ?? $name;

        if ($name === '') {
            return $folder;
        }

        return Utf8::repair($name);
    }
}
