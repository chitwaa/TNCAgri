import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { PageHeader, LoadingSpinner, ErrorState } from '../../components/common/CommonUI.jsx';

const KpiCard = ({ label, value, sub, tone = 'green' }) => (
  <div className="kpi-card">
    <div className="kpi-card-head">
      <span className="kpi-label">{label}</span>
    </div>
    <div className="kpi-value" style={{ marginTop: '8px' }}>{value ?? 'No data'}</div>
    {sub && <div className="kpi-sub">{sub}</div>}
  </div>
);

export const PredictionsPage = () => {
  const { activeFarm } = useAuth();
  const [crops, setCrops]           = useState([]);
  const [selectedId, setSelectedId] = useState('');
  const [prediction, setPrediction] = useState(null);
  const [loading, setLoading]       = useState(true);
  const [computing, setComputing]   = useState(false);
  const [error, setError]           = useState(null);

  useEffect(() => {
    if (!activeFarm?.id) { setLoading(false); return; }
    (async () => {
      setLoading(true);
      try {
        const list = await api.get('/crops', { farm_id: activeFarm.id });
        const active = (list || []).filter(c => c.status !== 'failed');
        setCrops(active);
        if (active.length > 0) {
          setSelectedId(String(active[0].id));
          await fetchPrediction(active[0].id);
        } else {
          setLoading(false);
        }
      } catch (err) {
        setError(err.message || 'Failed to load crops.');
        setLoading(false);
      }
    })();
  }, [activeFarm?.id]);

  const fetchPrediction = async (id) => {
    if (!id) return;
    setComputing(true); setError(null);
    try {
      const data = await api.get(`/crops/${id}/prediction`);
      setPrediction(data);
    } catch (err) {
      setError(err.message || 'Prediction failed.');
      setPrediction(null);
    } finally {
      setComputing(false); setLoading(false);
    }
  };

  const handleCropChange = (e) => {
    const id = e.target.value;
    setSelectedId(id);
    fetchPrediction(id);
  };

  if (loading) return <LoadingSpinner text="Loading predictions..." />;

  return (
    <div>
      <PageHeader
        title="Yield Predictions"
        subtitle="Data-driven yield and revenue estimates based on historical harvest records"
      />

      <div className="card" style={{ marginBottom: '20px' }}>
        <div className="card-body" style={{ padding: '16px 20px' }}>
          <div style={{ display: 'flex', alignItems: 'center', gap: '14px', flexWrap: 'wrap' }}>
            <label className="form-label" style={{ margin: 0, flexShrink: 0 }}>Select crop</label>
            <select
              className="form-control"
              style={{ maxWidth: '400px' }}
              value={selectedId}
              onChange={handleCropChange}
            >
              {crops.map(c => (
                <option key={c.id} value={c.id}>
                  {c.crop_name}{c.variety ? ` (${c.variety})` : ''}{c.field_name ? ` in ${c.field_name}` : ''} ({c.status})
                </option>
              ))}
            </select>
            {computing && (
              <span style={{ fontSize: '12.5px', color: 'var(--accent)' }}>Computing...</span>
            )}
          </div>
        </div>
      </div>

      {error && <ErrorState message={error} onRetry={() => fetchPrediction(selectedId)} />}

      {crops.length === 0 && (
        <div className="alert-box info">
          No crops registered for this farm. Add crops before running predictions.
        </div>
      )}

      {prediction && !error && (
        <>
          <div className="kpi-grid">
            <KpiCard
              label="Expected yield"
              value={`${Number(prediction.expected_yield_kg || 0).toLocaleString()} kg`}
              sub={`${prediction.field_size_hectares || 0} ha on ${prediction.field_name || 'field'}`}
              tone="green"
            />
            <KpiCard
              label="Yield per hectare"
              value={`${Number(prediction.yield_per_hectare_kg || 0).toLocaleString()} kg/ha`}
              sub="Multi-season average"
              tone="green"
            />
            <KpiCard
              label="Estimated market price"
              value={prediction.estimated_unit_price ? `ZMW ${prediction.estimated_unit_price}/kg` : 'No data'}
              sub="From historical sales"
              tone="blue"
            />
            <KpiCard
              label="Projected revenue"
              value={`ZMW ${Number(prediction.expected_revenue || 0).toLocaleString()}`}
              sub="Yield multiplied by market price"
              tone="green"
            />
          </div>

          <div className="card">
            <div className="card-header">
              <div className="card-header-title">How this is calculated</div>
            </div>
            <div className="card-body" style={{ fontSize: '13.5px', lineHeight: 1.75, color: 'var(--text)' }}>
              <p style={{ marginBottom: '8px', fontWeight: 500 }}>
                Data basis: {prediction.based_on}
              </p>
              <p style={{ color: 'var(--text-sub)' }}>
                Yield is estimated from completed harvest records stored in the database for this crop
                and field. Where insufficient historical data exists, the model applies verified agronomic
                benchmarks for the crop species. The market price is derived from the average unit price
                across past sales orders for this crop. Use this as a decision support tool and confirm
                against current market conditions before acting.
              </p>
            </div>
          </div>
        </>
      )}
    </div>
  );
};

export default PredictionsPage;
