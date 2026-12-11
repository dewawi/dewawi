<?php

// Only expected source-data failures are eligible for row error collection.
class Items_Service_ImportValueError extends InvalidArgumentException
{
	public string $reason;
	public string $field;
	public array $context;

	public function __construct(string $message, string $reason = 'invalid', string $field = '', array $context = [])
	{
		parent::__construct($message);
		$this->reason = $reason;
		$this->field = $field;
		$this->context = $context;
	}
}
