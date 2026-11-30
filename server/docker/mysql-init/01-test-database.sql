-- Runs once, when the dev database volume is first made: a second database for the tests.
CREATE DATABASE IF NOT EXISTS cask_and_label_test CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
GRANT ALL PRIVILEGES ON cask_and_label_test.* TO 'cask'@'%';
