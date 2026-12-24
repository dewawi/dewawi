<?php

// A stock booking the user can correct: a translation key and the values its text names; quantities are floats.
class Items_Service_StockError extends DomainException
{
	public array $args;

	public function __construct(string $key, array $args = [])
	{
		parent::__construct($key);
		$this->args = $args;
	}

	public function text(Zend_View_Interface $view): string
	{
		return (string)$view->translate($this->getMessage(), array_map(static fn($arg) => is_float($arg) ? $view->StockQuantity($arg) : $arg, $this->args));
	}
}
