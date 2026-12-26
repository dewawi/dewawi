-- Unit of a numeric technical attribute (PD-02 P2): `itematr.unitcode` names the unit a number is stored in by its code
-- in the unit catalog of the application (ASCII, such as `kW`, `degC` or `m3_h`; never a display symbol). NULL means no
-- controlled unit: `uom` stays the free display text as before. Column at the end of the table without index; no data
-- changes.
ALTER TABLE `itematr` ADD COLUMN `unitcode` varchar(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL;
