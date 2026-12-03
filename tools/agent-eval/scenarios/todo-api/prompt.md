Build a todo HTTP API in Phel with tests, in the current directory.

Phel is already installed with Composer: `./vendor/bin/phel` works and you have no network access.

The app must follow this contract exactly, because a script checks it:

- It is served from the project root with `php -S 127.0.0.1:<port> -t public`, so `public/index.php` is the entry point.
- `GET /todos` returns 200 and `{"todos": [...]}`, a JSON list of todos.
- `POST /todos` with the JSON body `{"title": "..."}` and `Content-Type: application/json` returns 201 and the new todo as `{"id": <integer>, "title": "..."}`.
- `GET /todos/{id}` returns 200 and the todo, or 404 when it does not exist.
- `DELETE /todos/{id}` returns 204.
- Every response body is JSON only, except the empty 204 body.
- Todos must survive between requests. `php -S` runs each request in a fresh PHP process, so keep them in a file inside the project.

Put Phel tests under `tests/` and make `./vendor/bin/phel test` pass.
