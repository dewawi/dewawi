<?php

/**
 * SMTP transport that records what the server answered, without changing the bundled PHPMailer: the reply code of each
 * RCPT TO and whether the end of the message data ("." after DATA) was sent and confirmed. Only reply codes are used
 * (RFC 5321 4.2, 4.1.1.4), never the server's diagnostic text. With this the sending code can tell a message the
 * server accepted for some recipients only, rejected completely, or whose acceptance is unknown because the
 * connection ended after the data was sent.
 * Load PHPMailer's SMTP class before this one (DEEC_Email::sendMessage() does).
 */
class DEEC_Mail_SmtpEvidence extends PHPMailer\PHPMailer\SMTP
{
	/** @var array<string, int> recipient address => reply code of RCPT TO (0: no valid reply) */
	public array $recipients = [];
	// null: the end of data was never sent; 0: sent without a valid reply; otherwise the reply code.
	public ?int $dataEnd = null;

	protected function sendCommand($command, $commandstring, $expect)
	{
		// A command sent without a connection gets no reply; the last reply of an earlier command never counts for it.
		$connected = $this->connected();
		// Once the end of the data may have reached the server, its acceptance is unknown until a reply arrives.
		if ($command === 'DATA END' && $connected) $this->dataEnd = 0;
		$result = parent::sendCommand($command, $commandstring, $expect);
		$code = $connected && preg_match('/^([2-5][0-9]{2})[ -]/', (string)$this->getLastReply(), $match) ? (int)$match[1] : 0;
		if ($command === 'RCPT TO' && preg_match('/^RCPT TO:<(.*)>/', $commandstring, $address)) $this->recipients[$address[1]] = $code;
		if ($command === 'DATA END' && $connected) $this->dataEnd = $code;
		return $result;
	}

	/**
	 * Outcome of the transaction: accepted (all recipients), partial (some), rejected (no recipient or the data was
	 * refused: nothing delivered), failed (ended before the data was complete: nothing delivered) or unclear (the end of
	 * the data was sent but no valid answer arrived). Rejected addresses are those with a reply code other than 2xx.
	 * @return array{state: string, rejected: list<string>}
	 */
	public function outcome(): array
	{
		$rejected = array_keys(array_filter($this->recipients, static fn(int $code) => $code < 200 || $code >= 300));
		if ($this->dataEnd === null) return ['state' => $this->recipients && count($rejected) === count($this->recipients) ? 'rejected' : 'failed', 'rejected' => $rejected];
		if ($this->dataEnd === 0) return ['state' => 'unclear', 'rejected' => $rejected];
		if ($this->dataEnd >= 200 && $this->dataEnd < 300) return ['state' => $rejected ? 'partial' : 'accepted', 'rejected' => $rejected];
		return ['state' => 'rejected', 'rejected' => array_keys($this->recipients)];
	}
}
