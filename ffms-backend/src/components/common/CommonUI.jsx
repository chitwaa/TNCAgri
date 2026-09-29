import React, { useState } from 'react';

// ── Page Header ───────────────────────────────────────────────────────────────
export const PageHeader = ({ title, subtitle, actions }) => (
  <div className="page-header">
    <div className="page-header-left">
      <h1 className="page-title">{title}</h1>
      {subtitle && <p className="page-subtitle">{subtitle}</p>}
    </div>
    {actions && <div className="page-header-actions">{actions}</div>}
  </div>
);

// ── Stat Card (legacy compat) ─────────────────────────────────────────────────
export const StatCard = ({ title, value, subtext, icon, tone = 'emerald' }) => (
  <div className="stat-card">
    <div className="stat-card-top">
      <span className="stat-card-title">{title}</span>
      <div className={`stat-card-icon ${tone}`}>{icon}</div>
    </div>
    <div>
      <div className="stat-card-value">{value !== undefined && value !== null ? value : 'No data'}</div>
      {subtext && <div className="stat-card-subtext">{subtext}</div>}
    </div>
  </div>
);

// ── Status Badge ──────────────────────────────────────────────────────────────
export const StatusBadge = ({ status, label }) => {
  if (!status && !label) return null;
  const cls = String(status || '').toLowerCase().replace(/\s+/g, '_');
  return (
    <span className={`status-badge ${cls}`}>
      {label || String(status).replace(/_/g, ' ')}
    </span>
  );
};

// ── Loading ───────────────────────────────────────────────────────────────────
export const LoadingSpinner = ({ text = 'Loading...' }) => (
  <div className="loading-state">
    <div className="spinner" />
    <div className="state-title">{text}</div>
  </div>
);

// ── Empty ─────────────────────────────────────────────────────────────────────
export const EmptyState = ({ title = 'Nothing here yet', desc = '', action }) => (
  <div className="empty-state">
    <div className="state-title">{title}</div>
    {desc && <div className="state-desc">{desc}</div>}
    {action}
  </div>
);

// ── Error ─────────────────────────────────────────────────────────────────────
export const ErrorState = ({ message = 'Failed to load data.', onRetry }) => (
  <div className="error-state">
    <div className="state-title" style={{ color: 'var(--red-text)' }}>Something went wrong</div>
    <div className="state-desc">{message}</div>
    {onRetry && (
      <button onClick={onRetry} className="btn btn-secondary btn-sm" style={{ marginTop: '8px' }}>
        Try again
      </button>
    )}
  </div>
);

// ── Data Table ────────────────────────────────────────────────────────────────
export const DataTable = ({
  columns,
  data = [],
  searchPlaceholder = 'Search...',
  loading = false,
  emptyTitle = 'No records found',
  emptyDesc = '',
}) => {
  const [search, setSearch] = useState('');
  const [page, setPage]     = useState(1);
  const PAGE_SIZE = 10;

  if (loading) {
    return (
      <div className="table-container">
        <LoadingSpinner text="Loading records..." />
      </div>
    );
  }

  const filtered = data.filter(item => {
    if (!search) return true;
    return Object.values(item).some(val =>
      val !== null && val !== undefined &&
      String(val).toLowerCase().includes(search.toLowerCase())
    );
  });

  const total   = Math.ceil(filtered.length / PAGE_SIZE) || 1;
  const paged   = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);

  return (
    <div className="table-container">
      {/* Toolbar */}
      <div className="table-toolbar">
        <input
          type="text"
          className="table-search-input"
          placeholder={searchPlaceholder}
          value={search}
          onChange={e => { setSearch(e.target.value); setPage(1); }}
        />
        <span style={{ fontSize: '12.5px', color: 'var(--text-sub)' }}>
          {filtered.length} record{filtered.length !== 1 ? 's' : ''}
        </span>
      </div>

      {/* Table */}
      <div className="table-wrapper">
        {paged.length === 0 ? (
          <EmptyState title={emptyTitle} desc={emptyDesc} />
        ) : (
          <table className="data-table">
            <thead>
              <tr>
                {columns.map((col, i) => (
                  <th key={i} style={col.style || {}}>{col.header}</th>
                ))}
              </tr>
            </thead>
            <tbody>
              {paged.map((row, ri) => (
                <tr key={row.id ?? ri}>
                  {columns.map((col, ci) => (
                    <td key={ci} style={col.style || {}}>
                      {col.render
                        ? col.render(row)
                        : (row[col.accessor] !== undefined && row[col.accessor] !== null
                            ? row[col.accessor]
                            : 'N/A')}
                    </td>
                  ))}
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </div>

      {/* Pagination */}
      {total > 1 && (
        <div style={{
          padding: '10px 16px',
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'flex-end',
          gap: '8px',
          borderTop: '1px solid var(--border)',
        }}>
          <button
            className="btn btn-secondary btn-sm"
            disabled={page <= 1}
            onClick={() => setPage(p => Math.max(1, p - 1))}
          >
            Previous
          </button>
          <span style={{ fontSize: '12.5px', color: 'var(--text-sub)' }}>
            {page} of {total}
          </span>
          <button
            className="btn btn-secondary btn-sm"
            disabled={page >= total}
            onClick={() => setPage(p => Math.min(total, p + 1))}
          >
            Next
          </button>
        </div>
      )}
    </div>
  );
};

// ── Modal ─────────────────────────────────────────────────────────────────────
export const Modal = ({ isOpen, onClose, title, children, footer, size = '' }) => {
  if (!isOpen) return null;
  return (
    <div className="modal-backdrop" onClick={onClose}>
      <div
        className={`modal-dialog${size ? ` ${size}` : ''}`}
        onClick={e => e.stopPropagation()}
      >
        <div className="modal-header">
          <h3 style={{ fontSize: '15px', fontWeight: 600 }}>{title}</h3>
          <button onClick={onClose} aria-label="Close">×</button>
        </div>
        <div className="modal-body">{children}</div>
        {footer && <div className="modal-footer">{footer}</div>}
      </div>
    </div>
  );
};

// ── Confirm Dialog ────────────────────────────────────────────────────────────
export const ConfirmDialog = ({
  isOpen, onClose, onConfirm,
  title = 'Confirm',
  message = 'Are you sure?',
  confirmText = 'Delete',
  isDanger = true,
}) => (
  <Modal
    isOpen={isOpen}
    onClose={onClose}
    title={title}
    footer={
      <>
        <button onClick={onClose} className="btn btn-secondary">Cancel</button>
        <button onClick={onConfirm} className={`btn ${isDanger ? 'btn-danger' : 'btn-primary'}`}>
          {confirmText}
        </button>
      </>
    }
  >
    <p style={{ fontSize: '14px', color: 'var(--text-sub)', lineHeight: 1.6 }}>{message}</p>
  </Modal>
);

// ── Toast Container ───────────────────────────────────────────────────────────
export const ToastContainer = ({ toasts = [], onRemove }) => (
  <div className="toast-container">
    {toasts.map(t => (
      <div key={t.id} className={`toast ${t.type || 'success'}`}>
        <div style={{ flex: 1, fontSize: '13px', fontWeight: 500 }}>{t.message}</div>
        <button
          onClick={() => onRemove(t.id)}
          style={{
            background: 'none', border: 'none', cursor: 'pointer',
            color: 'var(--text-dim)', fontSize: '16px', padding: 0, lineHeight: 1,
          }}
          aria-label="Dismiss"
        >×</button>
      </div>
    ))}
  </div>
);
