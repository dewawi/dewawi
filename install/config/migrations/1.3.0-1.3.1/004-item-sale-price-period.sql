-- Period of an item's sale price: `specialprice` applies from `specialpricefrom` until `specialpriceuntil`, both days
-- included; NULL means no limit on that side. Two columns at the end of the table, without index or data changes:
-- every stored sale price keeps applying without limit.
ALTER TABLE `item` ADD COLUMN `specialpricefrom` date DEFAULT NULL, ADD COLUMN `specialpriceuntil` date DEFAULT NULL;
