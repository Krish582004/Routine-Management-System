# Routine Management System

Simple PHP-based Routine Management System intended to run on XAMPP.

## Requirements
- XAMPP (Apache + PHP + MySQL/MariaDB)
- Place the project folder in XAMPP's `htdocs` (example: `C:\xampp\htdocs\Routine Management System`).

## Quick start (local)
1. Start Apache and MySQL from the XAMPP Control Panel.
2. Open the app in your browser: `http://localhost/` and navigate to this project's folder, or use `http://localhost/Routine%20Management%20System/` if placed directly in `htdocs`.
3. Open phpMyAdmin: `http://localhost/phpmyadmin/` to create or import databases.

## How to add this project to GitHub
From a terminal in the project folder run:

```bash
git init
git add .
git commit -m "Initial commit"
git branch -M main
# then either add a remote created on GitHub and push:
git remote add origin https://github.com/<your-username>/<repo-name>.git
git push -u origin main

# or, if you have GitHub CLI and are authenticated:
gh repo create <repo-name> --public --source=. --remote=origin --push
```

Replace `<your-username>` and `<repo-name>` with your GitHub username and chosen repository name.

## Notes
- Add a database configuration and never commit credentials.
- See `.gitignore` for files that should be excluded from commits.
