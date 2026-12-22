import { useTranslation } from 'react-i18next';
import { CheckCircle2, Download, Loader2, RotateCcw, X, XCircle } from 'lucide-react';
import { DownloadState, TrackedDownload, preparingLabel } from '../hooks/useVideoDownloads';

/** A thin bar for a prepare's progress; indeterminate (empty) while still queued. */
export function DownloadProgressBar({ progress }: { progress: number | null }) {
  return (
    <div
      role="progressbar"
      aria-valuemin={0}
      aria-valuemax={100}
      aria-valuenow={progress ?? undefined}
      style={{ height: '4px', borderRadius: '2px', background: 'rgba(255,255,255,0.08)', overflow: 'hidden' }}
    >
      <div
        style={{
          height: '100%',
          width: `${progress ?? 0}%`,
          background: 'var(--primary)',
          borderRadius: '2px',
          transition: 'width 0.6s ease',
        }}
      />
    </div>
  );
}

interface DownloadsTrayProps {
  items: TrackedDownload[];
  downloads: Record<string, DownloadState>;
  onRetry: (id: string, title: string) => void;
  onDismiss: (id: string) => void;
}

/**
 * The downloads started on this page: progress while the file is prepared, then a link
 * to it (the browser also starts the download by itself).
 */
export default function DownloadsTray({ items, downloads, onRetry, onDismiss }: DownloadsTrayProps) {
  const { t } = useTranslation();

  if (items.length === 0) return null;

  return (
    <div
      role="region"
      aria-label={t('videoDownload.trayTitle')}
      style={{
        position: 'fixed',
        bottom: '24px',
        insetInlineEnd: '24px',
        width: '340px',
        maxWidth: 'calc(100vw - 48px)',
        zIndex: 40,
        background: 'var(--bg-sidebar)',
        border: '1px solid var(--border-color)',
        borderRadius: '14px',
        boxShadow: '0 12px 32px rgba(0,0,0,0.5)',
        padding: '14px 16px',
      }}
    >
      <div style={{ fontSize: '13px', fontWeight: 700, color: 'var(--text-main)', marginBottom: '10px' }}>
        {t('videoDownload.trayTitle')}
      </div>

      <div style={{ display: 'flex', flexDirection: 'column', gap: '12px', maxHeight: '50vh', overflowY: 'auto' }}>
        {items.map(({ id, title }) => {
          const state = downloads[id];
          if (!state) return null;

          return (
            <div key={id} style={{ display: 'flex', flexDirection: 'column', gap: '6px' }}>
              <div style={{ display: 'flex', alignItems: 'center', gap: '8px' }}>
                {state.status === 'preparing' && <Loader2 size={14} className="animate-spin" style={{ color: 'var(--primary)', flexShrink: 0 }} />}
                {state.status === 'ready' && <CheckCircle2 size={14} style={{ color: '#10b981', flexShrink: 0 }} />}
                {(state.status === 'failed' || state.status === 'none') && <XCircle size={14} style={{ color: '#ef4444', flexShrink: 0 }} />}
                <span style={{ flex: 1, minWidth: 0, fontSize: '13px', color: 'var(--text-main)', whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }} title={title}>
                  {title}
                </span>
                <button
                  type="button"
                  onClick={() => onDismiss(id)}
                  aria-label={t('videoDownload.dismiss')}
                  style={{ background: 'transparent', border: 'none', color: 'var(--text-muted)', cursor: 'pointer', padding: '2px', display: 'flex' }}
                >
                  <X size={14} />
                </button>
              </div>

              {state.status === 'preparing' && (
                <>
                  <DownloadProgressBar progress={state.progress} />
                  <span style={{ fontSize: '12px', color: 'var(--text-muted)', fontVariantNumeric: 'tabular-nums' }}>
                    {preparingLabel(state, t)}
                  </span>
                </>
              )}

              {state.status === 'ready' && state.url && (
                <a
                  href={state.url}
                  style={{ display: 'inline-flex', alignItems: 'center', gap: '6px', alignSelf: 'flex-start', padding: '6px 12px', borderRadius: '8px', background: 'var(--gradient-brand)', color: '#fff', fontSize: '12px', fontWeight: 600, textDecoration: 'none' }}
                >
                  <Download size={14} /> {t('videoDownload.ready')}
                </a>
              )}

              {(state.status === 'failed' || state.status === 'none') && (
                <button
                  type="button"
                  onClick={() => onRetry(id, title)}
                  style={{ display: 'inline-flex', alignItems: 'center', gap: '6px', alignSelf: 'flex-start', padding: '6px 12px', borderRadius: '8px', border: '1px solid var(--border-color)', background: 'transparent', color: 'var(--text-main)', fontSize: '12px', fontWeight: 600, cursor: 'pointer' }}
                  title={state.error || undefined}
                >
                  <RotateCcw size={14} /> {t('videoDownload.retry')}
                </button>
              )}
            </div>
          );
        })}
      </div>
    </div>
  );
}
