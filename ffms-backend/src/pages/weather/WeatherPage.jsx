import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { PageHeader, DataTable, Modal, LoadingSpinner, ErrorState } from '../../components/common/CommonUI.jsx';

const KpiCard = ({ label, value, icon, tone = 'green' }) => (
  <div className="kpi-card">
    <div className="kpi-card-head">
      <span className="kpi-label">{label}</span>
      <div className={`kpi-icon ${tone}`}>{icon}</div>
    </div>
    <div className="kpi-value" style={{ fontSize: '22px' }}>{value ?? 'No data'}</div>
  </div>
);

export const WeatherPage = () => {
  const { role, activeFarm, addToast } = useAuth();
  const [current, setCurrent] = useState(null);
  const [logs, setLogs]       = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError]     = useState(null);
  const [modalOpen, setModal] = useState(false);
  const [formDate, setDate]   = useState(new Date().toISOString().split('T')[0]);
  const [formTemp, setTemp]   = useState('');
  const [formHum, setHum]     = useState('');
  const [formRain, setRain]   = useState('0');
  const [formWind, setWind]   = useState('');
  const [formNotes, setNotes] = useState('');

  const load = async () => {
    if (!activeFarm?.id) { setLoading(false); return; }
    setLoading(true); setError(null);
    try {
      const [cur, hist] = await Promise.all([
        api.get('/weather/current', { farm_id: activeFarm.id }),
        api.get('/weather-logs', { farm_id: activeFarm.id }),
      ]);
      setCurrent(cur);
      setLogs(hist || []);
    } catch (err) { setError(err.message || 'Failed to load weather data.'); }
    finally { setLoading(false); }
  };

  useEffect(() => { load(); }, [activeFarm?.id]);

  const handleLog = async (e) => {
    e.preventDefault();
    try {
      await api.post('/weather-logs', {
        farm_id: activeFarm.id,
        date: formDate,
        temperature_c: formTemp ? parseFloat(formTemp) : null,
        humidity_pct: formHum ? parseFloat(formHum) : null,
        rainfall_mm: parseFloat(formRain) || 0,
        wind_speed_kmh: formWind ? parseFloat(formWind) : null,
        notes: formNotes || null,
      });
      addToast('Weather reading saved.', 'success');
      setModal(false); load();
    } catch (err) { addToast(err.message || 'Failed to save.', 'error'); }
  };

  const canLog = ['admin', 'farm_owner', 'manager', 'agronomist'].includes(role);
  const hasCurrent = current?.temperature_c != null || current?.temp_c != null;
  const temp = current?.temperature_c ?? current?.temp_c;
  const hum  = current?.humidity_pct;
  const rain = current?.rainfall_mm;
  const wind = current?.wind_speed_kmh;

  if (loading) return <LoadingSpinner text="Loading weather data…" />;
  if (error)   return <ErrorState message={error} onRetry={load} />;

  return (
    <div>
      <PageHeader
        title="Weather"
        subtitle={`Microclimate data for ${activeFarm?.name || 'selected farm'} logged manually or from a weather station`}
        actions={canLog && activeFarm && (
          <button className="btn btn-primary" onClick={() => setModal(true)}>+ Log Reading</button>
        )}
      />

      <div style={{ marginBottom: '8px', fontSize: '12px', fontWeight: 600, textTransform: 'uppercase', letterSpacing: '0.05em', color: 'var(--text-sub)' }}>
        Latest reading{current?.date ? ` as of ${current.date}` : ''}
      </div>
      <div className="kpi-grid" style={{ marginBottom: '24px' }}>
        <KpiCard label="Temperature" value={hasCurrent && temp != null ? `${temp}°C` : 'No data'} icon="🌡" tone="amber" />
        <KpiCard label="Humidity"    value={hasCurrent && hum  != null ? `${hum}%`   : 'No data'} icon="💧" tone="blue" />
        <KpiCard label="Rainfall"    value={hasCurrent && rain != null ? `${rain} mm` : 'No data'} icon="🌧" tone="green" />
        <KpiCard label="Wind Speed"  value={hasCurrent && wind != null ? `${wind} km/h` : 'No data'} icon="💨" tone="slate" />
      </div>

      {!hasCurrent && (
        <div style={{
          background: 'var(--blue-bg)', border: '1px solid var(--blue-border)', borderRadius: '8px',
          padding: '12px 16px', fontSize: '13px', color: 'var(--blue-text)',
          marginBottom: '20px', display: 'flex', alignItems: 'center', gap: '8px',
        }}>
          No weather readings have been recorded for this farm yet. Use the Log Reading button to add data.
        </div>
      )}

      {/* Historical logs */}
      <DataTable
        columns={[
          { header: 'Date', accessor: 'date' },
          { header: 'Temp (°C)',     render: r => r.temperature_c ?? r.temp_c ?? 'N/A' },
          { header: 'Humidity (%)',  render: r => r.humidity_pct ?? 'N/A' },
          { header: 'Rainfall (mm)', accessor: 'rainfall_mm' },
          { header: 'Wind (km/h)',   accessor: 'wind_speed_kmh' },
          { header: 'Notes',         render: r => r.notes || 'N/A' },
        ]}
        data={logs}
        searchPlaceholder="Search weather logs…"
        emptyTitle="No weather records"
        emptyDesc="No weather observations have been logged for this farm."
      />

      <Modal
        isOpen={modalOpen}
        onClose={() => setModal(false)}
        title="Log Weather Reading"
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setModal(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleLog}>Save</button>
          </>
        }
      >
        <form onSubmit={handleLog}>
          <div className="form-group">
            <label className="form-label">Date *</label>
            <input type="date" className="form-control" value={formDate} onChange={e => setDate(e.target.value)} required />
          </div>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Temperature (°C)</label>
              <input type="number" step="0.1" className="form-control" value={formTemp} onChange={e => setTemp(e.target.value)} placeholder="28.5" />
            </div>
            <div className="form-group">
              <label className="form-label">Humidity (%)</label>
              <input type="number" step="0.1" className="form-control" value={formHum} onChange={e => setHum(e.target.value)} placeholder="65" />
            </div>
          </div>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Rainfall (mm)</label>
              <input type="number" step="0.1" className="form-control" value={formRain} onChange={e => setRain(e.target.value)} placeholder="0" />
            </div>
            <div className="form-group">
              <label className="form-label">Wind Speed (km/h)</label>
              <input type="number" step="0.1" className="form-control" value={formWind} onChange={e => setWind(e.target.value)} placeholder="12" />
            </div>
          </div>
          <div className="form-group">
            <label className="form-label">Notes</label>
            <input className="form-control" value={formNotes} onChange={e => setNotes(e.target.value)} placeholder="Overcast, light showers…" />
          </div>
        </form>
      </Modal>
    </div>
  );
};

export default WeatherPage;
