/*
 * Klient PoW na stronie z zadaniem (na bazie pow-functions.js z pow-php-wasm-demo).
 *
 * 1. Czyta parametry zadania z <script id="pow-config">.
 * 2. Uruchamia N Web Workerów z solverem WASM, każdy na innym zakresie licznika.
 * 3. Pierwsze znalezione rozwiązanie wysyła POST-em do verify.php (rand + counter).
 * 4. Po akceptacji przeładowuje stronę – serwer wpuszcza już adres IP.
 */
(function () {
    'use strict';

    var cfgEl = document.getElementById('pow-config');
    if (!cfgEl) {
        return;
    }
    var cfg = JSON.parse(cfgEl.textContent);

    // Licznik w solverze C to max 9 cyfr (bufor char[10]), więc zakresy workerów
    // zaczynają się co 100 mln – zostaje ogromny zapas dla trudności <= 6.
    var STRIDE = 100000000;

    var statusEl = document.getElementById('pow-status');
    var textEl = document.getElementById('pow-status-text');
    var metaEl = document.getElementById('pow-meta');
    var spinnerEl = document.getElementById('pow-spinner');

    var workers = [];
    var rates = [];
    var done = false;
    var started = (window.performance || Date).now();
    var timer = null;

    function now() {
        return (window.performance || Date).now();
    }

    function setStatus(text, kind) {
        textEl.textContent = text;
        statusEl.className = 'status' + (kind ? ' status-' + kind : '');
        if (kind) {
            spinnerEl.style.display = 'none';
        }
    }

    function stopWorkers() {
        for (var i = 0; i < workers.length; i++) {
            workers[i].terminate();
        }
        workers = [];
        if (timer) {
            clearInterval(timer);
            timer = null;
        }
    }

    function fail(message) {
        done = true;
        stopWorkers();
        setStatus(message, 'error');
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'button';
        btn.textContent = 'Spróbuj ponownie (kolejna próba)';
        btn.onclick = function () {
            location.replace(location.href);
        };
        metaEl.textContent = '';
        metaEl.appendChild(btn);
    }

    // Z pow-functions.js (repozytorium) – wykrywanie obsługi WebAssembly.
    function wasmEnabled() {
        try {
            if (typeof WebAssembly === 'object' && typeof WebAssembly.instantiate === 'function') {
                var module = new WebAssembly.Module(Uint8Array.of(0x0, 0x61, 0x73, 0x6d, 0x01, 0x00, 0x00, 0x00));
                if (module instanceof WebAssembly.Module) {
                    return new WebAssembly.Instance(module) instanceof WebAssembly.Instance;
                }
            }
        } catch (e) {
            // brak WASM
        }
        return false;
    }

    function threads(k) {
        var last = k % 10;
        var lastTwo = k % 100;
        if (k === 1) {
            return '1 wątek';
        }
        return k + (last >= 2 && last <= 4 && (lastTwo < 12 || lastTwo > 14) ? ' wątki' : ' wątków');
    }

    function tick() {
        var secs = ((now() - started) / 1000).toFixed(1);
        var total = 0;
        for (var i = 0; i < rates.length; i++) {
            total += rates[i] || 0;
        }
        var rate = total > 0 ? ' · ~' + Math.round(total / 1000) + ' kH/s' : '';
        textEl.textContent = 'Liczenie dowodu pracy… ' + secs + ' s';
        metaEl.textContent = threads(workers.length) + ' · trudność ' + cfg.difficulty + rate;
    }

    function submit(counter) {
        var elapsed = ((now() - started) / 1000).toFixed(2);
        // Jak w submit_pow_solution() z repozytorium: pokaż hash policzony w JS (sha256.js).
        var hash = Sha256.hash(Sha256.hash(cfg.hostname + cfg.timestamp + cfg.rand + counter));
        document.getElementById('pow-counter').textContent = String(counter);
        document.getElementById('pow-hash').textContent = hash;
        setStatus('Znaleziono rozwiązanie w ' + elapsed + ' s – wysyłanie do serwera…');

        var body = 'rand=' + encodeURIComponent(cfg.rand) + '&counter=' + encodeURIComponent(counter);
        fetch(cfg.verifyUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body,
            credentials: 'same-origin',
            cache: 'no-store'
        }).then(function (res) {
            return res.json().catch(function () {
                return { ok: false, message: 'Nieoczekiwana odpowiedź serwera (HTTP ' + res.status + ').' };
            });
        }).then(function (res) {
            if (res.ok) {
                setStatus('Serwer przyjął rozwiązanie (' + elapsed + ' s). Wczytywanie strony…', 'ok');
                metaEl.textContent = res.message || '';
                setTimeout(function () {
                    // replace(): GET tego samego adresu, bez ponownego wysyłania formularzy
                    location.replace(location.href);
                }, 400);
            } else if (res.error === 'blocked') {
                setStatus(res.message, 'error');
                setTimeout(function () {
                    location.replace(location.href);
                }, 1500);
            } else {
                fail(res.message || 'Serwer odrzucił rozwiązanie.');
            }
        }).catch(function (err) {
            fail('Błąd sieci podczas wysyłania rozwiązania: ' + err);
        });
    }

    if (!wasmEnabled() || typeof Worker === 'undefined' || typeof fetch === 'undefined') {
        fail('Twoja przeglądarka nie obsługuje WebAssembly / Web Workers – test PoW nie może zostać wykonany.');
        return;
    }

    var n = Math.max(1, Math.min(cfg.workers | 0, navigator.hardwareConcurrency || 2, 16));

    for (var i = 0; i < n; i++) {
        (function (idx) {
            var w;
            try {
                w = new Worker(cfg.workerUrl);
            } catch (e) {
                fail('Nie można uruchomić Web Workera: ' + e.message);
                return;
            }
            w.onmessage = function (e) {
                var msg = e.data;
                if (done) {
                    return;
                }
                if (msg.type === 'rate') {
                    rates[idx] = msg.rate;
                } else if (msg.type === 'found') {
                    done = true;
                    stopWorkers();
                    submit(msg.counter);
                } else if (msg.type === 'error') {
                    fail('Błąd solvera WebAssembly: ' + msg.message);
                }
            };
            w.onerror = function (e) {
                if (!done) {
                    fail('Błąd solvera WebAssembly: ' + (e.message || 'nieznany'));
                }
            };
            w.postMessage({
                hostname: cfg.hostname,
                timestamp: cfg.timestamp,
                rand: cfg.rand,
                difficulty: cfg.difficulty,
                start: idx * STRIDE
            });
            workers.push(w);
        })(i);
        if (done) {
            break;
        }
    }

    if (!done) {
        tick();
        timer = setInterval(tick, 100);
    }
})();
