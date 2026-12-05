---
title: Set up a site on the Zen Cart profile
weight: 20
description: Install the profile on a Zen Cart style database, adopt the existing tables, map the staff abilities and seed the staff entitlements.
doc_type: how-to
---

You end up with a site whose tables, staff abilities and Zen Cart rules come from the profile, on top of the generic packages.

## Before you start

- A Laravel 13 and Filament 5 application on PHP 8.4, with MariaDB.
- The packages the profile needs: cms, compliance, core, entitlements, forums, memberships, messages, notifications and plugins. Composer installs them with the profile.
- A users table with the columns the profile reads: `always_moderate_forum_content`, `moderate_first_forum_post`, `signature` and `membership_expires_at`. The profile never adds them, and the names are configurable under `user_attributes`.

## Steps

1. Install the profile and publish its config. The file is merged with your copy, so list only what differs:

   ```bash
   composer require filagora/filagora-zencart
   php artisan vendor:publish --tag=filagora-zencart-config
   ```

2. Set the table prefix to empty before you migrate or adopt, because the site's tables have none:

   ```dotenv
   FILAGORA_TABLE_PREFIX=
   ```

3. Create the tables. On a database that already holds them, adopt instead and read the report first. Core, entitlements and forums, with this package's extras, must each report adoptable with no differences:

   ```bash
   php artisan filagora:adopt --dry-run
   php artisan filagora:adopt
   ```

   On an empty database, run `php artisan migrate`. The profile's migration adds the extra columns in the same place the live tables have them: `forums.legacy_vbulletin_forum_id`, `forums.is_plugin_support_forum`, `threads.legacy_vbulletin_thread_id`, `posts.legacy_post_id` and `reactions.legacy_reaction_id`.

4. Sync the entitlement definitions, then seed the staff keys for staging and tests. The seeder creates the `operator.*` keys with their labels. It never creates grants, users or content:

   ```bash
   php artisan filagora:entitlements:sync
   php artisan db:seed --class='Filagora\ZenCart\Seeders\OperatorEntitlementSeeder'
   ```

5. Check how the staff abilities map. The profile replaces each package's `gates` with `operator.*` entitlement keys, such as `filagora.forums.moderate` to `operator.forum.moderate`. The map is in `config/filagora-zencart.php`. Give each key to the staff who need it with the entitlements package. No membership plan can grant one, because `operator.*` and `filagora.*` are added to the reserved entitlements.

6. Register the Zen Cart screens on your Filament panel beside the plugins package's plugin:

   ```php
   ->plugins([
       FilagoraPluginsPlugin::make(),
       FilagoraZenCartPlugin::make(),
   ])
   ```

   It adds the Zen Cart versions list, and the release list gets encapsulated and Zen Cart version columns and filters.

7. Know the rules it binds. Users with the `super_admin` role hold every entitlement. Paid means an active membership, read from `hasActiveMembership()` on your user model or a `membership_expires_at` in the future. A user flagged `moderate_first_forum_post` is moderated until something of theirs is approved, and cannot post again while their first submission waits. Each user's `signature` is their post signature.

## Check it worked

`php artisan filagora:adopt --dry-run` reports no differences. A user with `operator.forum.moderate` can moderate forums, and the same user without it cannot. A membership plan cannot be given an `operator.*` key.

## Related

- [Teach the chat Zen Cart](/docs/packages/zencart/teach-the-chat-zen-cart/)
- [Plugin version check](/docs/packages/zencart/plugin-versioncheck/)
- [Zen Cart profile package reference](/docs/packages/zencart/)
