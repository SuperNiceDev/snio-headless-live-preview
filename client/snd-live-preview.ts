/**
 * SND Live Preview - Frontend-Client (ES-Modul)
 *
 * Zum Kopieren in React-/Next.js-Projekte. Inhaltlich identisch mit
 * assets/client/snd-live-preview.js, das WordPress selbst ausliefert.
 */

export const MESSAGE_TYPE = "snd-live-preview";
export const QUERY_VAR = "snio_headless_live_preview";

const REANNOUNCE_MS = 2000;

export type LivePreviewMessage<T> = {
  type: typeof MESSAGE_TYPE;
  event: "update";
  id: number;
  postType: string;
  data: T;
};

export type SubscribeOptions<T> = {
  /** Origin des WordPress-Admins, z. B. "https://cms2.supernice.io". Standard: eigene Origin. */
  serverURL?: string;
  /** Nur Updates fuer diesen Beitrag annehmen (wichtig, wenn im iframe navigiert wird). */
  id?: number | string;
  callback: (data: T, message: LivePreviewMessage<T>) => void;
};

export function isLivePreview(): boolean {
  if (typeof window === "undefined") return false;
  return new URLSearchParams(window.location.search).has(QUERY_VAR);
}

function getTarget(): Window | null {
  if (window.opener && window.opener !== window) return window.opener as Window;
  return window.parent !== window ? window.parent : null;
}

function toOrigin(serverURL?: string): string {
  return new URL(serverURL || window.location.href, window.location.href)
    .origin;
}

export function ready(
  options: { serverURL?: string; session?: string } = {},
): void {
  const target = getTarget();
  if (!target) return;
  target.postMessage(
    { type: MESSAGE_TYPE, ready: true, session: options.session },
    toOrigin(options.serverURL),
  );
}

/**
 * Meldet sich beim Editor an und ruft `callback` bei jeder Aenderung im
 * Formular auf. `data` hat dieselbe Form wie die Antwort von
 * /wp/v2/{rest_base}/{id} (mit den REST-Parametern aus den Plugin-
 * Einstellungen).
 */
export function subscribe<T = unknown>(
  options: SubscribeOptions<T>,
): () => void {
  if (typeof window === "undefined" || !getTarget()) return () => {};

  const origin = toOrigin(options.serverURL);
  const session = Math.random().toString(36).slice(2) + Date.now().toString(36);

  const listener = (event: MessageEvent) => {
    if (event.origin !== origin) return;
    const message = event.data as LivePreviewMessage<T> | undefined;
    if (!message || message.type !== MESSAGE_TYPE || message.event !== "update")
      return;
    if (options.id != null && String(message.id) !== String(options.id)) return;
    options.callback(message.data, message);
  };

  window.addEventListener("message", listener);
  ready({ serverURL: options.serverURL, session });

  // Pop-up: der Editor laedt beim Speichern neu und muss das Fenster
  // danach wiederfinden.
  const interval = window.opener
    ? window.setInterval(
        () => ready({ serverURL: options.serverURL, session }),
        REANNOUNCE_MS,
      )
    : null;

  return () => {
    window.removeEventListener("message", listener);
    if (interval) window.clearInterval(interval);
  };
}
