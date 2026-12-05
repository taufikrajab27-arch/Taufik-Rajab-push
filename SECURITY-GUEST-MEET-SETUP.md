# Google Authenticator and guest meeting setup

## Database

For an existing deployment, select the same database used by the app (`MYSQLDATABASE` on Railway) in the SQL console and run `database-migration-security-guest-meet.sql` exactly once before deploying the updated PHP files. The migration is intentionally not idempotent.

Fresh installations should use the current `database.sql` schema. The Railway first-run import (`railway-import.sql`) also includes the new fields and guest-join table.

## Authenticator encryption key

Set `TOTP_ENCRYPTION_KEY` in the hosting provider's environment variables to a stable, private 64-character hexadecimal value. Generate one with PHP:

```sh
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Keep the key in a secure backup. Do not commit it or put it in a public file. Losing or changing it makes enrolled authenticator secrets unreadable; users will need an administrator-assisted reset. Two-factor authentication is optional and can be enabled by each user from **Keamanan akun** on the dashboard. Enrollment displays a secret to enter manually in Google Authenticator; the user must verify a generated code before 2FA is enabled. Password and Google OAuth sign-ins both require the current code when enabled.

## Guest meeting links

When creating a meeting, choose either direct admission or host approval. Share the generated guest link only with the intended participants: it is a bearer invitation and anyone holding it can request entry. Guests provide a display name and do not need an EduStream account. Guest identities are restricted to meeting routes and are removed on exit, denial, meeting end, or after one day.
