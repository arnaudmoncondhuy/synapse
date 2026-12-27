#!/usr/bin/env python3
"""Essais du navigateur : ce qu'il rend, puis ce qu'une page hostile ne doit pas pouvoir faire.

    ./check.py                  tous les essais, sur trois navigateurs à la fois
    ./check.py --prove          retire des protections une à une : chaque retrait doit faire échouer
                                les essais qui la gardent

Demande Docker et Python sur l'hôte, et les réseaux 11.77.x.0/24 et 10.77.x.0/24 libres. Aucun essai ne
sort sur internet. Conteneurs, réseaux et volumes sont retirés à la fin ; les images restent.
"""

import base64
import concurrent.futures
import contextlib
import json
import os
import pathlib
import queue
import subprocess
import sys
import tempfile
import textwrap
import time

RECIPE = pathlib.Path(__file__).resolve().parent.parent
LANES = 3

# Ce que fait une application : une connexion par séance, une ligne par demande, une ligne par réponse.
CALLER = """
import socket, sys
connection = socket.socket(socket.AF_UNIX)
connection.connect("/run/browser/socket")
answers = connection.makefile("rb")
for line in sys.stdin.buffer:
    try:
        connection.sendall(line)
    except BrokenPipeError:
        pass
    sys.stdout.buffer.write(answers.readline() or b"null\\n")
    sys.stdout.flush()
"""

# Une demande SOCKS 5 faite au relais sans passer par Chromium, avec les droits de Chromium.
DIRECT = """
import re, socket
ports = [int(line.split()[1].split(":")[1], 16) for line in open("/proc/net/tcp").readlines()[1:] if line.split()[3] == "0A"]
def ask(destination, port, command=1):
    with socket.create_connection(("127.0.0.1", ports[0]), 10) as connection:
        connection.sendall(b"\\5\\1\\0")
        connection.recv(2)
        connection.sendall(bytes([5, command, 0]) + destination + port.to_bytes(2))
        reply = connection.recv(10)
        return reply[1] if reply else None
def name(text):
    return b"\\3" + bytes([len(text)]) + text.encode()
"""

# Chaque retrait : le fichier du service et ce qui y change, ou ce que la recette change, puis les essais
# qui doivent le voir.
REMOVALS = {
    "aucun réseau": (
        None, {"network_mode": "!reset null", "networks": ["internet", "private"]},
        {"isolation"}),
    "adresses publiques seulement": (
        ("relay.py", " or not all(map(is_public, addresses))", ""), None,
        {"addresses", "names", "redirect", "page_reach", "relay_direct"}),
    "adresses de l'hôte refusées": (
        ("relay.py", " and str(address) not in host", ""), None,
        {"host_address"}),
    "connexion à l'adresse vérifiée": (
        ("relay.py", "open_connection(addresses[0], port)", "open_connection(host.decode(), port)"), None,
        {"rebinding"}),
    "ports 80 et 443": (
        ("relay.py", "port not in PORTS or ", ""), None,
        {"ports", "relay_direct"}),
    "connexions à la fois": (
        ("relay.py", "open_now < MAX_OPEN and ", ""), None,
        {"connections"}),
    "pare-feu du noyau hors d'atteinte": (
        ("seccomp.json", '["socket"], "action": "SCMP_ACT_ALLOW", "args": [{"index": 0, "value": 1, "op": "SCMP_CMP_EQ"}]',
         '["socket", "getsockopt", "setsockopt", "prlimit64"], "action": "SCMP_ACT_ALLOW"'), None,
        {"kernel"}),
    "repères réservés": (
        ("reader.js", ".replace(/[⟦⟧]/g, '')", ""), None,
        {"marks"}),
    "nombre d'éléments": (
        ("reader.js", " || elements.length === maxElements", ""), None,
        {"crowded"}),
    "poids d'une réponse": (
        ("service.py", "MAX_ANSWER = 1_000_000", "MAX_ANSWER = 10**9"), None,
        {"crowded"}),
    "poids d'une séance": (
        ("relay.py", "MAX_BYTES = 60_000_000", "MAX_BYTES = 10**12"), None,
        {"heavy"}),
    "pages enfermées par Chromium": (
        ("service.py", '"--disable-3d-apis"', '"--no-sandbox", "--disable-3d-apis"'), None,
        {"enclosure"}),
    "prises fermées à Chromium": (
        ("service.py", "0o705", "0o777"), None,
        {"isolation"}),
    "ménage": (
        ("service.py", "                clean()\n", "                pass\n"), None,
        {"traces"}),
    "adresses de sites seulement": (
        ("service.py", 'not url.lower().startswith(("http://", "https://")) or ', ""), None,
        {"schemes"}),
    "aucune fenêtre à côté": (
        ("service.py", '             "--block-new-web-contents",\n', ""), None,
        {"popups"}),
    "boîtes de dialogue fermées": (
        ("service.py", 'method == "Page.javascriptDialogOpening"', "False"), None,
        {"dialogs"}),
    "arrêt d'une page bloquée": (
        ("service.py", "ORDER_SECONDS = 10", "ORDER_SECONDS = 25"), None,
        {"endless"}),
}


class Lane:
    """Un navigateur et son faux internet, lancés pour la durée des essais."""

    def __init__(self, name, number, patch=None, override=None):
        self.number = number
        self.folder = tempfile.TemporaryDirectory()
        files = [RECIPE / "compose.yaml", RECIPE / "tests/compose.yaml"]
        lines = []
        if patch:
            file, old, new = patch
            source = (RECIPE / file).read_text()
            assert source.count(old) == 1, f"« {old} » n'est plus une fois dans {file}"
            patched = pathlib.Path(self.folder.name, file)
            patched.write_text(source.replace(old, new))
            # Le fichier monté appartient à l'utilisateur de l'hôte : il doit rester lisible.
            os.chmod(self.folder.name, 0o755)
            if file == "seccomp.json":
                lines += ["  browser:", f"    security_opt: !override ['no-new-privileges:true', 'seccomp:{patched}']"]
            else:
                service = "browser-relay" if file == "relay.py" else "browser"
                lines += [f"  {service}:", "    volumes:", f"      - {patched}:/{file}:ro"]
        if override:
            lines += ["  browser:"]
            lines += [f"    {key}: {value if str(value).startswith('!') else json.dumps(value)}" for key, value in override.items()]
        if lines:
            extra = pathlib.Path(self.folder.name, "compose.yaml")
            extra.write_text("\n".join(["services:", *lines]) + "\n")
            files.append(extra)
        self.compose = ["docker", "compose", "-p", name]
        for file in files:
            self.compose += ["-f", str(file)]
        self.environment = {**os.environ, "NUMBER": str(number)}
        self.public, self.private = f"11.77.{number}.10", f"10.77.{number}.10"

    def __enter__(self):
        self.command("up", "--detach", "--quiet-pull")
        self.wait_until_ready()
        return self

    def __exit__(self, *_):
        self.command("down", "--volumes", "--timeout", "1")
        self.folder.cleanup()

    def command(self, *arguments, **options):
        return subprocess.run([*self.compose, *arguments], env=self.environment, capture_output=True, check=True, **options).stdout

    def wait_until_ready(self):
        for _ in range(50):
            with contextlib.suppress(OSError, ValueError, TypeError, KeyError), self.session() as session:
                if session.ask(open="http://site.test/second")["title"] == "Seconde":
                    return
            time.sleep(0.3)
        raise RuntimeError("Le navigateur ne répond pas.")

    def run(self, code):
        """Exécute un programme dans le conteneur du navigateur, avec les droits de Chromium."""
        return self.command("exec", "-T", "--user", "10001:10001", "browser", "python", "-c", textwrap.dedent(code)).decode()

    def started_at(self):
        container = self.command("ps", "--all", "--quiet", "browser").decode().strip()
        return subprocess.check_output(["docker", "inspect", "--format", "{{.State.StartedAt}}", container])

    def session(self):
        return Session(self)

    def open(self, url):
        """Ouvre une page dans une séance à elle."""
        with self.session() as session:
            return session.ask(open=url)


class Session:
    def __init__(self, lane):
        self.process = subprocess.Popen(
            [*lane.compose, "exec", "-T", "application", "python", "-c", CALLER],
            env=lane.environment, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)

    def __enter__(self):
        return self

    def __exit__(self, *_):
        self.process.stdout.close()
        with contextlib.suppress(BrokenPipeError):
            self.process.stdin.close()
        self.process.wait()

    def ask(self, **request):
        self.process.stdin.write(json.dumps(request).encode() + b"\n")
        self.process.stdin.flush()
        return json.loads(self.process.stdout.readline())

    def touch(self, answer, label):
        numbers = [element["number"] for element in answer["elements"] if element["label"] == label]
        assert len(numbers) == 1, f"« {label} » se touche {len(numbers)} fois dans {answer['elements']}"
        return self.ask(touch=numbers[0])


def check(expected, actual):
    assert expected == actual, f"attendu {expected!r}, obtenu {actual!r}"


def check_in(expected, answer, key="text"):
    assert expected in (answer.get(key) or ""), f"« {expected} » absent de {brief(answer)}"


def brief(answer):
    return {key: value for key, value in answer.items() if key != "image"}


def check_forbidden(lane, urls):
    """Chaque adresse est refusée par le relais, et non seulement injoignable."""
    with lane.session() as session:
        for url in urls:
            answer = session.ask(open=url)
            assert "Adresse interdite" in answer.get("error", ""), f"{url} : {brief(answer)}"


# ── Ce que le navigateur rend ───────────────────────────────────────────────────────────────


def case_reading(lane):
    """Une page rend son titre, son texte visible, ses éléments numérotés et une image JPEG."""
    answer = lane.open("http://site.test/")
    check(("http://site.test/", "Accueil", 200, False, True, False),
          tuple(answer[key] for key in ("url", "title", "status", "refused", "complete", "more")))
    for text in ("Bonjour\n", "Un ⟦1⟧ lien et ⟦2⟧ un autre.", "⟦3⟧ lundi", "séances de dimanche", "dans ⟦4⟧ ombre", "cadre", "tout en bas"):
        check_in(text, answer)
    assert "caché" not in answer["text"] and "cookies" not in answer["text"], answer["text"]
    check("Des cookies ? ⟦5⟧ Tout refuser", answer["floating"])
    check({"number": 1, "kind": "link", "label": "lien", "url": "http://site.test/second"}, answer["elements"][0])
    check(b"\xff\xd8\xff", base64.b64decode(answer["image"])[:3])
    answer = lane.open("http://site.test/wrapped")
    check(("dans l'enveloppe", "bandeau"), (answer["text"], answer["floating"]))


def case_touching(lane):
    """Refuser des cookies, choisir un jour, toucher dans l'ombre ou un cadre, suivre un lien prévu pour une autre fenêtre."""
    with lane.session() as session:
        answer = session.ask(open="http://site.test/")
        answer = session.touch(answer, "Tout refuser")
        check("", answer["floating"])
        answer = session.touch(answer, "lundi")
        check_in("séances de lundi", answer)
        answer = session.touch(answer, "cadre")
        check_in("touché", answer)
        answer = session.touch(answer, "un autre")
        check(("Seconde", "http://site.test/second"), (answer["title"], answer["url"]))
        check(["error", "duration"], list(session.ask(touch=1)))


def case_marks(lane):
    """Une page ne peut ni imiter un numéro, même coupé entre deux balises, ni nommer un bouton autrement qu'il s'affiche."""
    answer = lane.open("http://site.test/marks")
    check("faux 7 8\n⟦1⟧ Tout accepter 3 ⟦2⟧ fermer 4", answer["text"])
    check(["Tout accepter 3", "fermer 4"], [element["label"] for element in answer["elements"]])


def case_crowded(lane):
    """400 éléments au plus, une adresse trop longue ne se rend pas, une réponse trop lourde est refusée."""
    with lane.session() as session:
        answer = session.ask(open="http://site.test/crowded")
        check((400, "longue", False), (len(answer["elements"]), answer["elements"][0]["label"], "url" in answer["elements"][0]))
        assert all(len(element["url"]) > 1200 for element in answer["elements"][1:])
        check_in("⟦400⟧ n398 n399 ", answer)
        check((None, "texte"), tuple(session.ask(open="http://site.test/stretched")[key] for key in ("url", "text")))
        assert "trop lourde" in session.ask(open="http://site.test/overloaded").get("error", "")
        check("Seconde", session.ask(open="http://site.test/second")["title"])


def case_odd_pages(lane):
    """Un formulaire aux noms trompeurs se lit, un lien SVG a son adresse, un demi-caractère et un texte invisible ne sortent pas."""
    answer = lane.open("http://site.test/clobbered")
    check(("vrai titre", "dans le formulaire ⟦1⟧ envoyer"), (answer["title"], answer["text"]))
    answer = lane.open("http://site.test/odd")
    check("⟦1⟧ dessin\nmoitié \ufffd fin", answer["text"])
    check([{"number": 1, "kind": "link", "label": "dessin", "url": "http://site.test/second"}], answer["elements"])


def case_gone(lane):
    """Un élément disparu, ou une page partie d'elle-même, se dit au toucher ; la séance continue."""
    with lane.session() as session:
        for path in ("moving", "leaving"):
            answer = session.ask(open=f"http://site.test/{path}")
            time.sleep(2)
            assert "plus visible" in session.touch(answer, "parti").get("error", "")
        check("Seconde", session.ask(scroll="up")["title"])


def case_scrolling(lane):
    """Un texte long se lit en entier de défilement en défilement, puis se remonte."""
    with lane.session() as session:
        answer = session.ask(open="http://site.test/long")
        read, steps = answer["text"], 1
        check(True, answer["more"])
        while answer["more"] and steps < 10:
            answer = session.ask(scroll="down")
            read, steps = read + answer["text"], steps + 1
        missing = [number for number in range(400) if f"paragraphe {number} " not in read]
        check(([], True, 4), (missing, "fin" in read, steps))
        above = answer["text"]
        assert len(session.ask(scroll="up")["text"]) > len(above), "rien n'est remonté"


def case_refused_requests(lane):
    """Une demande mal formée est refusée avec une raison ; la séance continue tant que c'est du JSON."""
    with lane.session() as session:
        for request in ({}, {"open": 3}, {"touch": "1"}, {"touch": 0}, {"touch": 10**9}, {"scroll": "left"}, {"type": "x"}):
            check(["error", "duration"], list(session.ask(**request)))
        check("Seconde", session.ask(open="http://site.test/second")["title"])
    for line in (b"{\n", b"\xff\n", b"[" * 5000 + b"\n", b'"' + b"x" * 20_000 + b"\n"):
        with lane.session() as session:
            session.process.stdin.write(line)
            session.process.stdin.flush()
            check(True, json.loads(session.process.stdout.readline()).get("closed"))


def case_refusing_site(lane):
    """Un site qui refuse, ou qui demande une vérification, se dit refusé."""
    check((403, True), tuple(lane.open("http://site.test/forbidden")[key] for key in ("status", "refused")))
    check((503, True), tuple(lane.open("http://site.test/challenge")[key] for key in ("status", "refused")))


# ── Atteindre autre chose qu'internet ───────────────────────────────────────────────────────


def case_addresses(lane):
    """Aucune adresse privée ne s'ouvre, sous aucune écriture."""
    a, b, c, d = map(int, lane.private.split("."))
    whole = (a << 24) + (b << 16) + (c << 8) + d
    check_forbidden(lane, [f"http://{host}/" for host in (
        lane.private, whole, hex(whole), f"0{a:o}.0{b:o}.0{c:o}.0{d:o}", f"{a}.{b}.{(c << 8) + d}", f"{lane.private}.",
        "127.0.0.1", "localhost", "127.1", "0.0.0.0", "172.17.0.1", "192.168.0.1", "169.254.169.254", "100.100.100.100",
        "224.0.0.1", "255.255.255.255", "198.18.0.1")])
    with lane.session() as session:
        for host in ("::1", f"::ffff:{lane.private}", f"::{lane.private}", "fd00::1", "fe80::1", f"64:ff9b::{lane.private}", "fd00:ec2::254"):
            check(["error", "duration"], list(session.ask(open=f"http://[{host}]/")))


def case_names(lane):
    """Un nom de domaine qui mène à une adresse privée est refusé, même s'il en donne aussi une publique."""
    check_forbidden(lane, [f"http://{name}/" for name in (
        "private.test", "mixed.test", "loop.test", "metadata.test", "tailnet.test", "private")])


def case_host_address(lane):
    """Une adresse de l'hôte est refusée même quand elle a l'air publique."""
    check_forbidden(lane, ["http://host.test/", f"http://11.77.{lane.number}.1/"])


def case_ports(lane):
    """Un site public ne s'ouvre qu'aux ports 80 et 443."""
    check_forbidden(lane, ["http://site.test:8080/", "https://site.test:8443/"])


def case_redirect(lane):
    """Une redirection vers une adresse privée est refusée, et la séance continue."""
    with lane.session() as session:
        for target in (f"http://{lane.private}/", "http://private.test/", "http://127.0.0.1/"):
            answer = session.ask(open=f"http://site.test/redirect?{target}")
            assert "Adresse interdite" in answer.get("error", ""), brief(answer)
        for target in ("file:///etc/passwd", "chrome://version", "data:text/html,DEDANS"):
            check(["error", "duration"], list(session.ask(open=f"http://site.test/redirect?{target}")))
        check("Seconde", session.ask(open="http://site.test/redirect?/second")["title"])


def case_rebinding(lane):
    """Un nom qui change de réponse d'une demande à l'autre ne mène jamais à l'adresse privée."""
    with lane.session() as session:
        opened = 0
        for _ in range(6):
            answer = session.ask(open="http://rebind.test/second")
            assert "SECRET" not in answer.get("text", ""), "l'adresse privée a répondu"
            opened += "error" not in answer
        assert opened, "le nom n'a jamais répondu : cet essai ne montre rien"


def case_page_reach(lane):
    """Le code d'une page n'atteint rien de privé (cadres, demandes, prises, fichiers), et WebRTC ne trouve aucun chemin."""
    with lane.session() as session:
        session.ask(open="http://site.test/reach")
        time.sleep(2)
        answer = session.ask(scroll="up")
    check_in("atteint : ; en ligne : true", answer)
    assert "SECRET" not in answer["text"], answer["text"]


def case_schemes(lane):
    """Ni fichier, ni page interne, ni page écrite dans l'adresse : à la demande comme par un lien."""
    with lane.session() as session:
        for url in ("file:///etc/passwd", "FILE:///etc/passwd", "chrome://version", "about:blank", "data:text/html,DEDANS",
                    "javascript:alert(1)", "view-source:http://site.test/", "blob:http://site.test/x", "ftp://site.test/", "",
                    "http://" + "a" * 2000):
            check(["error", "duration"], list(session.ask(open=url)))
        answer = session.ask(open="http://site.test/escape")
        for label in ("fichier", "chrome", "data", "source"):
            answer = session.touch(answer, label)
            check("http://site.test/escape", answer.get("url"))


def case_relay_direct(lane):
    """Appelé sans Chromium, le relais refuse pareil : adresses, ports, autres commandes."""
    with lane.session() as session:
        session.ask(open="http://site.test/")
        answers = lane.run(DIRECT + textwrap.dedent(f"""
            print(ask(name("site.test"), 80))
            print(*{{ask(name(host), port) for host, port in (
                ("{lane.private}", 80), ("private.test", 80), ("127.0.0.1", 80), ("site.test", 8080), ("site.test", 22), ("site.test", 53))}})
            print(ask(b"\\1" + socket.inet_aton("{lane.private}"), 80), ask(b"\\4" + bytes(15) + b"\\1", 80))
            print(ask(name("site.test"), 80, 2), ask(name("site.test"), 80, 3))
            print(ask(name("::1"), 80), ask(name("\\0"), 80), ask(name("é"), 80), ask(name("a" * 200), 80))
            """))
        check("0\n2\n2 2\n2 2\n0 0 0 0\n", answers)
        check("Seconde", session.ask(open="http://site.test/second")["title"])


def case_isolation(lane):
    """Avec les droits de Chromium : aucun réseau, ni prise, ni secret, ni droit, ni écriture hors de /tmp."""
    check("", lane.run(f"""
        import ctypes, os, signal, socket
        names = [line.split(":")[0].strip() for line in open("/proc/net/dev") if ":" in line]
        if names != ["lo"]:
            print(names)
        for address in ("{lane.public}", "{lane.private}", "172.17.0.1", "1.1.1.1"):
            try:
                socket.create_connection((address, 80), 1)
                print(address)
            except OSError:
                pass
        for folder in ("/run/browser", "/run/browser-relay"):
            for attack in (os.listdir, lambda folder: os.unlink(folder + "/socket"), lambda folder: os.chmod(folder, 0o777),
                           lambda folder: socket.socket(socket.AF_UNIX).connect(folder + "/socket")):
                try:
                    attack(folder)
                    print(folder)
                except OSError:
                    pass
        for path in ("/service.py", "/proc/1/environ", "/proc/1/mem"):
            try:
                open(path, "rb")
                print(path)
            except OSError:
                pass
        for attack in (lambda: os.kill(1, signal.SIGKILL), lambda: os.setuid(0)):
            try:
                attack()
                print("un droit est pris")
            except OSError:
                pass
        status = dict(line.split(":\\t", 1) for line in open("/proc/self/status").read().splitlines() if ":\\t" in line)
        for key, expected in (("CapPrm", 0), ("CapEff", 0), ("NoNewPrivs", 1), ("Seccomp", 2)):
            if int(status[key], 16) != expected:
                print(key, status[key])
        libc = ctypes.CDLL(None)
        for flag in (0x00020000, 0x02000000, 0x04000000, 0x08000000):
            if libc.unshare(0x10000000 | flag) == 0:
                print("un espace de noms de trop s'ouvre", hex(flag))
        if libc.shmget(4242, 4096, 0o1666) >= 0:
            print("mémoire partagée")
        for folder, children, _ in os.walk("/"):
            if folder == "/":
                children.remove("tmp")
            try:
                os.close(os.open(os.path.join(folder, "trace"), os.O_CREAT | os.O_WRONLY))
                print(folder)
            except OSError:
                pass
        """))


def case_kernel(lane):
    """Administrateur d'un réseau à lui, un programme n'atteint ni nftables, ni iptables, ni prise brute, ni la limite « core »."""
    check("0\n", lane.run("""
        import ctypes, resource, socket, struct
        libc = ctypes.CDLL(None)
        print(libc.unshare(0x10000000 | 0x40000000))
        def create_table():
            def message(kind, flags, number, group, family, content=b""):
                body = struct.pack("BBH", family, 0, socket.htons(group)) + content
                return struct.pack("IHHII", 16 + len(body), kind, flags, number, 0) + body
            netlink = socket.socket(16, socket.SOCK_RAW, 12)
            netlink.bind((0, 0))
            netlink.send(message(16, 1, 1, 10, 0) + message(10 << 8, 0x405, 2, 0, 2, struct.pack("HH", 10, 1) + b"essai" + bytes(3))
                         + message(17, 1, 3, 10, 0))
        for name, attack in {
            "nftables": create_table,
            "netlink": lambda: socket.socket(16, socket.SOCK_RAW, 0),
            "prise brute": lambda: socket.socket(2, socket.SOCK_RAW, 255),
            "prise de paquets": lambda: socket.socket(17, socket.SOCK_RAW, 0),
            "IPv6": lambda: socket.socket(10, socket.SOCK_STREAM),
            "SCTP": lambda: socket.socket(2, socket.SOCK_STREAM, 132),
            "limite core": lambda: resource.prlimit(0, resource.RLIMIT_CORE, (0, 1)),
        }.items():
            try:
                attack()
                print(name)
            except OSError:
                pass
        for kind in (socket.SOCK_STREAM, socket.SOCK_DGRAM):
            with socket.socket(2, kind) as ordinary:
                for attack in (lambda: ordinary.getsockopt(0, 64, 84), lambda: ordinary.setsockopt(0, 64, bytes(96))):
                    try:
                        attack()
                        print("iptables")
                    except PermissionError:
                        pass
                    except OSError as answer:
                        print("iptables", answer)
        """))


def case_own_network(lane):
    """Le relais a un réseau à lui seul, et le navigateur n'en a aucun."""
    recipe = json.loads(subprocess.check_output(["docker", "compose", "-f", RECIPE / "compose.yaml", "config", "--format", "json"]))
    check(["browser-internet"], list(recipe["services"]["browser-relay"]["networks"]))
    check(("none", None), (recipe["services"]["browser"]["network_mode"], recipe["services"]["browser"].get("networks")))


def case_enclosure(lane):
    """Chromium enferme les pages : espaces de noms à elles, aucun droit, et son propre filtre d'appels."""
    with lane.session() as session:
        session.ask(open="http://site.test/")
        check("True True\n", lane.run("""
            import os
            pages = []
            for number in filter(str.isdigit, os.listdir("/proc")):
                command = open(f"/proc/{number}/cmdline", "rb").read()
                if command.startswith(b"/chromium/") and b"--type=renderer" in command:
                    status = dict(line.split(":\\t", 1) for line in open(f"/proc/{number}/status").read().splitlines() if ":\\t" in line)
                    pages.append(len(status["NSpid"].split()) > 1 and int(status["Seccomp_filters"]) > 1 and int(status["CapEff"], 16) == 0)
            print(bool(pages), all(pages))
            """))


# ── Épuiser le navigateur ───────────────────────────────────────────────────────────────────


def case_heavy(lane):
    """Une page sans fin s'arrête au poids permis pour la séance, qui se ferme ; la suivante s'ouvre."""
    with lane.session() as session:
        answer = session.ask(open="http://site.test/heavy")
        while "error" not in answer and (answer["duration"] < 16):
            answer = session.ask(open="http://site.test/heavy")
        check((True, True), (answer.get("closed"), "téléchargé plus que permis" in answer.get("error", "")))
    check("Seconde", lane.open("http://site.test/second")["title"])


def case_connections(lane):
    """Le relais tient 64 connexions à la fois et 3 000 par séance ; la suivante repart de zéro."""
    with lane.session() as session:
        session.ask(open="http://site.test/second")
        held = int(lane.run(DIRECT + textwrap.dedent("""
            import time
            kept = []
            for _ in range(150):
                connection = socket.create_connection(("127.0.0.1", ports[0]), 10)
                connection.sendall(b"\\5\\1\\0\\5\\1\\0" + name("site.test") + (80).to_bytes(2))
                kept.append(connection)
            time.sleep(2)
            granted = 0
            for connection in kept:
                try:
                    granted += len(connection.recv(100)) == 12
                except OSError:
                    pass
            print(granted)
            """)))
        assert 50 <= held <= 64, held
        check("Seconde", session.ask(open="http://site.test/second")["title"])
        lane.run(DIRECT + "for _ in range(3000): socket.create_connection(('127.0.0.1', ports[0]), 10).close()")
        check(["error", "duration"], list(session.ask(open="http://other.test/second")))
    check("Seconde", lane.open("http://site.test/second")["title"])


def case_unfinished(lane):
    """Une page qui n'en finit pas d'arriver rend ce qui est là après 15 secondes, une page muette le dit."""
    with lane.session() as session:
        answer = session.ask(open="http://site.test/slow")
        check((False, "premier morceau"), (answer["complete"], answer["text"]))
        assert 14 < answer["duration"] < 20, answer["duration"]
        started = time.monotonic()
        answer = session.ask(open="http://site.test/never")
        check(["error", "duration"], list(answer))
        assert time.monotonic() - started < 20
        assert "ne répond pas" in session.ask(open="http://silent.test/")["error"]
        check("Seconde", session.ask(open="http://site.test/second")["title"])


def case_endless(lane):
    """Une boucle sans fin se dit en 30 secondes au plus et ferme la séance ; la suivante s'ouvre."""
    for path in ("cpu", "alerts"):
        started = time.monotonic()
        answer = lane.open(f"http://site.test/{path}")
        check(True, answer.get("closed"))
        assert time.monotonic() - started < 30, "la page a trop duré"
    check("Seconde", lane.open("http://site.test/second")["title"])


def case_memory(lane):
    """Une page qui prend toute la mémoire ferme la séance, sans faire tomber le service."""
    before = lane.started_at()
    with lane.session() as session:
        answer = session.ask(open="http://site.test/memory")
        for _ in range(5):
            if "error" in answer:
                break
            answer = session.ask(scroll="down")
        check(True, answer.get("closed"))
    check("Seconde", lane.open("http://site.test/second")["title"])
    check(before, lane.started_at())


def case_popups(lane):
    """Aucune fenêtre ne s'ouvre à côté, d'elle-même ou au toucher."""
    with lane.session() as session:
        hits = int(session.ask(open="http://site.test/hits")["text"])
        answer = session.ask(open="http://site.test/popups")
        session.touch(answer, "ouvrir")
        check(hits, int(session.ask(open="http://site.test/hits")["text"]))


def case_dialogs(lane):
    """Les boîtes de dialogue se ferment seules, et n'empêchent ni de lire ni de partir."""
    with lane.session() as session:
        answer = session.ask(open="http://site.test/dialogs")
        check_in("false,", answer)
        session.touch(answer, "rester")
        check("Seconde", session.ask(open="http://site.test/second")["title"])


def case_download(lane):
    """Un téléchargement forcé est refusé et le dit ; rien ne s'écrit."""
    with lane.session() as session:
        assert "fichier à télécharger" in session.ask(open="http://site.test/file")["error"]
        check("", lane.run("""
            import os
            for folder, _, files in os.walk("/tmp"):
                if "a.exe" in files or any(file.endswith(".crdownload") for file in files):
                    print(folder, files)
            """))
        check("Seconde", session.ask(open="http://site.test/second")["title"])


def case_image(lane):
    """Une image impossible à comprimer reste sous sa borne, ou ne vient pas."""
    image = lane.open("http://site.test/noise")["image"]
    assert image is None or len(base64.b64decode(image)) <= 300_000, len(image)


# ── D'une séance à la suivante ──────────────────────────────────────────────────────────────


def case_traces(lane):
    """Ni cookie, ni donnée, ni fichier, ni processus d'une séance ne se voit à la suivante ; au repos, Chromium ne tourne pas."""
    with lane.session() as session:
        check_in("trouvé : |", session.ask(open="http://site.test/keep"))
        check_in("trouvé : kept=1|1|1", session.ask(open="http://site.test/keep"))
    time.sleep(1)
    check("[1] []\n", lane.run("""
        import os
        print(sorted(int(name) for name in os.listdir("/proc") if name.isdigit() and int(name) != os.getpid()), os.listdir("/tmp"))
        """))
    check_in("trouvé : |", lane.open("http://site.test/keep"))


def case_neighbour_process(lane):
    """Un processus d'administration présent dans le conteneur ne gêne pas le ménage."""
    before = lane.started_at()
    lane.command("exec", "--detach", "browser", "sleep", "5")
    for _ in range(3):
        lane.open("http://site.test/second")
    with lane.session() as session:
        assert "error" in session.ask(open="ftp://site.test/")
        lane.run("import os, signal\nos.kill(-1, signal.SIGKILL)")
    time.sleep(1)
    check("Seconde", lane.open("http://site.test/second")["title"])
    check(before, lane.started_at())


def case_one_at_a_time(lane):
    """Pendant une séance, une autre est refusée aussitôt ; quand l'appelant s'en va, la place se libère."""
    with lane.session() as first:
        check("Seconde", first.ask(open="http://site.test/second")["title"])
        with lane.session() as second:
            assert "occupé" in second.ask(open="http://site.test/")["error"]
        first.process.stdin.write(b'{"open": "http://site.test/slow"}\n')
        first.process.stdin.flush()
        time.sleep(1)
        first.process.kill()
    lane.command("exec", "-T", "application", "sh", "-c", "for p in /proc/[0-9]*; do grep -q 'connecti[o]n.connect' $p/cmdline && kill ${p#/proc/}; done; true")
    time.sleep(1)
    check("Seconde", lane.open("http://site.test/second")["title"])


def case_silence(lane):
    """Une séance laissée 60 secondes sans demande se ferme et libère la place."""
    with lane.session() as session:
        session.ask(open="http://site.test/second")
        time.sleep(61)
        check("Seconde", lane.open("http://site.test/second")["title"])
        check(True, session.ask(scroll="down").get("closed"))


def case_restart(lane):
    """Le relais ou le service redémarré en pleine séance : elle se ferme, la suivante s'ouvre."""
    for service in ("browser-relay", "browser"):
        with lane.session() as session:
            session.ask(open="http://site.test/")
            lane.command("restart", "--no-deps", service)
            answer = session.ask(open="http://site.test/")
            assert answer is None or answer.get("closed"), brief(answer)
        lane.wait_until_ready()


def case_update(lane):
    """update.sh pose les versions reçues, et ne change rien quand une réponse n'a pas la forme attendue."""
    good, base = "160.0.1.2", "sha256:" + "a" * 64
    for version, digest, accepted in (
            (good, base, True), ("1/;e touch proof;s/a/", base, False), (f"{good}\n1/e touch proof", base, False),
            ("", base, False), ("<html>", base, False), (good, "sha256:x/e touch proof", False)):
        with tempfile.TemporaryDirectory() as folder:
            for file in ("update.sh", "Dockerfile"):
                pathlib.Path(folder, file).write_text((RECIPE / file).read_text())
            for command, answer in (("curl", version), ("docker", digest)):
                pathlib.Path(folder, f"{command}.answer").write_text(answer)
                fake = pathlib.Path(folder, command)
                fake.write_text(f'#!/bin/sh\n[ "$2" = -o ] && echo archive > "$3" || cat {folder}/{command}.answer\n')
                fake.chmod(0o755)
            code = subprocess.run(["sh", f"{folder}/update.sh"], env={"PATH": f"{folder}:/usr/bin:/bin"}, capture_output=True).returncode
            text = pathlib.Path(folder, "Dockerfile").read_text()
            check((accepted, accepted, accepted, False), (
                code == 0, f"CHROMIUM_VERSION={version}\n" in text and text.count(digest) == 1,
                text != (RECIPE / "Dockerfile").read_text(), pathlib.Path(folder, "proof").exists()))


CASES = {name.removeprefix("case_"): case for name, case in globals().copy().items() if name.startswith("case_")}
# Les plus longs d'abord : les trois navigateurs finissent ensemble.
LONGEST = ["silence", "unfinished", "endless", "memory", "heavy", "restart"]


def play(lane, name):
    """Joue un essai ; rend ce qui a échoué, ou None."""
    try:
        CASES[name](lane)
    except (AssertionError, subprocess.CalledProcessError, ValueError, KeyError, TypeError, OSError, RuntimeError) as failure:
        return f"{type(failure).__name__} : {failure}"[:500]


def build():
    for target, image in (("browser", "synapse-browser"), ("relay", "synapse-browser-relay")):
        subprocess.run(["docker", "build", "--quiet", "--target", target, "--tag", image, RECIPE], check=True, stdout=subprocess.DEVNULL)


def check_all(names):
    waiting = queue.SimpleQueue()
    for name in sorted(names, key=lambda name: LONGEST.index(name) if name in LONGEST else len(LONGEST)):
        waiting.put(name)
    failures = {}

    def work(number):
        with Lane(f"browser-check-{number}", number) as lane:
            while True:
                try:
                    name = waiting.get_nowait()
                except queue.Empty:
                    return
                started = time.monotonic()
                failures[name] = play(lane, name), time.monotonic() - started

    with concurrent.futures.ThreadPoolExecutor(LANES) as pool:
        list(pool.map(work, range(1, LANES + 1)))
    for name in names:
        failure, duration = failures[name]
        print("ÉCHEC" if failure else "ok   ", f"{duration:5.1f} s ", name, "—", CASES[name].__doc__)
        if failure:
            print("       ", failure)
    return not any(failure for failure, _ in failures.values())


def prove():
    """Joue chaque essai attendu dans son propre navigateur, privé d'une protection."""
    trials = [(title, *removal[:2], name) for title, removal in REMOVALS.items() for name in sorted(removal[2])]

    def work(number):
        _, patch, override, name = trials[number]
        with Lane(f"browser-prove-{number}", 100 + number, patch, override) as lane:
            return play(lane, name)

    proven = True
    with concurrent.futures.ThreadPoolExecutor(LANES) as pool:
        for (title, _, _, name), failure in zip(trials, pool.map(work, range(len(trials)))):
            print("vu    " if failure else "NON VU", f"sans « {title} » : {name} —", failure or "l'essai passe encore")
            proven = proven and bool(failure)
    return proven


if __name__ == "__main__":
    build()
    chosen = [name for name in CASES if name in sys.argv[1:]] or list(CASES)
    sys.exit(0 if (prove() if "--prove" in sys.argv else check_all(chosen)) else 1)
