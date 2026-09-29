import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { PageHeader, DataTable, Modal, LoadingSpinner, ErrorState, StatusBadge } from '../../components/common/CommonUI.jsx';

const KpiCard = ({ label, value, sub, icon, tone = 'green' }) => (
  <div className="kpi-card">
    <div className="kpi-card-head">
      <span className="kpi-label">{label}</span>
      <div className={`kpi-icon ${tone}`}>{icon}</div>
    </div>
    <div className="kpi-value">{value ?? 'N/A'}</div>
    {sub && <div className="kpi-sub">{sub}</div>}
  </div>
);

export const HarvestPage = () => {
  const { role, activeFarm, addToast } = useAuth();
  const [harvests, setHarvests] = useState([]);
  const [crops, setCrops]       = useState([]);
  const [loading, setLoading]   = useState(true);
  const [error, setError]       = useState(null);
  const [modalOpen, setModal]   = useState(false);
  const [formCropId, setCropId] = useState('');
  const [formDate, setDate]     = useState(new Date().toISOString().split('T')[0]);
  const [formQty, setQty]       = useState('');
  const [formGrade, setGrade]   = useState('A');
  const [formLosses, setLosses] = useState('0');
  const [formStorage, setStorage] = useState('');

  const load = async () => {
    if (!activeFarm?.id) { setLoading(false); return; }
    setLoading(true); setError(null);
    try {
      const [hData, cData] = await Promise.all([
        api.get('/harvests', { farm_id: activeFarm.id }),
        api.get('/crops', { farm_id: activeFarm.id }),
      ]);
      setHarvests(hData || []);
      setCrops((cData || []).filter(c => c.status === 'growing' || c.status === 'planned'));
      if (cData?.length) setCropId(String(cData[0].id));
    } catch (err) { setError(err.message || 'Failed to load harvest data.'); }
    finally { setLoading(false); }
  };

  useEffect(() => { load(); }, [activeFarm?.id]);

  const handleSave = async (e) => {
    e.preventDefault();
    try {
      await api.post('/harvests', {
        crop_id: parseInt(formCropId),
        harvest_date: formDate,
        quantity_kg: parseFloat(formQty),
        grade: formGrade,
        losses_kg: parseFloat(formLosses) || 0,
        storage_location: formStorage || null,
      });
      addToast('Harvest recorded.', 'success');
      setModal(false); load();
    } catch (err) { addToast(err.message || 'Failed to record harvest.', 'error'); }
  };

  const canManage = ['admin', 'farm_owner', 'manager', 'agronomist'].includes(role);

  // Computed totals from real data
  const totalYield  = harvests.reduce((s, h) => s + Number(h.quantity_kg || 0), 0);
  const totalLosses = harvests.reduce((s, h) => s + Number(h.losses_kg || 0), 0);
  const netYield    = totalYield - totalLosses;
  const lossRate    = totalYield > 0 ? ((totalLosses / totalYield) * 100).toFixed(1) : '0.0';

  if (loading) return <LoadingSpinner text="Loading harvest records…" />;
  if (error)   return <ErrorState message={error} onRetry={load} />;

  return (
    <div>
      <PageHeader
        title="Harvest Records"
        subtitle={`Production output for ${activeFarm?.name || 'selected farm'}`}
        actions={canManage && activeFarm && (
          <button className="btn btn-primary" onClick={() => setModal(true)} disabled={!crops.length}>
            + Record Harvest
          </button>
        )}
      />

      {/* Summary KPIs computed from real records */}
      {harvests.length > 0 && (
        <div className="kpi-grid">
          <KpiCard label="Total Yield"   value={`${totalYield.toLocaleString()} kg`}  icon="🌾" tone="green" sub={`${harvests.length} harvest event(s)`} />
          <KpiCard label="Net Yield"     value={`${netYield.toLocaleString()} kg`}    icon="✅" tone="green" sub="After losses deducted" />
          <KpiCard label="Total Losses"  value={`${totalLosses.toLocaleString()} kg`} icon="📉" tone={totalLosses > 0 ? 'amber' : 'green'} sub={`Loss rate: ${lossRate}%`} />
          <KpiCard label="Crops Harvested" value={new Set(harvests.map(h => h.crop_id)).size} icon="🌱" tone="blue" sub="Unique crop varieties" />
        </div>
      )}

      {!activeFarm && (
        <div style={{ background:'var(--blue-bg)', border:'1px solid var(--blue-border)', borderRadius:'8px', padding:'12px 16px', marginBottom:'20px', fontSize:'13px', color:'var(--blue-text)', display:'flex', gap:'8px' }}>
          Select a farm to view its harvest records.
        </div>
      )}

      <DataTable
        columns={[
          { header: 'Date',       accessor: 'harvest_date' },
          { header: 'Crop',       accessor: 'crop_name' },
          { header: 'Field',      accessor: 'field_name' },
          { header: 'Qty (kg)',   render: r => Number(r.quantity_kg || 0).toLocaleString() },
          { header: 'Grade',      render: r => <StatusBadge status={r.grade || 'A'} /> },
          { header: 'Losses (kg)',render: r => Number(r.losses_kg || 0).toLocaleString() },
          { header: 'Storage',    render: r => r.storage_location || 'N/A' },
        ]}
        data={harvests}
        searchPlaceholder="Search by crop or field…"
        emptyTitle="No harvest records"
        emptyDesc="No harvests have been logged for this farm yet."
      />

      <Modal
        isOpen={modalOpen}
        onClose={() => setModal(false)}
        title="Record Harvest"
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setModal(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSave}>Save</button>
          </>
        }
      >
        <form onSubmit={handleSave}>
          <div className="form-group">
            <label className="form-label">Crop *</label>
            <select className="form-control" value={formCropId} onChange={e => setCropId(e.target.value)} required>
              {crops.map(c => (
                <option key={c.id} value={c.id}>{c.crop_name} {c.variety ? `(${c.variety})` : ''} {c.field_name}</option>
              ))}
            </select>
          </div>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Harvest Date *</label>
              <input type="date" className="form-control" value={formDate} onChange={e => setDate(e.target.value)} required />
            </div>
            <div className="form-group">
              <label className="form-label">Grade</label>
              <select className="form-control" value={formGrade} onChange={e => setGrade(e.target.value)}>
                {['A', 'B', 'C', 'Reject'].map(g => <option key={g} value={g}>{g}</option>)}
              </select>
            </div>
          </div>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Quantity (kg) *</label>
              <input type="number" step="0.01" className="form-control" value={formQty} onChange={e => setQty(e.target.value)} required />
            </div>
            <div className="form-group">
              <label className="form-label">Losses (kg)</label>
              <input type="number" step="0.01" className="form-control" value={formLosses} onChange={e => setLosses(e.target.value)} />
            </div>
          </div>
          <div className="form-group">
            <label className="form-label">Storage Location</label>
            <input className="form-control" value={formStorage} onChange={e => setStorage(e.target.value)} placeholder="Warehouse Block A…" />
          </div>
        </form>
      </Modal>
    </div>
  );
};

export default HarvestPage;
