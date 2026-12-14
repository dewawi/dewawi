-- Generic option data of item options, maintained with the option import (CSV/Excel) like price and unit:
-- `deliverymode` (factory, accessory or service), `configgroup` (technical alternatives across visible groups),
-- `recommended` (preferred standard, never preselected), `technicalref` (a registered technical reference such
-- as a pump variant of the hydraulic design profile) and `includes`, `excludes`, `requires` (option codes of the
-- same item). All start empty, so existing options keep their behaviour. No data is changed.
ALTER TABLE `itemopt`
  ADD COLUMN `deliverymode` varchar(16) DEFAULT NULL AFTER `manufacturersku`,
  ADD COLUMN `configgroup` varchar(255) DEFAULT NULL AFTER `deliverymode`,
  ADD COLUMN `recommended` tinyint(1) DEFAULT NULL AFTER `configgroup`,
  ADD COLUMN `technicalref` varchar(255) DEFAULT NULL AFTER `recommended`,
  ADD COLUMN `includes` varchar(1000) DEFAULT NULL AFTER `technicalref`,
  ADD COLUMN `excludes` varchar(1000) DEFAULT NULL AFTER `includes`,
  ADD COLUMN `requires` varchar(1000) DEFAULT NULL AFTER `excludes`;
