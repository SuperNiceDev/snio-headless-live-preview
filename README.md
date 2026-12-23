# SNIO Headless Live Preview

Live preview for headless WordPress, modelled on
[Payload CMS Live Preview](https://payloadcms.com/docs/live-preview/overview):
your frontend runs in an iframe next to the editor form and receives every
change immediately, without saving.

Works with any frontend that can run JavaScript in the browser: React,
Next.js, Vue, Svelte, plain JS, or a theme on the same WordPress install.

## Requirements

- WordPress 6.0 or later
- PHP 7.4 or later
- Classic Editor (e.g. the *Classic Editor* plugin). The block editor is not
  supported.
- Optional: Advanced Custom Fields. ACF fields are included in the preview if
  ACF is active.

## How it works

```
 Editor (#post form)                             Frontend (iframe / pop-up)
 ───────────────────                             ──────────────────────────
                                   ◄──────────── { type, ready: true, session }
 Change (input / ACF / TinyMCE)
   │  debounced
   ▼
 POST /wp-json/snd-live-preview/v1/preview/{id}
   │  ACF values in memory only
   │  internal GET /wp/v2/{rest_base}/{id}
   ▼
 Response = REST response with the unsaved values
                                   ────────────► { type, event: 'update', id, data }
```

`data` has **exactly the shape** of `/wp/v2/{rest_base}/{id}`, using the REST
parameters from the settings. Your frontend needs no merge logic: it simply
replaces its page data with `data`.

Nothing is written to the database. ACF intercepts all writes while it
simulates the save, and all post meta writes are blocked for the duration of
the request.

## Installation

1. Upload the plugin folder to `wp-content/plugins/`, or install the ZIP via
   **Plugins → Add New → Upload Plugin**.
2. Activate the plugin.
3. Configure it under **Settings → Live Preview**.
4. Connect your frontend (see below).

## Settings

| Setting             | Default                | Description                                                                                       |
| ------------------- | ---------------------- | ------------------------------------------------------------------------------------------------- |
| Post types          | Pages                  | Post types that get the Live Preview button. Only types with `show_in_rest` are available.        |
| Frontend domain     | WordPress domain       | Origin of your frontend, without path. The path is taken from the post's permalink.               |
| REST parameters     | `acf_format=standard`  | Query string for the internal REST call. Use the same parameters your frontend uses.              |
| Breakpoints         | Mobile, Tablet, Desktop | One device per line: `Label\|Width\|Height`.                                                      |
| Delay (ms)          | `300`                  | Debounce after the last input before the preview updates.                                         |
| Open automatically  | off                    | Show the preview when the editor opens. Otherwise the browser remembers the last state.          |

Example: WordPress runs at `https://cms.example.com`, the frontend at
`https://www.example.com`. With **Frontend domain** set to
`https://www.example.com`, the permalink `https://cms.example.com/about/`
opens as:

```
https://www.example.com/about?snio_headless_live_preview=1
```

For local development, use your dev server's origin, e.g.
`http://localhost:3000` (Next.js), `http://localhost:5173` (Vite) or
`http://localhost:8080` (webpack).

If you use ACF, enable **Show in REST API** on the field groups, otherwise
`acf` is missing from the response.

## Connecting the frontend

The frontend detects the preview by the `snio_headless_live_preview` query
parameter, announces itself to the editor and receives updates via
`postMessage`. Without a client, the iframe only shows the saved state, and
the panel shows a notice after 4 seconds.

### Theme on the same WordPress install

With `?snio_headless_live_preview=1` the plugin enqueues the client
automatically as `window.SndLivePreview`:

```js
if (window.SndLivePreview && SndLivePreview.isLivePreview()) {
  SndLivePreview.subscribe({
    serverURL: 'https://cms.example.com',
    id: page.id,
    callback: (data) => render(data),
  });
}
```

### Separate frontend (React, Next.js, …)

Copy `client/snd-live-preview.ts` and `client/useLivePreview.ts` from this
plugin into your project.

React hook:

```tsx
'use client';
import { useLivePreview } from './live-preview/useLivePreview';

export function PageView({ page }) {
  const { data } = useLivePreview({
    initialData: page,
    serverURL: 'https://cms.example.com',
  });

  return <Page data={data} />;
}
```

Outside the preview, the hook returns `initialData` and does nothing else.

Framework-agnostic:

```ts
import { isLivePreview, subscribe } from './live-preview/snd-live-preview';

if (isLivePreview()) {
  const unsubscribe = subscribe({
    serverURL: 'https://cms.example.com',
    id: page.id,
    callback: (data) => render(data),
  });
}
```

| Option      | Description                                                                                  |
| ----------- | -------------------------------------------------------------------------------------------- |
| `serverURL` | Origin of the WordPress admin. Messages from other origins are ignored. Default: own origin. |
| `id`        | Only accept updates for this post. Default in the hook: `initialData.id`.                    |
| `callback`  | Called with the new data on every change in the editor.                                      |

## Security

- The preview endpoint requires a logged-in user with `edit_post` capability
  for the post, authenticated via the standard WordPress REST nonce.
- Messages are only accepted from the configured origins, in both directions.
- Preview requests are sent with no-cache headers, so they do not end up in
  browser or proxy caches.
- The preview never writes to the database.

## FAQ

**The iframe stays blank or shows an error.**
Your frontend must be allowed to run in an iframe on the WordPress domain. It
must not send `X-Frame-Options: DENY` or a `Content-Security-Policy` with
`frame-ancestors` that excludes the WordPress origin.

**The preview only shows the saved state.**
The frontend client is not connected. Check that the page loads the client,
that `serverURL` matches the WordPress admin origin, and that the query
parameter is still in the URL.

**ACF fields are missing.**
Enable **Show in REST API** on the field group and check the REST parameters
in the settings.

## Extending

| Filter                         | Purpose                                      |
| ------------------------------ | -------------------------------------------- |
| `snd_live_preview_url`         | adjust the iframe URL per post               |
| `snd_live_preview_rest_route`  | use a different REST endpoint as data source |
| `snd_live_preview_data`        | modify the preview data before it is sent    |

## Limitations

- Classic Editor only.
- Taken from the form: title, content, excerpt, slug and all ACF fields.
  Taxonomies, featured image and other meta boxes show the saved state.
- Navigating inside the iframe to a page without a client gives no warning.
  Updates are filtered by `id`, so the other page stays unchanged.

## Changelog

### 1.0.0

- Initial release.

## License

GPL-2.0-or-later
