# Authentication and access setup

## Database and backend

1. Import `database/ceb_uva_ams.sql` into the MySQL database configured in `backend/.env`.
2. In `backend`, run `composer install`, copy `.env.example` to `.env`, set `APP_KEY` with `php artisan key:generate`, then run:

   ```sh
   php artisan migrate
   php artisan db:seed
   ```

   The auth migration expects the canonical schema and adds scoped-auth columns
   and permissions. `InitialAdminSeeder` creates a province-scoped Admin only if
   the import did not already provide an active Admin. When it creates one, it
   prints a random temporary password once; deliver it securely and change it
   on first sign-in.

3. Configure the web server and database, then run `php artisan serve` for local
   development. Do not expose Laravel's development server in production.

## Frontend

In `frontend`, run `npm install` and `npm start`. The default development API
uses `http://localhost:8000`; adjust `REACT_APP_API_BASE_URL` and Laravel's
`SANCTUM_STATEFUL_DOMAINS`, `CORS_ALLOWED_ORIGINS`, and `SESSION_DOMAIN` when
the frontend and API use different hostnames.

For production, serve both over HTTPS, set `APP_ENV=production` and
`APP_DEBUG=false`, set `SESSION_SECURE_COOKIE=true`, use a narrow
`CORS_ALLOWED_ORIGINS` list, and configure the session cookie domain to the
trusted application domain. Never use wildcard origins with credentialed
cookies. Use a private, secret-managed bootstrap Admin username and email.

## Sign-in and password recovery

Sign-in is restricted to the case-insensitive email in
`AUTH_ALLOWED_LOGIN_EMAIL`. The example environment file sets this to the
bootstrap developer account; keep it aligned with the bootstrap Admin email on
a fresh install. An empty value disables sign-in for every account. This
restriction does not block password recovery: any registered user can request
a reset link from `/forgot-password`.

Password reset delivery uses Gmail SMTP by default. Set `MAIL_USERNAME` to the
Gmail/Google Workspace sender address and `MAIL_FROM_ADDRESS` to that same
address. For a personal Gmail account, enable 2-Step Verification and create an
App Password; put that value in `MAIL_PASSWORD` (not the normal account
password). The server uses `smtp.gmail.com` on port `587` with SMTP. Keep the
App Password only in the server's ignored `.env` or secret manager; never
commit it or send it in chat. Set `FRONTEND_URL` to the externally reachable
frontend address so the emailed reset link opens the reset form. After changing
mail settings on a server with cached configuration, run
`php artisan config:clear` (then rebuild the production config cache if used).

Do not set `MAIL_MAILER=log` for real deployments: that writes reset messages
to Laravel's log rather than delivering them, and the API now reports that
delivery is unavailable instead of claiming a reset email was sent.

If Gmail responds with `530 5.7.0 Authentication Required`, the running
backend did not authenticate with SMTP. Verify that `MAIL_USERNAME` is the
full Gmail address and `MAIL_PASSWORD` is that account's App Password in the
backend environment actually used by the API process. Then run
`php artisan config:clear` and restart the backend. Do not share the App
Password in logs or support messages.

## Roles and permissions

| Role | Actions | Scope |
|---|---|---|
| Admin | All currently implemented modules, user management, audit log, imports and exports | Province |
| CE | Read/create/edit records, approve network changes, read/export reports, view history | Province or assigned area |
| EE | Read/create/edit records, read/export reports | Assigned area |
| ES | Read/create/edit operational records | Assigned area or service centre |
| Draftsman | Drawing permissions are reserved; the drawings workspace is not implemented yet | Own records or assigned area |
| Guest | Read-only public summary | Public summary only |

Permissions are stored in `role_permissions` and seeded by `RolePermissionSeeder`.
The server obtains identity and role from the Sanctum session; browser-supplied
role values are not trusted. Existing legacy role accounts keep their records,
but their old role codes cannot sign in until an Admin assigns one of the six
supported roles. The auth migration revokes their personal access tokens.

The Admin settings module and Draftsman drawing workflow are not implemented
in this installation. The Draftsman dashboard is an explicit placeholder, and
the seeded drawing permissions do not grant access to any drawing API.

Public registration is available at `/register`. A registrant can request a
role, but is initially assigned only the Guest role and an unassigned scope.
They can view the public summary while an Admin reviews the request; they
cannot choose or grant their own role or access scope. Admin approval assigns
the role and scope. The account password is hashed before storage.

Admin-created users receive a random temporary password. Only its hash is
stored; the temporary value is returned once in the create/reset response. The
user must set a new password before opening any other protected endpoint.
First-login and registration passwords must be at least eight characters;
password recovery requires at least ten. Both require upper- and lowercase
letters and a number. Sign-in locks an account for fifteen minutes after five
failed attempts, and the API login route is rate limited.

## Local test accounts

The optional test seeder is restricted to `local` and `testing` environments:

```sh
php artisan db:seed --class=AuthTestUsersSeeder
```

It creates one example account for each supported role and prints each
temporary password once. Seed accounts require a password change just like
other generated accounts. Do not run this seeder on production data.

## Initial rollout

1. Back up the database and import the canonical schema.
2. Run the migration and role seeder.
3. Sign in as the bootstrap Admin, set a new password, and create named Admin
   accounts for operational use.
4. Reassign each preserved legacy account to a supported role and correct
   province/area/CSC scope. Verify inactive and out-of-scope access is denied.
5. In production, enforce HTTPS at the reverse proxy and set secure session
   cookies before enabling staff accounts.
