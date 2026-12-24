<?php

/**
 * What belongs to a process, shown above its overview tab (Application_Service_DocumentContext): the case starts from the
 * document numbers the process carries (copied when it was created from a document, or entered by hand). A process
 * without documents stays a process of its own.
 */
class Processes_Service_ProcessContext
{
	// Document numbers a process carries (column => type).
	public const NUMBERS = Application_Service_DocumentContext::TASK_NUMBERS;

	private Application_Service_DocumentContext $context;

	public function __construct(?Zend_Db_Adapter_Abstract $db = null)
	{
		$this->context = new Application_Service_DocumentContext($db);
	}

	/** The case of a process the current request may open (a row of its tenant, checked by the caller). */
	public function build(array $process): array
	{
		$seeds = [];
		foreach (self::NUMBERS as $column => $type) if ((int)($process[$column] ?? 0) > 0) $seeds[$type][] = (int)$process[$column];
		return $this->context->build($seeds, ['messages' => ['documentid' => (int)$process['id'], 'module' => 'processes', 'controller' => 'process',
			'contactid' => (int)($process['contactid'] ?? 0)], 'matters' => ['type' => 'process', 'id' => (int)$process['id']], 'casematters' => true, 'processtasks' => (int)$process['id']]);
	}
}
