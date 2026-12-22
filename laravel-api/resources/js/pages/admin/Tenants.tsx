import { useState, useEffect, useCallback } from 'react';
import { usePage } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { PageProps } from '../../types';
import AdminLayout from '../../components/admin/AdminLayout';
import AdminModal from '../../components/admin/AdminModal';
import AdminSelect from '../../components/AdminSelect';
import TenantVideos from '../../components/admin/TenantVideos';
import axios from 'axios';
import { showSuccess, showError, confirmDelete } from '../../utils/alerts';
import { Plus, Search, Eye, Edit2, Trash2, ChevronLeft, ChevronRight } from 'lucide-react';

interface Tenant {
  id: string;
  name: string;
  plan_tier: string;
  is_active: boolean;
  users_count: number;
  created_at: string;
  plan?: {
    id: string;
    name: string;
    slug: string;
    max_users: number;
    max_storage_gb: number;
  };
}

interface TenantDetail extends Tenant {
  storage_used_gb: number;
  storage_limit_gb: number;
  bandwidth_used_gb: number;
  bandwidth_limit_gb: number;
  videos_count: number;
  users?: Array<{ id: string; name: string; email: string; role: string }>;
}

interface Plan {
  id: string;
  name: string;
  slug: string;
}

interface Pagination {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

TenantsPage.layout = (page: React.ReactNode) => <AdminLayout>{page}</AdminLayout>;

export default function TenantsPage() {
  const { t } = useTranslation();
  const { props } = usePage<PageProps>();
  const isSuperAdmin = props.auth.user?.role === 'super_admin';
  const [tenants, setTenants] = useState<Tenant[]>([]);
  const [pagination, setPagination] = useState<Pagination | null>(null);
  const [loading, setLoading] = useState(true);
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);

  const [showForm, setShowForm] = useState(false);
  const [editingTenant, setEditingTenant] = useState<Tenant | null>(null);
  const [formName, setFormName] = useState('');
  const [formPlanId, setFormPlanId] = useState('');
  const [formActive, setFormActive] = useState(true);
  const [submitting, setSubmitting] = useState(false);

  // Detail modal
  const [selectedTenant, setSelectedTenant] = useState<TenantDetail | null>(null);
  const [showDetail, setShowDetail] = useState(false);

  // Assign plan modal
  const [showPlanModal, setShowPlanModal] = useState(false);
  const [planTenant, setPlanTenant] = useState<Tenant | null>(null);
  const [plans, setPlans] = useState<Plan[]>([]);
  const [selectedPlanId, setSelectedPlanId] = useState('');
  const [assigning, setAssigning] = useState(false);

  const fetchTenants = useCallback(async () => {
    setLoading(true);
    try {
      const params = new URLSearchParams();
      params.set('per_page', '10');
      params.set('page', page.toString());
      if (search) params.set('search', search);

      const res = await axios.get(`/api/admin/tenants?${params.toString()}`);
      setTenants(res.data.tenants);
      setPagination(res.data.pagination);
    } catch (err) {
      showError(t('admin.tenants.loadFailed'));
    } finally {
      setLoading(false);
    }
  }, [page, search]);

  useEffect(() => { fetchTenants(); }, [fetchTenants]);

  const loadPlans = async () => {
    const res = await axios.get('/api/admin/plans');
    setPlans(res.data.plans);
  };

  const openCreate = async () => {
    setEditingTenant(null);
    setFormName('');
    setFormPlanId('');
    setFormActive(true);
    try { await loadPlans(); } catch { showError(t('admin.tenants.loadFailed')); return; }
    setShowForm(true);
  };

  const openEdit = async (tenant: Tenant) => {
    setEditingTenant(tenant);
    setFormName(tenant.name);
    setFormPlanId(tenant.plan?.id || '');
    setFormActive(tenant.is_active);
    try { await loadPlans(); } catch { showError(t('admin.tenants.loadFailed')); return; }
    setShowForm(true);
  };

  const submitTenant = async (e: React.FormEvent) => {
    e.preventDefault();
    setSubmitting(true);
    try {
      const payload = { name: formName, plan_id: formPlanId || null, is_active: formActive };
      if (editingTenant) {
        await axios.put(`/api/admin/tenants/${editingTenant.id}`, payload);
        showSuccess(t('admin.tenants.updatedSuccess'));
      } else {
        await axios.post('/api/admin/tenants', payload);
        showSuccess(t('admin.tenants.createdSuccess'));
      }
      setShowForm(false);
      fetchTenants();
    } catch (err: any) {
      showError(err.response?.data?.message || t('admin.tenants.failed'));
    } finally { setSubmitting(false); }
  };

  const deleteTenant = async (tenant: Tenant) => {
    if (!await confirmDelete(t('admin.tenants.deleteTitle'), t('admin.tenants.confirmDelete', { name: tenant.name }))) return;
    try {
      await axios.delete(`/api/admin/tenants/${tenant.id}`);
      showSuccess(t('admin.tenants.deletedSuccess'));
      fetchTenants();
    } catch (err: any) {
      showError(err.response?.data?.message || t('admin.tenants.deleteFailed'));
    }
  };

  const viewTenant = async (tenant: Tenant) => {
    try {
      const res = await axios.get(`/api/admin/tenants/${tenant.id}`);
      setSelectedTenant(res.data.tenant);
      setShowDetail(true);
    } catch (err) {
      showError(t('admin.tenants.detailFailed'));
    }
  };

  const openPlanModal = async (tenant: Tenant) => {
    if (!isSuperAdmin) return;

    setPlanTenant(tenant);
    setSelectedPlanId(tenant.plan?.id || '');
    try {
      const res = await axios.get('/api/plans');
      setPlans(res.data.plans);
    } catch (err) {
      console.error(err);
    }
    setShowPlanModal(true);
  };

  const assignPlan = async () => {
    if (!isSuperAdmin || !planTenant || !selectedPlanId) return;
    setAssigning(true);
    try {
      const res = await axios.put(`/api/admin/tenants/${planTenant.id}/plan`, { plan_id: selectedPlanId });
      const warnings = res.data.warnings;
      if (warnings && warnings.length > 0) {
        showSuccess(t('admin.tenants.planAssignedWarnings', { warnings: warnings.join(' ') }));
      } else {
        showSuccess(t('admin.tenants.planAssignedSuccess'));
      }
      setShowPlanModal(false);
      fetchTenants();
    } catch (err: any) {
      showError(err.response?.data?.message || t('admin.tenants.planAssignFailed'));
    } finally {
      setAssigning(false);
    }
  };

  const handleSearchSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    setPage(1);
    fetchTenants();
  };

  return (
    <div className="animate-fade-in">
      <div className="admin-page-header">
        <div>
          <h1 className="admin-page-title">{t('admin.tenants.title')}</h1>
          <p className="admin-page-subtitle">{t('admin.tenants.subtitle')}</p>
        </div>
        {isSuperAdmin && (
          <button className="admin-btn admin-btn-primary" onClick={openCreate}>
            <Plus size={18} /> {t('admin.tenants.createTenant')}
          </button>
        )}
      </div>

      <div className="admin-card">
        <div className="admin-card-toolbar">
          <form onSubmit={handleSearchSubmit} className="admin-search-form">
            <Search size={18} className="admin-search-icon" />
            <input
              type="text"
              className="admin-search-input"
              placeholder={t('admin.tenants.search')}
              value={search}
              onChange={(e) => setSearch(e.target.value)}
            />
          </form>
        </div>

        <div className="admin-card-body">
          {loading ? (
            <div className="admin-loading"><div className="admin-spinner" /></div>
          ) : tenants.length === 0 ? (
            <p className="admin-empty-text">{t('admin.tenants.noTenants')}</p>
          ) : (
            <>
              <div className="admin-table-wrapper">
                <table className="admin-table">
                  <thead>
                    <tr>
                      <th>{t('admin.tenants.name')}</th>
                      <th>{t('admin.tenants.plan')}</th>
                      <th>{t('admin.tenants.users')}</th>
                      <th>{t('admin.tenants.status')}</th>
                      <th>{t('admin.tenants.created')}</th>
                      <th className="admin-actions-heading">{t('admin.users.actions')}</th>
                    </tr>
                  </thead>
                  <tbody>
                    {tenants.map((tenant) => (
                      <tr key={tenant.id}>
                        <td>
                          <div className="admin-user-cell">
                            <div className="admin-org-cell-avatar">
                              {tenant.name[0].toUpperCase()}
                            </div>
                            <div>
                              <span className="admin-table-name">{tenant.name}</span>
                              <span className="admin-table-email">{tenant.id.substring(0, 8)}...</span>
                            </div>
                          </div>
                        </td>
                        <td>
                          <span className={`admin-badge admin-badge-${tenant.plan_tier === 'enterprise' ? 'purple' : tenant.plan_tier === 'pro' ? 'blue' : tenant.plan_tier === 'starter' ? 'emerald' : 'gray'}`}>
                            {tenant.plan_tier}
                          </span>
                        </td>
                        <td>{tenant.users_count}</td>
                        <td>
                          <span className={`admin-status-dot ${tenant.is_active ? 'active' : 'inactive'}`} />
                          {tenant.is_active ? t('common.active') : t('common.inactive')}
                        </td>
                        <td className="admin-table-date">{new Date(tenant.created_at).toLocaleDateString()}</td>
                        <td>
                          <div className="admin-actions">
                            <button className="admin-action-btn" onClick={() => viewTenant(tenant)} title={t('admin.tenants.details')}>
                              <Eye size={16} />
                            </button>
                            {isSuperAdmin && (
                              <>
                                <button className="admin-btn admin-btn-sm" onClick={() => openPlanModal(tenant)}>
                                  {t('admin.tenants.changePlan')}
                                </button>
                                <button className="admin-action-btn" onClick={() => openEdit(tenant)} title={t('admin.tenants.editTenant')}>
                                  <Edit2 size={16} />
                                </button>
                                <button className="admin-action-btn admin-action-danger" onClick={() => deleteTenant(tenant)} title={t('admin.tenants.deleteTenant')}>
                                  <Trash2 size={16} />
                                </button>
                              </>
                            )}
                          </div>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>

              {pagination && pagination.last_page > 1 && (
                <div className="admin-pagination">
                  <span className="admin-pagination-info">
                    {t('admin.tenants.pagination', { page: pagination.current_page, pages: pagination.last_page, total: pagination.total })}
                  </span>
                  <div className="admin-pagination-btns">
                    <button
                      className="admin-pagination-btn"
                      disabled={pagination.current_page <= 1}
                      onClick={() => setPage(p => p - 1)}
                    >
                      <ChevronLeft size={16} />
                    </button>
                    <button
                      className="admin-pagination-btn"
                      disabled={pagination.current_page >= pagination.last_page}
                      onClick={() => setPage(p => p + 1)}
                    >
                      <ChevronRight size={16} />
                    </button>
                  </div>
                </div>
              )}
            </>
          )}
        </div>
      </div>

      {showForm && (
        <AdminModal
          title={t(editingTenant ? 'admin.tenants.editTenant' : 'admin.tenants.createTenant')}
          onClose={() => setShowForm(false)}
          footer={
            <>
              <button type="button" className="admin-btn admin-btn-ghost" onClick={() => setShowForm(false)}>{t('common.cancel')}</button>
              <button type="submit" form="tenant-form" className="admin-btn admin-btn-primary" disabled={submitting}>
                {submitting ? t('admin.tenants.saving') : t('common.save')}
              </button>
            </>
          }
        >
          <form id="tenant-form" onSubmit={submitTenant}>
            <div className="admin-form-group">
              <label>{t('admin.tenants.name')}</label>
              <input className="admin-form-input" value={formName} onChange={(e) => setFormName(e.target.value)} required maxLength={255} />
            </div>
            <div className="admin-form-group">
              <label>{t('admin.tenants.plan')}</label>
              <AdminSelect
                value={formPlanId ? { value: formPlanId, label: plans.find(p => p.id === formPlanId)?.name || '' } : null}
                onChange={(opt: any) => setFormPlanId(opt ? opt.value : '')}
                options={plans.map(p => ({ value: p.id, label: p.name }))}
                placeholder={t('admin.tenants.choosePlan')}
                isClearable
              />
            </div>
            <label className="admin-checkbox-label">
              <input type="checkbox" checked={formActive} onChange={(e) => setFormActive(e.target.checked)} />
              {t('common.active')}
            </label>
          </form>
        </AdminModal>
      )}

      {/* Tenant Detail Modal */}
      {showDetail && selectedTenant && (
        <AdminModal title={selectedTenant.name} onClose={() => setShowDetail(false)} size="lg">
          <div className="admin-detail-grid">
            <div className="admin-detail-stat">
              <span className="admin-detail-label">{t('admin.tenants.plan')}</span>
              <span className="admin-detail-value">{selectedTenant.plan?.name || selectedTenant.plan_tier}</span>
            </div>
            <div className="admin-detail-stat">
              <span className="admin-detail-label">{t('admin.tenants.storage')}</span>
              <span className="admin-detail-value">{selectedTenant.storage_used_gb} / {selectedTenant.storage_limit_gb} GB</span>
            </div>
            <div className="admin-detail-stat">
              <span className="admin-detail-label">{t('admin.tenants.bandwidth')}</span>
              <span className="admin-detail-value">{selectedTenant.bandwidth_used_gb} / {selectedTenant.bandwidth_limit_gb} GB</span>
            </div>
            <div className="admin-detail-stat">
              <span className="admin-detail-label">{t('admin.tenants.users')}</span>
              <span className="admin-detail-value">{selectedTenant.users_count || 0} / {selectedTenant.plan?.max_users || '-'}</span>
            </div>
            <div className="admin-detail-stat">
              <span className="admin-detail-label">{t('admin.tenants.videos')}</span>
              <span className="admin-detail-value">{selectedTenant.videos_count || 0}</span>
            </div>
          </div>

          <TenantVideos tenantId={selectedTenant.id} />

          {selectedTenant.users && selectedTenant.users.length > 0 && (
            <div className="admin-detail-section">
              <h3>{t('admin.tenants.userList')}</h3>
              <div className="admin-table-wrapper">
                <table className="admin-table">
                  <thead>
                    <tr>
                      <th>{t('admin.tenants.name')}</th>
                      <th>{t('admin.tenants.email')}</th>
                      <th>{t('admin.tenants.role')}</th>
                    </tr>
                  </thead>
                  <tbody>
                    {selectedTenant.users.map((u) => (
                      <tr key={u.id}>
                        <td>{u.name}</td>
                        <td>{u.email}</td>
                        <td>
                          <span className={`admin-badge admin-badge-${u.role === 'super_admin' ? 'purple' : u.role === 'admin' ? 'blue' : 'gray'}`}>
                            {u.role}
                          </span>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </div>
          )}
        </AdminModal>
      )}

      {/* Assign Plan Modal */}
      {showPlanModal && planTenant && (
        <AdminModal
          title={t('admin.tenants.changePlanFor', { name: planTenant.name })}
          onClose={() => setShowPlanModal(false)}
          footer={
            <>
              <button type="button" className="admin-btn admin-btn-ghost" onClick={() => setShowPlanModal(false)}>{t('admin.tenants.close')}</button>
              <button
                type="button"
                className="admin-btn admin-btn-primary"
                disabled={!selectedPlanId || assigning}
                onClick={assignPlan}
              >
                {assigning ? t('admin.tenants.assigningPlan') : t('admin.tenants.assignPlan')}
              </button>
            </>
          }
        >
          <div className="admin-form-group">
            <label>{t('admin.tenants.selectPlan')}</label>
            <AdminSelect
              value={selectedPlanId ? { value: selectedPlanId, label: plans.find(p => p.id === selectedPlanId)?.name || '' } : null}
              onChange={(opt: any) => setSelectedPlanId(opt ? opt.value : '')}
              options={plans.map(p => ({ value: p.id, label: p.name }))}
              placeholder={t('admin.tenants.choosePlan')}
              isClearable
            />
          </div>
        </AdminModal>
      )}
    </div>
  );
}
