<?php
// Copy to config.php, then set a long random pepper and OAuth client IDs.
return [
    // For Supabase, use the Session Pooler connection string and the Postgres
    // driver. Keep the complete DSN and password in the private config.php.
    // XAMPP's MySQL setup remains available for local-only development.
    'db_driver' => 'mysql', // Change to 'pgsql' after enabling PDO_PGSQL.
    'db_host' => '127.0.0.1',
    'db_name' => 'cocoa_security',
    'db_port' => 3306,
    'db_dsn' => '', // Example: pgsql:host=...;port=5432;dbname=postgres;sslmode=require
    // MySQL local mode: use the restricted cocoa_app account from the README.
    // Supabase mode: fill these with the Session Pooler username/password.
    'db_user' => 'cocoa_app',
    'db_password' => 'REPLACE_WITH_A_LONG_RANDOM_DATABASE_PASSWORD',
    'pepper' => 'REPLACE_WITH_A_LONG_RANDOM_SECRET',
    // Add the Expo web origin used during local development or hosting.
    'allowed_origins' => ['http://localhost:8081', 'http://127.0.0.1:8081'],
    'google_web_client_id' => '',
    'google_android_client_id' => '',
    'google_ios_client_id' => '',
    // Password recovery email. Set mail_from to an address your server
    // may send from, or use 'log' for local development (code is written
    // to the PHP error log only, never returned by the API).
    'mail_from' => '',
    'app_base_url' => '', // e.g. https://your-app.example.com
    'recovery_delivery' => 'mail', // 'mail' or 'log' (local dev only)
    'recovery_ttl_minutes' => 30,
    // Automatic backups (backend/backup.php). Keep backup_dir outside
    // the web root: dumps contain password hashes.
    'backup_dir' => '', // empty = ../backups next to backend/
    'backup_retention' => 7,
    'mysqldump_path' => 'C:\\xampp\\mysql\\bin\\mysqldump.exe',
    'pg_dump_path' => 'pg_dump',
    // Optional OpenAI-compatible endpoint. Keep its API key only in private config.php.
    'llm_enabled' => false,
    'llm_base_url' => '', // Example: https://provider.example/v1
    'llm_model' => '',
    'llm_api_key' => '',
];
