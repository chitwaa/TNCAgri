import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { PageHeader, DataTable, Modal, ConfirmDialog, LoadingSpinner, ErrorState, StatusBadge } from '../../components/common/CommonUI.jsx';

export const ProcurementPage = () => {
  const { role, addToast } = useAuth();
  const [orders, setOrders] = useState([]);
  const [suppliers, setSuppliers] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [modalOpen, setModalOpen] = useState(false);
  const [deleteId, setDeleteId] = useState(null);
  const [formSupplier, setFormSupplier] = useState('');
  const [formItem, setFormItem] = useState('');
  const [formQty, setFormQty] = useState('');
  const [formCost, setFormCost] = useState('');
  const [formDate, setFormDate] = useState(new Date().toISOString().split('T')[0]);

  const fetchData = async () => {
    setLoading(true);
    setError(null);
    try {
      const [poData, supData] = await Promise.all([
        api.get('/purchase-orders'),
        api.get('/suppliers')
      ]);
      setOrders(poData || []);
      setSuppliers(supData || []);
      if (supData?.length) setFormSupplier(String(supData[0].id));
    } catch (err) {
      setError(err.message || 'Failed to load purchase orders.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => { fetchData(); }, []);

  const handleSave = async (e) => {
    e.preventDefault();
    try {
      await api.post('/purchase-orders', {
        supplier_id: parseInt(formSupplier),
        item_description: formItem,
        quantity: parseFloat(formQty),
        unit_cost: parseFloat(formCost),
        order_date: formDate,
        status: 'pending'
      });
      addToast('Purchase order created.', 'success');
      setModalOpen(false);
      fetchData();
    } catch (err) {
      addToast(err.message || 'Failed to create purchase order.', 'error');
    }
  };

  const handleStatus = async (id, status) => {
    try {
      await api.put(`/purchase-orders/${id}`, { status });
      addToast(`PO marked as ${status}.`, 'success');
      fetchData();
    } catch (err) {
      addToast(err.message || 'Failed to update PO.', 'error');
    }
  };

  const handleDelete = async () => {
    try {
      await api.delete(`/purchase-orders/${deleteId}`);
      addToast('Purchase order deleted.', 'success');
      setDeleteId(null);
      fetchData();
    } catch (err) {
      addToast(err.message || 'Failed to delete PO.', 'error');
    }
  };

  const canManage = ['admin', 'farm_owner', 'accountant'].includes(role);
  if (loading) return <LoadingSpinner text="Loading purchase orders..." />;
  if (error) return <ErrorState message={error} onRetry={fetchData} />;

  return (
    <div>
      <PageHeader
        title="Purchase Orders"
        subtitle="Procurement and input purchasing"
        actions={canManage && (
          <button className="btn btn-primary" onClick={() => setModalOpen(true)} disabled={!suppliers.length}>
            + New PO
          </button>
        )}
      />
      <DataTable
        columns={[
          { header: 'Date', accessor: 'order_date' },
          { header: 'Supplier', accessor: 'supplier_name' },
          { header: 'Item', accessor: 'item_description' },
          { header: 'Qty', render: (r) => Number(r.quantity || 0).toLocaleString() },
          { header: 'Unit Cost', render: (r) => Number(r.unit_cost || 0).toFixed(2) },
          {
            header: 'Total (ZMW)',
            render: (r) => (Number(r.quantity) * Number(r.unit_cost)).toLocaleString('en', {
              minimumFractionDigits: 2, maximumFractionDigits: 2
            })
          },
          { header: 'Status', render: (r) => <StatusBadge status={r.status} /> },
          {
            header: 'Actions',
            render: (r) => canManage && (
              <div style={{ display: 'flex', gap: '6px', flexWrap: 'wrap' }}>
                {r.status === 'pending' && (
                  <>
                    <button className="btn btn-secondary btn-sm" onClick={() => handleStatus(r.id, 'received')}>Received</button>
                    <button className="btn btn-primary btn-sm" onClick={() => handleStatus(r.id, 'paid')}>Mark Paid</button>
                  </>
                )}
                {['admin', 'farm_owner'].includes(role) && (
                  <button className="btn btn-danger btn-sm" onClick={() => setDeleteId(r.id)}>Delete</button>
                )}
              </div>
            )
          }
        ]}
        data={orders}
        searchPlaceholder="Search by supplier or item..."
        emptyTitle="No purchase orders"
        emptyDesc="No procurement records exist in the database."
      />

      <Modal
        isOpen={modalOpen}
        onClose={() => setModalOpen(false)}
        title="Create Purchase Order"
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setModalOpen(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSave}>Save</button>
          </>
        }
      >
        <form onSubmit={handleSave}>
          <div className="form-group">
            <label className="form-label">Supplier *</label>
            <select className="form-control" value={formSupplier} onChange={(e) => setFormSupplier(e.target.value)} required>
              {suppliers.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
          </div>
          <div className="form-group">
            <label className="form-label">Item Description *</label>
            <input className="form-control" value={formItem} onChange={(e) => setFormItem(e.target.value)} required />
          </div>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Quantity *</label>
              <input type="number" step="0.01" className="form-control" value={formQty} onChange={(e) => setFormQty(e.target.value)} required />
            </div>
            <div className="form-group">
              <label className="form-label">Unit Cost (ZMW) *</label>
              <input type="number" step="0.01" className="form-control" value={formCost} onChange={(e) => setFormCost(e.target.value)} required />
            </div>
          </div>
          <div className="form-group">
            <label className="form-label">Order Date *</label>
            <input type="date" className="form-control" value={formDate} onChange={(e) => setFormDate(e.target.value)} required />
          </div>
        </form>
      </Modal>

      <ConfirmDialog
        isOpen={!!deleteId}
        onClose={() => setDeleteId(null)}
        onConfirm={handleDelete}
        title="Delete Purchase Order"
        message="Are you sure you want to delete this purchase order?"
      />
    </div>
  );
};

export default ProcurementPage;
