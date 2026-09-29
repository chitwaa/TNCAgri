import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { PageHeader, LoadingSpinner, ErrorState } from '../../components/common/CommonUI.jsx';

const TYPE_META = {
  inventory:   { icon: '📦', color: '#b45309', bg: '#fffbeb' },
  vaccination: { icon: '💉', color: '#0369a1', bg: '#eff6ff' },
  maintenance: { icon: '🔧', color: '#b45309', bg: '#fffbeb' },
  harvest:     { icon: '🌾', color: '#15803d', bg: '#f0fdf4' },
  pest:        { icon: '🐛', color: '#dc2626', bg: '#fef2f2' },
  task:        { icon: '✅', color: '#15803d', bg: '#f0fdf4' },
  system:      { icon: 'ℹ', color: '#2563eb', bg: '#eff6ff' },
};

const NotifItem = ({ n, onMarkRead }) => {
  const meta = TYPE_META[n.type] || TYPE_META.system;
  const isUnread = !n.read_flag;

  return (
    <div style={{
      display: 'flex', alignItems: 'flex-start', gap: '14px',
      padding: '14px 18px',
      background: isUnread ? 'var(--surface2)' : 'transparent',
      borderBottom: '1px solid var(--border)',
      transition: 'background 0.15s',
    }}>
      {/* Icon */}
      <div style={{
        width: '36px', height: '36px', borderRadius: '50%', flexShrink: 0,
        background: meta.bg, display: 'flex', alignItems: 'center',
        justifyContent: 'center', fontSize: '16px',
      }}>
        {meta.icon}
      </div>

      {/* Content */}
      <div style={{ flex: 1, minWidth: 0 }}>
        <div style={{
          fontSize: '13.5px', color: 'var(--text)',
          fontWeight: isUnread ? 600 : 400, lineHeight: 1.5,
        }}>
          {n.message}
        </div>
        <div style={{
          marginTop: '4px', display: 'flex', alignItems: 'center', gap: '10px',
          fontSize: '11.5px', color: 'var(--text-sub)',
        }}>
          <span style={{
            display: 'inline-block', padding: '1px 7px', borderRadius: '999px',
            background: meta.bg, color: meta.color, fontWeight: 600, fontSize: '11px',
            textTransform: 'capitalize',
          }}>
            {n.type}
          </span>
          </div>
      </div>

      {/* Unread dot + action */}
      <div style={{ display: 'flex', alignItems: 'center', gap: '8px', flexShrink: 0 }}>
        {isUnread && (
          <div style={{
            width: '8px', height: '8px', borderRadius: '50%',
            background: '#059669', flexShrink: 0,
          }} />
        )}
        {isUnread && (
          <button className="btn btn-ghost btn-sm" onClick={() => onMarkRead(n.id)}
            style={{ fontSize: '11.5px', color: 'var(--text-sub)' }}>
            Mark read
          </button>
        )}
      </div>
    </div>
  );
};

export const NotificationsPage = () => {
  const { addToast } = useAuth();
  const [notifs, setNotifs]       = useState([]);
  const [unread, setUnread]       = useState(0);
  const [loading, setLoading]     = useState(true);
  const [error, setError]         = useState(null);
  const [filter, setFilter]       = useState('all'); // 'all' | 'unread'

  const load = async () => {
    setLoading(true); setError(null);
    try {
      const res = await api.get('/notifications');
      setNotifs(res.notifications || []);
      setUnread(res.unread_count || 0);
    } catch (err) { setError(err.message || 'Failed to load notifications.'); }
    finally { setLoading(false); }
  };

  useEffect(() => { load(); }, []);

  const markRead = async (id) => {
    try { await api.put(`/notifications/${id}/read`, {}); load(); }
    catch (err) { addToast(err.message || 'Failed to mark as read.', 'error'); }
  };

  const markAllRead = async () => {
    try { await api.post('/notifications/mark-all-read', {}); addToast('All notifications marked as read.', 'success'); load(); }
    catch (err) { addToast(err.message || 'Failed.', 'error'); }
  };

  const displayed = filter === 'unread' ? notifs.filter(n => !n.read_flag) : notifs;

  if (loading) return <LoadingSpinner text="Loading notifications…" />;
  if (error)   return <ErrorState message={error} onRetry={load} />;

  return (
    <div>
      <PageHeader
        title="Notifications"
        subtitle={unread > 0 ? `${unread} unread alert${unread > 1 ? 's' : ''}` : 'All caught up'}
        actions={
          <div style={{ display: 'flex', gap: '8px' }}>
            {unread > 0 && (
              <button className="btn btn-secondary" onClick={markAllRead}>Mark all read</button>
            )}
            <button className="btn btn-secondary" onClick={load}>↻ Refresh</button>
          </div>
        }
      />

      {/* Filter tabs */}
      <div className="tabs">
        <button className={`tab-btn ${filter === 'all' ? 'active' : ''}`} onClick={() => setFilter('all')}>
          All ({notifs.length})
        </button>
        <button className={`tab-btn ${filter === 'unread' ? 'active' : ''}`} onClick={() => setFilter('unread')}>
          Unread ({unread})
        </button>
      </div>

      <div className="card" style={{ overflow: 'hidden' }}>
        {displayed.length === 0 ? (
          <div style={{
            display: 'flex', flexDirection: 'column', alignItems: 'center',
            padding: '48px 24px', gap: '10px', textAlign: 'center',
          }}>
            <div style={{ fontSize: '36px' }}>✅</div>
            <div style={{ fontWeight: 700, fontSize: '15px' }}>
              {filter === 'unread' ? 'No unread notifications' : 'No notifications yet'}
            </div>
            <div style={{ color: 'var(--text-sub)', fontSize: '13px', maxWidth: '320px' }}>
              Notifications are generated automatically when conditions are met in the database:
              low stock, upcoming vaccinations, maintenance reminders, and harvest alerts.
            </div>
          </div>
        ) : (
          displayed.map(n => <NotifItem key={n.id} n={n} onMarkRead={markRead} />)
        )}
      </div>
    </div>
  );
};

export default NotificationsPage;
