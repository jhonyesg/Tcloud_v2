// Fixture de comportamiento del reproductor de la guía — change `guia-plataforma-narracion`.
//
// Corre el JS REAL (public/js/guia-plataforma.js) con el reloj y el DOM simulados, y
// verifica la máquina de estados del audio. Es la regresión del defecto que el verificador
// independiente encontró (L13): la bandera `audioListo` se sobrecargaba ("está sonando" y
// "ya terminó" a la vez), así que una pausa del usuario apenas arrancaba el mp3 dejaba el
// modo automático colgado y en silencio.
//
// Uso: node tests/fixtures/guia_audio_estados.js <ruta-del-js>
// Sale 0 con todos los comportamientos correctos, 1 con alguno roto.

const fs = require('fs');
const rutaJs = process.argv[2];
if (!rutaJs || !fs.existsSync(rutaJs)) {
  console.error('fixture: falta el JS de la guía');
  process.exit(1);
}

global.window = { addEventListener() {}, removeEventListener() {} };
global.document = { body: { style: {}, contains: () => true }, querySelector: () => null };

let tick = null;
global.setInterval = (f) => { tick = f; return 1; };
global.clearInterval = () => {};
global.setTimeout = () => 1;      // la cola no corre acá: se aísla solo el watchdog
global.clearTimeout = () => {};

eval(fs.readFileSync(rutaJs, 'utf8'));
const d = global.window.guiaPlataforma({
  modulos: [{
    id: 'archivos', title: 'Mis Archivos', route: '#', summary: '',
    steps: [1, 2, 3, 4, 5, 6].map((n) => ({ title: 'P' + n, text: 't' + n, audio: '/a' + n + '.mp3' })),
  }],
  autoplay_ms: 16000, fallback_ms: 16000, cola_ms: 1500,
  narracion_autoplay: true, autoplay_default: false,
});

d._audioEl = {
  paused: true, ended: false, readyState: 0, duration: 14, currentTime: 0,
  addEventListener() {}, setAttribute() {}, getAttribute() { return null; },
  removeAttribute() {}, load() {},
  pause() { this.paused = true; },
  play() { this.paused = false; return Promise.resolve(); },
};

d.iniciar('archivos', false);
d.reproduciendo = true;
d._montarPaso();

const fallos = [];
const caso = (nombre, estado, desde, ciclos, debeAvanzar) => {
  d.abierto = true;
  d.chooser = false;
  d.irA(desde);
  d.estadoAudio = estado;
  d._reiniciarTimer();
  const antes = d.indice;
  for (let i = 0; i < ciclos; i++) { if (tick) tick(); }
  const avanzo = d.indice !== antes;
  const ok = avanzo === debeAvanzar;
  console.log(`  ${ok ? 'OK  ' : 'FAIL'}  ${nombre}: ${avanzo ? 'avanza' : 'espera'} (esperado ${debeAvanzar ? 'avanzar' : 'esperar'})`);
  if (!ok) fallos.push(nombre);
};

// Los estados que ESPERAN: hay narración viva o el usuario pidió pausa a propósito.
caso('sonando  · la narración sigue', 'sonando', 0, 3, false);
caso('pausado  · el usuario pausó en t=0 (el defecto L13)', 'pausado', 0, 3, false);
caso('terminado · la cola tiene su propio timeout', 'terminado', 1, 3, false);
// Los estados que AVANZAN: no hay nada esperando de verdad, y colgar el recorrido
// sería el defecto que este modo promueve.
caso('cargando · el mp3 nunca llegó a sonar', 'cargando', 2, 2, true);
caso('error    · el archivo no se pudo cargar', 'error', 3, 2, true);
caso('sin_audio · punto sin mp3', 'sin_audio', 4, 2, true);

// Esc cierra el panel de elección: el botón de ese panel dice «Cerrar (Esc)».
d.abierto = true;
d.chooser = true;
d.onKeydown({ key: 'Escape', preventDefault() {} });
const escChooser = !d.abierto;
console.log(`  ${escChooser ? 'OK  ' : 'FAIL'}  Escape en el panel de elección cierra`);
if (!escChooser) fallos.push('Escape en chooser');

console.log(fallos.length === 0
  ? 'fixture: máquina de estados del audio correcta'
  : `fixture: ${fallos.length} comportamiento(s) roto(s): ${fallos.join(', ')}`);
process.exit(fallos.length === 0 ? 0 : 1);
