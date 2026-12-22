import { useCallback, useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { useTranslation } from 'react-i18next';
import { showError } from '../utils/alerts';

export type DownloadStatus = 'none' | 'preparing' | 'ready' | 'failed';

export interface DownloadState {
  status: DownloadStatus;
  error: string | null;
  /** null while the job waits in the queue, then 0-99 while the file is being built. */
  progress: number | null;
  url?: string;
}

export interface TrackedDownload {
  id: string;
  title: string;
}

interface DownloadUrls {
  status: (id: string) => string;
  start: (id: string) => string;
}

const POLL_INTERVAL_MS = 2000;

/**
 * Starts MP4 prepares and follows them until the file is ready.
 *
 * Bunny videos are remuxed on the server first, so a start usually answers "preparing";
 * every preparing id is then polled. A file the user asked for in this page session
 * downloads by itself once ready; the caller also gets its url to show as a link, in case
 * the browser blocks the automatic download.
 */
export function useVideoDownloads(urls: DownloadUrls) {
  const { t } = useTranslation();
  const [downloads, setDownloads] = useState<Record<string, DownloadState>>({});
  const [tracked, setTracked] = useState<TrackedDownload[]>([]);
  const autoDownload = useRef(new Set<string>());
  const inFlight = useRef(new Set<string>());
  const urlsRef = useRef(urls);
  urlsRef.current = urls;

  /** States from a list response; ids started in this session keep their fresher state. */
  const seed = useCallback((rows: { id: string; download?: DownloadState }[]) => {
    setDownloads((prev) => {
      const next = { ...prev };
      rows.forEach((row) => {
        if (row.download && !autoDownload.current.has(row.id)) next[row.id] = row.download;
      });
      return next;
    });
  }, []);

  const start = useCallback(async (id: string, title = '') => {
    try {
      const res = await axios.post(urlsRef.current.start(id));
      const state: DownloadState = res.data;

      setDownloads((prev) => ({ ...prev, [id]: state }));
      setTracked((prev) => (prev.some((item) => item.id === id) ? prev : [...prev, { id, title }]));

      if (state.status === 'ready' && state.url) {
        window.location.href = state.url;
      } else {
        autoDownload.current.add(id);
      }
    } catch (err: any) {
      const code = err.response?.data?.code;
      const message = code === 'BANDWIDTH_LIMIT_REACHED'
        ? t('videoDownload.bandwidthLimit')
        : code === 'TOO_MANY_DOWNLOADS'
          ? t('videoDownload.tooManyDownloads')
          : err.response?.data?.message || t('videoDownload.startFailed');
      showError(message);
    }
  }, [t]);

  const dismiss = useCallback((id: string) => {
    autoDownload.current.delete(id);
    setTracked((prev) => prev.filter((item) => item.id !== id));
  }, []);

  const preparingIds = Object.keys(downloads)
    .filter((id) => downloads[id]?.status === 'preparing')
    .sort()
    .join(',');

  useEffect(() => {
    if (!preparingIds) return;

    const ids = preparingIds.split(',');

    const poll = (id: string) => {
      // A slow answer must not overlap the next tick and report the same change twice.
      if (inFlight.current.has(id)) return;
      inFlight.current.add(id);

      axios.get(urlsRef.current.status(id))
        .then((res) => {
          const state: DownloadState = res.data;

          setDownloads((prev) => {
            const before = prev[id];
            if (before && before.status === state.status && before.progress === state.progress) return prev;
            return { ...prev, [id]: state };
          });

          if (state.status === 'ready' && state.url && autoDownload.current.has(id)) {
            autoDownload.current.delete(id);
            window.location.href = state.url;
          } else if (state.status === 'failed') {
            autoDownload.current.delete(id);
            showError(t('videoDownload.prepareFailed', { error: state.error || '' }));
          } else if (state.status === 'none') {
            // Never fall back to "Download" silently: the job died or its file is unreadable.
            autoDownload.current.delete(id);
            showError(t('videoDownload.prepareStopped'));
          }
        })
        .catch(() => {
          // A missed poll is retried on the next tick.
        })
        .finally(() => inFlight.current.delete(id));
    };

    const timer = setInterval(() => ids.forEach(poll), POLL_INTERVAL_MS);

    return () => clearInterval(timer);
  }, [preparingIds, t]);

  return { downloads, tracked, start, seed, dismiss };
}

/** The label for a preparing state: queued, or the percentage done. */
export function preparingLabel(state: DownloadState, t: (key: string, options?: any) => string): string {
  return state.progress === null
    ? t('videoDownload.queued')
    : t('videoDownload.preparing', { progress: state.progress });
}
