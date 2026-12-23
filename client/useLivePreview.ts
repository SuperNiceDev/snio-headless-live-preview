"use client";

/**
 * React-Hook nach dem Vorbild von Payloads useLivePreview().
 *
 *   const { data, isLoading } = useLivePreview({
 *     initialData: page,                        // normal geladene Daten
 *     serverURL: 'https://cms2.supernice.io',   // Origin des WP-Admins
 *   });
 *
 * Ausserhalb der Vorschau (kein ?snio_headless_live_preview=1) gibt der Hook einfach
 * initialData zurueck und tut sonst nichts.
 */
import { useEffect, useState } from "react";

import { isLivePreview, subscribe } from "./snd-live-preview";

type Options<T> = {
  initialData: T;
  serverURL?: string;
  /** Standard: initialData.id - Updates fuer andere Seiten werden ignoriert. */
  id?: number | string;
};

export function useLivePreview<T>({ initialData, serverURL, id }: Options<T>): {
  data: T;
  isLoading: boolean;
  isLive: boolean;
} {
  const [data, setData] = useState<T>(initialData);
  const [isLive, setIsLive] = useState(false);
  const [isLoading, setIsLoading] = useState(false);

  const targetId = id ?? (initialData as { id?: number | string } | null)?.id;

  // Neue initialData (z. B. nach Navigation) uebernehmen.
  useEffect(() => {
    setData(initialData);
  }, [initialData]);

  useEffect(() => {
    if (!isLivePreview()) return;

    setIsLive(true);
    setIsLoading(true);

    return subscribe<T>({
      serverURL,
      id: targetId,
      callback: (next) => {
        setData(next);
        setIsLoading(false);
      },
    });
  }, [serverURL, targetId]);

  return { data, isLoading, isLive };
}
