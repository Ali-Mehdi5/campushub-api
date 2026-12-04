# CampusHub API — University & Student Management System

A production-ready RESTful API built with **Laravel**, **PostgreSQL**, and **Laravel Sanctum**, featuring Role-Based Access Control (RBAC), relational Eloquent schemas, automated feature tests, and a GitHub Actions CI/CD pipeline.

## Tech Stack
- **Framework:** Laravel 11/12 (REST API)
- **Database:** PostgreSQL
- **Authentication:** Laravel Sanctum (Bearer Tokens)
- **Testing & CI/CD:** PHPUnit, GitHub Actions

## Database Schema (5 Normalized Tables)
- `users` (Authentication & Roles: `admin`, `teacher`, `student`)
- `departments` (Academic departments)
- `courses` (Belongs to Department)
- `students` (Belongs to User & Department)
- `enrollments` (Many-to-Many pivot table with grade tracking)

## Quick Setup
```bash
git clone [https://github.com/Ali-Mehdi5/campushub-api.git](https://github.com/Ali-Mehdi5/campushub-api.git)
cd campushub-api
composer install
cp .env.example .env
php artisan key:generate
# Configure PostgreSQL credentials in .env
php artisan migrate
php artisan serve