🍔 Playlogiq Utils: A comprehensive library of reusable PHP functions and classes to facilitate rapid development and maintain consistency across Playlogiq's codebase.


How to add composer directives:

The instructions for using a custom VCS repository are added to your project's composer.json file, not the GitHub README of the package you want to install.


📦 Adding Composer Directives 


Add the Repository to your Project's composer.json
In the repositories section of the composer.json for the project where you want to install the package, add an entry for the GitHub repository:



    "repositories": [
    
    {
    
    "type": "vcs",
    
    "url": "https://github.com/playlogiq/playlogiq-utils.git"
    
    }
    



"type": "vcs": This tells Composer to treat the URL as a Version Control System repository.

"url": This is the URL of the GitHub repository.


🎷 Require the Package


Once the repository is defined, you can require the package using the package name defined in its own composer.json file (which may differ from the repository name).



    // ... (repositories section above)
    
    "require": {
    
        "playlogiq/playlogiq-utils": "dev-main"
        
    }
    


🏷️ Changing the Branch Reference in composer.json


To require a specific branch X of a package using a VCS repository, you need to use the dev- prefix followed by the branch name as the version constraint in your require block.


The format for requiring a branch is:

"dev-X"

Where X is the branch name.

Example

If the package you are installing has a branch named feature/bugfix-123, you would require it as:



    "repositories": [
    
        {
        
            "type": "vcs",
            
            "url": "https://github.com/playlogiq/playlogiq-utils.git"
            
        }
        
    ],
    
    "require": {
    
        "playlogiq/playlogiq-utils": "dev-feature/bugfix-123"
        
    }
    


When the branch name is non-numeric (like main, develop, or feature/bugfix-123), you must prefix it with dev-.

Composer recognizes this dev- prefix and fetches the code from the specified branch.


Note on Numeric Branches

If your branch name looks like a version (e.g., 1.x or 2.0), Composer uses a slightly different format:

For a branch named 1.x, you would use the constraint "1.x-dev". Composer appends -dev instead of prepending dev-.

For non-version-like names, the dev-X format is the correct one.

---

## 🩺 Status checks

Health and readiness probes for MySQL, Redis, Mongo, the cache, the queue,
storage and Passport keys.

`PlaylogiqUtils\Status\StatusServiceProvider` is auto-discovered, so installing
the package is the whole setup. It merges a default `config/status.php`; publish
it only if you want to edit the file rather than drive it from env:

```bash
php artisan vendor:publish --tag=playlogiq-status-config
```

`mergeConfigFrom` merges only the **top level**, and it claims the generic
top-level `status` config key. If an app already has its own unrelated
`config/status.php`, the package's `components` / `readiness` / `tcp_probe`
keys are merged into it (an app key wins over the package default at the top
level, so nothing of the app's is lost, and `vendor:publish` without `--force`
will not overwrite it) — worth knowing before debugging where those keys came
from.

If you publish the file and delete a key inside `readiness`, that key loses
its default rather than inheriting it — keep the published file complete.

### Configuring components

`config/status.php` has one `components` block. Each entry says whether this
project runs the service, which connection or store to probe, and whether its
failure is fatal:

```php
'components' => [
    'mysql' => [
        'enabled'    => env('STATUS_CHECK_MYSQL', true),
        'connection' => env('STATUS_CONN_MYSQL', 'mysql'),
        'critical'   => true,
    ],
    'mongodb' => [
        'enabled'    => env('STATUS_CHECK_MONGODB', false),
        'connection' => env('STATUS_CONN_MONGODB', 'mongodb'),
    ],
],
```

A project whose Redis connection is called `sessions` sets
`STATUS_CONN_REDIS=sessions`. A project with no Mongo leaves
`STATUS_CHECK_MONGODB` off, which is the default.

**`enabled => false` wins everywhere.** A disabled component is absent from the
report *and* excluded from readiness, even if `readiness.checks` names it.

These ship **disabled**, because most projects do not run them: `mysql_ro`,
`mysql_bo`, `mongodb`, `redis_others`, `passport_keys`.

`StatusCheckService::availableChecks()` returns all eleven report component
names in report order, if you need them without hardcoding the list.

### Two sets of checks

`run()` returns the diagnostic report. Only components marked `critical` can
make it unhealthy; a component whose connection is not configured is reported
as `skipped`, which counts as healthy.

`runReadiness()` answers a single question: may this instance take traffic?
Every member of the set is required, and a readiness probe **fails** rather than
skips when its connection is absent — which is why the readiness default is
only the components every project has:

```
mysql, redis, config, app_key, storage
```

`config` and `app_key` are self-checks with no target. The rest name components
from the map above and reuse their connections, so a connection name is
declared once.

Add to the set with `STATUS_READY_CHECKS`. A name that matches no component —
a typo, or a component with no readiness probe such as `cache` — is reported as
a failed component and answers 503, rather than silently shrinking the set.

`StatusCheckService::availableReadinessChecks()` returns the eight component
names that can be part of the readiness set.

> **Upgrading from the previous checks/critical-list config?** Two config
> indirections went away along with it. `mysql_bo` used to resolve its
> connection through `config('database.bo_connection')`, and the readiness
> database probe used to read `config('database.default')`; both now fall back
> to a literal default (`mysql_bo` and `mysql` respectively) when a component
> has no entry in `status.components`. A project running the current
> `config/status.php` is unaffected, since every component there already ships
> an explicit `connection` with an env override. The case that bites is a
> project still on an **older published config** whose default database
> connection isn't literally named `mysql` — set `STATUS_CONN_MYSQL` (and
> `STATUS_CONN_MYSQL_BO` if that check is in use) explicitly.

### A health endpoint

The package ships no route — each app decides what to log and what to return:

```php
use Illuminate\Support\Facades\Log;
use PlaylogiqUtils\Status\StatusCheckService;
use PlaylogiqUtils\Status\StatusReport;

Route::get('checkHttpStatus', function () {
    $report = app(StatusCheckService::class)->runReadiness();
    $healthy = $report->overallStatus() !== StatusReport::UNHEALTHY;

    Log::info('readiness', ['healthy' => $healthy, 'report' => $report->toArray(true)]);

    return response($healthy ? 'OK' : 'UNAVAILABLE', $report->httpStatus())
        ->header('Content-Type', 'text/plain')
        ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
});
```

`toArray(true)` includes per-component `details` and `error` text; `toArray(false)`
withholds only those two — everything else, including the unconditional `app`
block (hostname, PHP and Laravel versions, app name, environment and
maintenance-mode flag) and the `failed`/`warnings` outage lists, is present
either way. Neither mode is safe to expose publicly: log the report, as above,
and have the endpoint itself return only a status code and an opaque body —
exactly what the code example above does.

### In Lumen

Lumen does not auto-discover package providers, so `StatusServiceProvider`
never runs and its default config is never merged. Ship the application's own
`config/status.php` instead, naming every component explicitly — a component
absent from the array counts as **enabled** — and let Lumen load it
(`$app->configure('status')`, or the `scandir(config/)` loop some of our apps
have in `bootstrap/app.php`). `StatusCheckService` has a zero-argument
constructor, so `app(StatusCheckService::class)` resolves without a provider.

Do not register `StatusServiceProvider` by hand: its `boot()` calls
`$this->app->configPath()`, which Lumen's application does not have, and that
fatals in console.

Keep the readiness set to the components Lumen actually has. The `config`
self-check's default `required_config` includes `session.driver`, which Lumen
does not configure; `app_key` and `storage` likewise assume a full Laravel app.

The jobs (`PlaylogiqUtils\Jobs\BaseJob` and its subclasses) are the one part of
this package that needs `illuminate/foundation`, and in Lumen that dependency
is actively harmful: the `laravel-zero/foundation` mirror's `helpers.php` is
autoloaded before Lumen's, so Laravel's `storage_path()` and `response()` win
and then fail on bindings Lumen never makes (`path.storage`, the
`ResponseFactory` contract) — every request 500s, whether or not it touches
this package. It is therefore a `suggest`, not a `require`. A Lumen app that
wants the jobs must require the mirror itself and bind those in
`bootstrap/app.php`:

```php
$app->useStoragePath($app->basePath('storage'));

$app->singleton(Illuminate\Contracts\Routing\ResponseFactory::class, function () {
    return new Laravel\Lumen\Http\ResponseFactory();
});
```

### Required: exempt the endpoint from maintenance mode

Add the route to your own `app/Http/Middleware/PreventRequestsDuringMaintenance.php`:

```php
protected $except = [
    'checkHttpStatus',
];
```

This class extends a framework class and is generated per application, so it
cannot live in the package. Without this, the endpoint stops answering during
`php artisan down` — which is exactly when the pipeline needs to see whether the
instance can reach its database.

### Environment variables

Enable or disable a component:

| Variable | Default |
|---|---|
| `STATUS_CHECK_MYSQL` | `true` |
| `STATUS_CHECK_MYSQL_READ` | `true` |
| `STATUS_CHECK_MYSQL_RO` | `false` |
| `STATUS_CHECK_MYSQL_BO` | `false` |
| `STATUS_CHECK_MONGODB` | `false` |
| `STATUS_CHECK_REDIS` | `true` |
| `STATUS_CHECK_REDIS_OTHERS` | `false` |
| `STATUS_CHECK_CACHE` | `true` |
| `STATUS_CHECK_QUEUE` | `true` |
| `STATUS_CHECK_STORAGE` | `true` |
| `STATUS_CHECK_PASSPORT_KEYS` | `false` |

Point a component at your own connection or store:

| Variable | Default | Targets |
|---|---|---|
| `STATUS_CONN_MYSQL` | `mysql` | `mysql` and `mysql_read` |
| `STATUS_CONN_MYSQL_RO` | `mysql_ro` | `mysql_ro` |
| `STATUS_CONN_MYSQL_BO` | `mysql_bo` | `mysql_bo` |
| `STATUS_CONN_MONGODB` | `mongodb` | `mongodb` |
| `STATUS_CONN_REDIS` | `default` | `redis` |
| `STATUS_CONN_REDIS_OTHERS` | `others` | `redis_others` |
| `STATUS_CACHE_STORE` | unset | `cache`; unset follows `cache.default` |

Everything else:

| Variable | Default | Effect |
|---|---|---|
| `STATUS_READY_CHECKS` | `mysql,redis,config,app_key,storage` | the readiness set |
| `STATUS_READY_REQUIRE_AUTH` | `false` | treat an unauthenticated core component as a readiness failure |
| `STATUS_TCP_PROBE` | `true` | TCP pre-flight before each driver call |
| `STATUS_TCP_TIMEOUT` | `2.0` | pre-flight timeout, seconds |
| `STATUS_QUEUE_LAG_WARNING` | `300` | oldest unreserved job older than this degrades the queue; `0` disables |
| `STATUS_QUEUE_COUNT_FAILED` | `true` | `COUNT(*)` over `failed_jobs`; disable if that table is large |
| `STATUS_DISK_FREE_WARNING` | `10.0` | free storage below this percent degrades storage |

### Security headers

`PlaylogiqUtils\Middleware\SecurityHeaders` is a global middleware that strips
CSP and framing headers from HTML responses when the `ff:csp:report_only` cache
flag is set. It swallows a cache failure and falls back to "flag off", so a
Redis outage cannot 500 every request — including the health endpoint.

---


## 🔖 Build identity

`PlaylogiqUtils\Support\BuildInfo` answers *which commit is this?* without ever
touching the checkout — no `.git` reads, no `git` subprocess (which does not
survive php-fpm anyway: the web user does not own the checkout and git refuses
it with "dubious ownership").

The single source is a `build-info.txt` in the **application** root, whose
`$Format:...$` placeholders git expands at `git archive` time:

```
commit=$Format:%H$
short=$Format:%h$
date=$Format:%cI$
ref=$Format:%D$
```

with `build-info.txt export-subst` in that application's `.gitattributes`. Both
files belong to the application, not to this package — only the artifact build
can expand them. In a plain checkout the literals survive untouched, are
ignored, and everything reports `unknown`, which is the correct answer for a
working copy: it has no build to identify. `ref` is usually `unknown` even in a
real artifact, because a pipeline checkout is detached and `git archive` leaves
`%D` empty for a detached HEAD.

A `commit` that is not a SHA means the file was tampered with or half-expanded;
the whole file is then discarded rather than reporting a plausible lie.

### Config

`BuildInfoServiceProvider` is auto-discovered and merges `app.build` and
`app.version` into the **`app`** config key, so nothing needs to be pasted into
the framework-owned `config/app.php`:

```php
config('app.build.commit');   // full SHA, or 'unknown'
config('app.build.short');    // '1a008ece8b'
config('app.build.date');     // ISO-8601 commit date
config('app.build.ref');      // branch/tag, usually 'unknown'
config('app.build.version');  // '1a008ece8b (2026-09-28)'
config('app.version');        // APP_VERSION, e.g. '2.14.0'
```

`app.build` is *derived* — the commit actually running. `app.version` is
*declared* (`APP_VERSION`) — the release as people talk about it. One says
nothing about the other, which is why both exist rather than one standing in
for the other.

Being a `mergeConfigFrom`, an application that defines its own `app.build` or
`app.version` in `config/app.php` wins over these defaults.

**`config:cache` bakes the values in**, and that is the intended behaviour: the
merge is skipped on a cached boot, but `config:cache` resolves it first, so an
artifact that caches config during its build freezes the identity of the commit
it was built from. Re-run `config:cache` on deploy, not before the artifact is
assembled.

`BuildInfo` is safe to call from config files: it resolves once per process,
holds no container dependency, and derives the application root from Composer's
autoloader rather than `base_path()` — which is a defined function that still
fatals while `config/app.php` is being loaded, before the container instance is
bound.

### Direct use

```php
use PlaylogiqUtils\Support\BuildInfo;

BuildInfo::version();   // '1a008ece8b (2026-09-28)' or 'unknown'
BuildInfo::isKnown();   // false in a working copy
BuildInfo::all();       // all four values
```

`BuildInfo::useBasePath($path)` points the lookup at an explicit root (tests, or
an application whose root is not the Composer root); `useBasePath(null)`
restores autodetection. Both it and `flush()` drop the memoised values.

### In Lumen

Lumen does not auto-discover package providers, so the merge never happens.
Either register `BuildInfoServiceProvider` by hand (it binds nothing and has no
`boot()`, so unlike `StatusServiceProvider` it is safe there), or call
`BuildInfo` directly from the application's own config.

---

## 📝 Confluence changelog

`vendor/bin/confluence-changelog` prepends one entry per deploy to a Confluence
page, built from the deployed commit's first-parent history read through the
GitHub API. Run it from the application root in the CodeBuild project, which sets
the two required variables `CHANGELOG_REPO` (owner/name) and `CONFLUENCE_PAGE`
(page URL or id):

```bash
# backoffice
CHANGELOG_REPO=playlogiq/backoffice \
CONFLUENCE_PAGE=https://playlogiq.atlassian.net/wiki/spaces/SD/pages/911179798/Changelog+Backoffice \
vendor/bin/confluence-changelog

# betmaker
CHANGELOG_REPO=playlogiq/betmaker-bo \
CONFLUENCE_PAGE=https://playlogiq.atlassian.net/wiki/spaces/SD/pages/937099265/Testing+changelog \
vendor/bin/confluence-changelog
```

If `integrity-manifest.json` is in the application root, its `inventory_version`
is shown in the entry; without the file the entry has no manifest. An entry lists
only the commits since the previous deploy: the history stops at the first commit
that already heads an entry on the page. The entry also
links the CodeBuild build and, on CodePipeline builds (with `AWS_REGION` set), the
pipeline view showing every stage's state. On production, each new entry's commit is tagged
`release-<date>-<short sha>` on `CHANGELOG_REPO` (e.g. `release-2026-11-12-a1b2c3d`,
so several releases a day each get their own tag) and the tag is shown in the entry; the GitHub token
needs `contents:write` for it. Staging (`CHANGELOG_ENV=staging`) does not tag;
`CHANGELOG_TAG=0` or `1` overrides the default. The other
variables (credentials, `JIRA_HOST`, `DRY_RUN=1`, `CHANGELOG_STRICT=1`, ...) are
documented at the top of the script. It never fails the deploy unless
`CHANGELOG_STRICT=1`.

The script is a critical component (PQPL-7933): each application's
`config/critical_components.php` lists `vendor/playlogiq/playlogiq-utils/bin/confluence-changelog`
(the package file, not the `vendor/bin` proxy Composer generates) along with the
application's own wrapper, e.g. Backoffice's `scripts/confluence-changelog.sh`. A change
to the script is therefore a manifest change in every application that updates to it:
regenerate the manifest there in the same commit as the `composer.lock` bump.

🔑 Crypto: APP_KEY rotation key ring

`PlaylogiqUtils\Crypto` holds the key-ring primitives shared by Betmaker and
Backoffice. The host application keeps its own `config/keyring.php`, binds the
ring and the `encrypter` in its `AppServiceProvider`, and owns its
`secrets:rotate` / `secrets:rotate-status` commands.

- `AppKeyRing(currentKey, currentKid = null, oldKeys = '', oldKeysVar = 'APP_KEYS_OLD', defaultKid = 'app', decodeBase64 = true)`
  parses `KEY`, `KEY_ID` and `KEYS_OLD` ("id:key,id:key"). `decodeBase64 = false`
  keeps `base64:...` keys exactly as written (for keys that are hashed as a
  password rather than used as AES material).
- `KeyRingEntry` exposes `kid()`, `raw()` (decoded bytes) and `literal()` (as configured).
- `RingEncrypter` is the framework `Encrypter` widened to decrypt under every ring key.
- `KeyRingSignature` signs with the current key and verifies against the whole ring.
- `CompactCrypt` is compact AES-256-GCM for short secrets (`c1:`/`c2:<kid>:` payloads);
  it resolves `AppKeyRing` from the container.
- `UnknownKeyException` is thrown when a payload names a key id that is not on the ring.
- `EncryptedSecretCast` is the Eloquent cast for a column that always holds a secret
  (e.g. `users.google2fa_secret`): `StoredSecret` encryption, clear legacy values read back
  unchanged. For rolling deploys use `EncryptedSecretCast::class . ':read-only'` first
  (decrypts, writes as is), then the plain cast, then a backfill migration. Add the column to
  the host's `secrets:rotate` tables so it is re-keyed with the rest.

## 🛡️ Integrity checks (GLI-33)

`PlaylogiqUtils\Integrity` holds the GLI-33 integrity checks, moved from Betmaker
(PQPL-5432) so every application runs the same logic:

- **App integrity**: the signed manifest of the control program
  (`integrity:baseline`, `integrity:sign`, `integrity:verify`), the per-host
  `Jobs\VerifyControlProgram` and the fleet-wide `Jobs\DispatchFleetIntegrityCheck`.
- **Settings integrity**: `CriticalSettingsGuard` around every save of the
  certified settings, the write-once snapshot store, `integrity:settings-snapshot`
  and the daily `Jobs\RunScheduledSettingsIntegrityChecks`.

`IntegrityServiceProvider` is auto-discovered. It registers the `integrity:*`
commands and binds a log-only `Contracts\SignificantEvents` unless the application
binds its own.

### What stays in the application

- `config/critical_components.php` (the inventory) and `config/integrity.php`
  (`store`, plus `models.user` and `models.skin` for the `creator()`/`skin()`
  relations; `models.user` falls back to the default auth provider's model).
- The migrations for `app_integrity_checks`, `app_integrity_check_instances` and
  `settings_integrity_checks`.
- A `Contracts\CriticalSettingsReader` binding, if it uses the settings check:
  which tables hold the settings is the application's business.
- Authorisation, controllers, views, the schedule, the PEM keys, the manifest, CI
  and the deploy gate.

The inventory must cover `vendor/playlogiq/playlogiq-utils/src/Integrity` and
`vendor/playlogiq/playlogiq-utils/bin/confluence-changelog`, so a change to the checks
or to the changelog the deploy publishes is a manifest mismatch like any other. The inventory refuses
symlinks, so a Composer `path` repository needs `"options": {"symlink": false}`.

### Extending

- **The drift refusal**: the guard resolves `Exceptions\CriticalSettingsDriftException`
  through the container with `settings` and `global` parameters. Bind a subclass
  to word the message and render it your own way.
- **The jobs**: extend them to keep your own class names in queue payloads, unique
  locks and job ids. Their state is `protected` so it survives `SerializesModels`
  in a subclass (`JobSubclassSerializationTest` pins this).

## 🧾 Integrity manifest identity

`PlaylogiqUtils\Support\ManifestInfo` is the counterpart of `BuildInfo` for
the GLI integrity manifest: it reads `integrity-manifest.json` in the
**application** root and reports the versions it declares, never verifying
anything (the application's own verifier does that).

```php
use PlaylogiqUtils\Support\ManifestInfo;

ManifestInfo::release();    // '1.0.0'  — control-program ("app core") version, release_version
ManifestInfo::inventory();  // '1.22.0' — critical-components scope, inventory_version
ManifestInfo::date();       // '2026-10-16' — last write of the manifest file
ManifestInfo::version();    // '1.22.0 (2026-10-16)'
ManifestInfo::isKnown();    // false when there is no readable manifest
ManifestInfo::all();        // all of the above
```

A checkout, or an application that has no manifest yet, reports `none` for
everything. `BuildInfoServiceProvider` merges the same values under
`config('app.manifest.{release,inventory,date,version}')`, with the same
`config:cache` behaviour as `app.build`. `useBasePath()` and `flush()` work as
they do on `BuildInfo`.

Typical footer, shared across projects:

```blade
@if (PlaylogiqUtils\Support\ManifestInfo::isKnown())
    CORE_VERSION: {{ PlaylogiqUtils\Support\ManifestInfo::release() }}
    MANIFEST_VERSION: {{ PlaylogiqUtils\Support\ManifestInfo::version() }}
@endif
```

`config('app.manifest.*')` exists for the same reason as `app.build`, but it is
frozen by `config:cache` (an artifact cached before its manifest existed bakes
`none`), so views should call the class.

## ⚙️ Service Configuration Profiles (PQPL-7443)

`PlaylogiqUtils\ServiceConfiguration` is the mechanism every application uses to
configure its external services (sportsbook, tracking, mailer, ...): a profile
(`service_configuration_profiles`) picks one implementation (`code`) of one service
`type` and holds its settings as keys (`service_configuration_profile_keys`). Moved
from Betmaker so Backoffice and the LogiqGames API configure services the same way.

`ServiceConfigurationServiceProvider` is auto-discovered. It merges a default
`config/service_configuration.php` (no types) and loads the migrations. They keep
Betmaker's filenames and guard every step, so a database that already has the tables
skips them; the owner columns (`owner_type`/`owner_id`) are new.

| Piece | What it does |
|---|---|
| `TypeRegistry` | Types, implementation namespaces and allowed codes from `config('service_configuration.types')`. |
| `SchemaResolver` | Form schema of a profile: the implementation's static `configSchema()` plus the type's `extra_fields`. |
| `ProfileKeyWriter` | Saves submitted keys: schema keys only, masked/empty secrets keep the stored value, missing keys deleted one by one (model events fire). |
| `SecretMask` | `mask()` (same output as Betmaker's `hide_sensitive_data()`), `looksMasked()`, `secretKeysOf($schema)`. |
| `Models\ServiceConfigurationProfile` / `...Key` | Base models: `keys()`, `owner()` (morph), key deletion on profile delete, encrypted secret values. |
| `Casts\EncryptsSchemaSecrets` | The key value cast: encrypts when the provider's `configSchema()` marks the key secret, decrypts any stored payload. |
| `PlaylogiqUtils\Crypto\StoredSecret` | `encrypt($value)` / `decrypt($value, $logContext)` of a stored secret, shared by every encrypting cast. |

### What the application provides

1. Its types, in `config/service_configuration.php`
   (`php artisan vendor:publish --tag=playlogiq-service-configuration-config`):

   ```php
   'types' => [
       2 => [
           'label'           => 'Tracking systems',
           'namespace'       => 'App\\Services\\TrackingSystems\\',
           'implementations' => ['KludataTS', 'PrismeTS'],
           'extra_fields'    => [
               ['key' => 'include_test_players', 'label' => 'Include test players', 'type' => 'boolean', 'required' => false],
           ],
       ],
   ],
   ```

2. Its owner's morph alias, e.g. in `AppServiceProvider::boot()`:
   `Relation::morphMap(['skin' => Skin::class])` (Betmaker) or `['brand' => Brand::class]`
   (Backoffice). Not `enforceMorphMap`: Sanctum's `tokenable` still stores class names.

3. Optionally, subclasses of the models for its own behaviour (auditing, constants,
   helper relations). Point the profile at the key subclass:

   ```php
   class ServiceConfigurationProfile extends \PlaylogiqUtils\ServiceConfiguration\Models\ServiceConfigurationProfile
   {
       protected static $keyModel = ServiceConfigurationProfileKey::class;
   }
   ```

   A subclass that overrides `booted()` must call `parent::booted()`, or deleting a
   profile leaves its keys behind. An audit trait's `deleting` hook runs before that
   mass delete (trait boot methods run before `booted()`), so it can still snapshot the keys.

Authorisation, controllers, views, routes and cache busting stay in the application.
## 🙈 Secret redaction for logs

`PlaylogiqUtils\Support\SecretRedactor` keeps passwords, OTPs, 2FA codes, API credentials and
message bodies out of logs and audit records (GLI-33, PQPL-7871). Values are replaced by
`[REDACTED]`, never partially masked.

```php
redact_secrets($request->all());                  // recursive, case-insensitive key match
redact_secrets($payload, ['body']);               // extra keys for this call only
redact_url_query($request->getRequestUri());      // ?password=…&msg=… → [REDACTED]
redact_url_query($e->getMessage());               // also free text, e.g. Guzzle errors
```

The key list is `SecretRedactor::KEYS` (`redact_secret_keys()`). `token` is not on it: the
password-recovery flows use it as a correlation id. Log `$e->getFile()` / `getLine()` instead of a
stack trace: trace frame arguments carry the very values this redacts.
