-- Operators of the installation are designated explicitly, never derived from the administrator flag. 036 copied the
-- administrator flag into `operator`; this drops that column and adds `systemoperator`, empty for every account, in
-- one statement, so no state of the update makes every administrator an operator. Until the column exists the update
-- page stays available to active administrators (as in 1.1.9), nothing else. After it the update keeps the installation
-- in maintenance until the server operator designates at least one active administrator (docs/operators.md).
-- New installations keep their installer account as operator (data.sql). No other data changes.
ALTER TABLE `user` DROP COLUMN `operator`, ADD COLUMN `systemoperator` tinyint(1) NOT NULL DEFAULT 0 AFTER `admin`;
