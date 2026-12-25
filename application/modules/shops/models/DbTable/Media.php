<?php

class Shops_Model_DbTable_Media extends DEEC_Model_DbTable_SiteEntity
{
	protected $_name = 'media';
	protected ?string $siteField = null;

	public function getItemMedia($items): array
	{
		$images = [];

		foreach ($items as $item) {
			$images[$item->id] = $this->getMedia((int)$item->id, 'items', 'item');
		}

		return $images;
	}

	public function getCategoryMedia(array $categories): array
	{
		$images = [];

		foreach ($categories as $category) {
			$images[$category['id']] = $this->getMedia((int)$category['id'], 'shops', 'category');
		}

		return $images;
	}

	public function getCategoryMediaById(int $id): array
	{
		return $this->getMedia($id, 'shops', 'category');
	}

	// Downloads of the given media lists in their order, each file once and only when the public media route serves it.
	// A download in another language than the website's or outside its validity (in the website's time zone) is left out
	// before the first of a file is kept, so it never hides a valid download of the same file in a later list.
	public function getPublicDownloads(array ...$lists): array
	{
		$language = self::locale((string)$this->_siteContext->getLanguage());
		$zone = (string)$this->_siteContext->getTimezone();
		$today = (new DateTimeImmutable('today', new DateTimeZone(in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : date_default_timezone_get())))->format('Y-m-d');
		$downloads = [];
		foreach ($lists as $list) {
			foreach ($list as $media) {
				$url = (string)($media['url'] ?? '');
				if (($media['type'] ?? '') !== 'download' || isset($downloads[$url])) continue;
				if (!in_array(self::locale((string)($media['language'] ?? '')), ['', $language], true)) continue;
				if ((string)($media['validfrom'] ?? '') > $today || (string)($media['validuntil'] ?? '') !== '' && (string)$media['validuntil'] < $today) continue;
				if (Contacts_Model_DbTable_Emailattachment::publishedPath($this->getClientId(), 'media/downloads/' . $url) === null) continue;
				$doctype = (string)($media['doctype'] ?? '');
				$downloads[$url] = ['url' => $url, 'title' => trim((string)($media['title'] ?? '')) ?: basename($url),
					'doctype' => in_array($doctype, Application_Service_Documents::DOCTYPES, true) ? $doctype : null, 'revision' => trim((string)($media['revision'] ?? '')) ?: null];
			}
		}
		return array_values($downloads);
	}

	private static function locale(string $code): string
	{
		return str_replace('-', '_', trim($code));
	}

	public function getMedia(int $parentId, string $module, string $controller): array
	{
		$rows = $this->getByParentId($parentId, $module, $controller);
		$media = [];

		foreach ($rows as $row) {
			$media[] = [
				'url' => $row['url'],
				'title' => $row['title'],
				'type' => $row['type'],
				'doctype' => $row['doctype'],
				'language' => $row['language'],
				'revision' => $row['revision'],
				'validfrom' => $row['validfrom'],
				'validuntil' => $row['validuntil'],
			];
		}

		return $media;
	}

	public function getSlideImages(int $slideId): array
	{
		return $this->fetchAll(
			$this->getPublicSelect()
				->where('parentid = ?', $slideId)
				->where('module = ?', 'shops')
				->where('controller = ?', 'slide')
				->where('type = ?', 'image')
				->order('ordering ASC')
				->order('id ASC')
		)->toArray();
	}
}
