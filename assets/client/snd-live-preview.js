/**
 * SND Live Preview - Frontend-Client
 *
 * Gegenstueck zum Admin-Panel. Wird vom Plugin automatisch eingebunden,
 * wenn die Seite mit ?snio_headless_live_preview=1 aufgerufen wird, und steht dann
 * als window.SndLivePreview bereit.
 *
 *   var unsubscribe = SndLivePreview.subscribe({
 *     serverURL: webAppConfig.domain, // Origin des WordPress-Admins
 *     id: pageId,                     // optional: nur Updates fuer diese Seite
 *     callback: function (data) {     // data = Antwort von /wp/v2/pages/{id}
 *       render(data);
 *     },
 *   });
 *
 * Inhaltlich identisch mit client/snd-live-preview.ts (fuer Bundler).
 */
(function (root, factory) {
  var api = factory();
  if (typeof module === "object" && module.exports) {
    module.exports = api;
  } else {
    root.SndLivePreview = api;
  }
})(typeof self !== "undefined" ? self : this, function () {
  "use strict";

  var TYPE = "snd-live-preview";
  var QUERY_VAR = "snio_headless_live_preview";
  var REANNOUNCE_MS = 2000;

  function isLivePreview() {
    if (typeof window === "undefined") {
      return false;
    }
    try {
      return new URLSearchParams(window.location.search).has(QUERY_VAR);
    } catch (e) {
      return false;
    }
  }

  function getTarget() {
    if (window.opener && window.opener !== window) {
      return window.opener;
    }
    return window.parent !== window ? window.parent : null;
  }

  function toOrigin(serverURL) {
    return new URL(serverURL || window.location.href, window.location.href)
      .origin;
  }

  function randomId() {
    return Math.random().toString(36).slice(2) + Date.now().toString(36);
  }

  /**
   * Meldet dem Editor, dass die Seite bereit ist. Der Editor antwortet
   * mit dem aktuellen Formularstand.
   */
  function ready(options) {
    var target = getTarget();
    if (!target) {
      return;
    }
    target.postMessage(
      { type: TYPE, ready: true, session: options && options.session },
      toOrigin(options && options.serverURL),
    );
  }

  /**
   * @param {{ serverURL?: string, id?: number|string, callback: function(object, object): void }} options
   * @returns {function(): void} unsubscribe
   */
  function subscribe(options) {
    if (typeof window === "undefined" || !getTarget()) {
      return function () {};
    }

    var origin = toOrigin(options.serverURL);
    var session = randomId();
    var id = options.id;

    function listener(event) {
      if (event.origin !== origin) {
        return;
      }
      var message = event.data;
      if (!message || message.type !== TYPE || message.event !== "update") {
        return;
      }
      if (
        id !== undefined &&
        id !== null &&
        String(message.id) !== String(id)
      ) {
        return;
      }
      options.callback(message.data, message);
    }

    window.addEventListener("message", listener);
    ready({ serverURL: options.serverURL, session: session });

    // Im Pop-up: Der Editor laedt beim Speichern neu und kennt das
    // Fenster danach nicht mehr. Regelmaessig melden, damit er es
    // wieder uebernimmt. Gleiche session = keine doppelten Updates.
    var interval = null;
    if (window.opener) {
      interval = window.setInterval(function () {
        ready({ serverURL: options.serverURL, session: session });
      }, REANNOUNCE_MS);
    }

    return function unsubscribe() {
      window.removeEventListener("message", listener);
      if (interval) {
        window.clearInterval(interval);
      }
    };
  }

  return {
    MESSAGE_TYPE: TYPE,
    QUERY_VAR: QUERY_VAR,
    isLivePreview: isLivePreview,
    ready: ready,
    subscribe: subscribe,
  };
});
