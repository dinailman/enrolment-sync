import { useEffect, useState } from 'react';
import type { Filters, Page } from './api';

type Load<T> = (id: string, filters: Filters, signal: AbortSignal) => Promise<Page<T>>;

/**
 * Loads one page of a list, and loads again when the filters change.
 *
 * @param load Must be the same function on every render
 */
export function usePage<T>(load: Load<T>, id: string, filters: Filters) {
  const [page, setPage] = useState<Page<T> | null>(null);
  const [error, setError] = useState<string | null>(null);
  const key = JSON.stringify(filters);

  useEffect(() => {
    const controller = new AbortController();

    load(id, JSON.parse(key) as Filters, controller.signal).then(
      (loaded) => {
        // An answer to an earlier choice of filters must not replace a newer one.
        if (!controller.signal.aborted) {
          setPage(loaded);
          setError(null);
        }
      },
      (reason: unknown) => {
        if (!controller.signal.aborted) {
          setError(reason instanceof Error ? reason.message : String(reason));
        }
      },
    );

    return () => controller.abort();
  }, [load, id, key]);

  return { page, error };
}
