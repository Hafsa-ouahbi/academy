# Central Host Integration and .env Setup

This document describes how the `academy_geek` app connects to a central host system (often referenced in comments as `mylionsgeek`) and how to configure the `.env` file for that integration.

## What is implemented ??

The project integrates with a central host for:
- authentication and login flow
- reading users, roles, classes, coaches and students
- fetching avatars

Key implementation points:
- `AuthController::login()` redirects users to the central host login URL
- `AuthController::loginCallback()` kiyakhod wahed l callback code and exchanges it for a token
- `App\Models\User` and `App\Models\Central\*` read the central database directly through the `central` connection (`CENTRAL_DB`). This connection is read-only, and academy keeps no copy of users or classes
- Every user or class id stored in academy (`created_by`, `student_id`, `class_id`...) is a central id
- `GetAvatarsService` calls the central host API with `CLIENT_SECRET` in the `x-api-key` header
- Academy has no password login. The Fortify routes are disabled in `AppServiceProvider`
- Accounts suspended in mylionsgeek (`account_state` other than 0) cannot log in, and `EnsureAccountIsActive` ends the sessions they already have

## Required `.env` variables

These values are used by the academy app to talk to the central host.

```env
APP_URL=http://127.0.0.1:8001

CENTRAL_HOST_URL=http://127.0.0.1:8000/
CENTRAL_HOST_AUTH=/auth/academy
CENTRAL_HOST_TOKEN=/api/academy/token
CLIENT_SECRET=YOUR_SECRET_KEY

# Absolute path of the mylionsgeek SQLite file
CENTRAL_DB=/path/to/mylionsgeek/database/database.sqlite
```

> Important:
> - `CENTRAL_HOST_AUTH` and `CENTRAL_HOST_TOKEN` khass darori ybdaw b `/` (la route khassha tbdaw b slash).
> - `CLIENT_SECRET` khass ykoun nafs value li f `.env` dyal `mylionsgeek`.
> - `APP_URL` khass ykoun `http://127.0.0.1:8001` li huwa `academy`, u `CENTRAL_HOST_URL` khass ykoun `http://127.0.0.1:8000/` li huwa `mylionsgeek`.

### Port assignment for local development

To keep `mylionsgeek` on port `8000` and `academy` on port `8001`, use these values:

- `APP_URL=http://127.0.0.1:8001`
- `CENTRAL_HOST_URL=http://127.0.0.1:8000/`

If you run the apps with Laravel's built-in server:

```bash
# academy app
php artisan serve --host=127.0.0.1 --port=8001

# central host (mylionsgeek) in its own repo or service
php artisan serve --host=127.0.0.1 --port=8000
```

> Note: The central host code is not included in this workspace, so ensure the separate `mylionsgeek` app is started on port `8000` before testing login and sync flows.

### Variable explanations

- `APP_URL`
  - The URL where the academy app is served.
  - Example: `http://127.0.0.1:8001`

- `CENTRAL_HOST_URL`
  - The base URL of the central host system li howa `mylionsgeek`.
  - Example: `http://127.0.0.1:8000/`

- `CENTRAL_HOST_AUTH`
  - The central host login/auth endpoint path.
  - Khass tbdaw b `/`.
  - Example: `/auth/academy`
  - Used by `AuthController@login()` to build the redirect URL.

- `CENTRAL_HOST_TOKEN`
  - The token exchange endpoint path.
  - Khass tbdaw b `/`.
  - Example: `/api/academy/token`
  - Used by `AuthController::loginCallback()` to exchange the callback code.

- `CENTRAL_DB`
  - Absolute path of the mylionsgeek SQLite database.
  - Academy only reads it, so both apps must run on the same server.

- `CLIENT_SECRET`
  - Shared secret used for central host requests.
  - Khass ykoun nafs value li f `.env` dyal `mylionsgeek`.
  - Sent in the `x-api-key` header for all calls to central host endpoints.

## Login flow

- Hna l academy katsift request l central host (`mylionsgeek`) bach tverify l user w tjib token.

1. User opens `/login`.
2. `AuthController@login()` yredirecti l:
   `CENTRAL_HOST_URL + CENTRAL_HOST_AUTH`
3. mylionsgeek kay authenticate l user.
4. central host kayrj3 lik `/callback/{code}`.
5. `AuthController::loginCallback($code)` kayb3at request l:
   `CENTRAL_HOST_URL + CENTRAL_HOST_TOKEN`
   m3a headers:
   - `x-api-key: CLIENT_SECRET`
   - `code: {code}`
6. central host kay3tik token m3a user details.
7. l app kat9elleb 3la l user f central database b `central_id` w katloginih. Academy ma katcreer w ma katupdate walo f `users`.
8. Ila kan l compte suspended (`account_state` machi 0), kayrj3 403 w ma kaydkholch.


## Local setup example

1. Copy the example env file:
   ```bash
   cp .env.example .env
   ```

2. Set the required values:
   - `APP_URL`
   - `CENTRAL_HOST_URL`
   - `CENTRAL_HOST_AUTH`
   - `CENTRAL_HOST_TOKEN`
   - `CLIENT_SECRET`
   - `CENTRAL_DB`

3. Generate the application key:
   ```bash
   php artisan key:generate
   ```

4. Configure database settings (`DB_CONNECTION`, `DB_DATABASE`, etc.).

5. Run migrations:
   ```bash
   php artisan migrate
   ```

6. Start the app and central host services.

## Upgrading a database that still has local ids

Older versions stored local user and class ids. `2026_12_07_110000_remap_local_ids_to_central_ids` converts them to central ids before the later migrations drop the local mapping.

1. Back up the academy database.
2. Run `php artisan down` **before** deploying the new code. Old sessions hold local ids, and the new code would read them as central ids.
3. Deploy the code, then run `php artisan migrate --force`. This also clears the database sessions, so everybody logs in again. If `SESSION_DRIVER` is not `database`, clear that session store yourself before step 4.
4. Run `php artisan up`.

If some rows have no central id, the migration stops and lists them without changing any id. Stay in maintenance mode, fix or remove those rows, then run it again.
