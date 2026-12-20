#!/usr/bin/env python3
"""
Renderizador de páginas del extractor con IA (change `grabacion-ia-extractor`, T4.1).

Renderiza una página con Chrome headless (vía Playwright, usando el Chrome del
sistema) e imprime JSON en stdout:

  {"html": "<…HTML renderizado (trim)…>",
   "encontre": ["https://...m3u8", "https://...mp3", ...],
   "estado": "ok"|"error",
   "error": "…?"}

Los `encontre` son los requests DE RED que la página solicitó a los hosts de
media (m3u8/mp3/…) — evidencia real, no conjeturas del modelo: el LLM solo
elige entre ellos si aparecen.

SEGURIDAD (SSRF, spec `grabacion-ia-extraction`):
  - esquema solo http/https;
  - DNS resuelto ANTES de navegar: hosts privados/loopback/link-local/metadata
    se rechazan sin abrir socket;
  - sin cookies ni sesión del admin: contexto de navegador efímero en /tmp.

Corre en el MISMO host que PHP-FPM, como usuario `www` (PHP ya es www, así que
la llamada es un `exec()` directo, sin sudo y sin sudoers).
"""

import ipaddress
import json
import os
import socket
import sys
import tempfile
import urllib.parse
import uuid

TIMEOUT_MS = 25_000
LIMITE_HTML = 300 * 1024

EXTENSIONES_STREAM = (
    ".m3u8", ".mp3", ".aac", ".m3u", ".mpd", ".mp4", ".ts", ".m4a",
    ".ogg", ".oga", ".opus", ".flac", ".wma", ".wav", ".pls",
)

# Rutas/consultas típicas de icecast/shoutcast/playout SIN extensión.
PISTAS_URL = (
    "/stream", "/;icecast", "listen", "/live", "1935", ";type=", "stream=",
)

# Selectores de play para DISPARAR el stream (muchas emisoras no piden
# nada hasta que el usuario hace clic).
SELECTORES_PLAY = (
    "button.station_play",
    "button.b-play",
    "button[aria-label*='en vivo' i]",
    "button[aria-label*='escuchar' i]",
    "button[title*='radio en vivo' i]",
    ".vjs-big-play-button",
    "button[aria-label*='play' i]",
    "button[title*='reprod' i]",
    ".btn-play",
    "#btnPlay",
    "button.play",
)


def _destino_publico(url: str) -> tuple[bool, str]:
    """Guarda SSRF: http/https único y DNS hacia IP pública."""
    try:
        parseado = urllib.parse.urlparse(url)
        esquema = (parseado.scheme or "").lower()
        if esquema not in ("http", "https"):
            return False, f"esquema no permitido: {esquema or 'vacío'}"

        host = parseado.hostname
        if not host or len(host) > 253:
            return False, "host inválido"

        try:
            direcciones = {info[4][0] for info in socket.getaddrinfo(host, None)}
        except socket.gaierror:
            return False, "el host no resuelve (DNS)"

        for ip in direcciones:
            d = ipaddress.ip_address(ip)
            if (d.is_private or d.is_loopback or d.is_link_local
                    or d.is_multicast or d.is_reserved or d.is_unspecified):
                return False, "destination privado bloqueado (SSRF)"

        return True, ""
    except Exception as exc:  # pragma: no cover
        return False, f"URL inválida: {exc}"


def _es_stream(url: str) -> bool:
    parseado = urllib.parse.urlparse(url)
    blanco = (parseado.path + "?" + (parseado.query or "")).lower()
    if any(blanco.endswith(ext) or (ext + "?") in blanco for ext in EXTENSIONES_STREAM):
        return True
    return any(pista in blanco for pista in PISTAS_URL)


HOSTS_PUBLICIDAD = (
    "2mdn.net", "googlevideo.com", "doubleclick.net", "googlesyndication.com",
    "googleadservices.com", "scorecardresearch.com", "yieldmo.com",
    "rubiconproject.com", "bqstreamer.com", "analytics.google.com",
    "minutemediaservices.com",
)


def _host_media_legitimo(url: str) -> bool:
    """Solo http(s) y fuera de hosts de publicidad/analítica conocidos."""
    try:
        p = urllib.parse.urlparse(url)
        if (p.scheme or "").lower() not in ("http", "https"):
            return False
        h = (p.hostname or "").lower()
        if not h:
            return False
        return not any(h == d or h.endswith("." + d) for d in HOSTS_PUBLICIDAD)
    except Exception:
        return False


def main() -> int:
    args = sys.argv[1:]
    if not args:
        print(json.dumps({"estado": "error", "error": "URL requerida", "html": "", "encontre": []}))
        return 0

    url = args[0]
    espera_ms = 3_500
    if "--espera-ms" in args:
        idx = args.index("--espera-ms")
        if idx + 1 < len(args):
            try:
                espera_ms = max(500, min(20_000, int(args[idx + 1])))
            except ValueError:
                pass

    ok_url, motivo = _destino_publico(url)
    if not ok_url:
        print(json.dumps({"estado": "error", "error": f"SSRF: {motivo}", "html": "", "encontre": []}))
        return 0

    try:
        from playwright.sync_api import sync_playwright
    except Exception as exc:
        print(json.dumps({"estado": "error", "error": f"playwright ausente: {exc}", "html": "", "encontre": []}))
        return 0

    perfiles = tempfile.gettempdir()
    perfil = os.path.join(perfiles, f"tcloud_render_{uuid.uuid4().hex}")
    encontrados = []
    media_urls = []
    media_status = {}

    try:
        with sync_playwright() as p:
            navegador = p.chromium.launch(
                executable_path="/usr/bin/google-chrome",
                headless=True,
                args=["--no-sandbox", "--disable-dev-shm-usage", "--mute-audio"],
            )

            def _capturar(request):
                # SIN DNS aquí: resolver por request en el hilo del driver
                # bloquea Playwright y el render se pasaba de 50 s.
                # Los hosts privados por IP literal y localhost se descartan
                # por texto; el DNS de los candidatos filtrados se verifica
                # UNA VEZ al final (son pocos).
                try:
                    destino = request.url
                    host = (urllib.parse.urlparse(destino).hostname or "").lower()
                    if not host:
                        return
                    if host in ("localhost", "127.0.0.1", "0.0.0.0", "metadata.google.internal"):
                        return
                    if host.endswith(".local") or host.endswith(".internal"):
                        return
                    try:
                        if ipaddress.ip_address(host).is_private:
                            return
                    except ValueError:
                        pass
                    if request.resource_type == "media":
                        if _host_media_legitimo(destino):
                            media_urls.append(destino)
                            encontrados.append(destino)
                    elif _es_stream(destino) and _host_media_legitimo(destino):
                        encontrados.append(destino)
                except Exception:
                    return

            def _capturar_respuesta(response):
                try:
                    if response.request.resource_type == "media" and _host_media_legitimo(response.url):
                        media_status[response.url] = int(response.status)
                except Exception:
                    return

            def _capturar_fallo(request):
                try:
                    if request.resource_type == "media" and _host_media_legitimo(request.url):
                        media_status.setdefault(request.url, 0)
                except Exception:
                    return

            contexto = navegador.new_context(
                user_agent="Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/151 Safari/537.36",
                viewport={"width": 1280, "height": 720},
                storage_state=None,
            )
            def _abortar_publicidad(route):
                try:
                    h = (urllib.parse.urlparse(route.request.url).hostname or "").lower()
                    if h and any(h == d or h.endswith("." + d) for d in HOSTS_PUBLICIDAD):
                        route.abort()
                        return
                except Exception:
                    pass
                route.continue_()

            contexto.route("**/*", _abortar_publicidad)
            contexto.on("request", _capturar)
            contexto.on("response", _capturar_respuesta)
            contexto.on("requestfailed", _capturar_fallo)
            pagina = contexto.new_page()

            # wait_until="commit": esperar "domcontentloaded" en sitios con
            # muchos scripts (onlineradiobox.ru) se pasa de 25s; el commit
            # devuelve el control en cuanto hay respuesta y el wait_for_timeout
            # deja que el player haga su trabajo.
            respuesta = pagina.goto(url, timeout=TIMEOUT_MS, wait_until="commit")
            pagina.wait_for_timeout(espera_ms)

            # Disparar la reproducción: sin click, muchas páginas no piden el
            # stream. Si ningún selector aparece, seguimos sin tocar nada.
            clickeado = False
            for sel in SELECTORES_PLAY:
                try:
                    pagina.click(sel, timeout=900)
                    clickeado = True
                    break
                except Exception:
                    continue

            # Esperar a que el player cargue la señal en vivo. Si ya hay una
            # respuesta media 2xx o un <audio>/<video> reproduciendo, no se
            # agota la espera completa.
            def _reproduciendo() -> bool:
                if any(200 <= int(st) < 300 for st in media_status.values()):
                    return True
                try:
                    return bool(pagina.evaluate("""(urls) => Array.from(document.querySelectorAll('audio,video')).some(e => {
                        const src = e.currentSrc || e.getAttribute('src') || '';
                        return src.toLowerCase().startsWith('http') && urls.includes(src)
                            && !e.paused && (e.readyState >= 2 || e.currentTime > 0);
                    })""", media_urls))
                except Exception:
                    return False

            if clickeado:
                espera_max_ms = 5000
                transcurrido = 0
                while transcurrido < espera_max_ms and not _reproduciendo():
                    pagina.wait_for_timeout(250)
                    transcurrido += 250

            reproducido = _reproduciendo()

            html = pagina.content()
            if len(html) > LIMITE_HTML:
                html = html[:LIMITE_HTML]

            navegador.close()

        # Verificación de red UNA VEZ al final: los candidatos que resuelven
        # a red interna salen de la lista (no los ve el modelo).
        def _publico(u):
            h = urllib.parse.urlparse(u).hostname or ""
            if not h:
                return False
            if h in ("localhost", "127.0.0.1", "0.0.0.0", "metadata.google.internal"):
                return False
            if h.endswith(".local") or h.endswith(".internal"):
                return False
            try:
                ipaddress.ip_address(h)
                return False  # literal IP en media nunca es legítimo aquí
            except ValueError:
                pass
            try:
                for info_ in socket.getaddrinfo(h, None):
                    d = ipaddress.ip_address(info_[4][0])
                    if d.is_private or d.is_loopback or d.is_link_local:
                        return False
            except (socket.gaierror, OSError):
                return False
            return True

        dedup = [u for u in dict.fromkeys(encontrados) if _publico(u)][:40]
        media_publicas = [u for u in dict.fromkeys(media_urls) if _publico(u)][:20]
        status_publicos = {u: st for u, st in media_status.items() if u in media_publicas}
        print(json.dumps({
            "estado": "ok",
            "status_http": respuesta.status if respuesta else None,
            "html": html,
            "encontre": dedup,
            "media": media_publicas,
            "media_status": status_publicos,
            "reproducido": bool(reproducido),
        }))
        return 0

    except Exception as exc:
        print(json.dumps({"estado": "error", "error": str(exc)[:300], "html": "", "encontre": encontrados[:10], "media": [], "media_status": {}, "reproducido": False}))
        return 0

    finally:
        if os.path.isdir(perfil):
            import shutil
            shutil.rmtree(perfil, ignore_errors=True)


if __name__ == "__main__":
    sys.exit(main())
