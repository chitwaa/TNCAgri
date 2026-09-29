import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import {
  PageHeader, DataTable, Modal, ConfirmDialog,
  LoadingSpinner, ErrorState, StatusBadge
} from '../../components/common/CommonUI.jsx';

export const WarehousesPage = () => {
  const { role, activeFarm, addToast } = useAuth();

  const [warehouses, setWarehouses] = useState([]);
  const [harvests, setHarvests] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  // Warehouse modal
  const [whModalOpen, setWhModalOpen] = useState(false);
  const [editingWh, setEditingWh] = useState(null);
  const [deleteWhId, setDeleteWhId] = useState(null);
  const [formName, setFormName] = useState('');
  const [formCapacity, setFormCapacity] = useState('');
  const [formType, setFormType] = useState('dry');

  // Stock modal
  const [stockModalOpen, setStockModalOpen] = useState(false);
  const [selectedWh, setSelectedWh] = useState(null);
  const [warehouseStock, setWarehouseStock] = useState([]);
  const [stockLoading, setStockLoading] = useState(false);
  const [stockHarvestId, setStockHarvestId] = useState('');
  const [stockQty, setStockQty] = useState('');
  const [stockDateIn, setStockDateIn] = useState(new Date().toISOString().split('T')[0]);
  const [stockSpoilage, setStockSpoilage] = useState('0');

  const fetchWarehouses = async () => {
    if (!activeFarm?.id) { setLoading(false); return; }
    setLoading(true);
    setError(null);
    try {
      const [whData, hData] = await Promise.all([
        api.get('/warehouses', { farm_id: activeFarm.id }),
        api.get('/harvests', { farm_id: activeFarm.id })
      ]);
      setWarehouses(whData || []);
      setHarvests(hData || []);
    } catch (err) {
      setError(err.message || 'Failed to load warehouses.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => { fetchWarehouses(); }, [activeFarm?.id]);

  const openCreate = () => {
    setEditingWh(null);
    setFormName(''); setFormCapacity(''); setFormType('dry');
    setWhModalOpen(true);
  };

  const openEdit = (wh) => {
    setEditingWh(wh);
    setFormName(wh.name); setFormCapacity(wh.capacity_kg); setFormType(wh.type || 'dry');
    setWhModalOpen(true);
  };

  const handleSaveWarehouse = async (e) => {
    e.preventDefault();
    try {
      const payload = { farm_id: activeFarm.id, name: formName, capacity_kg: parseFloat(formCapacity), type: formType };
      if (editingWh) {
        await api.put(`/warehouses/${editingWh.id}`, payload);
        addToast('Warehouse updated.', 'success');
      } else {
        await api.post('/warehouses', payload);
        addToast('Warehouse registered.', 'success');
      }
      setWhModalOpen(false);
      fetchWarehouses();
    } catch (err) {
      addToast(err.message || 'Failed to save warehouse.', 'error');
    }
  };

  const handleDeleteWarehouse = async () => {
    try {
      await api.delete(`/warehouses/${deleteWhId}`);
      addToast('Warehouse deleted.', 'success');
      setDeleteWhId(null);
      fetchWarehouses();
    } catch (err) {
      addToast(err.message || 'Failed to delete.', 'error');
    }
  };

  const openStockModal = async (wh) => {
    setSelectedWh(wh);
    setStockHarvestId(''); setStockQty(''); setStockSpoilage('0');
    setStockDateIn(new Date().toISOString().split('T')[0]);
    setStockModalOpen(true);
    setStockLoading(true);
    try {
      const data = await api.get(`/warehouses/${wh.id}/stock`);
      setWarehouseStock(data || []);
    } catch (err) {
      setWarehouseStock([]);
    } finally {
      setStockLoading(false);
    }
  };

  const handleAddStock = async (e) => {
    e.preventDefault();
    if (!stockHarvestId) { addToast('Please select a harvest batch.', 'warning'); return; }
    try {
      await api.post(`/warehouses/${selectedWh.id}/stock`, {
        harvest_id: parseInt(stockHarvestId),
        quantity_kg: parseFloat(stockQty),
        date_in: stockDateIn,
        spoilage_kg: parseFloat(stockSpoilage) || 0
      });
      addToast('Stock entry added.', 'success');
      setStockQty(''); setStockSpoilage('0');
      // Reload stock
      const data = await api.get(`/warehouses/${selectedWh.id}/stock`);
      setWarehouseStock(data || []);
      fetchWarehouses(); // refresh utilization
    } catch (err) {
      addToast(err.message || 'Failed to add stock.', 'error');
    }
  };

  const canManage = ['admin', 'farm_owner', 'manager'].includes(role);

  return (
    <div>
      <PageHeader
        title="Warehouses & Storage"
        subtitle={`Post-harvest storage for ${activeFarm?.name || 'selected farm'}`}
        actions={canManage && activeFarm && (
          <button className="btn btn-primary" onClick={openCreate}>+ Add Warehouse</button>
        )}
      />

      {error ? (
        <ErrorState message={error} onRetry={fetchWarehouses} />
      ) : (
        <DataTable
          loading={loading}
          columns={[
            { header: 'Name', accessor: 'name' },
            {
              header: 'Type',
              render: (r) => <StatusBadge status={r.type === 'cold' ? 'cold_storage' : 'dry_storage'} label={r.type === 'cold' ? 'Cold' : 'Dry'} />
            },
            {
              header: 'Capacity',
              render: (r) => `${Number(r.capacity_kg || 0).toLocaleString()} kg`
            },
            {
              header: 'Currently Stored',
              render: (r) => `${Number(r.current_stored_kg || 0).toLocaleString()} kg`
            },
            {
              header: 'Utilization',
              render: (r) => {
                const pct = r.utilization_pct || 0;
                const color = pct > 90 ? 'var(--red-text)' : pct > 70 ? 'var(--amber-text)' : 'var(--green-text)';
                return (
                  <div style={{ display: 'flex', alignItems: 'center', gap: '8px' }}>
                    <div style={{ flex: 1, background: 'var(--border)', borderRadius: '4px', height: '8px', overflow: 'hidden', minWidth: '80px' }}>
                      <div style={{ width: `${pct}%`, background: color, height: '100%', borderRadius: '4px' }} />
                    </div>
                    <span style={{ fontSize: '12px', fontWeight: 600, color }}>{pct}%</span>
                  </div>
                );
              }
            },
            { header: 'Spoilage (kg)', accessor: 'total_spoilage_kg' },
            {
              header: 'Actions',
              render: (r) => (
                <div style={{ display: 'flex', gap: '6px' }}>
                  <button className="btn btn-secondary btn-sm" onClick={() => openStockModal(r)}>
                    Manage Stock
                  </button>
                  {canManage && (
                    <button className="btn btn-secondary btn-sm" onClick={() => openEdit(r)}>Edit</button>
                  )}
                  {['admin', 'farm_owner'].includes(role) && (
                    <button className="btn btn-danger btn-sm" onClick={() => setDeleteWhId(r.id)}>Delete</button>
                  )}
                </div>
              )
            }
          ]}
          data={warehouses}
          emptyTitle="No warehouses registered"
          emptyDesc="No storage facilities have been set up for this farm."
        />
      )}

      {/* Warehouse Create/Edit Modal */}
      <Modal
        isOpen={whModalOpen}
        onClose={() => setWhModalOpen(false)}
        title={editingWh ? `Edit: ${editingWh.name}` : 'Register Warehouse'}
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setWhModalOpen(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSaveWarehouse}>Save</button>
          </>
        }
      >
        <form onSubmit={handleSaveWarehouse}>
          <div className="form-group">
            <label className="form-label">Name *</label>
            <input className="form-control" value={formName} onChange={(e) => setFormName(e.target.value)} required />
          </div>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Capacity (kg) *</label>
              <input type="number" className="form-control" value={formCapacity} onChange={(e) => setFormCapacity(e.target.value)} required />
            </div>
            <div className="form-group">
              <label className="form-label">Storage Type</label>
              <select className="form-control" value={formType} onChange={(e) => setFormType(e.target.value)}>
                <option value="dry">Dry Storage</option>
                <option value="cold">Cold Storage</option>
              </select>
            </div>
          </div>
        </form>
      </Modal>

      {/* Stock Management Modal */}
      <Modal
        isOpen={stockModalOpen}
        onClose={() => setStockModalOpen(false)}
        title={`Stock ${selectedWh?.name}`}
        size="large"
        footer={<button className="btn btn-secondary" onClick={() => setStockModalOpen(false)}>Close</button>}
      >
        {canManage && (
          <form onSubmit={handleAddStock} style={{ marginBottom: '24px', padding: '16px', background: 'var(--surface2)', borderRadius: '8px', border: '1px solid var(--border)' }}>
            <h4 style={{ marginBottom: '12px', fontSize: '14px', fontWeight: 600 }}>Add Stock Entry</h4>
            <div className="form-row">
              <div className="form-group">
                <label className="form-label">Harvest Batch *</label>
                <select className="form-control" value={stockHarvestId} onChange={(e) => setStockHarvestId(e.target.value)} required>
                  <option value="">Select harvest...</option>
                  {harvests.map(h => (
                    <option key={h.id} value={h.id}>
                      {h.crop_name} {h.harvest_date} ({Number(h.quantity_kg || 0).toLocaleString()} kg)
                    </option>
                  ))}
                </select>
              </div>
              <div className="form-group">
                <label className="form-label">Quantity (kg) *</label>
                <input type="number" className="form-control" value={stockQty} onChange={(e) => setStockQty(e.target.value)} required />
              </div>
            </div>
            <div className="form-row">
              <div className="form-group">
                <label className="form-label">Date In</label>
                <input type="date" className="form-control" value={stockDateIn} onChange={(e) => setStockDateIn(e.target.value)} />
              </div>
              <div className="form-group">
                <label className="form-label">Spoilage (kg)</label>
                <input type="number" className="form-control" value={stockSpoilage} onChange={(e) => setStockSpoilage(e.target.value)} />
              </div>
            </div>
            <button type="submit" className="btn btn-primary btn-sm">Add Entry</button>
          </form>
        )}

        {stockLoading ? (
          <LoadingSpinner text="Loading stock records..." />
        ) : (
          <DataTable
            columns={[
              { header: 'Crop', accessor: 'crop_name' },
              { header: 'Grade', accessor: 'grade' },
              { header: 'Date In', accessor: 'date_in' },
              { header: 'Date Out', render: (r) => r.date_out || 'N/A' },
              { header: 'Qty (kg)', render: (r) => Number(r.quantity_kg || 0).toLocaleString() },
              { header: 'Spoilage (kg)', render: (r) => Number(r.spoilage_kg || 0).toLocaleString() }
            ]}
            data={warehouseStock}
            emptyTitle="No stock entries"
            emptyDesc="No produce has been stored in this warehouse yet."
          />
        )}
      </Modal>

      <ConfirmDialog
        isOpen={!!deleteWhId}
        onClose={() => setDeleteWhId(null)}
        onConfirm={handleDeleteWarehouse}
        title="Delete Warehouse"
        message="Are you sure? All stock records for this warehouse will also be removed."
      />
    </div>
  );
};

export default WarehousesPage;
