import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import {
  PageHeader, DataTable, Modal, ConfirmDialog,
  LoadingSpinner, ErrorState, StatusBadge
} from '../../components/common/CommonUI.jsx';

const ROLES = ['farm_owner', 'manager', 'agronomist', 'worker', 'accountant', 'admin'];

export const AccountRequestsPage = () => {
  const { addToast } = useAuth();
  const [requests, setRequests] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [approveModal, setApproveModal] = useState(null); // { user }
  const [rejectId, setRejectId] = useState(null);
  const [assignRole, setAssignRole] = useState('worker');

  const fetch = async () => {
    setLoading(true);
    setError(null);
    try {
      const data = await api.get('/account-requests', { status: 'pending' });
      setRequests(data || []);
    } catch (err) {
      setError(err.message || 'Failed to load account requests.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => { fetch(); }, []);

  const openApprove = (u) => {
    setAssignRole(u.role || 'worker');
    setApproveModal(u);
  };

  const handleApprove = async () => {
    try {
      await api.put(`/account-requests/${approveModal.id}/approve`, { role: assignRole });
      addToast(`Account for ${approveModal.name} approved as ${assignRole}.`, 'success');
      setApproveModal(null);
      fetch();
    } catch (err) {
      addToast(err.message || 'Approval failed.', 'error');
    }
  };

  const handleReject = async () => {
    try {
      await api.put(`/account-requests/${rejectId}/reject`, {});
      addToast('Account request rejected and removed.', 'success');
      setRejectId(null);
      fetch();
    } catch (err) {
      addToast(err.message || 'Rejection failed.', 'error');
    }
  };

  return (
    <div>
      <PageHeader
        title="Account Requests"
        subtitle="Review and approve or reject pending portal access requests"
        actions={
          <button className="btn btn-secondary" onClick={fetch}>↻ Refresh</button>
        }
      />

      {/* Info callout */}
      {!loading && !error && requests.length === 0 && (
        <div style={{
          background: 'var(--accent-light)', border: '1px solid var(--accent-mid)',
          borderRadius: '10px', padding: '16px 20px', marginBottom: '20px',
          display: 'flex', alignItems: 'center', gap: '12px',
          fontSize: '13.5px', color: 'var(--accent-hover)',
        }}>
          <span style={{ fontSize: '20px' }}>✅</span>
          </div>
      )}

      {error ? (
        <ErrorState message={error} onRetry={fetch} />
      ) : (
        <DataTable
          loading={loading}
          columns={[
            {
              header: 'Applicant',
              render: (r) => (
                <div>
                  <div style={{ fontWeight: 600, fontSize: '13.5px' }}>{r.name}</div>
                  <div style={{ fontSize: '12px', color: 'var(--text-sub)' }}>{r.email}</div>
                </div>
              )
            },
            { header: 'Phone', render: (r) => r.phone || 'N/A' },
            {
              header: 'Requested Role',
              render: (r) => <StatusBadge status={r.role} />
            },
            {
              header: 'Requested',
              render: (r) => r.created_at
                ? new Date(r.created_at).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })
                : 'N/A'
            },
            {
              header: 'Actions',
              render: (r) => (
                <div style={{ display: 'flex', gap: '6px' }}>
                  <button className="btn btn-primary btn-sm" onClick={() => openApprove(r)}>
                    ✓ Approve
                  </button>
                  <button className="btn btn-danger btn-sm" onClick={() => setRejectId(r.id)}>
                    ✕ Reject
                  </button>
                </div>
              )
            }
          ]}
          data={requests}
          searchPlaceholder="Search by name or email..."
          emptyTitle="No pending requests"
          emptyDesc="There are no account access requests awaiting review."
        />
      )}

      {/* Approve modal */}
      <Modal
        isOpen={!!approveModal}
        onClose={() => setApproveModal(null)}
        title={`Approve: ${approveModal?.name}`}
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setApproveModal(null)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleApprove}>Approve & Activate</button>
          </>
        }
      >
        {approveModal && (
          <div>
            <div style={{
              background: 'var(--surface2)', borderRadius: '8px', padding: '14px 16px',
              marginBottom: '18px', fontSize: '13.5px',
              display: 'flex', flexDirection: 'column', gap: '6px'
            }}>
              <div><span style={{ color: 'var(--text-sub)' }}>Name:</span> <strong>{approveModal.name}</strong></div>
              <div><span style={{ color: 'var(--text-sub)' }}>Email:</span> {approveModal.email}</div>
              {approveModal.phone && <div><span style={{ color: 'var(--text-sub)' }}>Phone:</span> {approveModal.phone}</div>}
              <div><span style={{ color: 'var(--text-sub)' }}>Requested:</span> {approveModal.created_at}</div>
            </div>

            <div className="form-group">
              <label className="form-label">Assign Role</label>
              <select className="form-control" value={assignRole} onChange={e => setAssignRole(e.target.value)}>
                {ROLES.map(r => (
                  <option key={r} value={r}>{r.replace('_', ' ').replace(/\b\w/g, c => c.toUpperCase())}</option>
                ))}
              </select>
              <p className="form-hint">
                This sets the user's actual role in the system. The requested role was: <strong>{approveModal.role}</strong>
              </p>
            </div>
          </div>
        )}
      </Modal>

      <ConfirmDialog
        isOpen={!!rejectId}
        onClose={() => setRejectId(null)}
        onConfirm={handleReject}
        title="Reject Access Request"
        message="This will permanently delete the pending account request. The applicant will need to resubmit if they want access later."
        confirmText="Reject & Remove"
      />
    </div>
  );
};

export default AccountRequestsPage;
