-- Run this AFTER deploy_all.sql has been imported and the tables exist.
-- Creates the first admin account (run_setup.php can't be used remotely — it's locked to localhost).
-- Login afterwards at /projects/ffms-frontend/login.php then change this password immediately.
--
-- Email:    admin@ffms.local
-- Password: b93d93ba91A1!   (shown once here — change it after first login)

INSERT INTO users (name, email, password_hash, role, active, created_at)
VALUES ('System Administrator', 'admin@ffms.local', '$2y$10$RXNLW5xvli7qlUKyvVk0nO5CPycK7rVH/kaGOyErxPl5cL5zwpQpC', 'admin', 1, NOW());
