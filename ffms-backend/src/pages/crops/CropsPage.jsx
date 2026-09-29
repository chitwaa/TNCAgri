import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { useNavigate } from 'react-router-dom';
import { PageHeader, DataTable, Modal, ConfirmDialog, LoadingSpinner, ErrorState, StatusBadge } from '../../components/common/CommonUI.jsx';

export const CropsPage = () => {
  const { role, activeFarm, addToast } = useAuth();
  const navigate = useNavigate();
  const [crops, setCrops] = useState([]);
  const [fields, setFields] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const [modalOpen, setModalOpen] = useState(false);
  const [activityModalOpen, setActivityModalOpen] = useState(false);
  const [selectedCrop, setSelectedCrop] = useState(null);
  const [deleteId, setDeleteId] = useState(null);

  // Form states
  const [formFieldId, setFormFieldId] = useState('');
  const [formCropName, setFormCropName] = useState('');
  const [formVariety, setFormVariety] = useState('');
  const [formPlantingDate, setFormPlantingDate] = useState('');
  const [formDensity, setFormDensity] = useState('');
  const [formExpectedHarvest, setFormExpectedHarvest] = useState('');
  const [formStatus, setFormStatus] = useState('growing');

  // Activity states
  const [actType, setActType] = useState('fertilizer');
  const [actDate, setActDate] = useState(new Date().toISOString().split('T')[0]);
  const [actNotes, setActNotes] = useState('');

  const fetchCropsAndFields = async () => {
    if (!activeFarm?.id) {
      setLoading(false);
      return;
    }
    setLoading(true);
    setError(null);
    try {
      const [cropsData, fieldsData] = await Promise.all([
        api.get('/crops', { farm_id: activeFarm.id }),
        api.get(`/farms/${activeFarm.id}/fields`)
      ]);
      setCrops(cropsData || []);
      setFields(fieldsData || []);
      if (fieldsData && fieldsData.length > 0) {
        setFormFieldId(fieldsData[0].id);
      }
    } catch (err) {
      setError(err.message || 'Failed to load crops data.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchCropsAndFields();
  }, [activeFarm?.id]);

  const openCreateModal = () => {
    setSelectedCrop(null);
    setFormCropName('');
    setFormVariety('');
    setFormPlantingDate(new Date().toISOString().split('T')[0]);
    setFormDensity('50,000 plants/ha');
    setFormExpectedHarvest('');
    setFormStatus('growing');
    if (fields.length > 0) setFormFieldId(fields[0].id);
    setModalOpen(true);
  };

  const openEditModal = (crop) => {
    setSelectedCrop(crop);
    setFormFieldId(crop.field_id);
    setFormCropName(crop.crop_name);
    setFormVariety(crop.variety || '');
    setFormPlantingDate(crop.planting_date || '');
    setFormDensity(crop.planting_density || '');
    setFormExpectedHarvest(crop.expected_harvest_date || '');
    setFormStatus(crop.status || 'growing');
    setModalOpen(true);
  };

  const openActivityModal = (crop) => {
    setSelectedCrop(crop);
    setActType('fertilizer');
    setActDate(new Date().toISOString().split('T')[0]);
    setActNotes('');
    setActivityModalOpen(true);
  };

  const handleSaveCrop = async (e) => {
    e.preventDefault();
    try {
      const payload = {
        field_id: parseInt(formFieldId),
        crop_name: formCropName,
        variety: formVariety,
        planting_date: formPlantingDate,
        planting_density: formDensity,
        expected_harvest_date: formExpectedHarvest,
        status: formStatus
      };

      if (selectedCrop) {
        await api.put(`/crops/${selectedCrop.id}`, payload);
        addToast('Crop record updated successfully!', 'success');
      } else {
        await api.post('/crops', payload);
        addToast('New crop registered in database!', 'success');
      }

      setModalOpen(false);
      fetchCropsAndFields();
    } catch (err) {
      addToast(err.message || 'Failed to save crop record.', 'error');
    }
  };

  const handleSaveActivity = async (e) => {
    e.preventDefault();
    if (!selectedCrop) return;
    try {
      await api.post(`/crops/${selectedCrop.id}/activities`, {
        type: actType,
        date: actDate,
        notes: actNotes
      });
      addToast(`Activity logged for ${selectedCrop.crop_name}!`, 'success');
      setActivityModalOpen(false);
    } catch (err) {
      addToast(err.message || 'Failed to log activity.', 'error');
    }
  };

  const handleDelete = async () => {
    try {
      await api.delete(`/crops/${deleteId}`);
      addToast('Crop deleted successfully.', 'success');
      setDeleteId(null);
      fetchCropsAndFields();
    } catch (err) {
      addToast(err.message || 'Failed to delete crop.', 'error');
    }
  };

  const canEdit = ['admin', 'farm_owner', 'manager', 'agronomist'].includes(role);

  return (
    <div>
      <PageHeader
        title="Crops"
        subtitle={`${activeFarm?.name ? activeFarm.name + '  |  ' : ''}Planting schedules, agronomic interventions and harvest outcomes`}
        actions={
          canEdit && fields.length > 0 && (
            <button className="btn btn-primary" onClick={openCreateModal}>
              Plant New Crop
            </button>
          )
        }
      />

      {error ? (
        <ErrorState message={error} onRetry={fetchCropsAndFields} />
      ) : (
        <DataTable
          columns={[
            { header: 'ID', accessor: 'id', style: { width: '50px' } },
            {
              header: 'Crop & Variety',
              render: (row) => (
                <div>
                  <strong>{row.crop_name}</strong>
                  {row.variety && (
                    <div style={{ fontSize: '11.5px', color: 'var(--text-sub)' }}>Var: {row.variety}</div>
                  )}
                </div>
              )
            },
            { header: 'Field Plot', accessor: 'field_name' },
            {
              header: 'Status',
              render: (row) => <StatusBadge status={row.status} />
            },
            { header: 'Planting Date', accessor: 'planting_date' },
            { header: 'Expected Harvest', accessor: 'expected_harvest_date' },
            {
              header: 'Yield (kg)',
              render: (row) => row.yield_kg ? `${parseFloat(row.yield_kg).toLocaleString()} kg` : 'N/A'
            },
            {
              header: 'Actions',
              render: (row) => (
                <div style={{ display: 'flex', gap: '6px', flexWrap: 'wrap' }}>
                  <button className="btn btn-secondary btn-sm" onClick={() => openActivityModal(row)}>
                    + Activity
                  </button>
                  <button className="btn btn-secondary btn-sm" onClick={() => navigate('/predictions')}>
                    Forecast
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
          data={crops}
          loading={loading}
          searchPlaceholder="Search crops by name, variety, or field..."
        />
      )}

      {/* Crop Create/Edit Modal */}
      <Modal
        isOpen={modalOpen}
        onClose={() => setModalOpen(false)}
        title={selectedCrop ? `Edit Crop: ${selectedCrop.crop_name}` : 'Register New Crop Planting'}
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setModalOpen(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSaveCrop}>
              {selectedCrop ? 'Save Changes' : 'Plant Crop'}
            </button>
          </>
        }
      >
        <form onSubmit={handleSaveCrop}>
          <div className="form-group">
            <label className="form-label">Field / Plot *</label>
            <select
              className="form-control"
              value={formFieldId}
              onChange={(e) => setFormFieldId(e.target.value)}
              required
            >
              {fields.map(f => (
                <option key={f.id} value={f.id}>{f.name} ({f.size_hectares} ha)</option>
              ))}
            </select>
          </div>

          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Crop Name *</label>
              <input
                type="text"
                className="form-control"
                value={formCropName}
                onChange={(e) => setFormCropName(e.target.value)}
                placeholder="e.g. Hybrid Yellow Corn"
                required
              />
            </div>
            <div className="form-group">
              <label className="form-label">Variety / Seed Spec</label>
              <input
                type="text"
                className="form-control"
                value={formVariety}
                onChange={(e) => setFormVariety(e.target.value)}
                placeholder="e.g. Pioneer 30G19"
              />
            </div>
          </div>

          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Planting Date</label>
              <input
                type="date"
                className="form-control"
                value={formPlantingDate}
                onChange={(e) => setFormPlantingDate(e.target.value)}
              />
            </div>
            <div className="form-group">
              <label className="form-label">Planting Density</label>
              <input
                type="text"
                className="form-control"
                value={formDensity}
                onChange={(e) => setFormDensity(e.target.value)}
                placeholder="55,000 plants/ha"
              />
            </div>
          </div>

          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Expected Harvest Date</label>
              <input
                type="date"
                className="form-control"
                value={formExpectedHarvest}
                onChange={(e) => setFormExpectedHarvest(e.target.value)}
              />
            </div>
            <div className="form-group">
              <label className="form-label">Lifecycle Status</label>
              <select
                className="form-control"
                value={formStatus}
                onChange={(e) => setFormStatus(e.target.value)}
              >
                <option value="planned">Planned</option>
                <option value="growing">Growing</option>
                <option value="harvested">Harvested</option>
                <option value="failed">Failed</option>
              </select>
            </div>
          </div>
        </form>
      </Modal>

      {/* Activity Logger Modal */}
      <Modal
        isOpen={activityModalOpen}
        onClose={() => setActivityModalOpen(false)}
        title={`Log Crop Activity ${selectedCrop?.crop_name}`}
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setActivityModalOpen(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSaveActivity}>Record Activity</button>
          </>
        }
      >
        <form onSubmit={handleSaveActivity}>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Activity Type *</label>
              <select
                className="form-control"
                value={actType}
                onChange={(e) => setActType(e.target.value)}
              >
                <option value="fertilizer">Fertilizer Application</option>
                <option value="spray">Pesticide / Fungicide Spray</option>
                <option value="weeding">Weeding & Cultivation</option>
                <option value="other">Other Field Operation</option>
              </select>
            </div>
            <div className="form-group">
              <label className="form-label">Date *</label>
              <input
                type="date"
                className="form-control"
                value={actDate}
                onChange={(e) => setActDate(e.target.value)}
                required
              />
            </div>
          </div>

          <div className="form-group">
            <label className="form-label">Agronomic Notes & Formulation Details</label>
            <textarea
              className="form-control"
              rows="3"
              value={actNotes}
              onChange={(e) => setActNotes(e.target.value)}
              placeholder="e.g. Applied basal NPK 17:17:17 at 150 kg/ha via tractor spreader"
            ></textarea>
          </div>
        </form>
      </Modal>

      <ConfirmDialog
        isOpen={!!deleteId}
        onClose={() => setDeleteId(null)}
        onConfirm={handleDelete}
        title="Confirm Crop Deletion"
        message="Are you sure you want to delete this crop record? All associated activities and logs will be removed."
      />
    </div>
  );
};

export default CropsPage;
