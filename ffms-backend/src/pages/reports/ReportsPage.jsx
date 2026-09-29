import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { PageHeader, LoadingSpinner, ErrorState } from '../../components/common/CommonUI.jsx';

const REPORT_TYPES = [
  { id: 'financial',       label: 'Financial',       desc: 'Income, expenses and profit' },
  { id: 'crop-production', label: 'Crop Production', desc: 'Yield, harvest totals, losses' },
  { id: 'livestock',       label: 'Livestock',       desc: 'Species breakdown, weight records' },
  { id: 'inventory',       label: 'Inventory',       desc: 'Stock levels and low stock items' },
  { id: 'labour',          label: 'Labour',          desc: 'Attendance summary per employee' },
  { id: 'equipment',       label: 'Equipment',       desc: 'Utilization, fuel, maintenance cost' },
];

const SummaryKpi = ({ label, value }) => (
  <div style={{
    background: 'var(--surface2)', borderRadius: '8px',
    padding: '12px 16px', minWidth: '140px',
  }}>
    <div style={{
      fontSize: '11px', color: 'var(--text-sub)', textTransform: 'uppercase',
      letterSpacing: '0.05em', fontWeight: 600, marginBottom: '4px',
    }}>
      {String(label).replace(/_/g, ' ')}
    </div>
    <div style={{ fontWeight: 700, fontSize: '20px', color: 'var(--text)' }}>
      {value !== null && value !== undefined ? value : 'N/A'}
    </div>
  </div>
);

const SimpleTable = ({ data }) => {
  if (!data || data.length === 0) return (
    <div style={{ padding: '36px', textAlign: 'center', color: 'var(--text-sub)', fontSize: '13.5px' }}>
      No records found for the selected filters.
    </div>
  );
  const cols = Object.keys(data[0]).slice(0, 9);
  return (
    <div className="table-wrapper">
      <table className="data-table">
        <thead>
          <tr>{cols.map(c => <th key={c}>{c.replace(/_/g, ' ')}</th>)}</tr>
        </thead>
        <tbody>
          {data.map((row, i) => (
            <tr key={i}>
              {cols.map(c => (
                <td key={c}>
                  {row[c] !== null && row[c] !== undefined ? String(row[c]).slice(0, 60) : 'N/A'}
                </td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
};

export const ReportsPage = () => {
  const { activeFarm } = useAuth();
  const [type, setType]     = useState('financial');
  const [from, setFrom]     = useState(`${new Date().getFullYear()}-01-01`);
  const [to, setTo]         = useState(new Date().toISOString().split('T')[0]);
  const [report, setReport] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError]   = useState(null);

  const run = async () => {
    setLoading(true); setError(null); setReport(null);
    try {
      const res = await api.get(`/reports/${type}`, {
        farm_id: activeFarm?.id || '',
        from,
        to,
      });
      setReport(res);
    } catch (err) {
      setError(err.message || 'Failed to generate report.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => { run(); }, [activeFarm?.id]);

  const summary = report?.data?.summary || null;
  const records =
    report?.data?.records ||
    report?.data?.rows ||
    report?.data?.attendance_summary ||
    report?.data?.equipment_utilization ||
    report?.data?.species_breakdown ||
    report?.data?.category_breakdown ||
    report?.data?.breakdown ||
    (Array.isArray(report?.data) ? report.data : []);

  const currentType = REPORT_TYPES.find(r => r.id === type);

  return (
    <div>
      <PageHeader
        title="Reports"
        subtitle="All values are queried directly from the database"
      />

      <div className="card" style={{ marginBottom: '20px' }}>
        <div className="card-body" style={{ padding: '16px 20px' }}>
          {/* Type buttons */}
          <div style={{
            display: 'grid',
            gridTemplateColumns: 'repeat(auto-fill, minmax(130px, 1fr))',
            gap: '8px',
            marginBottom: '16px',
          }}>
            {REPORT_TYPES.map(r => (
              <button
                key={r.id}
                onClick={() => setType(r.id)}
                style={{
                  padding: '10px 12px',
                  borderRadius: '8px',
                  cursor: 'pointer',
                  border: `1.5px solid ${type === r.id ? 'var(--accent)' : 'var(--border)'}`,
                  background: type === r.id ? 'var(--accent-light)' : 'var(--surface)',
                  textAlign: 'left',
                  transition: 'border-color 0.15s, background 0.15s',
                }}
              >
                <div style={{
                  fontSize: '12.5px',
                  fontWeight: 600,
                  color: type === r.id ? 'var(--accent-hover)' : 'var(--text)',
                }}>
                  {r.label}
                </div>
                <div style={{ fontSize: '11px', color: 'var(--text-sub)', marginTop: '2px' }}>
                  {r.desc}
                </div>
              </button>
            ))}
          </div>

          {/* Date range */}
          <div style={{ display: 'flex', gap: '12px', alignItems: 'flex-end', flexWrap: 'wrap' }}>
            <div className="form-group" style={{ margin: 0 }}>
              <label className="form-label">From</label>
              <input type="date" className="form-control" value={from} onChange={e => setFrom(e.target.value)} />
            </div>
            <div className="form-group" style={{ margin: 0 }}>
              <label className="form-label">To</label>
              <input type="date" className="form-control" value={to} onChange={e => setTo(e.target.value)} />
            </div>
            <button className="btn btn-primary" onClick={run} disabled={loading}>
              {loading ? 'Generating...' : `Generate ${currentType?.label || ''} report`}
            </button>
          </div>
        </div>
      </div>

      {loading && <LoadingSpinner text="Querying database..." />}
      {error   && <ErrorState message={error} onRetry={run} />}

      {!loading && !error && report && (
        <div className="card">
          <div className="card-header">
            <div>
              <div className="card-header-title">{currentType?.label} Report</div>
              <div className="card-header-sub">
                {[
                  report.date_range?.from && report.date_range?.to
                    ? `${report.date_range.from} to ${report.date_range.to}`
                    : null,
                  activeFarm?.name || null,
                  report.generated_at
                    ? `Generated ${String(report.generated_at).slice(0, 16).replace('T', ' ')}`
                    : null,
                ].filter(Boolean).join('  |  ')}
              </div>
            </div>
          </div>

          {summary && Object.keys(summary).length > 0 && (
            <div style={{
              padding: '16px 20px',
              display: 'flex', gap: '10px', flexWrap: 'wrap',
              borderBottom: '1px solid var(--border)',
            }}>
              {Object.entries(summary).map(([k, v]) => (
                <SummaryKpi key={k} label={k} value={v} />
              ))}
            </div>
          )}

          <SimpleTable data={records} />
        </div>
      )}
    </div>
  );
};

export default ReportsPage;
