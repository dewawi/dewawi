<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// Run with: php tests/site/slide-targets.php (no database required).

error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path;
});
require_once $root . '/application/modules/shops/views/helpers/Slide.php';

$checks = 0;

function checkSlide(bool $condition, string $message): void
{
	global $checks;
	$checks++;
	if (!$condition) throw new RuntimeException($message);
}

class SlideTargetView extends Zend_View
{
	public function SiteImage(string $source, string $alt = '', array $options = []): string
	{
		return '<img src="' . $this->escape($source) . '" alt="">';
	}

	public function translate($messageId)
	{
		return (string)$messageId;
	}

	public function baseUrl($path = null): string
	{
		return (string)$path;
	}
}

$view = new SlideTargetView();
$helper = new Zend_View_Helper_Slide();
$helper->setView($view);
$render = static function(string $target) use ($helper): string {
	return $helper->Slide([['url' => 'slide.png', 'title' => 'Slide', 'target' => $target]]);
};
$links = static fn(string $html): array => preg_match_all('~<a href="([^"]*)"~', $html, $match) ? $match[1] : [];

// Relative targets and web, mail and phone addresses stay links, escaped for the attribute.
foreach ([
	'/kontakt' => '/kontakt',
	'produkte/neu' => 'produkte/neu',
	'  /angebot  ' => '/angebot',
	'https://example.com/a?b=1&c=2' => 'https://example.com/a?b=1&amp;c=2',
	'http://example.com/' => 'http://example.com/',
	'mailto:info@example.com' => 'mailto:info@example.com',
	'tel:+49301234' => 'tel:+49301234',
	'/suche?q="x"' => '/suche?q=&quot;x&quot;',
] as $target => $href) {
	$html = $render($target);
	checkSlide($links($html) === [$href] && str_contains($html, '<img src="/media/slide/slide.png"'), 'Allowed slide target lost or changed: ' . $target . ' ' . json_encode($links($html)));
}

// Script, data and other schemes in every spelling a browser accepts, empty targets and private paths: picture without a link.
foreach (['', '   ', '#', 'javascript:alert(1)', 'JaVaScRiPt:alert(1)', " \x01javascript:alert(1)", "java\tscript:alert(1)", "java\nscript:alert(1)",
	'javascript&#58;alert(1)', 'javascript&#x3A;alert(1)', 'javascript&colon;alert(1)', 'javascript%3Aalert(1)', 'data:text/html;base64,PHNjcmlwdD4=',
	'vbscript:msgbox(1)', 'file:///etc/passwd', 'ftp://example.com/', '/files/library/secret.pdf', '../cache/x', 'media/../files/x'] as $target) {
	$html = $render($target);
	checkSlide($links($html) === [] && str_contains($html, '<img src="/media/slide/slide.png"') && !preg_match('~javascript|data:|vbscript|file:~i', $html), 'Unsafe slide target became a link: ' . json_encode($target));
}

echo "PASS: $checks slide target checks\n";
