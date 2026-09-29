import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { PageHeader, DataTable, Modal, ConfirmDialog, LoadingSpinner, ErrorState, StatusBadge } from '../../components/common/CommonUI.jsx';

export const LivestockPage = () => {
  const { role, activeFarm, addToast } = useAuth();
  const [animals, setAnimals] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const [modalOpen, setModalOpen] = useState(false);
  const [vaccineModalOpen, setVaccineModalOpen] = useState(false);
  const [weightModalOpen, setWeightModalOpen] = useState(false);
  const [selectedAnimal, setSelectedAnimal] = useState(null);
  const [deleteId, setDeleteId] = useState(null);

  // Animal form
  const [formTag, setFormTag] = useState('');
  const [formSpecies, setFormSpecies] = useState('Cattle');
  const [formBreed, setFormBreed] = useState('');
  const [formDob, setFormDob] = useState('');
  const [formSex, setFormSex] = useState('female');
  const [formStatus, setFormStatus] = useState('alive');

  // Vaccination form
  const [vacName, setVacName] = useState('Foot and Mouth Disease (FMD)');
  const [vacDate, setVacDate] = useState(new Date().toISOString().split('T')[0]);
  const [vacNextDue, setVacNextDue] = useState('');

  // Weight form
  const [wtDate, setWtDate] = useState(new Date().toISOString().split('T')[0]);
  const [wtKg, setWtKg] = useState('500');

  const fetchAnimals = async () => {
    if (!activeFarm?.id) return;
    setLoading(true);
    setError(null);
    try {
      const data = await api.get('/animals', { farm_id: activeFarm.id });
      setAnimals(data || []);
    } catch (err) {
      setError(err.message || 'Failed to load livestock records.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchAnimals();
  }, [activeFarm?.id]);

  const openCreateModal = () => {
    setSelectedAnimal(null);
    setFormTag(`TAG-${Math.floor(100 + Math.random() * 900)}`);
    setFormSpecies('Cattle');
    setFormBreed('Holstein Friesian');
    setFormDob('2024-01-01');
    setFormSex('female');
    setFormStatus('alive');
    setModalOpen(true);
  };

  const openEditModal = (animal) => {
    setSelectedAnimal(animal);
    setFormTag(animal.tag_number);
    setFormSpecies(animal.species);
    setFormBreed(animal.breed || '');
    setFormDob(animal.dob || '');
    setFormSex(animal.sex || 'female');
    setFormStatus(animal.status || 'alive');
    setModalOpen(true);
  };

  const handleSaveAnimal = async (e) => {
    e.preventDefault();
    try {
      const payload = {
        farm_id: activeFarm.id,
        tag_number: formTag,
        species: formSpecies,
        breed: formBreed,
        dob: formDob,
        sex: formSex,
        status: formStatus
      };

      if (selectedAnimal) {
        await api.put(`/animals/${selectedAnimal.id}`, payload);
        addToast('Animal record updated!', 'success');
      } else {
        await api.post('/animals', payload);
        addToast('Animal registered in herd database!', 'success');
      }

      setModalOpen(false);
      fetchAnimals();
    } catch (err) {
      addToast(err.message || 'Failed to save animal.', 'error');
    }
  };

  const handleSaveVaccine = async (e) => {
    e.preventDefault();
    if (!selectedAnimal) return;
    try {
      await api.post(`/animals/${selectedAnimal.id}/vaccinations`, {
        vaccine_name: vacName,
        date: vacDate,
        next_due_date: vacNextDue
      });
      addToast(`Vaccination logged for [${selectedAnimal.tag_number}]!`, 'success');
      setVaccineModalOpen(false);
    } catch (err) {
      addToast(err.message || 'Failed to record vaccination.', 'error');
    }
  };

  const handleSaveWeight = async (e) => {
    e.preventDefault();
    if (!selectedAnimal) return;
    try {
      await api.post(`/animals/${selectedAnimal.id}/weights`, {
        date: wtDate,
        weight_kg: parseFloat(wtKg)
      });
      addToast(`Weight logged for [${selectedAnimal.tag_number}]!`, 'success');
      setWeightModalOpen(false);
      fetchAnimals();
    } catch (err) {
      addToast(err.message || 'Failed to record weight.', 'error');
    }
  };

  const handleDelete = async () => {
    try {
      await api.delete(`/animals/${deleteId}`);
      addToast('Animal record deleted.', 'success');
      setDeleteId(null);
      fetchAnimals();
    } catch (err) {
      addToast(err.message || 'Failed to delete animal.', 'error');
    }
  };

  const canEdit = ['admin', 'farm_owner', 'manager'].includes(role);

  return (
    <div>
      <PageHeader
        title="Livestock"
        subtitle={`${activeFarm?.name ? activeFarm.name + '  |  ' : ''}Tagged animals, vaccinations, weight records and breeding`}
        actions={
          canEdit && activeFarm && (
            <button className="btn btn-primary" onClick={openCreateModal}>
              Register Animal
            </button>
          )
        }
      />

      {error ? (
        <ErrorState message={error} onRetry={fetchAnimals} />
      ) : (
        <>
          {animals.length > 0 && (
            <div className="kpi-grid" style={{ marginBottom: '20px' }}>
              {[
                ['Total Animals', animals.length, '🐄', 'green'],
                ['Alive', animals.filter(a => a.status === 'alive').length, '✅', 'green'],
                ['Sold', animals.filter(a => a.status === 'sold').length, '💰', 'blue'],
                ['Deceased', animals.filter(a => a.status === 'dead').length, '📉', animals.filter(a => a.status === 'dead').length > 0 ? 'red' : 'green'],
              ].map(([label, val, icon, tone]) => (
                <div key={label} className="kpi-card">
                  <div className="kpi-card-head"><span className="kpi-label">{label}</span><div className={`kpi-icon ${tone}`}>{icon}</div></div>
                  <div className="kpi-value">{val}</div>
                </div>
              ))}
            </div>
          )}
          <DataTable
          columns={[
            { header: 'Tag #', render: (row) => <strong>{row.tag_number}</strong> },
            { header: 'Species', accessor: 'species' },
            { header: 'Breed', accessor: 'breed' },
            { header: 'Sex', render: (row) => <span style={{ textTransform: 'capitalize' }}>{row.sex}</span> },
            {
              header: 'Status',
              render: (row) => <StatusBadge status={row.status} />
            },
            {
              header: 'Latest Weight',
              render: (row) => row.latest_weight_kg ? `${parseFloat(row.latest_weight_kg).toFixed(1)} kg` : 'N/A'
            },
            {
              header: 'Actions',
              render: (row) => (
                <div style={{ display: 'flex', gap: '6px', flexWrap: 'wrap' }}>
                  <button
                    className="btn btn-secondary btn-sm"
                    onClick={() => {
                      setSelectedAnimal(row);
                      setVaccineModalOpen(true);
                    }}
                  >
                    💉 Vaccine
                  </button>
                  <button
                    className="btn btn-secondary btn-sm"
                    onClick={() => {
                      setSelectedAnimal(row);
                      setWeightModalOpen(true);
                    }}
                  >
                    ⚖️ Weight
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
          data={animals}
          loading={loading}
          searchPlaceholder="Search livestock by tag, species, breed..."
        />
        </>
      )}

      {/* Animal Modal */}
      <Modal
        isOpen={modalOpen}
        onClose={() => setModalOpen(false)}
        title={selectedAnimal ? `Edit Animal: [${selectedAnimal.tag_number}]` : 'Register Tagged Animal'}
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setModalOpen(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSaveAnimal}>Save Record</button>
          </>
        }
      >
        <form onSubmit={handleSaveAnimal}>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Ear Tag Number *</label>
              <input
                type="text"
                className="form-control"
                value={formTag}
                onChange={(e) => setFormTag(e.target.value)}
                placeholder="COW-001"
                required
              />
            </div>
            <div className="form-group">
              <label className="form-label">Species *</label>
              <select
                className="form-control"
                value={formSpecies}
                onChange={(e) => setFormSpecies(e.target.value)}
              >
                <option value="Cattle">Cattle</option>
                <option value="Goat">Goat</option>
                <option value="Sheep">Sheep</option>
                <option value="Pig">Pig</option>
                <option value="Poultry">Poultry</option>
              </select>
            </div>
          </div>

          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Breed</label>
              <input
                type="text"
                className="form-control"
                value={formBreed}
                onChange={(e) => setFormBreed(e.target.value)}
                placeholder="Holstein Friesian"
              />
            </div>
            <div className="form-group">
              <label className="form-label">Sex</label>
              <select
                className="form-control"
                value={formSex}
                onChange={(e) => setFormSex(e.target.value)}
              >
                <option value="female">Female</option>
                <option value="male">Male</option>
              </select>
            </div>
          </div>

          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Date of Birth</label>
              <input
                type="date"
                className="form-control"
                value={formDob}
                onChange={(e) => setFormDob(e.target.value)}
              />
            </div>
            <div className="form-group">
              <label className="form-label">Status</label>
              <select
                className="form-control"
                value={formStatus}
                onChange={(e) => setFormStatus(e.target.value)}
              >
                <option value="alive">Alive</option>
                <option value="sold">Sold</option>
                <option value="dead">Dead / Culled</option>
              </select>
            </div>
          </div>
        </form>
      </Modal>

      {/* Vaccine Modal */}
      <Modal
        isOpen={vaccineModalOpen}
        onClose={() => setVaccineModalOpen(false)}
        title={`Log Vaccination [${selectedAnimal?.tag_number}]`}
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setVaccineModalOpen(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSaveVaccine}>Save Vaccine</button>
          </>
        }
      >
        <form onSubmit={handleSaveVaccine}>
          <div className="form-group">
            <label className="form-label">Vaccine Protocol Name *</label>
            <input
              type="text"
              className="form-control"
              value={vacName}
              onChange={(e) => setVacName(e.target.value)}
              placeholder="e.g. Foot and Mouth Disease (FMD)"
              required
            />
          </div>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Administered Date *</label>
              <input
                type="date"
                className="form-control"
                value={vacDate}
                onChange={(e) => setVacDate(e.target.value)}
                required
              />
            </div>
            <div className="form-group">
              <label className="form-label">Next Booster Due Date</label>
              <input
                type="date"
                className="form-control"
                value={vacNextDue}
                onChange={(e) => setVacNextDue(e.target.value)}
              />
            </div>
          </div>
        </form>
      </Modal>

      {/* Weight Modal */}
      <Modal
        isOpen={weightModalOpen}
        onClose={() => setWeightModalOpen(false)}
        title={`Log Weight [${selectedAnimal?.tag_number}]`}
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setWeightModalOpen(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSaveWeight}>Save Weight</button>
          </>
        }
      >
        <form onSubmit={handleSaveWeight}>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Date *</label>
              <input
                type="date"
                className="form-control"
                value={wtDate}
                onChange={(e) => setWtDate(e.target.value)}
                required
              />
            </div>
            <div className="form-group">
              <label className="form-label">Measured Weight (kg) *</label>
              <input
                type="number"
                step="0.5"
                className="form-control"
                value={wtKg}
                onChange={(e) => setWtKg(e.target.value)}
                required
              />
            </div>
          </div>
        </form>
      </Modal>

      <ConfirmDialog
        isOpen={!!deleteId}
        onClose={() => setDeleteId(null)}
        onConfirm={handleDelete}
        title="Confirm Animal Deletion"
        message="Are you sure you want to delete this animal record?"
      />
    </div>
  );
};

export default LivestockPage;
