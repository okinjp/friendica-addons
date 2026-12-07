# Post Translate

On-demand post translation for Friendica via a self-hosted
LibreTranslate-compatible translation service.

> Unofficial community addon. It is not affiliated with the
> LibreTranslate project; it talks to any service that implements
> the LibreTranslate API, such as a self-hosted
> [LibreTranslate](https://libretranslate.com/) instance or
> [plamo-lt-bridge](https://github.com/okinjp/plamo-lt-bridge).

## How it works

- A footer script (`posttranslate.js`) adds a small "🌐 Translate"
  button under every post and expands the translation in place under
  the post body when clicked. Posts already in the reader's language
  get no button. The button calls the JSON API:
  `POST /posttranslate/api/translate` `{"uri_id": …, "target": …}`
  (target optional), guarded by an `X-PostTranslate: 1` header.
- Every post menu also gains a "Translate" entry (`item_photo_menu`
  hook) linking to `/posttranslate/view/{uri-id}` as a fallback.
- The view page fetches the post with the reader's permissions
  (`Post::selectOriginalForUser`), extracts title + plain-text body,
  translates it into the reader's language through the configured
  service and shows original and translation one below the other.
- Results are cached in the addon's own table `posttranslate_cache`,
  keyed by uri-id + target language + md5(title + body).
- By default only public/unlisted posts are translated, because the
  post text is sent to the translation service. The admin setting
  `scope` can widen this to any post the requesting user may see.
- If the service call fails temporarily (network failure or timeout,
  HTTP 429 or 5xx), the request is queued and retried in the
  background — see "Async retry" below.

## Async retry

Translation services can be temporarily slow or unreachable. When a
translation fails in a way that may heal, the addon queues it in its
`posttranslate_retry` table and an addon worker retries it after
+60 seconds, +5 minutes and +15 minutes (at most 3 attempts), with a
longer timeout (120 s) than the on-page call. Other 4xx errors are
permanent and are never retried. A successful retry lands in the
normal cache; the post's button polls a few times so the translation
can still appear in place, and otherwise turns into a "Check the
result" button. A cron hook re-wakes the worker if an entry was
lost. Queue rows for posts that disappear are dropped quietly.

## Mastodon API declaration

On cores that serve `GET /api/v1/instance/translation_languages`,
the addon answers the `translation_languages` hook with the
languages the configured service actually speaks (its `/languages`
list, cached in the node config for a day and refreshed with
backoff, so the frequently polled instance endpoint stays cheap).
Mastodon clients use this to decide whether to offer their
translate UI. Nothing is declared while no endpoint is configured,
and on cores without the endpoint the hook never fires.

## Requirements

- A Friendica node (developed and tested against Friendica 2026.08).
- The **frio** theme for the inline button. Other themes still get
  the post-menu entry and the view page.
- Your own LibreTranslate-compatible endpoint. **There is no default
  endpoint**: the addon stays inactive until an admin configures one,
  so post text is only ever sent to a service the node's own admin
  chose.

## Settings

Admin (Admin > Addons > Post Translate):

- **endpoint**: base URL of your LibreTranslate-compatible instance,
  without a trailing slash. Empty disables the feature.
- **api_key**: the instance's API key, if it uses one. Stored in the
  node config, never displayed. Empty field keeps the current key,
  `-` removes it.
- **timeout**: seconds to wait for the service (default 15).
- **max_chars**: characters per translation request (default 5000).
  Must stay within the limit of the API key in use (keyless
  LibreTranslate requests are usually limited to very short texts).
- **scope**: `public` (default) or `visible`.

User (Settings > Addons): show/hide the menu entry, and an optional
target-language override (default: account language).

## Language detection notes

Friendica's language mark is unreliable on short posts and on
languages that share a script. The addon therefore combines the mark
with script evidence from the visible text (see "Language evidence"
in `posttranslate.js`). The evidence rules currently cover Japanese
(kana), Chinese (Han with Chinese function characters) and Korean
(Hangul); readers of other languages mostly rely on the language
mark. Adding a language means adding one evidence rule in the JS
and, when the server side needs the same distrust, one mirror in
`posttranslate_item()`.

## Migrating from tenpu_translate

This addon was originally developed as `tenpu_translate` for one
node. On install it migrates what it finds from that predecessor:
node config (endpoint, API key, timeout, max_chars, scope), per-user
settings and the translation cache are copied to the
`posttranslate` names (existing posttranslate values win; the old
data is left untouched). Switch the old addon off and this one on,
and check the admin settings once.

## Localisation

All UI strings go through `DI::l10n()->t()` (source language:
English). Translation tables are hand-maintained `strings.php`
files: `lang/C/strings.php` holds the English source strings and
`lang/ja/strings.php` the Japanese translation, 38 strings each.
When a `t()` string is added or changed in `posttranslate.php`, add
it to both files in the same change and keep the `%s` / `%d`
placeholders identical between source and translation.

## License

AGPL-3.0-or-later. See the `LICENSE` file. Copyright (C) 2026
てんぷろん and contributors.

## Versions

- **0.5.0 (2026-12-07)** — Mastodon API `translation_languages`
  receiver: fills the core hook from the service's `/languages`
  list (day-long config cache, hourly backoff on failure, codes
  reduced to their primary subtag). Declares nothing while no
  endpoint is configured; harmless on cores without the endpoint.
- **0.4.1 (2026-12-05)** — wording only: the Japanese waiting label
  now reads 「再試行を待機中…」. No behaviour change.
- **0.4.0 (2026-12-05)** — background retry of failed translations:
  temporary failures (network/timeout, 429, 5xx) are queued in the
  new `posttranslate_retry` table and retried by an addon worker
  (+60s / +5min / +15min, max 3 attempts, 120 s timeout); the API
  answers 202 `retry_queued`, gains a cache-only `{"check": true}`
  probe (`ok` / `pending` / `failed`), and the button polls for the
  result. New UI strings: 41 per language table.
- **0.3.0 (2026-12-04)** — renamed from tenpu_translate to
  posttranslate and generalised for any Friendica node: no default
  endpoint (inactive until an admin configures their own service),
  generic README, and an install-time migration that carries over
  config, user settings and the cache from tenpu_translate.
- **0.2.6 (2026-12-04)** — i18n tables added: `lang/C/strings.php`
  (English source) and `lang/ja/strings.php` (Japanese), 38 strings
  each, so a Japanese UI renders in Japanese instead of falling back
  to English. No behaviour change.
- **0.2.5 (2026-12-02)** — language evidence by proportion, not raw
  counts. Field diagnosis showed the real cause of a missing button
  on a Simplified Chinese post: the detector's mark was "zh" all
  along, but frio's rendered content carried 5 stray kana among
  536 Han — enough to break the Chinese rule's `kana === 0`
  condition and to pass its kana rule vacuously (`kana >= latin`
  with latin = 0). Rules now compare kana against the Han count
  (Chinese: kana < han/4; Japanese: kana >= han/4), and URLs, emoji
  shortcodes and mentions are stripped before counting. The
  server-side kana check mirrors the proportion rule.
- **0.2.3 (2026-12-02)** — evidence-based language decisions:
  Chinese posts get a button even when the language mark disagrees;
  a Hangul rule covers the same failure shape for Korean;
  server-side, a stored source equal to the target is only trusted
  with kana evidence, otherwise the service's auto-detection decides.
- **0.2.2 (2026-11-17)** — the kana heuristic also overrides a wrong
  language mark: Friendica's detector mislabels short Japanese posts
  (observed `lang="en"`/`lang="ro"` on kana text), so predominantly
  kana posts never get a button for Japanese readers.
- **0.2.1 (2026-11-17)** — posts without a language mark no longer
  get a button when their text is predominantly kana and the
  reader's target is Japanese.
- **0.2.0 (2026-11-17)** — inline display: footer button under
  posts, JSON API, translation expands in place under the post body
  with a "Hide translation" toggle. The view page stays as a
  fallback.
- **0.1.0 (2026-11-17)** — first version (as tenpu_translate):
  menu entry + dedicated view page, admin/user settings, DB cache.
