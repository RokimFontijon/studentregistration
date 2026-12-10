# PUP Online Requirements System (Laravel)

The same system as the Node version, rebuilt on Laravel: students register and upload Form 137, PSA Birth Certificate, Good Moral Certificate and Medical Certificate; the registrar verifies each one against a checklist; when all four are verified the student is cleared for enrollment and a clearance slip is issued. The public tracker shows status by reference code only. The frontend and the JSON API are unchanged, so the pages behave the same.

This folder holds only the project-specific files. It goes on top of a fresh Laravel project (Laravel 11 or newer).

## Setup

You need PHP 8.2+, Composer, and the usual PHP extensions (sqlite3 or pdo_sqlite, mbstring, fileinfo). In VS Code's terminal:

1. Create a fresh Laravel project and go into it:

       composer create-project laravel/laravel pup-ros
       cd pup-ros

2. Copy everything from this folder into pup-ros. When asked, replace these three existing files: `routes/web.php`, `app/Models/User.php`, `database/seeders/DatabaseSeeder.php`.

3. Open `.env` and append the lines from `env-additions.txt`.

4. Raise PHP's upload limit. PHP ships with a 2 MB limit and the system accepts 5 MB. Run `php --ini` to find your php.ini, then set:

       upload_max_filesize = 6M
       post_max_size = 8M

5. Create the tables and the first registrar, then start the server:

       php artisan migrate --seed
       php artisan serve

Open http://localhost:8000. The registrar's email and generated password are printed once by the `migrate --seed` step. To set your own or reset it later:

    php artisan pup:create-registrar registrar@pup.edu.ph "Registrar Name" "a-long-password"

The database is SQLite by default (a file at `database/database.sqlite`). To use MySQL or PostgreSQL, change the `DB_` lines in `.env` before running `migrate`.

## Test it

    php artisan test

Runs 18 feature tests through the real routes: registration, uploads and file-signature checks, the review queue, return and correction, verification, clearance, the at-risk flag, reminders, the public tracker, and the access rules.

## Requirements are no longer fixed at four

The list of things a student must submit lives in the `requirements` table (Form 137, PSA, Good Moral, Medical, and a 2x2 ID photo to start). Each row has a name, purpose, the checklist the registrar ticks, whether it accepts only images, and whether it is active.

- Students see every active requirement. A requirement added later appears on their page the next time they open it, and the progress bar adjusts.
- A student is cleared when every active requirement is verified. Students who were already cleared keep their clearance.
- The student page shows one progress bar (verified requirements out of the total) and a Remove button for files that are in review or sent back. Verified files cannot be removed.
- Next step planned: a registrar screen to add, edit and switch off requirements, and to ask a single student for an extra document.

## How it follows the flowchart

| Flowchart step | Route (controller method) |
|---|---|
| Register, get a reference code like PUPC-26-0001 | POST /api/auth/register (AuthController@register) |
| Upload the four requirements (PDF, JPG, PNG, up to 5 MB) | POST /api/my/documents/{type} (StudentController@upload) |
| Review queue, oldest first | GET /api/registrar/queue (RegistrarController@queue) |
| Valid? No: send back with remarks, student notified | POST /api/registrar/documents/{id}/return |
| Yes: mark Verified, logged in the audit trail | POST /api/registrar/documents/{id}/verify |
| All 4 verified: cleared, clearance slip issued | Automatic, inside the verify transaction |
| Near deadline or stalled 14+ days: At risk, reminder | Computed on read (Requirements::riskReasons), POST /api/registrar/applicants/{id}/remind |
| Public tracker, status only | GET /api/track/{ref} (PublicController@track) |

## Project layout

    routes/web.php                       All routes: the page, the /api routes, role groups
    app/Http/Controllers/                PublicController, AuthController, StudentController, RegistrarController
    app/Http/Middleware/                 EnsureRole (student/registrar), ApiRateLimit, SecurityHeaders
    app/Models/                          User, Applicant, Document, Notice, AuditLog, Setting
    app/Support/Requirements.php         Business rules: document types, checklists, at-risk and status rules
    app/Support/Files.php                File signature check and file download
    app/Console/Commands/CreateRegistrar.php
    config/pup.php                       Deadline and first-registrar settings
    database/migrations/                 Role column on users, applicants, documents, notices, audit_logs, settings
    database/seeders/DatabaseSeeder.php  First registrar and default deadline
    resources/views/app.blade.php        The page
    public/assets/                       app.css and app.js (frontend)
    tests/Feature/RequirementsFlowTest.php

## Security built in

- Passwords hashed by Laravel (bcrypt). Sessions use Laravel's session cookie: HttpOnly, SameSite=Strict, 7 days.
- Role checks on every route group. A student can only read their own files. Only the registrar can use /api/registrar.
- CSRF protection is Laravel's own: the frontend sends the XSRF-TOKEN cookie back in the X-XSRF-TOKEN header.
- Uploads are checked by file signature, stored privately under random names in `storage/app` (not in `public`), and served with `nosniff`.
- Login, registration and tracker lookups are rate limited. The strict content security policy applies to the page and the API.

## Not included (decide before real use)

- Email or SMS. Notices appear inside the student's account only. The place to add sending is `Notice::send()` in `app/Models/Notice.php`.
- Password reset for students, virus scanning of uploads, and Data Privacy Act compliance (consent text, retention rules). These records are sensitive personal data.
