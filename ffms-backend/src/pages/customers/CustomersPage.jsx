import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { PageHeader, DataTable, Modal, ConfirmDialog, LoadingSpinner, ErrorState } from '../../components/common/CommonUI.jsx';

export const CustomersPage = () => {
  const { role, addToast } = useAuth();
  const [customers, setCustomers] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [modalOpen, setModalOpen] = useState(false);
  const [selected, setSelected] = useState(null);
  const [deleteId, setDeleteId] = useState(null);
  const [formName, setFormName] = useState('');
  const [formPhone, setFormPhone] = useState('');
  const [formLocation, setFormLocation] = useState('');
  const [formType, setFormType] = useState('individual');

  const fetchCustomers = async () => {
    setLoading(true);
    setError(null);
    try {
      const data = await api.get('/customers');
      setCustomers(data || []);
    } catch (err) {
      setError(err.message || 'Failed to load customers.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => { fetchCustomers(); }, []);

  const openCreate = () => {
    setSelected(null);
    setFormName('');
    setFormPhone('');
    setFormLocation('');
    setFormType('individual');
    setModalOpen(true);
  };

  const openEdit = (c) => {
    setSelected(c);
    setFormName(c.name);
    setFormPhone(c.phone || '');
    setFormLocation(c.location || '');
    setFormType(c.type || 'individual');
    setModalOpen(true);
  };

  const handleSave = async (e) => {
    e.preventDefault();
    try {
      const payload = { name: formName, phone: formPhone || null, location: formLocation || null, type: formType };
      if (selected) {
        await api.put(`/customers/${selected.id}`, payload);
        addToast('Customer updated.', 'success');
      } else {
        await api.post('/customers', payload);
        addToast('Customer added.', 'success');
      }
      setModalOpen(false);
      fetchCustomers();
    } catch (err) {
      addToast(err.message || 'Failed to save customer.', 'error');
    }
  };

  const handleDelete = async () => {
    try {
      await api.delete(`/customers/${deleteId}`);
      addToast('Customer deleted.', 'success');
      setDeleteId(null);
      fetchCustomers();
    } catch (err) {
      addToast(err.message || 'Failed to delete customer.', 'error');
    }
  };

  const canManage = ['admin', 'farm_owner', 'accountant'].includes(role);
  if (loading) return <LoadingSpinner text="Loading customers..." />;
  if (error) return <ErrorState message={error} onRetry={fetchCustomers} />;

  return (
    <div>
      <PageHeader title="Customer CRM" subtitle="Buyers and commercial relationships"
        actions={canManage && <button className="btn btn-primary" onClick={openCreate}>+ Add Customer</button>} />
      <DataTable
        columns={[
          { header: 'Name', accessor: 'name' },
          { header: 'Phone', accessor: 'phone' },
          { header: 'Location', accessor: 'location' },
          { header: 'Type', accessor: 'type' },
          { header: 'Orders', accessor: 'total_orders' },
          { header: 'Total Spent', render: (r) => Number(r.total_spent || 0).toLocaleString() },
          {
            header: 'Actions',
            render: (r) => canManage && (
              <div style={{ display: 'flex', gap: '6px' }}>
                <button className="btn btn-secondary btn-sm" onClick={() => openEdit(r)}>Edit</button>
                <button className="btn btn-danger btn-sm" onClick={() => setDeleteId(r.id)}>Delete</button>
              </div>
            )
          }
        ]}
        data={customers}
        emptyTitle="No customers registered"
        emptyDesc="No customer records exist in the database."
      />
      <Modal isOpen={modalOpen} onClose={() => setModalOpen(false)} title={selected ? 'Edit Customer' : 'Add Customer'}
        footer={<><button className="btn btn-secondary" onClick={() => setModalOpen(false)}>Cancel</button><button className="btn btn-primary" onClick={handleSave}>Save</button></>}>
        <form onSubmit={handleSave}>
          <div className="form-group"><label className="form-label">Name</label><input className="form-control" value={formName} onChange={(e) => setFormName(e.target.value)} required /></div>
          <div className="form-group"><label className="form-label">Phone</label><input className="form-control" value={formPhone} onChange={(e) => setFormPhone(e.target.value)} /></div>
          <div className="form-group"><label className="form-label">Location</label><input className="form-control" value={formLocation} onChange={(e) => setFormLocation(e.target.value)} /></div>
          <div className="form-group"><label className="form-label">Type</label>
            <select className="form-control" value={formType} onChange={(e) => setFormType(e.target.value)}>
              <option value="individual">Individual</option><option value="business">Business</option>
            </select></div>
        </form>
      </Modal>
      <ConfirmDialog isOpen={!!deleteId} onClose={() => setDeleteId(null)} onConfirm={handleDelete} message="Delete this customer permanently?" />
    </div>
  );
};

export default CustomersPage;
