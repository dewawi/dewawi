"""Loopback ports of a test run that no parallel run can take (VM-118).

A port is chosen by binding port 0 and stays bound for the whole run, without listening: a connection to it is refused, and
neither a port chosen by another run (port 0 never returns a bound port) nor an explicit bind can take it. The socket is
bound with SO_REUSEADDR, which the servers of the run (asyncio, php -S) set as well: they bind and listen on the same port
while the reservation stays, so there is no moment in which the port is free."""
import os
import socket
import subprocess
import time
from pathlib import Path


def reserve():
    sock = socket.socket()
    sock.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    sock.bind(('127.0.0.1', 0))
    return sock


def listeners(port):
    """The socket inodes that listen on 127.0.0.1:port (state 0A in /proc/net/tcp, address in hex, little-endian)."""
    local = f'0100007F:{port:04X}'
    return {fields[9] for fields in (line.split() for line in Path('/proc/net/tcp').read_text().splitlines()[1:]) if fields[1] == local and fields[3] == '0A'}


def sockets(pid):
    inodes = set()
    for fd in Path(f'/proc/{pid}/fd').iterdir():
        try:
            target = os.readlink(fd)
        except OSError:
            continue
        if target.startswith('socket:['):
            inodes.add(target[8:-1])
    return inodes


def owners(inodes):
    """The processes that hold one of the sockets, as far as they are readable (for the message only)."""
    found = set()
    for proc in Path('/proc').iterdir():
        if proc.name.isdigit():
            try:
                if sockets(proc.name) & inodes:
                    found.add(f"{proc.name} ({(proc/'cmdline').read_bytes().replace(b'\0', b' ').decode(errors='replace').strip()[:80]})")
            except OSError:
                pass
    return ', '.join(sorted(found)) or 'not readable'


def serve(command, port, timeout=5, **options):
    """Start a server that binds 127.0.0.1:port itself and wait until that process listens on it (not on a sleep)."""
    process = subprocess.Popen(command, **options)
    deadline = time.monotonic() + timeout
    while True:
        listening = listeners(port)
        if process.poll() is None:
            try:
                if listening & sockets(process.pid):
                    return process
            except OSError:
                pass
        if process.poll() is not None or time.monotonic() > deadline:
            process.terminate()
            process.wait()
            other = f'; it is listened on by {owners(listening)}' if listening else ''
            raise RuntimeError(f'{command[0]} did not listen on 127.0.0.1:{port} within {timeout} s (exit {process.returncode}){other}')
        time.sleep(.02)
