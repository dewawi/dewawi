<?php

/**
 * Anthropic Messages API with structured output, and the metadata of the fixed model for a connection test (check()).
 * The endpoints are fixed: certificate and host name verified, no proxy from the environment, no redirects, bounded time
 * and response size. The key is given by the caller and never appears in results, exceptions or debug output. No
 * fallback model or provider: a response of another model is invalid.
 */
final class DEEC_Ai_Anthropic implements DEEC_Ai_Provider
{
	public const URL = 'https://api.anthropic.com/v1/messages';
	public const MODELS = 'https://api.anthropic.com/v1/models/';
	public const VERSION = '2026-10-21';
	public const MAX_RESPONSE = 65536;
	private const MAX_MODEL = 16384;

	private string $key;

	public function __construct(#[\SensitiveParameter] string $key, private string $model, private int $timeout = 60)
	{
		if (!self::valid($key)) throw new InvalidArgumentException('invalid_key');
		if (!preg_match('/^[a-z0-9.-]{3,64}$/D', $model)) throw new InvalidArgumentException('invalid_model');
		$this->key = $key;
	}

	/** Format of an API key as accepted here, for every place a key is entered or read. */
	public static function valid(#[\SensitiveParameter] string $key): bool { return (bool)preg_match('/^[A-Za-z0-9_-]{20,400}$/D', $key); }

	public function __debugInfo(): array { return ['model' => $this->model]; }

	public function model(): string { return $this->model; }

	public function structured(string $instruction, string $content, array $schema, int $maxTokens): array
	{
		$body = json_encode(['model' => $this->model, 'max_tokens' => $maxTokens, 'system' => $instruction, 'messages' => [['role' => 'user', 'content' => $content]],
			'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		[$status, $response, $retry] = $this->request(self::URL, $body, self::MAX_RESPONSE, $this->timeout);
		// A transport failure, or an answer beyond the size limit (invalid).
		if (is_string($status)) return $status === 'invalid' ? ['status' => 'invalid', 'reason' => 'size'] : ['status' => $status];
		if (in_array($status, [401, 403], true)) return ['status' => 'auth'];
		if ($status === 429) return ['status' => 'ratelimit', 'retry' => $retry];
		if ($status >= 500 && $status <= 599) return ['status' => 'server'];
		if ($status >= 400 && $status <= 499) return ['status' => 'request'];
		if ($status !== 200) return ['status' => 'invalid', 'reason' => 'status'];
		return self::read($response, $this->model);
	}

	/**
	 * Checks a response body of status 200: the requested model, a complete turn and exactly one JSON text block. An unusable
	 * one is 'invalid' with a fixed reason that holds no content: body (no JSON), shape (no message), model (another model),
	 * max_tokens (cut off at the token limit), stop (ended otherwise), block (another kind of content), blocks (not exactly
	 * one text), json (text without JSON) or object (JSON without an object).
	 */
	public static function read(string $response, string $model): array
	{
		try { $message = json_decode($response, true, 32, JSON_THROW_ON_ERROR); } catch (JsonException $exception) { return ['status' => 'invalid', 'reason' => 'body']; }
		if (!is_array($message) || ($message['type'] ?? null) !== 'message' || !is_array($message['content'] ?? null)) return ['status' => 'invalid', 'reason' => 'shape'];
		if (($message['model'] ?? null) !== $model) return ['status' => 'invalid', 'reason' => 'model'];
		$usage = is_int($message['usage']['input_tokens'] ?? null) && is_int($message['usage']['output_tokens'] ?? null)
			? ['input' => $message['usage']['input_tokens'], 'output' => $message['usage']['output_tokens']] : null;
		if (($message['stop_reason'] ?? null) === 'refusal') return ['status' => 'refused', 'usage' => $usage];
		if (($message['stop_reason'] ?? null) !== 'end_turn') return ['status' => 'invalid', 'reason' => ($message['stop_reason'] ?? null) === 'max_tokens' ? 'max_tokens' : 'stop', 'usage' => $usage];
		$texts = [];
		foreach ($message['content'] as $block) {
			$type = is_array($block) ? ($block['type'] ?? null) : null;
			if ($type === 'text' && is_string($block['text'] ?? null)) $texts[] = $block['text'];
			elseif (!in_array($type, ['thinking', 'redacted_thinking'], true)) return ['status' => 'invalid', 'reason' => 'block', 'usage' => $usage];
		}
		if (count($texts) !== 1) return ['status' => 'invalid', 'reason' => 'blocks', 'usage' => $usage];
		try { $data = json_decode($texts[0], true, 4, JSON_THROW_ON_ERROR); } catch (JsonException $exception) { return ['status' => 'invalid', 'reason' => 'json', 'usage' => $usage]; }
		return is_array($data) && !array_is_list($data) ? ['status' => 'ok', 'data' => $data, 'usage' => $usage] : ['status' => 'invalid', 'reason' => 'object', 'usage' => $usage];
	}

	/**
	 * Connection test without any content: GET of the fixed model's metadata. ok only for a consistent answer naming this
	 * model; otherwise auth (key rejected), permission (no permission for this request, which does not prove an invalid
	 * key), model (model not available), ratelimit, server, network, tls, timeout or invalid. Nothing is sent but the key.
	 */
	public function check(): string
	{
		[$status, $response] = $this->request(self::MODELS . $this->model, null, self::MAX_MODEL, 20);
		if (is_string($status)) return $status === 'unclear' ? 'network' : $status;
		$mapped = [401 => 'auth', 403 => 'permission', 404 => 'model', 429 => 'ratelimit'][$status] ?? null;
		if ($mapped) return $mapped;
		if ($status >= 500 && $status <= 599) return 'server';
		if ($status !== 200) return 'invalid';
		try { $model = json_decode($response, true, 8, JSON_THROW_ON_ERROR); } catch (JsonException $exception) { return 'invalid'; }
		return is_array($model) && ($model['type'] ?? null) === 'model' && ($model['id'] ?? null) === $this->model ? 'ok' : 'invalid';
	}

	/**
	 * POST of $body or, without one, GET of the fixed $url. @return array{0: int|string, 1: string, 2: ?int} HTTP status or a
	 * failure status, body, Retry-After as a Unix time
	 */
	private function request(string $url, ?string $body, int $max, int $timeout): array
	{
		$response = ''; $retry = null; $oversize = false;
		$curl = curl_init($url);
		try {
			$options = [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*',
				CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => $timeout, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true,
				CURLOPT_HTTPHEADER => array_merge(['x-api-key: ' . $this->key, 'anthropic-version: ' . self::VERSION, 'accept: application/json'], $body === null ? [] : ['content-type: application/json', 'expect:']),
				CURLOPT_HEADERFUNCTION => static function ($handle, string $header) use (&$retry): int {
					if (preg_match('/^retry-after:\s*(\d{1,6})\s*$/i', $header, $match)) $retry = time() + min(86400, (int)$match[1]);
					return strlen($header);
				},
				CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use (&$response, &$oversize, $max): int {
					if (strlen($response) + strlen($data) > $max) { $oversize = true; return 0; }
					$response .= $data;
					return strlen($data);
				}];
			$options += $body === null ? [CURLOPT_HTTPGET => true] : [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body];
			curl_setopt_array($curl, $options);
			if (curl_exec($curl) === false) return [$oversize ? 'invalid' : self::failure(curl_errno($curl), (int)curl_getinfo($curl, CURLINFO_SIZE_UPLOAD) > 0 || (int)curl_getinfo($curl, CURLINFO_HTTP_CODE) > 0), '', null];
			return [(int)curl_getinfo($curl, CURLINFO_HTTP_CODE), $response, $retry];
		} finally { curl_close($curl); }
	}

	// Before the request was handed over a failure can be retried; afterwards it may have been processed.
	private static function failure(int $code, bool $sent): string
	{
		if (in_array($code, [CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CACERT, CURLE_SSL_CACERT_BADFILE, CURLE_SSL_CERTPROBLEM, CURLE_SSL_CIPHER], true)) return 'tls';
		if ($sent) return 'unclear';
		return $code === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'network';
	}
}
