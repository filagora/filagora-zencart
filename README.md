# Filagora Zen Cart

The Zen Cart profile for Filagora: everything zen-cart.com needs on top of the generic
[`filagora-forums`](https://github.com/filagora/filagora-forums),
[`filagora-entitlements`](https://github.com/filagora/filagora-entitlements) and
[`filagora-core`](https://github.com/filagora/filagora-core) packages, kept out of them so a
normal install never carries it. It has no screens and no routes. It is useful to anyone who
wants to run the Zen Cart support site's forum rules (staging and test setups do), and as a
worked example of a Filagora profile package.

> The package is at `0.1`: the API may change between `0.x` minor versions.

## What it provides

### Overview

Zen Cart profile for Filagora: the extra columns, bindings, key remaps and seeders zen-cart.com needs on top of the generic packages.

### Tables

This package adds no tables of its own.

### Commands

| Command | What it does |
| --- | --- |
| `docs:import` | Import content/user and content/dev pages from zencart-docs (local checkout or git clone) into doc_pages. |
| `filagora:zencart:push-versioncheck-cache {--id=*} {--now} {--per-minute=240}` | Send the plugin version-check answers to the version-check cache, at most `--per-minute` a minute (0 for no limit). |
| `filagora:zencart:stamp-manifest-ids {--plugin=} {--dry-run}` | Write each live release's plugin id into the manifest of its stored archive. |
| `zencart:ingest-code` | Load Zen Cart source code (by release tag) into the code_chunks table and its vector index. |

### Events

This package fires no events.

### Access

The site's operator entitlement behind each ability the other packages define.

| Ability | Entitlement key |
| --- | --- |
| `filagora.moderate_frontend` | `operator.forum.moderate_frontend` |
| `filagora.forums.moderate` | `operator.forum.moderate` |
| `filagora.forums.view_unapproved` | `operator.forum.view_unapproved` |
| `filagora.forums.bypass_approval` | `operator.forum.bypass_approval` |
| `filagora.forums.announcements` | `operator.site_notifications.manage` |
| `filagora.settings.manage` | `operator.system.settings.manage` |
| `filagora.entitlements.manage` | `operator.entitlements.manage` |
| `filagora.entitlements.view` | `operator.entitlements.view` |
| `filagora.compliance.privacy_requests.view` | `operator.privacy.requests.view` |
| `filagora.compliance.privacy_requests` | `operator.privacy.requests.update` |
| `filagora.compliance.erase` | `operator.privacy.requests.delete` |
| `filagora.compliance.cookie_policies` | `operator.cookie_policies.manage` |
| `filagora.compliance.privacy_policies` | `operator.privacy_policies.manage` |
| `filagora.compliance.audit` | `operator.audit.view` |
| `filagora.logs.view` | `operator.audit.view` |
| `filagora.cms.manage` | `operator.cms.manage` |
| `filagora.cms.preview` | `operator.cms.preview` |
| `filagora.memberships.manage` | `operator.entitlements.manage` |
| `filagora.memberships.view_billing` | `operator.audit.view` |
| `filagora.plugins.moderate` | `operator.plugin.moderate` |
| `filagora.plugins.auto_publish` | `operator.plugin.auto_publish` |
| `filagora.plugins.security` | `operator.plugin.moderate` |
| `filagora.ai.chat` | `ai_chat.access` |
| `filagora.ai.view-usage` | `operator.audit.view` |
| `filagora.notifications.view` | `operator.users.update` |

### Using it

- **Declares the site's extra columns**, exactly, so `php artisan filagora:adopt` accepts the
  live tables and still reports anything undeclared: `forums.legacy_vbulletin_forum_id`
  (unique), `forums.is_plugin_support_forum`, `threads.legacy_vbulletin_thread_id` (unique) and
  `posts.legacy_post_id` (unique) and `reactions.legacy_reaction_id` (unique). A migration creates them, in the same place the live tables
  have them, for fresh development and test databases; on adoption it is recorded as run.
- **Swaps in model subclasses** (`Filagora\ZenCart\Models\Forum`, `Thread`, `Post`) that know
  the extra columns, through `filagora.models`. A model you already set there is kept.
- **Binds the Zen Cart rules** to the packages' extension points:

  | Contract | Rule |
  | --- | --- |
  | `SuperUserCheck` | users with the `super_admin` role (read through `hasRole()` on your user model) hold every entitlement |
  | `PaidAccessCheck` | "paid" is an active membership: your user model's `hasActiveMembership()`, or a `membership_expires_at` in the future |
  | `ContentModerationPolicy` | the user flags `always_moderate_forum_content` and `moderate_first_forum_post`: first-post users are moderated until something of theirs is approved, and may not post again while their first submission waits |
  | `PostSignatureResolver` | the user's `signature` column |

- **Maps the staff abilities to `operator.*` entitlement keys** (`filagora.forums.moderate` to
  `operator.forum.moderate`, `filagora.entitlements.manage` to `operator.entitlements.manage`,
  `filagora.logs.view` to `operator.audit.view`, and so on), replacing the packages' `gates` config. Core's
  shared `filagora.moderate_frontend` maps to `operator.forum.moderate_frontend`: moderation on the
  site's pages without the dashboard forum screens. The map lives in `config/filagora-zencart.php`.
- **Keeps staff keys out of membership plans**: `operator.*` and `filagora.*` are added to
  `filagora-memberships.reserved_entitlements`, so no plan may grant them.
- **Extends the cms package**: declares `cms_pages.legacy_vbulletin_content_id` (unique) the same
  way; registers the site's twelve block types (`promo_hero`, `donation_hero`, `donation_method`,
  `services_hero`, `provider_grid`, `about_hero` and the `home_*` blocks) with their forms, and
  the old `download_*` names as aliases (`download_hero` is `promo_hero`, and so on); starts every
  block form with `heading` / `subheading` (a type's own `title` is one of the two) and
  `heading_align`, and ends it with `background` (not on the call-to-action band); registers
  the menu link kinds `legal_page` (the page the `privacy_page` / `cookie_policy_page` settings
  name), `app_page` and `action` (logout), whose allowed references and route names are in
  `config/filagora-zencart.php` under `cms`; and maps `filagora.cms.manage` / `.preview` to
  `operator.cms.manage` / `.preview`.
- **Adds to the forums package's site announcements**: the targeting rules `membership` and
  `not_visited_days` (needs a `last_seen_at` column on your user model, configurable), and maps
  the announcements ability to `operator.site_notifications.manage`.
- **Extends the compliance package**: maps its six abilities to `operator.privacy.requests.view`,
  `.update` and `.delete`, `operator.cookie_policies.manage`, `operator.privacy_policies.manage`
  and `operator.audit.view`; and binds `ZenCartUserAnonymizer`, which replaces the site's identity
  columns on erasure, profile text included (list in `anonymize.attributes`), makes the password
  unusable, clears roles, permissions and two-factor, and removes the avatar file, sessions and
  password reset tokens. It also registers a `PrivacyContributor` (`old_forum`) that puts an
  imported member's link to their old forum account, and that account's `vb_user` and
  `vb_userfield` rows, into their export, and deletes them on erasure. A second one (`account`)
  exports the person's contacts, notifications and the names of their API keys and roles, and
  on erasure removes contacts in both directions and their notifications, with those others got
  about them. The anonymiser removes their API keys and roles, and the export's `user` section
  carries the profile columns (`export_user_attributes`). The packages cover their own tables;
  what only your application keeps needs a contributor you register with core.
- **Extends the newsletters package** (`filagora/filagora-newsletters`): maps its one ability to
  `operator.newsletter.manage`, and binds `CmsNewsletterMedia` so the newsletter logo, image blocks
  and editors use the CMS media library. The six newsletter tables are the package's; this profile
  keeps only `webhook_events`, the replay guard the host's mail webhooks use. A database that ran
  this profile's old newsletter migration (`2026_10_27_110000_create_newsletter_tables`) runs
  `php artisan filagora:adopt --package=newsletters` instead of migrating.
- **Seeds entitlement definitions** (`OperatorEntitlementSeeder`): the `operator.*` keys with
  their labels, for staging and test setups. It never creates grants, users or content.

It reads these columns from your users table and never adds them: `always_moderate_forum_content`,
`moderate_first_forum_post`, `signature`, `membership_expires_at` (the names are configurable
under `user_attributes`).

- **The plugin version check.** The URLs deployed Zen Cart stores call (`/plugin_check.php`, `/plugincheck/{id}`), a callable for a host's old `downloads.php` route, and the cache sync that keeps the version-check cache current. See [docs/plugin-versioncheck.md](docs/plugin-versioncheck.md).
- **The site's pages and pictures.** A migration creates the pages (with their blocks) and pictures found in `filagora-zencart.content.path`, only when they are missing, so a new site starts with its real content; the content is the site's to keep (the migration's header describes the file format).
- **The site's menus.** Another migration (`database/migrations/content`) creates the header, member, forum and footer menus and the two footer blocks if they are missing, with the live site's content. It never changes one that exists. Set `docs.base_url` first if you want the documentation links in them.
- **Staff screens.** `FilagoraZenCartPlugin` (register it on the panel beside the plugins package's plugin) adds the Zen Cart versions list, and the release list gets an encapsulated column and filters for encapsulated and Zen Cart version.
- **The Zen Cart corpora for the AI chat** (only with `filagora-ai` and `filagora-search` installed). The documentation: table `doc_pages` (its own module, `zencart-ai`, with an adoption snapshot), `php artisan docs:import` (a local checkout from `ZENCART_DOCS_PATH`, else a fresh clone of `ZENCART_DOCS_REPO_URL` at `ZENCART_DOCS_REF`), a search index `doc_pages` (words for the search page, vectors for the chat while embeddings are on; embedded a chunk at a time) and a chat retrieval source that offers the pages closest in meaning, linked to `LEGACY_DOCS_URL`. After an import run `php artisan filagora:search:reindex --index=doc_pages --sync-settings`.

  The Zen Cart source, the same way: tables `code_chunks` and `code_chunk_locations` (one row per unique piece of code, listing the versions that hold it), `php artisan zencart:ingest-code` (reads each configured tag, `filagora-zencart.code.tags`; then embeds what is new and updates the version lists of chunks already indexed, through `filagora-ai`'s `VectorBackfill`, so it stops before spending more if the provider or the search engine fails), a vector-only index `code_chunks` filled only by that command, a version detector ("Zen Cart 1.5.8a", "v2.0.1", "ZC158"; the latest release is assumed, and the answer says so, when a question names none) and a retrieval source that offers the code from the version asked about. Off until `AI_CODE_RETRIEVAL_ENABLED=true`.

  Plugin releases, so the chat can find a plugin by what it does: a vector-only index `plugin_release_vectors` (the live releases of live plugins, kept apart from the keyword index; indexed as releases are saved while embeddings are on; fill it with `php artisan filagora:search:reindex --index=plugin_release_vectors --sync-settings`) and a retrieval source that offers the plugin's page with the changelog as the excerpt.

## Requirements

PHP 8.4. Tested against MariaDB 11.4. Requires [`filagora/filagora-cms`](https://github.com/filagora/filagora-cms), [`filagora/filagora-compliance`](https://github.com/filagora/filagora-compliance), [`filagora/filagora-core`](https://github.com/filagora/filagora-core), [`filagora/filagora-entitlements`](https://github.com/filagora/filagora-entitlements), [`filagora/filagora-forums`](https://github.com/filagora/filagora-forums), [`filagora/filagora-memberships`](https://github.com/filagora/filagora-memberships), [`filagora/filagora-messages`](https://github.com/filagora/filagora-messages), [`filagora/filagora-notifications`](https://github.com/filagora/filagora-notifications) and [`filagora/filagora-plugins`](https://github.com/filagora/filagora-plugins).

## Install

```bash
composer require filagora/filagora-zencart
php artisan migrate
php artisan filagora:entitlements:sync
php artisan db:seed --class='Filagora\ZenCart\Seeders\OperatorEntitlementSeeder'
```

The site's tables have no prefix, so set `FILAGORA_TABLE_PREFIX=` (empty) in the environment
before you migrate or adopt. To start from a database that already holds the tables, run
`php artisan filagora:adopt --dry-run` instead of `migrate`: core, entitlements and forums, with
this package's extras, must each report adoptable with no differences.

## Configuration

`config/filagora-zencart.php` is merged with the host's copy, so list only what
differs. Publish it with `php artisan vendor:publish --tag=filagora-zencart-config`.

## Extending

Extend through documented contracts, events and registries. Anything not documented
is `@internal`.

Step-by-step guides: [set up a site on the profile](docs/set-up-a-site-on-the-profile.md) and [teach the chat Zen Cart](docs/teach-the-chat-zen-cart.md).

## Testing

```bash
composer test
```

Tests run against a real MariaDB, never SQLite, so engine behaviour (FULLTEXT,
`ONLY_FULL_GROUP_BY`, collation) matches production. Host and credentials come from
your environment; the database is always named `testing`, never your development one.

## Local development (DDEV)

`.ddev/` is included. `ddev start` creates both `db` and `testing` (run `ddev restart` once
if `testing` is missing), then `ddev exec vendor/bin/pest`.

## Licence

MIT. See [LICENSE](LICENSE).
