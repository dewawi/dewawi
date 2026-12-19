<?php

// Blocks of a page draft: the same block editor, list, ordering, hierarchy and copy as published blocks, on rows the public
// website never reads. parentid refers to another draft block, liveid to the published block it replaces (0 for new blocks).
class Application_Model_DbTable_Pagedraftblock extends Application_Model_DbTable_Pageblock
{
	protected $_name = 'pagedraftblock';

	protected function prepareCopyData(array $row): array
	{
		return ['liveid' => 0] + parent::prepareCopyData($row);
	}
}
