-- Shift-manager least privilege: financial/reporting control is owner-level
-- by default. Explicit per-person grants in user_permissions are preserved
-- (api.php supervisorRestrictedPermissions()).
DELETE rp FROM role_permissions rp
JOIN roles r ON r.id = rp.role_id
JOIN permissions p ON p.id = rp.permission_id
WHERE r.code = 'supervisor'
  AND p.code IN ('receivables.manage','settlements.manage','ratings.manage','reports.view');
