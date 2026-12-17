-- Repeated AI checks keep the last result. `mailai.checked` is the time of the result an item holds (NULL: none yet);
-- a repeated check keeps the result and this time until it succeeds, and the list offers a repeat only for results not
-- newer than the page shown. Existing results get the time they were finished; no other data changes.
ALTER TABLE `mailai`
  ADD COLUMN `checked` datetime DEFAULT NULL AFTER `finished`;

UPDATE `mailai` SET `checked` = `finished` WHERE `state` = 'done';
