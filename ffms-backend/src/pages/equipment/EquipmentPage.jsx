import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { PageHeader, DataTable, Modal, ConfirmDialog, LoadingSpinner, ErrorState } from '../../components/common/CommonUI.jsx';

export const EquipmentPage = () => {
  const { role, activeFarm, addToast } = useAuth();
  const [equipment, setEquipment] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const [modalOpen, setModalOpen] = useState(false);
  const [maintModalOpen, setMaintModalOpen] = useState(false);
  const [usageModalOpen, setUsageModalOpen] = useState(false);
  const [selectedEq, setSelectedEq] = useState(null);
  const [deleteId, setDeleteId] = useState(null);

  // Eq form
  const [formName, setFormName] = useState('');
  const [formType, setFormType] = useState('Tractor');
  const [formFuel, setFormFuel] = useState('Diesel');
  const [formPurchase, setFormPurchase] = useState('2024-01-01');

  // Maint form
  const [maintDate, setMaintDate] = useState(new Date().toISOString().split('T')[0]);
  const [maintDesc, setMaintDesc] = useState('');
  const [maintCost, setMaintCost] = useState('150.00');
  const [maintNext, setMaintNext] = useState('');

  // Usage form
  const [usageDate, setUsageDate] = useState(new Date().toISOString().split('T')[0]);
  const [usageHours, setUsageHours] = useState('5.0');
  const [usageFuel, setUsageFuel] = useState('30.0');

  const fetchEquipment = async () => {
    if (!activeFarm?.id) return;
    setLoading(true);
    setError(null);
    try {
      const data = await api.get('/equipment', { farm_id: activeFarm.id });
      setEquipment(data || []);
    } catch (err) {
      setError(err.message || 'Failed to load equipment from database.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchEquipment();
  }, [activeFarm?.id]);

  const openCreateModal = () => {
    setSelectedEq(null);
    setFormName('');
    setFormType('Tractor');
    setFormFuel('Diesel');
    setFormPurchase('2024-01-01');
    setModalOpen(true);
  };

  const openEditModal = (eq) => {
    setSelectedEq(eq);
    setFormName(eq.name);
    setFormType(eq.type || 'Tractor');
    setFormFuel(eq.fuel_type || 'Diesel');
    setFormPurchase(eq.purchase_date || '');
    setModalOpen(true);
  };

  const handleSaveEq = async (e) => {
    e.preventDefault();
    try {
      const payload = {
        farm_id: activeFarm.id,
        name: formName,
        type: formType,
        fuel_type: formFuel,
        purchase_date: formPurchase
      };

      if (selectedEq) {
        await api.put(`/equipment/${selectedEq.id}`, payload);
        addToast('Equipment updated!', 'success');
      } else {
        await api.post('/equipment', payload);
        addToast('New equipment unit registered in database!', 'success');
      }

      setModalOpen(false);
      fetchEquipment();
    } catch (err) {
      addToast(err.message || 'Failed to save equipment.', 'error');
    }
  };

  const handleSaveMaint = async (e) => {
    e.preventDefault();
    if (!selectedEq) return;
    try {
      await api.post(`/equipment/${selectedEq.id}/maintenance`, {
        date: maintDate,
        description: maintDesc,
        cost: parseFloat(maintCost),
        next_due_date: maintNext || null
      });
      addToast('Maintenance log recorded in database!', 'success');
      setMaintModalOpen(false);
      fetchEquipment();
    } catch (err) {
      addToast(err.message || 'Failed to record maintenance.', 'error');
    }
  };

  const handleSaveUsage = async (e) => {
    e.preventDefault();
    if (!selectedEq) return;
    try {
      await api.post(`/equipment/${selectedEq.id}/usage-logs`, {
        date: usageDate,
        hours_used: parseFloat(usageHours),
        fuel_consumed_liters: parseFloat(usageFuel)
      });
      addToast('Equipment usage & fuel logged!', 'success');
      setUsageModalOpen(false);
      fetchEquipment();
    } catch (err) {
      addToast(err.message || 'Failed to log usage.', 'error');
    }
  };

  const handleDelete = async () => {
    try {
      await api.delete(`/equipment/${deleteId}`);
      addToast('Equipment deleted successfully.', 'success');
      setDeleteId(null);
      fetchEquipment();
    } catch (err) {
      addToast(err.message || 'Failed to delete equipment.', 'error');
    }
  };

  const canEdit = ['admin', 'farm_owner', 'manager'].includes(role);

  return (
    <div>
      <PageHeader
        title="Equipment"
        subtitle={`${activeFarm?.name ? activeFarm.name + '  |  ' : ''}Tractors, sprayers, machinery and fuel consumption`}
        actions={
          canEdit && activeFarm && (
            <button className="btn btn-primary" onClick={openCreateModal}>
              Register Equipment
            </button>
          )
        }
      />

      {error ? (
        <ErrorState message={error} onRetry={fetchEquipment} />
      ) : (
        <DataTable
          columns={[
            { header: 'ID', accessor: 'id', style: { width: '50px' } },
            {
              header: 'Machine / Unit Name',
              render: (row) => <strong>{row.name}</strong>
            },
            {
              header: 'Type',
              render: (row) => (
                <span style={{ fontSize: '11.5px', fontWeight: 600, padding: '2px 8px', borderRadius: '999px', background: 'var(--surface2)', border: '1px solid var(--border)', color: 'var(--text-sub)' }}>
                  {row.type}
                </span>
              )
            },
            { header: 'Fuel Type', accessor: 'fuel_type' },
            {
              header: 'Hours Used',
              render: (row) => `${parseFloat(row.total_hours_used || 0).toFixed(1)} hrs`
            },
            {
              header: 'Fuel Consumed',
              render: (row) => `${parseFloat(row.total_fuel_consumed || 0).toFixed(1)} L`
            },
            { header: 'Next Maint. Due', accessor: 'next_maintenance_date' },
            {
              header: 'Actions',
              render: (row) => (
                <div style={{ display: 'flex', gap: '6px', flexWrap: 'wrap' }}>
                  <button
                    className="btn btn-secondary btn-sm"
                    onClick={() => {
                      setSelectedEq(row);
                      setUsageModalOpen(true);
                    }}
                  >
                    ⏱️ Log Hours
                  </button>
                  <button
                    className="btn btn-secondary btn-sm"
                    onClick={() => {
                      setSelectedEq(row);
                      setMaintModalOpen(true);
                    }}
                  >
                    🔧 Servicing
                  </button>
                  {canEdit && (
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
          data={equipment}
          loading={loading}
          searchPlaceholder="Search machinery by name, type, fuel..."
        />
      )}

      {/* Eq Modal */}
      <Modal
        isOpen={modalOpen}
        onClose={() => setModalOpen(false)}
        title={selectedEq ? `Edit Equipment: ${selectedEq.name}` : 'Register Machinery Unit'}
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setModalOpen(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSaveEq}>Save Equipment</button>
          </>
        }
      >
        <form onSubmit={handleSaveEq}>
          <div className="form-group">
            <label className="form-label">Equipment Model & Name *</label>
            <input
              type="text"
              className="form-control"
              value={formName}
              onChange={(e) => setFormName(e.target.value)}
              placeholder="e.g. John Deere 5075E 4WD Tractor"
              required
            />
          </div>

          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Machinery Type</label>
              <select
                className="form-control"
                value={formType}
                onChange={(e) => setFormType(e.target.value)}
              >
                <option value="Tractor">Tractor</option>
                <option value="Harvester">Combine Harvester</option>
                <option value="Sprayer">Boom Sprayer</option>
                <option value="Planter">Seed Planter</option>
                <option value="Pump">Irrigation Pump</option>
                <option value="Generator">Generator</option>
                <option value="Truck">Transport Truck</option>
              </select>
            </div>
            <div className="form-group">
              <label className="form-label">Fuel Type</label>
              <select
                className="form-control"
                value={formFuel}
                onChange={(e) => setFormFuel(e.target.value)}
              >
                <option value="Diesel">Diesel</option>
                <option value="Petrol">Petrol</option>
                <option value="Electric">Electric / Solar</option>
                <option value="None">None / Manual</option>
              </select>
            </div>
          </div>
        </form>
      </Modal>

      {/* Maint Modal */}
      <Modal
        isOpen={maintModalOpen}
        onClose={() => setMaintModalOpen(false)}
        title={`Record Maintenance ${selectedEq?.name}`}
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setMaintModalOpen(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSaveMaint}>Save Record</button>
          </>
        }
      >
        <form onSubmit={handleSaveMaint}>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Service Date *</label>
              <input
                type="date"
                className="form-control"
                value={maintDate}
                onChange={(e) => setMaintDate(e.target.value)}
                required
              />
            </div>
            <div className="form-group">
              <label className="form-label">Cost (ZMW)</label>
              <input
                type="number"
                step="0.01"
                className="form-control"
                value={maintCost}
                onChange={(e) => setMaintCost(e.target.value)}
              />
            </div>
          </div>

          <div className="form-group">
            <label className="form-label">Servicing Details & Replaced Parts</label>
            <input
              type="text"
              className="form-control"
              value={maintDesc}
              onChange={(e) => setMaintDesc(e.target.value)}
              placeholder="e.g. Engine oil and hydraulic filter replacement"
            />
          </div>

          <div className="form-group">
            <label className="form-label">Next Service Due Date</label>
            <input
              type="date"
              className="form-control"
              value={maintNext}
              onChange={(e) => setMaintNext(e.target.value)}
            />
          </div>
        </form>
      </Modal>

      {/* Usage Modal */}
      <Modal
        isOpen={usageModalOpen}
        onClose={() => setUsageModalOpen(false)}
        title={`Log Engine Hours & Fuel ${selectedEq?.name}`}
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setUsageModalOpen(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSaveUsage}>Save Usage</button>
          </>
        }
      >
        <form onSubmit={handleSaveUsage}>
          <div className="form-group">
            <label className="form-label">Operation Date *</label>
            <input
              type="date"
              className="form-control"
              value={usageDate}
              onChange={(e) => setUsageDate(e.target.value)}
              required
            />
          </div>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Hours Operated</label>
              <input
                type="number"
                step="0.5"
                className="form-control"
                value={usageHours}
                onChange={(e) => setUsageHours(e.target.value)}
              />
            </div>
            <div className="form-group">
              <label className="form-label">Fuel Consumed (Liters)</label>
              <input
                type="number"
                step="0.5"
                className="form-control"
                value={usageFuel}
                onChange={(e) => setUsageFuel(e.target.value)}
              />
            </div>
          </div>
        </form>
      </Modal>

      <ConfirmDialog
        isOpen={!!deleteId}
        onClose={() => setDeleteId(null)}
        onConfirm={handleDelete}
        title="Confirm Equipment Deletion"
        message="Are you sure you want to delete this machine record?"
      />
    </div>
  );
};

export default EquipmentPage;
