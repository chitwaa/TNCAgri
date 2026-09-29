import React from 'react';
import { Routes, Route, Navigate, useLocation } from 'react-router-dom';
import { useAuth } from './context/AuthContext.jsx';
import { canAccessRoute } from './routes/permissions.js';
import AppLayout from './layouts/AppLayout.jsx';
import LoginPage from './pages/auth/LoginPage.jsx';
import RequestAccessPage from './pages/auth/RequestAccessPage.jsx';
import AccessDenied from './pages/AccessDenied.jsx';
import { LoadingSpinner } from './components/common/CommonUI.jsx';

// Pages
import DashboardPage     from './pages/dashboard/DashboardPage.jsx';
import FarmsPage         from './pages/farms/FarmsPage.jsx';
import FieldsPage        from './pages/fields/FieldsPage.jsx';
import CropsPage         from './pages/crops/CropsPage.jsx';
import PredictionsPage   from './pages/predictions/PredictionsPage.jsx';
import IrrigationPage    from './pages/irrigation/IrrigationPage.jsx';
import LivestockPage     from './pages/livestock/LivestockPage.jsx';
import InventoryPage     from './pages/inventory/InventoryPage.jsx';
import EquipmentPage     from './pages/equipment/EquipmentPage.jsx';
import PestDiseasePage   from './pages/pest-disease/PestDiseasePage.jsx';
import WeatherPage       from './pages/weather/WeatherPage.jsx';
import HarvestPage       from './pages/harvest/HarvestPage.jsx';
import LabourPage        from './pages/labour/LabourPage.jsx';
import WarehousesPage    from './pages/warehouses/WarehousesPage.jsx';
import SalesPage         from './pages/sales/SalesPage.jsx';
import CustomersPage     from './pages/customers/CustomersPage.jsx';
import FinancePage       from './pages/finance/FinancePage.jsx';
import SuppliersPage     from './pages/suppliers/SuppliersPage.jsx';
import ProcurementPage   from './pages/procurement/ProcurementPage.jsx';
import ReportsPage       from './pages/reports/ReportsPage.jsx';
import NotificationsPage from './pages/notifications/NotificationsPage.jsx';
import AuditLogsPage     from './pages/admin/AuditLogsPage.jsx';
import UsersPage         from './pages/admin/UsersPage.jsx';
import SettingsPage      from './pages/admin/SettingsPage.jsx';
import AccountRequestsPage from './pages/admin/AccountRequestsPage.jsx';

// ── Protected route guard ────────────────────────────────────────────────────
const Guard = ({ routeId, children }) => {
  const { isAuthenticated, role, loading } = useAuth();
  const location = useLocation();

  if (loading) return (
    <div style={{ minHeight: '60vh', display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
      <LoadingSpinner text="Loading…" />
    </div>
  );

  if (!isAuthenticated) {
    return <Navigate to="/login" state={{ from: location }} replace />;
  }

  if (routeId && !canAccessRoute(role, routeId)) {
    return <AccessDenied />;
  }

  return children;
};

// ── App ───────────────────────────────────────────────────────────────────────
const App = () => {
  const { isAuthenticated, loading } = useAuth();

  if (loading) {
    return (
      <div style={{ minHeight: '100vh', display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
        <LoadingSpinner text="Loading FFMS…" />
      </div>
    );
  }

  return (
    <Routes>
      {/* Public routes */}
      <Route
        path="/login"
        element={isAuthenticated ? <Navigate to="/dashboard" replace /> : <LoginPage />}
      />
      <Route
        path="/request-access"
        element={isAuthenticated ? <Navigate to="/dashboard" replace /> : <RequestAccessPage />}
      />

      {/* Protected app shell */}
      <Route element={<Guard><AppLayout /></Guard>}>
        <Route index element={<Navigate to="/dashboard" replace />} />

        {/* Overview */}
        <Route path="dashboard" element={<Guard routeId="dashboard"><DashboardPage /></Guard>} />

        {/* Farm */}
        <Route path="farms"  element={<Guard routeId="farms"><FarmsPage /></Guard>} />
        <Route path="fields" element={<Guard routeId="fields"><FieldsPage /></Guard>} />

        {/* Production */}
        <Route path="crops"     element={<Guard routeId="crops"><CropsPage /></Guard>} />
        <Route path="livestock" element={<Guard routeId="livestock"><LivestockPage /></Guard>} />
        <Route path="harvest"   element={<Guard routeId="harvest"><HarvestPage /></Guard>} />

        {/* Operations */}
        <Route path="irrigation" element={<Guard routeId="irrigation"><IrrigationPage /></Guard>} />
        <Route path="inventory"  element={<Guard routeId="inventory"><InventoryPage /></Guard>} />
        <Route path="equipment"  element={<Guard routeId="equipment"><EquipmentPage /></Guard>} />
        <Route path="labour"     element={<Guard routeId="labour"><LabourPage /></Guard>} />

        {/* Crop Health */}
        <Route path="pest-disease" element={<Guard routeId="pest-disease"><PestDiseasePage /></Guard>} />
        <Route path="weather"      element={<Guard routeId="weather"><WeatherPage /></Guard>} />

        {/* Business */}
        <Route path="customers"   element={<Guard routeId="customers"><CustomersPage /></Guard>} />
        <Route path="sales"       element={<Guard routeId="sales"><SalesPage /></Guard>} />
        <Route path="suppliers"   element={<Guard routeId="suppliers"><SuppliersPage /></Guard>} />
        <Route path="procurement" element={<Guard routeId="procurement"><ProcurementPage /></Guard>} />
        <Route path="warehouses"  element={<Guard routeId="warehouses"><WarehousesPage /></Guard>} />
        <Route path="finance"     element={<Guard routeId="finance"><FinancePage /></Guard>} />

        {/* Insights */}
        <Route path="reports"     element={<Guard routeId="reports"><ReportsPage /></Guard>} />
        <Route path="predictions" element={<Guard routeId="predictions"><PredictionsPage /></Guard>} />

        {/* System */}
        <Route path="notifications"    element={<Guard routeId="notifications"><NotificationsPage /></Guard>} />
        <Route path="audit-logs"       element={<Guard routeId="audit-logs"><AuditLogsPage /></Guard>} />
        <Route path="users"            element={<Guard routeId="users"><UsersPage /></Guard>} />
        <Route path="account-requests" element={<Guard routeId="account-requests"><AccountRequestsPage /></Guard>} />
        <Route path="settings"         element={<Guard routeId="settings"><SettingsPage /></Guard>} />
      </Route>

      {/* Catch-all */}
      <Route path="*" element={<Navigate to={isAuthenticated ? '/dashboard' : '/login'} replace />} />
    </Routes>
  );
};

export default App;
