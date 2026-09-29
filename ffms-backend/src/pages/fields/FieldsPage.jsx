import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { PageHeader, DataTable, Modal, ConfirmDialog, LoadingSpinner, ErrorState } from '../../components/common/CommonUI.jsx';

export const FieldsPage = () => {
  const { role, activeFarm, addToast } = useAuth();
  const [fields, setFields] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const [modalOpen, setModalOpen] = useState(false);
  const [editingField, setEditingField] = useState(null);
  const [deleteId, setDeleteId] = useState(null);

  const [formName, setFormName] = useState('');
  const [formSize, setFormSize] = useState('');
  const [formSoil, setFormSoil] = useState('Loamy');

  const fetchFields = async () => {
    if (!activeFarm?.id) {
      setLoading(false);
      return;
    }
    setLoading(true);
    setError(null);
    try {
      const data = await api.get(`/farms/${activeFarm.id}/fields`);
      setFields(data || []);
    } catch (err) {
      setError(err.message || 'Failed to load fields from database.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchFields();
  }, [activeFarm?.id]);

  const openCreateModal = () => {
    setEditingField(null);
    setFormName('');
    setFormSize('10.0');
    setFormSoil('Loamy');
    setModalOpen(true);
  };

  const openEditModal = (field) => {
    setEditingField(field);
    setFormName(field.name);
    setFormSize(field.size_hectares);
    setFormSoil(field.soil_type || 'Loamy');
    setModalOpen(true);
  };

  const handleSave = async (e) => {
    e.preventDefault();
    try {
      const payload = {
        name: formName,
        size_hectares: parseFloat(formSize),
        soil_type: formSoil
      };

      if (editingField) {
        await api.put(`/fields/${editingField.id}`, payload);
        addToast('Field updated successfully!', 'success');
      } else {
        await api.post(`/farms/${activeFarm.id}/fields`, payload);
        addToast('New field created successfully in database!', 'success');
      }

      setModalOpen(false);
      fetchFields();
    } catch (err) {
      addToast(err.message || 'Failed to save field.', 'error');
    }
  };

  const handleDelete = async () => {
    try {
      await api.delete(`/fields/${deleteId}`);
      addToast('Field deleted successfully.', 'success');
      setDeleteId(null);
      fetchFields();
    } catch (err) {
      addToast(err.message || 'Failed to delete field.', 'error');
    }
  };

  const canEdit = ['admin', 'farm_owner', 'manager'].includes(role);

  return (
    <div>
      <PageHeader
        title="Fields"
        subtitle={`${activeFarm?.name ? activeFarm.name + '  |  ' : ''}Parcel boundaries, soil classifications and planting acreage`}
        actions={
          canEdit && activeFarm && (
            <button className="btn btn-primary" onClick={openCreateModal}>
              Add Field Plot
            </button>
          )
        }
      />

      {error ? (
        <ErrorState message={error} onRetry={fetchFields} />
      ) : (
        <DataTable
          columns={[
            { header: 'ID', accessor: 'id', style: { width: '60px' } },
            {
              header: 'Field Name',
              render: (row) => <strong>{row.name}</strong>
            },
            {
              header: 'Acreage',
              render: (row) => (
                <span style={{ fontWeight: 600, color: 'var(--accent)' }}>
                  {parseFloat(row.size_hectares).toFixed(2)} ha
                </span>
              )
            },
            {
              header: 'Soil Type',
              render: (row) => (
                <span style={{ fontSize: '11.5px', fontWeight: 600, padding: '2px 8px', borderRadius: '999px', background: 'var(--surface2)', border: '1px solid var(--border)', color: 'var(--text-sub)' }}>
                  {row.soil_type || 'Loamy'}
                </span>
              )
            },
            {
              header: 'Active Crops',
              render: (row) => `${row.active_crops_count || 0} active`
            },
            {
              header: 'Actions',
              render: (row) => (
                <div style={{ display: 'flex', gap: '6px' }}>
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
          data={fields}
          loading={loading}
          searchPlaceholder="Search fields by name or soil type..."
        />
      )}

      {/* Field Create/Edit Modal */}
      <Modal
        isOpen={modalOpen}
        onClose={() => setModalOpen(false)}
        title={editingField ? `Edit Field: ${editingField.name}` : `Add New Field Plot (${activeFarm?.name})`}
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setModalOpen(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSave}>
              {editingField ? 'Save Changes' : 'Create Field'}
            </button>
          </>
        }
      >
        <form onSubmit={handleSave}>
          <div className="form-group">
            <label className="form-label">Field / Plot Name *</label>
            <input
              type="text"
              className="form-control"
              value={formName}
              onChange={(e) => setFormName(e.target.value)}
              placeholder="e.g. North Maize Plot A"
              required
            />
          </div>

          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Size in Hectares *</label>
              <input
                type="number"
                step="0.1"
                min="0.1"
                className="form-control"
                value={formSize}
                onChange={(e) => setFormSize(e.target.value)}
                placeholder="14.5"
                required
              />
            </div>
            <div className="form-group">
              <label className="form-label">Soil Classification</label>
              <select
                className="form-control"
                value={formSoil}
                onChange={(e) => setFormSoil(e.target.value)}
              >
                <option value="Loamy">Loamy</option>
                <option value="Clay Loam">Clay Loam</option>
                <option value="Sandy Loam">Sandy Loam</option>
                <option value="Silt Loam">Silt Loam</option>
                <option value="Black Cotton">Black Cotton</option>
              </select>
            </div>
          </div>
        </form>
      </Modal>

      <ConfirmDialog
        isOpen={!!deleteId}
        onClose={() => setDeleteId(null)}
        onConfirm={handleDelete}
        title="Confirm Field Deletion"
        message="Are you sure you want to delete this field plot? All associated crops on this field will be affected."
      />
    </div>
  );
};

export default FieldsPage;
