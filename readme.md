# BookStack-mdb

**A fork of [BookStack](https://www.bookstackapp.com/) that adds PostgreSQL and SQLite support.**

That is the only difference. Everything else — features, UI, API, upgrade path — is upstream
BookStack, and the intent is to keep tracking upstream rather than to diverge from it. Upstream
`development` is merged in periodically and the changes here are deliberately kept small and
centralised so those merges stay cheap.

For what BookStack *is*, see the [upstream readme](#upstream-bookstack-readme) below and
https://www.bookstackapp.com/.

## The problem

BookStack is written against MySQL/MariaDB, and specifically against a MySQL configured *without*
strict mode. That assumption is spread across the codebase in ways that aren't obvious:

* `NOT NULL` columns are declared with no default, relying on MySQL silently filling in `''` or `0`.
* Text comparison is case-insensitive everywhere, because the schema uses `utf8mb4_unicode_ci`.
* Raw SQL uses MySQL-only syntax: `IF(a, b, c)`, `now()`, backtick identifiers, `UPDATE ... JOIN`,
  `SELECT *` next to a `GROUP BY`, and comparisons that lean on MySQL's implicit type coercion.

So it isn't that BookStack merely lacked a PostgreSQL driver config — a large amount of the schema
and query layer would not run on anything else.

## What was wrong with the migrations

Migrations were the worst of it, because they're append-only history: a migration written in 2017
still has to run today, on a fresh install, in order.

* Several used raw MySQL SQL — `ENGINE = InnoDB`, backtick-quoted identifiers, `UPDATE ... FROM`
  written in MySQL's join form, and `? as alias` placeholders in a select list that PostgreSQL
  can't infer a type for.
* Several added `NOT NULL` columns with no default to already-populated tables. MySQL backfills
  them; PostgreSQL and SQLite refuse.
* A few dropped or changed primary key columns, which SQLite cannot do at all, and dropped columns
  that still had indexes on them, which SQLite also refuses.

Nine migrations needed changes. The rest were made to work by the compatibility layer rather than
by editing them, which matters: it means upstream can keep writing MySQL-flavoured migrations and
they'll generally just work here.

## How it's done

Rather than rewriting queries three ways, the differences are absorbed in `app/Util/Database/`:

* **`CrossDatabaseBlueprint`** — bound in place of Laravel's `Blueprint`, so it applies to *every*
  schema change, including future upstream migrations. Supplies MySQL's implicit `''`/`0` defaults
  for `NOT NULL` columns, applies case-insensitive collation (SQLite `NOCASE`, PostgreSQL `citext`,
  with `utf8mb4_bin` mapped to the case-sensitive equivalent), and drops indexes before dropping the
  columns they cover on SQLite.
* **`SqliteTableRebuilder`** — rebuilds a table by introspection when SQLite can't alter a primary
  key in place.
* **`CaseInsensitiveLikeGrammar`** / **`PostgresConnection`** — compiles `LIKE` as `ILIKE`. Laravel
  casts columns to `text` when compiling `LIKE` on PostgreSQL, which throws `citext` away.
* **`SqlExpression`** — integer casts, `LIKE` escaping, numeric comparison against text columns.

Full details, and the list of things to avoid when writing portable queries, are in
[`dev/docs/database-systems.md`](dev/docs/database-systems.md).

## Configuration

`DB_CONNECTION` in `.env` selects the system; `mysql` remains the default. See
[`.env.example.complete`](.env.example.complete) and the doc above for the full options.

```bash
DB_CONNECTION=mysql   # or pgsql, or sqlite
```

SQLite is fine for single-user or small installs, but it serialises writes, so it's a poor fit for
an instance with much concurrent editing.

### PostgreSQL caveat: the `citext` extension

BookStack compares text case-insensitively throughout. On PostgreSQL that requires the `citext`
extension, so it is enabled automatically the first time a schema change runs. Since PostgreSQL 13
`citext` is a *trusted* extension, meaning the database owner can enable it without superuser
rights — but it still ships in the `contrib` package, and a restricted database user (or a managed
host that doesn't allow it) will fail. In that case have a superuser create it first:

```sql
CREATE EXTENSION IF NOT EXISTS citext;
```

## Bugs fixed along the way

Two of these were latent on MySQL too, and are fixes upstream would want regardless:

* **`SearchTextTokenizer` split multi-byte characters.** It stepped through the search text one
  *byte* at a time, and since the delimiter list contains the multi-byte characters `«` and `»`, a
  stray byte belonging to an unrelated character could be mistaken for a delimiter — leaving behind
  term fragments that were not valid UTF-8. It now reads whole UTF-8 characters.
* **Search scores were written unrounded** into an integer column. MySQL rounds on insert; SQLite
  stores the fractional value as-is. Now rounded in PHP before it's written.
* Several queries relied on implicit row ordering that only MySQL happened to provide.

## Testing migrations

This is the thing to run when merging upstream, since a new upstream migration is the most likely
way this breaks.

```bash
dev/multidb-test.sh [mysql|pgsql|sqlite|all]
```

For each system it wipes the database, migrates from scratch, runs `migrate:reset` to roll
everything back, migrates again, seeds, then runs the full PHPUnit suite. The migrate → reset →
migrate cycle is what catches migrations that only work on MySQL; the suite catches application
queries that do the same. Add `--migrations-only` to skip the suite.

A handful of tests are skipped on every run (they're MySQL-only, only run in language-inclusion
checking mode, or are deliberately time-consuming), so a summary of
`OK, but some tests were skipped! ... Skipped: 5` is a passing result.

### The easy way: Docker Compose

The compose file brings up MySQL 8.4 and PostgreSQL 17, health-checks them, wires the connection
URLs, and runs the script in a PHP 8.3 container. There's nothing else to configure — the
`docker compose run` command below starts the database services itself if they aren't already
running (the first run also builds the runner image, which takes a few minutes):

```bash
docker compose -f dev/docker/multidb/docker-compose.yml run --rm runner dev/multidb-test.sh all
```

SQLite needs no server at all: it writes to `storage/bookstack-test.sqlite` (override with
`TEST_SQLITE_DATABASE`), which is why it works with no env vars.

`.forgejo/workflows/test-databases.yml` runs pgsql and sqlite in CI. Note this is a *Forgejo*
workflow, inherited from upstream's Codeberg setup — it does not run on GitHub Actions as-is.

### Without Docker

Run the script directly against already-running database servers. It reads one URL per system and
feeds it to the corresponding `*_testing` Laravel connection via `TEST_DATABASE_URL`:

| Variable | Feeds connection | Default shape (matches the compose services) |
| --- | --- | --- |
| `MYSQL_TEST_DATABASE_URL` | `mysql_testing` | `mysql://bookstack-test:bookstack-test@127.0.0.1:3306/bookstack-test` |
| `PGSQL_TEST_DATABASE_URL` | `pgsql_testing` | `pgsql://bookstack-test:bookstack-test@127.0.0.1:5432/bookstack-test` |

```bash
export MYSQL_TEST_DATABASE_URL='mysql://bookstack-test:bookstack-test@127.0.0.1:3306/bookstack-test'
export PGSQL_TEST_DATABASE_URL='pgsql://bookstack-test:bookstack-test@127.0.0.1:5432/bookstack-test'
dev/multidb-test.sh all
```

The credentials and database name don't have to match the defaults — the user just needs full
rights over the named database (the script wipes and re-migrates it), and PostgreSQL needs the
`citext` extension available (see the caveat above). The compose services publish no host ports,
so pointing at them from outside Docker needs a `ports:` entry in
`dev/docker/multidb/docker-compose.yml`, or use `docker compose exec runner bash` to work inside
the network.

A minimal `.env` in the repo root (an `APP_KEY` being the only required value) is enough for the
script and the suite; the test-specific values come from `phpunit.xml`.

To run the suite alone against one system, once its database is migrated and seeded:

```bash
DB_CONNECTION=pgsql_testing php vendor/bin/phpunit
```

`dev/docs/php-testing.md` has more on the testing setup, including the plain MySQL path via
`TEST_DATABASE_URL` / `composer refresh-test-database`.

### What to look out for in an upstream merge

New migrations and new raw SQL are the risk. In particular:

* `IF(a, b, c)` → use `CASE WHEN a THEN b ELSE c END`.
* `now()` → use `CURRENT_TIMESTAMP`.
* Backtick-quoted identifiers → use `DB::getQueryGrammar()->wrap()`.
* `SELECT *` alongside `GROUP BY`, or `HAVING` referring to a select alias.
* Bare `?` placeholders in a select list — PostgreSQL can't infer their type.
* `UPDATE` through a join.
* Comparing a non-numeric value against a numeric column.
* A new `NOT NULL` column on a populated table, or any change to a primary key.

Run `dev/multidb-test.sh all` after the merge and the failures will point at whichever of these
came in.

## License & attribution

MIT, same as upstream. All credit for BookStack itself goes to
[Dan Brown and the BookStack contributors](https://codeberg.org/bookstack/bookstack/activity/contributors).
Upstream lives at https://codeberg.org/bookstack/bookstack.

---

# Upstream BookStack readme

## 📚 Project Definition

BookStack is an opinionated documentation platform that provides a pleasant and simple out-of-the-box experience. New users to an instance should find the experience intuitive and only basic word-processing skills should be required to get involved in creating content on BookStack. The platform should provide advanced power features to those that desire it, but they should not interfere with the core simple user experience.

BookStack is not designed as an extensible platform to be used for purposes that differ from the statement above.

In regard to development philosophy, BookStack has a relaxed, open & positive approach. We aim to slowly yet continuously evolve the platform while providing a stable & easy upgrade path. 

You can read more about the project and its origins in [our FAQ here](https://www.bookstackapp.com/about/project-faq/).

## 🌟 Project Sponsors

Shown below are our bronze, silver and gold project sponsors.
Big thanks to these companies for supporting the project.
*Note: The listed services are not tested, vetted nor supported by the official BookStack project in any manner.*

[Project donation details](https://www.bookstackapp.com/donate/) - [GitHub Sponsors Page](https://github.com/sponsors/ssddanbrown) - [Ko-fi Page](https://ko-fi.com/ssddanbrown)

#### Gold Sponsor

<table><tbody><tr>
<td align="center"><a href="https://www.diagrams.net/" target="_blank">
    <img width="480" src="https://www.bookstackapp.com/images/sponsors/diagramsnet.png" alt="Diagrams.net">
</a></td>
</tr>
<tr>
<td align="center"><a href="https://www.onyx.app/?utm_source=bookstack" target="_blank">
    <img width="400" src="https://www.bookstackapp.com/images/sponsors/onyx.png" alt="onyx.app">
</a></td>
</tr>
</tbody></table>

#### Bronze Sponsors

<table><tbody><tr>
<td align="center"><a href="https://cloudabove.com/hosting" target="_blank">
    <img width="200" src="https://www.bookstackapp.com/images/sponsors/cloudabove.png" alt="Cloudabove">
</a></td>
<td align="center"><a href="https://www.practicali.be" target="_blank">
    <img width="240" src="https://www.bookstackapp.com/images/sponsors/practicali.png" alt="Practicali">
</a></td>
</tr><tr>
<td align="center"><a href="https://www.stellarhosted.com/bookstack/" target="_blank">
    <img width="240" src="https://www.bookstackapp.com/images/sponsors/stellarhosted.png" alt="Stellar Hosted">
</a></td>
<td align="center" style="text-align: center"><a href="https://nws.netways.de" target="_blank">
    <img width="240" src="https://www.bookstackapp.com/images/sponsors/netways.png" alt="NETWAYS Web Services">
</a></td>
</tr>
<tr>
<td align="center"><a href="https://practinet.be/" target="_blank">
    <img width="240" src="https://www.bookstackapp.com/images/sponsors/practinet.png" alt="Practinet">
</a></td>
<td align="center"><a href="https://route4me.com/" target="_blank">
    <img width="240" src="https://www.bookstackapp.com/images/sponsors/route4me.png" alt="Route4Me - Route Optimizer and Route Planner Software">
</a></td>
</tr>
<tr>
<td align="center"><a href="https://phamos.eu" target="_blank">
    <img width="132" src="https://www.bookstackapp.com/images/sponsors/phamos.png" alt="phamos">
</a></td>
<td align="center"><a href="https://sitespeak.ai/bookstack" target="_blank">
    <img width="240" src="https://www.bookstackapp.com/images/sponsors/sitespeak.png" alt="SiteSpeakAI">
</a></td>
</tr>
<tr>
<td align="center"><a href="https://www.admin-intelligence.de/bookstack/" target="_blank">
    <img width="210" src="https://www.bookstackapp.com/images/sponsors/admin-intelligence.png" alt="Admin Intelligence">
</a></td>
<td align="center"><a href="https://bookhost.co/" target="_blank">
    <img width="210" src="https://www.bookstackapp.com/images/sponsors/bookhost.png" alt="BookHost">
</a></td>
</tr>
</tbody></table>

## 🛠️ Development & Testing

Please see our [development docs](dev/docs/development.md) for full details regarding work on the BookStack source code.

If you're just looking to customize or extend your own BookStack instance, take a look at our [Hacking BookStack documentation page](https://www.bookstackapp.com/docs/admin/hacking-bookstack/) for details on various options to achieve this without altering the BookStack source code.

Details about BookStack's versioning scheme and the general release process [can be found here](dev/docs/release-process.md).

## 🌎 Translations

Translations for text within BookStack are managed through the [BookStack project on Crowdin](https://crowdin.com/project/bookstack). Some strings have colon-prefixed variables such as `:userName`. Leave these values as they are as they will be replaced at run-time.

Please use [Crowdin](https://crowdin.com/project/bookstack) to contribute translations instead of opening a pull request. The translations within the working codebase can be out-of-date, and merging via code can cause conflicts & sync issues. If for some reason you can't use Crowdin feel free to open an issue to discuss alternative options. 

If you'd like a new language to be added to Crowdin, for you to be able to provide translations for, please [open a new issue here](https://codeberg.org/bookstack/bookstack/issues/new?template=.forgejo%2fISSUE_TEMPLATE%2flanguage_request.yml).

Please note, translations in BookStack are provided to the "Crowdin Global Translation Memory" which helps BookStack and other projects with finding translations. If you are not happy with contributing to this then providing translations to BookStack, even manually via code, is not advised.

## 🎁 Contributing, Issues & Pull Requests

Feel free to [create issues](https://codeberg.org/bookstack/bookstack/issues/new/choose) to request new features or to report bugs & problems. Just please follow the template given when creating the issue.

Pull requests are welcome but, unless it's a small tweak, it may be best to open the pull request early or create an issue for your intended change to discuss how it will fit into the project and plan out the merge. Just because a feature request exists, or is tagged, does not mean that feature would be accepted into the core project.

Pull requests should be created from the `development` branch since they will be merged back into `development` once done. Please do not build from or request a merge into the `release` branch as this is only for publishing releases. If you are looking to alter CSS or JavaScript content please edit the source files found in `resources/`. Any CSS or JS files within `public` are built from these source files and therefore should not be edited directly.
See the [Development & Testing](#-development--testing) section above for further development guidance.

The project's community rules, including those for raising issues and making code contributions, [can be found here](https://www.bookstackapp.com/about/community-rules/).

## 🔒 Security

Security information for administering a BookStack instance can be found on the [documentation site here](https://www.bookstackapp.com/docs/admin/security/).

If you'd like to be notified of new potential security concerns you can [sign-up to the BookStack security mailing list](https://updates.bookstackapp.com/signup/bookstack-security-updates).

If you would like to report a security concern, details of doing so [can be found here](.forgejo/SECURITY.md).

## ♿ Accessibility

We want BookStack to remain accessible to as many people as possible. We aim for at least WCAG 2.1 Level A standards where possible although we do not strictly test this upon each release. If you come across any accessibility issues please feel free to open an issue.

## 🖥️ Website, Docs & Blog

The website which contains the project docs & blog can be found in the [bookstack/website](https://codeberg.org/bookstack/website) repo.

## ⚖️ License

The BookStack source is provided under the [MIT License](https://codeberg.org/bookstack/bookstack/src/branch/development/LICENSE). 

The libraries used by, and included with, BookStack are provided under their own licenses and copyright.
The licenses for many of our core dependencies can be found in the attribution list below, but this is not an exhaustive list of all projects used within BookStack. 

## 👪 Attribution

The great people that have worked to build and improve BookStack can [be seen here](https://codeberg.org/bookstack/bookstack/activity/contributors). The wonderful people that have provided translations, either through GitHub, Codeberg or via Crowdin [can be seen here](https://codeberg.org/bookstack/bookstack/src/branch/development/.github/translators.txt).

Below are the great open-source projects used to help build BookStack. 
Note: This is not an exhaustive list of all libraries and projects that would be used in an active BookStack instance.

* [Laravel](http://laravel.com/) - _[MIT](https://github.com/laravel/framework/blob/v8.82.0/LICENSE.md)_
* [TinyMCE](https://www.tinymce.com/) - _[MIT](https://github.com/tinymce/tinymce/blob/develop/LICENSE.TXT)_
* [Lexical](https://lexical.dev/) - _[MIT](https://github.com/facebook/lexical/blob/main/LICENSE)_
* [CodeMirror](https://codemirror.net) - _[MIT](https://github.com/codemirror/CodeMirror/blob/master/LICENSE)_
* [Sortable](https://github.com/SortableJS/Sortable) - _[MIT](https://github.com/SortableJS/Sortable/blob/master/LICENSE)_
* [Google Material Icons](https://github.com/google/material-design-icons) - _[Apache-2.0](https://github.com/google/material-design-icons/blob/master/LICENSE)_
* [markdown-it](https://github.com/markdown-it/markdown-it) and [markdown-it-task-lists](https://github.com/revin/markdown-it-task-lists) - _[MIT](https://github.com/markdown-it/markdown-it/blob/master/LICENSE) and [ISC](https://github.com/revin/markdown-it-task-lists/blob/master/LICENSE)_
* [Dompdf](https://github.com/dompdf/dompdf) - _[LGPL v2.1](https://github.com/dompdf/dompdf/blob/master/LICENSE.LGPL)_
* [KnpLabs/snappy](https://github.com/KnpLabs/snappy) - _[MIT](https://github.com/KnpLabs/snappy/blob/master/LICENSE)_
* [WKHTMLtoPDF](http://wkhtmltopdf.org/index.html) - _[LGPL v3.0](https://github.com/wkhtmltopdf/wkhtmltopdf/blob/master/LICENSE)_
* [diagrams.net](https://github.com/jgraph/drawio) - _[Embedded Version Terms](https://www.diagrams.net/trust/) / [Source Project - Apache-2.0](https://github.com/jgraph/drawio/blob/dev/LICENSE)_
* [SAML PHP Toolkit](https://github.com/SAML-Toolkits/php-saml) - _[MIT](https://github.com/SAML-Toolkits/php-saml/blob/master/LICENSE)_
* [League/CommonMark](https://commonmark.thephpleague.com/) - _[BSD-3-Clause](https://github.com/thephpleague/commonmark/blob/2.2/LICENSE)_
* [League/Flysystem](https://flysystem.thephpleague.com) - _[MIT](https://github.com/thephpleague/flysystem/blob/3.x/LICENSE)_
* [League/html-to-markdown](https://github.com/thephpleague/html-to-markdown) - _[MIT](https://github.com/thephpleague/html-to-markdown/blob/master/LICENSE)_
* [League/oauth2-client](https://oauth2-client.thephpleague.com/) - _[MIT](https://github.com/thephpleague/oauth2-client/blob/master/LICENSE)_
* [pragmarx/google2fa](https://github.com/antonioribeiro/google2fa) - _[MIT](https://github.com/antonioribeiro/google2fa/blob/8.x/LICENSE.md)_
* [Bacon/BaconQrCode](https://github.com/Bacon/BaconQrCode) - _[BSD-2-Clause](https://github.com/Bacon/BaconQrCode/blob/master/LICENSE)_
* [phpseclib](https://github.com/phpseclib/phpseclib) - _[MIT](https://github.com/phpseclib/phpseclib/blob/master/LICENSE)_
* [Clockwork](https://github.com/itsgoingd/clockwork) - _[MIT](https://github.com/itsgoingd/clockwork/blob/master/LICENSE)_
* [PHPStan](https://phpstan.org/) & [Larastan](https://github.com/nunomaduro/larastan) - _[MIT](https://github.com/phpstan/phpstan/blob/master/LICENSE) and [MIT](https://github.com/nunomaduro/larastan/blob/master/LICENSE.md)_
* [PHP_CodeSniffer](https://github.com/PHPCSStandards/PHP_CodeSniffer) - _[BSD 3-Clause](https://github.com/PHPCSStandards/PHP_CodeSniffer/blob/master/licence.txt)_
* [JakeArchibald/IDB-Keyval](https://github.com/jakearchibald/idb-keyval) - _[Apache-2.0](https://github.com/jakearchibald/idb-keyval/blob/main/LICENCE)_
* [HTML Purifier](https://github.com/ezyang/htmlpurifier) and [htmlpurifier-html5](https://github.com/xemlock/htmlpurifier-html5) - _[LGPL-2.1](https://github.com/ezyang/htmlpurifier/blob/master/LICENSE) and [MIT](https://github.com/xemlock/htmlpurifier-html5/blob/master/LICENSE)_

For a detailed breakdown of the JavaScript & PHP projects imported and used via NPM & composer package managers, along with their licenses, please see the [dev/licensing/js-library-licenses.txt](dev/licensing/js-library-licenses.txt) and [dev/licensing/php-library-licenses.txt](dev/licensing/php-library-licenses.txt) files. 