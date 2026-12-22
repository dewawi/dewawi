<?php

// The e-mails a website sends: the tenant's own template of a notification, otherwise the shipped default text.
// Own templates apply to all websites of the tenant; the default is translated into each website's language when sent.
class Shops_Service_EmailTemplates
{
	public const NOTIFICATIONS = ['checkout', 'contact', 'inquiry'];
	private const COMMON = ['HELLO_NAME', 'SHOP_TITLE', 'SHOP_URL', 'SHOP_EMAIL', 'MESSAGES_SUBJECT', 'MESSAGES_MESSAGE', 'MESSAGES_BEST_REGARDS', 'MESSAGES_ALL_RIGHTS_RESERVED', 'USER_DETAILS'];
	private const ORDER = ['ORDER_ITEMS', 'ORDER_NUMBER', 'ORDER_DATE', 'PAYMENT_METHOD'];
	public const ADDRESS = ['COMPANY', 'DEPARTMENT', 'NAME', 'ADDRESS', 'POSTCODE', 'CITY', 'COUNTRY', 'PHONE'];
	// Elements and attributes that run code or submit data.
	private const ACTIVE = '~<\s*(script|iframe|object|embed|form|frame|frameset|applet|base)\b|<[^>]+\son[a-z]+\s*=|(?:java|vb)script\s*:~i';

	// The placeholders the sending code fills for a notification; the subject only knows #MESSAGES_SUBJECT#.
	public static function placeholders(string $notification): array
	{
		if ($notification !== 'checkout') return self::COMMON;
		$address = [];
		foreach (['BILLING', 'SHIPPING'] as $kind) foreach (self::ADDRESS as $field) $address[] = $kind . '_' . $field;
		return [...self::COMMON, ...self::ORDER, ...$address];
	}

	// The notifications a website sends in its mode; freight inquiries from the checkout use the contact template.
	public static function forSite(array $site): array
	{
		$checkout = !empty($site['checkoutenabled']);
		$inquiry = !empty($site['inquiryenabled']);
		return array_keys(array_filter(['checkout' => $checkout, 'contact' => !empty($site['contactenabled']) || $checkout && $inquiry, 'inquiry' => $inquiry]));
	}

	// The template in use: the oldest own template that is not deleted (the same selection as the public model).
	public static function stored(int $owner, string $notification): ?array
	{
		$row = Zend_Db_Table::getDefaultAdapter()->fetchRow("SELECT id, subject, body FROM emailtemplate WHERE clientid = ? AND module = 'shops' AND controller = ? AND deleted = 0 ORDER BY id LIMIT 1", [$owner, $notification]);
		return $row ?: null;
	}

	// Shipped default: text keys between t#t markers are translated into the website language when sent.
	public static function defaults(string $notification): array
	{
		$key = 'SHOPS_EMAIL_' . strtoupper($notification);
		$text = static fn(string $suffix): string => 't#t' . $key . '_' . $suffix . 't#t';
		$footer = '<p>t#tSHOPS_EMAIL_REGARDSt#t<br>#SHOP_TITLE#</p>'
			. '<p style="color: gray; font-size: 12px;">#MESSAGES_ALL_RIGHTS_RESERVED# · <a href="#SHOP_URL#">#SHOP_URL#</a> · #SHOP_EMAIL#</p>';
		if ($notification === 'checkout') {
			$address = static function (string $kind): string {
				$lines = ['#' . $kind . '_COMPANY#', '#' . $kind . '_DEPARTMENT#', '#' . $kind . '_NAME#', '#' . $kind . '_ADDRESS#', '#' . $kind . '_POSTCODE# #' . $kind . '_CITY#', '#' . $kind . '_COUNTRY#', '#' . $kind . '_PHONE#'];
				return '<td style="padding: 5px; vertical-align: top;"><strong>t#tSHOPS_EMAIL_' . $kind . 't#t</strong><br>' . implode('<br>', $lines) . '</td>';
			};
			$body = '<p>#HELLO_NAME#</p><p>' . $text('INTRO') . '</p>'
				. '<p>t#tSHOPS_EMAIL_ORDER_NUMBERt#t: #ORDER_NUMBER#<br>t#tSHOPS_EMAIL_ORDER_DATEt#t: #ORDER_DATE#<br>t#tSHOPS_EMAIL_PAYMENT_METHODt#t: #PAYMENT_METHOD#</p>'
				. '<p>#ORDER_ITEMS#</p>'
				. '<table style="width: 100%; margin-top: 15px;"><tbody><tr>' . $address('BILLING') . $address('SHIPPING') . '</tr></tbody></table>'
				. '<p>' . $text('NEXT') . '</p>';
		} elseif ($notification === 'contact') {
			$body = '<p>#HELLO_NAME#</p><p>' . $text('INTRO') . '</p><p><strong>#MESSAGES_SUBJECT#</strong><br>#MESSAGES_MESSAGE#</p>#USER_DETAILS#';
		} else {
			$body = '<p>#HELLO_NAME#</p><p>' . $text('INTRO') . '</p>#USER_DETAILS#';
		}
		return ['subject' => $text('SUBJECT'), 'body' => $body . $footer];
	}

	/**
	 * Prepares a template for its block placeholders: a paragraph the editor puts around one is removed, and the order
	 * items become a complete table, or only its rows where the template has its own table body for them (older templates).
	 * @return array{0: string, 1: string} the template and the HTML for #ORDER_ITEMS#
	 */
	public static function blocks(string $body, string $rows, callable $translate): array
	{
		$own = preg_match('~<tbody\b[^>]*>\s*#ORDER_ITEMS#\s*</tbody>~i', $body) === 1;
		$body = preg_replace('~<(p|div)\b[^>]*>(?:\s|&nbsp;)*(#(?:ORDER_ITEMS|USER_DETAILS)#)(?:\s|&nbsp;)*</\1>~i', '$2', $body);
		if ($own) return [$body, $rows];
		$head = '';
		foreach (['ITEM', 'QUANTITY', 'PRICE', 'TOTAL'] as $key) $head .= '<th style="padding: 5px; text-align: left; border-bottom: 1px solid #ddd;">' . htmlspecialchars($translate('SHOPS_EMAIL_' . $key)) . '</th>';
		return [$body, '<table style="width: 100%; border-collapse: collapse;"><thead><tr>' . $head . '</tr></thead><tbody>' . $rows . '</tbody></table>'];
	}

	/**
	 * Problems of an own template: errors keep it from being sent, notices are sent as written.
	 * @return array{errors: list<string>, notices: list<string>, placeholders: list<string>, removed: list<string>}
	 */
	public static function problems(array $template, string $notification): array
	{
		$subject = trim((string)($template['subject'] ?? ''));
		$body = (string)($template['body'] ?? '');
		$errors = $notices = [];
		if ($subject === '') $errors[] = 'subject';
		// The mailer removes line breaks from the subject; saving refuses them.
		elseif (preg_match('/[\x00-\x1f\x7f]/', $subject)) $notices[] = 'subject_characters';
		if (trim(html_entity_decode(strip_tags(preg_replace('~<(head|style|script|title)\b[^>]*>.*?</\1\s*>~is', '', $body)), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\n\r\0\x0B\u{00A0}") === '') $errors[] = 'body';
		// Mail programs do not run them and DEWAWI shows sent mails sanitized; saving removes them.
		if (preg_match(self::ACTIVE, $body)) $notices[] = 'active';
		preg_match_all('/#([A-Z][A-Z0-9_]*)#/', $body, $inBody);
		preg_match_all('/#([A-Z][A-Z0-9_]*)#/', $subject, $inSubject);
		$unknown = array_values(array_unique([...array_diff($inBody[1], self::placeholders($notification)), ...array_diff($inSubject[1], ['MESSAGES_SUBJECT'])]));
		// Templates written before the editor may hold elements (a style block, a full document) that saving would remove.
		preg_match_all('~<([a-z][a-z0-9]*)\b~i', $body, $tags);
		$removed = array_values(array_unique(array_diff(array_map('strtolower', $tags[1]), DEEC_HtmlSanitizer::EMAIL['allowTags'], ['html', 'body'])));
		$notices = array_merge($notices, $unknown ? ['placeholders'] : [], $removed ? ['removed'] : []);
		return ['errors' => $errors, 'notices' => $notices, 'placeholders' => $unknown, 'removed' => $removed];
	}

	// The template a website sends with. An invalid own template is reported and not replaced by the default.
	public static function forSending(string $notification): array
	{
		$template = (new Shops_Model_DbTable_Emailtemplate())->getEmailtemplate('shops', $notification);
		if (!in_array($notification, self::NOTIFICATIONS, true)) return $template ?? [];
		if (!$template) return self::defaults($notification);
		$problems = self::problems($template, $notification);
		$name = 'Shop email template "' . $notification . '" #' . (int)($template['id'] ?? 0);
		if ($problems['errors']) throw new RuntimeException($name . ' is invalid and was not sent: ' . implode(', ', $problems['errors']));
		$notices = self::reported($problems);
		if ($notices) error_log($name . ' is sent with notices: ' . implode(', ', $notices) . ($problems['placeholders'] ? ' (#' . implode('#, #', $problems['placeholders']) . '#)' : ''));
		return ['subject' => trim((string)$template['subject'])] + $template;
	}

	// Notices worth a go-live warning and a log line; elements that saving would remove change nothing when sent.
	public static function reported(array $problems): array
	{
		return array_values(array_diff($problems['notices'], ['removed']));
	}
}
