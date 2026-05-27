# superpower-query — Conventions

Personal Laravel package: cache + Meilisearch + DB fallback query layer. `SuperPowerQuery` fluent builder + `SuperPowerModel` trait + global `cache_key()` helper.

## PHP / Laravel Style (litera de lege)

- **Tabs** pentru indentare.
- **Allman braces**: opening brace pe propria linie pentru clase, metode, control structures.
- **Blank lines**: una înainte de `if`, `foreach`, `return`; ZERO după `{` sau înainte de `}`.
- **PHPDoc obligatoriu** pe fiecare metodă: summary imperativ, `@param` per parametru, `@return` cu tip complet.
- **Method visibility order**: `public` → `protected` → `private`.
- **Laravel helpers** peste PHP native: `Str::*`, `Arr::*`, `filled()`/`blank()`, `abort_if`, `throw_if`, `collect()->...`. Strict consistency rule — nu mix-uiește paradigme în același fișier.
- **Flat code**: early returns, fără `else` după `return`.

## Architecture: 3 forme `Model::cache(...)`

`SuperPowerModel::cache()` e polimorfic după argumente:

| Apel | Returnează | Pentru |
| --- | --- | --- |
| `Model::cache()` (no args) sau `cache(scope: $owner)` | `TaggedCache` repository | `->rememberForever('key', fn() => ...)`, `->flush()`, `->forget(...)` |
| `Model::cache(key: 'prefix')` (no callback) | `SuperPowerQuery` fluent | Lists/search via Meilisearch: chain `->query()->where()->orderBy()->paginate()`. Cache key auto-derivat din facets/sorts/term/page |
| `Model::cache(key: 'prefix', callback: fn() => ...)` | Cached Eloquent value | Show / counter / `count()` — TTL default 1h (override cu `ttl:`) |

**Întotdeauna named arguments**, în ordinea **`scope:` → `key:` → `ttl:` → `callback:`** (callback last pentru că e multi-line). Niciodată inline pentru forma cu callback.

## Cache Key Convention

Format: `{tag}:{context}:{action}` separat cu `:` (idiomatic Redis).

- `{tag}` = cache tag-ul modelului (snake_case plural: `users`, `tickets`, `xvideos`).
- `{context}` = pagina/locul (`index`, `show`, `sidebar`, `switcher`). Omis dacă cheia e globală pe tag.
- `{action}` = ce e cached (`list`, `counter`, `options`, `chart`, `stats`).

Exemple: `tickets:index:list`, `tickets:show:thread`, `users:counter`, `xvideos:videos:options:channels`.

## Cache Key with Payload

`cache_key($prefix, $payload = null)` adaugă MD5 hash al `$payload` la prefix. Pass `$payload` doar când valoarea variază (filters, search, page). Skip pentru chei stabile.

**Nu include `user_id` / `site_id` în `$payload` dacă scope-ul e același model** — `cache(scope: $user)` deja izolează entry-ul sub tag-ul `user:{id}`.

## Meilisearch Facets — Reguli

`SuperPowerQuery` (forma fără `callback`) traduce `->where*()` la facets engine-level Meilisearch:
- **`->where()`** — equality (skip pe blank, dar bool `false` IS applied)
- **`->whereIn()`** — `col IN [...]` (skip pe blank array)
- **`->whereMapped()`** — UI value → engine value (skip dacă input nu e cheie în map)
- **`->whereInMapped()`** — UI value → listă de engine values (wrap scalar implicit dacă nu e cheie în map)
- **`->whereResolved()`** — equality cu resolver closure (skip pe blank input)
- **`->whereBetween()`** — date range
- **`->whereRaw()`** — raw Meilisearch filter expression (blochează DB fallback)
- **`->when()` / `->unless()`** — conditional facet chaining
- **`->secure()`** — Eloquent re-scope (defense-in-depth, NU afectează `->total()`)

**Filtre care afectează result set MUST fi facets** — `->total()` reflectă doar facets engine-level. Filtre în `->query()` closure sau `->secure()` nu schimbă `->total()`.

## DB Fallback

Când Meilisearch pică (CommunicationException / TimeOutException / ApiException 5xx), un circuit breaker Redis (TTL 60s) trip-uie și query-ul cade pe Eloquent. Fallback results cached sub aceeași cheie cu TTL 60s.

**`whereRaw()` blochează fallback** — nu există echivalent Eloquent portabil.

Full-text pe fallback: opt-in via `#[Scope] fallbackSearch` pe model.

## Contributing / Local Dev

- `composer install` apoi `composer test` (Pest + Orchestra Testbench cu Scout `database` driver).
- Smoke test confirmă autoload + determinism `cache_key()`.
- Commit messages: `feat(query): ...`, `fix(query): ...`, `docs(query): ...`.

---

Personal toolkit — no support guarantees.
