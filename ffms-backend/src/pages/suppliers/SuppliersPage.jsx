import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { PageHeader, DataTable, Modal, ConfirmDialog, LoadingSpinner, ErrorState } from '../../components/common/CommonUI.jsx';

const CATEGORIES = ['Seeds', 'Fertilizer', 'Chemicals', 'Equipment', 'Fuel', 'Veterinary', 'General Supplies'];

export const SuppliersPage = () => {
  const { role, addToast } = useAuth();
  const [suppliers, setSuppliers] = useState([]);
  const [loading, setLoading]     = useState(true);
  const [error, setError]         = useState(null);
  const [modalOpen, setModal]     = useState(false);
  const [selected, setSelected]   = useState(null);
  const [deleteId, setDeleteId]   = useState(null);

  const [formName, setName]         = useState('');
  const [formPhone, setPhone]       = useState('');
  const [formCategory, setCategory] = useState('General Supplies');
  const [formRating, setRating]     = useState('5.0');

  const load = async () => {
    setLoading(true); setError(null);
    try {
      const data = await api.get('/suppliers');
      setSuppliers(data || []);
    } catch (err) { setError(err.message || 'Failed to load suppliers.'); }
    finally { setLoading(false); }
  };

  useEffect(() => { load(); }, []);

  const openCreate = () => {
    setSelected(null); setName(''); setPhone(''); setCategory('General Supplies'); setRating('5.0');
    setModal(true);
  };

  const openEdit = (s) => {
    setSelected(s); setName(s.name); setPhone(s.phone || '');
    setCategory(s.category || 'General Supplies'); setRating(String(s.rating || '5.0'));
    setModal(true);
  };

  const handleSave = async (e) => {
    e.preventDefault();
    try {
      const payload = { name: formName, phone: formPhone || null, category: formCategory, rating: parseFloat(formRating) };
      if (selected) {
        await api.put(`/suppliers/${selected.id}`, payload);
        addToast('Supplier updated.', 'success');
      } else {
        await api.post('/suppliers', payload);
        addToast('Supplier added.', 'success');
      }
      setModal(false); load();
    } catch (err) { addToast(err.message || 'Failed to save supplier.', 'error'); }
  };

  const handleDelete = async () => {
    try {
      await api.delete(`/suppliers/${deleteId}`);
      addToast('Supplier deleted.', 'success');
      setDeleteId(null); load();
    } catch (err) { addToast(err.message || 'Failed to delete.', 'error'); }
  };

  const canManage = ['admin', 'farm_owner', 'accountant'].includes(role);

  return (
    <div>
      <PageHeader
        title="Suppliers"
        subtitle="Input vendors and procurement partners"
        actions={canManage && (
          <button className="btn btn-primary" onClick={openCreate}>+ Add Supplier</button>
        )}
      />

      {error ? <ErrorState message={error} onRetry={load} /> : (
        <DataTable
          loading={loading}
          columns={[
            {
              header: 'Supplier',
              render: r => (
                <div>
                  <div style={{ fontWeight: 600 }}>{r.name}</div>
                  {r.phone && <div style={{ fontSize: '12px', color: 'var(--text-sub)' }}>{r.phone}</div>}
                </div>
              )
            },
            { header: 'Category', accessor: 'category' },
            {
              header: 'Rating',
              render: r => (
                <span style={{ fontWeight: 600 }}>
                  {'★'.repeat(Math.round(Number(r.rating || 0)))}{'☆'.repeat(5 - Math.round(Number(r.rating || 0)))}
                  {' '}{Number(r.rating || 0).toFixed(1)}
                </span>
              )
            },
            {
              header: 'Orders',
              render: r => r.orders_count ?? 'N/A'
            },
            {
              header: 'Total Procurement',
              render: r => r.total_procurement_value
                ? `ZMW ${Number(r.total_procurement_value).toLocaleString()}`
                : 'N/A'
            },
            {
              header: 'Actions',
              render: r => canManage && (
                <div style={{ display: 'flex', gap: '6px' }}>
                  <button className="btn btn-secondary btn-sm" onClick={() => openEdit(r)}>Edit</button>
                  <button className="btn btn-danger btn-sm" onClick={() => setDeleteId(r.id)}>Delete</button>
                </div>
              )
            }
          ]}
          data={suppliers}
          searchPlaceholder="Search by name or category…"
          emptyTitle="No suppliers registered"
          emptyDesc="No supplier records exist in the database."
        />
      )}

      <Modal
        isOpen={modalOpen}
        onClose={() => setModal(false)}
        title={selected ? 'Edit Supplier' : 'Add Supplier'}
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setModal(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSave}>Save</button>
          </>
        }
      >
        <form onSubmit={handleSave}>
          <div className="form-group">
            <label className="form-label">Name *</label>
            <input className="form-control" value={formName} onChange={e => setName(e.target.value)} required />
          </div>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Phone</label>
              <input className="form-control" value={formPhone} onChange={e => setPhone(e.target.value)} placeholder="+260 9XX XXX XXX" />
            </div>
            <div className="form-group">
              <label className="form-label">Rating (1–5)</label>
              <input type="number" step="0.1" min="1" max="5" className="form-control" value={formRating} onChange={e => setRating(e.target.value)} />
            </div>
          </div>
          <div className="form-group">
            <label className="form-label">Category</label>
            <select className="form-control" value={formCategory} onChange={e => setCategory(e.target.value)}>
              {CATEGORIES.map(c => <option key={c} value={c}>{c}</option>)}
            </select>
          </div>
        </form>
      </Modal>

      <ConfirmDialog
        isOpen={!!deleteId}
        onClose={() => setDeleteId(null)}
        onConfirm={handleDelete}
        title="Delete Supplier"
        message="Are you sure you want to delete this supplier? Associated purchase orders will remain."
      />
    </div>
  );
};

export default SuppliersPage;
