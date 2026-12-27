"""Seul chemin du navigateur vers internet : des sites publics, aux ports 80 et 443, et rien d'autre.

Le service du navigateur se connecte à la prise du relais et lui remet, pour une séance, la prise
locale à laquelle Chromium s'adresse en SOCKS 5. Chromium donne des noms, jamais des adresses déjà
résolues : le relais résout lui-même, vérifie, puis se connecte à l'adresse vérifiée.

La séance finit quand le service ferme sa connexion. Le relais la ferme le premier, après un octet,
si elle a pesé plus que permis.
"""

import asyncio
import contextlib
import ipaddress
import os
import re
import socket

SOCKET = "/run/browser-relay/socket"
# Les adresses de l'hôte, telles que son noyau les tient.
HOST_ADDRESSES = "/host/fib_trie"

PORTS = {80, 443}
MAX_BYTES = 60_000_000
# À la fois, puis en tout pour une séance.
MAX_OPEN = 64
MAX_CONNECTIONS = 3_000
CONNECT_SECONDS = 8

GRANTED, REFUSED = 0, 2


def main():
    with contextlib.suppress(FileNotFoundError):
        os.unlink(SOCKET)
    server = socket.socket(socket.AF_UNIX)
    server.bind(SOCKET)
    os.chmod(SOCKET, 0o666)
    server.listen()
    while True:
        control, _ = server.accept()
        with control, contextlib.suppress(OSError):
            _, descriptors, _, _ = socket.recv_fds(control, 1, 1)
            if descriptors:
                asyncio.run(serve(control, socket.socket(fileno=descriptors[0])))


async def serve(control, listener):
    """Relaie les connexions de Chromium jusqu'à la fin de la séance."""
    left, open_now, total = MAX_BYTES, 0, 0
    spent = asyncio.Event()

    async def copy(reader, writer):
        nonlocal left
        while chunk := await reader.read(65536):
            left -= len(chunk)
            if left < 0:
                spent.set()
                return
            writer.write(chunk)
            await writer.drain()
        writer.write_eof()

    async def converse(reader, writer):
        code, site = await connect(reader, writer)
        writer.write(bytes([5, code, 0, 1]) + bytes(6))
        if site:
            try:
                await asyncio.gather(copy(reader, site[1]), copy(site[0], writer))
            finally:
                site[1].close()

    async def relay(reader, writer):
        nonlocal open_now, total
        total += 1
        if open_now < MAX_OPEN and total <= MAX_CONNECTIONS:
            open_now += 1
            try:
                await converse(reader, writer)
            except (OSError, asyncio.IncompleteReadError):
                pass
            finally:
                open_now -= 1
        writer.close()

    control.setblocking(False)
    server = await asyncio.start_server(relay, sock=listener)
    ends = [asyncio.ensure_future(asyncio.get_running_loop().sock_recv(control, 1)), asyncio.ensure_future(spent.wait())]
    await asyncio.wait(ends, return_when=asyncio.FIRST_COMPLETED)
    server.close()
    if spent.is_set():
        control.send(b"!")


async def connect(reader, writer):
    """Lit une demande SOCKS 5 ; rend le code de la réponse et, s'il est ouvert, le site.

    Chromium ne distingue pas les codes d'échec : un site introuvable ou muet est annoncé ouvert, puis la
    connexion se ferme sans rien dire. Le code « refusé » reste à ce que le relais interdit.
    """
    _, methods = await reader.readexactly(2)
    await reader.readexactly(methods)
    writer.write(b"\x05\x00")
    _, command, _, kind = await reader.readexactly(4)
    if command != 1 or kind != 3:
        return REFUSED, None
    host = await reader.readexactly((await reader.readexactly(1))[0])
    port = int.from_bytes(await reader.readexactly(2))

    try:
        found = await asyncio.get_running_loop().getaddrinfo(
            host.decode("ascii"), port, family=socket.AF_INET, type=socket.SOCK_STREAM)
    except (OSError, ValueError):
        return GRANTED, None
    addresses = [address for *_, (address, _) in found]
    if port not in PORTS or not all(map(is_public, addresses)):
        return REFUSED, None
    try:
        async with asyncio.timeout(CONNECT_SECONDS):
            return GRANTED, await asyncio.open_connection(addresses[0], port)
    except OSError:
        return GRANTED, None


def is_public(address):
    """Vrai pour une adresse d'internet qui n'est pas celle d'une interface de l'hôte."""
    with open(HOST_ADDRESSES) as table:
        host = re.findall(r"-- (\S+)\n\s+/32 host LOCAL", table.read())
    address = ipaddress.IPv4Address(address)
    return address.is_global and not address.is_multicast and str(address) not in host


if __name__ == "__main__":
    main()
