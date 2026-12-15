-- Separate database for the test suite, so tests never touch local demo data.
CREATE DATABASE IF NOT EXISTS sync_test;
GRANT ALL PRIVILEGES ON sync_test.* TO 'sync'@'%';
