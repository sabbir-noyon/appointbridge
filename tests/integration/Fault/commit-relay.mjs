import { readFileSync } from 'node:fs';
import net from 'node:net';
import { fileURLToPath } from 'node:url';
import tls from 'node:tls';

// One connection, two authenticated TLS legs, and only the repository's loopback fixtures.
const host = '127.0.0.1';
const upstreamPort = Number(process.argv[2]);
const fault = process.argv[3];
const maxPacket = 1024 * 1024;
const sslCapability = 0x00000800;
const compressionCapabilities = 0x04000020;
const queryAttributesCapability = 0x08000000;
const commit = Buffer.from('COMMIT');
const commitWithSpace = Buffer.from('COMMIT '); // mysqli::commit() supplies an empty modifier.

if (![18431, 18435].includes(upstreamPort) || !['before-commit', 'lose-commit-ack'].includes(fault)) {
    process.stderr.write('Unsupported fixture engine or fault mode.\n');
    process.exit(2);
}
const tlsPath = name => fileURLToPath(new URL(`../../../.appointbridge-dev/tls/${name}`, import.meta.url));
const ca = readFileSync(tlsPath('ca.pem'));
const incoming = tls.createServer({
    key: readFileSync(tlsPath('server-key.pem')),
    cert: readFileSync(tlsPath('server.pem')),
    minVersion: 'TLSv1.2',
});

let stage = 'listen';
let finished = false;
const sockets = [];
const socketServer = net.createServer({pauseOnConnect: true});
const deadline = setTimeout(() => fail(), 30_000);

function finish(result) {
    if (finished) return;
    finished = true;
    clearTimeout(deadline);
    socketServer.close();
    for (const socket of sockets) socket.destroy();
    if (result) {
        process.stdout.write(`${result}\n`);
    } else {
        process.stderr.write(`Fixture relay failed at ${stage}.\n`);
        process.exitCode = 1;
    }
}

function fail() {
    finish(null);
}

// Only the greeting and SSLRequest may be consumed by the raw, pre-TLS reader.
function readExact(socket, length) {
    if (length === 0) return Promise.resolve(Buffer.alloc(0));
    return new Promise(resolve => {
        function read() {
            const chunk = socket.read(length);
            if (!chunk) return;
            socket.removeListener('readable', read);
            resolve(chunk);
        }
        socket.on('readable', read);
        read();
    });
}

async function handshakePacket(socket) {
    const header = await readExact(socket, 4);
    const length = header.readUIntLE(0, 3);
    if (length > 1024) throw new Error('Unexpected handshake packet length');
    return Buffer.concat([header, await readExact(socket, length)]);
}

function watch(socket) {
    sockets.push(socket);
    socket.setNoDelay(true);
    socket.on('error', fail);
    socket.on('end', fail);
    return socket;
}

function packetStream(socket, onPacket) {
    let pending = Buffer.alloc(0);
    socket.on('data', chunk => {
        pending = pending.length === 0 ? chunk : Buffer.concat([pending, chunk]);
        while (!finished && pending.length >= 4) {
            const length = pending.readUIntLE(0, 3);
            if (length > maxPacket) {
                fail();
                return;
            }
            if (pending.length < length + 4) return;
            const packet = pending.subarray(0, length + 4);
            pending = pending.subarray(length + 4);
            onPacket(packet);
        }
    });
}

function isCommit(packet, queryAttributes) {
    if (packet[3] !== 0 || packet[4] !== 0x03) return false;
    if (queryAttributes && (packet[5] !== 0 || packet[6] !== 1)) return false;
    const sql = packet.subarray(queryAttributes ? 7 : 5);
    return sql.equals(commit) || sql.equals(commitWithSpace);
}

function forwardWithFault(client, upstream, queryAttributes) {
    let awaitingCommit = false;
    stage = 'await commit';
    packetStream(client, packet => {
        if (isCommit(packet, queryAttributes)) {
            if (fault === 'before-commit') {
                finish('COMMIT_NOT_FORWARDED');
                return;
            }
            awaitingCommit = true;
            stage = 'await commit reply';
        }
        upstream.write(packet);
    });
    packetStream(upstream, packet => {
        if (awaitingCommit) {
            // Only a real sequence-1 OK completes the fixture.
            if (packet[3] === 1 && packet[4] === 0 && packet.length >= 11) {
                finish('COMMIT_OK_SUPPRESSED');
            } else {
                fail();
            }
            return;
        }
        client.write(packet);
    });
}

socketServer.once('connection', async rawClient => {
    socketServer.close();
    watch(rawClient);
    try {
        stage = 'database greeting';
        const rawUpstream = watch(net.createConnection({host, port: upstreamPort}));
        const greeting = await handshakePacket(rawUpstream);
        if (greeting[3] !== 0 || greeting[4] !== 10) throw new Error('Unexpected server greeting');

        stage = 'client TLS request';
        const request = handshakePacket(rawClient);
        rawClient.write(greeting);
        const sslRequest = await request;
        if (sslRequest.length !== 36 || sslRequest[3] !== 1) throw new Error('Invalid SSLRequest');
        const flags = sslRequest.readUInt32LE(4);
        if (!(flags & sslCapability) || flags & compressionCapabilities) throw new Error('Fixture requires uncompressed TLS');

        stage = 'verified TLS';
        const securedClient = new Promise(resolve => incoming.once('secureConnection', resolve));
        incoming.once('tlsClientError', fail);
        incoming.emit('connection', rawClient);

        rawUpstream.write(sslRequest);
        const upstream = watch(tls.connect({
            socket: rawUpstream,
            host,
            ca,
            rejectUnauthorized: true,
            minVersion: 'TLSv1.2',
            checkServerIdentity: (_host, certificate) => tls.checkServerIdentity(host, certificate),
        }));
        const securedUpstream = new Promise(resolve => upstream.once('secureConnect', resolve));
        const [client] = await Promise.all([securedClient, securedUpstream]);
        watch(client);
        if (!upstream.authorized) throw new Error('Unverified fixture database');
        forwardWithFault(client, upstream, Boolean(flags & queryAttributesCapability));
    } catch {
        fail();
    }
});

socketServer.on('error', fail);
socketServer.listen(0, host, () => {
    process.stdout.write(`READY ${socketServer.address().port}\n`);
});
