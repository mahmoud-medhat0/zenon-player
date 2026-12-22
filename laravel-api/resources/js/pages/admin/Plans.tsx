import { useState, useEffect, FormEvent } from 'react';
import { usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { PageProps } from '../../types';
import AdminLayout from '../../components/admin/AdminLayout';
import AdminModal from '../../components/admin/AdminModal';
import axios from 'axios';
import { showSuccess, showError, confirmDelete } from '../../utils/alerts';
import { Plus, Pencil, Trash2, X, Check, Users, HardDrive, Clock, Zap } from 'lucide-react';

interface Plan {
  id: string;
  name: string;
  slug: string;
  price_monthly: number;
  price_yearly: number;
  max_users: number;
  max_storage_gb: number;
  max_bandwidth_gb: number;
  max_video_length_sec: number;
  features: string[];
  is_active: boolean;
  tenants_count?: number;
}

const ALL_FEATURES = [
  { key: 'basic_upload', label: 'Basic Upload', category: 'Core' },
  { key: 'sd_streaming', label: 'SD Streaming', category: 'Streaming' },
  { key: 'hd_streaming', label: 'HD Streaming (1080p)', category: 'Streaming' },
  { key: '4k_streaming', label: '4K Streaming (2160p)', category: 'Streaming' },
  { key: 'analytics', label: 'Analytics', category: 'Features' },
  { key: 'custom_thumbnail', label: 'Custom Thumbnails', category: 'Features' },
  { key: 'privacy_controls', label: 'Privacy Controls', category: 'Features' },
  { key: 'video_download', label: 'Video Download', category: 'Features' },
  { key: 'team_management', label: 'Team Management', category: 'Features' },
  { key: 'api_access', label: 'API Access', category: 'Advanced' },
  { key: 'priority_support', label: 'Priority Support', category: 'Advanced' },
  { key: 'custom_branding', label: 'Custom Branding', category: 'Advanced' },
];

const FEATURE_CATEGORIES = ['Core', 'Streaming', 'Features', 'Advanced'];

const emptyForm = {
  name: '',
  slug: '',
  price_monthly: 0,
  price_yearly: 0,
  max_users: 1,
  max_storage_gb: 1,
  max_bandwidth_gb: 10,
  max_video_length_sec: 300,
  features: [] as string[],
  is_active: true,
};

PlansPage.layout = (page: React.ReactNode) => <AdminLayout>{page}</AdminLayout>;

export default function PlansPage() {
  const { t } = useTranslation();
  const { props } = usePage<PageProps>();
  const user = props.auth.user;
  const isSuperAdmin = user?.role === 'super_admin';

  const [plans, setPlans] = useState<Plan[]>([]);
  const [loading, setLoading] = useState(true);
  const [showModal, setShowModal] = useState(false);
  const [editingPlan, setEditingPlan] = useState<Plan | null>(null);
  const [form, setForm] = useState(emptyForm);
  const [submitting, setSubmitting] = useState(false);
  const [showDetail, setShowDetail] = useState(false);
  const [detailPlan, setDetailPlan] = useState<Plan | null>(null);

  const fetchPlans = async () => {
    try {
      const res = await axios.get('/api/admin/plans');
      setPlans(res.data.plans);
    } catch (err) {
      showError(t('admin.plans.loadFailed'));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => { fetchPlans(); }, []);

  const openCreate = () => {
    setEditingPlan(null);
    setForm({ ...emptyForm });
    setShowModal(true);
  };

  const openEdit = (plan: Plan) => {
    setEditingPlan(plan);
    setForm({
      name: plan.name,
      slug: plan.slug,
      price_monthly: plan.price_monthly,
      price_yearly: plan.price_yearly,
      max_users: plan.max_users,
      max_storage_gb: plan.max_storage_gb,
      max_bandwidth_gb: plan.max_bandwidth_gb || 10,
      max_video_length_sec: plan.max_video_length_sec,
      features: [...plan.features],
      is_active: plan.is_active,
    });
    setShowModal(true);
  };

  const viewDetail = async (plan: Plan) => {
    try {
      const res = await axios.get(`/api/admin/plans/${plan.id}`);
      setDetailPlan(res.data.plan);
      setShowDetail(true);
    } catch (err) {
      showError(t('admin.plans.detailFailed'));
    }
  };

  const handleSubmit = async (e: FormEvent) => {
    e.preventDefault();
    setSubmitting(true);
    try {
      if (editingPlan) {
        await axios.put(`/api/admin/plans/${editingPlan.id}`, form);
        showSuccess(t('admin.plans.updatedSuccess'));
      } else {
        await axios.post('/api/admin/plans', form);
        showSuccess(t('admin.plans.createdSuccess'));
      }
      setShowModal(false);
      fetchPlans();
    } catch (err: any) {
      showError(err.response?.data?.message || t('admin.plans.failed'));
    } finally {
      setSubmitting(false);
    }
  };

  const handleDelete = async (plan: Plan) => {
    const confirmed = await confirmDelete(t('admin.plans.deleteTitle'), t('admin.plans.confirmDelete', { name: plan.name }));
    if (!confirmed) return;
    try {
      await axios.delete(`/api/admin/plans/${plan.id}`);
      showSuccess(t('admin.plans.deletedSuccess'));
      fetchPlans();
    } catch (err: any) {
      showError(err.response?.data?.message || t('admin.plans.failed'));
    }
  };

  const toggleFeature = (key: string) => {
    setForm(prev => ({
      ...prev,
      features: prev.features.includes(key) ? prev.features.filter(f => f !== key) : [...prev.features, key],
    }));
  };

  const formatDuration = (seconds: number) => {
    if (!seconds || seconds <= 0) return t('admin.plans.unlimited');
    if (seconds >= 3600) return `${seconds / 3600}${t('admin.plans.hoursShort', { defaultValue: 'h' })}`;
    if (seconds >= 60) return `${seconds / 60}${t('admin.plans.minutesShort', { defaultValue: 'm' })}`;
    return `${seconds}${t('admin.plans.secondsShort', { defaultValue: 's' })}`;
  };

  const formatGb = (gb: number) => {
    if (gb >= 1000) return `${gb / 1000} TB`;
    return `${gb} GB`;
  };

  if (loading) {
    return <div className="admin-loading"><div className="admin-spinner" /></div>;
  }

  return (
    <div className="animate-fade-in">
      <div className="admin-page-header">
        <div>
          <h1 className="admin-page-title">{t('admin.plans.title')}</h1>
          <p className="admin-page-subtitle">{t('admin.plans.subtitle')}</p>
        </div>
        {isSuperAdmin && (
          <button className="admin-btn admin-btn-primary" onClick={openCreate}>
            <Plus size={18} /> {t('admin.plans.createPlan')}
          </button>
        )}
      </div>

      <div className="admin-plans-grid">
        {plans.map((plan) => (
          <div key={plan.id} className={`admin-plan-card ${!plan.is_active ? 'inactive' : ''}`}>
            {!plan.is_active && <div className="admin-plan-inactive-badge">{t('common.inactive')}</div>}
            <div className="admin-plan-header">
              <h3 className="admin-plan-name">{plan.name}</h3>
              <div className="admin-plan-price">
                <span className="admin-plan-amount">${plan.price_monthly}</span>
                <span className="admin-plan-period">/{t('admin.plans.month')}</span>
              </div>
              {plan.price_yearly > 0 && <span className="admin-plan-yearly">${plan.price_yearly}/{t('admin.plans.year')}</span>}
            </div>
            <div className="admin-plan-limits">
              <div className="admin-plan-limit"><Users size={16} /><span>{plan.max_users} {t('admin.plans.users')}</span></div>
              <div className="admin-plan-limit"><HardDrive size={16} /><span>{formatGb(plan.max_storage_gb)} {t('admin.plans.storageLabel')}</span></div>
              <div className="admin-plan-limit"><Zap size={16} /><span>{formatGb(plan.max_bandwidth_gb || 10)} {t('admin.plans.bandwidthLabel')}</span></div>
              <div className="admin-plan-limit"><Clock size={16} /><span>{formatDuration(plan.max_video_length_sec)} {t('admin.plans.maxVideo')}</span></div>
            </div>
            <div className="admin-plan-features">
              {ALL_FEATURES.map((f) => (
                <div key={f.key} className="admin-plan-feature">
                  {plan.features.includes(f.key) ? <Check size={14} className="feature-check" /> : <X size={14} className="feature-x" />}
                  <span>{t(`admin.plans.featuresList.${f.key}`, { defaultValue: f.label })}</span>
                </div>
              ))}
            </div>
            <div className="admin-plan-actions">
              <button className="admin-btn admin-btn-sm" onClick={() => viewDetail(plan)}>{t('admin.plans.details')}</button>
              {isSuperAdmin && (
                <>
                  <button className="admin-btn admin-btn-sm" onClick={() => openEdit(plan)}><Pencil size={14} /> {t('common.edit')}</button>
                  <button className="admin-btn admin-btn-sm admin-btn-danger-sm" onClick={() => handleDelete(plan)}><Trash2 size={14} /></button>
                </>
              )}
            </div>
          </div>
        ))}
      </div>

      {showModal && (
        <AdminModal
          title={editingPlan ? t('admin.plans.editPlan') : t('admin.plans.createPlan')}
          onClose={() => setShowModal(false)}
          size="lg"
          formProps={{ onSubmit: handleSubmit }}
          footer={
            <>
              <button type="button" className="admin-btn admin-btn-ghost" onClick={() => setShowModal(false)}>{t('common.cancel')}</button>
              <button type="submit" className="admin-btn admin-btn-primary" disabled={submitting}>
                {submitting ? t('common.saving') : editingPlan ? t('admin.plans.editPlan') : t('admin.plans.createPlan')}
              </button>
            </>
          }
        >
          <div className="admin-form-row">
            <div className="admin-form-group">
              <label>{t('admin.plans.planName')}</label>
              <input type="text" className="admin-form-input" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} placeholder={t('admin.plans.planNamePlaceholder')} required />
            </div>
            <div className="admin-form-group">
              <label>{t('admin.plans.slug')}</label>
              <input type="text" className="admin-form-input" value={form.slug} onChange={(e) => setForm({ ...form, slug: e.target.value.toLowerCase().replace(/\s+/g, '-') })} placeholder={t('admin.plans.slugPlaceholder')} required disabled={!!editingPlan} />
            </div>
          </div>
          <div className="admin-form-row">
            <div className="admin-form-group">
              <label>{t('admin.plans.priceMonthly')}</label>
              <input type="number" className="admin-form-input" value={form.price_monthly} onChange={(e) => setForm({ ...form, price_monthly: parseFloat(e.target.value) || 0 })} min="0" step="0.01" required />
            </div>
            <div className="admin-form-group">
              <label>{t('admin.plans.priceYearly')}</label>
              <input type="number" className="admin-form-input" value={form.price_yearly} onChange={(e) => setForm({ ...form, price_yearly: parseFloat(e.target.value) || 0 })} min="0" step="0.01" required />
            </div>
          </div>
          <div className="admin-form-row" style={{ display: 'grid', gridTemplateColumns: 'repeat(4, 1fr)', gap: '12px' }}>
            <div className="admin-form-group">
              <label>{t('admin.plans.maxUsersLabel')}</label>
              <input type="number" className="admin-form-input" value={form.max_users} onChange={(e) => setForm({ ...form, max_users: parseInt(e.target.value) || 1 })} min="1" required />
            </div>
            <div className="admin-form-group">
              <label>{t('admin.plans.storageGB')}</label>
              <input type="number" className="admin-form-input" value={form.max_storage_gb} onChange={(e) => setForm({ ...form, max_storage_gb: parseInt(e.target.value) || 1 })} min="1" required />
            </div>
            <div className="admin-form-group">
              <label>{t('admin.plans.bandwidthGB')}</label>
              <input type="number" className="admin-form-input" value={form.max_bandwidth_gb} onChange={(e) => setForm({ ...form, max_bandwidth_gb: parseInt(e.target.value) || 1 })} min="1" required />
            </div>
            <div className="admin-form-group">
              <label>{t('admin.plans.maxVideoSec')}</label>
              <input
                type="number"
                className="admin-form-input"
                value={form.max_video_length_sec}
                onChange={(e) => {
                  const parsed = parseInt(e.target.value, 10);
                  setForm({ ...form, max_video_length_sec: Number.isNaN(parsed) ? 0 : parsed });
                }}
                min="0"
                required
              />
              <span className="admin-form-hint">{t('admin.plans.maxVideoUnlimitedHint')}</span>
            </div>
          </div>
          <div className="admin-form-group">
            <label className="admin-checkbox-label">
              <input type="checkbox" checked={form.is_active} onChange={(e) => setForm({ ...form, is_active: e.target.checked })} />
              {t('admin.plans.activePlan')}
            </label>
          </div>
          <div className="admin-form-group">
            <label style={{ marginBottom: '12px', display: 'block' }}>{t('admin.plans.features')}</label>
            {FEATURE_CATEGORIES.map((cat) => (
              <div key={cat} className="admin-feature-category">
                <div className="admin-feature-category-label">{t(`admin.plans.categories.${cat}`, { defaultValue: cat })}</div>
                <div className="admin-feature-toggles">
                  {ALL_FEATURES.filter(f => f.category === cat).map((f) => (
                    <button key={f.key} type="button" className={`admin-feature-toggle ${form.features.includes(f.key) ? 'active' : ''}`} onClick={() => toggleFeature(f.key)}>
                      {form.features.includes(f.key) ? <Check size={14} /> : <X size={14} />}
                      {t(`admin.plans.featuresList.${f.key}`, { defaultValue: f.label })}
                    </button>
                  ))}
                </div>
              </div>
            ))}
          </div>
        </AdminModal>
      )}

      {showDetail && detailPlan && (
        <AdminModal title={`${detailPlan.name} - ${t('admin.plans.details')}`} onClose={() => setShowDetail(false)} size="lg">
          <div className="admin-detail-grid">
            <div className="admin-detail-stat"><span className="admin-detail-label">{t('admin.plans.monthlyPrice')}</span><span className="admin-detail-value">${detailPlan.price_monthly}</span></div>
            <div className="admin-detail-stat"><span className="admin-detail-label">{t('admin.plans.yearlyPrice')}</span><span className="admin-detail-value">${detailPlan.price_yearly}</span></div>
            <div className="admin-detail-stat"><span className="admin-detail-label">{t('admin.plans.maxUsers')}</span><span className="admin-detail-value">{detailPlan.max_users}</span></div>
            <div className="admin-detail-stat"><span className="admin-detail-label">{t('admin.plans.storageLabel')}</span><span className="admin-detail-value">{formatGb(detailPlan.max_storage_gb)}</span></div>
            <div className="admin-detail-stat"><span className="admin-detail-label">{t('admin.plans.bandwidthLabel')}</span><span className="admin-detail-value">{formatGb(detailPlan.max_bandwidth_gb || 10)}</span></div>
            <div className="admin-detail-stat"><span className="admin-detail-label">{t('admin.plans.maxVideoLabel')}</span><span className="admin-detail-value">{formatDuration(detailPlan.max_video_length_sec)}</span></div>
            <div className="admin-detail-stat"><span className="admin-detail-label">{t('admin.plans.tenants')}</span><span className="admin-detail-value">{detailPlan.tenants_count ?? 0}</span></div>
          </div>
          <div className="admin-detail-section">
            <h3>{t('admin.plans.enabledFeatures')}</h3>
            <div className="admin-detail-features">
              {detailPlan.features.map((f) => {
                const feature = ALL_FEATURES.find(af => af.key === f);
                return <span key={f} className="admin-badge admin-badge-emerald"><Check size={12} /> {t(`admin.plans.featuresList.${f}`, { defaultValue: feature?.label || f })}</span>;
              })}
            </div>
          </div>
        </AdminModal>
      )}
    </div>
  );
}
