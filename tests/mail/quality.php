<?php

// The mail sorting quality measurement (docs/mail-quality.md) in the mail test fixture: the labelled corpus in a tenant of
// its own, the AI answers of its cases through the stand-in, then what the inbox shows beside what it should show. A
// measurement, not an acceptance: misses are its result. It fails only when the corpus cannot be imported or answered.
// With QUALITY_REPORT=<file> the report is also written there as JSON. Synthetic data only; nothing reaches a network.
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/quality/measure.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$quality = new MailQuality(Mail_Model_Database::adapter());
$made = $quality->create($now);
if ($made['messages'] !== $made['cases'] || $made['checked'] !== $made['answers']) { echo 'FAIL: corpus not imported or answered: ' . json_encode($made) . "\n"; exit(1); }
$report = $quality->evaluate($now);
if (getenv('QUALITY_REPORT')) file_put_contents(getenv('QUALITY_REPORT'), json_encode(['at' => $now->format(DATE_ATOM)] + $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
echo MailQuality::text($report);
$misses = count(array_filter($report['cases'], static fn(array $case) => $case['miss'] !== []));
echo "PASS: measured {$made['messages']} cases ({$made['checked']} answered), $misses with a miss\n";
