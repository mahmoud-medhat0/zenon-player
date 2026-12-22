import { useCallback, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import axios from 'axios';
import { ChevronLeft, ChevronRight, Download, Loader2, RotateCcw, Search } from 'lucide-react';
import { showError } from '../../utils/alerts';
import { DownloadState, preparingLabel, useVideoDownloads } from '../../hooks/useVideoDownloads';
import { DownloadProgressBar } from '../DownloadsTray';

interface TenantVideo {
  id: string;
  title: string;
  status: string;
  duration_seconds: number | null;
  size_bytes: number | null;
  created_at: string | null;
  source: 'bunny' | 'local' | 'cloudflare';
  can_download: boolean;
  download: DownloadState;
}

interface Pagination {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

const ADMIN_DOWNLOAD_URLS = {
  status: (id: string) => `/api/admin/videos/${id}/download`,
  start: (id: string) => `/api/admin/videos/${id}/download`,
};

function formatDuration(seconds: number | null): string {
  if (!seconds) return '--:--';
  const h = Math.floor(seconds / 3600);
  const m = Math.floor((seconds % 3600) / 60);
  const s = Math.floor(seconds % 60).toString().padStart(2, '0');
  return h > 0 ? `${h}:${m.toString().padStart(2, '0')}:${s}` : `${m}:${s}`;
}

function formatSize(bytes: number | null): string {
  if (!bytes) return '-';
  const gb = bytes / 1024 ** 3;
  return gb >= 1 ? `${gb.toFixed(1)} GB` : `${(bytes / 1024 ** 2).toFixed(1)} MB`;
}

const STATUS_BADGES: Record<string, { key: string; color: string }> = {
  ready: { key: 'statusReady', color: 'emerald' },
  processing: { key: 'statusProcessing', color: 'blue' },
  uploading: { key: 'statusUploading', color: 'blue' },
  failed: { key: 'statusFailed', color: 'gray' },
};

/**
 * A tenant's videos inside the admin tenant details, each with an MP4 download.
 *
 * Bunny videos are remuxed on the server first, so a click starts a prepare and the row
 * shows its progress; the browser downloads the file once ready, and the row turns into a
 * link to it. Only rows clicked in this mount download automatically, so reopening the
 * modal never starts surprise downloads.
 */
export default function TenantVideos({ tenantId }: { tenantId: string }) {
  const { t, i18n } = useTranslation();
  const [videos, setVideos] = useState<TenantVideo[]>([]);
  const [pagination, setPagination] = useState<Pagination | null>(null);
  const [loading, setLoading] = useState(true);
  const [page, setPage] = useState(1);
  const [searchInput, setSearchInput] = useState('');
  const [query, setQuery] = useState('');
  const { downloads, start, seed } = useVideoDownloads(ADMIN_DOWNLOAD_URLS);

  const k = (key: string) => `admin.tenants.videoList.${key}`;

  const fetchVideos = useCallback(async () => {
    setLoading(true);
    try {
      const params = new URLSearchParams({ per_page: '10', page: page.toString() });
      if (query) params.set('search', query);
      const res = await axios.get(`/api/admin/tenants/${tenantId}/videos?${params.toString()}`);
      const rows: TenantVideo[] = res.data.videos;
      setVideos(rows);
      setPagination(res.data.pagination);
      seed(rows);
    } catch {
      showError(t(k('loadFailed')));
    } finally {
      setLoading(false);
    }
  }, [tenantId, page, query, seed]);

  useEffect(() => { fetchVideos(); }, [fetchVideos]);

  const renderAction = (video: TenantVideo) => {
    const state: DownloadState = downloads[video.id] ?? video.download;

    if (!video.can_download) {
      return (
        <button
          type="button"
          className="admin-btn admin-btn-ghost admin-btn-sm"
          disabled
          title={t(k(video.source === 'cloudflare' ? 'unsupported' : 'notReady'))}
        >
          <Download size={14} /> {t('videoDownload.download')}
        </button>
      );
    }

    if (state.status === 'preparing') {
      return (
        <div style={{ display: 'flex', flexDirection: 'column', gap: '6px', minWidth: '140px' }}>
          <span style={{ display: 'inline-flex', alignItems: 'center', gap: '6px', fontSize: '12px', color: 'var(--text-muted)', fontVariantNumeric: 'tabular-nums' }}>
            <Loader2 size={14} className="animate-spin" /> {preparingLabel(state, t)}
          </span>
          <DownloadProgressBar progress={state.progress} />
        </div>
      );
    }

    if (state.status === 'ready' && state.url) {
      return (
        <a className="admin-btn admin-btn-primary admin-btn-sm" href={state.url}>
          <Download size={14} /> {t('videoDownload.ready')}
        </a>
      );
    }

    if (state.status === 'failed') {
      return (
        <button type="button" className="admin-btn admin-btn-ghost admin-btn-sm" title={state.error || undefined} onClick={() => start(video.id, video.title)}>
          <RotateCcw size={14} /> {t('videoDownload.retry')}
        </button>
      );
    }

    return (
      <button type="button" className="admin-btn admin-btn-primary admin-btn-sm" onClick={() => start(video.id, video.title)}>
        <Download size={14} /> {t('videoDownload.download')}
      </button>
    );
  };

  return (
    <div className="admin-detail-section">
      <h3>{t(k('title'))}</h3>

      <form
        className="admin-search-form"
        onSubmit={(e) => { e.preventDefault(); setPage(1); setQuery(searchInput.trim()); }}
        style={{ marginBottom: '12px' }}
      >
        <Search size={18} className="admin-search-icon" />
        <input
          type="text"
          className="admin-search-input"
          placeholder={t(k('search'))}
          value={searchInput}
          onChange={(e) => setSearchInput(e.target.value)}
        />
      </form>

      {loading ? (
        <div className="admin-loading"><div className="admin-spinner" /></div>
      ) : videos.length === 0 ? (
        <p className="admin-empty-text">{t(k('empty'))}</p>
      ) : (
        <>
          <div className="admin-table-wrapper">
            <table className="admin-table">
              <thead>
                <tr>
                  <th>{t(k('colTitle'))}</th>
                  <th>{t(k('colDuration'))}</th>
                  <th>{t(k('colSize'))}</th>
                  <th>{t(k('colDate'))}</th>
                  <th>{t(k('colStatus'))}</th>
                  <th>{t(k('colActions'))}</th>
                </tr>
              </thead>
              <tbody>
                {videos.map((video) => {
                  const badge = STATUS_BADGES[video.status];
                  return (
                    <tr key={video.id}>
                      <td className="admin-table-name">{video.title}</td>
                      <td style={{ fontVariantNumeric: 'tabular-nums' }}>{formatDuration(video.duration_seconds)}</td>
                      <td style={{ fontVariantNumeric: 'tabular-nums' }}>{formatSize(video.size_bytes)}</td>
                      <td className="admin-table-date">
                        {video.created_at ? new Date(video.created_at).toLocaleDateString(i18n.language) : '-'}
                      </td>
                      <td>
                        <span className={`admin-badge admin-badge-${badge?.color ?? 'gray'}`}>
                          {badge ? t(k(badge.key)) : video.status}
                        </span>
                      </td>
                      <td>{renderAction(video)}</td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>

          {pagination && pagination.last_page > 1 && (
            <div className="admin-pagination">
              <span className="admin-pagination-info">
                {t(k('pagination'), { page: pagination.current_page, pages: pagination.last_page, total: pagination.total })}
              </span>
              <div className="admin-pagination-btns">
                <button
                  type="button"
                  className="admin-pagination-btn"
                  disabled={pagination.current_page <= 1}
                  onClick={() => setPage((p) => p - 1)}
                >
                  <ChevronLeft size={16} />
                </button>
                <button
                  type="button"
                  className="admin-pagination-btn"
                  disabled={pagination.current_page >= pagination.last_page}
                  onClick={() => setPage((p) => p + 1)}
                >
                  <ChevronRight size={16} />
                </button>
              </div>
            </div>
          )}
        </>
      )}
    </div>
  );
}
