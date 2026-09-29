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
    <div className="kpi-value">{value ?? 'No data'}</div>
    {sub && <div className="kpi-sub">{sub}</div>}
  </div>
);

const INCOME_CATS = ['crop_sales', 'livestock_sales', 'grants', 'other_income'];
const EXPENSE_CATS = ['seeds', 'fertilizer', 'chemicals', 'labour', 'equipment', 'fuel', 'transport', 'procurement', 'loan_repayment', 'other_expense'];

export const FinancePage = () => {
  const { role, activeFarm, addToast } = useAuth();
  const [transactions, setTransactions] = useState([]);
  const [summary, setSummary]           = useState(null);
  const [loading, setLoading]           = useState(true);
  const [error, setError]               = useState(null);
  const [modalOpen, setModal]           = useState(false);
  const [filter, setFilter]             = useState('all'); // 'all' | 'income' | 'expense'

  const [formType, setFormType]         = useState('expense');
  const [formCategory, setFormCategory] = useState('');
  const [formAmount, setFormAmount]     = useState('');
  const [formDate, setFormDate]         = useState(new Date().toISOString().split('T')[0]);
  const [formDesc, setFormDesc]         = useState('');

  const load = async () => {
    if (!activeFarm?.id) { setLoading(false); return; }
    setLoading(true); setError(null);
    try {
      const [txData, sumData] = await Promise.all([
        api.get('/finance/transactions', { farm_id: activeFarm.id }),
        api.get('/finance/summary', { farm_id: activeFarm.id }),
      ]);
      setTransactions(txData || []);
      setSummary(sumData);
    } catch (err) { setError(err.message || 'Failed to load financial data.'); }
    finally { setLoading(false); }
  };

  useEffect(() => { load(); }, [activeFarm?.id]);

  const handleSave = async (e) => {
    e.preventDefault();
    try {
      await api.post('/finance/transactions', {
        farm_id: activeFarm.id,
        type: formType,
        category: formCategory,
        amount: parseFloat(formAmount),
        date: formDate,
        description: formDesc || null,
        currency: 'ZMW',
      });
      addToast('Transaction recorded.', 'success');
      setModal(false); load();
    } catch (err) { addToast(err.message || 'Failed to save.', 'error'); }
  };

  const canManage = ['admin', 'farm_owner', 'accountant'].includes(role);

  const shown = filter === 'all' ? transactions
    : transactions.filter(t => t.type === filter);

  if (loading) return <LoadingSpinner text="Loading financial ledger…" />;
  if (error)   return <ErrorState message={error} onRetry={load} />;

  const fmt = (n) => `ZMW ${Number(n || 0).toLocaleString()}`;

  return (
    <div>
      <PageHeader
        title="Finance & Ledger"
        subtitle={`Financial records for ${activeFarm?.name || 'selected farm'}`}
        actions={canManage && activeFarm && (
          <button className="btn btn-primary" onClick={() => setModal(true)}>+ Record Transaction</button>
        )}
      />

      {/* Summary KPIs */}
      {summary && (
        <div className="kpi-grid">
          <KpiCard label="Total Income"  value={fmt(summary.income)}  icon="💵" tone="green" sub="Revenue recorded" />
          <KpiCard label="Total Expenses" value={fmt(summary.expense)} icon="💳" tone="red"  sub="Costs recorded" />
          <KpiCard
            label="Net Profit"
            value={fmt(summary.profit)}
            icon="📈"
            tone={(summary.profit || 0) >= 0 ? 'green' : 'red'}
            sub={`Margin: ${summary.profit_margin_pct ?? 0}%`}
          />
          <KpiCard
            label="Profit Margin"
            value={summary.profit_margin_pct != null ? `${summary.profit_margin_pct}%` : 'N/A'}
            icon="📊" tone="blue"
            sub="Income vs expenses"
          />
        </div>
      )}

      {/* Filter tabs */}
      <div className="tabs">
        {[['all', 'All Transactions'], ['income', 'Income'], ['expense', 'Expenses']].map(([v, l]) => (
          <button key={v} className={`tab-btn ${filter === v ? 'active' : ''}`} onClick={() => setFilter(v)}>
            {l} ({v === 'all' ? transactions.length : transactions.filter(t => t.type === v).length})
          </button>
        ))}
      </div>

      <DataTable
        columns={[
          { header: 'Date', accessor: 'date' },
          { header: 'Type',  render: (r) => <StatusBadge status={r.type} /> },
          { header: 'Category', accessor: 'category' },
          { header: 'Amount', render: (r) => `${r.currency || 'ZMW'} ${Number(r.amount || 0).toLocaleString()}` },
          { header: 'Description', render: (r) => r.description || 'N/A' },
        ]}
        data={shown}
        searchPlaceholder="Search transactions…"
        emptyTitle="No transactions"
        emptyDesc="No financial transactions have been recorded for this farm."
      />

      {/* Record transaction modal */}
      <Modal
        isOpen={modalOpen}
        onClose={() => setModal(false)}
        title="Record Transaction"
        footer={
          <>
            <button className="btn btn-secondary" onClick={() => setModal(false)}>Cancel</button>
            <button className="btn btn-primary" onClick={handleSave}>Save</button>
          </>
        }
      >
        <form onSubmit={handleSave}>
          <div className="form-group">
            <label className="form-label">Transaction Type *</label>
            <select className="form-control" value={formType} onChange={e => setFormType(e.target.value)}>
              <option value="income">Income</option>
              <option value="expense">Expense</option>
            </select>
          </div>
          <div className="form-group">
            <label className="form-label">Category *</label>
            <select className="form-control" value={formCategory} onChange={e => setFormCategory(e.target.value)} required>
              <option value="">Select category…</option>
              {(formType === 'income' ? INCOME_CATS : EXPENSE_CATS).map(c => (
                <option key={c} value={c}>{c.replace(/_/g, ' ')}</option>
              ))}
            </select>
          </div>
          <div className="form-row">
            <div className="form-group">
              <label className="form-label">Amount (ZMW) *</label>
              <input type="number" step="0.01" className="form-control" value={formAmount} onChange={e => setFormAmount(e.target.value)} required />
            </div>
            <div className="form-group">
              <label className="form-label">Date *</label>
              <input type="date" className="form-control" value={formDate} onChange={e => setFormDate(e.target.value)} required />
            </div>
          </div>
          <div className="form-group">
            <label className="form-label">Description</label>
            <input className="form-control" value={formDesc} onChange={e => setFormDesc(e.target.value)} placeholder="Optional details…" />
          </div>
        </form>
      </Modal>
    </div>
  );
};

export default FinancePage;
