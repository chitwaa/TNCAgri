import React, { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { PageHeader, DataTable, Modal, ConfirmDialog, LoadingSpinner, ErrorState } from '../../components/common/CommonUI.jsx';

export const FarmsPage = () => {
  const { role, addToast } = useAuth();
  const navigate = useNavigate();
  const [farms, setFarms] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const [modalOpen, setModalOpen] = useState(false);
  const [editingFarm, setEditingFarm] = useState(null);
  const [deleteId, setDeleteId] = useState(null);

  const [formName, setFormName] = useState('');
  const [formLocation, setFormLocation] = useState('');
  const [formLat, setFormLat] = useState('');
  const [formLng, setFormLng] = useState('');

  const fetchFarms = async () => {
    setLoading(true);
    setError(null);
    try {
      const data = await api.get('/farms');
      setFarms(data || []);
    } catch (err) {
      setError(err.message || 'Failed to load farms from database.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchFarms();
  }, []);

  const openCreateModal = () => {
    setEditingFarm(null);
    setFormName('');
    setFormLocation('');
    setFormLat('-0.303100');
    setFormLng('36.080000');
    setModalOpen(true);
  };

  const openEditModal = (farm) => {
    setEditingFarm(farm);
    setFormName(farm.name);
    setFormLocation(farm.location || '');
    setFormLat(farm.latitude || '');
    setFormLng(farm.longitude || '');
    setModalOpen(true);
  };

  const handleSave = async (e) => {
    e.preventDefault();
    try {
      const payload = {
        name: formName,
        location: formLocation,
        latitude: formLat ? parseFloat(formLat) : 0,
        longitude: formLng ? parseFloat(formLng) : 0
      };

      if (editingFarm) {
        await api.put(`/farms/${editingFarm.id}`, payload);
        addToast('Farm updated successfully in database!', 'success');
      } else {
        await api.post('/farms', payload);
        addToast('New farm registered successfully in database!', 'success');
      }

      setModalOpen(false);
      fetchFarms();
    } catch (err) {
      addToast(err.message || 'Failed to save farm.', 'error');
    }
  };

  const handleDelete = async () => {
    try {
      await api.delete(`/farms/${deleteId}`);
      addToast('Farm deleted successfully.', 'success');
      setDeleteId(null);
      fetchFarms();
    } catch (err) {
      addToast(err.message || 'Failed to delete farm.', 'error');
    }
  };

  const canEdit = ['admin', 'farm_owner', 'manager'].includes(role);

  return (
    <div>
      <PageHeader
        title="Farms"
        subtitle="Agricultural estates, field boundaries and registered locations"
        actions={
          canEdit && (
            <button className="btn btn-primary" onClick={openCreateModal}>
              Register New Farm
            </button>
          )
        }
      />

      {error ? (
        <ErrorState message={error} onRetry={fetchFarms} />
      ) : (
        <DataTable
          columns={[
            { header: 'ID', accessor: 'id', style: { width: '60px' } },
            {
              header: 'Farm Name',
              render: (row) => (
                <div>
                  <strong>{row.name}</strong>
                  {row.owner_name && (
                    <div style={{ fontSize: '11.5px', color: 'var(--text-sub)' }}>Owner: {row.owner_name}</div>
                  )}
                </div>
              )
            },
            { header: 'Location', accessor: 'location' },
            {
              header: 'Plots & Acreage',
              render: (row) => (
                <span>
                  <strong>{row.fields_count || 0} fields</strong> ({parseFloat(row.total_hectares || 0).toFixed(1)} ha)
                </span>
              )
            },
            {
              header: 'Coordinates',
              render: (row) => (
                <span style={{ fontFamily: 'monospace', fontSize: '12px', color: 'var(--text-sub)' }}>
                  {row.latitude && row.longitude ? `${parseFloat(row.latitude).toFixed(4)}, ${parseFloat(row.longitude).toFixed(4)}` : 'N/A'}
                </span>
              )
            },
            {
              header: 'Actions',
              render: (row) => (
                <div style={{ display: 'flex', gap: '6px' }}>
                  <button className="btn btn-secondary btn-sm" onClick={() => navigate('/fields')}>
                    View Plots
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
          data={farms}
          loading={loading}
          searchPlaceholder="Search farms by name or location..."
        />
      )}

      {/* Farm Create/Edit Modal */}
      <Modal
        isOpen={modalOpen}
        onClose={() => setModalOpen(false)}
        title={editingFarm ? `Edit Farm: ${editingFarm.name}` : 'Register New Farm'}
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setModalOpen(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSave}>
              {editingFarm ? 'Save Changes' : 'Create Farm'}
            </button>
          </>
        }
      >
        <form onSubmit={handleSave}>
          <div className="form-group">
            <label className="form-label">Farm Name *</label>
            <input
              type="text"
              className="form-control"
              value={formName}
              onChange={(e) => setFormName(e.target.value)}
              placeholder="e.g. Green Valley Agro Estate"
              required
            />
          </div>

          <div className="form-group">
            <label className="form-label">Location / Region</label>
            <input
              type="text"
              className="form-control"
              value={formLocation}
              onChange={(e) => setFormLocation(e.target.value)}
              placeholder="e.g. Highlands Sector 4"
            />
          </div>

          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Latitude</label>
              <input
                type="number"
                step="any"
                className="form-control"
                value={formLat}
                onChange={(e) => setFormLat(e.target.value)}
                placeholder="-0.3031"
              />
            </div>
            <div className="form-group">
              <label className="form-label">Longitude</label>
              <input
                type="number"
                step="any"
                className="form-control"
                value={formLng}
                onChange={(e) => setFormLng(e.target.value)}
                placeholder="36.0800"
              />
            </div>
          </div>
        </form>
      </Modal>

      {/* Delete Confirmation Dialog */}
      <ConfirmDialog
        isOpen={!!deleteId}
        onClose={() => setDeleteId(null)}
        onConfirm={handleDelete}
        title="Confirm Farm Deletion"
        message="Are you sure you want to delete this farm? All associated fields, crops, and historical logs will be removed."
      />
    </div>
  );
};

export default FarmsPage;
