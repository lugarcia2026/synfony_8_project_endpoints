CREATE EXTENSION IF NOT EXISTS pgaudit;

ALTER SYSTEM SET pgaudit.log = 'write,ddl,role';
ALTER SYSTEM SET log_line_prefix = '%m [%p] user=%u db=%d ';
