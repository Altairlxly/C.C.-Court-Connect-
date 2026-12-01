<?php
// Match the SQL Server instance shown in the user's SSMS Object Explorer.
define('DB_SERVER', 'CONNOR\\SQLEXPRESS01');
define('DB_NAME', 'webdev');
// Leave empty to use Windows Integrated Authentication for the Apache process.
define('DB_USER', '');
define('DB_PASS', '');

define('APP_NAME', 'CourtConnect');
define('APP_TIMEZONE', 'Asia/Manila');
date_default_timezone_set(APP_TIMEZONE);

