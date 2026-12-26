<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Run with: php tests/security/html-sanitizer.php [directory] (no database). With a directory, the sanitized corpus is
// written there for html-sanitizer-browser.py, which renders it in Chromium; "resanitize" re-reads its serializations.
error_reporting(E_ALL & ~E_DEPRECATED);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); }, E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance()->registerNamespace('DEEC_');
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
$checks = 0;
$failures = [];
function check(bool $condition, string $message): void
{
	global $checks, $failures;
	$checks++;
	if (!$condition) $failures[] = $message;
}

// The schemas of every editor field with the 'html' format, read from the real forms and site blocks.
$schemas = [];
require_once $root . '/application/modules/items/models/DbTable/Item.php';
require_once $root . '/application/modules/shops/models/DbTable/Item.php';
foreach (['items/forms/Item.php' => 'Items_Form_Item', 'admin/forms/Category.php' => 'Admin_Form_Category', 'admin/forms/Page.php' => 'Admin_Form_Page', 'admin/forms/Tag.php' => 'Admin_Form_Tag',
	'admin/forms/Shop.php' => 'Admin_Form_Shop', 'tasks/forms/Task.php' => 'Tasks_Form_Task'] as $file => $class) {
	require_once $root . '/application/modules/' . $file;
	foreach ((new $class())->getElements() as $name => $element) if (($element['format']['type'] ?? '') === 'html') $schemas["$class::$name"] = $element['format'];
}
foreach (array_keys(DEEC_Site_Block::getDefinitions()) as $type) {
	foreach (DEEC_Site_Block::getFormatSchema($type) as $name => $format) if (($format['type'] ?? '') === 'html') $schemas["block:$type::$name"] = $format;
}
check(count($schemas) >= 23, 'Editor HTML schemas were not found: ' . count($schemas));
// The documented defaults of the 'html' format (images from any web address) and the rendering of stored rich text.
$schemas['default'] = ['type' => 'html'];
$schemas['rich text'] = ['type' => 'html'] + DEEC_HtmlSanitizer::RICH_TEXT;
$schemas['email history'] = ['type' => 'html'] + DEEC_HtmlSanitizer::EMAIL;
$schemas['marketplace'] = ['type' => 'html'] + DEEC_HtmlSanitizer::MARKETPLACE;
$styles = ['text-align', 'color', 'background-color', 'font-size', 'font-weight', 'font-style', 'text-decoration', 'line-height', 'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
	'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'width', 'max-width', 'height'];
$sanitize = static fn(string $html, array $schema): string => (string)(DEEC_Filter::applyAll(['value' => $html], ['value' => $schema])['value'] ?? '');

if (($argv[1] ?? '') === 'resanitize') {
	// Browser serializations of the sanitized corpus must sanitize to the same markup again.
	$corpus = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
	$changed = [];
	foreach ($corpus as $case) if ($sanitize($case['browser'], $schemas[$case['schema']]) !== $case['output']) $changed[] = $case['id'];
	echo json_encode(['cases' => count($corpus), 'changed' => $changed]), "\n";
	exit($changed ? 1 : 0);
}

// Unsafe input: scripts, foreign content, raw-text elements, event handlers, attribute breakouts and obfuscated URLs.
$url = ['javascript:alert(1)', 'JaVaScRiPt:alert(1)', ' javascript:alert(1)', "\x01javascript:alert(1)", '&#1;javascript:alert(1)', 'java&#x09;script:alert(1)', "java\tscript:alert(1)", 'java&#10;script:alert(1)',
	'java&#13;script:alert(1)', '&#106avascript:alert(1)', '&#0000106avascript:alert(1)', '&#x6a;avascript&#x3a;alert(1)', '&#X6A;avascript:alert(1)', 'javascript&colon;alert(1)', 'jav&Tab;ascript:alert(1)',
	'&amp;#106avascript:alert(1)', '&amp;#x6a;avascript:alert(1)', "java\0script:alert(1)", 'vbscript:msgbox(1)', 'data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==',
	'data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+', '&#x6A&#x61&#x76&#x61&#x73&#x63&#x72&#x69&#x70&#x74&#x3A;alert(1)', '%6Aavascript:alert(1)', 'javascript://%0aalert(1)',
	'&#00000000000000106avascript:alert(1)', '&amp;#00000000000000106avascript:alert(1)', '&amp;#x00000000006a;avascript:alert(1)', '&amp;amp;#106;avascript:alert(1)'];
// Character references as browsers decode them: numeric ones also without semicolon and with any number of leading zeros.
$references = static fn(string $value): string => html_entity_decode(preg_replace_callback('~&#(?:x([0-9a-f]+)|([0-9]+));?~i', static function (array $match): string {
	$code = $match[1] !== '' ? (int)hexdec($match[1]) : (int)$match[2];
	return mb_chr($code > 0 && $code <= 0x10FFFF ? $code : 0xFFFD, 'UTF-8') ?: "\u{FFFD}";
}, $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
$unsafe = [];
foreach ($url as $i => $value) {
	$unsafe["href $i"] = '<a href="' . $value . '">link</a>';
	$unsafe["src $i"] = '<img src="' . $value . '" alt="i">';
	$unsafe["unquoted href $i"] = '<a href=' . str_replace(' ', '', $value) . '>link</a>';
}
$unsafe += [
	'S1-09 entity without semicolon' => '<a href="&#106avascript:alert(1)">x</a>',
	'S1-09 attribute breakout' => '<p title="a onx=b">t</p>"/onmouseover=alert(document.domain)//',
	'event handler' => '<p title="x" onmouseover="alert(1)">t</p>',
	'unquoted event handler' => '<p title=x onmouseover=alert(1)>t</p>',
	'uppercase event handler' => "<p title='x' ONMOUSEOVER='alert(1)'>t</p>",
	'slash separated handler' => '<p/onmouseover=alert(1)>t</p>',
	'handler in title' => '<p title="&quot; onmouseover=alert(1) x=&quot;">t</p>',
	'closing tag in title' => '<a href="/x" title="&quot;&gt;&lt;img src=x onerror=alert(1)&gt;">t</a>',
	'image handler' => '<img src="/media/a.png" onerror="alert(1)" alt="a">',
	'image handler unquoted' => '<img src=/media/a.png onerror=alert(1)//>',
	'srcset' => '<img src="/media/a.png" srcset="javascript:alert(1)" alt="a">',
	'script' => '<script>alert(1)</script>',
	'external script' => '<SCRIPT SRC=//evil.invalid/x.js></SCRIPT>',
	'split script' => '<scr<script>ipt>alert(1)</script>',
	'nested script' => '<<script>script>alert(1)<</script>/script>',
	'nul script' => "<scr\0ipt>alert(1)</scr\0ipt>",
	'svg onload' => '<svg onload=alert(1)>',
	'svg script' => '<svg><script>alert(1)</script></svg>',
	'svg style mxss' => '<svg><p><style><img src=x onerror=alert(1)></style></p></svg>',
	'math mxss' => '<math><mtext><table><mglyph><style><img src=x onerror=alert(1)>',
	'math mtext mxss' => '<math><mtext><h1><a><h6></a></h6><mglyph><svg><mtext><textarea><a title="</textarea><img src=x onerror=alert(1)>"></textarea>',
	'noscript mxss' => '<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>',
	'template' => '<template><img src=x onerror=alert(1)></template>',
	'iframe srcdoc' => '<iframe srcdoc="<script>alert(1)</script>"></iframe>',
	'iframe javascript' => '<iframe src="javascript:alert(1)"></iframe>',
	'style element' => '<style>@import "//evil.invalid/x.css"; *{color:red}</style><p>t</p>',
	'form action' => '<form action="javascript:alert(1)"><button formaction="javascript:alert(1)">x</button><input autofocus onfocus=alert(1)></form>',
	'object' => '<object data="javascript:alert(1)"></object><embed src="javascript:alert(1)">',
	'base' => '<base href="javascript:alert(1)//"><a href="x">x</a>',
	'meta refresh' => '<meta http-equiv="refresh" content="0;url=javascript:alert(1)">',
	'textarea' => '<textarea><img src=x onerror=alert(1)></textarea>',
	'title' => '<title><img src=x onerror=alert(1)></title>',
	'xmp' => '<xmp><img src=x onerror=alert(1)></xmp>',
	'plaintext' => '<p>a</p><plaintext><img src=x onerror=alert(1)>',
	'comment' => '<!--<img src=x onerror=alert(1)>-->',
	'broken comment' => '<!--><img src=x onerror=alert(1)>-->',
	'cdata' => '<![CDATA[<img src=x onerror=alert(1)>]]>',
	'processing instruction' => '<?xml-stylesheet href="javascript:alert(1)"?><p>t</p>',
	'nested links' => '<a href="/x"><a href="javascript:alert(1)">nested</a></a>',
	'unclosed attribute' => '<p title="unterminated>x</p><img src=x onerror=alert(1)>',
	'stray end tags' => '</p></div><img src=x onerror=alert(1)>',
	'content after body' => '<p>x</p></body></html><img src=x onerror=alert(1)><p>after</p>',
	'body handler' => '<body onload=alert(1)><p>t</p></body>',
	'details toggle' => '<details open ontoggle=alert(1)><summary>s</summary></details>',
	'marquee' => '<marquee onstart=alert(1)>m</marquee>',
	'style url' => '<p style="background:url(javascript:alert(1))">t</p>',
	'style image' => '<p style="color:red;background-image:url(//evil.invalid/x)">t</p>',
	'style expression' => '<p style="width:expression(alert(1))">t</p>',
	'style escape' => '<p style="color: re\\d; width: u\\72l(x)">t</p>',
	'style behavior' => '<p style="font-size: 10px; behavior: url(x.htc)">t</p>',
	'style breakout' => '<p style="color:red}</style><script>alert(1)</script>">t</p>',
	'style comment' => '<p style="width:ur/**/l(x); color:red">t</p>',
	'style entity' => '<p style="background:&#x75;rl(javascript:alert(1))">t</p>',
	'managed media protocol relative' => '<img src="//evil.invalid/media/a.png" alt="a">',
	'managed media backslash' => '<img src="/\\evil.invalid/media/a.png" alt="a">',
	'managed media backslashes' => '<img src="\\\\evil.invalid\\media\\a.png" alt="a">',
	'managed media external' => '<img src="https://evil.invalid/media/a.png" alt="a">',
	'managed media traversal' => '<img src="/media/../files/secret.png" alt="a">',
	'managed media encoded traversal' => '<img src="/media/%2e%2e/files/secret.png" alt="a">',
	'https image plain http' => '<img src="http://evil.invalid/a.png" alt="a">',
	'https image without host' => '<img src="https:/evil.invalid/a.png" alt="a"><img src="https:///a.png" alt="b">',
	'https image encoded scheme' => '<img src="https&#58;//evil.invalid/a.png" alt="a"><img src="%68ttps://evil.invalid/a.png" alt="b">',
	'https image data' => '<img src="data:image/png;base64,AAAA" alt="a"><img src="https://evil.invalid/a.png&quot; onerror=&quot;alert(1)" alt="b">',
	'stored file link' => '<a href="/files/attachments/contacts/1/secret.pdf">f</a><a href="../files/x">g</a><a href="/library/x">h</a>',
	'invalid utf-8' => "<p>\xff\xfe<img src=x onerror=alert(1)></p>",
	'deep nesting' => str_repeat('<div>', 400) . '<img src=x onerror=alert(1)>' . str_repeat('</div>', 400),
	'link with target' => '<a href="/x" target="_blank" ping="//evil.invalid" rel="opener">x</a>',
	'style layout' => '<p style="position: fixed; top: 0; left: 0; z-index: 9999; display: block; content: \'x\'; color: blue">t</p>',
	'stored file encoded' => '<a href="/%66iles/attachments/x.pdf">f</a><a href="/shop/%2e%2e/library/x">g</a><a href="\\files\\x">h</a>',
];

// Legitimate editor content keeps its formatting; output is stable under repeated sanitizing.
$legit = [
	'tinymce' => ['<h2 style="text-align: center;">Pumpen &amp; Zubehör</h2><p>Text mit <strong>fett</strong>, <em>kursiv</em> und <span style="color: rgb(224, 62, 45);">Farbe</span>.</p><ul><li>Eins</li><li>Zwei</li></ul><ol><li>Erstens</li></ol><p><a href="https://example.invalid/datenblatt.pdf" title="Datenblatt">Datenblatt</a>, <a href="/kontakt">Kontakt</a>, <a href="mailto:info@example.invalid">E-Mail</a>, <a href="tel:+49123456">Telefon</a></p>',
		'<h2 style="text-align: center">Pumpen &amp; Zubehör</h2><p>Text mit <strong>fett</strong>, <em>kursiv</em> und <span style="color: rgb(224, 62, 45)">Farbe</span>.</p><ul><li>Eins</li><li>Zwei</li></ul><ol><li>Erstens</li></ol><p><a href="https://example.invalid/datenblatt.pdf" title="Datenblatt">Datenblatt</a>, <a href="/kontakt">Kontakt</a>, <a href="mailto:info@example.invalid">E-Mail</a>, <a href="tel:+49123456">Telefon</a></p>'],
	'text and entities' => ["<p>Preis &lt; 100 &euro; &nbsp;– \"Zitat\" 'Apostroph' Ä Ö ü 日本語 😀</p>", "<p>Preis &lt; 100 € &nbsp;– \"Zitat\" 'Apostroph' Ä Ö ü 日本語 😀</p>"],
	'escaped markup text' => ['<p>&lt;script&gt;alert(1)&lt;/script&gt; &amp;amp;</p>', '<p>&lt;script&gt;alert(1)&lt;/script&gt; &amp;amp;</p>'],
	'line breaks' => ["<p>Zeile 1<br>Zeile 2<br />Zeile 3</p>\n<p style=\"padding-left: 40px; line-height: 1.5; font-size: 14pt; font-weight: bold; text-decoration: underline; margin: 0 0 1em 0; background-color: #ffff00;\">Eingerückt</p>",
		"<p>Zeile 1<br>Zeile 2<br>Zeile 3</p>\n<p style=\"padding-left: 40px; line-height: 1.5; font-size: 14pt; font-weight: bold; text-decoration: underline; margin: 0 0 1em 0; background-color: #ffff00\">Eingerückt</p>"],
	'anchor' => ['<h3 id="technik" class="dw-anchor">Technik</h3><p><a href="#technik">Zur Technik</a> <a id="oben"></a></p>', '<h3 id="technik" class="dw-anchor">Technik</h3><p><a href="#technik">Zur Technik</a> <a id="oben"></a></p>'],
	'relative query link' => ['<p><a href="shop/kategorie?seite=2&amp;sort=preis#liste">Weiter</a></p>', '<p><a href="shop/kategorie?seite=2&amp;sort=preis#liste">Weiter</a></p>'],
	'pasted document' => ['<title>Kopie</title><style>p{color:red}</style><p>Erster</p></body></html><p>Danach</p>', '<p>Erster</p><p>Danach</p>'],
	'invalid encoding' => ["<p>Grüße \xff\xfe aus Köln</p>", '<p>Grüße ?? aus Köln</p>'],
];
$media = ['<p><img src="/media/items/pumpe.png" alt="Pumpe" width="300" height="200"> <img src="media/header/logo.png" alt=""> <img src="/erp/media/a%20b.png" alt="Leerzeichen"></p>',
	'<p><img src="/media/items/pumpe.png" alt="Pumpe" width="300" height="200"> <img src="media/header/logo.png" alt=""> <img src="/erp/media/a%20b.png" alt="Leerzeichen"></p>'];

// Email templates and signatures: tables, borders, fonts and images from web addresses.
$email = ['<table style="border-collapse: collapse; width: 100%;" border="1" cellpadding="4" cellspacing="0"><thead><tr><th style="text-align: left; border-bottom: 1px solid #cccccc;">Position</th><th>Menge</th></tr></thead><tbody><tr><td valign="top">Pumpe &amp; Zubehör</td><td align="right" colspan="2">2</td></tr></tbody></table><p style="font-family: Arial, sans-serif;">Mit freundlichen Grüßen<br><img src="https://www.example.invalid/media/header/logo.png" alt="Firma" width="120"></p><blockquote>Zitat <i>alt</i></blockquote>',
	'<table style="border-collapse: collapse; width: 100%" border="1" cellpadding="4" cellspacing="0"><thead><tr><th style="text-align: left; border-bottom: 1px solid #cccccc">Position</th><th>Menge</th></tr></thead><tbody><tr><td valign="top">Pumpe &amp; Zubehör</td><td align="right" colspan="2">2</td></tr></tbody></table><p style="font-family: Arial, sans-serif">Mit freundlichen Grüßen<br><img src="https://www.example.invalid/media/header/logo.png" alt="Firma" width="120"></p><blockquote>Zitat <i>alt</i></blockquote>'];

$corpus = [];
foreach ($schemas as $schemaName => $schema) {
	$tags = $schema['allowTags'] ?? DEEC_HtmlSanitizer::DEFAULT_TAGS;
	$attributes = $schema['allowAttribs'] ?? DEEC_HtmlSanitizer::DEFAULT_ATTRIBUTES;
	foreach ($unsafe as $caseName => $html) {
		$output = $sanitize($html, $schema);
		$corpus[] = ['id' => count($corpus), 'schema' => $schemaName, 'case' => $caseName, 'input' => $html, 'output' => $output, 'managed' => !empty($schema['managedMediaOnly']), 'https' => !empty($schema['httpsImages']), 'tags' => array_values($tags), 'attributes' => array_values($attributes)];
		// Canonical markup: escaped text, allowed elements, double-quoted escaped attribute values only.
		check(preg_match('~^(?:[^<>]|<(?:[a-z0-9]+)(?: [a-z]+="[^"<>]*")*>|</[a-z0-9]+>)*$~D', $output) === 1, "Non-canonical output for $caseName in $schemaName: $output");
		preg_match_all('~<([a-z0-9]+)((?: [a-z]+="[^"<>]*")*)>~', $output, $elements, PREG_SET_ORDER);
		foreach ($elements as [, $element, $attributeList]) {
			check(in_array($element, $tags, true), "Element $element not allowed in $schemaName: $caseName");
			preg_match_all('~ ([a-z]+)="([^"]*)"~', $attributeList, $pairs, PREG_SET_ORDER);
			foreach ($pairs as [, $attribute, $value]) {
				check(in_array($attribute, $attributes, true) && !str_starts_with($attribute, 'on'), "Attribute $attribute not allowed in $schemaName: $caseName");
				$decoded = $references($value);
				if ($attribute === 'href' || $attribute === 'src') {
					$browser = trim(str_replace(["\t", "\n", "\r"], '', $decoded), "\x00..\x20");
					// Also decoded once more, as a consumer that decodes stored values again would read it.
					foreach ([$browser, $references($browser), rawurldecode($browser)] as $variant) {
						$variant = trim(str_replace(["\t", "\n", "\r"], '', $variant), "\x00..\x20");
						check(!preg_match('~^[a-z][a-z0-9+.-]*:~i', $variant) || preg_match('~^(?:https?|mailto|tel):~i', $variant), "Unsafe URL in $schemaName: $caseName => $variant");
					}
					// Marketplace texts may also show pictures whose every reading is an absolute https address with a host.
					$https = !empty($schema['httpsImages']) && !array_filter([$browser, $references($browser), rawurldecode($browser)], static fn(string $variant): bool => !preg_match('~^https://[^/\\\\?#]+~i', $variant));
					if ($attribute === 'src' && !empty($schema['managedMediaOnly'])) check($https || (preg_match('~^(?:/[^/\\\\]|media/)~', $browser) && str_contains($browser, 'media/') && !str_contains(rawurldecode($browser), '..')), "Unmanaged image in $schemaName: $caseName => $browser");
				}
				if ($attribute === 'href') check(!preg_match('~(?:^|[/\\\\])(?:\.\.|files|cache|library)(?:[/\\\\]|$)~i', rawurldecode((string)parse_url(str_replace('\\', '/', $decoded), PHP_URL_PATH))), "Link to stored files in $schemaName: $caseName => $decoded");
				if ($attribute === 'style') foreach (explode('; ', $decoded) as $declaration) check(in_array(explode(':', $declaration)[0], $schema['allowStyles'] ?? $styles, true), "Style property not allowed in $schemaName: $caseName => $declaration");
				if ($attribute === 'style') check(!preg_match('~url|expression|\\\\|/\*|behavior|import~i', $decoded), "Unsafe style in $schemaName: $caseName => $decoded");
			}
		}
		check($sanitize($output, $schema) === $output, "Sanitizing again changed $caseName in $schemaName");
	}
	foreach ($legit + ($schema['managedMediaOnly'] ?? false ? ['media' => $media] : []) + (isset($schema['allowStyles']) ? ['email template' => $email] : []) as $caseName => [$html, $expected]) {
		if (!in_array('style', $attributes, true)) $expected = preg_replace('~ style="[^"]*"~', '', $expected);
		if (!in_array('id', $attributes, true)) $expected = str_replace([' id="technik"', '<a id="oben"></a>'], '', $expected);
		if (!in_array('class', $attributes, true)) $expected = str_replace(' class="dw-anchor"', '', $expected);
		foreach (['h2', 'h3', 'ul', 'ol', 'li', 'span', 'img', 'a'] as $element) if (!in_array($element, $tags, true)) $expected = preg_replace('~</?' . $element . '\b[^>]*>~', '', $expected);
		$output = $sanitize($html, $schema);
		$corpus[] = ['id' => count($corpus), 'schema' => $schemaName, 'case' => 'legit ' . $caseName, 'input' => $html, 'output' => $output, 'managed' => !empty($schema['managedMediaOnly']), 'https' => !empty($schema['httpsImages']), 'expected' => $expected, 'tags' => array_values($tags), 'attributes' => array_values($attributes)];
		check($output === $expected, "Legitimate $caseName changed in $schemaName:\n  $output\n  $expected");
		check($sanitize($output, $schema) === $output, "Sanitizing legitimate $caseName again changed it in $schemaName");
	}
}

// Rendering stored rich text applies the editor rules to existing content as well, also with images from managed media.
$stored = '<h2 style="color: red" onclick="alert(1)">Alt</h2><p><a href="&#106avascript:alert(1)">x</a><img src="/media/a.png" alt="a"><img src="https://evil.invalid/x.png" alt="b"></p><script>alert(1)</script>';
check(DEEC_HtmlSanitizer::sanitize($stored) === '<h2 style="color: red">Alt</h2><p>x<img src="/media/a.png" alt="a"></p>', 'Stored rich text rendering changed: ' . DEEC_HtmlSanitizer::sanitize($stored));
// Marketplace texts keep tables and https pictures; every other policy keeps its rules for pictures from web addresses.
$offer = '<table><tr><th colspan="2">Technik</th></tr><tr><td>A</td><td rowspan="2">B</td></tr></table><p><img src="https://cdn.example.test/a.jpg" alt="Bild"><img src="/media/a.png" alt="a"></p>';
check(DEEC_HtmlSanitizer::sanitize($offer, DEEC_HtmlSanitizer::MARKETPLACE) === $offer, 'Marketplace text lost its table or pictures: ' . DEEC_HtmlSanitizer::sanitize($offer, DEEC_HtmlSanitizer::MARKETPLACE));
check(DEEC_HtmlSanitizer::sanitize($offer) === 'TechnikAB<p><img src="/media/a.png" alt="a"></p>', 'Rich text rules changed for tables or web pictures: ' . DEEC_HtmlSanitizer::sanitize($offer));
check(DEEC_HtmlSanitizer::sanitize('<img src="http://cdn.example.test/a.jpg"><img src="//cdn.example.test/a.jpg"><img src="data:image/png;base64,AAAA"><img src="pictures/a.jpg">', DEEC_HtmlSanitizer::MARKETPLACE) === '', 'Marketplace text keeps a picture without https address or managed media');
check(DEEC_HtmlSanitizer::sanitize('') === '' && DEEC_HtmlSanitizer::sanitize('  ') === '' && DEEC_Filter::applyAll(['v' => ' '], ['v' => ['type' => 'html']])['v'] === null, 'Empty rich text changed');

if (isset($argv[1])) file_put_contents($argv[1] . '/corpus.json', json_encode($corpus, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
foreach (array_slice($failures, 0, 40) as $failure) fwrite(STDERR, "FAIL: $failure\n");
if ($failures) { fwrite(STDERR, count($failures) . " of $checks checks failed\n"); exit(1); }
echo 'PASS: ' . $checks . ' HTML sanitizer checks (' . count($schemas) . ' editor schemas, ' . count($unsafe) . " unsafe and " . (count($legit) + 1) . " legitimate inputs, repeated sanitizing)\n";
