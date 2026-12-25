<?php

class Zend_View_Helper_SiteMetadata extends Zend_View_Helper_Abstract
{
	protected array $metadata = [];

	public function SiteMetadata(?array $metadata = null): self
	{
		if ($metadata !== null) $this->apply($metadata);

		return $this;
	}

	public function finalize(): self
	{
		if ($this->metadata) return $this;

		$title = $this->view->headTitle()->getValue();
		if (is_array($title)) $title = implode(' - ', $title);

		return $this->apply([
			'title' => (string)$title,
			'path' => $this->view->canonicalPath ?? null,
		]);
	}

	public function apply(array $metadata): self
	{
		$site = $this->getSite();
		$siteName = $this->cleanText((string)($site['title'] ?? ''));
		$title = $this->cleanText((string)($metadata['title'] ?? ''));
		$description = $this->cleanText((string)($metadata['description'] ?? ''));
		if (!preg_match('/[\p{L}\p{N}]/u', $description) || preg_match('/^\{[a-z0-9_-]+\}$/i', $description)) $description = '';

		if ($title === '') $title = $siteName;

		$documentTitle = $title;
		$containsSiteName = $siteName !== '' && preg_match('/(?:^|[\s|:–—-])' . preg_quote($siteName, '/') . '$/iu', $title);
		if ($siteName !== '' && $title !== '' && !$containsSiteName) {
			$documentTitle .= ' - ' . $siteName;
		}

		if ($documentTitle !== '') $this->view->headTitle()->set($documentTitle);
		if ($description !== '') $this->view->headMeta()->setName('description', $this->shorten($description, 160));

		$path = $metadata['path'] ?? ($this->view->canonicalPath ?? null);
		$url = is_string($path) ? $this->absoluteUrl($path) : null;
		$image = null;

		if (!empty($metadata['imageDirectory']) && !empty($metadata['image'])) {
			$image = $this->mediaUrl((string)$metadata['imageDirectory'], (string)$metadata['image']);
		} elseif (!empty($metadata['imageSource'])) {
			// A media reference such as /media/website/team.jpg, only when it is a published picture of the site's tenant.
			$source = $this->view->getHelper('SiteImage')->url((string)$metadata['imageSource']);
			$image = $source !== null ? $this->absoluteUrl($source) : null;
		}

		$type = trim((string)($metadata['type'] ?? 'website'));
		if (!in_array($type, ['website', 'article', 'product'], true)) $type = 'website';

		$openGraph = [
			'og:type' => $type,
			'og:title' => $documentTitle,
			'og:description' => $description !== '' ? $this->shorten($description, 160) : '',
			'og:url' => $url,
			'og:image' => $image,
			'og:site_name' => $siteName,
			'og:locale' => $this->getLocale(),
		];

		foreach ($openGraph as $property => $content) {
			if ($content !== null && $content !== '') $this->view->headMeta()->setProperty($property, (string)$content);
		}

		$this->metadata = [
			'title' => $title,
			'documentTitle' => $documentTitle,
			'description' => $description,
			'url' => $url,
			'image' => $image,
		];

		return $this;
	}

	public function absoluteUrl(string $path): ?string
	{
		$baseUrl = $this->getContext()->getCanonicalBaseUrl();
		$path = trim($path);

		if ($baseUrl === null || $path === '' || str_starts_with($path, '//') || str_contains($path, "\0")) return null;

		$parts = parse_url($path);
		if ($parts === false || isset($parts['scheme']) || isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) return null;

		$localPath = (string)($parts['path'] ?? '');
		if ($localPath === '' || preg_match('~(?:^|/)\.\.(?:/|$)~', $localPath)) return null;

		$applicationBase = rtrim((string)$this->view->baseUrl(), '/');
		if ($applicationBase !== '' && ($localPath === $applicationBase || str_starts_with($localPath, $applicationBase . '/'))) {
			$localPath = substr($localPath, strlen($applicationBase));
			if ($localPath === '') $localPath = '/';
		}

		$url = rtrim($baseUrl, '/') . '/' . ltrim($localPath, '/');
		if (isset($parts['query']) && $parts['query'] !== '') $url .= '?' . $parts['query'];

		return $url;
	}

	public function mediaUrl(string $directory, string $filename): ?string
	{
		if (!in_array($directory, ['category', 'header', 'images'], true)) return null;

		$filename = trim($filename);
		if ($filename === '' || str_contains($filename, "\0") || str_contains($filename, '\\') || str_starts_with($filename, '/') || str_contains($filename, '?') || str_contains($filename, '#')) return null;
		if (preg_match('~(?:^|/)\.\.?(/|$)~', $filename) || !preg_match('~\.(?:avif|gif|jpe?g|png|svg|webp)$~i', $filename)) return null;

		$segments = array_map('rawurlencode', explode('/', $filename));

		return $this->absoluteUrl('/media/' . $directory . '/' . implode('/', $segments));
	}

	public function renderOrganization(): string
	{
		$site = $this->getSite();
		$name = $this->cleanText((string)($site['title'] ?? ''));
		$url = $this->getContext()->getCanonicalBaseUrl();

		if ($name === '' || $url === null) return '';

		$data = [
			'@context' => 'https://schema.org',
			'@type' => 'Organization',
			'name' => $name,
			'url' => $url . '/',
		];

		$logo = $this->mediaUrl('header', (string)($site['logo'] ?? ''));
		if ($logo !== null) $data['logo'] = $logo;

		return $this->jsonLd($data);
	}

	public function jsonLd(array $data): string
	{
		// Hex-encoded <, > and & keep any value from ending the script element or switching the parser into an escaped
		// state ("<!--<script"); invalid UTF-8 is replaced instead of dropping the data.
		$json = json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

		return '<script type="application/ld+json">' . $json . '</script>';
	}

	public function getMetadata(): array
	{
		return $this->metadata;
	}

	protected function getContext(): DEEC_Site_Context
	{
		if (!($this->view->siteContext ?? null) instanceof DEEC_Site_Context) {
			throw new RuntimeException('Site context is missing');
		}

		return $this->view->siteContext;
	}

	protected function getSite(): array
	{
		$site = $this->getContext()->getSite();

		return is_array($site) ? $site : [];
	}

	protected function getLocale(): string
	{
		$locale = str_replace('-', '_', trim((string)$this->getContext()->getLanguage()));
		if ($locale === 'de') $locale = 'de_DE';
		if ($locale === 'en') $locale = 'en_US';

		return preg_match('/^[a-z]{2}_[A-Z]{2}$/', $locale) ? $locale : '';
	}

	// Plain summary of a product for search engines and the product feed: the first of short description, shop description
	// and description that still holds text once markup is removed.
	public function productDescription(array $item): string
	{
		foreach (['shopdescriptionshort', 'shopdescription', 'description'] as $field) {
			$text = $this->cleanText((string)($item[$field] ?? ''));
			if ($text !== '') return $text;
		}

		return '';
	}

	// Search engine title and description of a product page: its meta title and meta description if maintained, otherwise
	// the public name and the product description. Heading, structured data and feed keep the name and description.
	public function productMetaTitle(array $item): string
	{
		return $this->cleanText((string)($item['metatitle'] ?? '')) ?: $this->productTitle($item);
	}

	public function productMetaDescription(array $item): string
	{
		return $this->cleanText((string)($item['metadescription'] ?? '')) ?: $this->productDescription($item);
	}

	// The name a product is sold under on the website: its shop title if maintained, otherwise its title. Internal masks and
	// documents keep the title.
	public function productTitle(array|object $item): string
	{
		$field = static fn(string $name): string => trim((string)(is_array($item) ? ($item[$name] ?? '') : ($item->$name ?? '')));
		return $field('shoptitle') ?: $field('title');
	}

	// The trade identifiers a product really has: a GTIN only with a valid check digit, the manufacturer's part number as MPN.
	public function productIdentifiers(array $item): array
	{
		$identifiers = [];
		$gtin = Items_Service_ProductCodes::publicGtin($item);
		$mpn = trim((string)($item['manufacturersku'] ?? ''));
		if ($gtin !== null) $identifiers['gtin'] = $gtin;
		if ($mpn !== '') $identifiers['mpn'] = $mpn;

		return $identifiers;
	}

	// Cuts a plain text at the last word boundary within the limit and marks the cut, so no word is broken off.
	public function shorten(string $text, int $limit): string
	{
		if (mb_strlen($text, 'UTF-8') <= $limit) return $text;

		$cut = mb_substr($text, 0, $limit, 'UTF-8');
		$words = preg_match('/^(.*\S)\s/us', $cut, $match) ? rtrim($match[1], ',;:–—-') : '';
		if (mb_strlen($words, 'UTF-8') < $limit / 2) $words = mb_substr($text, 0, $limit - 1, 'UTF-8');

		return rtrim($words) . '…';
	}

	protected function cleanText(string $value): string
	{
		// Paragraphs, headings, list items and line breaks separate words once the markup is gone.
		$value = preg_replace('#<(?:/?(?:p|div|h[1-6]|li|ul|ol|tr|td|th|table|section|article|blockquote)\b[^>]*|br\b[^>]*)>#i', ' ', $value) ?? $value;
		$value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');

		return trim((string)preg_replace('/\s+/u', ' ', $value));
	}
}
