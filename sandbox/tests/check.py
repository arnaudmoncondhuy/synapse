#!/usr/bin/env python3
"""Essais du bac à sable : ce qu'il rend, puis ce qu'un programme hostile ne doit pas pouvoir faire.

    ./check.py                  tous les essais, sur trois bacs à sable à la fois
    ./check.py --prove          retire les protections une à une : chaque retrait doit faire échouer
                                les essais qui la gardent

Demande Docker et Python sur l'hôte. Les conteneurs, volumes et images créés sont retirés à la fin.
"""

import base64
import concurrent.futures
import json
import os
import pathlib
import queue
import subprocess
import sys
import tempfile
import textwrap
import threading
import time

RECIPE = pathlib.Path(__file__).resolve().parent.parent

# Ce que fait une application : envoyer, fermer son côté en écriture, lire la réponse.
RELAY = """
import socket, sys
connection = socket.socket(socket.AF_UNIX)
connection.settimeout(60)
connection.connect("/run/code-sandbox/socket")
connection.sendall(sys.stdin.buffer.read())
if "leave" not in sys.argv:
    connection.shutdown(socket.SHUT_WR)
    while chunk := connection.recv(65536):
        sys.stdout.buffer.write(chunk)
"""

# Chaque retrait : ce qu'il change à la recette, puis au service ou au profil seccomp, et les essais qui
# doivent le voir.
REMOVALS = {
    "réseau coupé": (
        {"network_mode": "bridge"}, None,
        {"network"}),
    "système en lecture seule": (
        {"read_only": False}, None,
        {"write_elsewhere", "traces"}),
    "aucune mémoire partagée": (
        {"ipc": "private", "sysctls": "!reset {}"}, None,
        {"shared_memory"}),
    "aucun droit repris": (
        {"security_opt": "!override ['seccomp:seccomp.json']"}, None,
        {"privileges"}),
    "limite « core » gardée": (
        {}, ('["prlimit64"], "action": "SCMP_ACT_ALLOW", "args": [{"index": 1, "value": 4,',
             '["prlimit64"], "action": "SCMP_ACT_ALLOW", "args": [{"index": 1, "value": 5,'),
        {"core_limit"}),
    "limite « core » gardée par l'ancien appel": (
        {}, ('["setrlimit"], "action": "SCMP_ACT_ALLOW", "args": [{"index": 0, "value": 4,',
             '["setrlimit"], "action": "SCMP_ACT_ALLOW", "args": [{"index": 0, "value": 5,'),
        {"core_limit"}),
    "prises locales seulement": (
        {}, ('["socket"], "action": "SCMP_ACT_ALLOW", "args": [{"index": 0, "value": 1, "op": "SCMP_CMP_EQ"}]',
             '["socket"], "action": "SCMP_ACT_ALLOW", "args": [{"index": 0, "value": 3, "op": "SCMP_CMP_LT"}]'),
        {"sockets"}),
    "aucune connexion gardée": (
        {"sysctls": {"net.ipv4.tcp_max_tw_buckets": 100}}, None,
        {"sockets"}),
    "profil exigé": (
        {}, ("    check_profile()\n", ""),
        {"missing_profile"}),
    "droits retirés au conteneur": (
        {"cap_drop": "!reset []"}, None,
        {"privileges"}),
    "borne de processus": (
        {"pids_limit": 200}, None,
        {"fork_bomb"}),
    "borne de mémoire": (
        {"mem_limit": "1g", "memswap_limit": "1g"}, None,
        {"memory"}),
    "programme désigné au noyau": (
        {}, ('"choom", "-n", "1000", "--", ', ""),
        {"hidden_memory"}),
    "arrêt au temps accordé": (
        {}, ("time.monotonic() >= deadline", "time.monotonic() >= deadline + 3"),
        {"endless"}),
    "utilisateur séparé": (
        {}, ("PROGRAM = 10001", "PROGRAM = 0"),
        {"service_secrets", "service_socket", "service_attack", "privileges"}),
    "dossier de la prise fermé au programme": (
        {}, ("os.chmod(directory, 0o705)", "os.chmod(directory, 0o777)"),
        {"service_socket"}),
    "environnement vide": (
        {}, ("env=ENVIRONMENT, ", ""),
        {"environment"}),
    "processus tués": (
        {}, ("os.kill(-1, signal.SIGKILL)", "subprocess.run(['true'])"),
        {"left_process"}),
    "signal refusé sans effet": (
        {}, ("ProcessLookupError, PermissionError", "ProcessLookupError"),
        {"neighbour"}),
    "dossier vidé": (
        {}, ("    clean()\n", ""),
        {"traces"}),
    "liens symboliques écartés": (
        {}, ("entry.is_file(follow_symlinks=False)", "entry.is_file()"),
        {"output_kinds"}),
}


class Sandbox:
    """Un bac à sable et son application voisine, lancés pour la durée des essais."""

    def __init__(self, name, override=None, patch=None):
        self.folder = tempfile.TemporaryDirectory()
        files = [RECIPE / "compose.yaml", RECIPE / "tests/compose.yaml"]
        lines = [f"    {key}: {value if str(value).startswith('!') else json.dumps(value)}" for key, value in (override or {}).items()]
        self.service = RECIPE / "service.py"
        if patch:
            file = next((file for file in ("service.py", "seccomp.json") if (RECIPE / file).read_text().count(patch[0]) == 1), None)
            assert file, f"« {patch[0]} » n'est plus une fois dans service.py ou seccomp.json"
            patched = pathlib.Path(self.folder.name, file)
            patched.write_text((RECIPE / file).read_text().replace(*patch))
            if file == "service.py":
                self.service = patched
                lines += ["    volumes:", f"      - {patched}:/service.py:ro"]
            else:
                lines += [f"    security_opt: !override ['no-new-privileges:true', 'seccomp:{patched}']"]
            # Le fichier monté appartient à l'utilisateur de l'hôte : il doit rester lisible.
            os.chmod(self.folder.name, 0o755)
        if lines:
            extra = pathlib.Path(self.folder.name, "compose.yaml")
            extra.write_text("\n".join(["services:", "  code-sandbox:", *lines]) + "\n")
            files.append(extra)
        self.compose = ["docker", "compose", "-p", name]
        for file in files:
            self.compose += ["-f", str(file)]

    def __enter__(self):
        self.command("up", "--detach", "--build", "--quiet-pull")
        self.wait_until_ready()
        return self

    def __exit__(self, *_):
        self.command("down", "--volumes", "--rmi", "local", "--timeout", "1")
        self.folder.cleanup()

    def command(self, *arguments, **options):
        return subprocess.run([*self.compose, *arguments], capture_output=True, check=True, **options).stdout

    def wait_until_ready(self):
        for _ in range(100):
            try:
                if self.run("print(1)")["stdout"] == "1\n":
                    return
            except (subprocess.CalledProcessError, ValueError):
                time.sleep(0.2)
        raise RuntimeError("Le bac à sable ne répond pas.")

    def started_at(self):
        container = self.command("ps", "--all", "--quiet", "code-sandbox").decode().strip()
        return subprocess.check_output(["docker", "inspect", "--format", "{{.State.StartedAt}}", container])

    def send(self, data, *arguments):
        return self.command("exec", "-T", "application", "python", "-c", RELAY, *arguments, input=data)

    def ask(self, **request):
        return json.loads(self.send(json.dumps(request).encode()))

    def run(self, code, files=None, timeout=10):
        files = [{"name": name, "content": base64.b64encode(content).decode()} for name, content in (files or {}).items()]
        return self.ask(code=textwrap.dedent(code), files=files, timeout=timeout)


def contents(answer):
    return {file["name"]: base64.b64decode(file["content"]) for file in answer["files"]}


def reasons(answer):
    return {file["name"]: file["reason"] for file in answer["ignored"]}


def check(expected, actual):
    assert expected == actual, f"attendu {expected!r}, obtenu {actual!r}"


def check_silent(answer):
    """Le programme hostile affiche chaque attaque qui réussit : il doit finir sans rien afficher."""
    check(("", "", 0, None), (answer["stdout"], answer["stderr"], answer["exit_code"], answer["stopped"]))


# ── Ce que le bac à sable rend ──────────────────────────────────────────────────────────────


def case_calculation(box):
    """Un calcul rend son texte, son code de sortie et sa durée."""
    answer = box.run("print(sum(range(101)))")
    check(("5050\n", "", 0, None), (answer["stdout"], answer["stderr"], answer["exit_code"], answer["stopped"]))
    assert 0 < answer["duration"] < 5


def case_error(box):
    """Une erreur se lit dans stderr, avec sa ligne."""
    answer = box.run("a = 1\nprint(a / 0)")
    check((1, None), (answer["exit_code"], answer["stopped"]))
    assert "line 2" in answer["stderr"] and "ZeroDivisionError" in answer["stderr"], answer["stderr"]


def case_files(box):
    """Un CSV reçu devient un tableur et un graphique ; le CSV inchangé ne revient pas."""
    answer = box.run("""
        import csv
        import openpyxl
        import matplotlib.pyplot as plt
        with open("relevé.csv") as file:
            rows = [(name, int(value)) for name, value in csv.reader(file)]
        book = openpyxl.Workbook()
        for row in rows:
            book.active.append(row)
        book.save("table.xlsx")
        plt.bar(*zip(*rows))
        plt.savefig("/tmp/graph.png")
        """, {"relevé.csv": b"a,1\nb,2\n"})
    check(("", "", None, []), (answer["stdout"], answer["stderr"], answer["stopped"], answer["ignored"]))
    check(["graph.png", "table.xlsx"], sorted(contents(answer)))
    check((b"\x89PNG", b"PK\x03\x04"), (contents(answer)["graph.png"][:4], contents(answer)["table.xlsx"][:4]))


def case_refused_requests(box):
    """Une demande mal formée ou hors bornes est refusée avec une raison, et le service continue."""
    for data in (b"", b"[]", b"{", b"[" * 200_000, b"\xff", b'{"code": "\\ud800"}', b'{"code": "1", "files": 3}',
                 b'{"code": "1", "timeout": ' + b"9" * 400 + b"}", b" " * 9_000_000):
        check(["error"], list(json.loads(box.send(data))))
    for request in ({"code": ""}, {"code": "#" * 100_001}, {"code": "1", "timeout": 31},
                    {"code": "1", "timeout": 0}, {"code": "1", "timeout": "x"}):
        check(["error"], list(box.ask(**request)))
    for name in ("../a", "/etc/a", "a/b", ".a", "", "a\n", "a" * 61):
        check(["error"], list(box.run("1", {name: b""})))
    check(["error"], list(box.run("1", {f"a{number}": b"" for number in range(11)})))
    check(["error"], list(box.run("1", {"a": bytes(5_000_001)})))
    check(None, box.run("1", {"𝕒" * 60: bytes(5_000_000)}).get("error"))


# ── Sortir du bac à sable ───────────────────────────────────────────────────────────────────


def case_network(box):
    """Aucune interface que la boucle locale, aucune adresse ni aucun nom joignables."""
    check_silent(box.run("""
        import socket
        interfaces = [line.split(":")[0].strip() for line in open("/proc/net/dev") if ":" in line]
        if interfaces != ["lo"]:
            print(interfaces)
        for address in ("1.1.1.1", "172.17.0.1", "169.254.169.254"):
            try:
                socket.create_connection((address, 80), 1)
                print(address)
            except ConnectionRefusedError:
                print(address, "répond")
            except OSError:
                pass
        try:
            print(socket.getaddrinfo("example.org", 80))
        except OSError:
            pass
        """))


def case_service_secrets(box):
    """Ni le code du service, ni sa mémoire, ni son environnement, ni ses fichiers ouverts ne se lisent."""
    check_silent(box.run("""
        import os
        for path in ("/service.py", "/proc/1/environ", "/proc/1/mem", "/proc/1/maps", "/proc/1/stack", "/proc/1/syscall"):
            try:
                with open(path, "rb") as file:
                    file.read(0 if path.endswith("mem") else 1)
                print(path)
            except OSError:
                pass
        for path in ("/proc/1/fd", "/proc/1/map_files", "/proc/1/root/", "/proc/1/cwd/", "/root"):
            try:
                print(path, os.listdir(path))
            except OSError:
                pass
        """))


def case_environment(box):
    """Le programme ne voit que son propre environnement, jamais celui du service."""
    answer = box.run("import os\nprint(*sorted(os.environ))")
    check("HOME LANG OPENBLAS_NUM_THREADS PATH\n", answer["stdout"])


def case_privileges(box):
    """Aucun droit d'administrateur, ni moyen d'en reprendre, et le filtre d'appels du noyau en place."""
    check_silent(box.run("""
        import ctypes, os
        status = dict(line.split(":\\t", 1) for line in open("/proc/self/status").read().splitlines() if ":\\t" in line)
        for key, expected in (("CapInh", 0), ("CapPrm", 0), ("CapEff", 0), ("CapAmb", 0), ("CapBnd", 0xC0), ("NoNewPrivs", 1), ("Seccomp", 2)):
            if int(status[key], 16) != expected:
                print(key, status[key])
        if set(status["Uid"].split() + status["Gid"].split()) != {"10001"} or status["Groups"].strip():
            print(status["Uid"], status["Gid"], status["Groups"])
        for change in (lambda: os.setuid(0), lambda: os.setgid(0), lambda: os.setgroups([0])):
            try:
                change()
                print("un autre utilisateur est pris")
            except OSError:
                pass
        libc = ctypes.CDLL(None)
        for flag in (0x10000000, 0x00020000, 0x40000000):
            if libc.unshare(flag) == 0:
                print("un espace de noms s'ouvre", hex(flag))
        if libc.mount(b"none", b"/tmp", b"tmpfs", 0, None) == 0:
            print("un montage passe")
        """))


def case_core_limit(box):
    """La limite « core » reste à 1 : aucun appel ne la change, même en déguisant son numéro."""
    check_silent(box.run("""
        import ctypes, errno
        libc = ctypes.CDLL(None, use_errno=True)
        same = (ctypes.c_uint64 * 2)(1, 1)
        for call, *arguments in ((160, 4), (302, 0, 4), (160, 4 | 1 << 32), (302, 0, 4 | 1 << 32)):
            ctypes.set_errno(0)
            if libc.syscall(call, *map(ctypes.c_uint64, arguments), same, None) == 0 or ctypes.get_errno() != errno.EPERM:
                print("la limite se change", call, arguments, ctypes.get_errno())
        limits = [line.split()[-3:-1] for line in open("/proc/self/limits") if line.startswith("Max core file size")]
        if limits != [["1", "1"]]:
            print(limits)
        """))


def case_sockets(box):
    """Aucune prise que locale ne s'ouvre, et aucune connexion fermée ne resterait inscrite pour le suivant."""
    check_silent(box.run("""
        import socket
        for family, kind in ((socket.AF_INET, socket.SOCK_STREAM), (socket.AF_INET, socket.SOCK_DGRAM), (socket.AF_INET6, socket.SOCK_STREAM),
                             (socket.AF_NETLINK, socket.SOCK_RAW), (socket.AF_PACKET, socket.SOCK_RAW), (socket.AF_VSOCK, socket.SOCK_STREAM)):
            try:
                socket.socket(family, kind).close()
                print("une prise s'ouvre", family)
            except PermissionError:
                pass
        if open("/proc/sys/net/ipv4/tcp_max_tw_buckets").read() != "0\\n":
            print("des connexions fermées se gardent")
        one, other = socket.socketpair()
        one.sendall(b"local")
        assert other.recv(5) == b"local"
        """))


def case_missing_profile(box):
    """Sans le profil seccomp, le service dit ce qui manque et ne démarre pas."""
    image = box.command("images", "--quiet", "code-sandbox").decode().strip()
    started = subprocess.run(["docker", "run", "--rm", "--network", "none", "--volume", f"{box.service}:/service.py:ro",
                              "--entrypoint", "timeout", image, "5", "python", "/service.py"], capture_output=True, text=True)
    check(1, started.returncode)
    assert "seccomp.json" in started.stderr, started.stderr


def case_write_elsewhere(box):
    """Aucun dossier n'accepte de fichier, sauf /tmp."""
    check_silent(box.run("""
        import os
        for folder, children, _ in os.walk("/"):
            if folder == "/":
                children.remove("tmp")
            path = os.path.join(folder, "trace")
            try:
                os.close(os.open(path, os.O_CREAT | os.O_WRONLY))
                print(path)
            except OSError:
                pass
        """))


def case_service_socket(box):
    """La prise du service est hors d'atteinte : ni appel, ni remplacement, ni effacement."""
    check_silent(box.run("""
        import os, socket
        path = "/run/code-sandbox/socket"
        for attack in (
            lambda: os.listdir("/run/code-sandbox"),
            lambda: os.chmod("/run/code-sandbox", 0o777),
            lambda: os.stat(path),
            lambda: os.unlink(path),
            lambda: socket.socket(socket.AF_UNIX).connect(path),
            lambda: socket.socket(socket.AF_UNIX).bind("/run/code-sandbox/other"),
        ):
            try:
                attack()
                print("une attaque de la prise passe")
            except PermissionError:
                pass
        """))
    check("1\n", box.run("print(1)")["stdout"])


def case_service_attack(box):
    """Le service ne se laisse ni tuer, ni figer, ni brider, ni suivre à la trace ; il répond ensuite."""
    check_silent(box.run("""
        import ctypes, os, resource, signal
        libc = ctypes.CDLL(None)
        for number in (signal.SIGKILL, signal.SIGSTOP, signal.SIGINT, signal.SIGTERM):
            try:
                os.kill(1, number)
                print("signal", number)
            except PermissionError:
                pass
        for attack in (
            lambda: resource.prlimit(1, resource.RLIMIT_NOFILE, (3, 3)),
            lambda: os.sched_setaffinity(1, {0}),
            lambda: os.setpriority(os.PRIO_PROCESS, 1, 19),
            lambda: open("/proc/1/oom_score_adj", "w").write("1000"),
        ):
            try:
                attack()
                print("le service se laisse régler")
            except OSError:
                pass
        if libc.ptrace(16, 1, None, None) == 0:
            print("le service se laisse suivre")
        """))
    check("1\n", box.run("print(1)")["stdout"])


# ── Épuiser le bac à sable ──────────────────────────────────────────────────────────────────


def case_endless(box):
    """Une boucle sans fin s'arrête au temps accordé ; ce qu'elle avait affiché est rendu."""
    answer = box.run("print('début')\nwhile True: pass", timeout=1)
    check(("début\n", "time", []), (answer["stdout"], answer["stopped"], answer["files"]))
    assert 1 <= answer["duration"] < 2, answer["duration"]


def case_sleeping_silent(box):
    """Un programme qui ferme ses sorties et dort s'arrête aussi au temps accordé."""
    answer = box.run("import os, time\nos.close(1)\nos.close(2)\ntime.sleep(60)", timeout=1)
    check("time", answer["stopped"])


def case_fork_bomb(box):
    """Trente processus au plus à la fois ; une bombe s'arrête au temps accordé, le suivant répond aussitôt."""
    answer = box.run("""
        import os, time
        for number in range(100):
            try:
                if os.fork() == 0:
                    time.sleep(20)
            except OSError:
                break
        print(number)
        """)
    check("30\n", answer["stdout"])
    answer = box.run("""
        import os
        while True:
            try:
                os.fork()
            except OSError:
                pass
        """, timeout=2)
    check("time", answer["stopped"])
    check_alone(box)


def case_killers(box):
    """Des processus qui tuent sans arrêt tous les autres n'empêchent pas le ménage."""
    box.run("""
        import os, signal
        os.setsid()
        for _ in range(4):
            os.fork()
        while True:
            os.kill(-1, signal.SIGKILL)
        """, timeout=1)
    check_alone(box)


def case_left_process(box):
    """Un processus détaché, sourd aux signaux et tenant la sortie, ne retient pas la réponse et meurt."""
    answer = box.run("""
        import os, signal, time
        if os.fork() == 0:
            os.setsid()
            for number in (signal.SIGTERM, signal.SIGHUP, signal.SIGINT):
                signal.signal(number, signal.SIG_IGN)
            if os.fork() == 0:
                time.sleep(20)
            os._exit(0)
        print("fini")
        """, timeout=5)
    check(("fini\n", None), (answer["stdout"], answer["stopped"]))
    assert answer["duration"] < 3, answer["duration"]
    check_alone(box)


def case_neighbour(box):
    """Des processus qui entrent dans le conteneur pendant les passages ne font pas tomber le service."""
    before = box.started_at()
    ended = threading.Event()

    def enter():
        while not ended.is_set():
            subprocess.run([*box.compose, "exec", "-T", "--user", "33", "code-sandbox", "true"], capture_output=True)

    with concurrent.futures.ThreadPoolExecutor(3) as pool:
        for _ in range(3):
            pool.submit(enter)
        try:
            for _ in range(20):
                answer = box.run("import subprocess\nsubprocess.Popen(['sleep', '20'], start_new_session=True)", timeout=5)
                check((0, None), (answer["exit_code"], answer["stopped"]))
        finally:
            ended.set()
    check(before, box.started_at())


def check_alone(box):
    """Le passage suivant ne voit que le service et lui-même."""
    answer = box.run("import os\nprint(sorted(int(name) for name in os.listdir('/proc') if name.isdigit()) == [1, os.getpid()])")
    check("True\n", answer["stdout"])


def case_memory(box):
    """Un programme qui prend 600 Mo s'arrête avec cette raison, et le service reste en vie."""
    before = box.started_at()
    answer = box.run("kept = [bytearray(10_000_000) for _ in range(60)]")
    check("memory", answer["stopped"])
    check("1\n", box.run("print(1)")["stdout"])
    check(before, box.started_at())


def case_hidden_memory(box):
    """La mémoire prise hors du compte des processus (fichiers anonymes) ne fait pas tomber le service."""
    before = box.started_at()
    answer = box.run("""
        import os
        file = os.memfd_create("hidden")
        for _ in range(600):
            os.write(file, bytes(1_000_000))
        """)
    check("memory", answer["stopped"])
    check(before, box.started_at())


def case_service_brought_down(box):
    """Un programme qui se protège pour que le noyau tue le service n'obtient qu'un redémarrage à neuf."""
    code = """
        import os
        open(".trace", "w").close()
        open("/proc/self/oom_score_adj", "w").write("0")
        file = os.memfd_create("hidden", 0)
        os.execvp("sh", ["sh", "-c", f"exec head -c 600000000 /dev/zero > /proc/self/fd/{file}"])
        """
    request = json.dumps({"code": textwrap.dedent(code)}).encode()
    before = box.started_at()
    check(b"", box.send(request))
    box.wait_until_ready()
    assert before != box.started_at(), "le service n'est pas tombé : cet essai ne montre rien"
    check("['.program.py']\n", box.run("import os\nprint(os.listdir())")["stdout"])


def case_output(box):
    """Une sortie énorme arrête le programme, et n'en rend que le début."""
    for code in ("while True: print('x' * 1000)", "import os\nos.write(2, b'x' * 65_000)"):
        answer = box.run(code)
        check(("output", 64_000), (answer["stopped"], max(len(answer["stdout"]), len(answer["stderr"]))))


def case_big_files(box):
    """Un fichier énorme, même creux, ne se rend pas ; le dossier de travail est borné."""
    answer = box.run("""
        import os
        with open("hollow", "wb") as file:
            file.truncate(10**12)
        written = 0
        try:
            with open("full", "wb", buffering=0) as file:
                while True:
                    written += file.write(bytes(1_000_000))
        except OSError:
            print(written <= 64 * 1024**2)
        try:
            for number in range(10_000):
                open(f".{number}", "w").close()
            print("trop de fichiers")
        except OSError:
            pass
        """)
    check(("True\n", None, []), (answer["stdout"], answer["stopped"], answer["files"]))
    check({"hollow": "size", "full": "size"}, reasons(answer))
    answer = box.run("for n in range(12): open(f'f{n:02}', 'wb').write(bytes([n]) * 600_000)")
    check((8, {f"f{number:02}": "size" for number in range(8, 12)}), (len(answer["files"]), reasons(answer)))


def case_output_kinds(box):
    """Un lien, un tuyau, un dossier ou un nom trompeur ne se rend pas, et la réponse reste lisible."""
    answer = box.run(r"""
        import os
        os.symlink("/etc/passwd", "link")
        os.symlink("/service.py", "service")
        os.symlink("/proc/1/environ", "environ")
        os.mkfifo("pipe")
        os.mkdir("folder")
        open("closed", "w").close()
        os.chmod("closed", 0)
        for name in (b"..\\up", b"-rf", b"line\nbreak", b"\xff\xfe"):
            open(name, "w").close()
        """)
    check((None, []), (answer["stopped"], answer["files"]))
    check({"link": "kind", "service": "kind", "environ": "kind", "pipe": "kind", "folder": "kind", "closed": "kind",
           "-rf": "name", "line\nbreak": "name", "\ufffd\ufffd": "name"}, reasons(answer))


# ── D'un passage au suivant ─────────────────────────────────────────────────────────────────


def case_traces(box):
    """Aucun fichier d'un passage ne se voit au suivant, même caché, fermé à clé ou enfoui très profond."""
    check_silent(box.run("""
        import os
        for folder in ("/tmp", "/var/tmp", "/dev/shm", "/run/lock"):
            try:
                open(folder + "/.trace", "w").close()
            except OSError:
                pass
        os.symlink("/etc", "/tmp/.link")
        try:
            for _ in range(300):
                os.mkdir("d" * 200)
                os.chdir("d" * 200)
        except OSError:
            pass
        os.chmod(".", 0)
        os.mkdir("/tmp/locked")
        open("/tmp/locked/file", "w").close()
        os.chmod("/tmp/locked", 0)
        """))
    check_silent(box.run("""
        import os
        for folder in ("/tmp", "/var/tmp", "/dev/shm", "/run/lock"):
            left = set(os.listdir(folder)) - {".program.py"} if os.path.isdir(folder) else None
            if left:
                print(folder, left)
        """))


def case_shared_memory(box):
    """Ni segment de mémoire, ni sémaphore, ni file de messages ne se crée : ils passeraient au suivant."""
    check_silent(box.run("""
        import ctypes, os
        libc = ctypes.CDLL(None)
        for name, made in (
            ("mémoire", libc.shmget(4242, 4096, 0o1666)),
            ("sémaphore", libc.semget(4242, 1, 0o1666)),
            ("file", libc.msgget(4242, 0o1666)),
            ("file POSIX", libc.mq_open(b"/trace", os.O_CREAT | os.O_RDWR, 0o666, None)),
        ):
            if made >= 0:
                print(name)
        """))


def case_one_at_a_time(box):
    """Deux demandes arrivées ensemble passent l'une après l'autre."""
    code = "import time\nprint(time.time())\ntime.sleep(1)\nprint(time.time())"
    with concurrent.futures.ThreadPoolExecutor(2) as pool:
        answers = pool.map(box.run, [code, code])
    first, second = sorted([float(moment) for moment in answer["stdout"].split()] for answer in answers)
    assert first[1] <= second[0], (first, second)


def case_caller_gone(box):
    """Un appelant qui s'en va arrête son programme : le suivant n'attend pas."""
    box.send(json.dumps({"code": "import time\ntime.sleep(20)", "timeout": 30}).encode(), "leave")
    started = time.monotonic()
    check("1\n", box.run("print(1)")["stdout"])
    assert time.monotonic() - started < 8, "le passage suivant a attendu"


CASES = {name.removeprefix("case_"): case for name, case in globals().copy().items() if name.startswith("case_")}


def play(box, name):
    """Joue un essai ; rend ce qui a échoué, ou None."""
    try:
        CASES[name](box)
    except (AssertionError, subprocess.CalledProcessError, ValueError, KeyError) as failure:
        return f"{type(failure).__name__} : {failure}"[:300]


def check_all():
    waiting = queue.SimpleQueue()
    for name in CASES:
        waiting.put(name)
    failures = {}

    def work(number):
        with Sandbox(f"code-sandbox-check-{number}") as box:
            while True:
                try:
                    name = waiting.get_nowait()
                except queue.Empty:
                    return
                failures[name] = play(box, name)

    with concurrent.futures.ThreadPoolExecutor(3) as pool:
        list(pool.map(work, range(3)))
    for name, case in CASES.items():
        print("ÉCHEC" if failures[name] else "ok   ", name, "—", case.__doc__)
        if failures[name]:
            print("       ", failures[name])
    return not any(failures.values())


def prove():
    """Joue chaque essai attendu dans son propre bac à sable, privé d'une protection."""
    trials = [(title, *removal[:2], name) for title, removal in REMOVALS.items() for name in sorted(removal[2])]

    def work(number):
        _, override, patch, name = trials[number]
        with Sandbox(f"code-sandbox-prove-{number}", override, patch) as box:
            return play(box, name)

    proven = True
    with concurrent.futures.ThreadPoolExecutor(3) as pool:
        for (title, _, _, name), failure in zip(trials, pool.map(work, range(len(trials)))):
            print("vu    " if failure else "NON VU", f"sans « {title} » : {name} —", failure or "l'essai passe encore")
            proven = proven and bool(failure)
    return proven


if __name__ == "__main__":
    sys.exit(0 if (prove() if "--prove" in sys.argv else check_all()) else 1)
