# LibrarianDB

A private catalog for books, records or anything else, kept in Google Sheets.
It is a rewrite of [LibrarianDB 0.3.3](https://sourceforge.net/projects/librariandb/) (2014, GPL-2.0):
the original was ~2,100 files on Xataface, MySQL and PHP 5. This one is about 1,300 lines of PHP 8.3 plus a stylesheet, with no dependencies.

What it keeps from the original:

- **Columns are not hard-coded.** The first non-empty row of the sheet is the header, and every header is a field.
  Add, rename, reorder or delete columns in the sheet and the app follows.
- Search, browse by category with counts (now any column that looks like a category), sorting, a detail page, add and edit.
- Covers: a column named like *Cover*, *Image* or *Thumbnail* holding image URLs, or, optionally, Open Library covers looked up by ISBN.

What changed:

- Google Sheets is the database. You can still edit everything in the sheet; the app is the nicer way to browse it.
- Nothing is public: every page needs a sign-in, with a password, OIDC (Kanidm), or both.
- Several sheets at once, each shown as its own collection.
- Gone: MySQL, Xataface, the users table, Amazon lookups and the Excel importer. Want borrower or due-date tracking? Add those columns.

## How columns are read

| Column | Used as |
| --- | --- |
| `Title` or `Name` (else the first column) | The item's title |
| Header contains cover, image, thumbnail, photo, artwork or poster | Cover image (if the cell is a URL) |
| Header contains `ISBN` | Cover from Open Library, when `LIBRARIAN_OPENLIBRARY_COVERS=true` |
| Short values that repeat (Genre, Format, Status, Audience...) | A filter in the sidebar, with counts |
| Cells like `Fiction, History` or `Soul; Funk` | Split into separate filter values |
| Header contains note, description, summary, comment, review or synopsis | Free text: never a filter, a textarea when editing |
| Header starts with `_`, or is listed in `LIBRARIAN_HIDDEN` | Hidden (still kept when editing) |

To pick the filters yourself instead, list them: `LIBRARIAN_FACETS=Genre,Format`.

Edits are written back to the sheet. If someone changed that row or the columns in the meantime, the save is refused and the form reloads with the current values, so nothing is overwritten by accident. Deleting rows is done in the sheet.

## Setup

1. **Google service account.** In Google Cloud, create a project, enable the *Google Sheets API*, create a service account and download a JSON key.
   Share each sheet with the service account's `client_email`: *Viewer* is enough to read, *Editor* is needed for add/edit.
   (A plain API key, `LIBRARIAN_GOOGLE_API_KEY`, also works for reading, but only for sheets shared as "anyone with the link".)
2. **Kanidm** (optional), as idm_admin:
   ```bash
   kanidm system oauth2 create librariandb "Library" https://library.lifeofpablo.com
   kanidm system oauth2 add-redirect-url librariandb https://library.lifeofpablo.com/oidc
   kanidm system oauth2 update-scope-map librariandb <your group> openid email profile
   kanidm system oauth2 show-basic-secret librariandb
   ```
3. **Secrets.** In 1Password, create the item `librariandb` in the `pablo` vault with these five fields
   (the deploy fails if any is missing, so create all of them; one you don't use can stay empty):
   - `LIBRARIAN_SHEETS`
   - `LIBRARIAN_GOOGLE_CREDENTIALS`: the key file as one line of base64 (`base64 -i key.json`)
   - `LIBRARIAN_PASSWORD_HASH`: from `password_hash()`, see `.env.example`
   - `LIBRARIAN_OIDC_CLIENT_SECRET`
   - `LIBRARIAN_OIDC_ALLOWED_EMAILS`

   The next deploy (docker.yml) writes them into the server's `.env` and starts the container.
4. Point `library.lifeofpablo.com` at the server. Traefik gets the certificate.

## Settings

All are environment variables. Non-secrets live in `docker-compose.yml`; the five secrets come from 1Password. Anything else can go in `librariandb/.env` on the server.

| Variable | Default | |
| --- | --- | --- |
| `LIBRARIAN_SHEETS` | | `Label=<id or URL>[#Tab]`, several separated by `;` |
| `LIBRARIAN_GOOGLE_CREDENTIALS` | | Service account JSON, raw or base64 |
| `LIBRARIAN_GOOGLE_CREDENTIALS_FILE` | | Or a path to the JSON file (mount it) |
| `LIBRARIAN_GOOGLE_API_KEY` | | Read-only alternative for link-shared sheets |
| `LIBRARIAN_URL` | `http://localhost:8080/` | Public URL; the OIDC redirect is `<URL>oidc` |
| `LIBRARIAN_TITLE` | `Library` | |
| `LIBRARIAN_ALLOW_EDIT` | `false` | Show Add and Edit (needs an Editor service account) |
| `LIBRARIAN_CACHE_SECONDS` | `300` | How long sheet data is cached; *Reload* fetches it now |
| `LIBRARIAN_FACETS` | auto | Columns to use as filters |
| `LIBRARIAN_HIDDEN` | | Columns to hide |
| `LIBRARIAN_OPENLIBRARY_COVERS` | `false` | Look up covers by ISBN (the browser asks covers.openlibrary.org) |
| `LIBRARIAN_PASSWORD_HASH` | | bcrypt hash from `password_hash()`; turns on password sign-in |
| `LIBRARIAN_PASSWORD` | | Plain password, if you'd rather (the hash is better) |
| `LIBRARIAN_OIDC_ISSUER` | | e.g. `https://idm.lifeofpablo.com/oauth2/openid/librariandb` |
| `LIBRARIAN_OIDC_CLIENT_ID` / `_CLIENT_SECRET` | | |
| `LIBRARIAN_OIDC_ALLOWED_EMAILS` | | Who may sign in (comma separated). OIDC is off until this or `_ALLOWED_SUBJECTS` is set |
| `LIBRARIAN_OIDC_ALLOWED_SUBJECTS` | | Allow by `sub` instead of email |
| `LIBRARIAN_OIDC_SCOPES` | `openid email profile` | |
| `LIBRARIAN_OIDC_LABEL` | `Sign in with SSO` | Button text |
| `LIBRARIAN_TRUST_PROXY` | `false` | Use `X-Forwarded-For` for sign-in rate limiting (set behind Traefik) |

## Running it locally

```bash
docker build -t librariandb librariandb
docker run --rm -p 8080:80 \
  -e LIBRARIAN_SHEETS='Books=<sheet id or URL>' \
  -e LIBRARIAN_GOOGLE_CREDENTIALS="$(base64 -i path/to/key.json)" \
  -e LIBRARIAN_PASSWORD=test -e LIBRARIAN_ALLOW_EDIT=true \
  librariandb
```

Then open http://localhost:8080 and sign in with `test`. (`docker run --env-file` would keep the
single quotes from `.env.example` as part of the values, so pass the variables with `-e` instead.)


## License

GPL-2.0, like the original by Steve Hannah / Web Lite Solutions.
