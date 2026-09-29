# FFMS Quick Start

## Architecture
```
ffms-frontend (HTML/CSS/JS) → ffms-backend/api (PHP) → MySQL ffms
```

---

## First-Time Setup

1. Start XAMPP → Apache + MySQL
2. phpMyAdmin → create database `ffms` (collation `utf8mb4_general_ci`)
3. Visit `http://localhost/projects/ffms-frontend/setup.php` → click **Run Setup**
4. Login at `http://localhost/projects/ffms-frontend/login.php`
   - Email: `admin@ffms.local`
   - Password: shown on setup page after first run
   - **Change your password immediately after first login**

---

## URLs

| | URL |
|---|---|
| App | http://localhost/projects/ffms-frontend/login.php |
| Setup | http://localhost/projects/ffms-frontend/setup.php |
| API | http://localhost/projects/ffms-backend/api |

---

## Troubleshooting

| Problem | Fix |
|---|---|
| "Cannot reach the server" | XAMPP Apache + MySQL not running |
| 401 Unauthenticated | Token expired — log out and back in |
| 403 Forbidden | Your role doesn't have permission |
| Blank page | Check browser console for JS errors |
| CORS error | Ensure `ffms-backend/.htaccess` is present |
| Registration shows "pending" | Admin must activate the account (by design) |
