# Diseño: Catálogo de medios (TV, Radio y Prensa)

## Contexto medido

Todo lo que sigue está verificado contra PostgreSQL y el disco de producción (2026-11-20).

### Estado actual del catálogo

| Familia | Carpetas en disco | Storages | Medios declarados |
|---|---|---|---|
| TV plana (`Disco_C/television`) | 9 | 9 | 8 ✅ |
| TV plana (`Disco_I/television`) | 13 (+ `RD1`) | 12 | 9 ⚠️ 3 huérfanos |
| TV plana (`Disco_A`, `Disco_B/television`) | 6 + 12 | 18 | 18 ✅ |
| Radio plana (Bogotá y区域的) | 20 | 20 | 20 ✅ |
| Contenedores Emisoras 01–05 | 5 | 5 | ~84 sub-canales ✅ |
| **Prensa (`Disco_C/Prensa`)** | **13** | **11** | **0 ❌** |
| **Prensa (`Disco_I/Impresos 02`)** | **1** | **1** | **0 ❌** |

Los 3 huérfanos de TV son `Canal_Congreso`, `Telemedillin` (doblaje mal escrito de `Telemedellin`, que sí tiene storage) y `tv_Siglo_01`. Los tres están en `Disco_I/television` y ninguno tiene storage.

### Los tres layouts de prensa

```
LAYOUT A — carpeta-día con subcarpetas de trabajo
  Prensa/Espectador/20261120/{imagenes/, pdf_paginas_ocr/01.pdf}
  Prensa/Nacion/20261120/{…}
  Prensa/QHB_Cali/20261113/

LAYOUT B — carpeta-día + PDF suelto en la raíz (híbrido)
  Prensa/El_Pais/20261115/            +  "Pais - 20261115.pdf"
  Prensa/Patria/20261114/…20261120/   +  Patria_20261114.pdf

LAYOUT C — sin carpeta-día: el día viaja en el nombre del archivo
  Prensa/Opinion/Opinion_20261118.pdf
  Prensa/Opinion/Opinion_20261118_texto_validacion.pdf
  Prensa/Tiempo/Tiempo_20261118.pdf
  Disco_I/Impresos 02/QHB Medellin/QHB_Medellin_20261115.pdf
```

`hasDayFolders()` (la prueba estructural actual) ve A y B; **no ve C**. Y `detectKind()` cae a `dominantKind()`, que devuelve TV por defecto cuando no hay mime de audio → un PDF se clasificaría como TV.

### La duplicación contenedor/hijo ya existe en el sistema

| Storage | Rol | Filas en `files` |
|---|---|---|
| 47 `01 Emisoras 01` | contenedor de radios | 176.022 |
| 134 `04 Emisoras 03` | contenedor | 250.878 |
| 49 `02 Emisoras 01 Reg` | contenedor | 45.873 |
| 53 `05 Emisoras 04` | contenedor | 71.644 |
| 55 `06 Emisoras 05` | contenedor | 29.941 |
| 72 `12 Blu Medellin` | hijo de 49 | 3.143 |
| 66 `06 Camara Fm` | hijo de 49 | 3.252 |

`Antioquia/BLU` aparece 272 veces bajo el storage 49 y 70 veces bajo el 72. El modelo vigente **tolera** que un contenedor y su hijo cataloguen el mismo árbol: `files` tiene UNIQUE `(storage_provider_id, path)`, no `(path)`.

---

## D1 — `prensa` como `media_kind` (opción A) + blindaje

**Decisión**: `medios.media_kind` admite `prensa`. Un solo catálogo, una sola columna, un solo filtro, un badge derivado del dato.

**Alternativa descartada**: un catálogo de prensa paralelo (tabla o servicio aparte). Descartada por el principio de no duplicidad del proyecto: dos fuentes de verdad para "qué medios existen" obligan a que la UI, la consola y el reporteDPO exploren las dos.

**El blindaje es obligatorio, no cosmético**:

```
availableFor()  →  hoy devuelve TODOS los medios activos
                   ese catálogo lo consume GET /solicitud-puntual/catalogo
                            │
                            ▼
                   el cliente ve el medio y lo pide
                            │
                            ▼
                   PuntualResolver::coverage()
                     · arma una grilla de slots
                     · deriveStep() = mediana de los deltas entre inicios
                     · emissionOf() lee el instante del NOMBRE (_DDMMYYYY_HHMMSS)
                            │
                            ▼
                   un PDF de prensa no tiene _HHMMSS ni grilla
                   → coverage() no sabe qué hacer
```

Un medio de prensa es **atómico**: o el día completo, o nada. "La mitad del Espectador del martes" no existe como unidad. Por eso `prensa` es un tipo de catálogo, no un tipo de entrega.

**Guarda**: `Medio::scopeSolicitables()` = `whereIn('media_kind', ['tv','radio'])`, aplicado en `availableFor()`. El cliente nunca ve prensa; el administrador sí la ve y la mapea.

**Migración**: `CHECK (media_kind IN ('tv','radio'))` → `CHECK (media_kind IN ('tv','radio','prensa'))`. Reversible, sin tocar filas. `media_kind` es `varchar(10)`: `'prensa'` cabe.

## D2 — Detección de prensa

**Regla de tipo por contenido, no por convención de nombre.** La extensión manda, igual que hoy:

| Extensión detectada | Tipo |
|---|---|
| `mp4 mkv avi mov m4v webm mpg mpeg ts m2ts` | `tv` |
| `mp3 m4a aac wav flac ogg oga opus wma amr` | `radio` |
| `pdf jpg jpeg png txt doc docx` | `prensa` |
| otra / ninguna | no es medio |

**Muestreo en dos niveles.** `sampleExtension()` hoy solo mira los archivos **directamente** bajo la carpeta-día. Para prensa hay que mirar:

1. los archivos directamente bajo el outlet (layout C: `Opinion/Opinion_20261118.pdf`);
2. los archivos directamente bajo su carpeta-día (layout B: `El_Pais/Pais - 20261115.pdf` está en la raíz, pero `Espectador/20261120/` tiene solo subcarpetas);
3. los archivos un nivel dentro de la carpeta-día (layout A: `Espectador/20261120/pdf_paginas_ocr/01.pdf`).

El nivel 3 es el que hoy rompe la detección: `scandir` del día devuelve solo `imagenes` y `pdf_paginas_ocr`, ninguna de las dos es un archivo → `sampleExtension()` devuelve `null` → `dominantKind()` → TV.

**Costo acotado**: el muestreo se detiene en el primer archivo encontrado, con un máximo de 3 carpetas-día por outlet (los outlets de prensa guardan pocos días).

**La fecha no es un requisito para ser outlet.** La fecha sirve para *enumerar los días* de un outlet ya declarado, no para decidir que lo es. Si un outlet de prensa guardara `El_Pais/20261115.pdf` (archivo suelto con la fecha en el nombre, sin carpeta-día), es un outlet. La fecha solo se usa para el subpath cuando el outlet vive dentro de un contenedor.

**Impacto en la subrutina `proposeName()`**: para un outlet de prensa el nombre legible sale de la carpeta (`Espectador` → "Espectador"), y la `region` **debe quedar en `null`**: la carpeta padre de un outlet de prensa es una categoría editorial (`Revista`, `Revistas_2`), no una región. `regionPorDefecto()` hoy no matchea nada de prensa (no hay `/television/` ni `/Radios/Bogota/`), así que queda en `null` — correcto.

## D3 — Raíces por mapear: contenedores vs. raíces derivadas

La sección "Contenedores por mapear" hoy lista los storages con `folder_layout = 'grouped_by_subfolder'` (los 5 de radio). Para que la cobertura sea completa tiene que incluir las raíces de TV y de prensa.

### Las raíces de prensa: contenedores de verdad

`Disco_C/Prensa` (storage 37 `Diarios`) y `Disco_C/Prensa/Revista` (storage 46 `Revistas`) **ya existen y ya están indexados** (6.045 y 14.868 filas). Cambiarles `folder_layout` a `grouped_by_subfolder` no cuesta una sola fila de `files`.

Además hay que dar de alta dos contenedores que no existen:

| Storage nuevo | `base_path` | Contenido |
|---|---|---|
| `Revistas 2` | `Disco_C/Prensa/Revistas_2` | contenedor de `Agencia_de_Viajes` |
| `Impresos 02` | `Disco_I/Impresos 02` | contenedor de `QHB Medellin` |

`Impresos02` (sin espacio) es el gemelo **vacío** de `Impresos 02`. Se declara el que tiene material.

### Las raíces de TV: raíces derivadas, NO storages

Los canales de TV son **storages planos**: cada uno tiene su propio storage (`Telemedellin` id 21, `Canal Tro` id 24, `Telecaribe` id 28…) y `medios:bootstrap` ya los detecta. Crear un contenedor sobre `Disco_C/television` **duplicaría el árbol completo en `files`**:

| Raíz | Archivos en disco | Filas nuevas si se vuelve contenedor |
|---|---|---|
| `Disco_A/television` | 249.166 | ~249.000 |
| `Disco_B/television` | 53.568 | ~53.000 |
| `Disco_C/television` | 44.660 | ~44.000 |
| `Disco_I/television` | 56.433 | ~56.000 |
| **total** | | **~402.000** |

`files` tiene hoy 1.240.000 filas / 2,5 GB. Sumar 402.000 (+32 %) para obtener una lista que `medios:bootstrap` ya produce no está justificado, y el cron `storage:sync --all` (cada 15 min) pagaría ese 32 % extra en cada pasada.

**Solución: la raíz de TV se deriva de los datos.** Se agrupan los storages planos de tipo TV por su directorio padre:

```
Disco_C/television  ←  Canal Tro(24) Caracol Ahora(22) Cosmovision(25) Kalle(26)
                       Scolombia(27) Telecaribe(28) Tiempo Tv(29) WinSport(30)
Disco_I/television  ←  30_Calitv(33) Blu_Digital(133) Canal_Trece(23)
                       Caracol_Internacional(139) Negocios_ditu(169) Primera(127)
                       RCN_Internacional(13) Telemedellin(21) Tv_Agro(128)
                       cnc_medellin(185)
```

Esa raíz **no necesita storage propio**: cada outlet tiene el suyo. Su único trabajo es reportar los **huérfanos** — carpetas del directorio que contienen carpetas-día pero que no son un storage — y eso se resuelve con un `scandir` del directorio (14 entradas).

### Los 3 huérfanos: se reportan, no se crean

`Canal_Congreso`, `Telemedillin` y `tv_Siglo_01` necesitan un storage para existir en el catálogo. Crearlo no es una decisión técnica:

- Un storage nuevo nace **sin `user_storages`**, y `StorageProvider::canonicalOwnerId()` devuelve `NULL` cuando la cadena no tiene `full` → "Las vías de creación de archivos DEBEN lanzar excepción en ese caso" (AGENTS.md). El sync no puede escribir filas.
- Quién ve un storage nuevo es una decisión de negocio: los hermanos (`Telemedellin` id 21) tienen `read` para Multiarchivo, Monitoreoalpunto, ACR, Punto, siglohallon y Stakeholders.

Por eso el catálogo **los lista como pendientes con el path exacto** y no los crea. El operador los da de alta en `/admin/storages`, con sus permisos, y el catálogo los detecta en el siguiente `medios:bootstrap`.

## D4 — Anti-duplicidad al escanear un contenedor

`resolveTarget()` busca un storage cuyo `physical_path_normalized` sea **exactamente** el path del outlet:

```php
$owner = StorageProvider::findByNormalizedPath(strtolower($physical), (string) $container->kind);
```

`findByNormalizedPath` (`StorageProvider.php:81`) hace `where('physical_path_normalized', $normalizedPath)` — coincidencia **exacta**, no de prefijo. Consecuencia:

- Escaneando `Disco_C/Prensa` (37), el outlet `Revista/Portafolio` resuelve a `(37, 'Revista/Portafolio')` porque `Revista` (46) está un nivel más arriba, no en el path del outlet.
- Escaneando `Disco_C/Prensa/Revista` (46), el mismo outlet resuelve a `(46, 'Portafolio')`.

Dos medios para la misma carpeta física. **La regla nueva lo evita**: al recorrer un contenedor, antes de descender a una carpeta hija se comprueba si su path físico es el `base_path` de **otro** storage; si lo es, se salta el subárbol entero — ese material lo cubre el escaneo de ese storage.

```
collectChannels(Disco_C/Prensa)
├── El_Pais      → ¿base_path de otro storage? sí (42 Pais) → SKIP
├── Espectador   → ¿otro storage? sí (40) → SKIP
├── Revista      → ¿otro storage? sí (46 Revistas) → SKIP  ← sin esto, duplica
├── Opinion      → ¿otro storage? sí (41) → SKIP
├── Patria       → ¿otro storage? no → DETECTADO → (37, 'Patria')
└── QHB_Cali     → ¿otro storage? no → DETECTADO → (37, 'QHB_Cali')
```

El conjunto de `base_path` ajenos se resuelve con **una sola consulta** sobre `storage_providers` (~186 filas) por escaneo de contenedor, no por outlet.

Efecto colateral wanted: los outlets con storage propio dejan de aparecer en la previsualización del contenedor. Es correcto: no están "pendientes" de declarar, ya son medios.

## D5 — Interfaz

**Botones de tipo en vez de `<select>`.** Mismo comportamiento que el módulo de Solicitud Puntual (`kind === 'tv' ? 'bg-green-600 text-white' : …`), pero como tarjetas grandes en el admin, porque la pantalla muestra más información por tipo (contenedores + tabla) que la de cliente.

```
┌──────────────────────────────────────────────────────────────────────────┐
│  Catálogo de medios                                      [🔍 buscar…]   │
│                                                                          │
│  ┌────────────────┐ ┌────────────────┐ ┌────────────────┐                 │
│  │ 📺 TELEVISIÓN  │ │ 📻 RADIO       │ │ 📰 PRENSA      │  ← tarjetas     │
│  │  34 medios     │ │  220 medios    │ │  0 medios      │                 │
│  │  1 raíz        │ │  5 raíces      │ │  3 raíces      │                 │
│  └────────────────┘ └────────────────┘ └────────────────┘                 │
│                                                                          │
│  RAÍCES POR MAPEAR                          (filtrado por tipo)         │
│  ┌────────────────────────────────────────────────────────────────────┐  │
│  │ 📰 Diarios   Disco_C/Prensa     13 detectados · 13 sin declarar   │  │
│  └────────────────────────────────────────────────────────────────────┘  │
│                                                                          │
│  MEDIOS DECLARADOS — PRENSA                            0 filas          │
└──────────────────────────────────────────────────────────────────────────┘
```

El botón filtra **las dos secciones** a la vez: al pulsar "Prensa" desaparecen las raíces de radio y la tabla muestra solo prensa. "Todos" es el estado inicial.

**Badge PRENSA** en la tabla de medios declarados, con el mismo patrón de color del módulo de cliente (verde TV, azul Radio, ámbar Prensa).

**Renombre.** La etiqueta del panel izquierdo pasa de "Medios" a **"Catálogo de medios"**; también el `<h1>` y el `<title>`. La URL `/admin/medios` no cambia: es el ancla del `data-nav-path` que el layout usa para marcar la sección activa, y cambiarla rompería marcadores y referencias externas sin ganar nada.

**Huecos de la pantalla.** El admin necesita poder **dar de alta un medio suelto** (hoy solo existe el endpoint `store()` sin botón). Se agrega: un botón "Alta manual" que pide storage + subpath + nombre + tipo. Es la vía para los outlets de TV huérfanos una vez que el operador les crea el storage.

## D6 — Datos que escribe el change

> **Confirmado por el operador (2026-11-20)**: "ya que en esas carpetas del disco C y el disco I es donde van a ir la prensa." El alcance de estas escrituras está aprobado, y la ubicación física de la prensa es `Disco_C/Prensa` y `Disco_I/Impresos 02`.

| Cambio | Dónde | Reversible |
|---|---|---|
| `folder_layout = grouped_by_subfolder` | storage 37 `Diarios` | sí |
| `folder_layout = grouped_by_subfolder` | storage 46 `Revistas` | sí |
| alta de storage `Revistas 2` | `Disco_C/Prensa/Revistas_2` | sí (borrado) |
| alta de storage `Impresos 02` | `Disco_I/Impresos 02` | sí (borrado) |
| 13 medios de prensa | `medios` | sí (`activo = false`) |

Los dos storages nuevos se crean **sin `user_storages`**: son contenedores de catálogo, no material que el cliente navega. `StorageProvider::canonicalOwnerId()` devuelve `null` para ellos, y por eso no deben recibir filas de `files` — `fullSync` los indexaría igual. **Decisión: los dos contenedores nuevos se crean con `enabled = false`** para que el cron `storage:sync --all` no los indexe, ya que su único rol es el escaneo del catálogo. El catálogo los lee igual (el detector no filtra por `enabled` para la detección; `declare()` sí exige `enabled`, así que hay que abrir esa guarda para contenedores).

**Reasignación de los medios ya declarados**: los 254 medios existentes no se tocan. Los 13 de prensa son filas nuevas.

## D7 — La variante `corto` queda fuera

`Disco_B/television/corto/Canal_Rcn_C` graba con otra nomenclatura:

```
Disco_B/television/Canal_Rcn/19112026/rcn_19112026_000153.mp4        (15 min, _DDMMYYYY_HHMMSS)
Disco_B/television/corto/Canal_Rcn_C/19112026/RCN_191126_000001.mp4  (5 min,  _YYMMDD_HHMMSS)
```

`PuntualResolver::emissionOf()` solo reconoce `_(\d{8})_(\d{6})` → el instante de los archivos `_C` es desconocido → la grilla de cobertura sería basura. Declararlos como medios los haría solicitable con cobertura rota.

Decisión: `corto` **no** se declara como contenedor en este change. Si en el futuro se quiere, es un medio de tipo distinto (variante / clip corto) que necesita su propio parser.

## Riesgos

| # | Riesgo | Mitigación |
|---|---|---|
| 1 | La migración del `CHECK` de `medios.media_kind` es un cambio de esquema sobre datos | Migración reversible con `down()` que restaura el `CHECK` original; no reescribe filas |
| 2 | El blindaje decide **qué medios puede pedir el cliente**: si falla, prensa entra a `PuntualResolver::coverage()` y rompe el módulo | Test dedicado en `harness_solicitud_puntual.php` + aserción propia en el harness del change; verificador independiente |
| 3 | `Medio::KINDS` y el `CHECK` los consumen `MedioController`, `SolicitudPuntualController` y `PuntualReportService` | El delta de `puntual-request-workflow` fija el contrato; `Rule::in(Medio::KINDS)` sigue funcionando con el valor nuevo |
| 4 | La regla anti-duplicidad depende del estado de `storage_providers`: un storage nuevo puede crear un medio duplicado | La regla se evalúa en cada escaneo (no se cachea); el harness verifica que dos roots anidados no producen dos medios para la misma ruta física |
| 5 | Crear storages nuevos (`Revistas 2`, `Impresos 02`) toca el árbol de permisos | Se crean con `enabled = false` y sin `user_storages`; no entran al sync ni aparecen como material navegable |
| 6 | Ningún test detectaría una regresión en la **detección** (un outlet que deja de detectarse) | El harness compara el número de outlets detectados contra la lista esperada de los 13 outlets de prensa conocidos |
