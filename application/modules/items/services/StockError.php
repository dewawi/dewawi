<?php

// A stock booking the user can correct: a translation key and the values its text names.
class Items_Service_StockError extends DomainException
{
	public array $args;

	public function __construct(string $key, array $args = [])
	{
		parent::__construct($key);
		$this->args = $args;
	}
}
