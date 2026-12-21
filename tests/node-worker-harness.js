/*
 * Uruchamia w Node.js prawdziwy htdocs/pow/pow-worker.js w symulowanym
 * środowisku Web Workera: wspólny zakres globalny, importScripts(), postMessage(),
 * self.onmessage, fetch() pliku .wasm. Dzięki temu test obejmuje dokładnie ten
 * sam kod, który wykonuje przeglądarka (worker + glue emscriptena + WASM),
 * łącznie z kolizjami nazw globalnych między workerem a pow_wasm.js.
 *
 *   node tests/node-worker-harness.js <hostname> <timestamp> <rand> <difficulty> [start] [worker.js]
 *
 * Wypisuje JSON: {"counter": N, "ms": czas, "messages": [...typy wiadomości]}
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const [hostname, timestamp, rand, difficulty, start, workerArg] = process.argv.slice(2);
if (!rand) {
    console.error('usage: node-worker-harness.js hostname timestamp rand difficulty [start] [worker.js]');
    process.exit(2);
}

const powDir = path.join(__dirname, '..', 'htdocs', 'pow');
const workerFile = workerArg ? path.resolve(workerArg) : path.join(powDir, 'pow-worker.js');
const BASE_URL = 'http://localhost/pow/';

const messages = [];
let done = false;
const t0 = Date.now();

function finish(result, code) {
    if (done) {
        return;
    }
    done = true;
    process.stdout.write(JSON.stringify(Object.assign({ ms: Date.now() - t0, messages: messages.map((m) => m.type) }, result)) + '\n');
    process.exit(code);
}

function urlToFile(url) {
    const name = String(url).startsWith(BASE_URL) ? String(url).slice(BASE_URL.length) : String(url);
    return path.join(powDir, path.basename(name));
}

const sandbox = {
    console,
    setTimeout,
    clearTimeout,
    setInterval,
    clearInterval,
    location: { href: BASE_URL + 'pow-worker.js' },
    postMessage(msg) {
        messages.push(msg);
        if (msg.type === 'found') {
            finish({ counter: msg.counter }, 0);
        } else if (msg.type === 'error') {
            finish({ error: msg.message }, 1);
        }
    },
    importScripts(...urls) {
        for (const u of urls) {
            vm.runInContext(fs.readFileSync(urlToFile(new URL(u, sandbox.location.href).href), 'utf8'), sandbox, { filename: u });
        }
    },
    // glue emscriptena w workerze pobiera .wasm przez fetch()
    fetch(url) {
        const buf = fs.readFileSync(urlToFile(url));
        return Promise.resolve({
            ok: true,
            arrayBuffer: () => Promise.resolve(buf.buffer.slice(buf.byteOffset, buf.byteOffset + buf.byteLength)),
        });
    },
};
sandbox.self = sandbox;
vm.createContext(sandbox);
// Wymuszamy ścieżkę ArrayBuffer (instantiateStreaming wymaga prawdziwego Response z tej samej domeny/realmu).
vm.runInContext('WebAssembly.instantiateStreaming = undefined;', sandbox);

process.on('unhandledRejection', (e) => finish({ error: 'unhandledRejection: ' + (e && e.stack || e) }, 1));

vm.runInContext(fs.readFileSync(workerFile, 'utf8'), sandbox, { filename: 'pow-worker.js' });

if (typeof sandbox.onmessage !== 'function') {
    finish({ error: 'worker nie ustawił self.onmessage' }, 1);
}
sandbox.onmessage({
    data: { hostname, timestamp, rand, difficulty: Number(difficulty), start: Number(start) || 0 },
});

setTimeout(() => finish({ error: 'timeout – worker nie znalazł rozwiązania w 60 s' }, 1), 60000).unref();
// Gdy worker nie wejdzie w pętlę (np. nadpisana funkcja), proces zakończyłby się bez wyniku:
process.on('beforeExit', () => finish({ error: 'worker zakończył się bez rozwiązania (nie uruchomił solvera?)' }, 1));
