# Todo app

Minimal HTTP todo API. Todos persist in a JSON file (`var/todos.json`). Shows routing, middleware, JSON responses, and tests. Flat layout, no `phel-config.php` (auto-detected).

## Run

```bash
composer install
./vendor/bin/phel test
php -S localhost:8000 -t public
```

## Endpoints

| Method | Path | Body | Returns |
|--------|------|------|---------|
| GET | `/todos` | - | `{:todos [...]}` |
| POST | `/todos` | `{"title":"..."}` | `{:id N :title "..."}` |
| GET | `/todos/{id}` | - | `{:id N :title "..."}` or 404 |
| DELETE | `/todos/{id}` | - | 204 |

## Files

```
composer.json              # phel-lang/phel-lang only
public/index.php           # sets TODO_DB, then \Phel::run bootstraps and runs the entry ns
src/store.phel             # JSON-file-backed CRUD
src/handlers.phel          # request to response fns
src/routes.phel            # route tree + app-handler
src/entry.phel             # build request, call handler, emit response
tests/handlers_test.phel
tests/store_test.phel
```

## Design notes

- `php -S` runs every request from a fresh state, so an atom would forget todos. The store reads and writes `var/todos.json` (path in `TODO_DB`, set in `public/index.php`; git ignores `var/`).
- Handlers read `(or (get request :parsed-body) {})`; production would add a JSON-decode middleware.
- Route tree is data, no macros at call site.
- Middleware logs method and status per request to stderr, so response bodies stay JSON.
