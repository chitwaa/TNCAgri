import React, { createContext, useContext, useState, useEffect } from 'react';
import api from '../services/api.js';

const AuthContext = createContext(null);

export const AuthProvider = ({ children }) => {
  const [user, setUser]           = useState(null);
  const [farms, setFarms]         = useState([]);
  const [activeFarm, setActiveFarm] = useState(null);
  const [loading, setLoading]     = useState(true);
  const [toasts, setToasts]       = useState([]);

  // ── Toast helpers ──────────────────────────────────────────────────────
  const addToast = (message, type = 'success') => {
    const id = Date.now() + Math.random();
    setToasts(prev => [...prev, { id, message, type }]);
    setTimeout(() => setToasts(prev => prev.filter(t => t.id !== id)), 4500);
  };

  const removeToast = (id) => setToasts(prev => prev.filter(t => t.id !== id));

  // ── Load farms helper ──────────────────────────────────────────────────
  const loadFarms = async () => {
    try {
      const list = await api.get('/farms');
      setFarms(list || []);
      if (list && list.length > 0) {
        const savedId = localStorage.getItem('ffms_active_farm_id');
        const found = list.find(f => String(f.id) === String(savedId));
        setActiveFarm(found || list[0]);
      }
      return list || [];
    } catch {
      return [];
    }
  };

  // ── Session restore on mount ───────────────────────────────────────────
  useEffect(() => {
    const init = async () => {
      if (!api.getToken()) { setLoading(false); return; }
      try {
        const userData = await api.get('/auth/me');
        // If the account is pending or suspended, clear session immediately
        if (userData.active === 0 || userData.status === 'pending' || userData.status === 'suspended') {
          api.setToken(null);
          setLoading(false);
          return;
        }
        setUser(userData);
        await loadFarms();
      } catch {
        api.setToken(null);
        setUser(null);
      } finally {
        setLoading(false);
      }
    };

    init();

    const onExpired = () => {
      logout();
      addToast('Your session has expired. Please sign in again.', 'warning');
    };
    window.addEventListener('ffms_auth_expired', onExpired);
    return () => window.removeEventListener('ffms_auth_expired', onExpired);
  }, []);

  // ── Login ──────────────────────────────────────────────────────────────
  const login = async (email, password) => {
    try {
      const res = await api.post('/auth/login', { email, password });
      api.setToken(res.token);
      setUser(res.user);
      const farmList = await loadFarms();
      if (farmList.length > 0) {
        localStorage.setItem('ffms_active_farm_id', farmList[0].id);
      }
      addToast(`Welcome back, ${res.user.name}!`, 'success');
      return res.user;
    } catch (err) {
      throw err;
    }
  };

  // ── Register (request access) account starts as pending ─────────────
  const register = async (payload) => {
    // payload: { name, email, phone, password, requested_role, organization, reason }
    const res = await api.post('/auth/register-request', payload);
    return res;
  };

  // ── Logout ─────────────────────────────────────────────────────────────
  const logout = () => {
    try { api.post('/auth/logout', {}); } catch {}
    api.setToken(null);
    setUser(null);
    setActiveFarm(null);
    setFarms([]);
    localStorage.removeItem('ffms_active_farm_id');
  };

  // ── Switch active farm ─────────────────────────────────────────────────
  const switchFarm = (farmId) => {
    const found = farms.find(f => String(f.id) === String(farmId));
    if (found) {
      setActiveFarm(found);
      localStorage.setItem('ffms_active_farm_id', found.id);
      addToast(`Switched to: ${found.name}`, 'info');
    }
  };

  return (
    <AuthContext.Provider value={{
      user,
      role: user?.role,
      isAuthenticated: !!user,
      farms,
      activeFarm,
      switchFarm,
      login,
      register,
      logout,
      loading,
      toasts,
      addToast,
      removeToast,
    }}>
      {children}
    </AuthContext.Provider>
  );
};

export const useAuth = () => {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error('useAuth must be used within AuthProvider');
  return ctx;
};

export default AuthContext;
