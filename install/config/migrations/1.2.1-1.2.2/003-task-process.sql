-- A task can name the process it belongs to: `processid` is the ID of a process of the same tenant, or NULL when the
-- task belongs to no process (the link is optional). Existing tasks keep NULL; no data changes.
ALTER TABLE `task` ADD `processid` int(11) DEFAULT NULL;
