---
title: Teach the chat Zen Cart
weight: 30
description: Import the Zen Cart documentation, ingest the source code by version, and index plugin releases so the AI chat can answer from them.
doc_type: how-to
---

You end up with a chat that cites the Zen Cart documentation, quotes the code of the version a person asks about, and finds plugins by what they do.

## Before you start

- [The chat turned on](/docs/packages/ai/turn-on-the-chat/), with embeddings enabled.
- `filagora/filagora-ai` and `filagora/filagora-search` installed, and a search engine that stores vectors.
- Git on the server, if you let the commands clone the repositories.

## Steps

1. Import the documentation. Point `ZENCART_DOCS_PATH` at a local checkout, or leave it unset and the command clones `ZENCART_DOCS_REPO_URL` at `ZENCART_DOCS_REF` (the public documentation repository, `master`). Set `LEGACY_DOCS_URL` to where the pages are published, because the chat cites them with it and there is no default:

   ```dotenv
   LEGACY_DOCS_URL=https://docs.example.com
   ```

   ```bash
   php artisan docs:import --dry-run
   php artisan docs:import --clear-missing
   php artisan filagora:search:reindex --index=doc_pages --sync-settings
   ```

   It reads the user and developer pages into the `doc_pages` table. `--clear-missing` removes rows whose source file has gone. The reindex builds the index, with words for the search page and vectors for the chat while embeddings are on.

2. List the versions of the code to ingest. In `config/filagora-zencart.php` under `code.tags`, an entry is a release tag, or `label => ref` for a branch:

   ```php
   'tags' => [
       'v2.1.0', 'v2.2.2',
       'v3.0-dev' => 'master',
   ],
   ```

   Every version costs embeddings, and the full list of releases from 1.5.7 costs about three and a half times what one version does. Start with the few you need.

3. Ingest the code. Each unique piece of code is stored once, with the versions that hold it listed against it:

   ```bash
   php artisan zencart:ingest-code --dry-run
   php artisan zencart:ingest-code
   ```

   It clones `ZENCART_CODE_REPO_URL` for each tag, or reads `--path` for one version. `--no-embed` loads the code and leaves the embedding for later with `--embed-only`. It embeds through the AI package's backfill, so it stops before spending more if the provider or the search engine fails. `--batch-size` and `--sleep-ms` keep the load off the server.

4. Switch the code search on once the index is filled. Until then the chat does not search it:

   ```dotenv
   AI_CODE_RETRIEVAL_ENABLED=true
   AI_CODE_RETRIEVAL_TOP_K=4
   ```

   A question that names a version ("Zen Cart 1.5.8a", "v2.0.1", "ZC158") gets the code of that version. With none named, the latest release is assumed and the answer says so.

5. Index the plugin releases, so the chat can find a plugin by what it does. They are indexed as releases are saved while embeddings are on, so fill what already exists once:

   ```bash
   php artisan filagora:search:reindex --index=plugin_release_vectors --sync-settings
   ```

   The chat offers the plugin's page, with the changelog as the excerpt.

## Check it worked

Ask the chat how a documented feature works: the answer links to a page at your `LEGACY_DOCS_URL`. Ask about a function in a version you ingested: the answer quotes that version's code. Ask for a plugin that does something: it names one with a link.

## Related

- [Add a retrieval source](/docs/packages/ai/add-a-retrieval-source/)
- [Set up a site on the Zen Cart profile](/docs/packages/zencart/set-up-a-site-on-the-profile/)
- [Zen Cart profile package reference](/docs/packages/zencart/)
