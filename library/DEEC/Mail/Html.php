<?php

// Allowlist rendering for untrusted email HTML. The result is additionally shown in a script-free sandbox.
final class DEEC_Mail_Html
{
	private const ELEMENTS = [
		'a', 'abbr', 'b', 'blockquote', 'br', 'caption', 'center', 'code', 'col', 'colgroup', 'dd', 'del', 'div', 'dl', 'dt',
		'em', 'font', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'img', 'ins', 'li', 'ol', 'p', 'pre', 'q', 's', 'small',
		'span', 'strike', 'strong', 'sub', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'tt', 'u', 'ul',
	];
	private const REMOVED = [
		'script', 'style', 'head', 'title', 'meta', 'link', 'base', 'object', 'embed', 'iframe', 'frame', 'frameset', 'applet',
		'input', 'button', 'select', 'textarea', 'option', 'svg', 'math', 'template', 'noscript', 'audio', 'video', 'source',
		'track', 'canvas', 'xml', 'map', 'area', 'param', 'portal', 'dialog',
	];
	private const ATTRIBUTES = [
		'align', 'valign', 'width', 'height', 'colspan', 'rowspan', 'border', 'cellpadding', 'cellspacing', 'bgcolor',
		'color', 'face', 'size', 'dir', 'lang', 'title', 'alt', 'style', 'href', 'src',
	];
	private const STYLES = [
		'color', 'background-color', 'font', 'font-family', 'font-size', 'font-style', 'font-weight', 'text-align',
		'text-decoration', 'text-transform', 'line-height', 'letter-spacing', 'vertical-align', 'white-space', 'width',
		'max-width', 'min-width', 'height', 'border', 'border-top', 'border-right', 'border-bottom', 'border-left',
		'border-color', 'border-style', 'border-width', 'border-collapse', 'border-spacing', 'border-radius', 'margin',
		'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'padding', 'padding-top', 'padding-right',
		'padding-bottom', 'padding-left', 'display', 'list-style-type',
	];

	/** @return array{html: string, blocked: int} */
	public static function sanitize(string $html): array
	{
		$blocked = 0;
		if (trim($html) === '') return ['html' => '', 'blocked' => 0];
		$document = new DOMDocument('1.0', 'UTF-8');
		$previous = libxml_use_internal_errors(true);
		$document->loadHTML('<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $html . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		$body = $document->getElementsByTagName('body')->item(0);
		if (!$body) return ['html' => '', 'blocked' => 0];
		self::clean($body, $document, $blocked);
		$result = '';
		foreach ($body->childNodes as $child) $result .= $document->saveHTML($child);
		return ['html' => $result, 'blocked' => $blocked];
	}

	// Complete standalone document for an iframe srcdoc; the CSP permits no network access or scripts.
	public static function document(string $sanitized, string $language): string
	{
		return '<!DOCTYPE html><html lang="' . htmlspecialchars($language, ENT_QUOTES, 'UTF-8') . '"><head><meta charset="utf-8">'
			. '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src data:; style-src \'unsafe-inline\'; form-action \'none\'">'
			. '<meta name="referrer" content="no-referrer"><base target="_blank">'
			. '<style>body{margin:12px;font:14px/1.5 sans-serif;color:#1f2933;overflow-wrap:anywhere}img{max-width:100%;height:auto}table{max-width:100%}</style>'
			. '</head><body>' . $sanitized . '</body></html>';
	}

	private static function clean(DOMNode $node, DOMDocument $document, int &$blocked): void
	{
		foreach (iterator_to_array($node->childNodes) as $child) {
			if ($child instanceof DOMText && !$child instanceof DOMCdataSection) continue;
			if (!$child instanceof DOMElement) { $node->removeChild($child); continue; }
			$name = strtolower($child->tagName);
			if (in_array($name, self::REMOVED, true)) {
				if (in_array($name, ['iframe', 'frame', 'object', 'embed', 'link', 'audio', 'video', 'source', 'svg'], true)) $blocked++;
				$node->removeChild($child);
				continue;
			}
			self::clean($child, $document, $blocked);
			if (!in_array($name, self::ELEMENTS, true)) {
				while ($child->firstChild) $node->insertBefore($child->firstChild, $child);
				$node->removeChild($child);
				continue;
			}
			foreach (iterator_to_array($child->attributes) as $attribute) {
				$attributeName = strtolower($attribute->name);
				$value = trim($attribute->value);
				$keep = in_array($attributeName, self::ATTRIBUTES, true);
				if ($attributeName === 'href') $keep = $name === 'a' && preg_match('~^(?:https?://|mailto:)~i', $value) === 1;
				elseif ($attributeName === 'src') $keep = $name === 'img' && preg_match('~^data:image/(?:png|gif|jpeg|webp);base64,[A-Za-z0-9+/=\s]+$~iD', $value) === 1;
				elseif ($attributeName === 'style') {
					$value = self::style($value, $blocked);
					$keep = $value !== '';
					if ($keep) $child->setAttribute('style', $value);
				}
				if (!$keep) $child->removeAttribute($attribute->name);
			}
			if ($name === 'a' && $child->hasAttribute('href')) {
				$child->setAttribute('target', '_blank');
				$child->setAttribute('rel', 'noopener noreferrer nofollow');
			}
			if ($name === 'img' && !$child->hasAttribute('src')) {
				// External and cid: images are never fetched; show their text alternative instead.
				$blocked++;
				$alt = trim($child->getAttribute('alt'));
				if ($alt !== '') $node->insertBefore($document->createTextNode('[' . $alt . ']'), $child);
				$node->removeChild($child);
			}
		}
	}

	private static function style(string $value, int &$blocked): string
	{
		$declarations = [];
		foreach (explode(';', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) as $declaration) {
			if (!str_contains($declaration, ':')) continue;
			[$property, $propertyValue] = array_map('trim', explode(':', $declaration, 2));
			$property = strtolower($property);
			if (!in_array($property, self::STYLES, true) || $propertyValue === '') continue;
			if (preg_match('~url\s*\(|image-set|expression\s*\(|@import|behavior|binding|javascript:|[\\\\<>{}]|/\*~i', $propertyValue)) { $blocked++; continue; }
			$declarations[] = $property . ': ' . $propertyValue;
		}
		return implode('; ', $declarations);
	}
}
