# OIDC sign-in for YOURLS

Adds a "Sign in with Kanidm" button above the YOURLS login form. The password form, login cookies and API
tokens keep working as before. Plain PHP: no Composer and nothing to install in the official `yourls` image.

It uses the authorization code flow with PKCE (S256) and checks the ID token's signature (ES256 or RS256),
issuer, audience, expiry and nonce. Only listed people get in, each paired with an existing YOURLS account.

## Setup

1. **Kanidm**, as idm_admin (replace `<your group>` with a group you are in):
   ```bash
   kanidm system oauth2 create yourls "YOURLS" https://pabs.lol
   kanidm system oauth2 add-redirect-url yourls https://pabs.lol/admin/
   kanidm system oauth2 set-landing-url yourls 'https://pabs.lol/admin/?oidc=login'
   kanidm system oauth2 update-scope-map yourls <your group> openid email profile
   kanidm system oauth2 show-basic-secret yourls
   ```
   The redirect URL must match exactly, including the last slash.
   The landing URL is where the YOURLS tile in Kanidm goes; the site root is forbidden on purpose.
2. **1Password**: add these fields to the `YOURLS` item in the `pablo` vault. The deploy fails if one is missing.
   - `YOURLS_OIDC_CLIENT_SECRET`: the secret from the last command
   - `YOURLS_OIDC_ALLOWED_EMAILS`: your email in Kanidm
   - `YOURLS_COOKIEKEY`: a long random string, from `openssl rand -hex 32`
3. **Deploy**, then activate *OIDC sign-in* in YOURLS under Manage Plugins.
4. The cookie key changes the API token once. Copy the new one from YOURLS > Tools into `YOURLS_API` in
   1Password and deploy again.

## Pairing with YOURLS accounts

Everyone you list signs in as your existing account (`YOURLS_USER`), with the same links and API token as with
the password. To pair someone with another YOURLS account, add `=username`:

```text
YOURLS_OIDC_ALLOWED_EMAILS=me@example.com, friend@example.com=editor
```

The account must already exist in YOURLS (`$yourls_user_passwords` in `user/config.php`); the plugin never creates
one. If a paired account doesn't exist, Kanidm sign-in turns off and the admin page says why.

## Settings

| Variable | Default | |
| --- | --- | --- |
| `YOURLS_OIDC_ISSUER` | | `https://<kanidm>/oauth2/openid/<client id>` |
| `YOURLS_OIDC_CLIENT_ID` | | |
| `YOURLS_OIDC_CLIENT_SECRET` | | |
| `YOURLS_OIDC_ALLOWED_EMAILS` | | Separated by commas or spaces, each optionally `=username` |
| `YOURLS_OIDC_ALLOWED_SUBJECTS` | | Same, with `sub` values: they never change, unlike an email. A refused one is written to the log |
| `YOURLS_OIDC_USER` | first YOURLS user | The account for people without `=username` |
| `YOURLS_OIDC_SCOPES` | `openid email profile` | |
| `YOURLS_OIDC_LABEL` | `Sign in with Kanidm` | Button text |

Add `_FILE` to any name to read the value from a file instead (Docker secrets).

## Good to know

- Logging out of YOURLS does not log you out of Kanidm, which has no logout endpoint for apps to call.
- Removing someone from the list stops new sign-ins. A login they already have lasts up to 7 days;
  change `YOURLS_COOKIEKEY` to end every login at once (this also changes the API token).
- If sign-in fails, the reason is in `docker logs yourls`, on lines starting with `YOURLS OIDC:`.
