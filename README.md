# phpPoW: demo ochrony strony PHP testem Proof-of-Work

Demo aplikacji PHP, w której **strona główna wyświetla się dopiero po teście na bota**.
Test to Proof-of-Work (PoW) w tej samej postaci co w
[shenzhu2/pow-php-wasm-demo](https://github.com/shenzhu2/pow-php-wasm-demo): przeglądarka liczy w WebAssembly

```
hash = sha256_hex( sha256_hex( hostname + timestamp + rand + counter ) )
```

i szuka takiego `counter`, żeby `hash` zaczynał się od `difficulty` zer. Serwer sprawdza wynik jednym
podwójnym SHA-256. Solver (`pow_wasm.js` i `pow_wasm.wasm`, skompilowane z `wasm-src/get_pow_solution.c`)
oraz `sha256.js` pochodzą z tego repozytorium i nie były zmieniane.

## Reguły

| Sytuacja | Skutek (wartość domyślna) |
|---|---|
| Wejście bez ważnej akceptacji | test PoW, czyli jedna próba (strona z zadaniem, HTTP 403 bez treści) |
| Poprawne rozwiązanie PoW | **adres IP zaakceptowany na 1 h** |
| 10 testów bez rozwiązania (każde odświeżenie to nowy test, błędne rozwiązanie też się liczy) | **blokada adresu IP na 1 h**: HTTP 403, `Retry-After` |
| Więcej niż **120 żądań w jednej pełnej minucie** (od hh:mm:00 do hh:mm:59) | akceptacja cofnięta, **ponowny test PoW** (nowy cykl 10 prób) |
| **360 lub więcej żądań w 3 pełnych minutach** (bieżąca minuta i dwie poprzednie) | **blokada na 24 h**: HTTP 429, `Retry-After` |
| Dalsze dobijanie się w trakcie blokady 1 h | żądania nadal się liczą, więc przy 360 w 3 min blokada zmienia się na 24 h |

Szczegóły działania:

* Każde odświeżenie strony bez akceptacji wydaje nowe zadanie. Jedenaste żądanie bez rozwiązania
  (czyli 10 nieudanych testów) blokuje adres. Jeśli rozwiązanie przyjdzie przy 10. próbie, adres zostaje
  zaakceptowany.
* Zadanie jest jednorazowe (ochrona przed powtórzeniem), ważne 10 minut i przypisane do adresu IP. Jego
  parametry (`hostname`, `timestamp`, `rand`, `difficulty`) zna tylko serwer, a przeglądarka odsyła wyłącznie
  `rand` i `counter`.
* Stan trzymany jest **per adres IP**, a nie w sesji PHP jak w repozytorium. Boty zwykle nie trzymają
  ciasteczek, więc sesja nie pozwoliłaby ich policzyć. Adresy IPv6 są grupowane po sieci `/64`, żeby bot
  nie obchodził blokady zmianą adresu w swojej podsieci.
* Po godzinie bez nowych prób licznik prób zaczyna się od zera.
* Kilka kart naraz działa: rozwiązanie dowolnego aktywnego zadania akceptuje adres.
* Przycisk „Wymuś ponowny test PoW” (odpowiednik `require-new-pow.php` z repozytorium) cofa akceptację,
  ale tylko zaakceptowanemu adresowi. Bot nie wyzeruje sobie nim licznika prób.

## Struktura

```
phpPoW/                     <- katalog projektu (poza serwerem WWW)
├── htdocs/                 <- KORZEŃ SERWERA WWW (DocumentRoot)
│   ├── index.php           strona główna (chroniona)
│   ├── verify.php          przyjmuje rozwiązanie PoW (POST rand, counter)
│   ├── require-new-pow.php cofnięcie akceptacji (POST)
│   ├── pow/                pow_wasm.js, pow_wasm.wasm, sha256.js (z repozytorium),
│   │                       pow-worker.js, pow-client.js
│   ├── assets/style.css
│   └── .htaccess           MIME dla .wasm (Apache)
├── config.php              konfiguracja (jak settings.php w repozytorium)
├── data/                   <- ZAPISANE ADRESY IP (poza htdocs, tworzone automatycznie)
│   ├── ips/<adres>.json    stan jednego adresu (akceptacja, blokada, próby, liczniki minut)
│   └── logs/events-RRRR-MM-DD.log   dziennik zdarzeń
├── src/                    logika PHP (Guard, Store, ClientIp, Config, Http, widoki)
├── bin/powguard.php        narzędzie CLI dla administratora
├── tests/                  testy
└── wasm-src/               źródła C solvera WASM (z repozytorium)
```

Katalogi `data/`, `src/` i `config.php` leżą obok `htdocs/`, więc nie da się ich pobrać przez WWW.
Każdy plik `data/ips/*.json` to czytelny JSON, na przykład:

```json
{
    "key": "203.0.113.7",
    "accepted_until": 1797848790,
    "blocked_until": 0,
    "block_reason": null,
    "attempts": 0,
    "minutes": { "29964091": 3 },
    "...": "..."
}
```

## Uruchomienie

Wymagania: PHP ≥ 8.0 (tylko standardowe `json`, `hash`, `pcre`, bez dodatkowych rozszerzeń)
oraz przeglądarka z WebAssembly i Web Workers (każda współczesna).

**Szybki start (wbudowany serwer PHP):**

```bash
php -S 127.0.0.1:8080 -t htdocs
```

Potem otwórz http://127.0.0.1:8080/. Plik `.claude/launch.json` ma tę samą konfigurację dla podglądu w Claude Code.

**Apache:** wirtualny host z `DocumentRoot /ścieżka/phpPoW/htdocs`. Plik `htdocs/.htaccess` ustawia MIME
`application/wasm` (wymaga `AllowOverride FileInfo` albo wpisania `AddType` w konfiguracji).

**nginx + PHP-FPM:**

```nginx
root /ścieżka/phpPoW/htdocs;
index index.php;
location ~ \.php$ { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; fastcgi_pass unix:/run/php/php-fpm.sock; }
# mime.types zawiera zwykle "application/wasm wasm;"; jeśli nie, dodaj:
types { application/wasm wasm; }
```

**Uprawnienia:** katalog `data/` musi być zapisywalny dla użytkownika, z którego działa PHP (np. `www-data`):

```bash
sudo chown -R www-data: data
```

Gdy zapis się nie uda, strona zwróci 503 z opisem błędu w logu PHP.

### Ochrona własnych stron

Na samej górze dowolnego pliku w `htdocs/`:

```php
<?php
require __DIR__ . '/../src/bootstrap.php';
$pow = powguard_protect();   // wraca tylko, gdy adres IP jest zaakceptowany
```

Gdy adres nie jest zaakceptowany, `powguard_protect()` sam wysyła stronę z testem albo stronę blokady
i kończy skrypt. Po rozwiązaniu testu przeglądarka przeładowuje ten sam adres URL.

## Konfiguracja (`config.php`)

| Klucz | Domyślnie | Znaczenie |
|---|---|---|
| `difficulty` | `4` | liczba zer hex na początku hasha: 4 to średnio ok. 65 tys. hashy (ułamek sekundy na 4 wątkach), 5 (wartość z repozytorium) to ok. 1 mln, czyli kilka sekund |
| `max_attempts` | `10` | liczba testów przed blokadą |
| `accept_ttl` / `block_ttl` | `3600` | czas akceptacji / blokady po 10 nieudanych testach [s] |
| `rate_minute_limit` | `120` | więcej żądań w pełnej minucie oznacza ponowny test |
| `rate_window_minutes` / `rate_window_limit` | `3` / `360` | tyle lub więcej żądań w N pełnych minutach oznacza blokadę |
| `rate_block_ttl` | `86400` | czas blokady za zbyt wiele żądań [s] |
| `challenge_ttl` | `600` | ważność jednego zadania [s] |
| `attempt_window` | `3600` | po takim czasie bez prób licznik prób się zeruje [s] |
| `ipv6_prefix` | `64` | grupowanie adresów IPv6 |
| `trusted_proxies` | `[]` | adresy reverse proxy; tylko od nich brany jest `X-Forwarded-For` |
| `allowlist` | `[]` | adresy/CIDR wpuszczane bez testów i limitów (np. monitoring) |
| `hostname` | `null` | host wliczany do hasha; `null` oznacza nagłówek `Host` |
| `base_path` | `''` | ścieżka URL, gdy `htdocs` nie jest korzeniem domeny |
| `client_workers` | `4` | maksymalna liczba wątków liczących PoW w przeglądarce |
| `data_dir` | `data/` | katalog stanu i logów |

Nieznany klucz, na przykład literówka, zatrzymuje aplikację z czytelnym komunikatem, więc błędna
konfiguracja nie przejdzie po cichu.

**Za reverse proxy / Cloudflare / load balancerem** wpisz jego adresy do `trusted_proxies`. W przeciwnym
razie wszyscy klienci będą widziani jako adres proxy i zablokują się nawzajem. Bez tego wpisu nagłówek
`X-Forwarded-For` jest ignorowany, bo każdy bot mógłby go podrobić.

## Administracja (CLI)

```bash
php bin/powguard.php list
```

Pokazuje wszystkie zapisane adresy i ich status (ZAAKCEPTOWANY, TESTOWANY, ZABLOKOWANY).

```bash
php bin/powguard.php show 203.0.113.7
```

Pokazuje pełny stan jednego adresu (JSON).

```bash
php bin/powguard.php unblock 203.0.113.7
```

Odblokowuje adres i zeruje jego próby.

```bash
php bin/powguard.php log 50
```

Pokazuje ostatnie zdarzenia (challenge, pass, invalid, retest, block_pow, block_rate, revoke, unblock).

```bash
php bin/powguard.php gc
```

Usuwa stare pliki stanu i logi. Robi to też samoczynnie z prawdopodobieństwem `gc_probability` przy żądaniu,
a można to dodatkowo wrzucić do crona.

Log jest w formacie TAB: `czas  klucz  ip  zdarzenie  szczegóły`, więc łatwo go przetwarzać,
np. żeby przenieść blokady na firewall.

## Testy

```bash
bash tests/run-all.sh
```

* `tests/GuardTest.php`: logika z symulowanym zegarem. Obejmuje blokadę dokładnie po 10 próbach i jej
  wygaśnięcie po 3600 s, akceptację na 3600 s, 121. żądanie w minucie, granicę :59/:00, 360. żądanie w
  3 minutach, przesuwanie okna, eskalację 1 h do 24 h, jednorazowość zadań, cudze i wygasłe zadania,
  IPv6 /64, `X-Forwarded-For`, współbieżność (8 procesów na jednym IP bez zgubionych zliczeń), uszkodzone
  pliki, GC, walidację konfiguracji i escapowanie HTML.
* `tests/WasmCompatTest.php`: uruchamia prawdziwy `pow-worker.js` z `pow_wasm.wasm` w Node.js
  (symulowane środowisko Web Workera) i sprawdza, że PHP akceptuje jego rozwiązania, także z przesuniętymi
  zakresami liczników równoległych workerów. Wymaga `node`.
* `tests/HttpTest.php`: pełne scenariusze przez HTTP na `php -S` z 4 workerami. Różne adresy klientów
  symuluje przez wiązanie curl do 127.0.0.x. Sprawdza nagłówki, kody 403/429/405, `Retry-After`, pliki
  statyczne, niedostępność `data/` i `config.php` przez WWW, allowlistę i narzędzie CLI.

Testy używają tymczasowego katalogu danych (zmienna `POWGUARD_CONFIG`), więc nie ruszają `data/`.
Testy HTTP wymagają rozszerzenia `curl`, a test współbieżności `pcntl` (bez niego jest pomijany). Sama
aplikacja ich nie potrzebuje.

## Uwagi i ograniczenia

* PHP nie może zerwać połączenia TCP. „Odrzucenie” oznacza tu natychmiastową, krótką odpowiedź 403 lub 429
  z `Connection: close`, bez treści strony. Do odcinania na poziomie sieci można wykorzystać log zdarzeń.
* Strona z zadaniem ma status 403, bo treść nie została wydana (podobnie robią np. strony challenge CDN).
  Dlatego konsola przeglądarki pokazuje „Failed to load resource: 403”, co jest oczekiwane.
* PoW nie odróżnia człowieka od bota uruchamiającego pełną przeglądarkę z JavaScriptem. Taki bot rozwiąże
  zadanie, ale zapłaci za to czasem CPU przy każdym adresie i każdej godzinie, a limity żądań nadal go
  ograniczą. Odsiewa za to tanie boty bez JS i automaty zalewające serwer żądaniami.
* Wiele osób za jednym NAT-em (firma, operator komórkowy) dzieli adres IP i jego limity.
* Bez JavaScriptu i WebAssembly nie da się przejść testu.
* Solver WASM z repozytorium liczy ok. 75 tys. hashy/s na wątek, a strona uruchamia do 4 Web Workerów na
  rozłącznych zakresach licznika. Solver w C przyjmuje licznik do 9 cyfr, stąd limit `difficulty` ≤ 6.

### Budowanie WASM od nowa (opcjonalnie)

Gotowe `htdocs/pow/pow_wasm.*` pochodzą z repozytorium. Źródła są w `wasm-src/`. Kompilacja wymaga
emscripten (instrukcja z repozytorium):

```bash
cd wasm-src
emcc get_pow_solution.c sha-256.c -s EXPORTED_FUNCTIONS='["_get_pow_solution","_malloc","_free"]' -s EXTRA_EXPORTED_RUNTIME_METHODS='["cwrap","getValue"]' -o ../htdocs/pow/pow_wasm.js -O3
```

Nowsze wersje emscripten mogą wymagać `EXPORTED_RUNTIME_METHODS` i eksportu `HEAPU32`. Po przebudowaniu
uruchom `tests/WasmCompatTest.php`.

## Licencja

Pliki z [pow-php-wasm-demo](https://github.com/shenzhu2/pow-php-wasm-demo) (`htdocs/pow/pow_wasm.*`,
`wasm-src/get_pow_solution.c`) są na licencji **AGPL-3.0** (pełny tekst w
`LICENSE-pow-php-wasm-demo.txt`). `sha256.js` (Chris Veness) jest na licencji MIT (nagłówek pliku),
a `sha-256.c/h` pochodzą z [amosnier/sha-2](https://github.com/amosnier/sha-2), więc licencję sprawdź
w tamtym repozytorium. Udostępniając tę aplikację publicznie, trzeba spełnić warunki AGPL,
w tym udostępnić kod źródłowy, który zawiera katalog `wasm-src/`.
