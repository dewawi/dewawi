-- Parts of an AI hint that could not be taken over safely. `mailai.omitted` names, as fixed codes, the optional parts of
-- the result the item holds that were left out instead of being shortened (nextstep: longer than allowed; deadline:
-- longer than allowed or not found literally in the message), so the hint asks for a look at the original. NULL when
-- nothing was left out. Existing results get none: what was left out before is not known.
ALTER TABLE `mailai`
  ADD COLUMN `omitted` varchar(32) CHARACTER SET ascii DEFAULT NULL AFTER `deadline`;
