<?php

/**
 * Provider-neutral request for one structured result. Callers define instruction, content and JSON schema and validate the
 * returned data themselves; only implementations know endpoints, headers, model names and response formats.
 * Result: ['status' => 'ok', 'data' => array, 'usage' => ?array{input: int, output: int}] or a failure status:
 * timeout (nothing was sent), network, tls, auth, ratelimit (with 'retry' as a Unix time when given), server, request
 * (refused as invalid), refused (declined by the model), invalid (unusable or unexpected response, with a fixed 'reason'
 * that holds no content) or unclear (the request may have been processed; never repeated automatically).
 */
interface DEEC_Ai_Provider
{
	public const RETRYABLE = ['timeout', 'network', 'tls', 'auth', 'ratelimit', 'server'];

	public function structured(string $instruction, string $content, array $schema, int $maxTokens): array;

	public function model(): string;
}
