<?php
// Production configuration template — copy to server/app/config/config.php ON THE SERVER ONLY. Never commit real values.
return [
  'env' => 'production',            // hides PHP errors from responses
  'require_https' => true,          // set only after HTTPS is confirmed working
  'error_log' => null,              // null = server/app/storage/logs/php-error.log (outside the web root)
  'app_url' => 'https://YOUR-DOMAIN/lti',
  'timezone' => 'UTC',              // storage time zone; the agency time zone is a setting in the database
  'db' => ['host' => 'HOST-FROM-CONTROL-PANEL', 'name' => 'DATABASE', 'user' => 'USER', 'pass' => 'PASSWORD'],
  'session' => ['idle_minutes' => 30, 'absolute_hours' => 12],
  // login_max_failures / login_max_failures_per_ip: 0 = no limit.
  'security' => ['login_max_failures' => 5, 'login_max_failures_per_ip' => 30, 'login_window_minutes' => 15, 'trust_proxy' => false],
  'storage_dir' => null,            // private documents folder; null = lti_app/storage/documents (must be outside the web root)
  'mail' => ['transport' => 'none', 'host' => '', 'port' => 587, 'encryption' => 'tls', 'username' => '', 'password' => '', 'from_email' => '', 'from_name' => 'Luxury Travel Institute', 'max_per_hour' => 100, 'timeout' => 20],
  'app_key' => '',                 // optional: base64 of 32 random bytes; encrypts the mailbox password saved in Back office › Email setup (default: derived from the db settings above)
  'cron_token' => '',               // only for URL-based cron: 32+ random characters
  'web_cron' => true,               // true = signed-in staff browsers run the scheduler about once a minute. Set false once a real cron job runs bin/worker.php
  'upload_max_bytes' => 10485760,   // largest upload (documents and library photos); PHP's upload_max_filesize/post_max_size must be at least this
  'trust_proxy_https' => false,     // true only if the host terminates HTTPS at a proxy and forwards X-Forwarded-Proto
];
