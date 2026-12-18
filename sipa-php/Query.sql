USE sipa;

UPDATE users
SET role = 'admin'
WHERE username = 'vreshlyy';

UPDATE users
SET role = 'petugas'
WHERE username = 'petugasA';

UPDATE users
SET role = 'petugas'
WHERE username = 'petugasB';

UPDATE users
SET role = 'petugas'
WHERE username = 'petugasC';

SELECT id, username, role
FROM users;

UPDATE services SET quota = 5;
ALTER TABLE services MODIFY quota INT UNSIGNED NOT NULL DEFAULT 5;