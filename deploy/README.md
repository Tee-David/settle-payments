# Deploying to a Linux server

The `deploy` job in `.github/workflows/ci.yml` ships `main` to one Ubuntu server after the tests
pass. It is skipped until the repository has the settings below.

## What the server needs

- Ubuntu 24.04 with PHP 8.3 (fpm, mysql, mbstring, intl, curl), MySQL 8 and nginx.
- A `deploy` user that owns `/var/www/settle` and is in the `www-data` group.
- One line in sudoers, so a release can reload PHP and nothing else:
  `deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.3-fpm`
- `/var/www/settle/shared/.env` with the production settings (`APP_ENV=production`,
  `APP_DEBUG=false`, the database and the provider keys). It never goes into Git.
- MySQL must allow the ledger's append-only triggers to be created by the migration. With binary
  logging on (the default), run once as an admin: `SET PERSIST log_bin_trust_function_creators = 1;`
  Then give the app's own user `SELECT, INSERT` only on `ledger_entries`, so even a stolen app
  password cannot rewrite money history.
- `nginx.conf` from this folder, then TLS with certbot.
- The two systemd units from this folder, for the queue worker and the scheduler. The scheduler
  runs `webhooks:retry`, `payments:reconcile` and `ledger:check`. Send the app's error log to your
  alerts, because each of those logs an error when money does not add up.

## Repository settings

| Kind | Name | Value |
| --- | --- | --- |
| Variable | `DEPLOY_HOST` | The server's address |
| Variable | `DEPLOY_USER` | `deploy` |
| Secret | `DEPLOY_SSH_KEY` | A private key that only the `deploy` user accepts |
| Secret | `DEPLOY_KNOWN_HOSTS` | The output of `ssh-keyscan <host>`, checked by hand once |

## What a release does

`release.sh` unpacks the build into `releases/<sha>`, links the shared `.env` and `storage`, runs
migrations, caches config and routes, switches the `current` link in one step, reloads PHP-FPM and
restarts the queue workers. It then calls `/up`. If that fails, it switches back to the release
that was live before and the job fails. The five newest releases are kept for rollback by hand:

```sh
ln -sfn /var/www/settle/releases/<sha> /var/www/settle/current.next
mv -T /var/www/settle/current.next /var/www/settle/current
sudo systemctl reload php8.3-fpm && php /var/www/settle/current/artisan queue:restart
```
