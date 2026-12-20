<?php

/*
 * Guion de narración de la guía interactiva del dashboard — change `guia-plataforma-narracion`.
 *
 * El guion vive aquí, en el servidor, y es el insumo del generador de audio
 * (`php scripts/guia-narracion-generar.php`). El navegador recibe la ruta del mp3 (`audio`)
 * y NUNCA el texto del guion: quien quiere leer el guion lo lee acá o en el
 * informe del comando, no en el payload de /dashboard.
 *
 * Emparejamiento: cada entrada lleva `for` con el TÍTULO EXACTO del paso en
 * `config/guia_plataforma.php`. No se empareja por posición porque los pasos se
 * filtran por capacidad (`capability`, `admin_only`, `requires`) y el índice del
 * paso visible no coincide con el índice del catálogo. Un título que cambia deja
 * de emparejar de forma ruidosa: el harness reporta el paso sin guion.
 *
 * Reglas de redacción (spec S4):
 *  - Segunda persona y presente; una acción por frase.
 *  - Sin comillas angulares, sin rutas, sin URLs, sin nombres de archivo literales.
 *  - Fechas y horas dichas como se hablan: «cinco, once, veintiséis», «seis de la tarde».
 *  - Términos de la plataforma que ya son parte del habla (storage, backup, link,
 *    clip, slot, pool, dashboard) se dejan tal cual: la voz del proyecto los
 *    pronuncia en spanglish natural (validado 19-dic-2026).
 *  - 20 a 60 palabras por paso (11 a 25 segundos narrados).
 *
 * Voz y modelo: `elevenlabs-api-voz.md` §3. David (latinoamericano, cálido y
 * paciente) con `eleven_multilingual_v2`. La key se lee de `ELEVENLABS_API_KEY`
 * en `app/.env` — jamás en el repo, jamás en logs.
 */

return [
    'voz' => env('ELEVENLABS_VOICE_ID', 'dQ0C8BEdKF2odmELvNee'),
    'voz_nombre' => env('ELEVENLABS_VOICE_NAME', 'David'),
    'modelo' => env('ELEVENLABS_MODEL_ID', 'eleven_multilingual_v2'),
    'api_key' => env('ELEVENLABS_API_KEY'),
    'directriz' => env('ELEVENLABS_DIRECTRIZ', 'https://api.elevenlabs.io'),

    // Ritmo del reproductor (spec S3): la narración manda. Al terminar el audio
    // se espera esta cola antes de avanzar, para que el ojo alcance a fijarse en
    // la captura. Un paso sin mp3 cae al temporizador de fallback_ms.
    'cola_ms' => 1500,
    'fallback_ms' => 16000,
    'narracion_autoplay' => (bool) env('GUIA_NARRACION_AUTOPLAY', true),

    // Límites del guion, verificados por el harness.
    'palabras_min' => 20,
    'palabras_max' => 60,

    // Estimación (el costo real se mide con ffprobe sobre el archivo generado).
    // Medido el 20-dic-2026 sobre los 78 mp3 producidos con esta voz: 3.369 palabras
    // en 1.190,9 s → 2,83 palabras por segundo. El ratio del doc de ElevenLabs
    // (2,5 pal/s) era conservador.
    //
    // Crédito contado ≈ 0,38 por carácter (no 1): los 78 puntos costaron 7.209 créditos
    // sobre 19.056 caracteres, o sea el 18 % del plan Starter — no el 48 % que saldría
    // de la regla "1 crédito/carácter". Medido el 20-dic-2026 en la cuenta del proyecto.
    'caracteres_por_palabra' => 6.0,
    'palabras_por_segundo' => 2.83,
    'creditos_por_caracter' => 0.38,

    // Carpeta de destino dentro de public/, servida por nginx como las capturas.
    'ruta_audio' => 'audio/guia-plataforma',

    // Cortesía entre llamadas a la API (segundos). El plan Starter limita
    // peticiones por minuto; 3 s deja margen con 78 pasos.
    'pausa_segundos' => 3,

    'modulos' => [
        'archivos' => [
            [
                'for' => 'Paso 1 · La puerta de entrada',
                'file' => 'archivos/01-puerta-de-entrada.mp3',
                'voice' => 'Empiezas en Mis Archivos. Aquí aparece la lista de tus storages. Cada fila es un canal o es un disco. A la derecha, la columna Permisos te dice qué puedes hacer en ese lugar: leer, escribir, o tener control completo.',
            ],
            [
                'for' => 'Paso 2 · Cómo está distribuido',
                'file' => 'archivos/02-tres-niveles.mp3',
                'voice' => 'El material se guarda en tres niveles. Primero el storage, que es el canal. Luego una carpeta por cada día. Y dentro de esa carpeta, los archivos de ese día. La carpeta del día se escribe con día, mes y año: cinco, once, veintiséis.',
            ],
            [
                'for' => 'Paso 3 · La ruta te ubica',
                'file' => 'archivos/03-la-ruta.mp3',
                'voice' => 'Arriba ves la ruta, y esa ruta es tu camino de regreso. Si pulsas el nombre del canal, vuelves a la lista de carpetas por día. Si pulsas Inicio, vuelves a la lista de storages. Nunca estás perdido: la ruta siempre te saca.',
            ],
            [
                'for' => 'Paso 4 · Buscar y ordenar',
                'file' => 'archivos/04-buscar-y-ordenar.mp3',
                'voice' => 'En el recuadro de búsqueda escribes un nombre o una fecha, y la tabla se filtra sola. Las columnas Nombre, Fecha y Tamaño sirven para ordenar. No necesitas abrir cada carpeta para saber si el archivo está: el nombre ya trae el canal, el día y la hora.',
            ],
            [
                'for' => 'Paso 5 · Opciones del storage',
                'file' => 'archivos/05-opciones-del-storage.mp3',
                'voice' => 'Dentro de un canal, la barra de arriba tiene las herramientas: Backups, Actualizar, Nueva Carpeta y Subir Archivo. Al lado están los botones que cambian la vista entre cuadrícula y tabla. Recuerda: solo ves las opciones que tu permiso permite.',
            ],
            [
                'for' => 'Paso 6 · Opciones de cada archivo',
                'file' => 'archivos/06-opciones-del-archivo.mp3',
                'voice' => 'Cada fila termina en la columna Acciones. Ahí está la tijera, que abre el editor de corte, y la flecha verde, que descarga el archivo. Si tienes permiso de escritura, también aparecen Compartir, Renombrar, Mover y Enviar a la papelera.',
            ],
            [
                'for' => 'Paso 7 · Abre el archivo',
                'file' => 'archivos/07-abrir-el-archivo.mp3',
                'voice' => 'Pulsa el nombre del archivo. No hace falta descargarlo primero. Se abre el visor a pantalla completa y el video se muestra ahí mismo, sin salir de la carpeta donde estabas.',
            ],
            [
                'for' => 'Paso 8 · Reproduce',
                'file' => 'archivos/08-reproducir.mp3',
                'voice' => 'En el visor, pulsa el triángulo para reproducir. Con las flechas pasas al video anterior o al siguiente del mismo día. Para salir, cierra el visor: regresas exactamente a la carpeta en la que estabas.',
            ],
            [
                'for' => 'Paso 9 · Descarga el archivo',
                'file' => 'archivos/09-descargar.mp3',
                'voice' => 'Vuelve al listado y pulsa la flecha verde de la fila. El archivo se guarda en tu computador. Si el video pesa mucho, el navegador puede tardar unos segundos. Espera a que termine la descarga antes de cerrar la pestaña.',
            ],
            [
                'for' => 'Paso 10 · Recorta un pedazo',
                'file' => 'archivos/10-recortar-pedazo.mp3',
                'voice' => 'Si tu usuario tiene el Editor de Medios habilitado, la tijera abre el editor. Marcas el inicio y el fin sobre la línea de tiempo, revisas la vista previa y exportas el clip. Ese recorte usa tu cupo mensual de clips.',
            ],
            [
                'for' => 'Paso 11 · Cuándo pedir un backup',
                'file' => 'archivos/11-cuando-pedir-backup.mp3',
                'voice' => 'Cuando el audio se escucha dañado o con fase, o el video se cortó al final, no descargues ese archivo como definitivo. En la carpeta del día, busca el icono de backup en la columna Acciones y pulsa ahí para pedir el material de producción.',
            ],
            [
                'for' => 'Paso 12 · Escribes el motivo',
                'file' => 'archivos/12-motivo-de-la-solicitud.mp3',
                'voice' => 'Se abre la ventana de la solicitud. Revisa el canal y escribe el motivo con al menos diez caracteres: cuenta qué se oyó mal, y a qué hora pasó. Confirmas, y recibes un enlace de producción con dos días de vigencia.',
            ],
        ],

        'backup' => [
            [
                'for' => 'Cuándo usarlo',
                'file' => 'backup/01-cuando-usarlo.mp3',
                'voice' => 'El backup sirve cuando la grabación entregada no sirve: el audio dañado o en una fase distinta, el video cortado, material que falta al final de la emisión, o cuando necesitas la mejor calidad del día. El botón está en la columna Acciones de la carpeta del día, en vista tabla.',
            ],
            [
                'for' => 'Cómo entrar a tus solicitudes',
                'file' => 'backup/02-entrar-al-historial.mp3',
                'voice' => 'Para ver lo que ya pediste, ve a Mis Archivos. Arriba a la derecha está el botón verde de Backups. Pulsas ahí y se abre tu historial de solicitudes de backup, con el estado de cada una: lista, expirada o revocada.',
            ],
            [
                'for' => 'Cómo abrir la ventana para pedir',
                'file' => 'backup/03-abrir-la-ventana.mp3',
                'voice' => 'Para pedir uno nuevo, entra al canal y baja a la carpeta del día. Al final de esa fila está el icono de backup. Un solo clic abre la ventana de la solicitud, que es la que vemos en el siguiente punto.',
            ],
            [
                'for' => 'Cómo pedirlo',
                'file' => 'backup/04-escribir-el-motivo.mp3',
                'voice' => 'Ya dentro de la ventana, confirma que el canal y la vigencia sean los correctos. Escribe el motivo: qué se oyó mal, qué falta, y desde qué hora. Ese motivo queda en tu historial y el administrador lo lee igual que tú.',
            ],
            [
                'for' => 'Qué recibes',
                'file' => 'backup/05-que-recibes.mp3',
                'voice' => 'Recibes un enlace público de solo lectura, con dos días de vigencia, creado solo para esa solicitud. Si vuelves a pedir el mismo día, el sistema te devuelve el enlace que ya existe en lugar de mintear otro.',
            ],
            [
                'for' => 'Dónde revisar tus backups',
                'file' => 'backup/06-revisar-tus-backups.mp3',
                'voice' => 'Tu historial está en el botón de Backups, dentro de Mis Archivos. Cada fila muestra el canal, la fecha, tu motivo y el estado. Cuando la fila dice Listo, el enlace ya está disponible y se puede abrir.',
            ],
            [
                'for' => 'Abrir o revocar',
                'file' => 'backup/07-abrir-o-revocar.mp3',
                'voice' => 'En una solicitud lista pulsas Abrir para ver el material. Si ya no la necesitas, pulsas Revocar y el enlace se desactiva. Cuando el enlace vence, la fila cambia a Expirado y te invita a pedirlo otra vez.',
            ],
        ],

        'compartidos' => [
            [
                'for' => 'Crear un enlace',
                'file' => 'compartidos/01-crear-un-enlace.mp3',
                'voice' => 'Los enlaces se crean desde Mis Archivos. En la columna Acciones de un archivo o de una carpeta, pulsas Compartir. Ese botón se pinta de azul cuando el elemento ya tiene algún enlace generado, para que distingas a simple vista lo que ya compartiste.',
            ],
            [
                'for' => 'Permisos y vigencia',
                'file' => 'compartidos/02-permisos-y-vigencia.mp3',
                'voice' => 'Aquí eliges el permiso: lectura, escritura o subida. Puedes ponerle contraseña y fecha de caducidad. La casilla de sin vencimiento deja el enlace permanente; úsala solo cuando de verdad se necesite, porque un enlace permanente no se expira solo.',
            ],
            [
                'for' => 'Revocar',
                'file' => 'compartidos/03-revocar.mp3',
                'voice' => 'Cuando termines, elimina el enlace desde Compartidos. Si el material se borra del storage, el enlace deja de funcionar automáticamente. Y ojo: los enlaces que crean otros módulos, como backup o solicitudes, no se editan acá; se revocan en su propio módulo.',
            ],
        ],

        'puntual' => [
            [
                'for' => 'Paso 1 · Estás buscando un medio',
                'file' => 'puntual/01-buscar-el-medio.mp3',
                'voice' => 'Solicitud Puntual reúne los medios en cobertura y te ofrece los que no tienes asignados, porque los tuyos están en Mis Archivos. Es distinto de Grabación a demanda, que puede agregar un medio fuera de cobertura. En el recuadro escribes lo que buscas, por ejemplo Caracol, y ves la lista con el medio, la región y el tipo.',
            ],
            [
                'for' => 'Paso 2 · Sigue los filtros',
                'file' => 'puntual/02-los-filtros.mp3',
                'voice' => 'Al lado del buscador están Todos, Televisión y Radio. Si buscas un canal de televisión, pulsas Televisión. Si buscas una emisora, pulsas Radio. El filtro cambia la lista y no borra lo que escribiste: puedes quitarlo cuando quieras.',
            ],
            [
                'for' => 'Paso 3 · Selecciona el medio',
                'file' => 'puntual/03-seleccionar-el-medio.mp3',
                'voice' => 'Cuando encuentres el medio, mira la fila: trae el número del canal, el nombre y la región. En la columna Acciones, al final de la fila, pulsa Solicitar. Eso abre el formulario de la franja horaria, que es el siguiente punto.',
            ],
            [
                'for' => 'Paso 4 · Elige la franja',
                'file' => 'puntual/04-la-franja.mp3',
                'voice' => 'Escribes la fecha y la hora de inicio y de fin. Puedes consultar la cobertura: el sistema revisa con qué bloques reales está cubierto ese rango. Si pides más de dos horas, la interfaz te va a recomendar el día completo, porque sale más ordenado que recibir muchos enlaces.',
            ],
            [
                'for' => 'Ejemplo y confirmación',
                'file' => 'puntual/05-ejemplo-y-confirmacion.mp3',
                'voice' => 'Un ejemplo concreto: Caracol Televisión, de seis a siete de la tarde, con el motivo revisión de fase de audio del informe. Escribes el motivo y confirmas. Recibes enlaces de solo lectura por tres días, y la solicitud queda registrada aunque después se borren archivos o enlaces.',
            ],
            [
                'for' => 'Control por cliente (admin)',
                'file' => 'puntual/06-control-por-cliente.mp3',
                'voice' => 'Como administrador, la pestaña de Control por cliente te muestra la demanda por cliente y por canal. Puedes exportar el reporte en texto y trabajar sobre una ventana de cuarenta y cinco días, que es la que trae por defecto. Los totales son exactos; el detalle se acota para no saturar la pantalla.',
            ],
        ],

        'grabacion' => [
            [
                'for' => 'Paso 1 · Pega el enlace',
                'file' => 'grabacion/01-pega-el-enlace.mp3',
                'voice' => 'Abre Grabación a demanda. Aquí pegas la página donde se escucha o se ve el medio, no el enlace del stream: el sistema lo encuentra solo. Si ese medio ya está dentro de nuestra cobertura, te avisa para que lo pidas por Solicitud Puntual, que es mucho más barato.',
            ],
            [
                'for' => 'Paso 2 · Espera las palomitas',
                'file' => 'grabacion/02-las-palomitas.mp3',
                'voice' => 'Mientras analiza, aparecen unas líneas con puntitos verdes. Cada punto verde es un paso bien hecho: el sitio se abrió, el patrón se aplicó y el streaming se encontró. Espera sin hacer nada hasta que termine. No necesitas saber qué significa cada palabra.',
            ],
            [
                'for' => 'Paso 3 · Mira el nombre',
                'file' => 'grabacion/03-el-nombre-del-medio.mp3',
                'voice' => 'Cuando termina, el sistema dice que se puede grabar. Arriba aparece el nombre del medio que encontró. Escucha un momento para confirmar que sea la emisora correcta, y pulsa el botón verde: Sí, se escucha.',
            ],
            [
                'for' => 'Paso 4 · Sigue adelante',
                'file' => 'grabacion/04-continuar.mp3',
                'voice' => 'Después pulsas Continuar. No te saltes este punto, porque es el que te lleva a elegir cuándo grabar. Se abre la pantalla de ventana y slot, donde defines la fecha y las horas.',
            ],
            [
                'for' => 'Paso 5 · Elige el día',
                'file' => 'grabacion/05-el-dia.mp3',
                'voice' => 'Aquí aparece la fecha de hoy. Si quieres grabar hoy, no cambies nada. Si lo quieres otro día, pulsa el calendario y elige, o usa los botones rápidos de Mañana y Pasado mañana.',
            ],
            [
                'for' => 'Paso 6 · Media hora',
                'file' => 'grabacion/06-la-franja.mp3',
                'voice' => 'En Desde escribes la hora en que quieres empezar, y en Hasta, la hora en que termina. En el ejemplo son siete de la noche a siete y media: media hora. También tienes botones de una, dos y tres horas. No escribas nada más en esta pantalla.',
            ],
            [
                'for' => 'Paso 7 · El sistema elige el slot',
                'file' => 'grabacion/07-slot-automatico.mp3',
                'voice' => 'A la derecha aparecen los canales libres. El primero se pinta de verde y dice Asignado automático. Eso significa que la grabación ya tiene dónde ponerse. Tú no eliges el slot: el sistema lo asigna y te lo muestra para que lo sepas.',
            ],
            [
                'for' => 'Paso 8 · Confirma',
                'file' => 'grabacion/08-confirmar.mp3',
                'voice' => 'Pulsas Continuar otra vez. Revisa que el medio, la fecha y la hora sean los correctos. Si quieres, escribes un motivo corto. Luego pulsas Confirmar grabación, y con eso la reserva queda programada en el grabador.',
            ],
            [
                'for' => 'Paso 9 · Ya está programada',
                'file' => 'grabacion/09-programada.mp3',
                'voice' => 'Aparece un recuadro verde que dice Grabación programada. El grabador enciende el canal antes de la hora y va guardando los bloques. De tu lado no hay nada más que hacer: la grabación corre sola.',
            ],
            [
                'for' => 'Paso 10 · Mira tus grabaciones',
                'file' => 'grabacion/10-mis-grabaciones.mp3',
                'voice' => 'Pulsas Ver mis grabaciones. Tu fila muestra el medio, el horario de treinta minutos y el estado Programada. Cuando la grabación termina, el botón Ver te abre los enlaces de descarga, que duran tres días.',
            ],
        ],

        'mis_avisos' => [
            [
                'for' => 'Palabras clave',
                'file' => 'mis_avisos/01-palabras-clave.mp3',
                'voice' => 'Mis Avisos busca tus palabras clave dentro de las transcripciones. Tu administrador habilita el módulo y te asigna un cupo de palabras y de búsquedas. Solo aparecen las menciones de tus palabras activas, y el escaneo avanza de forma ordenada, por cada par de palabra y storage.',
            ],
            [
                'for' => 'Ver y escuchar',
                'file' => 'mis_avisos/02-ver-y-escuchar.mp3',
                'voice' => 'Abre una mención para ver el segmento resaltado y reproducir el audio justo en ese punto. El visor respeta tu permiso sobre el storage: si no tienes acceso a ese canal, no puedes escuchar su material, aunque la mención exista.',
            ],
            [
                'for' => 'Recortar un clip',
                'file' => 'mis_avisos/03-recortar-clip.mp3',
                'voice' => 'Si tienes el Editor de Medios habilitado, desde una mención puedes crear un clip con el contexto cercano. El cupo mensual de clips se controla solo: cuando lo alcanzas, el botón se bloquea y te lo dice con un aviso claro en vez de fallar en silencio.',
            ],
        ],

        'editor' => [
            [
                'for' => 'Paso 1 · Tu cupo',
                'file' => 'editor/01-tu-cupo.mp3',
                'voice' => 'Tu usuario tiene el Editor de Medios habilitado. En el dashboard, la tarjeta morada del editor te dice cuántos clips llevas este mes y cuál es tu límite. En el ejemplo dice cero de ciento cincuenta. Si el límite fuera cero, sería ilimitado.',
            ],
            [
                'for' => 'Paso 2 · Toma un video de la raíz',
                'file' => 'editor/02-un-video-de-la-lista.mp3',
                'voice' => 'Entra a Mis Archivos, a un canal, y baja a la carpeta del día. Elige un video de la lista. Puedes abrirlo y reproducirlo antes de recortar, para asegurarte de que sea el material correcto. Más vale seguro: el recorte consume cupo.',
            ],
            [
                'for' => 'Paso 3 · Mueve las líneas',
                'file' => 'editor/03-las-lineas.mp3',
                'voice' => 'Pulsas Editor de corte. Abajo aparece la línea de tiempo. Marcas el inicio con Inicio, avanzas con el botón de diez segundos, y marcas el fin con Fin. La parte verde entre las dos líneas es el recorte, y arriba te dice cuánto va a durar.',
            ],
            [
                'for' => 'Paso 4 · Guarda el recorte',
                'file' => 'editor/04-guardar-el-recorte.mp3',
                'voice' => 'Pulsas Conservar. A la izquierda aparece un segmento con su duración. Luego pulsas Exportar y descargar. El clip se guarda en tu historial, baja al computador, y el contador del cupo mensual baja en uno.',
            ],
            [
                'for' => 'Cupo por usuario (admin)',
                'file' => 'editor/05-cupo-por-usuario.mp3',
                'voice' => 'Como administrador puedes revisar y ajustar los límites. La tabla muestra el acceso, el uso del mes y el tope de cada usuario. Cuando alguien llega al límite, el botón lo dice con un aviso claro. El administrador no tiene tope.',
            ],
        ],

        'medios_puntuales' => [
            [
                'for' => 'Paso 1 · Tu cupo de 10 slots',
                'file' => 'medios_puntuales/01-cupo-de-diez-slots.mp3',
                'voice' => 'Cuando tu cliente habilita Medios Puntuales, recibe un cupo mensual de diez slots dedicados. En esos slots pones tus emisoras a grabar de forma autónoma e independiente, sin pedir cada franja. La tabla lista tus canales con su estado uno por uno.',
            ],
            [
                'for' => 'Paso 2 · Grabación autónoma',
                'file' => 'medios_puntuales/02-grabacion-autonoma.mp3',
                'voice' => 'Cada canal del cupo graba su medio y guarda el material por día. En la columna Acciones tienes Ejecutar, Editar y Limpiar. Después entras a Solicitud Puntual y pides una franja o el día completo de ese material que ya está grabado.',
            ],
            [
                'for' => 'Paso 3 · Ahorro frente a demanda',
                'file' => 'medios_puntuales/03-ahorro-frente-a-demanda.mp3',
                'voice' => 'Grabación a demanda cobra por el rango que pides: media hora, una hora, tres horas. Medios Puntuales es distinto: pagas un cupo mensual por los diez slots y grabas de forma continua. Es un modo robusto, con un ahorro alto cuando grabas todos los días.',
            ],
            [
                'for' => 'Paso 4 · Cómo agregar un canal',
                'file' => 'medios_puntuales/04-agregar-un-canal.mp3',
                'voice' => 'Si tu usuario tiene permiso de administrador, arriba a la derecha aparece el botón de Crear Canal. Al pulsarlo se abre el formulario para configurar un canal nuevo de grabación. Los clientes no ven estos botones: ellos solo usan el resultado en Solicitud Puntual.',
            ],
            [
                'for' => 'Paso 5 · El formulario de creación',
                'file' => 'medios_puntuales/05-formulario-de-creacion.mp3',
                'voice' => 'En el formulario eliges el grabador, escribes el nombre del slot y revisas los espacios disponibles que te dan. Al final pulsas el botón azul de Crear Canal. Con eso el canal queda listo para grabar su medio.',
            ],
            [
                'for' => 'Paso 6 · Entra a editar y pega el link',
                'file' => 'medios_puntuales/06-editar-y-pegar-el-link.mp3',
                'voice' => 'Desde el listado, pulsa Editar en un canal. En el formulario hay un recuadro opcional para cuando solo tienes la página del medio. Ahí pegas el enlace de la página donde se escucha la emisora, y pulsas Extraer link. El sistema analiza la página y busca el stream por ti.',
            ],
            [
                'for' => 'Paso 7 · Lee las palomitas',
                'file' => 'medios_puntuales/07-las-palomitas.mp3',
                'voice' => 'Mientras analiza, aparecen palomitas verdes: sitio inspeccionado, patrón aplicado, streaming activo y streaming obtenido. Al final muestra el enlace detectado y te aclara que el enlace de origen actual solo se reemplaza si tú lo confirmas. Nada cambia por sí solo.',
            ],
            [
                'for' => 'Paso 8 · Actualizar o mantener',
                'file' => 'medios_puntuales/08-actualizar-o-mantener.mp3',
                'voice' => 'Tienes dos botones. Actualizar link reemplaza el enlace de origen por el detectado. Mantener el actual deja todo como estaba. Incluso puedes restaurar el enlace anterior antes de guardar. Es una confirmación tuya, nunca un cambio automático.',
            ],
            [
                'for' => 'Paso 9 · Guardar y Sincronizar',
                'file' => 'medios_puntuales/09-guardar-y-sincronizar.mp3',
                'voice' => 'Al final del formulario está el botón azul de Guardar y Sincronizar. Si elegiste actualizar, púlsalo para enviar el cambio al grabador. Si elegiste mantener el actual, no hace falta guardar nada: el canal sigue exactamente como estaba.',
            ],
        ],

        'soporte' => [
            [
                'for' => 'Qué hace el módulo',
                'file' => 'soporte/01-que-hace-el-modulo.mp3',
                'voice' => 'Soporte toma la información de WhatsApp y te muestra todas las métricas de tus novedades: tablero, tickets, reportes y tiempos de entrega. Entras desde el enlace de Soporte en el menú lateral. Tu acceso se define por el mapeo de cliente, no por un botón en tu perfil.',
            ],
            [
                'for' => 'Los tres relojes',
                'file' => 'soporte/02-los-tres-relojes.mp3',
                'voice' => 'La medición principal es la entrega, calculada con el enlace que se citó en el chat. El acuse se muestra como un estimado. El cierre mide curación, no atención. Un ticket sin enlace citado queda como sin evidencia y no entra en la mediana.',
            ],
            [
                'for' => 'Reportes y períodos',
                'file' => 'soporte/03-reportes-y-periodos.mp3',
                'voice' => 'Los cortes son meses calendario: un mes, tres, seis, doce, o todo el registro. El testigo de cobertura te dice desde cuándo hay registro real para tu alcance, y avisa si el rango se ajustó al inicio. Los gráficos se generan en el servidor, no en tu navegador.',
            ],
            [
                'for' => 'Panel global (admin)',
                'file' => 'soporte/04-panel-global.mp3',
                'voice' => 'Como administrador, la bandeja y el tablero te permiten segmentar por cliente y forzar la actualización de los datos. El recálculo usa la copia local del espejo, así que funciona aunque el servicio de origen esté caído en ese momento.',
            ],
        ],

        'admin_usuarios' => [
            [
                'for' => 'Habilitar opciones',
                'file' => 'admin_usuarios/01-habilitar-opciones.mp3',
                'voice' => 'En Usuarios y permisos decides qué módulos tiene cada persona: el Editor de Medios, Mis Avisos y Soporte. Solicitud Puntual y Grabación a demanda están disponibles para cualquier usuario autenticado; no hay un interruptor que quitar. Cambiar una habilitación se refleja en el menú lateral y en la guía de ese usuario.',
            ],
            [
                'for' => 'Storage y sesiones',
                'file' => 'admin_usuarios/02-storage-y-sesiones.mp3',
                'voice' => 'Los permisos de archivos viven en Storages, con cuatro niveles: lectura, escritura, subida y completo. Las políticas de sesión por usuario se configuran acá y controlan el cierre automático. Eliminar un usuario no altera los storages ni el contenido que hay en ellos.',
            ],
        ],

        'admin_backup' => [
            [
                'for' => 'El vínculo se declara',
                'file' => 'admin_backup/01-el-vinculo-se-declara.mp3',
                'voice' => 'El vínculo de backup se declara, no se adivina. En el storage de origen guardas qué carpeta del árbol de producción le corresponde. Los nombres no coinciden de un lado al otro, por eso la pantalla lee las carpetas desde el disco y avisa si un montaje de red está caído.',
            ],
            [
                'for' => 'Control por cliente',
                'file' => 'admin_backup/02-control-por-cliente.mp3',
                'voice' => 'La sección de solicitudes te muestra quién pide qué. Puedes filtrar por cliente, por estado y por fecha, y exportar el reporte en texto. Es solo lectura: la revocación la hace el cliente desde Mis Archivos, que es la única vía para desactivar un enlace de backup.',
            ],
            [
                'for' => 'Rutas rotas',
                'file' => 'admin_backup/03-rutas-rotas.mp3',
                'voice' => 'Si un storage cambió de disco, su ruta deja de servir y el cliente no ve nada. El botón de Buscar propone candidatos explicados, con una puntuación y el motivo de cada uno. Escanear rutas rotas revisa todos los storages afectados y no escribe nada hasta que eliges Reparar.',
            ],
        ],

        'admin_medios' => [
            [
                'for' => 'Las tres familias',
                'file' => 'admin_medios/01-las-tres-familias.mp3',
                'voice' => 'El catálogo declara los canales de televisión, de radio y de prensa. Televisión y radio se pueden pedir. La prensa se cataloga pero no se solicita, porque su material se fecha por día y no existe una unidad de media hora de prensa: eso no se puede entregar.',
            ],
            [
                'for' => 'Una carpeta, una identidad',
                'file' => 'admin_medios/02-una-carpeta-una-identidad.mp3',
                'voice' => 'Cada medio se ancla al storage que contiene la ruta. No se crea un storage por subcanal, porque la sincronización volvería a catalogar el árbol y duplicaría archivos. Los canales con material pero sin storage se reportan como huérfanos, con su ruta exacta, y el sistema no los crea solo.',
            ],
        ],

        'admin_ia' => [
            [
                'for' => 'Avisos Inteligentes',
                'file' => 'admin_ia/01-avisos-inteligentes.mp3',
                'voice' => 'Avisos Inteligentes controla las palabras clave, los cupos y la cobertura del escaneo por cada par de palabra y storage. Cuando rebobinas o reconcilias un avance, la acción queda registrada en auditoría, y el cambio se ve en la pantalla sin esperar a que venza la cache.',
            ],
            [
                'for' => 'Correcciones y Transcriptor',
                'file' => 'admin_ia/02-correcciones-y-transcriptor.mp3',
                'voice' => 'Correcciones es manual: no hay ninguna tarea automática que gaste modelos de lenguaje sola. El Transcriptor usa la cola de PostgreSQL, staging en paralelo y un freno por histéresis de la cola remota. El procesamiento de históricos se lanza desde su modal, cuando tú lo decides.',
            ],
        ],

        'admin_grabadores' => [
            [
                'for' => 'Cupo por par',
                'file' => 'admin_grabadores/01-cupo-por-par.mp3',
                'voice' => 'El límite de canales no vive en el grabador: vive en la asignación del par entre grabador y usuario. Bajar el límite no borra canales; reporta los excedentes y solo poda cuando confirmas de forma explícita. El administrador no tiene este tope y puede crear sin restricción.',
            ],
            [
                'for' => 'Pool de demanda',
                'file' => 'admin_grabadores/02-pool-de-demanda.mp3',
                'voice' => 'Los canales del pool de demanda se asignan solos a las reservas. Radio mantiene grabando los seis nodos usados más recientemente. Televisión sigue tres horas después de entregar el material, y luego el sistema lo apaga. El estado y el enlace de cada nodo se ven en Configuración del módulo.',
            ],
        ],

        'admin_soporte' => [
            [
                'for' => 'Habilitación por mapeo',
                'file' => 'admin_soporte/01-habilitacion-por-mapeo.mp3',
                'voice' => 'Aquí no hay un interruptor en la ficha del usuario. Basta una fila de mapeo entre el cliente y el usuario, con la habilitación encendida. El nombre visible es el nombre de usuario de Tcloud, así que renombrar un usuario no le rompe sus tickets ni su acceso.',
            ],
            [
                'for' => 'Actualizar datos',
                'file' => 'admin_soporte/02-actualizar-datos.mp3',
                'voice' => 'El botón de Actualizar datos sincroniza el espejo y recalcula los tres relojes en segundo plano, con seguimiento del progreso. Funciona aunque el servicio de origen esté caído, porque el recálculo trabaja sobre la copia local. Ningún request del módulo habla con el servicio de origen.',
            ],
        ],

        'admin_sistema' => [
            [
                'for' => 'Paso 1 · Cómo abrir el submenú',
                'file' => 'admin_sistema/01-abrir-el-submenu.mp3',
                'voice' => 'En el menú lateral, dentro de Administración, está Sistema. Pulsas la flecha para desplegarlo. Adentro aparecen cinco entradas: Sesiones, Redis, PostgreSQL, Correo y Sitios Externos. Un administrador nuevo debe conocerlas una por una, porque cada una controla una cosa distinta de la plataforma.',
            ],
            [
                'for' => 'Paso 2 · Sesiones',
                'file' => 'admin_sistema/02-sesiones.mp3',
                'voice' => 'Sesiones muestra la configuración global: cuántas sesiones simultáneas permite cada usuario y cuánto duran. Abajo está el listado de sesiones activas, con dirección de origen, dispositivo, inicio y vencimiento. Puedes filtrar por correo o por usuario, y cerrar una sesión o cerrar todas.',
            ],
            [
                'for' => 'Paso 3 · Redis',
                'file' => 'admin_sistema/03-redis.mp3',
                'voice' => 'Redis te dice si la conexión está activa, cuánta memoria se usa, cuántos clientes hay conectados y en qué estado están las sesiones. En Mantenimiento están las dos limpiezas: sesiones expiradas y sesiones huérfanas. Úsalas solo cuando el panel informe que hay huérfanas de verdad.',
            ],
            [
                'for' => 'Paso 4 · PostgreSQL',
                'file' => 'admin_sistema/04-postgresql.mp3',
                'voice' => 'PostgreSQL tiene cuatro pestañas: Configuración, Diagrama, Consulta y Respaldo. En Configuración ves el host, el puerto, la base de datos y el usuario. Prueba Conexión verifica el acceso antes de guardar nada. En Respaldo puedes generar una copia de la base cuando la necesites.',
            ],
            [
                'for' => 'Paso 5 · Correo',
                'file' => 'admin_sistema/05-correo.mp3',
                'voice' => 'Correo tiene tres pestañas: Configuración, Plantillas y el registro de envíos. En Configuración están el servidor, el puerto y el usuario. Si dejas la contraseña vacía, se conserva la que ya está guardada. Prueba Conexión envía un correo de prueba sin cambiar la configuración.',
            ],
            [
                'for' => 'Paso 6 · Sites Externos',
                'file' => 'admin_sistema/06-sitios-externos.mp3',
                'voice' => 'Sitios Externos gestiona las páginas web que se incrustan en la plataforma y a quién se le asignan. Cada fila muestra el sitio, su dirección y si está activo. Con Usuarios das acceso persona por persona, y con los iconos de la derecha editas el sitio o lo eliminas.',
            ],
        ],
    ],
];
