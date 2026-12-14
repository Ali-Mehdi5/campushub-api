# CampusHub API — School & Academic Management System

A RESTful API built with **Laravel**, **PostgreSQL**, and **Laravel Sanctum**, featuring Role-Based Access Control (RBAC), relational Eloquent schemas, and a FastAPI microservice (`promotion-ai-service`) for session & mid-term rollovers.

## Tech Stack
- **Backend API:** Laravel (REST API), Laravel Sanctum (Bearer Tokens)
- **Database:** PostgreSQL
- **AI Rollover Microservice:** FastAPI + `psycopg2-binary` (`promotion-ai-service`)

## Database Schema
- `users` (Authentication, roles: `admin`, `teacher`, `student`, registration/authorization numbers)
- `departments` (Academic classes / streams)
- `courses` (Subjects belonging to academic classes/departments)
- `students` (Student profiles linked to users and classes)
- `enrollments` (Subject enrollments and marks/grades)
- `notices`, `school_settings`, `academic_archives` (Notice board, active session/term settings, and archived exam results)

## Quick Setup (Laravel API)
```bash
git clone [https://github.com/Ali-Mehdi5/campushub-api.git](https://github.com/Ali-Mehdi5/campushub-api.git)
cd campushub-api
composer install
cp .env.example .env
php artisan key:generate
# Configure PostgreSQL credentials in .env
php artisan migrate
php artisan serve