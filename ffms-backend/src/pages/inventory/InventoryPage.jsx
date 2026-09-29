import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { PageHeader, DataTable, Modal, ConfirmDialog, LoadingSpinner, ErrorState } from '../../components/common/CommonUI.jsx';

export const InventoryPage = () => {
  const { role, activeFarm, addToast } = useAuth();
  const [items, setItems] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const [itemModalOpen, setItemModalOpen] = useState(false);
  const [movementModalOpen, setMovementModalOpen] = useState(false);
  const [selectedItem, setSelectedItem] = useState(null);
  const [deleteId, setDeleteId] = useState(null);

  // Item form
  const [formName, setFormName] = useState('');
  const [formCategory, setFormCategory] = useState('fertilizer');
  const [formQty, setFormQty] = useState('50');
  const [formUnit, setFormUnit] = useState('50kg bags');
  const [formReorder, setFormReorder] = useState('10');
  const [formExpiry, setFormExpiry] = useState('');

  // Movement form
  const [moveType, setMoveType] = useState('stock_in');
  const [moveQty, setMoveQty] = useState('5');
  const [moveDate, setMoveDate] = useState(new Date().toISOString().split('T')[0]);
  const [moveNote, setMoveNote] = useState('');

  const fetchInventory = async () => {
    if (!activeFarm?.id) return;
    setLoading(true);
    setError(null);
    try {
      const data = await api.get('/inventory', { farm_id: activeFarm.id });
      setItems(data || []);
    } catch (err) {
      setError(err.message || 'Failed to load inventory from database.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchInventory();
  }, [activeFarm?.id]);

  const openCreateModal = () => {
    setSelectedItem(null);
    setFormName('');
    setFormCategory('fertilizer');
    setFormQty('20');
    setFormUnit('50kg bags');
    setFormReorder('10');
    setFormExpiry('');
    setItemModalOpen(true);
  };

  const openEditModal = (item) => {
    setSelectedItem(item);
    setFormName(item.item_name);
    setFormCategory(item.category);
    setFormQty(item.quantity);
    setFormUnit(item.unit);
    setFormReorder(item.reorder_level);
    setFormExpiry(item.expiry_date || '');
    setItemModalOpen(true);
  };

  const openMovementModal = (item) => {
    setSelectedItem(item);
    setMoveType('stock_in');
    setMoveQty('5');
    setMoveDate(new Date().toISOString().split('T')[0]);
    setMoveNote('');
    setMovementModalOpen(true);
  };

  const handleSaveItem = async (e) => {
    e.preventDefault();
    try {
      const payload = {
        farm_id: activeFarm.id,
        item_name: formName,
        category: formCategory,
        quantity: parseFloat(formQty),
        unit: formUnit,
        reorder_level: parseFloat(formReorder),
        expiry_date: formExpiry || null
      };

      if (selectedItem) {
        await api.put(`/inventory/${selectedItem.id}`, payload);
        addToast('Inventory item updated!', 'success');
      } else {
        await api.post('/inventory', payload);
        addToast('New inventory item added to database!', 'success');
      }

      setItemModalOpen(false);
      fetchInventory();
    } catch (err) {
      addToast(err.message || 'Failed to save inventory item.', 'error');
    }
  };

  const handleSaveMovement = async (e) => {
    e.preventDefault();
    if (!selectedItem) return;
    try {
      await api.post(`/inventory/${selectedItem.id}/stock-movement`, {
        type: moveType,
        quantity: parseFloat(moveQty),
        date: moveDate,
        note: moveNote
      });
      addToast(`Stock movement (${moveType}) recorded successfully!`, 'success');
      setMovementModalOpen(false);
      fetchInventory();
    } catch (err) {
      addToast(err.message || 'Stock movement failed.', 'error');
    }
  };

  const handleDelete = async () => {
    try {
      await api.delete(`/inventory/${deleteId}`);
      addToast('Inventory item deleted.', 'success');
      setDeleteId(null);
      fetchInventory();
    } catch (err) {
      addToast(err.message || 'Failed to delete item.', 'error');
    }
  };

  const canManage = ['admin', 'farm_owner', 'manager'].includes(role);

  return (
    <div>
      <PageHeader
        title="Inventory"
        subtitle={`${activeFarm?.name ? activeFarm.name + '  |  ' : ''}Seeds, fertilizers, chemicals, fuel and stock levels`}
        actions={
          canManage && activeFarm && (
            <button className="btn btn-primary" onClick={openCreateModal}>
              Add Stock Item
            </button>
          )
        }
      />

      {error ? (
        <ErrorState message={error} onRetry={fetchInventory} />
      ) : (
        <DataTable
          columns={[
            { header: 'ID', accessor: 'id', style: { width: '50px' } },
            {
              header: 'Item Name',
              render: (row) => (
                <div>
                  <strong>{row.item_name}</strong>
                  {row.is_low_stock === 1 && (
                    <span style={{ marginLeft: '8px', fontSize: '11px', color: '#dc2626', fontWeight: 700 }}>
                      ⚠️ LOW STOCK
                    </span>
                  )}
                </div>
              )
            },
            {
              header: 'Category',
              render: (row) => (
                <span style={{ fontSize: '11.5px', fontWeight: 600, padding: '2px 8px', borderRadius: '999px', background: 'var(--surface2)', border: '1px solid var(--border)', color: 'var(--text-sub)' }}>
                  {row.category}
                </span>
              )
            },
            {
              header: 'Current Balance',
              render: (row) => (
                <span style={{ fontWeight: 700, fontSize: '14px', color: row.is_low_stock ? 'var(--red-text)' : 'inherit' }}>
                  {parseFloat(row.quantity).toLocaleString()} {row.unit}
                </span>
              )
            },
            {
              header: 'Reorder Point',
              render: (row) => `${parseFloat(row.reorder_level).toLocaleString()} ${row.unit}`
            },
            { header: 'Expiry Date', accessor: 'expiry_date' },
            {
              header: 'Actions',
              render: (row) => (
                <div style={{ display: 'flex', gap: '6px', flexWrap: 'wrap' }}>
                  <button className="btn btn-primary btn-sm" onClick={() => openMovementModal(row)}>
                    🔄 Adjust Stock
                  </button>
                  {canManage && (
                    <button className="btn btn-secondary btn-sm" onClick={() => openEditModal(row)}>
                      Edit
                    </button>
                  )}
                  {['admin', 'farm_owner'].includes(role) && (
                    <button className="btn btn-danger btn-sm" onClick={() => setDeleteId(row.id)}>
                      Delete
                    </button>
                  )}
                </div>
              )
            }
          ]}
          data={items}
          loading={loading}
          searchPlaceholder="Search inventory items..."
        />
      )}

      {/* Item Create/Edit Modal */}
      <Modal
        isOpen={itemModalOpen}
        onClose={() => setItemModalOpen(false)}
        title={selectedItem ? `Edit Item: ${selectedItem.item_name}` : 'Add New Inventory Item'}
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setItemModalOpen(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSaveItem}>Save Item</button>
          </>
        }
      >
        <form onSubmit={handleSaveItem}>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Item Name *</label>
              <input
                type="text"
                className="form-control"
                value={formName}
                onChange={(e) => setFormName(e.target.value)}
                placeholder="e.g. NPK 17:17:17 Fertilizer"
                required
              />
            </div>
            <div className="form-group">
              <label className="form-label">Category *</label>
              <select
                className="form-control"
                value={formCategory}
                onChange={(e) => setFormCategory(e.target.value)}
              >
                <option value="fertilizer">Fertilizer</option>
                <option value="seed">Seed</option>
                <option value="chemical">Chemical / Pesticide</option>
                <option value="feed">Animal Feed</option>
                <option value="veterinary">Veterinary Meds</option>
                <option value="fuel">Fuel / Lubricant</option>
                <option value="tool">Tools & Spares</option>
                <option value="other">Other Supplies</option>
              </select>
            </div>
          </div>

          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Initial Quantity *</label>
              <input
                type="number"
                step="0.01"
                className="form-control"
                value={formQty}
                onChange={(e) => setFormQty(e.target.value)}
                required
              />
            </div>
            <div className="form-group">
              <label className="form-label">Unit of Measure *</label>
              <input
                type="text"
                className="form-control"
                value={formUnit}
                onChange={(e) => setFormUnit(e.target.value)}
                placeholder="50kg bags, liters, kg"
                required
              />
            </div>
          </div>

          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Reorder Warning Threshold</label>
              <input
                type="number"
                step="0.01"
                className="form-control"
                value={formReorder}
                onChange={(e) => setFormReorder(e.target.value)}
              />
            </div>
            <div className="form-group">
              <label className="form-label">Expiry Date</label>
              <input
                type="date"
                className="form-control"
                value={formExpiry}
                onChange={(e) => setFormExpiry(e.target.value)}
              />
            </div>
          </div>
        </form>
      </Modal>

      {/* Stock Movement Modal */}
      <Modal
        isOpen={movementModalOpen}
        onClose={() => setMovementModalOpen(false)}
        title={`Adjust Stock ${selectedItem?.item_name}`}
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setMovementModalOpen(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSaveMovement}>Record Movement</button>
          </>
        }
      >
        <form onSubmit={handleSaveMovement}>
          <p style={{ marginBottom: '16px', fontSize: '13.5px' }}>
            Current Stock: <strong>{selectedItem?.quantity} {selectedItem?.unit}</strong>
          </p>

          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Movement Type *</label>
              <select
                className="form-control"
                value={moveType}
                onChange={(e) => setMoveType(e.target.value)}
              >
                <option value="stock_in">➕ Stock In (Received / Purchased)</option>
                <option value="stock_out">➖ Stock Out (Applied / Used in Field)</option>
              </select>
            </div>
            <div className="form-group">
              <label className="form-label">Quantity ({selectedItem?.unit}) *</label>
              <input
                type="number"
                step="0.01"
                min="0.01"
                className="form-control"
                value={moveQty}
                onChange={(e) => setMoveQty(e.target.value)}
                required
              />
            </div>
          </div>

          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Transaction Date *</label>
              <input
                type="date"
                className="form-control"
                value={moveDate}
                onChange={(e) => setMoveDate(e.target.value)}
                required
              />
            </div>
            <div className="form-group">
              <label className="form-label">Operational Note / Reason</label>
              <input
                type="text"
                className="form-control"
                value={moveNote}
                onChange={(e) => setMoveNote(e.target.value)}
                placeholder="e.g. Applied on North Maize Plot"
              />
            </div>
          </div>
        </form>
      </Modal>

      <ConfirmDialog
        isOpen={!!deleteId}
        onClose={() => setDeleteId(null)}
        onConfirm={handleDelete}
        title="Confirm Item Deletion"
        message="Are you sure you want to delete this inventory item? Historical stock movements will also be purged."
      />
    </div>
  );
};

export default InventoryPage;
