# Media Proxy

Serves remote post image previews through a Misskey-compatible
media proxy (such as
[media-proxy-rs](https://github.com/misskey-dev/media-proxy-rs))
instead of fetching the original image through this node when a
post is first viewed.

## Why

Friendica does not store a copy of remote attachments. When a post
arrives, the original image is downloaded once to read its
dimensions and blurhash, and the bytes are discarded. The timeline
preview (`/photo/preview/640/{id}`) then fetches the original again
— signed, on the spot — and shrinks it. For an image that is
already small enough not to shrink, the full original is streamed
to whoever views the post first: a 560×560, 4.4 MB animated GIF
took 20–30 seconds to appear on the node this addon was written
for.

Misskey-family servers solve the same problem with a media proxy:
preview URLs are rewritten to the proxy, which fetches and converts
the image once and serves it behind a CDN cache with a one-year
lifetime. This addon applies the same rewriting to Friendica's web
UI. If the proxy URL points at the same proxy a Misskey-family
node uses, the cache is shared: an image already viewed there
displays immediately here, and vice versa.

## How it works

The addon hooks `prepare_body_final` and rewrites preview image
sources in the rendered post body:

- static form: `{proxy}/static.webp?url={original}&static=1` —
  first frame, fitted into 498×422 (the Misskey thumbnail form)
- image form: `{proxy}/image.webp?url={original}` — animation and
  dimensions kept, converted to WebP

Only remote image attachments are rewritten. Local uploads and
attachments with a locally stored preview keep their existing URLs,
and the link to the full-size view is never changed. Every
rewritten image carries an `onerror` fallback to this node's own
preview URL.

Scope is the web UI post body only. The Mastodon API
`preview_url`, avatars, custom emojis and link previews are not
touched; an addon has no seam for those.

## Settings

Admin > Addons > Media Proxy. The addon is inactive until a proxy
URL is set.

- **Media proxy URL** — base URL of a Misskey-compatible media
  proxy, e.g. `https://media.example.com/proxy`. Must use https.
  Empty disables the addon.
- **Preview form** — `hybrid` (default), `static` or `image`.
  Hybrid keeps animation only for animated images (GIF, WebP,
  APNG) up to the size limit below and uses the static form for
  everything else. Still images take the static form in hybrid
  mode: it is the smallest response and the form Misskey-family
  nodes cache as thumbnails. The cost is resolution — the static
  form fits into 498×422 while Friendica's own preview is 640px
  wide, so previews are slightly softer on wide or high-density
  displays. Choose `image` if sharpness and animation matter more
  than size; choose `static` for the smallest possible previews.
- **Hybrid animation size limit (bytes)** — default 1048576
  (1 MiB). Animated originals larger than this become static
  thumbnails in hybrid mode, because converting and serving a
  large animation is exactly the cost the proxy is meant to avoid
  repeating. An unknown size counts as large.
- **Also rewrite sensitive posts** — off by default (see below).
- **Public posts only** — on by default. Turning it off also
  rewrites unlisted posts. Private (followers-only and direct)
  posts are never rewritten.

## Please read before enabling

- **Viewer IP addresses become visible to the proxy operator.**
  Browsers load previews directly from the proxy host. Only point
  this addon at a proxy you operate yourself or whose operator you
  trust with your users' IP addresses and reading habits. Never
  point it at another instance's proxy without that operator's
  agreement: that spends their bandwidth and conversion capacity
  and exposes your users to them.
- **Copies in the proxy cache outlive the post.** A rewritten URL
  leaves a copy of the image in the CDN cache in front of the
  proxy, typically with a one-year lifetime. Deleting the post or
  narrowing its visibility does not recall that copy. That is why
  private posts are never rewritten and sensitive and unlisted
  posts are excluded by default.
- **Origins that require signed fetching will fail over.** Some
  servers only serve media to signed requests (authorized fetch).
  The proxy fetches unsigned, so those images fail at the proxy
  and the browser falls back to this node's preview URL via
  `onerror`. The same fallback covers a proxy outage.
- **Animation stops in the timeline for large animated images**
  in hybrid and static mode: the preview is the first frame, and
  the animation plays in the full-size view. This matches how
  Misskey-family timelines behave.

## Requirements

- A Misskey-compatible media proxy reachable over https, with a
  cache (CDN or reverse proxy) in front of it. The proxy itself
  does not cache; without a cache in front, every view converts
  again and little is gained.
- Friendica 2026.08 or later (developed against 2026.08-rc).

## License

AGPL-3.0-or-later.
