import React, { useState, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { LoadingSpinner, ErrorState, StatusBadge } from '../../components/common/CommonUI.jsx';

const fmtMoney = (n) =>
  `ZMW ${Number(n || 0).toLocaleString('en', { maximumFractionDigits: 0 })}`;

// ── Primitives ────────────────────────────────────────────────────────────────

const Kpi = ({ label, value, sub, tone = 'green' }) => (
  <div className="kpi-card">
    <div className="kpi-label">{label}</div>
    <div className="kpi-value" style={{ marginTop: '8px' }}>{value ?? 'No data'}</div>
    {sub && <div className="kpi-sub">{sub}</div>}
  </div>
);

const Section = ({ title, action, children, mb = true }) => (
  <div className="card" style={{ marginBottom: mb ? '16px' : 0 }}>
    <div className="card-header">
      <span className="card-header-title">{title}</span>
      {action}
    </div>
    <div className="card-body">{children}</div>
  </div>
);

const Alert = ({ message, tone = 'amber' }) => {
  const map = {
    amber: { bg: 'var(--amber-bg)', color: 'var(--amber-text)', border: 'var(--amber-border)' },
    red:   { bg: 'var(--red-bg)',   color: 'var(--red-text)',   border: 'var(--red-border)'   },
    green: { bg: 'var(--green-bg)', color: 'var(--green-text)', border: 'var(--green-border)' },
  };
  const s = map[tone] || map.amber;
  return (
    <div style={{
      padding: '10px 14px', borderRadius: '8px', marginBottom: '8px',
      fontSize: '13px', lineHeight: 1.55,
      background: s.bg, color: s.color, border: `1px solid ${s.border}`,
    }}>
      {message}
    </div>
  );
};

const NavBtn = ({ label, path, navigate }) => (
  <button
    className="btn btn-secondary"
    style={{ justifyContent: 'flex-start', fontWeight: 400, fontSize: '13px' }}
    onClick={() => navigate(path)}
  >
    {label}
  </button>
);

const TaskRow = ({ task, onDone }) => (
  <div style={{
    display: 'flex', alignItems: 'center', justifyContent: 'space-between',
    padding: '11px 0', borderBottom: '1px solid var(--border-sub)', gap: '12px',
  }}>
    <div>
      <div style={{ fontSize: '13.5px', fontWeight: 500 }}>{task.description}</div>
      <div style={{ fontSize: '12px', color: 'var(--text-sub)', marginTop: '2px' }}>{task.date}</div>
    </div>
    <div style={{ display: 'flex', alignItems: 'center', gap: '8px', flexShrink: 0 }}>
      <StatusBadge status={task.status} />
      {task.status !== 'done' && (
        <button className="btn btn-primary btn-sm" onClick={() => onDone(task.id)}>Done</button>
      )}
    </div>
  </div>
);

const ActivityRow = ({ action, userName, time, ip }) => (
  <div className="activity-item">
    <div className="activity-dot" />
    <div className="activity-text">
      <span style={{ fontWeight: 500 }}>{action}</span>
      {userName && <span style={{ color: 'var(--text-sub)' }}> by {userName}</span>}
    </div>
    <div style={{ textAlign: 'right', flexShrink: 0 }}>
      {time && <div className="activity-time">{String(time).slice(0, 16).replace('T', ' ')}</div>}
      {ip && <div className="activity-time" style={{ fontFamily: 'monospace' }}>{ip}</div>}
    </div>
  </div>
);

// ── Main ──────────────────────────────────────────────────────────────────────

export const DashboardPage = () => {
  const navigate = useNavigate();
  const { user, role, activeFarm } = useAuth();
  const [data, setData]       = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError]     = useState(null);

  const load = async () => {
    setLoading(true); setError(null);
    try {
      const res = await api.get('/dashboard', activeFarm?.id ? { farm_id: activeFarm.id } : {});
      setData(res);
    } catch (err) { setError(err.message || 'Failed to load dashboard.'); }
    finally { setLoading(false); }
  };

  useEffect(() => { load(); }, [activeFarm?.id]);

  const markDone = async (id) => {
    try { await api.put(`/employee-tasks/${id}`, { status: 'done' }); load(); } catch {}
  };

  const greet = () => {
    const h = new Date().getHours();
    if (h < 12) return 'Good morning';
    if (h < 17) return 'Good afternoon';
    return 'Good evening';
  };

  if (loading) return <LoadingSpinner text="Loading dashboard..." />;
  if (error)   return <ErrorState message={error} onRetry={load} />;
  if (!data)   return <ErrorState message="No data received." onRetry={load} />;

  // ── Worker ────────────────────────────────────────────────────────────────
  if (role === 'worker') {
    return (
      <div>
        <div className="page-header">
          <div className="page-header-left">
            <h1 className="page-title">{greet()}, {user?.name?.split(' ')[0]}</h1>
            <p className="page-subtitle">{activeFarm?.name || 'Assigned farm'}</p>
          </div>
        </div>
        <div className="kpi-grid">
          <Kpi label="Active Crops"    value={data.active_crops}        sub="Under cultivation" />
          <Kpi label="Low Stock Items" value={data.inventory_alerts}    sub="Below reorder level" tone={data.inventory_alerts > 0 ? 'amber' : 'green'} />
          <Kpi label="Pest Reports"    value={data.active_pest_alerts}  sub="Active outbreaks" tone={data.active_pest_alerts > 0 ? 'red' : 'green'} />
        </div>
        <Section
          title="My tasks"
          action={<button className="btn btn-secondary btn-sm" onClick={() => navigate('/labour')}>View all</button>}
        >
          {data.worker_tasks?.length > 0
            ? data.worker_tasks.map(t => <TaskRow key={t.id} task={t} onDone={markDone} />)
            : <p style={{ fontSize: '13.5px', color: 'var(--text-sub)', padding: '8px 0' }}>No tasks assigned for today.</p>
          }
        </Section>
      </div>
    );
  }

  // ── Accountant ────────────────────────────────────────────────────────────
  if (role === 'accountant') {
    const fin = data.finance || {};
    return (
      <div>
        <div className="page-header">
          <div className="page-header-left">
            <h1 className="page-title">Finance</h1>
            <p className="page-subtitle">{activeFarm?.name || 'All farms'}</p>
          </div>
          <div className="page-header-actions">
            <button className="btn btn-primary" onClick={() => navigate('/finance')}>Open finance</button>
          </div>
        </div>
        <div className="kpi-grid">
          <Kpi label="Income"       value={fmtMoney(fin.income)}  sub="Total recorded" />
          <Kpi label="Expenses"     value={fmtMoney(fin.expense)} sub="Total recorded" tone="red" />
          <Kpi label="Net profit"   value={fmtMoney(fin.profit)}  sub={`Margin ${fin.profit_margin_pct || 0}%`} tone={(fin.profit || 0) >= 0 ? 'green' : 'red'} />
          <Kpi label="Low stock"    value={data.inventory_alerts} sub="Items to procure" tone="amber" />
        </div>
        <div className="grid-2">
          <Section title="Navigation">
            <div style={{ display: 'flex', flexDirection: 'column', gap: '6px' }}>
              <NavBtn label="Sales orders"    path="/sales"       navigate={navigate} />
              <NavBtn label="Purchase orders" path="/procurement" navigate={navigate} />
              <NavBtn label="Suppliers"       path="/suppliers"   navigate={navigate} />
              <NavBtn label="Reports"         path="/reports"     navigate={navigate} />
            </div>
          </Section>
          <Section title="Alerts">
            {data.inventory_alerts > 0
              ? <Alert message={`${data.inventory_alerts} item(s) are below reorder level.`} tone="amber" />
              : <p style={{ fontSize: '13.5px', color: 'var(--text-sub)' }}>No outstanding alerts.</p>
            }
          </Section>
        </div>
      </div>
    );
  }

  // ── Agronomist ────────────────────────────────────────────────────────────
  if (role === 'agronomist') {
    return (
      <div>
        <div className="page-header">
          <div className="page-header-left">
            <h1 className="page-title">Crop overview</h1>
            <p className="page-subtitle">{activeFarm?.name || 'All farms'}</p>
          </div>
          <div className="page-header-actions">
            <button className="btn btn-primary" onClick={() => navigate('/crops')}>Register planting</button>
          </div>
        </div>
        <div className="kpi-grid">
          <Kpi label="Active crops"      value={data.active_crops}       sub={`${data.total_acreage_hectares || 0} ha cultivated`} />
          <Kpi label="Field plots"       value={data.fields_count}       sub="Registered fields" />
          <Kpi label="Pest and disease"  value={data.active_pest_alerts} sub="Active reports" tone={data.active_pest_alerts > 0 ? 'red' : 'green'} />
          <Kpi label="Seasons harvested" value={data.harvested_crops}    sub="Completed cycles" tone="blue" />
        </div>
        <div className="grid-2">
          <Section title="Navigation">
            <div style={{ display: 'flex', flexDirection: 'column', gap: '6px' }}>
              <NavBtn label="Crops"            path="/crops"       navigate={navigate} />
              <NavBtn label="Pest and disease" path="/pest-disease" navigate={navigate} />
              <NavBtn label="Weather"          path="/weather"     navigate={navigate} />
              <NavBtn label="Irrigation"       path="/irrigation"  navigate={navigate} />
              <NavBtn label="Yield predictions"path="/predictions" navigate={navigate} />
              <NavBtn label="Harvest records"  path="/harvest"     navigate={navigate} />
            </div>
          </Section>
          <Section title="Field health">
            {data.active_pest_alerts > 0
              ? <Alert message={`${data.active_pest_alerts} unresolved pest or disease report(s) require intervention.`} tone="red" />
              : <Alert message="All fields healthy. No active pest or disease outbreaks." tone="green" />
            }
          </Section>
        </div>
      </div>
    );
  }

  // ── Owner / Manager / Admin ───────────────────────────────────────────────
  const fin     = data.finance || {};
  const isAdmin = role === 'admin';

  return (
    <div>
      <div className="page-header">
        <div className="page-header-left">
          <h1 className="page-title">{greet()}, {user?.name?.split(' ')[0]}</h1>
          <p className="page-subtitle">{activeFarm?.name || 'Farm overview'}</p>
        </div>
        <div className="page-header-actions">
          <button className="btn btn-secondary" onClick={load}>Refresh</button>
          <button className="btn btn-primary" onClick={() => navigate('/crops')}>New crop</button>
        </div>
      </div>

      <div className="kpi-grid">
        <Kpi label="Total acreage"   value={`${data.total_acreage_hectares || 0} ha`} sub={`${data.fields_count || 0} fields`} />
        <Kpi label="Active crops"    value={data.active_crops}   sub={`${data.harvested_crops || 0} harvested`} />
        <Kpi label="Livestock"       value={data.livestock_count} sub="Active animals" tone="blue" />
        <Kpi label="Net profit"      value={fmtMoney(fin.profit)} sub={`${fmtMoney(fin.income)} in / ${fmtMoney(fin.expense)} out`} tone={(fin.profit || 0) >= 0 ? 'green' : 'red'} />
      </div>

      <div className="kpi-grid">
        <Kpi label="Low stock"    value={data.inventory_alerts}  sub="Below reorder point" tone={data.inventory_alerts > 0 ? 'amber' : 'green'} />
        <Kpi label="Pest reports" value={data.active_pest_alerts} sub="Unresolved" tone={data.active_pest_alerts > 0 ? 'red' : 'green'} />
        <Kpi label="Equipment"   value={data.total_equipment}    sub="Units registered" tone="slate" />
        <Kpi label="Employees"   value={data.total_employees}    sub="Registered" tone="slate" />
      </div>

      <div className="grid-2">
        <Section title="Navigation">
          <div style={{ display: 'flex', flexDirection: 'column', gap: '6px' }}>
            <NavBtn label="Crops"     path="/crops"     navigate={navigate} />
            <NavBtn label="Livestock" path="/livestock" navigate={navigate} />
            <NavBtn label="Inventory" path="/inventory" navigate={navigate} />
            <NavBtn label="Harvest"   path="/harvest"   navigate={navigate} />
            <NavBtn label="Sales"     path="/sales"     navigate={navigate} />
            <NavBtn label="Finance"   path="/finance"   navigate={navigate} />
            <NavBtn label="Reports"   path="/reports"   navigate={navigate} />
            {isAdmin && <NavBtn label="Users" path="/users" navigate={navigate} />}
          </div>
        </Section>

        <Section
          title="Alerts"
          action={<button className="btn btn-ghost btn-sm" onClick={() => navigate('/notifications')}>View all</button>}
        >
          {data.inventory_alerts > 0 && (
            <Alert message={`${data.inventory_alerts} inventory item(s) are below reorder level.`} tone="amber" />
          )}
          {data.active_pest_alerts > 0 && (
            <Alert message={`${data.active_pest_alerts} pest or disease report(s) require attention.`} tone="red" />
          )}
          {data.inventory_alerts === 0 && data.active_pest_alerts === 0 && (
            <Alert message="No active alerts. All systems operational." tone="green" />
          )}
        </Section>
      </div>

      {(isAdmin || role === 'farm_owner') && data.recent_activity?.length > 0 && (
        <Section
          title="Recent activity"
          action={isAdmin
            ? <button className="btn btn-ghost btn-sm" onClick={() => navigate('/audit-logs')}>Full log</button>
            : null}
        >
          <div className="activity-list">
            {data.recent_activity.slice(0, 8).map(act => (
              <ActivityRow
                key={act.id}
                action={act.action}
                userName={act.user_name}
                time={act.timestamp}
                ip={isAdmin ? act.ip_address : null}
              />
            ))}
          </div>
        </Section>
      )}
    </div>
  );
};

export default DashboardPage;
