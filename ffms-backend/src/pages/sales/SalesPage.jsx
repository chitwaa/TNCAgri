import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { PageHeader, DataTable, Modal, ConfirmDialog, LoadingSpinner, ErrorState, StatusBadge } from '../../components/common/CommonUI.jsx';

export const SalesPage = () => {
  const { role, activeFarm, addToast } = useAuth();
  const [orders, setOrders] = useState([]);
  const [customers, setCustomers] = useState([]);
  const [harvests, setHarvests] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [modalOpen, setModalOpen] = useState(false);
  const [deleteId, setDeleteId] = useState(null);
  const [formCustomer, setFormCustomer] = useState('');
  const [formHarvest, setFormHarvest] = useState('');
  const [formDate, setFormDate] = useState(new Date().toISOString().split('T')[0]);
  const [formQty, setFormQty] = useState('');
  const [formPrice, setFormPrice] = useState('');

  const fetchData = async () => {
    setLoading(true);
    setError(null);
    try {
      const [oData, cData, hData] = await Promise.all([
        api.get('/sales-orders'),
        api.get('/customers'),
        activeFarm?.id ? api.get('/harvests', { farm_id: activeFarm.id }) : Promise.resolve([])
      ]);
      setOrders(oData || []);
      setCustomers(cData || []);
      setHarvests(hData || []);
      if (cData?.length) setFormCustomer(String(cData[0].id));
      if (hData?.length) setFormHarvest(String(hData[0].id));
    } catch (err) {
      setError(err.message || 'Failed to load sales orders.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => { fetchData(); }, [activeFarm?.id]);

  const handleSave = async (e) => {
    e.preventDefault();
    try {
      await api.post('/sales-orders', {
        customer_id: parseInt(formCustomer),
        harvest_id: parseInt(formHarvest),
        order_date: formDate,
        quantity_kg: parseFloat(formQty),
        unit_price: parseFloat(formPrice),
        status: 'pending'
      });
      addToast('Sales order created.', 'success');
      setModalOpen(false);
      fetchData();
    } catch (err) {
      addToast(err.message || 'Failed to create order.', 'error');
    }
  };

  const handleStatus = async (id, status) => {
    try {
      await api.put(`/sales-orders/${id}`, { status });
      addToast(`Order marked as ${status}.`, 'success');
      fetchData();
    } catch (err) {
      addToast(err.message || 'Failed to update order.', 'error');
    }
  };

  const handleDelete = async () => {
    try {
      await api.delete(`/sales-orders/${deleteId}`);
      addToast('Sales order deleted.', 'success');
      setDeleteId(null);
      fetchData();
    } catch (err) {
      addToast(err.message || 'Failed to delete order.', 'error');
    }
  };

  const canManage = ['admin', 'farm_owner', 'accountant'].includes(role);
  if (loading) return <LoadingSpinner text="Loading sales orders..." />;
  if (error) return <ErrorState message={error} onRetry={fetchData} />;

  return (
    <div>
      <PageHeader
        title="Sales Orders"
        subtitle="Customer orders and revenue from harvest sales"
        actions={canManage && (
          <button className="btn btn-primary" onClick={() => setModalOpen(true)} disabled={!customers.length || !harvests.length}>
            + New Order
          </button>
        )}
      />
      <DataTable
        columns={[
          { header: 'Date', accessor: 'order_date' },
          { header: 'Customer', accessor: 'customer_name' },
          { header: 'Crop', accessor: 'crop_name' },
          { header: 'Qty (kg)', render: (r) => Number(r.quantity_kg || 0).toLocaleString() },
          { header: 'Unit Price', render: (r) => Number(r.unit_price || 0).toFixed(2) },
          {
            header: 'Total (ZMW)',
            render: (r) => (Number(r.quantity_kg) * Number(r.unit_price)).toLocaleString('en', {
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
                    <button className="btn btn-primary btn-sm" onClick={() => handleStatus(r.id, 'paid')}>Mark Paid</button>
                    <button className="btn btn-secondary btn-sm" onClick={() => handleStatus(r.id, 'delivered')}>Delivered</button>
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
        searchPlaceholder="Search by customer or crop..."
        emptyTitle="No sales orders"
        emptyDesc="No sales have been recorded yet."
      />

      <Modal
        isOpen={modalOpen}
        onClose={() => setModalOpen(false)}
        title="Create Sales Order"
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setModalOpen(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSave}>Save</button>
          </>
        }
      >
        <form onSubmit={handleSave}>
          <div className="form-group">
            <label className="form-label">Customer *</label>
            <select className="form-control" value={formCustomer} onChange={(e) => setFormCustomer(e.target.value)} required>
              {customers.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select>
          </div>
          <div className="form-group">
            <label className="form-label">Harvest Batch *</label>
            <select className="form-control" value={formHarvest} onChange={(e) => setFormHarvest(e.target.value)} required>
              {harvests.map(h => (
                <option key={h.id} value={h.id}>
                  {h.crop_name} {h.harvest_date} ({Number(h.quantity_kg || 0).toLocaleString()} kg)
                </option>
              ))}
            </select>
          </div>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Order Date *</label>
              <input type="date" className="form-control" value={formDate} onChange={(e) => setFormDate(e.target.value)} required />
            </div>
            <div className="form-group">
              <label className="form-label">Quantity (kg) *</label>
              <input type="number" step="0.01" className="form-control" value={formQty} onChange={(e) => setFormQty(e.target.value)} required />
            </div>
          </div>
          <div className="form-group">
            <label className="form-label">Unit Price (ZMW/kg) *</label>
            <input type="number" step="0.01" className="form-control" value={formPrice} onChange={(e) => setFormPrice(e.target.value)} required />
          </div>
        </form>
      </Modal>

      <ConfirmDialog
        isOpen={!!deleteId}
        onClose={() => setDeleteId(null)}
        onConfirm={handleDelete}
        title="Delete Sales Order"
        message="Are you sure you want to delete this sales order?"
      />
    </div>
  );
};

export default SalesPage;
