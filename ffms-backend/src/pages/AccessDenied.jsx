import React from 'react';
import { useNavigate } from 'react-router-dom';

export const AccessDenied = () => {
  const navigate = useNavigate();
  return (
    <div style={{
      display: 'flex', flexDirection: 'column', alignItems: 'center',
      justifyContent: 'center', minHeight: '50vh', textAlign: 'center',
      padding: '40px 24px',
    }}>
      <div style={{
        width: '64px', height: '64px', borderRadius: '50%',
        background: 'var(--red-bg)', display: 'flex',
        alignItems: 'center', justifyContent: 'center',
        fontSize: '28px', marginBottom: '16px',
      }}>🚫</div>
      <h2 style={{ fontSize: '20px', fontWeight: 800, marginBottom: '8px' }}>Access Denied</h2>
      <p style={{ color: 'var(--text-sub)', fontSize: '14px', maxWidth: '360px', marginBottom: '24px', lineHeight: 1.6 }}>
        You don't have permission to view this page. Contact your administrator if you believe this is an error.
      </p>
      <button className="btn btn-primary" onClick={() => navigate('/dashboard')}>
        Back to Dashboard
      </button>
    </div>
  );
};

export default AccessDenied;
