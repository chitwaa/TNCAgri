import React, { useState, useEffect } from 'react';
import { useNavigate, useLocation } from 'react-router-dom';
import { useAuth } from '../../context/AuthContext.jsx';

const ROLE_LABELS = {
  admin:      'Administrator',
  farm_owner: 'Farm Owner',
  manager:    'Manager',
  agronomist: 'Agronomist',
  worker:     'Worker',
  accountant: 'Accountant',
};

// SVG icons as inline components clean, consistent, no emoji noise
const Icon = ({ d, size = 16 }) => (
  <svg width={size} height={size} viewBox="0 0 24 24" fill="none"
    stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round"
    style={{ flexShrink: 0 }}>
    <path d={d} />
  </svg>
);

// Icon paths
const ICONS = {
  dashboard:   'M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z M9 22V12h6v10',
  farms:       'M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z',
  fields:      'M3 3h18v18H3z M3 9h18 M3 15h18 M9 3v18 M15 3v18',
  crops:       'M12 22V12 M5 3a7 7 0 0 0 7 7 M19 3a7 7 0 0 1-7 7',
  livestock:   'M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z',
  harvest:     'M12 22V8 M5 12l7-4 7 4 M5 17l7-4 7 4',
  irrigation:  'M12 2L12 12 M12 12C12 17 7 20 7 20 M12 12C12 17 17 20 17 20',
  inventory:   'M3 9h18v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V9z M3 9l2.45-4.9A2 2 0 0 1 7.24 3h9.52a2 2 0 0 1 1.8 1.1L21 9',
  equipment:   'M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z',
  labour:      'M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2 M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8z M23 21v-2a4 4 0 0 0-3-3.87 M16 3.13a4 4 0 0 1 0 7.75',
  pest:        'M12 22s-8-4.5-8-11.8A8 8 0 0 1 12 2a8 8 0 0 1 8 8.2c0 7.3-8 11.8-8 11.8z',
  weather:     'M18 10h-1.26A8 8 0 1 0 9 20h9a5 5 0 0 0 0-10z',
  customers:   'M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2 M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8z M23 21v-2a4 4 0 0 0-3-3.87 M16 3.13a4 4 0 0 1 0 7.75',
  sales:       'M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z',
  suppliers:   'M16 16l3-8 3 8-6.7-4.5-2 1.3 2-1.3L10 8 13 16l3-4 3 4z',
  procurement: 'M9 14l6-6 M14 14l-5-5 M3 17l1-4 10-9 4 4-10 9-4 1z',
  warehouses:  'M3 9h18v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V9z M3 9l2.45-4.9A2 2 0 0 1 7.24 3h9.52a2 2 0 0 1 1.8 1.1L21 9',
  finance:     'M12 2v20 M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6',
  reports:     'M18 20V10 M12 20V4 M6 20v-6',
  predictions: 'M22 11.08V12a10 10 0 1 1-5.93-9.14 M22 4L12 14.01l-3-3',
  notifications: 'M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9 M13.73 21a2 2 0 0 1-3.46 0',
  users:       'M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2 M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8z M23 21v-2a4 4 0 0 0-3-3.87 M16 3.13a4 4 0 0 1 0 7.75',
  requests:    'M3 15l9-9 9 9 M9 21V9h6v12',
  audit:       'M12 22s-8-4.5-8-11.8A8 8 0 0 1 12 2a8 8 0 0 1 8 8.2c0 7.3-8 11.8-8 11.8z M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3 M12 17h.01',
  settings:    'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6z M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z',
  signout:     'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4 M16 17l5-5-5-5 M21 12H9',
};

const NAV_GROUPS = [
  {
    label: 'Overview',
    items: [
      { id: 'dashboard', path: '/dashboard', label: 'Dashboard', icon: 'dashboard', roles: ['*'] },
    ],
  },
  {
    label: 'Farm',
    items: [
      { id: 'farms',  path: '/farms',  label: 'Farms',  icon: 'farms',  roles: ['admin','farm_owner','manager','agronomist'] },
      { id: 'fields', path: '/fields', label: 'Fields', icon: 'fields', roles: ['admin','farm_owner','manager','agronomist'] },
    ],
  },
  {
    label: 'Production',
    items: [
      { id: 'crops',     path: '/crops',     label: 'Crops',     icon: 'crops',    roles: ['admin','farm_owner','manager','agronomist','worker'] },
      { id: 'livestock', path: '/livestock', label: 'Livestock', icon: 'livestock',roles: ['admin','farm_owner','manager'] },
      { id: 'harvest',   path: '/harvest',   label: 'Harvest',   icon: 'harvest',  roles: ['admin','farm_owner','manager','agronomist'] },
    ],
  },
  {
    label: 'Operations',
    items: [
      { id: 'irrigation', path: '/irrigation', label: 'Irrigation', icon: 'irrigation', roles: ['admin','farm_owner','manager','agronomist','worker'] },
      { id: 'inventory',  path: '/inventory',  label: 'Inventory',  icon: 'inventory',  roles: ['admin','farm_owner','manager','worker'] },
      { id: 'equipment',  path: '/equipment',  label: 'Equipment',  icon: 'equipment',  roles: ['admin','farm_owner','manager'] },
      { id: 'labour',     path: '/labour',     label: 'Labour',     icon: 'labour',     roles: ['admin','farm_owner','manager','worker'] },
    ],
  },
  {
    label: 'Crop Health',
    items: [
      { id: 'pest-disease', path: '/pest-disease', label: 'Pest and Disease', icon: 'pest',    roles: ['admin','farm_owner','manager','agronomist'] },
      { id: 'weather',      path: '/weather',      label: 'Weather',          icon: 'weather', roles: ['admin','farm_owner','manager','agronomist','worker'] },
    ],
  },
  {
    label: 'Business',
    items: [
      { id: 'customers',   path: '/customers',   label: 'Customers',   icon: 'customers',   roles: ['admin','farm_owner','accountant'] },
      { id: 'sales',       path: '/sales',       label: 'Sales',       icon: 'sales',       roles: ['admin','farm_owner','accountant','manager'] },
      { id: 'suppliers',   path: '/suppliers',   label: 'Suppliers',   icon: 'suppliers',   roles: ['admin','farm_owner','accountant'] },
      { id: 'procurement', path: '/procurement', label: 'Procurement', icon: 'procurement', roles: ['admin','farm_owner','accountant','manager'] },
      { id: 'warehouses',  path: '/warehouses',  label: 'Storage',     icon: 'warehouses',  roles: ['admin','farm_owner','manager'] },
      { id: 'finance',     path: '/finance',     label: 'Finance',     icon: 'finance',     roles: ['admin','farm_owner','accountant'] },
    ],
  },
  {
    label: 'Insights',
    items: [
      { id: 'reports',     path: '/reports',     label: 'Reports',     icon: 'reports',     roles: ['admin','farm_owner','manager','agronomist','accountant'] },
      { id: 'predictions', path: '/predictions', label: 'Predictions', icon: 'predictions', roles: ['admin','farm_owner','manager','agronomist'] },
    ],
  },
  {
    label: 'System',
    items: [
      { id: 'notifications',   path: '/notifications',   label: 'Notifications',   icon: 'notifications', roles: ['*'] },
      { id: 'users',           path: '/users',           label: 'Users',           icon: 'users',         roles: ['admin'] },
      { id: 'account-requests',path: '/account-requests',label: 'Account Requests',icon: 'requests',      roles: ['admin'] },
      { id: 'audit-logs',      path: '/audit-logs',      label: 'Audit Logs',      icon: 'audit',         roles: ['admin'] },
      { id: 'settings',        path: '/settings',        label: 'Settings',        icon: 'settings',      roles: ['*'] },
    ],
  },
];

export const Sidebar = () => {
  const { user, role, logout } = useAuth();
  const navigate  = useNavigate();
  const location  = useLocation();

  const [collapsed, setCollapsed] = useState(() => window.innerWidth < 1100);
  const [mobileOpen, setMobileOpen] = useState(false);

  const currentPath = '/' + location.pathname.replace(/^\//, '').split('/')[0];

  useEffect(() => { setMobileOpen(false); }, [location.pathname]);
  useEffect(() => {
    const onResize = () => { if (window.innerWidth >= 1100) setMobileOpen(false); };
    window.addEventListener('resize', onResize);
    return () => window.removeEventListener('resize', onResize);
  }, []);

  const canView = (roles) => {
    if (!roles || roles.includes('*')) return true;
    return roles.includes(role || 'worker');
  };

  const cls = ['sidebar'];
  if (collapsed && window.innerWidth >= 1100) cls.push('collapsed');
  if (mobileOpen) cls.push('mobile-open');

  return (
    <>
      {mobileOpen && (
        <div
          style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.35)', zIndex: 49 }}
          onClick={() => setMobileOpen(false)}
        />
      )}

      <aside className={cls.join(' ')}>
        {/* Head */}
        <div className="sidebar-head">
          <div style={{
            width: '28px', height: '28px', background: 'var(--sb-active)',
            borderRadius: '7px', display: 'flex', alignItems: 'center',
            justifyContent: 'center', flexShrink: 0,
          }}>
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#fff"
              strokeWidth="2" strokeLinecap="round" strokeLinejoin="round">
              <path d="M12 22V12 M5 3a7 7 0 0 0 7 7 M19 3a7 7 0 0 1-7 7" />
            </svg>
          </div>
          <span className="sidebar-wordmark">FFMS</span>
          <button
            className="sidebar-toggle"
            onClick={() => setCollapsed(c => !c)}
            title={collapsed ? 'Expand' : 'Collapse'}
          >
            {collapsed ? '›' : '‹'}
          </button>
        </div>

        {/* Nav */}
        <nav className="sidebar-nav">
          {NAV_GROUPS.map((group, gi) => {
            const visible = group.items.filter(i => canView(i.roles));
            if (!visible.length) return null;
            return (
              <div key={gi} className="nav-section">
                <div className="nav-section-label">{group.label}</div>
                {visible.map(item => (
                  <div
                    key={item.id}
                    className={`nav-item ${currentPath === item.path ? 'active' : ''}`}
                    onClick={() => navigate(item.path)}
                    title={collapsed ? item.label : undefined}
                    role="button"
                    tabIndex={0}
                    onKeyDown={e => e.key === 'Enter' && navigate(item.path)}
                  >
                    <span className="nav-icon">
                      <Icon d={ICONS[item.icon] || ICONS.dashboard} size={15} />
                    </span>
                    <span className="nav-label">{item.label}</span>
                  </div>
                ))}
              </div>
            );
          })}
        </nav>

        {/* Footer */}
        <div className="sidebar-footer">
          {user && (
            <div className="sidebar-user">
              <div className="sidebar-avatar">
                {user.name ? user.name.charAt(0).toUpperCase() : 'U'}
              </div>
              <div className="sidebar-user-info">
                <div className="sidebar-user-name">{user.name}</div>
                <div className="sidebar-user-role">{ROLE_LABELS[role] || role}</div>
              </div>
            </div>
          )}
          <button className="sidebar-signout" onClick={logout}>
            <span className="nav-icon">
              <Icon d={ICONS.signout} size={14} />
            </span>
            <span>Sign out</span>
          </button>
        </div>
      </aside>

      <button id="sidebar-mobile-toggle" style={{ display: 'none' }}
        onClick={() => setMobileOpen(o => !o)} />
    </>
  );
};

export default Sidebar;
