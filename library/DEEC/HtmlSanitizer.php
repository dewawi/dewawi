<?php

/**
 * Allowlist sanitizer for editor HTML ('html' format of DEEC_Filter) and for rendering stored rich text.
 * libxml only parses; the result is serialized here with every text and attribute value escaped, so the browser
 * reads exactly the values that were checked (libxml's own serializer leaves "&" in URL attributes unescaped).
 * Raw-text, foreign (SVG/MathML) and active elements are dropped with their content and never written back.
 */
final class DEEC_HtmlSanitizer
{
	public const DEFAULT_TAGS = ['a', 'p', 'span', 'img', 'div', 'br', 'strong', 'b', 'em', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
	public const DEFAULT_ATTRIBUTES = ['href', 'src', 'title', 'alt', 'class', 'width', 'height'];

	// Stored rich text of the editors (union of their field schemas), with images only from managed media.
	public const RICH_TEXT = [
		'allowTags' => self::DEFAULT_TAGS,
		'allowAttribs' => ['href', 'src', 'title', 'alt', 'class', 'id', 'style', 'width', 'height'],
		'managedMediaOnly' => true,
	];

	// Offer texts for external marketplaces: rich text with tables; pictures from managed media or absolute https addresses.
	public const MARKETPLACE = [
		'allowTags' => [...self::DEFAULT_TAGS, 'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td'],
		'allowAttribs' => ['href', 'src', 'title', 'alt', 'class', 'id', 'style', 'width', 'height', 'colspan', 'rowspan'],
		'managedMediaOnly' => true,
		'httpsImages' => true,
	];

	// Display of stored email bodies: formatting, tables, links and images of signatures and templates, without classes or ids.
	public const EMAIL = [
		'allowTags' => ['a', 'p', 'span', 'img', 'div', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'hr', 'pre', 'code',
			'sub', 'sup', 'small', 'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td'],
		'allowAttribs' => ['href', 'src', 'title', 'alt', 'style', 'width', 'height', 'colspan', 'rowspan', 'align', 'valign', 'border', 'cellpadding', 'cellspacing'],
		'allowStyles' => [...self::STYLES, 'font-family', 'vertical-align', 'white-space', 'border', 'border-top', 'border-right', 'border-bottom', 'border-left', 'border-color', 'border-style',
			'border-width', 'border-collapse', 'border-spacing', 'border-radius', 'list-style-type'],
	];

	// Field schemas can only choose from these; any other element is unwrapped to its content.
	private const ELEMENTS = ['a', 'abbr', 'b', 'blockquote', 'br', 'caption', 'code', 'del', 'div', 'em', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'img', 'ins', 'li', 'ol', 'p', 'pre', 's', 'small',
		'span', 'strong', 'sub', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'u', 'ul'];
	private const DROPPED = ['applet', 'audio', 'base', 'button', 'canvas', 'embed', 'form', 'frame', 'frameset', 'head', 'iframe', 'input', 'link', 'listing', 'math', 'meta', 'noembed', 'noframes',
		'noscript', 'object', 'option', 'param', 'plaintext', 'script', 'select', 'source', 'style', 'svg', 'template', 'textarea', 'title', 'track', 'video', 'xmp'];
	private const VOID = ['br', 'hr', 'img'];
	private const ATTRIBUTES = ['href', 'src', 'title', 'alt', 'class', 'id', 'style', 'width', 'height', 'colspan', 'rowspan', 'align', 'valign', 'border', 'cellpadding', 'cellspacing'];
	private const STYLES = ['text-align', 'color', 'background-color', 'font-size', 'font-weight', 'font-style', 'text-decoration', 'line-height', 'margin', 'margin-top', 'margin-right',
		'margin-bottom', 'margin-left', 'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'width', 'max-width', 'height'];

	/** @param array $policy allowTags, allowAttribs and managedMediaOnly as in the 'html' format of DEEC_Filter; allowStyles narrows or widens the CSS properties;
	 * httpsImages also keeps pictures with an absolute https address beside managed media */
	public static function sanitize(string $html, array $policy = self::RICH_TEXT): string
	{
		$html = str_replace("\0", '', mb_scrub($html, 'UTF-8'));
		if (trim($html) === '') return '';
		$rules = [
			'tags' => array_intersect(array_map('strtolower', $policy['allowTags'] ?? self::DEFAULT_TAGS), self::ELEMENTS),
			'attributes' => array_intersect(array_map('strtolower', $policy['allowAttribs'] ?? self::DEFAULT_ATTRIBUTES), self::ATTRIBUTES),
			'managed' => !empty($policy['managedMediaOnly']),
			'https' => !empty($policy['httpsImages']),
			'styles' => $policy['allowStyles'] ?? self::STYLES,
		];

		$document = new DOMDocument();
		$errors = libxml_use_internal_errors(true);
		try {
			$document->loadHTML('<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $html . '</body></html>', LIBXML_NONET);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($errors);
		}

		// libxml moves content after a stray </body> or </html> into further elements, so the whole document is read;
		// html and body are unwrapped like any element that is not allowed.
		return trim(self::children($document, $rules));
	}

	// A stored link target under the rule of rich-text links: relative, http, https, mailto or tel; null for anything else.
	public static function href(string $value): ?string
	{
		return self::url($value, 'href', false);
	}

	private static function children(DOMNode $parent, array $rules): string
	{
		$html = '';
		foreach ($parent->childNodes as $node) $html .= self::node($node, $rules);
		return $html;
	}

	private static function node(DOMNode $node, array $rules): string
	{
		// CDATA sections are text in HTML; comments and processing instructions are dropped.
		if ($node instanceof DOMText) return str_replace("\u{00A0}", '&nbsp;', htmlspecialchars($node->data, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'));
		if (!$node instanceof DOMElement) return '';

		$name = strtolower($node->nodeName);
		if (in_array($name, self::DROPPED, true)) return '';
		$content = self::children($node, $rules);
		if (!in_array($name, $rules['tags'], true)) return $content;

		$attributes = self::attributes($node, $name, $rules);
		if ($name === 'img' && !isset($attributes['src'])) return '';
		if ($name === 'a' && !isset($attributes['href']) && !isset($attributes['id'])) return $content;

		$html = '<' . $name;
		foreach ($attributes as $attribute => $value) $html .= ' ' . $attribute . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
		return in_array($name, self::VOID, true) ? $html . '>' : $html . '>' . $content . '</' . $name . '>';
	}

	private static function attributes(DOMElement $element, string $name, array $rules): array
	{
		$attributes = [];
		foreach ($element->attributes as $attribute) {
			$key = strtolower($attribute->nodeName);
			if (isset($attributes[$key]) || !in_array($key, $rules['attributes'], true)) continue;
			if (($key === 'href' && $name !== 'a') || ($key === 'src' && $name !== 'img')) continue;
			$value = match ($key) {
				'href', 'src' => self::url($attribute->value, $key, $rules['managed'], $rules['https']),
				'style' => self::style($attribute->value, $rules['styles']),
				default => $attribute->value,
			};
			if ($value !== null) $attributes[$key] = $value;
		}
		return $attributes;
	}

	// Checks the URL as the browser reads it (without tabs and newlines, without C0 controls and spaces at both ends),
	// and once more entity or percent decoded for consumers that decode stored values again.
	private static function url(string $value, string $attribute, bool $managed, bool $https = false): ?string
	{
		$url = self::browserUrl($value);
		if ($url === '' || ($attribute === 'href' && $url === '#')) return null;
		$schemes = [];
		foreach ([$url, self::decodeReferences($url), rawurldecode($url)] as $variant) {
			if (preg_match('~^([a-z][a-z0-9+.-]*):~i', self::browserUrl($variant), $match)) $schemes[] = strtolower($match[1]);
		}
		if (array_diff($schemes, $attribute === 'src' ? ['http', 'https'] : ['http', 'https', 'mailto', 'tel'])) return null;
		$scheme = $schemes[0] ?? null;

		// Browsers read backslashes in web URLs as slashes.
		$normalized = str_replace('\\', '/', $url);
		$path = rawurldecode((string)parse_url($normalized, PHP_URL_PATH));
		if ($attribute === 'src' && $managed) {
			// Every reading of the address is https and names a host; anything else must be managed media.
			if ($https && $schemes && !array_diff($schemes, ['https']) && (string)parse_url($normalized, PHP_URL_HOST) !== '') return $url;
			if ($scheme !== null || str_starts_with($normalized, '//')) return null;
			$path = preg_replace('~^(?:\./)+~', '', $path);
			if (str_contains($path, '..') || !preg_match('~^(?:/[^/?#]+)*/media/(?:[^/]+/)*[^/]+$|^media/(?:[^/]+/)*[^/]+$~D', $path)) return null;
		}
		if ($attribute === 'href' && (preg_match('~(?:^|/)\.\.(?:/|$)~', $path) || preg_match('~(?:^|/)(?:files|cache|library)(?:/|$)~i', ltrim($path, '/')))) return null;

		return $url;
	}

	// Character references as browsers decode them, numeric ones also without the closing semicolon.
	private static function decodeReferences(string $value): string
	{
		$value = preg_replace_callback('~&#(?:x([0-9a-f]+)|([0-9]+));?~i', static function (array $match): string {
			$code = $match[1] !== '' ? (int)hexdec($match[1]) : (int)$match[2];
			return mb_chr($code > 0 && $code <= 0x10FFFF ? $code : 0xFFFD, 'UTF-8') ?: "\u{FFFD}";
		}, $value);
		return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	private static function browserUrl(string $value): string
	{
		return trim(str_replace(["\t", "\n", "\r"], '', $value), "\x00..\x20");
	}

	// Formatting properties only; values without quotes, escapes, comments or functions that load or compute content.
	private static function style(string $value, array $styles): ?string
	{
		$declarations = [];
		foreach (explode(';', $value) as $declaration) {
			if (!str_contains($declaration, ':')) continue;
			[$property, $propertyValue] = explode(':', $declaration, 2);
			$property = strtolower(trim($property));
			$propertyValue = trim(preg_replace('~\s*!important\s*$~i', '', trim($propertyValue)));
			if (!in_array($property, $styles, true) || $propertyValue === '' || !preg_match('~^[\w\s#%.,()+/-]+$~u', $propertyValue)) continue;
			if (preg_match('~(?:url|expression|image|image-set|element|attr|env|src)\s*\(~i', $propertyValue)) continue;
			$declarations[] = $property . ': ' . $propertyValue;
		}
		return $declarations ? implode('; ', $declarations) : null;
	}
}
