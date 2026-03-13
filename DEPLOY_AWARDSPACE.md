# GitHub + AwardSpace Deployment

## Files Ready

- App upload ZIP: `deploy/amazon_ads_app_awardspace.zip`
- Database export: `database/amazon_ads_analytics.sql`
- DB config template: `config/db.credentials.php.example`

## 1. Push Code To GitHub

Create a new GitHub repository, then upload this project.

Important:

- `config/db.credentials.php` is ignored on purpose
- `uploads/` is ignored on purpose
- `database/*.sql` is ignored on purpose
- `deploy/*.zip` is ignored on purpose

So you can safely keep secrets and local files out of the public repo.

## 2. Create Free AwardSpace Hosting

1. Create a free AwardSpace account.
2. Create a free subdomain.
3. Open the hosting panel.
4. Create a MySQL database.
5. Note these 4 values:
   - DB host
   - DB name
   - DB user
   - DB password

## 3. Import Database

1. Open `phpMyAdmin` from AwardSpace.
2. Create/select your new database.
3. Import `database/amazon_ads_analytics.sql`.

This will bring over:

- `monthly_ads`
- `weekly_ads`
- `category_ads`
- `users`

## 4. Upload App Files

Use either:

- AwardSpace File Manager
- or FTP

Upload the contents of `deploy/amazon_ads_app_awardspace.zip` into your public web root.

Usually that is something like:

- `htdocs/`
- or `public_html/`

## 5. Set Live Database Credentials

On the live host, create this file:

- `config/db.credentials.php`

Use this content:

```php
<?php

return [
    'host' => 'YOUR_DB_HOST',
    'user' => 'YOUR_DB_USER',
    'pass' => 'YOUR_DB_PASSWORD',
    'name' => 'YOUR_DB_NAME',
];
```

You can copy the structure from:

- `config/db.credentials.php.example`

## 6. Test The Live App

Open your AwardSpace URL and test:

1. Login page
2. Home page
3. Dashboard filters
4. Export PDF / Full PDF
5. Upload flow
6. Settings page

## Notes

- This app uses plain PHP pages, sessions, file uploads, and MySQL, so AwardSpace is a better fit than GitHub Pages or Vercel.
- `vendor/` is already included in the ZIP, so Composer is not required on the host.
- Existing user passwords in this app are stored as plain text in the current local database design. If you deploy publicly, change them after launch.
