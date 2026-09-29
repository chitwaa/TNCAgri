import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { PageHeader, DataTable, Modal, LoadingSpinner, ErrorState, StatusBadge } from '../../components/common/CommonUI.jsx';

export const PestDiseasePage = () => {
  const { role, activeFarm, addToast } = useAuth();
  const [reports, setReports] = useState([]);
  const [fields, setFields] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [modalOpen, setModalOpen] = useState(false);
  const [formType, setFormType] = useState('pest');
  const [formName, setFormName] = useState('');
  const [formSeverity, setFormSeverity] = useState('medium');
  const [formDate, setFormDate] = useState(new Date().toISOString().split('T')[0]);
  const [formFieldId, setFormFieldId] = useState('');
  const [formNotes, setFormNotes] = useState('');

  const fetchData = async () => {
    if (!activeFarm?.id) return;
    setLoading(true);
    setError(null);
    try {
      const [repData, fldData] = await Promise.all([
        api.get('/pest-disease-reports'),
        api.get(`/farms/${activeFarm.id}/fields`)
      ]);
      // Filter by field_ids belonging to the active farm (fields already scoped to activeFarm)
      const farmFieldIds = new Set((fldData || []).map(f => f.id));
      const filtered = (repData || []).filter(r =>
        !r.field_id || farmFieldIds.has(r.field_id) || farmFieldIds.size === 0
      );
      setReports(filtered);
      setFields(fldData || []);
      if (fldData?.length) setFormFieldId(String(fldData[0].id));
    } catch (err) {
      setError(err.message || 'Failed to load pest/disease reports.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => { fetchData(); }, [activeFarm?.id]);

  const handleSave = async (e) => {
    e.preventDefault();
    try {
      await api.post('/pest-disease-reports', {
        type: formType,
        name: formName,
        severity: formSeverity,
        date: formDate,
        field_id: parseInt(formFieldId),
        notes: formNotes || null
      });
      addToast('Outbreak report recorded.', 'success');
      setModalOpen(false);
      fetchData();
    } catch (err) {
      addToast(err.message || 'Failed to save report.', 'error');
    }
  };

  const handleResolve = async (id) => {
    try {
      await api.put(`/pest-disease-reports/${id}`, { control_measure: 'Resolved via field intervention' });
      addToast('Report marked as resolved.', 'success');
      fetchData();
    } catch (err) {
      addToast(err.message || 'Failed to resolve report.', 'error');
    }
  };

  const canManage = ['admin', 'farm_owner', 'manager', 'agronomist'].includes(role);
  if (loading) return <LoadingSpinner text="Loading pest & disease reports..." />;
  if (error) return <ErrorState message={error} onRetry={fetchData} />;

  return (
    <div>
      <PageHeader
        title="Pest & Disease Registry"
        subtitle={`Field scouting reports for ${activeFarm?.name || 'farm'}`}
        actions={canManage && activeFarm && (
          <button className="btn btn-primary" onClick={() => setModalOpen(true)}>+ Log Outbreak</button>
        )}
      />
      <DataTable
        columns={[
          { header: 'Date', accessor: 'date' },
          { header: 'Type', render: (r) => <StatusBadge status={r.type} /> },
          { header: 'Name', accessor: 'name' },
          { header: 'Severity', render: (r) => <StatusBadge status={r.severity} /> },
          { header: 'Field', accessor: 'field_name' },
          { header: 'Status', render: (r) => r.resolved ? 'Resolved' : 'Active' },
          {
            header: 'Actions',
            render: (r) => !r.resolved && canManage && (
              <button className="btn btn-secondary btn-sm" onClick={() => handleResolve(r.id)}>Resolve</button>
            )
          }
        ]}
        data={reports}
        emptyTitle="No pest or disease reports"
        emptyDesc="No outbreaks have been recorded for this farm."
      />
      <Modal isOpen={modalOpen} onClose={() => setModalOpen(false)} title="Log Outbreak Report"
        footer={<><button className="btn btn-secondary" onClick={() => setModalOpen(false)}>Cancel</button><button className="btn btn-primary" onClick={handleSave}>Save</button></>}>
        <form onSubmit={handleSave}>
          <div className="form-group"><label className="form-label">Type</label>
            <select className="form-control" value={formType} onChange={(e) => setFormType(e.target.value)}>
              <option value="pest">Pest</option><option value="disease">Disease</option>
            </select></div>
          <div className="form-group"><label className="form-label">Name</label>
            <input className="form-control" value={formName} onChange={(e) => setFormName(e.target.value)} required /></div>
          <div className="form-group"><label className="form-label">Field</label>
            <select className="form-control" value={formFieldId} onChange={(e) => setFormFieldId(e.target.value)}>
              {fields.map(f => <option key={f.id} value={f.id}>{f.name}</option>)}
            </select></div>
          <div className="form-group"><label className="form-label">Severity</label>
            <select className="form-control" value={formSeverity} onChange={(e) => setFormSeverity(e.target.value)}>
              <option value="low">Low</option><option value="medium">Medium</option><option value="high">High</option>
            </select></div>
          <div className="form-group"><label className="form-label">Date</label>
            <input type="date" className="form-control" value={formDate} onChange={(e) => setFormDate(e.target.value)} required /></div>
          <div className="form-group"><label className="form-label">Notes</label>
            <textarea className="form-control" value={formNotes} onChange={(e) => setFormNotes(e.target.value)} rows={3} /></div>
        </form>
      </Modal>
    </div>
  );
};

export default PestDiseasePage;
