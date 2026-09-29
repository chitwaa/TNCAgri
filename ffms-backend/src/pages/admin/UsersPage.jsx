import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import {
  PageHeader, DataTable, Modal, ConfirmDialog,
  LoadingSpinner, ErrorState, StatusBadge
} from '../../components/common/CommonUI.jsx';

const ROLES = ['admin', 'farm_owner', 'manager', 'agronomist', 'worker', 'accountant'];

const ROLE_LABEL = {
  admin: 'Administrator', farm_owner: 'Farm Owner', manager: 'Farm Manager',
  agronomist: 'Agronomist', worker: 'Worker', accountant: 'Accountant',
};

export const UsersPage = () => {
  const { addToast } = useAuth();
  const [users, setUsers]       = useState([]);
  const [loading, setLoading]   = useState(true);
  const [error, setError]       = useState(null);
  const [modalOpen, setModal]   = useState(false);
  const [selected, setSelected] = useState(null);
  const [deleteId, setDeleteId] = useState(null);

  const [name, setName]         = useState('');
  const [email, setEmail]       = useState('');
  const [role, setRole]         = useState('worker');
  const [active, setActive]     = useState(true);
  const [password, setPassword] = useState('');

  const load = async () => {
    setLoading(true); setError(null);
    try {
      const data = await api.get('/users');
      setUsers(data || []);
    } catch (err) { setError(err.message || 'Failed to load users.'); }
    finally { setLoading(false); }
  };

  useEffect(() => { load(); }, []);

  const openCreate = () => {
    setSelected(null); setName(''); setEmail('');
    setRole('worker'); setActive(true); setPassword('');
    setModal(true);
  };

  const openEdit = (u) => {
    setSelected(u); setName(u.name); setEmail(u.email);
    setRole(u.role); setActive(!!u.active); setPassword('');
    setModal(true);
  };

  const handleSave = async (e) => {
    e.preventDefault();
    try {
      if (selected) {
        const payload = { name, email, role, active: active ? 1 : 0 };
        if (password) payload.password = password;
        await api.put(`/users/${selected.id}`, payload);
        addToast('User updated.', 'success');
      } else {
        if (!password) { addToast('Password is required for new users.', 'error'); return; }
        await api.post('/users', { name, email, role, password, active: 1 });
        addToast('User created.', 'success');
      }
      setModal(false); load();
    } catch (err) { addToast(err.message || 'Failed to save user.', 'error'); }
  };

  const handleDelete = async () => {
    try {
      await api.delete(`/users/${deleteId}`);
      addToast('User deleted.', 'success');
      setDeleteId(null); load();
    } catch (err) { addToast(err.message || 'Failed to delete user.', 'error'); }
  };

  // Summary counts
  const activeCount  = users.filter(u => u.active == 1).length;
  const pendingCount = users.filter(u => u.active == 0).length;

  return (
    <div>
      <PageHeader
        title="User Directory"
        subtitle="Manage system accounts, roles and access"
        actions={<button className="btn btn-primary" onClick={openCreate}>+ Add User</button>}
      />

      {/* Summary row */}
      <div style={{ display: 'flex', gap: '12px', marginBottom: '20px', flexWrap: 'wrap' }}>
        {[
          ['Total Users', users.length, '👤', 'green'],
          ['Active', activeCount, '✅', 'green'],
          ['Pending Approval', pendingCount, '⏳', 'amber'],
        ].map(([label, val, icon, tone]) => (
          <div key={label} style={{
            display: 'flex', alignItems: 'center', gap: '10px',
            background: 'var(--surface)', border: '1px solid var(--border)',
            borderRadius: '8px', padding: '10px 16px', fontSize: '13px',
          }}>
            <span style={{ color: 'var(--text-sub)' }}>{label}:</span>
            <strong>{val}</strong>
          </div>
        ))}
      </div>

      {error ? (
        <ErrorState message={error} onRetry={load} />
      ) : (
        <DataTable
          loading={loading}
          columns={[
            {
              header: 'Name',
              render: (r) => (
                <div>
                  <div style={{ fontWeight: 600 }}>{r.name}</div>
                  <div style={{ fontSize: '12px', color: 'var(--text-sub)' }}>{r.email}</div>
                </div>
              )
            },
            { header: 'Role', render: (r) => <StatusBadge status={r.role} /> },
            {
              header: 'Status',
              render: (r) => (
                <StatusBadge status={r.active == 1 ? 'active' : 'pending'} />
              )
            },
            {
              header: 'Created',
              render: (r) => r.created_at
                ? new Date(r.created_at).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })
                : 'N/A'
            },
            {
              header: 'Actions',
              render: (r) => (
                <div style={{ display: 'flex', gap: '6px' }}>
                  <button className="btn btn-secondary btn-sm" onClick={() => openEdit(r)}>Edit</button>
                  <button className="btn btn-danger btn-sm" onClick={() => setDeleteId(r.id)}>Delete</button>
                </div>
              )
            }
          ]}
          data={users}
          searchPlaceholder="Search by name, email or role…"
          emptyTitle="No users found"
          emptyDesc="No user records exist in the database."
        />
      )}

      {/* Create / Edit Modal */}
      <Modal
        isOpen={modalOpen}
        onClose={() => setModal(false)}
        title={selected ? `Edit: ${selected.name}` : 'Add New User'}
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setModal(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSave}>
              {selected ? 'Save Changes' : 'Create User'}
            </button>
          </>
        }
      >
        <form onSubmit={handleSave}>
          <div className="form-group">
            <label className="form-label">Full Name *</label>
            <input className="form-control" value={name} onChange={e => setName(e.target.value)} required />
          </div>
          <div className="form-group">
            <label className="form-label">Email Address *</label>
            <input type="email" className="form-control" value={email} onChange={e => setEmail(e.target.value)} required />
          </div>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Role *</label>
              <select className="form-control" value={role} onChange={e => setRole(e.target.value)}>
                {ROLES.map(r => <option key={r} value={r}>{ROLE_LABEL[r]}</option>)}
              </select>
            </div>
            <div className="form-group">
              <label className="form-label">Account Status</label>
              <select className="form-control" value={active ? '1' : '0'} onChange={e => setActive(e.target.value === '1')}>
                <option value="1">Active</option>
                <option value="0">Inactive / Pending</option>
              </select>
            </div>
          </div>
          <div className="form-group">
            <label className="form-label">{selected ? 'New Password (leave blank to keep)' : 'Password *'}</label>
            <input
              type="password"
              className="form-control"
              value={password}
              onChange={e => setPassword(e.target.value)}
              placeholder="Min. 6 characters"
              required={!selected}
            />
          </div>
        </form>
      </Modal>

      <ConfirmDialog
        isOpen={!!deleteId}
        onClose={() => setDeleteId(null)}
        onConfirm={handleDelete}
        title="Delete User"
        message="This will permanently delete the user account. This action cannot be undone."
        confirmText="Delete User"
      />
    </div>
  );
};

export default UsersPage;
