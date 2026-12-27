"""Exécute des programmes Python reçus par une prise Unix, un seul à la fois, sans rien en garder.

Une connexion porte une demande puis sa réponse, deux objets JSON en UTF-8. L'appelant envoie la
demande et ferme son côté en écriture ; le service répond et ferme.

Demande :
    code     le programme, 100 000 octets au plus
    files    facultatif, 10 fichiers et 5 Mo au plus : [{"name": "a.csv", "content": "<base64>"}]
    timeout  facultatif, de 1 à 30 secondes, 10 par défaut

Réponse :
    stdout, stderr  ce que le programme a affiché, 64 000 octets au plus chacun
    exit_code       son code de sortie, négatif s'il est mort d'un signal
    stopped         null, ou pourquoi il a été arrêté : "time", "memory" ou "output" (trop de texte)
    duration        sa durée en secondes
    files           les fichiers nouveaux ou changés de son dossier, aux mêmes bornes que ceux de la
                    demande ; aucun quand il a été arrêté
    ignored         les 10 premiers fichiers non rendus, et pourquoi : "kind" (ni fichier ni
                    lisible), "name" ou "size" (trop gros ou trop nombreux). Un nom qui commence par
                    un point ne se rend pas et ne se dit pas.

Une demande refusée reçoit seulement {"error": "la raison"}.

Le programme tourne sous un autre utilisateur que le service : il ne peut ni lire sa mémoire, ni
l'arrêter, ni atteindre sa prise.
"""

import base64
import contextlib
import json
import os
import re
import select
import signal
import socket
import subprocess
import sys
import time

SOCKET = "/run/code-sandbox/socket"
WORKSPACE = "/tmp"
# Un fichier et non un argument : la ligne de commande se lit dans la liste des processus de l'hôte.
CODE_FILE = ".program.py"

# L'utilisateur et le groupe du programme ; rien d'autre ne leur appartient dans l'image.
PROGRAM = 10001
AS_PROGRAM = {"user": PROGRAM, "group": PROGRAM, "extra_groups": []}
ENVIRONMENT = {
    "PATH": "/usr/local/bin:/usr/bin:/bin",
    "HOME": WORKSPACE,
    "LANG": "C.UTF-8",
    "OPENBLAS_NUM_THREADS": "1",
}

MAX_REQUEST = 8_000_000
MAX_CODE = 100_000
MAX_TEXT = 64_000
MAX_FILES = 10
MAX_FILES_SIZE = 5_000_000
NAME = re.compile(r"\w[\w .,()'-]{0,59}")

# Le temps laissé à l'appelant pour envoyer la suite de sa demande, ou lire sa réponse.
EXCHANGE_SECONDS = 5


def main():
    check_profile()
    server = listen()
    while True:
        connection, _ = server.accept()
        with connection:
            connection.settimeout(EXCHANGE_SECONDS)
            try:
                request = read_request(connection)
            except ValueError as refusal:
                answer = {"error": str(refusal)}
            else:
                answer = execute(*request, connection)
            with contextlib.suppress(OSError):
                connection.sendall(json.dumps(answer).encode())


def check_profile():
    """Refuse de servir sans le profil seccomp.json, qu'on reconnaît à une prise qu'il refuse et pas celui de Docker."""
    with contextlib.suppress(PermissionError):
        socket.socket(socket.AF_NETLINK, socket.SOCK_RAW).close()
        sys.exit("Le profil seccomp.json manque : le nommer sous « security_opt », comme en tête de compose.yaml.")


def listen():
    """Ouvre la prise dans un dossier permis à tous, sauf au groupe du programme."""
    directory = os.path.dirname(SOCKET)
    os.setgroups([PROGRAM])
    os.chown(directory, -1, PROGRAM)
    os.chmod(directory, 0o705)
    with contextlib.suppress(FileNotFoundError):
        os.unlink(SOCKET)
    server = socket.socket(socket.AF_UNIX)
    server.bind(SOCKET)
    os.chmod(SOCKET, 0o606)
    server.listen()
    return server


def read_request(connection):
    data = bytearray()
    try:
        while chunk := connection.recv(65536):
            # Au-delà de la borne, la suite se lit sans se garder : l'appelant peut finir et lire le refus.
            if len(data) <= MAX_REQUEST:
                data += chunk
    except OSError:
        raise ValueError("La demande n'est pas arrivée en entier.") from None
    if len(data) > MAX_REQUEST:
        raise ValueError(f"La demande dépasse {MAX_REQUEST} octets.")

    try:
        request = json.loads(data)
        code = request["code"].encode()
        timeout = request.get("timeout", 10)
        files = {file["name"]: base64.b64decode(file["content"], validate=True) for file in request.get("files", [])}
        named = all(NAME.fullmatch(name) for name in files)
        timely = 1 <= timeout <= 30
    except (ValueError, TypeError, KeyError, AttributeError, RecursionError):
        raise ValueError("La demande n'a pas la forme attendue.") from None
    if not 0 < len(code) <= MAX_CODE:
        raise ValueError(f"Le code fait de 1 à {MAX_CODE} octets.")
    if not timely:
        raise ValueError("Le temps accordé va de 1 à 30 secondes.")
    if not named:
        raise ValueError("Un nom de fichier commence par une lettre ou un chiffre, sans dossier, en 60 signes au plus.")
    if len(files) > MAX_FILES or sum(map(len, files.values())) > MAX_FILES_SIZE:
        raise ValueError(f"Une demande porte {MAX_FILES} fichiers et {MAX_FILES_SIZE} octets au plus.")
    return code, files, timeout


def execute(code, inputs, timeout, connection):
    with program_rights():
        for name, content in {**inputs, CODE_FILE: code}.items():
            with open(os.path.join(WORKSPACE, name), "wb") as file:
                file.write(content)

    started = time.monotonic()
    memory_kills = count_memory_kills()
    process = subprocess.Popen(
        # À court de mémoire, le noyau choisit d'abord le programme, et non le service.
        ["choom", "-n", "1000", "--", sys.executable, "-u", CODE_FILE],
        stdin=subprocess.DEVNULL, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
        cwd=WORKSPACE, env=ENVIRONMENT, **AS_PROGRAM,
    )
    with process.stdout, process.stderr:
        stdout, stderr, stopped = watch(process, connection, started + timeout)
    kill_program()
    process.wait()
    with contextlib.suppress(ChildProcessError):
        while True:
            os.wait()
    duration = time.monotonic() - started
    if count_memory_kills() > memory_kills:
        stopped = "memory"

    files, ignored = ([], []) if stopped else collect(inputs)
    clean()
    return {
        "stdout": stdout, "stderr": stderr, "exit_code": process.returncode, "stopped": stopped,
        "duration": round(duration, 3), "files": files, "ignored": ignored,
    }


def watch(process, connection, deadline):
    """Lit ce que le programme affiche jusqu'à sa fin, à l'une de ses bornes ou au départ de l'appelant."""
    stdout, stderr = process.stdout.fileno(), process.stderr.fileno()
    texts = {stdout: bytearray(), stderr: bytearray()}
    ended = os.pidfd_open(process.pid)
    opened = {stdout, stderr, ended}
    poller = select.poll()
    for descriptor in opened:
        poller.register(descriptor, select.POLLIN)
    # Sans évènement demandé, seul le départ de l'appelant se signale.
    poller.register(connection, 0)

    stopped = None
    while opened and not stopped:
        for descriptor, _ in poller.poll(max(0, deadline - time.monotonic()) * 1000):
            if descriptor in texts and (chunk := os.read(descriptor, 65536)):
                texts[descriptor] += chunk
                if len(texts[descriptor]) > MAX_TEXT:
                    stopped = "output"
                continue
            if descriptor not in texts:
                # Ce que le programme a lancé meurt avec lui, ce qui ferme aussi ses sorties.
                kill_program()
            poller.unregister(descriptor)
            opened.discard(descriptor)
        if opened and not stopped and time.monotonic() >= deadline:
            stopped = "time"
    os.close(ended)
    return *(text[:MAX_TEXT].decode(errors="replace") for text in texts.values()), stopped


def collect(inputs):
    """Rend les fichiers nouveaux ou changés, lus avec les droits du programme une fois celui-ci mort."""
    files, ignored, left = [], [], MAX_FILES_SIZE
    with program_rights():
        for entry in sorted(os.scandir(WORKSPACE), key=lambda entry: entry.name):
            if entry.name.startswith("."):
                continue
            content = reason = None
            if not entry.is_file(follow_symlinks=False) or not os.access(entry, os.R_OK, effective_ids=True):
                reason = "kind"
            elif not NAME.fullmatch(entry.name):
                reason = "name"
            elif entry.stat().st_size > MAX_FILES_SIZE:
                reason = "size"
            else:
                with open(entry, "rb") as file:
                    content = file.read()
                if content == inputs.get(entry.name):
                    continue
                if len(files) == MAX_FILES or len(content) > left:
                    reason = "size"
            if reason:
                ignored.append({"name": os.fsencode(entry.name).decode(errors="replace"), "reason": reason})
            else:
                left -= len(content)
                files.append({"name": entry.name, "content": base64.b64encode(content).decode()})
    return files, ignored[:10]


def kill_program():
    """Tue d'un seul appel tous les processus de l'utilisateur du programme.

    Un processus qui entre dans le conteneur (docker exec, sonde de santé) peut refuser le signal ;
    le noyau le dit après l'avoir envoyé à tous les autres.
    """
    with program_rights(), contextlib.suppress(ProcessLookupError, PermissionError):
        os.kill(-1, signal.SIGKILL)


def clean():
    """Vide le dossier de travail ; s'il y reste quelque chose, le conteneur repart de zéro."""
    subprocess.run(["chmod", "-R", "u+rwx", WORKSPACE], stderr=subprocess.DEVNULL, **AS_PROGRAM)
    subprocess.run(["find", WORKSPACE, "-mindepth", "1", "-delete"], **AS_PROGRAM)
    if os.listdir(WORKSPACE):
        sys.exit("Le dossier de travail ne se vide pas.")


@contextlib.contextmanager
def program_rights():
    """Agit avec les seuls droits du programme, sans que celui-ci puisse atteindre le service."""
    os.seteuid(PROGRAM)
    try:
        yield
    finally:
        os.seteuid(0)


def count_memory_kills():
    with open("/sys/fs/cgroup/memory.events") as events:
        return int(re.search(r"^oom_kill (\d+)", events.read(), re.MULTILINE)[1])


if __name__ == "__main__":
    main()
