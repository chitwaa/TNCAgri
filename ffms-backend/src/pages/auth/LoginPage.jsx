import React, { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useAuth } from '../../context/AuthContext.jsx';

export const LoginPage = () => {
  const { login } = useAuth();
  const navigate = useNavigate();
  const [email, setEmail]         = useState('');
  const [password, setPassword]   = useState('');
  const [showPw, setShowPw]       = useState(false);
  const [error, setError]         = useState('');
  const [submitting, setSubmitting] = useState(false);

  const handleSubmit = async (e) => {
    e.preventDefault();
    if (!email.trim() || !password) {
      setError('Please enter your email and password.');
      return;
    }
    setError('');
    setSubmitting(true);
    try {
      await login(email.trim(), password);
      navigate('/dashboard', { replace: true });
    } catch (err) {
      setError(err.message || 'Incorrect email or password.');
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div style={{
      minHeight: '100vh',
      background: 'var(--bg)',
      display: 'flex',
      alignItems: 'center',
      justifyContent: 'center',
      padding: '24px',
    }}>
      <div style={{ width: '100%', maxWidth: '360px' }}>

        {/* Logo + wordmark */}
        <div style={{ textAlign: 'center', marginBottom: '36px' }}>
          <div style={{
            width: '44px',
            height: '44px',
            background: 'var(--accent)',
            borderRadius: '12px',
            display: 'inline-flex',
            alignItems: 'center',
            justifyContent: 'center',
            fontSize: '20px',
            marginBottom: '14px',
            color: '#fff',
          }}>
            🌱
          </div>
          <h1 style={{
            fontSize: '22px',
            fontWeight: '600',
            letterSpacing: '-0.02em',
            color: 'var(--text)',
            marginBottom: '4px',
          }}>
            FFMS
          </h1>
          <p style={{ fontSize: '14px', color: 'var(--text-sub)', fontWeight: 400 }}>
            Farm Management Portal
          </p>
        </div>

        {/* Error */}
        {error && (
          <div style={{
            background: 'var(--red-bg)',
            border: '1px solid var(--red-border)',
            color: 'var(--red-text)',
            borderRadius: '8px',
            padding: '10px 14px',
            fontSize: '13px',
            marginBottom: '16px',
            lineHeight: 1.5,
          }}>
            {error}
          </div>
        )}

        {/* Form card */}
        <div style={{
          background: 'var(--surface)',
          border: '1px solid var(--border)',
          borderRadius: '14px',
          padding: '28px 28px 24px',
        }}>
          <form onSubmit={handleSubmit} noValidate>
            <div style={{ marginBottom: '14px' }}>
              <label htmlFor="em" style={{
                display: 'block',
                fontSize: '13px',
                fontWeight: '500',
                color: 'var(--text)',
                marginBottom: '6px',
              }}>
                Email
              </label>
              <input
                id="em"
                type="email"
                className="form-control"
                value={email}
                onChange={e => setEmail(e.target.value)}
                placeholder="your@email.com"
                autoComplete="email"
                autoFocus
                required
              />
            </div>

            <div style={{ marginBottom: '20px' }}>
              <label htmlFor="pw" style={{
                display: 'block',
                fontSize: '13px',
                fontWeight: '500',
                color: 'var(--text)',
                marginBottom: '6px',
              }}>
                Password
              </label>
              <div style={{ position: 'relative' }}>
                <input
                  id="pw"
                  type={showPw ? 'text' : 'password'}
                  className="form-control"
                  value={password}
                  onChange={e => setPassword(e.target.value)}
                  placeholder="Enter password"
                  autoComplete="current-password"
                  required
                  style={{ paddingRight: '40px' }}
                />
                <button
                  type="button"
                  onClick={() => setShowPw(v => !v)}
                  style={{
                    position: 'absolute', right: '10px', top: '50%',
                    transform: 'translateY(-50%)',
                    background: 'none', border: 'none', cursor: 'pointer',
                    color: 'var(--text-dim)', fontSize: '13px', padding: '2px',
                    lineHeight: 1,
                  }}
                  aria-label={showPw ? 'Hide' : 'Show'}
                  tabIndex={-1}
                >
                  {showPw ? 'Hide' : 'Show'}
                </button>
              </div>
            </div>

            <button
              type="submit"
              disabled={submitting}
              style={{
                width: '100%',
                padding: '10px',
                background: 'var(--accent)',
                color: '#fff',
                border: '1px solid var(--accent)',
                borderRadius: '8px',
                fontSize: '14px',
                fontWeight: '500',
                cursor: submitting ? 'not-allowed' : 'pointer',
                opacity: submitting ? 0.6 : 1,
                transition: 'background 0.15s ease',
              }}
              onMouseOver={e => { if (!submitting) e.currentTarget.style.background = 'var(--accent-hover)'; }}
              onMouseOut={e => { e.currentTarget.style.background = 'var(--accent)'; }}
            >
              {submitting ? 'Signing in...' : 'Sign in'}
            </button>
          </form>
        </div>

        {/* Request access */}
        <p style={{ textAlign: 'center', fontSize: '13px', color: 'var(--text-sub)', marginTop: '18px' }}>
          No account?{' '}
          <button
            onClick={() => navigate('/request-access')}
            style={{
              background: 'none', border: 'none', cursor: 'pointer',
              color: 'var(--accent)', fontWeight: '500', fontSize: '13px',
              padding: 0,
            }}
          >
            Request access
          </button>
        </p>

        <p style={{ textAlign: 'center', fontSize: '11.5px', color: 'var(--text-dim)', marginTop: '10px', lineHeight: 1.6 }}>
          Your role is set by your account.<br />
          Contact your administrator for access changes.
        </p>
      </div>
    </div>
  );
};

export default LoginPage;
