# Security Runbook — operator actions

**Applies to**: the `004-security-hardening` release
**Audience**: whoever has SSH access to the production host
**Status of the code side**: done and tested. Everything below needs a human on the server.

Nothing in this document can be done from the repository. It is the honest remainder
of the security work — the parts that are configuration on a machine, not code.

---

## 0. Read this first — three things break on deploy if you skip them

This release changes three defaults. Each is correct, and each has a consequence you
should meet on purpose rather than by surprise.

| What changes | Consequence if you do nothing | Fix |
|---|---|---|
| `DEV_PANEL_ENABLED` defaults to **false** | **The `/dev` panel disappears.** Your deploy button, env editor and log viewer all return 404. | §3 |
| `SESSION_SECURE_COOKIE` now follows `APP_URL`'s scheme | Nothing. On `http://` it stays off; it turns itself on when you set `APP_URL=https://`. | §1 |
| The seeder has no fallback admin password | `php artisan db:seed` fails instead of silently creating a known account. | §2 |

**Order matters.** Do §1 before deploying.

> **Incident, 27 July.** An earlier version of this release defaulted
> `SESSION_SECURE_COOKIE` to true whenever `APP_ENV=production`. The host had no
> certificate, so browsers discarded the `Secure` session cookie sent over HTTP and
> every login returned **419** — no session, so CSRF could not match. The dev panel
> was simultaneously 404 by the same release, so the only recovery path was SSH.
>
> Immediate remedy, if you hit it on an older checkout:
>
> ```bash
> cd /var/www/app/laravel
> echo 'SESSION_SECURE_COOKIE=false' | sudo -u www-data tee -a .env
> sudo -u www-data php artisan config:cache
> ```
>
> The default is now derived from `APP_URL`'s scheme, so it cannot recur.

---

## 1. TLS — the one genuinely urgent item

The site currently serves everything over plaintext HTTP. Verified on
2026-07-26: port 443 refused connections, and the session cookie came back with no
`Secure` flag. Every sign-in, session cookie and password-reset link crosses the
network in the clear.

```bash
sudo apt install -y certbot python3-certbot-nginx
sudo certbot --nginx -d simadminzco.coursinity.com --redirect
```

`--redirect` installs the HTTP→HTTPS redirect, so no separate nginx edit is needed.

Then in `laravel/.env`:

```env
APP_URL=https://simadminzco.coursinity.com
SESSION_ENCRYPT=true
```

Do **not** add `SESSION_SECURE_COOKIE`. Leaving it unset makes it follow `APP_URL`, so
it switches on by itself with the line above — and cannot strand you if the certificate
is ever removed or the domain changes.

`SESSION_ENCRYPT` does need setting explicitly: the config default is `true`, but the
existing `.env` on this deployment carries `SESSION_ENCRYPT=false` (inherited from the
old template), and an explicit value always wins. Until you change it, session payloads
are stored unencrypted — the audit's HIGH-05 is still open on the server even though the
code default is now correct.

```bash
cd /var/www/app/laravel
sudo -u www-data php artisan config:cache
```

`APP_URL` matters beyond cosmetics now: `config/cors.php` derives the single allowed
cross-origin from it. Leaving it as `http://…` after installing the certificate means
cross-origin requests are matched against the wrong scheme.

**Verify:**

```bash
curl -sI https://simadminzco.coursinity.com/login | grep -iE 'HTTP/|strict-transport'
curl -sI http://simadminzco.coursinity.com/login | grep -i location   # expect an https:// redirect
```

Renewal is automatic via certbot's timer. Confirm with `systemctl list-timers | grep certbot`.

---

## 2. Rotate the administrator password

The password `admin12345` was committed to this repository and is in its git history
permanently. The seeder no longer falls back to it, but that does not change any
account already created with it.

**How the next one gets caught.** Nothing in the project would have noticed this
commit at the time. `./check.sh secrets` now scans every tracked file for
provider-shaped keys and quoted credential literals, and CI runs it on every push
(`scripts/scan_secrets.py`). It deliberately does not scan history — history is
immutable and documented here; what the scan prevents is the next commit. A hit is
silenced by rotating the value, or, when it is genuinely a false positive, by
`secret-scan:allow` on the line or an entry in `scripts/secret-scan-allow.txt`.

**The local `laravel/.env` in this checkout still had `ADMIN_PASSWORD=admin12345`
when this release was prepared. Assume the production host does too until you have
checked.**

```bash
cd /var/www/app/laravel
grep '^ADMIN_' .env          # look before you change anything
```

Rotate:

```bash
NEW_PW="$(openssl rand -base64 24)"
echo "Store this in your password manager now: $NEW_PW"

sudo -u www-data php artisan tinker --execute="
\$u = App\Models\User::where('email', 'ADMIN_EMAIL_HERE')->firstOrFail();
\$u->password = Illuminate\Support\Facades\Hash::make('$NEW_PW');
\$u->save();
echo 'rotated', PHP_EOL;
"
```

Then update `ADMIN_PASSWORD` in `.env` to match (it is only read at seeding time, but
leaving a stale value there is how the next person gets misled), and `chmod 600 .env`.

**Also rotate the Gemini API key** if there is any chance it has been exposed — it has
only ever been sent over the server's own loopback, never to a browser, so this is
precautionary rather than urgent. Rotate in Google AI Studio, then either edit the
agent's `.env` directly or use the dev panel's env editor once §3 is done.

---

## 3. Re-enable the developer panel (or decide not to)

The panel's sign-in form used to be served to the whole internet. It is now not
registered at all unless you opt in.

Decide which you want:

**Option A — leave it off.** Deploys still happen: `deploy.sh` runs from cron every
minute and picks up new commits on `main` by itself. You lose the "Deploy now"
button, the env editor and the log viewer, all of which you can do over SSH. This is
the safest option and costs you nothing but convenience.

**Option B — turn it on, restricted to your address.**

```bash
curl -s ifconfig.me    # your current public address
```

In `laravel/.env`:

```env
DEV_PANEL_ENABLED=true
DEV_PANEL_ALLOWLIST=YOUR.IP.HERE
DEV_PANEL_IDLE_MINUTES=30
```

```bash
sudo -u www-data php artisan config:cache
```

Note that the panel session is now bound to the address and browser it was created
from and expires after 30 idle minutes, so a dynamic home IP means signing in again
when it changes. If your address changes often, `DEV_PANEL_ALLOWLIST` accepts a
comma-separated list.

**Verify:**

```bash
curl -s -o /dev/null -w '%{http_code}\n' https://simadminzco.coursinity.com/dev/login
# Option A -> 404.  Option B from an allowed address -> 200.  Option B from elsewhere -> 404.
```

Every sign-in, sign-out, refusal and config change is now written to
`laravel/storage/logs/dev-audit.log`. It records key *names* for env changes, never
values.

---

## 4. Introduce the agent shared secret

The assessment service had no authentication at all; its only protection was the
loopback bind. It now accepts a shared secret — and **enforces it only once you set
it**, precisely so that this step cannot cause an outage.

**Order matters, because Laravel and the agent restart at different moments.**

```bash
SECRET="$(openssl rand -base64 48)"

# 1. Laravel FIRST — it starts sending the header while the agent still ignores it.
cd /var/www/app/laravel
echo "AGENT_API_KEY=$SECRET" | sudo -u www-data tee -a .env > /dev/null
sudo -u www-data php artisan config:cache

# 2. Agent SECOND — it starts requiring the header, which Laravel is already sending.
cd /var/www/app
echo "AGENT_API_KEY=$SECRET" | sudo tee -a .env > /dev/null
sudo chmod 600 .env
sudo systemctl restart legal-agent
```

Doing it the other way round returns 401 to the dashboard until Laravel catches up.

**Verify:**

```bash
curl -s -o /dev/null -w 'health (expect 200): %{http_code}\n'    http://127.0.0.1:8090/health
curl -s -o /dev/null -w 'no key (expect 401): %{http_code}\n'    http://127.0.0.1:8090/missions
sudo journalctl -u legal-agent -n 20 | grep -i 'access control'   # expect ACTIVE
```

If the journal says `INACTIVE`, the agent has no key and is serving everyone —
recheck step 2.

---

## 5. Verify and narrow the `www-data` sudo rule

**This one is unverified and needs you to look.**

The application shells out to `sudo -n systemctl restart legal-agent` and
`sudo -n journalctl -u legal-agent`, so `www-data` has passwordless sudo for
something. The exact rule is recorded nowhere — not in this repository, not in the
deployment guide. The security audit asserted it is a broad wildcard permitting
privilege escalation via `systemctl edit`, but it never actually read the sudoers
file, so treat that as a hypothesis rather than a finding.

Check what is really granted:

```bash
sudo -l -U www-data
sudo grep -rn www-data /etc/sudoers /etc/sudoers.d/
```

If it grants `/usr/bin/systemctl` broadly, the audit's concern is real and worth
fixing, because `systemctl edit` lets you rewrite a unit's `ExecStart` and then run
it as root. Replace it with exactly what the application uses and nothing more:

```
# /etc/sudoers.d/legal-agent   (edit with: sudo visudo -f /etc/sudoers.d/legal-agent)
www-data ALL=(root) NOPASSWD: /usr/bin/systemctl restart legal-agent
www-data ALL=(root) NOPASSWD: /usr/bin/systemctl status legal-agent
www-data ALL=(root) NOPASSWD: /usr/bin/systemctl is-active legal-agent
www-data ALL=(root) NOPASSWD: /usr/bin/journalctl -u legal-agent *
```

```bash
sudo visudo -c        # syntax check before you log out
```

Then confirm the panel's restart button and log viewer still work, if you enabled it.

Whatever you find, **write it down here** — the reason this section exists is that
nobody could tell from the repository what the server actually permits.

---

## 5b. Confirm the production PHP version

Not a security issue, but it was found while wiring up CI and it can break a deploy,
so it belongs here.

`composer.lock` as committed on 19 July required **PHP >= 8.4.1** — Symfony 8.1
components had been resolved into it — while `composer.json` declares `^8.3` and
`docs/DEPLOYMENT.md` provisions `php8.3-fpm`. Those three disagreed. The cause is
ordinary: whoever ran `composer update` had a newer PHP locally than the server, and
composer resolved for their machine.

The lock has now been re-resolved against a pinned `config.platform.php = 8.3.0`, so it
installs on 8.3 **and** on anything newer, and CI tests both. But confirm what the
server actually runs:

```bash
php -v
```

- **If it reports 8.4 or newer**: deploys have been fine and `docs/DEPLOYMENT.md` is
  simply out of date. Nothing to do; the new lock still installs.
- **If it reports 8.3**: `composer install` in `deploy.sh` has been failing since
  19 July, meaning the server has been running whatever `vendor/` it had before then.
  Check `/var/www/deploy.log` for the failures, then redeploy — the new lock will
  install cleanly.

Either way, keep the platform pin. Without it the next `composer update` from a
developer machine will raise the floor again, silently.

---

## 6. Post-deploy verification

```bash
# TLS and headers
curl -sI https://simadminzco.coursinity.com/login | grep -iE 'strict-transport|x-frame|nosniff|referrer|content-security'

# Cookies now marked Secure
curl -sI https://simadminzco.coursinity.com/login | grep -i 'set-cookie'

# No wildcard cross-origin grant
curl -sI -H 'Origin: https://evil.example.com' https://simadminzco.coursinity.com/api/admin/status | grep -i access-control

# Route map no longer advertises the panel
curl -s https://simadminzco.coursinity.com/login | grep -c '"dev\.'     # expect 0

# CSRF still enforced (it always was — this confirms nothing regressed)
curl -s -o /dev/null -w '%{http_code}\n' -X POST -d 'email=a@b.c&password=x' \
  https://simadminzco.coursinity.com/login                              # expect 419

# Services healthy
systemctl status legal-agent legal-scheduler --no-pager
```

Then sign in and open every dashboard tab **with the browser console visible**. Expect
zero Content-Security-Policy violations. If you see any, set `CSP_ENABLED=false` in
`laravel/.env`, run `php artisan config:cache`, and report what was blocked — that
switch disables only the policy header and leaves the other four security headers in
place.

---

## 7. What this release deliberately did not change

An external audit reported 25 findings. Nine were verified as **not defects**, and
they were left alone on purpose. If a future audit re-raises them, this is the record:

| Reported | Reality |
|---|---|
| Missing CSRF protection | Present. `POST /login` without a token returns 419. Adding it twice would break authentication. |
| No rate limiting on login / dev login | Both throttled already — Breeze's 5-attempt limiter and `throttle:10,1`. |
| Dev panel exposes API keys and DB/AWS credentials | It masks every secret to `••••••••`+last 4, and its editable-key allowlist contains no database or cloud credentials at all. |
| Email header injection via subject prefix | Symfony's mailer encodes CR/LF into a folded encoded-word. Not exploitable. |
| Command injection via `Process::run()` | Array-form arguments, no shell. |
| IDOR on `/sessions/{id}/history` | The production path never populates that store — `AgentClient::evaluate()` sends no session id. |
| Predictable `Math.random()` session IDs | Only in the standalone demo page, which is served by the loopback-bound agent and is not the production frontend. Hardened anyway, as it was cheap. |
| Unbounded in-memory PII growth | Same store as above; never written to in production. |
| `.gitignore` naming a credentials file | That is the file being correctly excluded, not a leak. |

Two audit findings were **understated** and were treated as more serious than reported:

- **Prompt injection** was rated Medium. It was verified exploitable end to end: a
  reply reading essentially "thanks, done" plus a forged instruction block scored
  **95/100 and passed**. That is grade forgery on an assessment product, and it was
  the highest-priority item in this release.
- **The dependency advisories** named two packages that had none. The four real
  advisories were in a transitive HTTP client, plus one more in a build tool.

---

## 8. Known follow-ups, not done here

- **Agent key enforcement is conditional.** An operator who never sets `AGENT_API_KEY`
  gets today's behaviour and a startup warning. Make it unconditional in a later
  release, once every environment is known to be configured.
- **The tracked `venv/` is broken** — its symlinks point at Python 3.14 while its
  packages are 3.12 builds, and it contains no pytest. It should not be a tracked
  directory, and pytest belongs in a dev requirements file.
- **Historical assessment results were forgeable.** Nothing in the system records
  whether anyone actually did it. Whether to re-examine past trainee results is a
  judgement call for whoever owns the training programme.
