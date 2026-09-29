import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { PageHeader, DataTable, Modal, LoadingSpinner, ErrorState, StatusBadge } from '../../components/common/CommonUI.jsx';

export const IrrigationPage = () => {
  const { role, activeFarm, addToast } = useAuth();
  const [systems, setSystems] = useState([]);
  const [fields, setFields] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const [modalOpen, setModalOpen] = useState(false);
  const [scheduleModalOpen, setScheduleModalOpen] = useState(false);
  const [selectedSystem, setSelectedSystem] = useState(null);

  // System form
  const [formFieldId, setFormFieldId] = useState('');
  const [formType, setFormType] = useState('drip');
  const [formSource, setFormSource] = useState('Borehole');
  const [formStatus, setFormStatus] = useState('active');

  // Schedule form
  const [formDate, setFormDate] = useState(new Date().toISOString().split('T')[0]);
  const [formDuration, setFormDuration] = useState('120');
  const [formWater, setFormWater] = useState('15000');
  const [formCost, setFormCost] = useState('35.00');

  const fetchSystemsAndFields = async () => {
    if (!activeFarm?.id) return;
    setLoading(true);
    setError(null);
    try {
      const [sysData, fldData] = await Promise.all([
        api.get('/irrigation-systems', { farm_id: activeFarm.id }),
        api.get(`/farms/${activeFarm.id}/fields`)
      ]);
      setSystems(sysData || []);
      setFields(fldData || []);
      if (fldData && fldData.length > 0) setFormFieldId(fldData[0].id);
    } catch (err) {
      setError(err.message || 'Failed to load irrigation systems.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    fetchSystemsAndFields();
  }, [activeFarm?.id]);

  const handleSaveSystem = async (e) => {
    e.preventDefault();
    try {
      await api.post('/irrigation-systems', {
        field_id: parseInt(formFieldId),
        type: formType,
        water_source: formSource,
        status: formStatus
      });
      addToast('Irrigation system registered!', 'success');
      setModalOpen(false);
      fetchSystemsAndFields();
    } catch (err) {
      addToast(err.message || 'Failed to save system.', 'error');
    }
  };

  const handleSaveSchedule = async (e) => {
    e.preventDefault();
    if (!selectedSystem) return;
    try {
      await api.post(`/irrigation-systems/${selectedSystem.id}/schedules`, {
        scheduled_date: formDate,
        duration_minutes: parseInt(formDuration),
        water_used_liters: parseFloat(formWater),
        cost: parseFloat(formCost)
      });
      addToast('Irrigation schedule recorded!', 'success');
      setScheduleModalOpen(false);
      fetchSystemsAndFields();
    } catch (err) {
      addToast(err.message || 'Failed to log schedule.', 'error');
    }
  };

  const canEdit = ['admin', 'farm_owner', 'manager', 'agronomist'].includes(role);

  return (
    <div>
      <PageHeader
        title="Irrigation"
        subtitle={`${activeFarm?.name ? activeFarm.name + '  |  ' : ''}Drip lines, sprinklers, water delivery and pumping costs`}
        actions={
          canEdit && fields.length > 0 && (
            <button className="btn btn-primary" onClick={() => setModalOpen(true)}>
              Register System
            </button>
          )
        }
      />

      {error ? (
        <ErrorState message={error} onRetry={fetchSystemsAndFields} />
      ) : (
        <DataTable
          columns={[
            { header: 'ID', accessor: 'id', style: { width: '50px' } },
            {
              header: 'System Type',
              render: (row) => <strong>{row.type?.toUpperCase()}</strong>
            },
            { header: 'Target Field', accessor: 'field_name' },
            { header: 'Water Source', accessor: 'water_source' },
            {
              header: 'Status',
              render: (row) => <StatusBadge status={row.status} />
            },
            {
              header: 'Total Water Delivered',
              render: (row) => `${Number(row.total_water_used_liters || 0).toLocaleString()} L`
            },
            {
              header: 'Schedules Run',
              render: (row) => `${row.schedules_count || 0} runs`
            },
            {
              header: 'Actions',
              render: (row) => (
                canEdit && (
                  <button
                    className="btn btn-secondary btn-sm"
                    onClick={() => {
                      setSelectedSystem(row);
                      setScheduleModalOpen(true);
                    }}
                  >
                    + Log Irrigation Run
                  </button>
                )
              )
            }
          ]}
          data={systems}
          loading={loading}
          searchPlaceholder="Search irrigation systems..."
        />
      )}

      {/* Create System Modal */}
      <Modal
        isOpen={modalOpen}
        onClose={() => setModalOpen(false)}
        title="Register Irrigation Infrastructure"
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setModalOpen(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSaveSystem}>Register System</button>
          </>
        }
      >
        <form onSubmit={handleSaveSystem}>
          <div className="form-group">
            <label className="form-label">Target Field *</label>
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
              <label className="form-label">System Type</label>
              <select
                className="form-control"
                value={formType}
                onChange={(e) => setFormType(e.target.value)}
              >
                <option value="drip">Drip Irrigation</option>
                <option value="sprinkler">Sprinkler Network</option>
                <option value="flood">Flood Furrow</option>
                <option value="other">Center Pivot / Other</option>
              </select>
            </div>
            <div className="form-group">
              <label className="form-label">Water Source</label>
              <input
                type="text"
                className="form-control"
                value={formSource}
                onChange={(e) => setFormSource(e.target.value)}
                placeholder="e.g. Borehole Deep Well #1"
              />
            </div>
          </div>
        </form>
      </Modal>

      {/* Log Schedule Modal */}
      <Modal
        isOpen={scheduleModalOpen}
        onClose={() => setScheduleModalOpen(false)}
        title={`Log Irrigation Run System #${selectedSystem?.id}`}
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setScheduleModalOpen(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSaveSchedule}>Save Record</button>
          </>
        }
      >
        <form onSubmit={handleSaveSchedule}>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Scheduled Date *</label>
              <input
                type="date"
                className="form-control"
                value={formDate}
                onChange={(e) => setFormDate(e.target.value)}
                required
              />
            </div>
            <div className="form-group">
              <label className="form-label">Duration (Minutes)</label>
              <input
                type="number"
                className="form-control"
                value={formDuration}
                onChange={(e) => setFormDuration(e.target.value)}
              />
            </div>
          </div>

          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Water Volume (Liters)</label>
              <input
                type="number"
                className="form-control"
                value={formWater}
                onChange={(e) => setFormWater(e.target.value)}
              />
            </div>
            <div className="form-group">
              <label className="form-label">Pumping Cost (ZMW)</label>
              <input
                type="number"
                step="0.01"
                className="form-control"
                value={formCost}
                onChange={(e) => setFormCost(e.target.value)}
              />
            </div>
          </div>
        </form>
      </Modal>
    </div>
  );
};

export default IrrigationPage;
