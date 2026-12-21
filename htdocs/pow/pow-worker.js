/*
 * Web Worker uruchamiający solver PoW z repozytorium pow-php-wasm-demo
 * (pow_wasm.js + pow_wasm.wasm, funkcja C get_pow_solution) poza głównym
 * wątkiem przeglądarki, więc strona nie "zamarza" w trakcie liczenia.
 *
 * Skompilowany kod C woła (przez EM_JS) globalne funkcje JavaScript:
 *   update_hashrate(hashrate), clearInterval(nIntervId),
 *   submit_pow_solution(hostname, timestamp, rand, difficulty, counterPtr)
 * – definiujemy je tutaj, w globalnym zakresie workera.
 *
 * UWAGA: importScripts('pow_wasm.js') wykonuje glue emscriptena w tym samym
 * globalnym zakresie, a ono deklaruje m.in. globalną funkcję run(). Dlatego
 * wszystkie nasze nazwy mają prefiks "pow", żeby nic nie zostało nadpisane.
 *
 * Wiadomość wejściowa: {hostname, timestamp, rand, difficulty, start}
 * Wiadomości wyjściowe: {type:'ready'} | {type:'rate', rate} | {type:'found', counter}
 *                       | {type:'error', message}
 */
'use strict';

var powJob = null;
var powReady = false;
var powFound = false;

// eslint-disable-next-line no-unused-vars
var nIntervId = null; // używane przez clearInterval_stub() w pow_wasm.js

// eslint-disable-next-line no-unused-vars
function update_hashrate(hashrate) {
    postMessage({ type: 'rate', rate: hashrate });
}

// eslint-disable-next-line no-unused-vars
function submit_pow_solution(hostname, timestamp, rand, difficulty, counterPtr) {
    powFound = true;
    postMessage({ type: 'found', counter: Module.HEAPU32[counterPtr >> 2] >>> 0 });
}

var Module = {
    onRuntimeInitialized: function () {
        powReady = true;
        postMessage({ type: 'ready' });
        if (powJob) {
            powSolve();
        }
    },
    print: function () {},
    printErr: function () {}
};

self.onmessage = function (e) {
    powJob = e.data;
    if (powReady) {
        powSolve();
    }
};

importScripts('pow_wasm.js');

function powSolve() {
    try {
        var solve = Module.cwrap('get_pow_solution', 'number', ['string', 'string', 'string', 'number', 'number']);
        var counterPtr = Module._malloc(8);
        // Każdy worker przeszukuje własny zakres licznika (start = i * 100 000 000).
        Module.HEAPU32[counterPtr >> 2] = powJob.start >>> 0;
        Module.HEAPU32[(counterPtr >> 2) + 1] = 0;
        // Funkcja C wraca co ~5 s (aktualizacja hashrate) albo po znalezieniu rozwiązania.
        while (!powFound) {
            solve(powJob.hostname, powJob.timestamp, powJob.rand, powJob.difficulty, counterPtr);
        }
    } catch (err) {
        // Wyjątek z wnętrza callbacku emscriptena (Promise) nie wywołałby onerror – zgłaszamy go jawnie.
        postMessage({ type: 'error', message: String((err && err.message) || err) });
    }
}
