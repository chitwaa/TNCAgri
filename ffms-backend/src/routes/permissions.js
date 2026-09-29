/** FFMS Route Permissions — mirrors Sidebar RBAC */

export const routePermissions = {
  dashboard:          ['*'],
  farms:              ['admin', 'farm_owner', 'manager', 'agronomist'],
  fields:             ['admin', 'farm_owner', 'manager', 'agronomist'],
  crops:              ['admin', 'farm_owner', 'manager', 'agronomist', 'worker'],
  predictions:        ['admin', 'farm_owner', 'manager', 'agronomist'],
  irrigation:         ['admin', 'farm_owner', 'manager', 'agronomist', 'worker'],
  'pest-disease':     ['admin', 'farm_owner', 'manager', 'agronomist'],
  weather:            ['admin', 'farm_owner', 'manager', 'agronomist', 'worker'],
  harvest:            ['admin', 'farm_owner', 'manager', 'agronomist'],
  livestock:          ['admin', 'farm_owner', 'manager'],
  inventory:          ['admin', 'farm_owner', 'manager', 'worker'],
  equipment:          ['admin', 'farm_owner', 'manager'],
  labour:             ['admin', 'farm_owner', 'manager', 'worker'],
  warehouses:         ['admin', 'farm_owner', 'manager'],
  sales:              ['admin', 'farm_owner', 'accountant', 'manager'],
  customers:          ['admin', 'farm_owner', 'accountant'],
  finance:            ['admin', 'farm_owner', 'accountant'],
  suppliers:          ['admin', 'farm_owner', 'accountant'],
  procurement:        ['admin', 'farm_owner', 'accountant', 'manager'],
  reports:            ['admin', 'farm_owner', 'manager', 'accountant', 'agronomist'],
  notifications:      ['*'],
  'audit-logs':       ['admin'],
  users:              ['admin'],
  'account-requests': ['admin'],
  settings:           ['*'],
};

export function canAccessRoute(role, routeId) {
  const allowed = routePermissions[routeId];
  if (!allowed) return false;
  if (allowed.includes('*')) return true;
  return allowed.includes(role || 'worker');
}
