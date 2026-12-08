-- Run once, when sites-pgsql creates its data directory.
--
-- PostgreSQL lets every role connect to every database and make temporary
-- tables in it unless PUBLIC is revoked. The engine revokes it on each project
-- database it creates; these are the two that exist before any project does.
-- Without this, any project's user can log into them and see every database
-- and role name on the server through their catalogs.
REVOKE ALL ON DATABASE postgres FROM PUBLIC;
REVOKE ALL ON DATABASE template1 FROM PUBLIC;
