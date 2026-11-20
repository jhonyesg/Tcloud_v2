## Purpose

Ampliar el catálogo explícito de medios del sistema para que cubra las tres familias de material que la plataforma maneja —televisión, radio y prensa— y para que el administrador vea, en una sola pantalla, qué hay declarado y qué falta mapear en cada familia.

## MODIFIED Requirements

### Requirement: El medio se identifica por storage y ruta interna

Un medio direccionable SHALL identificarse por el par `(storage_id, subpath)`, donde `subpath` es la ruta interna del canal dentro del storage, vacía cuando el medio es el storage completo. El catálogo SHALL persistir, además, un nombre legible, el tipo del medio (`tv`, `radio` o `prensa`) y su región.

El catálogo SHALL NOT crear storages nuevos, SHALL NOT mover filas de `files` y SHALL NOT duplicar contenido ya catalogado. Un sub-canal que ya existe como storage propio SHALL NOT volver a declararse como medio sobre el mismo storage.

El catálogo SHALL NOT asignar región a un medio de prensa: la carpeta que agrupa a los outlets de prensa es una categoría editorial (`Revista`, `Revistas_2`), no una región geográfica.

#### Scenario: Un medio es el storage completo

- **WHEN** se declara el canal `01 Caracol Tv`, cuyo storage no contiene otro canal
- **THEN** el medio queda registrado con `subpath` vacío y apunta al storage de origen

#### Scenario: Un medio vive dentro de un storage agrupado

- **WHEN** se declara el canal `Antioquia/BLU`, que vive dentro del storage `02 Emisoras 01 Reg`
- **THEN** el medio queda registrado con `subpath = Antioquia/BLU` sobre ese storage
- **AND** no se crea ningún storage nuevo ni se altera ninguna fila de `files`

#### Scenario: Un canal que ya es storage no se duplica

- **WHEN** el canal `Antioquia/CamaraFm` ya tiene un storage propio declarado
- **THEN** el catálogo no lo vuelve a declarar como medio del storage contenedor

#### Scenario: Un outlet de prensa sin storage propio

- **WHEN** se declara el outlet `Patria`, que vive dentro de `Disco_C/Prensa` y no tiene storage propio
- **THEN** el medio queda registrado con `subpath = Patria` sobre el storage contenedor `Diarios`
- **AND** su región queda vacía

### Requirement: La detección de sub-canales reconoce el layout físico

El sistema SHALL detectar un sub-canal dentro de un storage contenedor cuando la carpeta candidata contenga directamente subcarpetas con nombre de día válido `DDMMYYYY`. La detección SHALL recorrer los layouts físicos existentes: plano (el canal es hijo directo del storage), agrupado por subcarpeta (el canal cuelga de una carpeta regional) y documental (el outlet cuelga de una carpeta editorial y su material son documentos fechados).

La detección SHALL EXCLUIR las carpetas cuyo nombre está en la lista de exclusión de metadatos del sistema (`System Volume Information`, `$RECYCLE.BIN`, `.Recycle_bin`, `.Trash*`, `lost+found` y todo lo que empiece por punto) y toda carpeta que no contenga subcarpetas de día.

La detección de outlets documentales SHALL additionally aceptar una carpeta que NO contenga subcarpetas de día cuando sus archivos directos o los de sus subcarpetas de día sean documentos fechados. El muestreo del contenido de un outlet SHALL recorrer, en este orden y deteniéndose en el primer archivo encontrado: los archivos directamente bajo el outlet, los archivos directamente bajo sus carpetas de día y los archivos un nivel dentro de sus carpetas de día.

#### Scenario: Carpeta con días válidos es un canal

- **WHEN** la carpeta `Antioquia/BLU` contiene subcarpetas `31082026`, `31072026` y `30082026`
- **THEN** el sistema la clasifica como sub-canal y propone declararla

#### Scenario: Carpeta regional no es un canal

- **WHEN** la carpeta `Antioquia` contiene `BLU`, `Caracol` y `Colmundo` pero ninguno de esos nombres es un día
- **THEN** el sistema no la clasifica como sub-canal

#### Scenario: Carpeta excluida del sistema

- **WHEN** la carpeta candidata se llama `$RECYCLE.BIN`
- **THEN** el sistema la excluye y no la propone

#### Scenario: Outlet de prensa con carpeta de día y PDF suelto

- **WHEN** la carpeta `El_Pais` contiene la subcarpeta `20261115` y el archivo `Pais - 20261115.pdf`
- **THEN** el sistema la clasifica como outlet y propone declararla con tipo `prensa`

#### Scenario: Outlet de prensa sin carpeta de día

- **WHEN** la carpeta `Opinion` no contiene ninguna subcarpeta de día y sus archivos directos son `Opinion_20261118.pdf` y `Opinion_20261118_texto_validacion.pdf`
- **THEN** el sistema la clasifica como outlet y propone declararla con tipo `prensa`

#### Scenario: Outlet de prensa con el material anidado en la carpeta de día

- **WHEN** la carpeta `Espectador` contiene la subcarpeta `20261120`, y dentro de ella solo existen `imagenes/` y `pdf_paginas_ocr/01.pdf`
- **THEN** el sistema la clasifica como outlet y propone declararla con tipo `prensa`

#### Scenario: Carpeta de configuración no es un outlet

- **WHEN** la carpeta `Puntual_conf` contiene `Multimedia/` y `pruebas/` y ninguna subcarpeta de día
- **THEN** el sistema no la clasifica como outlet

### Requirement: El remapeo administrativo previsualiza antes de escribir

La pantalla de administración de medios SHALL ofrecer una acción de remapeo por raíz de material. La acción SHALL presentar en pantalla, antes de escribir, el detalle de cada outlet detectado: su ruta interna, el nombre y la región propuestos, y si queda fuera por ya estar declarado.

La acción SHALL NOT escribir ninguna modificación hasta que el operador confirme de forma explícita. La confirmación SHALL ser la misma para la interfaz y para el comando de consola, y ambas SHALL usar el mismo conjunto de validaciones.

#### Scenario: Previsualización sin escritura

- **WHEN** el administrador abre la acción de remapeo sobre una raíz
- **THEN** el sistema lista los outlets detectados y los ya declarados
- **AND** no se crea ni se modifica ningún medio

#### Scenario: Confirmación del remapeo

- **WHEN** el administrador confirma la previsualización
- **THEN** el sistema declara los outlets propuestos con su nombre, tipo y región
- **AND** los outlets ya declarados quedan intactos

#### Scenario: Consola y interfaz comparten reglas

- **WHEN** el comando de consola se ejecuta con el modo de solo informe
- **THEN** produce el mismo listado de outlets propuestos que la previsualización de la interfaz
- **AND** no escribe ninguna modificación

## ADDED Requirements

### Requirement: El tipo del medio se deduce del contenido, no del nombre

El sistema SHALL deducir el tipo de un medio a partir de la extensión de un archivo real que le pertenece, leyendo el disco. Una extensión de video (`mp4`, `mkv`, `avi`, `mov`, `m4v`, `webm`, `mpg`, `mpeg`, `ts`, `m2ts`) SHALL clasificarse como `tv`; una de audio (`mp3`, `m4a`, `aac`, `wav`, `flac`, `ogg`, `oga`, `opus`, `wma`, `amr`) como `radio`; una documental (`pdf`, `jpg`, `jpeg`, `png`, `txt`, `doc`, `docx`) como `prensa`.

Una carpeta cuyo material NO sea de audio, de video ni documental SHALL NOT proponer un medio.

#### Scenario: Un PDF se clasifica como prensa

- **WHEN** el primer archivo encontrado en el outlet `Opinion` es `Opinion_20261118.pdf`
- **THEN** el medio se propone con tipo `prensa`

#### Scenario: Un MP4 se clasifica como televisión

- **WHEN** el primer archivo encontrado en el canal `Telecaribe` es `telecaribe_31102026_000131.mp4`
- **THEN** el medio se propone con tipo `tv`

#### Scenario: Una carpeta de material no publicable no es un medio

- **WHEN** los archivos de la carpeta son imágenes sueltas sin fecha
- **THEN** el sistema no propone ningún medio para ella

### Requirement: El escaneo de una raíz no duplica outlets

Cuando el sistema recorra una raíz de material, SHALL omitir toda subcarpeta cuyo path físico sea el `base_path` de otro storage declarado. El material de esa subcarpeta SHALL quedar a cargo del escaneo de ese storage, de modo que una misma carpeta física SHALL NOT producir dos medios, sin importar que sea alcanzable por dos raíces.

La decisión SHALL evaluarse en cada escaneo contra el estado vigente de `storage_providers`, y SHALL NOT depender de una caché.

#### Scenario: Una raíz anidada no duplica el medio

- **WHEN** se escanea la raíz `Disco_C/Prensa` y la subcarpeta `Revista` es el `base_path` del storage `Revistas`
- **THEN** el escaneo de `Disco_C/Prensa` no propone `Revista/Portafolio`
- **AND** ese outlet solo se propone al escanear la raíz `Revistas`

#### Scenario: Un outlet con storage propio se resuelve a su storage

- **WHEN** se escanea la raíz `Disco_C/Prensa` y la subcarpeta `Espectador` es el `base_path` del storage `Espectador`
- **THEN** el outlet se propone sobre el storage `Espectador` y no sobre la raíz `Diarios`

### Requirement: La prensa se cataloga pero no se solicita

El catálogo SHALL distinguir los medios que el cliente puede pedir de los que solo se catalogan. Un medio de tipo `prensa` SHALL estar disponible en el catálogo de administración y SHALL NOT aparecer en el catálogo que el cliente puede pedir.

El motivo SHALL ser explícito en el contrato: la entrega de un medio solicitable se valida contra una grilla de slots derivados del instante del nombre del archivo (`_DDMMYYYY_HHMMSS`), y el material de prensa es atómico —un PDF fechado, o una carpeta de día— y no tiene esa estructura.

#### Scenario: El cliente no ve medios de prensa

- **WHEN** un cliente pide el catálogo de medios que puede solicitar
- **THEN** el catálogo solo incluye medios de tipo `tv` y `radio`

#### Scenario: El administrador sí ve los medios de prensa

- **WHEN** el administrador abre el catálogo de medios
- **THEN** ve los medios de prensa declarados, con su tipo y su storage de origen

#### Scenario: Un medio de prensa nunca genera una solicitud

- **WHEN** se intenta crear una solicitud sobre un medio de tipo `prensa`
- **THEN** la solicitud es rechazada

### Requirement: Las raíces de TV y de prensa se reportan para mapear

La pantalla de administración de medios SHALL listar, para cada familia de material, las raíces de las que cuelgan medios y cuántos outlets de cada raíz están declarados y cuántos faltan.

Una raíz SHALL provenir de un storage declarado como contenedor de outlets, o SHALL derivarse de agrupar los storages planos de esa familia por su directorio padre. El sistema SHALL NOT crear un storage nuevo sobre el árbol físico de TV con el único fin de reportarlo, porque eso duplicaría el catálogo de archivos.

Cuando una carpeta de un directorio raíz contenga material con estructura de medio y NO sea un storage declarado, el sistema SHALL reportarla como pendiente con su path exacto y SHALL NOT crear el storage: los permisos de un storage nuevo son una decisión de negocio.

#### Scenario: Las tres familias aparecen en el mapeo

- **WHEN** el administrador abre el catálogo de medios
- **THEN** ve las raíces de radio, de televisión y de prensa, cada una con su conteo de outlets declarados y pendientes

#### Scenario: Un canal sin storage se reporta

- **WHEN** el directorio `Disco_I/television` contiene la carpeta `Canal_Congreso`, que tiene carpetas de día pero no es un storage declarado
- **THEN** el catálogo la reporta como pendiente con su path exacto
- **AND** no crea ningún storage

#### Scenario: Las raíces anidadas se reportan una sola vez

- **WHEN** la raíz de TV derivada agrupa los storages planos de `Disco_C/television`
- **THEN** la familia de TV no muestra una raíz por cada canal, sino una raíz por directorio

### Requirement: El catálogo se presenta por familia con botones

La pantalla de administración de medios SHALL presentar el selector de tipo como un grupo de botones —Todos, televisión, radio y prensa— y SHALL NOT presentarlo como una lista desplegable. El valor seleccionado SHALL filtrar simultáneamente el bloque de raíces por mapear y la tabla de medios declarados.

El módulo SHALL presentarse con el nombre "Catálogo de medios" en el panel lateral, en el título de la pantalla y en el encabezado de la sección.

La ruta del módulo SHALL permanecer estable ante el cambio de nombre.

#### Scenario: El filtro por familia mueve las dos secciones

- **WHEN** el administrador pulsa el botón "Prensa"
- **THEN** el bloque de raíces muestra solo las raíces de prensa y la tabla muestra solo los medios de prensa

#### Scenario: El estado inicial muestra todo

- **WHEN** el administrador abre el catálogo sin pulsar ningún botón
- **THEN** ve las tres familias tanto en las raíces como en la tabla de medios

#### Scenario: El nombre del módulo cambia en el panel

- **WHEN** el administrador abre el panel lateral en la sección de administración
- **THEN** la entrada que enlaza al catálogo se etiqueta "Catálogo de medios"

### Requirement: El administrador puede dar de alta un medio suelto

La pantalla de administración de medios SHALL ofrecer una acción de alta manual que declare un medio a partir de un storage declarado y una ruta interna, con nombre y tipo editables. La acción SHALL usar las mismas validaciones que el remapeo.

#### Scenario: Alta manual de un outlet pendiente

- **WHEN** el administrador declara el outlet `Patria` sobre el storage `Diarios` con la ruta interna `Patria`
- **THEN** el medio queda declarado con tipo `prensa` y nombre `Patria`
- **AND** no se crea ningún storage ni se altera ninguna fila de `files`

#### Scenario: El alta manual rechaza un storage inexistente

- **WHEN** el administrador intenta dar de alta un medio sobre un storage que no existe
- **THEN** la acción es rechazada con un error que nombra el storage inexistente
