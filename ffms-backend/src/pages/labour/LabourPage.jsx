import React, { useState, useEffect } from 'react';
import { useAuth } from '../../context/AuthContext.jsx';
import api from '../../services/api.js';
import { PageHeader, DataTable, Modal, LoadingSpinner, ErrorState, StatusBadge } from '../../components/common/CommonUI.jsx';

export const LabourPage = () => {
  const { role, activeFarm, addToast } = useAuth();
  const [employees, setEmployees] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [empModal, setEmpModal] = useState(false);
  const [attModal, setAttModal] = useState(false);
  const [taskModal, setTaskModal] = useState(false);
  const [selected, setSelected] = useState(null);
  const [formName, setFormName] = useState('');
  const [formRole, setFormRole] = useState('Field Assistant');
  const [formPhone, setFormPhone] = useState('');
  const [attDate, setAttDate] = useState(new Date().toISOString().split('T')[0]);
  const [attStatus, setAttStatus] = useState('present');
  const [taskDate, setTaskDate] = useState(new Date().toISOString().split('T')[0]);
  const [taskDesc, setTaskDesc] = useState('');

  const fetchEmployees = async () => {
    if (!activeFarm?.id) return;
    setLoading(true);
    setError(null);
    try {
      const data = await api.get('/employees', { farm_id: activeFarm.id });
      setEmployees(data || []);
    } catch (err) {
      setError(err.message || 'Failed to load employees.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => { fetchEmployees(); }, [activeFarm?.id]);

  const handleSaveEmployee = async (e) => {
    e.preventDefault();
    try {
      await api.post('/employees', { farm_id: activeFarm.id, name: formName, role: formRole, phone: formPhone || null });
      addToast('Employee added.', 'success');
      setEmpModal(false);
      fetchEmployees();
    } catch (err) {
      addToast(err.message || 'Failed to add employee.', 'error');
    }
  };

  const handleAttendance = async (e) => {
    e.preventDefault();
    if (!selected) return;
    try {
      await api.post(`/employees/${selected.id}/attendance`, { date: attDate, status: attStatus });
      addToast('Attendance logged.', 'success');
      setAttModal(false);
      fetchEmployees();
    } catch (err) {
      addToast(err.message || 'Failed to log attendance.', 'error');
    }
  };

  const handleTask = async (e) => {
    e.preventDefault();
    if (!selected) return;
    try {
      await api.post(`/employees/${selected.id}/tasks`, { date: taskDate, description: taskDesc });
      addToast('Task assigned.', 'success');
      setTaskModal(false);
      fetchEmployees();
    } catch (err) {
      addToast(err.message || 'Failed to assign task.', 'error');
    }
  };

  const canManage = ['admin', 'farm_owner', 'manager'].includes(role);
  const canAttend = canManage || role === 'worker';
  if (loading) return <LoadingSpinner text="Loading workforce data..." />;
  if (error) return <ErrorState message={error} onRetry={fetchEmployees} />;

  return (
    <div>
      <PageHeader
        title="Labour & Attendance"
        subtitle={`Workforce for ${activeFarm?.name || 'farm'}`}
        actions={canManage && activeFarm && (
          <button className="btn btn-primary" onClick={() => { setFormName(''); setFormRole('Field Assistant'); setEmpModal(true); }}>+ Add Employee</button>
        )}
      />
      <DataTable
        columns={[
          { header: 'Name', accessor: 'name' },
          { header: 'Role', accessor: 'role' },
          { header: 'Phone', accessor: 'phone' },
          { header: 'Today', render: (r) => r.today_attendance ? <StatusBadge status={r.today_attendance} /> : 'N/A' },
          { header: 'Pending Tasks', accessor: 'pending_tasks_count' },
          {
            header: 'Actions',
            render: (r) => (
              <div style={{ display: 'flex', gap: '6px' }}>
                {canAttend && <button className="btn btn-secondary btn-sm" onClick={() => { setSelected(r); setAttModal(true); }}>Attendance</button>}
                {canManage && <button className="btn btn-secondary btn-sm" onClick={() => { setSelected(r); setTaskModal(true); }}>Assign Task</button>}
              </div>
            )
          }
        ]}
        data={employees}
        emptyTitle="No employees registered"
        emptyDesc="No workforce records exist for this farm."
      />
      <Modal isOpen={empModal} onClose={() => setEmpModal(false)} title="Add Employee"
        footer={<><button className="btn btn-secondary" onClick={() => setEmpModal(false)}>Cancel</button><button className="btn btn-primary" onClick={handleSaveEmployee}>Save</button></>}>
        <form onSubmit={handleSaveEmployee}>
          <div className="form-group"><label className="form-label">Name</label><input className="form-control" value={formName} onChange={(e) => setFormName(e.target.value)} required /></div>
          <div className="form-group"><label className="form-label">Role</label><input className="form-control" value={formRole} onChange={(e) => setFormRole(e.target.value)} /></div>
          <div className="form-group"><label className="form-label">Phone</label><input className="form-control" value={formPhone} onChange={(e) => setFormPhone(e.target.value)} /></div>
        </form>
      </Modal>
      <Modal isOpen={attModal} onClose={() => setAttModal(false)} title={`Attendance ${selected?.name}`}
        footer={<><button className="btn btn-secondary" onClick={() => setAttModal(false)}>Cancel</button><button className="btn btn-primary" onClick={handleAttendance}>Save</button></>}>
        <form onSubmit={handleAttendance}>
          <div className="form-group"><label className="form-label">Date</label><input type="date" className="form-control" value={attDate} onChange={(e) => setAttDate(e.target.value)} required /></div>
          <div className="form-group"><label className="form-label">Status</label>
            <select className="form-control" value={attStatus} onChange={(e) => setAttStatus(e.target.value)}>
              <option value="present">Present</option><option value="absent">Absent</option><option value="half_day">Half Day</option>
            </select></div>
        </form>
      </Modal>
      <Modal isOpen={taskModal} onClose={() => setTaskModal(false)} title={`Assign Task ${selected?.name}`}
        footer={<><button className="btn btn-secondary" onClick={() => setTaskModal(false)}>Cancel</button><button className="btn btn-primary" onClick={handleTask}>Save</button></>}>
        <form onSubmit={handleTask}>
          <div className="form-group"><label className="form-label">Date</label><input type="date" className="form-control" value={taskDate} onChange={(e) => setTaskDate(e.target.value)} required /></div>
          <div className="form-group"><label className="form-label">Description</label><textarea className="form-control" value={taskDesc} onChange={(e) => setTaskDesc(e.target.value)} required rows={3} /></div>
        </form>
      </Modal>
    </div>
  );
};

export default LabourPage;
