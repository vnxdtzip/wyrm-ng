-- Separate database for the backend test suite (RefreshDatabase wipes it).
-- Runs only when the postgres volume is created for the first time.
CREATE DATABASE rg_test;
