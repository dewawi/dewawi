<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// Run with: php tests/ebay/description.php (no database required).
// The offer description of the eBay export: title, SKU, attribute titles, values and list entries are text, the template is filled
// in one pass, picture addresses stay inside their attribute, stored texts pass the rich text rules of the website;
// getProductLines builds the description only through these.

$root = dirname(__DIR__, 2);
define('BASE_PATH', $root);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
require $root . '/library/eBay/ebay.php';

$checks = 0;
function checkEbay(bool $condition, string $message): void
{
	global $checks;
	$checks++;
	if (!$condition) throw new RuntimeException($message);
}

$eBay = new eBay(1);
$row = static fn(string $title, string $value): string => $eBay->attributesHtml([['title' => $title, 'description' => $value]]);
$cell = static function(string $html): string {
	preg_match_all('#<td>(.*?)</td>#s', $html, $cells);
	return $cells[1][1] ?? '';
};

$html = $row('<script>alert(1)</script>', 'x');
checkEbay(str_contains($html, '<td>&lt;script&gt;alert(1)&lt;/script&gt;</td>') && !str_contains($html, '<script'), 'Attribute title is markup');
checkEbay($cell($row('Druck', 'a & b')) === 'a &amp; b' && $cell($row('Druck', '< 10 bar')) === '&lt; 10 bar', 'Attribute value is not text');
checkEbay($cell($row('Maß', 'Zoll " und Fuß \'')) === 'Zoll &quot; und Fuß &apos;', 'Quotes in a value are not masked');
checkEbay(!str_contains($row('Link', '<a href="https://x.invalid">y</a>'), '<a ') && str_contains($row('Link', '<a href="https://x.invalid">y</a>'), '&lt;a href=&quot;https://x.invalid&quot;&gt;y&lt;/a&gt;'), 'A link in a value stays a link');
checkEbay($cell($row('Liste', 'x<b>|y & z|')) === '<ul style="margin:0;padding-left:18px;"><li>x&lt;b&gt;</li><li>y &amp; z</li></ul>', 'List entries are not text or the list is no markup: ' . $cell($row('Liste', 'x<b>|y & z|')));
$drawing = $eBay->attributesHtml([['title' => 'Zeichnung', 'description' => 'drawing.pdf'], ['title' => 'Gewicht', 'description' => '80 kg']]);
checkEbay(!str_contains($drawing, 'drawing.pdf') && str_contains($drawing, '<td>Gewicht</td><td>80 kg</td>'), 'The drawing attribute is listed');
checkEbay($eBay->attributesHtml([]) === '' && str_starts_with($drawing, '<h2>Produkteigenschaften</h2><table id="attributes"><tr>') && str_ends_with($drawing, '</tr></table>'), 'Attribute table frame changed');

// One pass: a description that names a placeholder keeps it as text; unknown placeholders stay.
$filled = $eBay->fillTemplate('<div>%DESCRIPTION%</div><div>%ADDITIONALDATA%</div>%UNKNOWN%', ['%DESCRIPTION%' => 'Siehe %ADDITIONALDATA%', '%ADDITIONALDATA%' => 'X']);
checkEbay($filled === '<div>Siehe %ADDITIONALDATA%</div><div>X</div>%UNKNOWN%', 'Template is filled twice or loses text: ' . $filled);
$placeholders = ['%LOGO%', '%TITLE%', '%SKU%', '%IMAGE1%', '%IMAGE2%', '%DESCRIPTION%', '%EBAYDESCRIPTION%', '%SHOPDESCRIPTION%', '%SHOPDESCRIPTIONSHORT%', '%SHOPDESCRIPTIONMINI%', '%MANUFACTURERDESCRIPTION%', '%ADDITIONALDATA%'];
$values = array_combine($placeholders, array_map(static fn(string $key): string => 'v' . strtolower(trim($key, '%')), $placeholders));
$template = "<header>\n  %LOGO% -tt-%TITLE%</header>\n<p>%SKU%</p>" . implode(' ', array_slice($placeholders, 3));
$old = $template;
foreach ($values as $key => $value) $old = str_replace($key, $value, $old);
$old = trim(preg_replace('/\s+/', ' ', str_replace("\n", '', str_replace('-tt-', '', $old))));
checkEbay($eBay->fillTemplate($template, $values) === $old && !str_contains($old, '%'), 'Plain values are filled differently than before');

// Picture addresses cannot leave the src attribute.
$source = file_get_contents($root . '/library/eBay/ebay.php');
preg_match('/function getProductLines\b.*?\n\t}\n/s', $source, $lines);
$lines = $lines[0] ?? '';
checkEbay($eBay->imageHtml('https://shop.test/media/a" onerror="alert(1).jpg') === '<img src="https://shop.test/media/a&quot; onerror=&quot;alert(1).jpg"/>', 'A picture address breaks out of its attribute');
checkEbay($eBay->text('Kühler <b>5</b> & "Co"') === 'Kühler &lt;b&gt;5&lt;/b&gt; &amp; &quot;Co&quot;', 'Title text is markup');
checkEbay(str_contains($lines, '\'%TITLE%\' => $this->text($title)') && str_contains($lines, '\'%SKU%\' => $this->text($sku)'), 'Title or SKU enter the offer description as markup');
checkEbay(str_contains($lines, '$this->attributesHtml(') && str_contains($lines, '$this->fillTemplate(') && substr_count($lines, '$this->imageHtml(') === 2 && !str_contains($lines, '<img') && !str_contains($lines, "'<td>'.\$attribute") && !str_contains($lines, "str_replace('%"), 'getProductLines still builds the description by concatenation');

// Stored texts: unsafe markup disappears, ordinary rich text stays; plain text is sanitized before it becomes a paragraph.
$unsafe = $eBay->richText('<p onclick="x()">Text</p><script>alert(1)</script><iframe src="https://x.invalid"></iframe><form action="https://x.invalid"><input name="q"></form><a href="javascript:alert(1)">j</a>');
foreach (['<script', 'alert(1)', '<iframe', '<form', '<input', 'onclick', 'javascript:'] as $part) checkEbay(!str_contains($unsafe, $part), 'Unsafe markup kept in a description: ' . $part);
$rich = '<p>Leise <strong>und</strong> sparsam</p><ul><li>R290</li></ul><p><a href="https://example.test/datenblatt">Datenblatt</a></p>';
checkEbay($eBay->richText($rich) === $rich, 'Allowed rich text changed: ' . $eBay->richText($rich));
checkEbay($eBay->descriptionHtml("a < b\nc") === '<p>a &lt; b<br>c</p>' && $eBay->descriptionHtml('<p>x</p>') === '<p>x</p>' && $eBay->richText(null) === '', 'Plain text description not sanitized before it is wrapped');
$fields = ['$description = $this->descriptionHtml($item[\'description\'])', '$ebayDescription = $this->richText($item[\'ebaydescription\'], DEEC_HtmlSanitizer::MARKETPLACE)',
	'$shopDescription = $this->richText($item[\'shopdescription\'])', '$shopDescriptionShort = $this->richText($item[\'shopdescriptionshort\'])', '$shopDescriptionMini = $this->richText($item[\'shopdescriptionmini\'])',
	'$this->richText($manufacturers[$item[\'manufacturerid\']][\'description\'] ?? \'\', DEEC_HtmlSanitizer::MARKETPLACE)'];
foreach ($fields as $field) checkEbay(str_contains($lines, $field), 'A stored text enters the offer without its rich text rules: ' . $field);
checkEbay(!preg_match('/(?:escription\w*) = \$item\[\'\w*description/i', $lines), 'A stored text is taken over unsanitized');

// Marketplace texts keep tables and https pictures; unsafe markup disappears there as well.
$table = '<table><tr><th colspan="2">Technik</th></tr><tr><td>A</td><td>B</td></tr></table><p><img src="https://cdn.example.test/a.jpg" alt="Bild"></p>';
checkEbay($eBay->richText($table, DEEC_HtmlSanitizer::MARKETPLACE) === $table, 'Marketplace text loses its table or https picture: ' . $eBay->richText($table, DEEC_HtmlSanitizer::MARKETPLACE));
checkEbay(!str_contains($eBay->richText($table), '<table') && !str_contains($eBay->richText($table), '<img'), 'Shop texts follow other rules than the website');
$marketUnsafe = $eBay->richText('<table onclick="x()"><tr><td><script>alert(1)</script>A</td></tr></table><img src="http://cdn.example.test/a.jpg"><img src="data:image/png;base64,AAAA"><img src="//cdn.example.test/a.jpg"><img src="pictures/a.jpg"><a href="javascript:alert(1)">j</a><iframe></iframe>', DEEC_HtmlSanitizer::MARKETPLACE);
checkEbay($marketUnsafe === '<table><tr><td>A</td></tr></table>j', 'Marketplace text keeps unsafe markup or a picture without https: ' . $marketUnsafe);

echo 'PASS: ' . $checks . ' eBay description checks' . PHP_EOL;
