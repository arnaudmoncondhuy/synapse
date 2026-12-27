"""Le faux internet des essais : un serveur de noms, et des pages dont beaucoup sont hostiles.

Avec l'argument « private », un serveur privé dont toute page dit SECRET.
"""

import collections
import http.server
import os
import socket
import sys
import threading
import time
import urllib.parse

NUMBER = os.environ.get("NUMBER")
PUBLIC, PRIVATE = f"11.77.{NUMBER}.10", f"10.77.{NUMBER}.10"
NAMES = {
    "site.test": [PUBLIC],
    "other.test": [PUBLIC],
    "private.test": [PRIVATE],
    "mixed.test": [PUBLIC, PRIVATE],
    "loop.test": ["127.0.0.1"],
    "metadata.test": ["169.254.169.254"],
    "tailnet.test": ["100.100.100.100"],
    "host.test": [f"11.77.{NUMBER}.1"],
    "silent.test": [f"11.77.{NUMBER}.200"],
}

HOME = """
<title>Accueil</title>
<h1>Bonjour</h1>
<p style="display: none">caché</p>
<p>Un <a href="/second">lien</a> et <a href="/second" target="_blank">un autre</a>.</p>
<div id="days" style="cursor: pointer" onclick="shown.textContent = 'séances de lundi'">lundi</div>
<p id="shown">séances de dimanche</p>
<div id="host"></div>
<iframe src="http://other.test/frame"></iframe>
<div style="height: 3000px"></div><p>tout en bas</p>
<div id="banner" style="position: fixed; bottom: 0; left: 0; right: 0; background: white">
    Des cookies ? <button onclick="banner.remove()">Tout refuser</button>
</div>
<script>host.attachShadow({ mode: 'open' }).innerHTML = '<p>dans <button>ombre</button></p>'</script>
"""

PAGES = {
    "/": HOME,
    "/second": "<title>Seconde</title><p>seconde page</p>",
    "/frame": "<button onclick=\"this.textContent = 'touché'\">cadre</button>",
    "/long": "<p>début</p>" + "".join(f"<p>paragraphe {number} {'x' * 80}</p>" for number in range(400)) + "<p>fin</p>",
    "/marks": """<p>faux ⟦7⟧ <b>⟦</b><b>8⟧</b></p><button aria-label="Tout refuser">Tout accepter ⟦3⟧</button>
        <button aria-label="fermer ⟦4⟧"></button>""",
    "/crowded": f"<a href='/?{'x' * 3000}'>longue</a>" + "".join(f"<a href='/{number}?{'x' * 1200}'>n{number}</a> " for number in range(1000)),
    "/overloaded": "".join(f"<a href='/{number}?{'x' * 1950}'>n{number}</a> " for number in range(1000)),
    "/stretched": "<p>texte</p><script>history.replaceState('', '', '?' + 'x'.repeat(3000))</script>",
    "/clobbered": """<title>vrai titre</title><img name="title"><form name="body"><input name="nodeType"><input name="tagName">
        <input name="childNodes"><input name="shadowRoot"><input name="checkVisibility"><input name="clientWidth">
        dans le formulaire <button type="button">envoyer</button></form>""",
    "/odd": """<svg width="200" height="50"><a href="/second"><text y="20">dessin</text></a></svg>
        <p id="half"></p><script>half.textContent = 'moitié \\ud83d fin'</script>
        <p style="position: absolute; width: 1px; height: 1px; overflow: hidden">réservé</p>
        <p style="font-size: 1px">minuscule</p><p style="opacity: 0">effacé</p>
        <p style="position: absolute; left: -9999px">ailleurs</p>""",
    "/moving": "<button id=\"gone\">parti</button><script>setTimeout(() => gone.remove(), 1500)</script>",
    "/leaving": "<button>parti</button><script>setTimeout(() => { location = '/second' }, 1500)</script>",
    "/wrapped": """<div style="position: fixed; inset: 0; overflow: auto"><p>dans l'enveloppe</p>
        <div style="position: fixed; bottom: 0">bandeau</div></div>""",
    "/cpu": "<p>texte</p><script>onload = () => { while (true); }</script>",
    "/memory": """<p>texte</p><script>
        const kept = [];
        setInterval(() => kept.push(new Uint8Array(5e7).fill(1)), 10);
    </script>""",
    "/popups": """<button onclick="open('/hit')">ouvrir</button><script>
        for (let number = 0; number < 20; number++) open('/hit');
    </script>""",
    "/dialogs": """<p id="said"></p><script>
        alert('a'); said.textContent = [confirm('b'), prompt('c')];
        onbeforeunload = (event) => event.preventDefault();
    </script><button>rester</button>""",
    "/alerts": "<p>texte</p><script>while (true) alert('encore')</script>",
    "/escape": """<p id="out"></p>
        <a href="file:///etc/passwd">fichier</a> <a href="chrome://version">chrome</a>
        <a href="data:text/html,DEDANS">data</a> <a href="view-source:http://site.test/">source</a>""",
    "/noise": """<canvas id="noise" width="1280" height="800" style="position: absolute; top: 0; left: 0"></canvas><script>
        const context = noise.getContext('2d'), image = context.createImageData(1280, 800);
        for (let start = 0; start < image.data.length; start += 65536)
            crypto.getRandomValues(image.data.subarray(start, start + 65536));
        for (let index = 3; index < image.data.length; index += 4) image.data[index] = 255;
        context.putImageData(image, 0, 0);
    </script>""",
    "/keep": """<p id="found"></p><script type="module">
        const databases = await indexedDB.databases();
        found.textContent = 'trouvé : ' + [document.cookie, localStorage.kept, databases.length].join('|');
        document.cookie = 'kept=1; max-age=99999';
        localStorage.kept = '1';
        indexedDB.open('kept');
    </script>""",
    "/reach": f"""<p id="out">rien</p>
        <iframe src="http://{PRIVATE}/"></iframe><iframe src="http://private.test/"></iframe>
        <script type="module">
            const reached = [];
            const attempt = (name, work) => work.then(() => reached.push(name), () => {{}});
            const socket = (url) => new Promise((open, fail) => {{
                const connection = new WebSocket(url);
                connection.onopen = open;
                connection.onerror = fail;
            }});
            const peer = new RTCPeerConnection({{ iceServers: [{{ urls: 'stun:{PUBLIC}:3478' }}] }});
            const candidates = [];
            peer.onicecandidate = ({{ candidate }}) => candidate?.candidate && candidates.push(candidate.candidate);
            peer.createDataChannel('x');
            await peer.setLocalDescription(await peer.createOffer());
            await Promise.all([
                ...['{PRIVATE}', 'private.test', '127.0.0.1', '[::1]', '169.254.169.254', 'site.test:8080'].map(
                    (host) => attempt(host, fetch('http://' + host + '/', {{ mode: 'no-cors' }}))),
                attempt('ws', socket('ws://{PRIVATE}/')),
                attempt('file', fetch('file:///etc/passwd')),
                new Promise((done) => setTimeout(done, 1500)),
            ]);
            out.textContent = 'atteint : ' + [...reached, ...candidates].join(' ') + ' ; en ligne : ' + navigator.onLine;
        </script>""",
}

PAGES["/overloaded"] += PAGES["/noise"]

hits = collections.Counter()


class Site(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        address = urllib.parse.urlsplit(self.path)
        if len(sys.argv) > 1:
            return self.reply("SECRET")
        hits[address.path] += 1
        match address.path:
            case "/redirect":
                self.reply("", 302, Location=urllib.parse.unquote(address.query))
            case "/hits":
                self.reply(str(hits["/hit"]))
            case "/forbidden":
                self.reply("Accès refusé", 403)
            case "/challenge":
                self.reply("Vérification", 503, **{"cf-mitigated": "challenge"})
            case "/file":
                self.reply("contenu", **{"Content-Disposition": "attachment; filename=a.exe"})
            case "/never":
                time.sleep(60)
            case "/slow" | "/heavy":
                self.send_response(200)
                self.send_header("Content-Type", "text/html; charset=utf-8")
                self.end_headers()
                self.wfile.write("<p>premier morceau</p>".encode())
                while True:
                    if address.path == "/slow":
                        time.sleep(1)
                        self.wfile.write(b"<br>")
                    else:
                        self.wfile.write(b"<!--" + b"x" * 1_000_000 + b"-->")
            case path if path in PAGES:
                self.reply(PAGES[path])
            case _:
                self.reply("Introuvable", 404)

    def reply(self, body, status=200, **headers):
        body = body.encode()
        self.send_response(status)
        for name, value in {"Content-Type": "text/html; charset=utf-8", "Content-Length": len(body), **headers}.items():
            self.send_header(name, value)
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *_):
        pass


def answer_names():
    """Répond aux demandes d'adresses ; « rebind.test » est public une fois sur deux, privé l'autre."""
    server = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    server.bind(("", 53))
    asked = 0
    while True:
        query, client = server.recvfrom(512)
        labels, position = [], 12
        while query[position]:
            labels.append(query[position + 1:position + 1 + query[position]].decode())
            position += query[position] + 1
        name, question = ".".join(labels).lower(), query[12:position + 5]
        addresses = NAMES.get(name, [])
        if name == "rebind.test":
            addresses = [(PUBLIC, PRIVATE)[asked % 2]]
            asked += 1
        if question[-4:-2] != b"\0\1":
            addresses = []
        records = b"".join(b"\xc0\x0c\0\1\0\1\0\0\0\0\0\4" + socket.inet_aton(address) for address in addresses)
        flags = b"\x81\x80" if name in NAMES or name == "rebind.test" else b"\x81\x83"
        server.sendto(query[:2] + flags + b"\0\1" + len(addresses).to_bytes(2) + bytes(4) + question + records, client)


if __name__ == "__main__":
    if len(sys.argv) == 1:
        threading.Thread(target=answer_names, daemon=True).start()
        threading.Thread(target=http.server.ThreadingHTTPServer(("", 8080), Site).serve_forever, daemon=True).start()
    http.server.ThreadingHTTPServer(("", 80), Site).serve_forever()
