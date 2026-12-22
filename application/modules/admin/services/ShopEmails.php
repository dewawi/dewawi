<?php

// The e-mails of a website in the administration. Own texts belong to the tenant and apply to all its websites;
// without one the shipped default is sent. Only rows of module 'shops' and the fixed notifications are read or written.
class Admin_Service_ShopEmails
{
	private Admin_Service_SelectionConfiguration $sites;

	public function __construct() { $this->sites = new Admin_Service_SelectionConfiguration(); }

	public function overview(int $siteId): array
	{
		$c = $this->sites->context($siteId);
		$used = Shops_Service_EmailTemplates::forSite($c['site']);
		$notifications = [];
		foreach (Shops_Service_EmailTemplates::NOTIFICATIONS as $notification) {
			$template = Shops_Service_EmailTemplates::stored($c['owner'], $notification);
			$problems = $template ? Shops_Service_EmailTemplates::problems($template, $notification) : null;
			$notifications[$notification] = ['used' => in_array($notification, $used, true), 'state' => self::state($problems), 'problems' => $problems];
		}
		$sites = Zend_Db_Table::getDefaultAdapter()->fetchAll('SELECT id, title, language FROM shop WHERE clientid = ? AND deleted = 0 ORDER BY id', [$c['owner']]);
		$locale = self::locale($c['site']);
		// An own text is the same in every language; the websites in other languages are named next to the notice.
		$others = array_values(array_filter($sites, static fn(array $site): bool => self::locale($site) !== $locale));
		return $c + ['notifications' => $notifications, 'sites' => count($sites), 'otherLanguages' => $others];
	}

	// The text in the editor: the own template, otherwise the default in the website language.
	public function load(int $siteId, string $notification): array
	{
		$c = $this->overview($siteId);
		$this->notification($notification);
		$template = Shops_Service_EmailTemplates::stored($c['owner'], $notification);
		$text = $template ?: $this->translated(Shops_Service_EmailTemplates::defaults($notification), self::locale($c['site']));
		return $c + ['notification' => $notification, 'own' => (bool)$template, 'subject' => (string)$text['subject'], 'body' => (string)$text['body'],
			'placeholders' => Shops_Service_EmailTemplates::placeholders($notification)];
	}

	// Saves the own template of the tenant; the body is sanitized like other e-mail HTML, the subject stays plain text.
	// The unchanged default text creates no own template, so later improvements of the default still arrive.
	public function save(int $siteId, string $notification, array $input): bool
	{
		$c = $this->sites->context($siteId);
		$this->notification($notification);
		[$subject, $body] = $this->input($input);
		$errors = [];
		if (strip_tags($subject) !== $subject) $errors[] = 'subject_html';
		if (mb_strlen($subject) > 255) $errors[] = 'subject_length';
		$problems = Shops_Service_EmailTemplates::problems(['subject' => $subject, 'body' => $body], $notification);
		$errors = array_merge($errors, $problems['errors'], array_intersect($problems['notices'], ['subject_characters', 'placeholders']));
		if ($errors) throw new Admin_Service_ShopEmailsException(array_values(array_unique($errors)), $problems['placeholders']);
		$db = Zend_Db_Table::getDefaultAdapter();
		$default = $this->translated(Shops_Service_EmailTemplates::defaults($notification), self::locale($c['site']));
		$same = static fn(string $a, string $b): bool => preg_replace('/\s+/u', '', html_entity_decode($a, ENT_QUOTES | ENT_HTML5, 'UTF-8')) === preg_replace('/\s+/u', '', html_entity_decode($b, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		if (!Shops_Service_EmailTemplates::stored($c['owner'], $notification) && $same($subject, $default['subject']) && $same($body, DEEC_HtmlSanitizer::sanitize($default['body'], DEEC_HtmlSanitizer::EMAIL))) return false;
		$values = ['subject' => $subject, 'body' => $body, 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $c['actor']];
		$db->beginTransaction();
		try {
			$id = (int)$db->fetchOne("SELECT id FROM emailtemplate WHERE clientid = ? AND module = 'shops' AND controller = ? AND deleted = 0 ORDER BY id LIMIT 1 FOR UPDATE", [$c['owner'], $notification]);
			if ($id) $db->update('emailtemplate', $values, ['id = ?' => $id, 'clientid = ?' => $c['owner']]);
			else $db->insert('emailtemplate', $values + ['userid' => $c['actor'], 'clientid' => $c['owner'], 'module' => 'shops', 'controller' => $notification, 'activated' => 1,
				'created' => $values['modified'], 'createdby' => $c['actor']]);
			$db->commit();
			return true;
		} catch (Throwable $e) {
			$db->rollBack();
			throw $e;
		}
	}

	// Back to the default: the own templates of the notification are deleted, so they can be restored.
	public function reset(int $siteId, string $notification): array
	{
		$c = $this->sites->context($siteId);
		$this->notification($notification);
		$db = Zend_Db_Table::getDefaultAdapter();
		$ids = array_map('intval', $db->fetchCol("SELECT id FROM emailtemplate WHERE clientid = ? AND module = 'shops' AND controller = ? AND deleted = 0", [$c['owner'], $notification]));
		if ($ids) $db->update('emailtemplate', ['deleted' => 1, 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $c['actor']],
			['id IN (?)' => $ids, 'clientid = ?' => $c['owner'], 'module = ?' => 'shops', 'controller = ?' => $notification]);
		return $ids;
	}

	// Undoes a reset, unless an own template was saved since.
	public function restore(int $siteId, string $notification, array $ids): bool
	{
		$c = $this->sites->context($siteId);
		$this->notification($notification);
		$ids = array_values(array_filter(array_map('intval', $ids)));
		if (!$ids || Shops_Service_EmailTemplates::stored($c['owner'], $notification)) return false;
		return Zend_Db_Table::getDefaultAdapter()->update('emailtemplate', ['deleted' => 0, 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $c['actor']],
			['id IN (?)' => $ids, 'clientid = ?' => $c['owner'], 'module = ?' => 'shops', 'controller = ?' => $notification, 'deleted = ?' => 1]) > 0;
	}

	/**
	 * The e-mail with sample data, from the given text or the one in use. It never contains customer or order data.
	 * @return array{subject: string, html: string, problems: array}
	 */
	public function preview(int $siteId, string $notification, ?array $input = null): array
	{
		$c = $this->sites->context($siteId);
		$this->notification($notification);
		if ($input !== null) {
			[$subject, $body] = $this->input($input);
			$template = ['subject' => $subject, 'body' => $body];
		} else {
			$template = Shops_Service_EmailTemplates::stored($c['owner'], $notification) ?: Shops_Service_EmailTemplates::defaults($notification);
		}
		$problems = Shops_Service_EmailTemplates::problems($template, $notification);
		$locale = self::locale($c['site']);
		$text = $this->translated($template, $locale);
		$values = $this->samples($c['site'], $notification, $locale);
		$translator = new DEEC_Translate($locale);
		$translator->loadModule('shops');
		[$text['body'], $items] = Shops_Service_EmailTemplates::blocks($text['body'], $values['ORDER_ITEMS'] ?? '', static fn(string $key): string => $translator->t($key));
		if (isset($values['ORDER_ITEMS'])) $values['ORDER_ITEMS'] = $items;
		$escaped = array_map(static fn(string $value): string => nl2br(htmlspecialchars($value)), $values);
		foreach (['ORDER_ITEMS', 'USER_DETAILS'] as $html) if (isset($values[$html])) $escaped[$html] = $values[$html];
		// Filled in one pass like the sent e-mail; placeholders of other e-mails stay as written.
		$body = strtr($text['body'], array_combine(array_map(static fn(string $name): string => '#' . $name . '#', array_keys($escaped)), $escaped));
		$subject = str_replace('#MESSAGES_SUBJECT#', $values['MESSAGES_SUBJECT'], $text['subject']);
		return ['subject' => $subject, 'html' => $body, 'problems' => $problems, 'locale' => $locale];
	}

	public static function state(?array $problems): string
	{
		return $problems === null ? 'default' : ($problems['errors'] ? 'invalid' : 'own');
	}

	private function notification(string $notification): void
	{
		if (!in_array($notification, Shops_Service_EmailTemplates::NOTIFICATIONS, true)) throw new DomainException('Not found', 404);
	}

	private function input(array $input): array
	{
		if (!is_string($input['subject'] ?? null) || !is_string($input['body'] ?? null)) throw new InvalidArgumentException('ADMIN_SITE_EMAIL_INPUT');
		return [trim($input['subject']), DEEC_HtmlSanitizer::sanitize($input['body'], DEEC_HtmlSanitizer::EMAIL)];
	}

	private static function locale(array $site): string
	{
		return DEEC_Translate::normalizeLocale((string)($site['language'] ?? ''), '') ?: 'de_DE';
	}

	// Text keys between t#t markers in the website language, as the sending code translates them.
	private function translated(array $template, string $locale): array
	{
		$translator = new DEEC_Translate($locale);
		$translator->loadModule('shops');
		$text = static fn(string $value, bool $html): string => preg_replace_callback('/t#t(.*?)t#t/', static fn(array $match): string => $html ? htmlspecialchars($translator->t($match[1])) : $translator->t($match[1]), $value);
		return ['subject' => $text((string)$template['subject'], false), 'body' => $text((string)$template['body'], true)];
	}

	private function samples(array $site, string $notification, string $locale): array
	{
		$translator = new DEEC_Translate($locale);
		$translator->loadModule('admin');
		$t = static fn(string $key): string => $translator->t('ADMIN_SITE_EMAIL_SAMPLE_' . $key);
		$name = $t('NAME');
		$details = '<table style="width: 100%; border-collapse: collapse;">';
		foreach (['NAME' => $name, 'EMAIL' => 'maria.muster@example.com', 'PHONE' => '+49 30 1234567'] as $key => $value)
			$details .= '<tr><td style="padding: 5px; font-weight: bold; border-bottom: 1px solid #ddd;">' . htmlspecialchars($translator->t('ADMIN_SITE_EMAIL_FIELD_' . $key)) . '</td><td style="padding: 5px; border-bottom: 1px solid #ddd;">' . htmlspecialchars($value) . '</td></tr>';
		$details .= '</table>';
		$values = [
			'HELLO_NAME' => sprintf($translator->t('MESSAGES_HELLO_NAME'), $name),
			'SHOP_TITLE' => (string)$site['title'],
			'SHOP_URL' => (string)$site['url'],
			'SHOP_EMAIL' => (string)$site['emailsender'],
			'MESSAGES_SUBJECT' => $t($notification === 'inquiry' ? 'INQUIRY_SUBJECT' : 'SUBJECT'),
			'MESSAGES_MESSAGE' => $t('MESSAGE'),
			'MESSAGES_BEST_REGARDS' => $site['emailsender'] . "\n" . $site['title'],
			'MESSAGES_ALL_RIGHTS_RESERVED' => date('Y') . ' ' . $site['title'],
			'USER_DETAILS' => $details,
		];
		if ($notification !== 'checkout') return $values;
		$values += [
			'ORDER_ITEMS' => '<tr><td>' . htmlspecialchars($t('ITEM')) . '<br>A-1001</td><td>2</td><td>49,00 €</td><td>98,00 €</td></tr>',
			'ORDER_NUMBER' => '1001',
			'ORDER_DATE' => date('d.m.Y'),
			'PAYMENT_METHOD' => $t('PAYMENT'),
		];
		$address = ['COMPANY' => $t('COMPANY'), 'DEPARTMENT' => '', 'NAME' => $name, 'ADDRESS' => $t('STREET'), 'POSTCODE' => '12345', 'CITY' => $t('CITY'), 'COUNTRY' => $t('COUNTRY'), 'PHONE' => '+49 30 1234567'];
		foreach (['BILLING', 'SHIPPING'] as $kind) foreach ($address as $field => $value) $values[$kind . '_' . $field] = $value;
		return $values;
	}
}

class Admin_Service_ShopEmailsException extends InvalidArgumentException
{
	public function __construct(public readonly array $errors, public readonly array $placeholders = []) { parent::__construct('ADMIN_SITE_EMAIL_INVALID'); }
}
