import React, { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useAuth } from '../../context/AuthContext.jsx';

const ROLE_LABELS = {
  admin: 'Administrator', farm_owner: 'Farm Owner', manager: 'Farm Manager',
  agronomist: 'Agronomist', worker: 'Worker', accountant: 'Accountant',
};

const Row = ({ label, value }) => (
  <div style={{
    display: 'flex', justifyContent: 'space-between', alignItems: 'center',
    padding: '9px 0', borderBottom: '1px solid var(--border-sub)', fontSize: '13.5px',
  }}>
    <span style={{ color: 'var(--text-sub)' }}>{label}</span>
    <span style={{ fontWeight: 500 }}>{value}</span>
  </div>
);

export const SettingsPage = () => {
  const { user, role, farms, activeFarm, logout } = useAuth();
  const navigate = useNavigate();
  const [confirming, setConfirming] = useState(false);

  const handleLogout = () => {
    logout();
    navigate('/login', { replace: true });
  };

  return (
    <div>
      <div className="page-header">
        <div className="page-header-left">
          <h1 className="page-title">Settings</h1>
          <p className="page-subtitle">Account information and farm access</p>
        </div>
      </div>

      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(300px, 1fr))', gap: '16px', maxWidth: '860px' }}>

        {/* Profile */}
        <div className="card">
          <div className="card-header">
            <div className="card-header-title">Profile</div>
          </div>
          <div className="card-body">
            <div style={{ display: 'flex', alignItems: 'center', gap: '14px', marginBottom: '20px' }}>
              <div style={{
                width: '48px', height: '48px', borderRadius: '50%',
                background: 'var(--accent)', color: '#fff',
                display: 'flex', alignItems: 'center', justifyContent: 'center',
                fontSize: '18px', fontWeight: 600, flexShrink: 0,
              }}>
                {user?.name ? user.name.charAt(0).toUpperCase() : 'U'}
              </div>
              <div>
                <div style={{ fontWeight: 600, fontSize: '15px', lineHeight: 1.3 }}>{user?.name || 'User'}</div>
                <div style={{ fontSize: '13px', color: 'var(--text-sub)', marginTop: '1px' }}>{user?.email}</div>
              </div>
            </div>

            <Row label="Role"           value={ROLE_LABELS[role] || role} />
            <Row label="User ID"        value={`#${user?.id}`} />
            <Row label="Account status" value="Active" />

            <div style={{ marginTop: '20px' }}>
              {!confirming ? (
                <button
                  className="btn btn-danger"
                  style={{ width: '100%' }}
                  onClick={() => setConfirming(true)}
                >
                  Sign out
                </button>
              ) : (
                <div style={{ display: 'flex', gap: '8px' }}>
                  <button
                    className="btn btn-secondary"
                    style={{ flex: 1 }}
                    onClick={() => setConfirming(false)}
                  >
                    Cancel
                  </button>
                  <button
                    className="btn btn-danger"
                    style={{ flex: 1 }}
                    onClick={handleLogout}
                  >
                    Confirm sign out
                  </button>
                </div>
              )}
            </div>
          </div>
        </div>

        {/* Farm access */}
        <div className="card">
          <div className="card-header">
            <div className="card-header-title">Farm access</div>
            {farms.length > 0 && (
              <button className="btn btn-secondary btn-sm" onClick={() => navigate('/farms')}>
                Manage
              </button>
            )}
          </div>
          <div className="card-body">
            {farms.length === 0 ? (
              <p style={{ fontSize: '13.5px', color: 'var(--text-sub)' }}>
                No farms are assigned to your account.
              </p>
            ) : (
              <div style={{ display: 'flex', flexDirection: 'column', gap: '6px' }}>
                {farms.map(f => {
                  const isActive = f.id === activeFarm?.id;
                  return (
                    <div key={f.id} style={{
                      display: 'flex', alignItems: 'center', justifyContent: 'space-between',
                      padding: '9px 12px', borderRadius: '8px', fontSize: '13.5px',
                      background: isActive ? 'var(--accent-light)' : 'var(--surface2)',
                      border: `1px solid ${isActive ? 'var(--accent-mid)' : 'var(--border)'}`,
                    }}>
                      <div>
                        <div style={{ fontWeight: 500 }}>{f.name}</div>
                        {f.location && (
                          <div style={{ fontSize: '12px', color: 'var(--text-sub)', marginTop: '1px' }}>
                            {f.location}
                          </div>
                        )}
                      </div>
                      {isActive && (
                        <span style={{
                          fontSize: '11px', fontWeight: 600, padding: '2px 8px',
                          background: 'var(--accent)', color: '#fff', borderRadius: '999px',
                        }}>
                          Active
                        </span>
                      )}
                    </div>
                  );
                })}
              </div>
            )}
          </div>
        </div>

        {/* System info */}
        <div className="card">
          <div className="card-header">
            <div className="card-header-title">System</div>
          </div>
          <div className="card-body">
            <Row label="Platform" value="FFMS" />
            <Row label="Version"  value="2.0" />
            <Row label="Database" value="MySQL" />
            <Row label="Backend"  value="PHP REST API" />
            <Row label="Frontend" value="React" />
            <Row label="Auth"     value="JWT" />
          </div>
        </div>

      </div>
    </div>
  );
};

export default SettingsPage;
