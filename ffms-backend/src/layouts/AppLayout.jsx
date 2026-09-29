import React from 'react';
import { Outlet } from 'react-router-dom';
import { Sidebar } from '../components/common/Sidebar.jsx';
import { Topbar } from '../components/common/Topbar.jsx';
import { ToastContainer } from '../components/common/CommonUI.jsx';
import { useAuth } from '../context/AuthContext.jsx';

export const AppLayout = () => {
  const { toasts, removeToast } = useAuth();

  return (
    <div className="app-shell">
      <Sidebar />
      <div className="main-area">
        <Topbar />
        <main className="page-body">
          <Outlet />
        </main>
      </div>
      <ToastContainer toasts={toasts} onRemove={removeToast} />
    </div>
  );
};

export default AppLayout;
