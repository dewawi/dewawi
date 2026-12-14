"""Isolated SSH/SFTP server for the eBay upload tests: listens on a loopback address only, accepts one synthetic password
and stores uploads below a temporary directory. It implements the real protocol (curve25519-sha256 key exchange, signed
by an Ed25519, RSA or ECDSA host key created with ssh-keygen; aes128/256-ctr with hmac-sha2-256; password login; SFTP v3
open/write/close), so the client under test runs its actual host key verification, encryption and login.

Behaviour per connection (keys[n] for the n-th connection, the last one repeats):
  normal   key exchange, login with the configured password, SFTP upload
  badsig   presents the host key but signs the exchange with another key (a server without the private key)
  stall    accepts the TCP connection and sends nothing
  garbage  answers the request for the login service with undecryptable bytes and closes (provokes a client reconnect)
  shortkey normal, but with 16 key bytes for aes256-ctr like old servers (phpseclib's key size after that reconnect)
Events (no secret): connection, kex (key fingerprint), service, auth (method, user, whether the password matched), upload
(path, size, sha256)."""
import base64
import hashlib
import hmac
import os
from pathlib import Path
import socket
import struct
import subprocess
import threading

from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import ec, ed25519, padding, rsa, x25519
from cryptography.hazmat.primitives.asymmetric.utils import decode_dss_signature
from cryptography.hazmat.primitives.ciphers import Cipher, algorithms, modes


def u32(value):
    return struct.pack('>I', value)


def string(value):
    value = value.encode() if isinstance(value, str) else value
    return u32(len(value)) + value


def mpint(value):
    data = value.to_bytes((value.bit_length() + 8) // 8, 'big') if value else b''
    return string(data)


def raw_mpint(data):
    data = data.lstrip(b'\0')
    return string(b'\0' + data if data and data[0] & 0x80 else data)


class Reader:
    def __init__(self, data):
        self.data, self.pos = data, 0

    def take(self, size):
        if self.pos + size > len(self.data):
            raise ValueError('truncated message')
        chunk = self.data[self.pos:self.pos + size]
        self.pos += size
        return chunk

    def byte(self):
        return self.take(1)[0]

    def u32(self):
        return struct.unpack('>I', self.take(4))[0]

    def u64(self):
        return struct.unpack('>Q', self.take(8))[0]

    def string(self):
        return self.take(self.u32())

    def text(self):
        return self.string().decode()

    def names(self):
        return [name for name in self.text().split(',') if name]


class HostKey:
    """Host key from an OpenSSH private key file (ssh-keygen); fingerprint as ssh-keygen -l shows it."""

    def __init__(self, path):
        self.path = Path(path)
        self.key = serialization.load_ssh_private_key(self.path.read_bytes(), password=None)
        line = self.key.public_key().public_bytes(serialization.Encoding.OpenSSH, serialization.PublicFormat.OpenSSH).decode()
        self.type, encoded = line.split()[:2]
        self.blob = base64.b64decode(encoded)
        self.line = f'{self.type} {encoded}'
        self.fingerprint = 'SHA256:' + base64.b64encode(hashlib.sha256(self.blob).digest()).decode().rstrip('=')
        if isinstance(self.key, rsa.RSAPrivateKey):
            self.algorithms = ['rsa-sha2-256', 'rsa-sha2-512']
        else:
            self.algorithms = [self.type]

    @staticmethod
    def create(path, kind):
        options = {'ed25519': ['-t', 'ed25519'], 'rsa': ['-t', 'rsa', '-b', '3072'], 'ecdsa': ['-t', 'ecdsa', '-b', '256']}[kind]
        subprocess.run(['ssh-keygen', '-q', *options, '-N', '', '-C', 'dewawi-test', '-f', str(path)], check=True)
        return HostKey(path)

    def keygen_fingerprint(self):
        output = subprocess.run(['ssh-keygen', '-l', '-E', 'sha256', '-f', str(self.path) + '.pub'], check=True, capture_output=True, text=True).stdout
        return output.split()[1]

    def sign(self, algorithm, data):
        if algorithm == 'ssh-ed25519':
            signature = self.key.sign(data)
        elif algorithm.startswith('rsa-sha2-'):
            signature = self.key.sign(data, padding.PKCS1v15(), hashes.SHA256() if algorithm.endswith('256') else hashes.SHA512())
        else:
            r, s = decode_dss_signature(self.key.sign(data, ec.ECDSA(hashes.SHA256())))
            signature = mpint(r) + mpint(s)
        return string(algorithm) + string(signature)


class Transport:
    def __init__(self, sock):
        self.sock = sock
        self.buffer = b''
        self.seq = {'in': 0, 'out': 0}
        self.cipher = {'in': None, 'out': None}
        self.mac = {'in': None, 'out': None}

    def read(self, size):
        while len(self.buffer) < size:
            chunk = self.sock.recv(65536)
            if not chunk:
                raise ConnectionError('closed')
            self.buffer += chunk
        data, self.buffer = self.buffer[:size], self.buffer[size:]
        return data

    def line(self):
        while b'\n' not in self.buffer:
            chunk = self.sock.recv(4096)
            if not chunk:
                raise ConnectionError('closed')
            self.buffer += chunk
        data, _, self.buffer = self.buffer.partition(b'\n')
        return data.rstrip(b'\r')

    def send(self, payload):
        block = 16 if self.cipher['out'] else 8
        pad = block - (5 + len(payload)) % block
        if pad < 4:
            pad += block
        packet = u32(1 + len(payload) + pad) + bytes([pad]) + payload + os.urandom(pad)
        mac = hmac.new(self.mac['out'], u32(self.seq['out']) + packet, hashlib.sha256).digest() if self.mac['out'] else b''
        if self.cipher['out']:
            packet = self.cipher['out'].update(packet)
        self.sock.sendall(packet + mac)
        self.seq['out'] = (self.seq['out'] + 1) & 0xffffffff

    def receive(self):
        block = 16 if self.cipher['in'] else 8
        first = self.read(block)
        if self.cipher['in']:
            first = self.cipher['in'].update(first)
        length = struct.unpack('>I', first[:4])[0]
        if length > 256 * 1024 or (length + 4) % block:
            raise ValueError('invalid packet length')
        rest = self.read(length + 4 - block)
        if self.cipher['in']:
            rest = self.cipher['in'].update(rest)
        packet = first + rest
        if self.mac['in']:
            expected = hmac.new(self.mac['in'], u32(self.seq['in']) + packet, hashlib.sha256).digest()
            if not hmac.compare_digest(expected, self.read(32)):
                raise ValueError('MAC mismatch')
        self.seq['in'] = (self.seq['in'] + 1) & 0xffffffff
        pad = packet[4]
        return packet[5:4 + length - pad]


class SftpServer:
    KEX = ['curve25519-sha256', 'curve25519-sha256@libssh.org']
    CIPHERS = {'aes128-ctr': 16, 'aes256-ctr': 32}

    def __init__(self, keys, password, root, host='127.0.0.1', port=0, mode='normal', ciphers=None):
        self.keys = keys if isinstance(keys, list) else [keys]
        self.password = password.encode() if isinstance(password, str) else password
        self.root = Path(root)
        self.mode = mode if isinstance(mode, list) else [mode]
        self.ciphers = ciphers or list(self.CIPHERS)
        self.events = []
        self.handles = {}
        self.connections = 0
        self.lock = threading.Lock()
        self.listener = socket.create_server((host, port))
        self.host, self.port = self.listener.getsockname()[:2]
        self.thread = threading.Thread(target=self.serve, daemon=True)
        self.thread.start()

    def event(self, connection, kind, **data):
        with self.lock:
            self.events.append(dict(data, connection=connection, event=kind))

    def take(self):
        """Events since the last call."""
        with self.lock:
            events, self.events = self.events, []
        return events

    def stop(self):
        self.listener.close()

    def serve(self):
        while True:
            try:
                sock, _ = self.listener.accept()
            except OSError:
                return
            with self.lock:
                self.connections += 1
                number = self.connections
            threading.Thread(target=self.handle, args=(sock, number), daemon=True).start()

    def handle(self, sock, number):
        key = self.keys[min(number, len(self.keys)) - 1]
        mode = self.mode[min(number, len(self.mode)) - 1]
        self.event(number, 'connection', mode=mode)
        sock.settimeout(60)
        try:
            if mode == 'stall':
                while sock.recv(4096):
                    pass
                return
            self.session(Transport(sock), number, key, mode)
        except (ConnectionError, OSError, ValueError) as error:
            self.event(number, 'closed', reason=str(error)[:80])
        finally:
            sock.close()

    def session(self, transport, number, key, mode):
        server_version = b'SSH-2.0-DewawiTest_1.0'
        transport.sock.sendall(server_version + b'\r\n')
        client_version = transport.line()
        while not client_version.startswith(b'SSH-'):
            client_version = transport.line()
        server_kexinit = bytes([20]) + os.urandom(16) + b''.join(string(','.join(names)) for names in [
            self.KEX, key.algorithms, self.ciphers, self.ciphers, ['hmac-sha2-256'], ['hmac-sha2-256'], ['none'], ['none'], [], []]) + b'\0' + u32(0)
        transport.send(server_kexinit)
        client_kexinit = transport.receive()
        while client_kexinit[0] != 20:
            client_kexinit = transport.receive()
        reader = Reader(client_kexinit)
        reader.take(17)
        offered = [reader.names() for _ in range(10)]

        def choose(client, server):
            for name in client:
                if name in server:
                    return name
            raise ValueError('no common algorithm')
        choose(offered[0], self.KEX)
        algorithm = choose(offered[1], key.algorithms)
        cipher_in, cipher_out = choose(offered[2], self.ciphers), choose(offered[3], self.ciphers)
        choose(offered[4], ['hmac-sha2-256'])
        choose(offered[5], ['hmac-sha2-256'])

        message = transport.receive()
        if message[0] != 30:
            raise ValueError('expected KEX_ECDH_INIT')
        client_public = Reader(message[1:]).string()
        ephemeral = x25519.X25519PrivateKey.generate()
        server_public = ephemeral.public_key().public_bytes(serialization.Encoding.Raw, serialization.PublicFormat.Raw)
        shared = raw_mpint(ephemeral.exchange(x25519.X25519PublicKey.from_public_bytes(client_public)))
        exchange = hashlib.sha256(string(client_version) + string(server_version) + string(client_kexinit) + string(server_kexinit)
                                  + string(key.blob) + string(client_public) + string(server_public) + shared).digest()
        signer = key
        if mode == 'badsig':
            # Same public key, but no access to its private key (Ed25519 host keys only).
            signer = HostKey.__new__(HostKey)
            signer.key = ed25519.Ed25519PrivateKey.generate()
        transport.send(bytes([31]) + string(key.blob) + string(server_public) + string(signer.sign(algorithm, exchange)))
        self.event(number, 'kex', type=key.type, fingerprint=key.fingerprint, algorithm=algorithm)
        transport.send(bytes([21]))
        message = transport.receive()
        if message[0] != 21:
            raise ValueError('expected NEWKEYS')

        def derive(letter, size):
            data = hashlib.sha256(shared + exchange + letter + exchange).digest()
            while len(data) < size:
                data += hashlib.sha256(shared + exchange + data).digest()
            return data[:size]
        for direction, cipher, letters in [('in', cipher_in, b'ACE'), ('out', cipher_out, b'BDF')]:
            # shortkey: 16 key bytes for aes256-ctr, as old servers did and as phpseclib uses after its reconnect for them.
            size = 16 if mode == 'shortkey' else self.CIPHERS[cipher]
            iv, secret, mac = derive(letters[0:1], 16), derive(letters[1:2], size), derive(letters[2:3], 32)
            transport.cipher[direction] = Cipher(algorithms.AES(secret), modes.CTR(iv)).encryptor() if direction == 'out' else Cipher(algorithms.AES(secret), modes.CTR(iv)).decryptor()
            transport.mac[direction] = mac

        channel = None
        sftp = b''
        while True:
            message = transport.receive()
            kind = message[0]
            reader = Reader(message[1:])
            if kind == 1:
                return
            if kind in (2, 4, 93):
                continue
            if kind == 5:
                service = reader.text()
                self.event(number, 'service', service=service)
                if mode == 'garbage':
                    transport.sock.sendall(os.urandom(64))
                    return
                transport.send(bytes([6]) + string(service))
            elif kind == 50:
                user, _, method = reader.text(), reader.text(), reader.text()
                matched = None
                if method == 'password':
                    reader.byte()
                    matched = hmac.compare_digest(reader.string(), self.password)
                self.event(number, 'auth', method=method, user=user, matched=matched)
                if matched:
                    transport.send(bytes([52]))
                else:
                    transport.send(bytes([51]) + string('password') + b'\0')
            elif kind == 80:
                reader.text()
                if reader.byte():
                    transport.send(bytes([82]))
            elif kind == 90:
                reader.text()
                channel = reader.u32()
                transport.send(bytes([91]) + u32(channel) + u32(0) + u32(0x7fffffff) + u32(0x8000))
            elif kind == 98:
                reader.u32()
                request, reply = reader.text(), reader.byte()
                ok = request == 'subsystem' and reader.text() == 'sftp'
                if reply:
                    transport.send(bytes([99 if ok else 100]) + u32(channel))
            elif kind == 94:
                reader.u32()
                sftp += reader.string()
                while len(sftp) >= 4 and len(sftp) >= 4 + struct.unpack('>I', sftp[:4])[0]:
                    size = struct.unpack('>I', sftp[:4])[0]
                    answer = self.sftp(number, sftp[4:4 + size])
                    sftp = sftp[4 + size:]
                    if answer:
                        transport.send(bytes([94]) + u32(channel) + string(string(answer)))
            elif kind in (96, 97):
                # The SFTP subsystem ends with the client's EOF or close.
                if channel is not None:
                    transport.send(bytes([96]) + u32(channel))
                    transport.send(bytes([97]) + u32(channel))
                    channel = None
            else:
                transport.send(bytes([3]) + u32((transport.seq['in'] - 1) & 0xffffffff))

    def sftp(self, number, packet):
        kind, reader = packet[0], Reader(packet[1:])
        if kind == 1:
            return bytes([2]) + u32(3)
        request = reader.u32()

        def status(code, text=''):
            return bytes([101]) + u32(request) + u32(code) + string(text) + string('')
        if kind == 16:
            path = os.path.normpath('/' + reader.text()).replace('//', '/')
            return bytes([104]) + u32(request) + u32(1) + string(path) + string(path) + u32(0)
        if kind in (7, 17):
            target = self.root / reader.text().lstrip('/')
            if not target.exists():
                return status(2, 'No such file')
            return bytes([105]) + u32(request) + u32(0x5) + struct.pack('>Q', target.stat().st_size if target.is_file() else 0) + u32(0o40755 if target.is_dir() else 0o100644)
        if kind == 3:
            path = reader.text()
            target = self.root / path.lstrip('/')
            target.parent.mkdir(parents=True, exist_ok=True)
            handle = os.urandom(8)
            self.handles[handle] = (path, open(target, 'wb'))
            return bytes([102]) + u32(request) + string(handle)
        if kind == 6:
            handle, offset, data = reader.string(), reader.u64(), reader.string()
            stream = self.handles[handle][1]
            stream.seek(offset)
            stream.write(data)
            return status(0)
        if kind == 4:
            handle = reader.string()
            if handle in self.handles:
                path, stream = self.handles.pop(handle)
                stream.close()
                data = (self.root / path.lstrip('/')).read_bytes()
                self.event(number, 'upload', path=path, size=len(data), sha256=hashlib.sha256(data).hexdigest())
            return status(0)
        return status(8, 'Unsupported')
