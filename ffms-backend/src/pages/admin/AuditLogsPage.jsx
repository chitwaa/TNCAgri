import React, { useState, useEffect } from 'react';
import api from '../../services/api.js';
import { PageHeader, DataTable, LoadingSpinner, ErrorState, StatusBadge } from '../../components/common/CommonUI.jsx';

export const AuditLogsPage = () => {
  const [logs, setLogs]     = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError]   = useState(null);
  const [from, setFrom]     = useState('');
  const [to, setTo]         = useState('');

  const load = async () => {
    setLoading(true); setError(null);
    try {
      const params = {};
      if (from) params.from = from;
      if (to)   params.to   = to;
      const data = await api.get('/audit-logs', params);
      setLogs(data || []);
    } catch (err) { setError(err.message || 'Failed to load audit logs.'); }
    finally { setLoading(false); }
  };

  useEffect(() => { load(); }, []);

  return (
    <div>
      <PageHeader
        title="Audit Trail"
        subtitle="Immutable record of all system actions and security events"
      />

      {/* Filters */}
      <div className="card" style={{ marginBottom: '20px' }}>
        <div className="card-body" style={{ padding: '14px 18px' }}>
          <div style={{ display: 'flex', gap: '12px', alignItems: 'flex-end', flexWrap: 'wrap' }}>
            <div className="form-group" style={{ margin: 0 }}>
              <label className="form-label">From</label>
              <input type="date" className="form-control" value={from} onChange={e => setFrom(e.target.value)} />
            </div>
            <div className="form-group" style={{ margin: 0 }}>
              <label className="form-label">To</label>
              <input type="date" className="form-control" value={to} onChange={e => setTo(e.target.value)} />
            </div>
            <button className="btn btn-primary" onClick={load}>Apply Filter</button>
            {(from || to) && (
              <button className="btn btn-secondary" onClick={() => { setFrom(''); setTo(''); setTimeout(load, 50); }}>
                Clear
              </button>
            )}
          </div>
        </div>
      </div>

      {loading ? <LoadingSpinner text="Loading audit trail…" /> :
       error   ? <ErrorState message={error} onRetry={load} /> : (
        <DataTable
          columns={[
            {
              header: 'Timestamp',
              render: (r) => (
                <span style={{ fontSize: '12px', fontFamily: 'monospace', color: 'var(--text-sub)' }}>
                  {r.timestamp ? String(r.timestamp).slice(0, 16).replace('T', ' ') : 'N/A'}
                </span>
              )
            },
            {
              header: 'Action',
              render: (r) => (
                <span style={{ fontWeight: 600, fontSize: '13px' }}>{r.action}</span>
              )
            },
            { header: 'User', render: (r) => r.user_name || <span style={{ color: 'var(--text-sub)' }}>System</span> },
            { header: 'Role', render: (r) => r.user_role ? <StatusBadge status={r.user_role} /> : 'N/A' },
            {
              header: 'Resource ID',
              render: (r) => r.resource_id
                ? <span style={{ fontFamily: 'monospace', fontSize: '12px' }}>#{r.resource_id}</span>
                : 'N/A'
            },
            {
              header: 'IP Address',
              render: (r) => (
                <span style={{ fontFamily: 'monospace', fontSize: '12px', color: 'var(--text-sub)' }}>
                  {r.ip_address || 'N/A'}
                </span>
              )
            },
          ]}
          data={logs}
          searchPlaceholder="Search actions, users…"
          emptyTitle="No audit logs"
          emptyDesc="No activity has been recorded for the selected filters."
        />
      )}
    </div>
  );
};

export default AuditLogsPage;
