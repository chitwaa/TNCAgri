import React, { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import api from '../../services/api.js';

const ROLES = [
  { id: 'farm_owner',  label: 'Farm Owner' },
  { id: 'manager',     label: 'Farm Manager' },
  { id: 'agronomist',  label: 'Agronomist' },
  { id: 'accountant',  label: 'Accountant' },
  { id: 'worker',      label: 'Worker' },
];

const Field = ({ label, children, hint }) => (
  <div style={{ marginBottom: '14px' }}>
    <label style={{ display: 'block', fontSize: '13px', fontWeight: 500, color: 'var(--text)', marginBottom: '5px' }}>
      {label}
    </label>
    {children}
    {hint && <p style={{ fontSize: '12px', color: 'var(--text-sub)', marginTop: '3px' }}>{hint}</p>}
  </div>
);

export const RequestAccessPage = () => {
  const navigate = useNavigate();
  const [step, setStep]           = useState('form');
  const [submitting, setSubmitting] = useState(false);
  const [error, setError]         = useState('');
  const [form, setForm]           = useState({
    name: '', email: '', phone: '', password: '', confirmPassword: '',
    requested_role: 'worker', organization: '',
  });

  const set = (k, v) => setForm(f => ({ ...f, [k]: v }));

  const handleSubmit = async (e) => {
    e.preventDefault();
    setError('');
    if (form.password !== form.confirmPassword) {
      setError('Passwords do not match.');
      return;
    }
    if (form.password.length < 6) {
      setError('Password must be at least 6 characters.');
      return;
    }
    setSubmitting(true);
    try {
      await api.post('/auth/register-request', {
        name: form.name,
        email: form.email,
        phone: form.phone || undefined,
        password: form.password,
        requested_role: form.requested_role,
        organization: form.organization || undefined,
      });
      setStep('success');
    } catch (err) {
      setError(err.message || 'Failed to submit. Please try again.');
    } finally {
      setSubmitting(false);
    }
  };

  if (step === 'success') {
    return (
      <div style={{
        minHeight: '100vh', background: 'var(--bg)',
        display: 'flex', alignItems: 'center', justifyContent: 'center', padding: '24px',
      }}>
        <div style={{
          background: 'var(--surface)', border: '1px solid var(--border)',
          borderRadius: '14px', padding: '48px 36px', maxWidth: '400px', width: '100%',
          textAlign: 'center',
        }}>
          <div style={{ fontSize: '36px', marginBottom: '16px' }}>✓</div>
          <h2 style={{ fontSize: '18px', fontWeight: 600, marginBottom: '10px' }}>Request submitted</h2>
          <p style={{ fontSize: '14px', color: 'var(--text-sub)', lineHeight: 1.7, marginBottom: '24px' }}>
            Your account request is awaiting administrator approval.
            You will be able to sign in once your account is activated.
          </p>
          <button
            className="btn btn-primary"
            style={{ width: '100%', padding: '10px' }}
            onClick={() => navigate('/login')}
          >
            Back to sign in
          </button>
        </div>
      </div>
    );
  }

  return (
    <div style={{
      minHeight: '100vh', background: 'var(--bg)',
      display: 'flex', alignItems: 'center', justifyContent: 'center', padding: '24px',
    }}>
      <div style={{ width: '100%', maxWidth: '420px' }}>

        {/* Header */}
        <div style={{ textAlign: 'center', marginBottom: '28px' }}>
          <div style={{
            width: '44px', height: '44px', background: 'var(--accent)', borderRadius: '12px',
            display: 'inline-flex', alignItems: 'center', justifyContent: 'center',
            fontSize: '20px', marginBottom: '14px', color: '#fff',
          }}>🌱</div>
          <h1 style={{ fontSize: '20px', fontWeight: 600, letterSpacing: '-0.02em', marginBottom: '4px' }}>
            Request access
          </h1>
          <p style={{ fontSize: '14px', color: 'var(--text-sub)' }}>
            Submit your details for administrator review
          </p>
        </div>

        {/* Error */}
        {error && (
          <div style={{
            background: 'var(--red-bg)', border: '1px solid var(--red-border)',
            color: 'var(--red-text)', borderRadius: '8px',
            padding: '10px 14px', fontSize: '13px', marginBottom: '16px', lineHeight: 1.5,
          }}>
            {error}
          </div>
        )}

        {/* Form card */}
        <div style={{
          background: 'var(--surface)', border: '1px solid var(--border)',
          borderRadius: '14px', padding: '24px 28px',
        }}>
          <form onSubmit={handleSubmit} noValidate>
            <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '12px', marginBottom: '14px' }}>
              <div>
                <label style={{ display: 'block', fontSize: '13px', fontWeight: 500, marginBottom: '5px' }}>
                  Full name
                </label>
                <input className="form-control" value={form.name}
                  onChange={e => set('name', e.target.value)} required />
              </div>
              <div>
                <label style={{ display: 'block', fontSize: '13px', fontWeight: 500, marginBottom: '5px' }}>
                  Phone
                </label>
                <input className="form-control" value={form.phone}
                  onChange={e => set('phone', e.target.value)} placeholder="Optional" />
              </div>
            </div>

            <Field label="Email address">
              <input type="email" className="form-control" value={form.email}
                onChange={e => set('email', e.target.value)} required />
            </Field>

            <Field
              label="Requested role"
              hint="Your actual role will be confirmed by the administrator."
            >
              <select className="form-control" value={form.requested_role}
                onChange={e => set('requested_role', e.target.value)}>
                {ROLES.map(r => <option key={r.id} value={r.id}>{r.label}</option>)}
              </select>
            </Field>

            <Field label="Organization or farm name">
              <input className="form-control" value={form.organization}
                onChange={e => set('organization', e.target.value)} placeholder="Optional" />
            </Field>

            <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '12px', marginBottom: '20px' }}>
              <div>
                <label style={{ display: 'block', fontSize: '13px', fontWeight: 500, marginBottom: '5px' }}>
                  Password
                </label>
                <input type="password" className="form-control" value={form.password}
                  onChange={e => set('password', e.target.value)}
                  placeholder="Min 6 chars" required />
              </div>
              <div>
                <label style={{ display: 'block', fontSize: '13px', fontWeight: 500, marginBottom: '5px' }}>
                  Confirm password
                </label>
                <input type="password" className="form-control" value={form.confirmPassword}
                  onChange={e => set('confirmPassword', e.target.value)} required />
              </div>
            </div>

            <button
              type="submit"
              disabled={submitting}
              style={{
                width: '100%', padding: '10px',
                background: 'var(--accent)', color: '#fff',
                border: '1px solid var(--accent)', borderRadius: '8px',
                fontSize: '14px', fontWeight: 500,
                cursor: submitting ? 'not-allowed' : 'pointer',
                opacity: submitting ? 0.6 : 1,
              }}
            >
              {submitting ? 'Submitting...' : 'Submit request'}
            </button>
          </form>
        </div>

        <p style={{ textAlign: 'center', fontSize: '13px', color: 'var(--text-sub)', marginTop: '16px' }}>
          Already have an account?{' '}
          <button
            onClick={() => navigate('/login')}
            style={{
              background: 'none', border: 'none', cursor: 'pointer',
              color: 'var(--accent)', fontWeight: 500, fontSize: '13px', padding: 0,
            }}
          >
            Sign in
          </button>
        </p>
      </div>
    </div>
  );
};

export default RequestAccessPage;
