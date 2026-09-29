import React, { useState, useEffect } from 'react';
import { useNavigate, useLocation } from 'react-router-dom';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';

const PAGE_LABELS = {
  '/dashboard':        'Dashboard',
  '/farms':            'Farms',
  '/fields':           'Fields',
  '/crops':            'Crops',
  '/predictions':      'Yield Predictions',
  '/irrigation':       'Irrigation',
  '/pest-disease':     'Pest and Disease',
  '/weather':          'Weather',
  '/harvest':          'Harvest',
  '/livestock':        'Livestock',
  '/inventory':        'Inventory',
  '/equipment':        'Equipment',
  '/labour':           'Labour',
  '/warehouses':       'Storage',
  '/sales':            'Sales',
  '/customers':        'Customers',
  '/finance':          'Finance',
  '/suppliers':        'Suppliers',
  '/procurement':      'Procurement',
  '/reports':          'Reports',
  '/notifications':    'Notifications',
  '/audit-logs':       'Audit Logs',
  '/users':            'Users',
  '/account-requests': 'Account Requests',
  '/settings':         'Settings',
};

const SECTION_LABELS = {
  '/farms': 'Farm', '/fields': 'Farm',
  '/crops': 'Production', '/livestock': 'Production', '/harvest': 'Production',
  '/irrigation': 'Operations', '/inventory': 'Operations',
  '/equipment': 'Operations', '/labour': 'Operations',
  '/pest-disease': 'Crop Health', '/weather': 'Crop Health',
  '/customers': 'Business', '/sales': 'Business',
  '/suppliers': 'Business', '/procurement': 'Business',
  '/warehouses': 'Business', '/finance': 'Business',
  '/reports': 'Insights', '/predictions': 'Insights',
  '/notifications': 'System', '/users': 'System',
  '/account-requests': 'System', '/audit-logs': 'System', '/settings': 'System',
};

const ROLE_LABELS = {
  admin: 'Administrator', farm_owner: 'Farm Owner', manager: 'Manager',
  agronomist: 'Agronomist', worker: 'Worker', accountant: 'Accountant',
};

// Small inline SVG icon
const Ico = ({ path, size = 15 }) => (
  <svg width={size} height={size} viewBox="0 0 24 24" fill="none"
    stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
    <path d={path} />
  </svg>
);

export const Topbar = () => {
  const { user, role, farms, activeFarm, switchFarm } = useAuth();
  const navigate  = useNavigate();
  const location  = useLocation();
  const [unread, setUnread]     = useState(0);
  const [theme, setTheme]       = useState(() => localStorage.getItem('ffms_theme') || 'light');

  const currentPath = '/' + location.pathname.replace(/^\//, '').split('/')[0];
  const pageLabel   = PAGE_LABELS[currentPath] || 'FFMS';
  const section     = SECTION_LABELS[currentPath];

  useEffect(() => {
    document.documentElement.setAttribute('data-theme', theme);
    localStorage.setItem('ffms_theme', theme);
  }, [theme]);

  useEffect(() => {
    if (!user) return;
    const load = async () => {
      try {
        const res = await api.get('/notifications');
        setUnread(res?.unread_count || 0);
      } catch {}
    };
    load();
    const iv = setInterval(load, 30000);
    return () => clearInterval(iv);
  }, [user]);

  return (
    <header className="topbar">
      {/* Breadcrumb */}
      <nav className="topbar-crumb" aria-label="Breadcrumb">
        <span>FFMS</span>
        {section && (
          <>
            <span className="topbar-crumb-sep">›</span>
            <span>{section}</span>
          </>
        )}
        <span className="topbar-crumb-sep">›</span>
        <span className="topbar-crumb-page">{pageLabel}</span>
      </nav>

      {/* Right controls */}
      <div className="topbar-right">
        {/* Farm selector */}
        {farms && farms.length > 0 && (
          <div className="farm-pill">
            <Ico path="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z" size={13} />
            <select
              value={activeFarm?.id || ''}
              onChange={e => switchFarm(e.target.value)}
              aria-label="Active farm"
            >
              {farms.map(f => (
                <option key={f.id} value={f.id}>{f.name}</option>
              ))}
            </select>
          </div>
        )}

        {/* Theme toggle */}
        <button
          className="tb-btn"
          onClick={() => setTheme(t => t === 'light' ? 'dark' : 'light')}
          title="Toggle theme"
          aria-label="Toggle dark or light mode"
        >
          {theme === 'light'
            ? <Ico path="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z" />
            : <Ico path="M12 1v2 M12 21v2 M4.22 4.22l1.42 1.42 M18.36 18.36l1.42 1.42 M1 12h2 M21 12h2 M4.22 19.78l1.42-1.42 M18.36 5.64l1.42-1.42 M12 5a7 7 0 1 0 0 14A7 7 0 0 0 12 5z" />
          }
        </button>

        {/* Notifications */}
        <button
          className="tb-btn"
          onClick={() => navigate('/notifications')}
          title="Notifications"
          aria-label="Open notifications"
        >
          <Ico path="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9 M13.73 21a2 2 0 0 1-3.46 0" />
          {unread > 0 && (
            unread > 9
              ? <span className="notif-count">{unread > 99 ? '99' : unread}</span>
              : <span className="notif-dot" />
          )}
        </button>

        {/* User */}
        <div
          className="tb-user"
          onClick={() => navigate('/settings')}
          role="button"
          tabIndex={0}
          onKeyDown={e => e.key === 'Enter' && navigate('/settings')}
          title="Account settings"
        >
          <div className="tb-avatar">
            {user?.name ? user.name.charAt(0).toUpperCase() : 'U'}
          </div>
          <div>
            <div className="tb-user-name">{user?.name || 'User'}</div>
            <div className="tb-user-role">{ROLE_LABELS[role] || role}</div>
          </div>
        </div>
      </div>
    </header>
  );
};

export default Topbar;
