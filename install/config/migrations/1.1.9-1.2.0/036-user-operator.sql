-- Operator of the installation (updates, storage, tenants, global modules, server information), separate from the
-- administrator of a tenant (`admin`). Every account that is an administrator today stays an operator, so the
-- installation keeps everyone who runs it; new and copied accounts are no operators. The column is created empty
-- (NULL): until it is filled and while this update runs, DEWAWI treats every administrator as an operator, so no
-- intermediate state of the update can lock the operators out. Operators who should only administer their tenant are
-- set to 0 by the operator afterwards (docs/operators.md). No other data changes.
ALTER TABLE `user` ADD COLUMN `operator` tinyint(1) DEFAULT NULL AFTER `admin`;
UPDATE `user` SET `operator` = `admin`;
ALTER TABLE `user` MODIFY COLUMN `operator` tinyint(1) NOT NULL DEFAULT 0;
