<?php

class Admin_Form_Shop extends DEEC_Form
{
	public function __construct()
	{
		$this->addElement([
			'name' => 'id',
			'type' => 'hidden',
			'format' => ['type' => 'int'],
			'wrap' => false,
		]);

		$this->addElement([
			'name' => 'title',
			'type' => 'text',
			'label' => 'ADMIN_SITE_TITLE',
			'format' => ['type' => 'string'],
			'attribs' => ['maxlength' => 255],
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'url',
			'type' => 'text',
			'label' => 'ADMIN_SITE_URL',
			'format' => ['type' => 'string'],
			'attribs' => ['maxlength' => 255],
			'description' => 'ADMIN_SITE_URL_INFO',
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'activated',
			'type' => 'checkbox',
			'label' => 'ADMIN_SITE_ACTIVATED',
			'format' => ['type' => 'int'],
			'description' => 'ADMIN_SITE_ACTIVATED_INFO',
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'indexable',
			'type' => 'checkbox',
			'label' => 'ADMIN_INDEXABLE',
			'description' => 'ADMIN_INDEXABLE_INFO',
			'format' => ['type' => 'int'],
			'default' => 0,
			'tab' => 'overview',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'theme',
			'type' => 'select',
			'label' => 'ADMIN_THEME',
			'description' => 'ADMIN_THEME_INFO',
			'format' => ['type' => 'string'],
			'default' => 'default',
			'options' => self::themes(),
			'section' => 'ADMIN_SITE_APPEARANCE',
			'tab' => 'design',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'logo',
			'type' => 'text',
			'label' => 'ADMIN_LOGO',
			'format' => ['type' => 'string'],
			'attribs' => ['maxlength' => 255, 'data-media-picker' => 'image', 'data-media-base' => 'header'],
			'section' => 'ADMIN_SITE_APPEARANCE',
			'description' => 'ADMIN_LOGO_INFO',
			'tab' => 'design',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'favicon',
			'type' => 'text',
			'label' => 'ADMIN_SITE_FAVICON',
			'format' => ['type' => 'string'],
			'attribs' => ['maxlength' => 255, 'data-media-picker' => 'image'],
			'section' => 'ADMIN_SITE_APPEARANCE',
			'description' => 'ADMIN_SITE_FAVICON_INFO',
			'tab' => 'design',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'contact',
			'type' => 'textarea',
			'label' => 'ADMIN_CONTACT',
			'format' => [
				'type' => 'html',
				'managedMediaOnly' => true,
				'allowTags' => ['a', 'p', 'span', 'img', 'div', 'br', 'strong', 'em', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'],
				'allowAttribs' => ['src', 'style', 'class', 'title', 'href', 'id', 'alt', 'width', 'height'],
			],
			'attribs' => [
				'rows' => 12,
				'class' => 'editor',
			],
			'section' => 'ADMIN_SITE_TEXTS',
			'description' => 'ADMIN_SITE_CONTACT_INFO',
			'tab' => 'design',
			'col' => 12,
		]);

		$this->addElement([
			'name' => 'footer',
			'type' => 'textarea',
			'label' => 'ADMIN_FOOTER',
			'format' => [
				'type' => 'html',
				'managedMediaOnly' => true,
				'allowTags' => ['a', 'p', 'span', 'img', 'div', 'br', 'strong', 'em', 'ul', 'ol', 'li'],
				'allowAttribs' => ['src', 'style', 'class', 'title', 'href', 'id', 'alt', 'width', 'height'],
			],
			'attribs' => [
				'rows' => 8,
				'class' => 'editor',
			],
			'section' => 'ADMIN_SITE_TEXTS',
			'tab' => 'design',
			'col' => 12,
		]);

		$this->addElement([
			'name' => 'copyright',
			'type' => 'text',
			'label' => 'ADMIN_COPYRIGHT',
			'format' => ['type' => 'string'],
			'attribs' => ['maxlength' => 255],
			'section' => 'ADMIN_SITE_TEXTS',
			'tab' => 'design',
			'col' => 12,
		]);

		$this->addElement([
			'name' => 'catalogenabled',
			'type' => 'checkbox',
			'label' => 'ADMIN_CATALOG_ENABLED',
			'format' => ['type' => 'int'],
			'default' => 0,
			'description' => 'ADMIN_CATALOG_ENABLED_INFO',
			'tab' => 'products',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'checkoutenabled',
			'type' => 'checkbox',
			'label' => 'ADMIN_CHECKOUT_ENABLED',
			'format' => ['type' => 'int'],
			'default' => 0,
			'description' => 'ADMIN_CHECKOUT_ENABLED_INFO',
			'tab' => 'products',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'feedcondition', 'type' => 'select', 'label' => 'ADMIN_FEED_CONDITION', 'description' => 'ADMIN_FEED_CONDITION_INFO',
			'options' => ['' => 'ADMIN_FEED_CONDITION_NONE'] + array_combine(Shops_Model_DbTable_Item::FEED_CONDITIONS, array_map(static fn(string $condition): string => 'ADMIN_FEED_CONDITION_' . strtoupper($condition), Shops_Model_DbTable_Item::FEED_CONDITIONS)),
			'format' => ['type' => 'string'], 'tab' => 'products', 'col' => 6,
		]);

		$this->addElement([
			'name' => 'contactenabled',
			'type' => 'checkbox',
			'label' => 'ADMIN_CONTACT_ENABLED',
			'format' => ['type' => 'int'],
			'default' => 0,
			'description' => 'ADMIN_CONTACT_ENABLED_INFO',
			'tab' => 'inquiries',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'inquiryenabled',
			'type' => 'checkbox',
			'label' => 'ADMIN_INQUIRY_ENABLED',
			'format' => ['type' => 'int'],
			'default' => 0,
			'description' => 'ADMIN_INQUIRY_ENABLED_INFO',
			'tab' => 'inquiries',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'language',
			'type' => 'select',
			'label' => 'ADMIN_LANGUAGE',
			'options' => [],
			'source' => 'language',
			'format' => ['type' => 'string'],
			'section' => 'ADMIN_SITE_REGION',
			'tab' => 'settings',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'albisenabled', 'type' => 'checkbox', 'label' => 'ADMIN_ALBIS_ENABLED',
			'description' => 'ADMIN_ALBIS_INFO', 'format' => ['type' => 'int'], 'default' => 0, 'section' => 'ADMIN_ALBIS', 'tab' => 'products', 'col' => 12,
		]);
		$this->addElement([
			'name' => 'albisenvironment', 'type' => 'select', 'label' => 'ADMIN_ALBIS_ENVIRONMENT',
			'options' => ['test' => 'Test', 'live' => 'Live'], 'format' => ['type' => 'string'],
			'default' => 'test', 'attribs' => ['pattern' => 'test|live'], 'section' => 'ADMIN_ALBIS', 'tab' => 'products', 'col' => 6,
		]);
		foreach (['albisthreshold' => ['ADMIN_ALBIS_THRESHOLD', 5000], 'albisfeenet' => ['ADMIN_ALBIS_FEE_NET', null]] as $name => [$label, $default]) {
			$this->addElement([
				'name' => $name, 'type' => 'text', 'label' => $label, 'default' => $default,
				'format' => ['type' => 'decimal', 'precision' => 2, 'preserveZero' => true], 'attribs' => ['class' => 'number'], 'section' => 'ADMIN_ALBIS', 'tab' => 'products', 'col' => 6,
			]);
		}
		foreach (['albisproductgroup' => ['ADMIN_ALBIS_PRODUCT_GROUP', 23], 'albiscontracttype' => ['ADMIN_ALBIS_CONTRACT_TYPE', 1], 'albispaymentmode' => ['ADMIN_ALBIS_PAYMENT_MODE', 2]] as $name => [$label, $default]) {
			$this->addElement([
				'name' => $name, 'type' => 'number', 'label' => $label, 'default' => $default,
				'format' => ['type' => 'int'], 'attribs' => ['min' => 1, 'max' => 2147483647], 'section' => 'ADMIN_ALBIS', 'tab' => 'products', 'col' => 6,
			]);
		}

		$this->addElement([
			'name' => 'timezone',
			'type' => 'text',
			'label' => 'ADMIN_TIMEZONE',
			'format' => ['type' => 'string'],
			'attribs' => ['maxlength' => 255],
			'section' => 'ADMIN_SITE_REGION',
			'description' => 'ADMIN_TIMEZONE_INFO',
			'tab' => 'settings',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'emailsender',
			'type' => 'text',
			'label' => 'ADMIN_EMAIL',
			'format' => ['type' => 'string'],
			'attribs' => ['maxlength' => 255],
			'section' => 'ADMIN_SITE_EMAIL',
			'description' => 'ADMIN_SITE_EMAIL_INFO',
			'tab' => 'settings',
			'col' => 6,
		]);

		// Shop notifications are sent through this account, always on port 465 with SSL/TLS.
		$this->addElement([
			'name' => 'smtphost',
			'type' => 'text',
			'label' => 'ADMIN_SMTP_HOST',
			'description' => 'ADMIN_SMTP_FIXED_CONNECTION',
			'format' => ['type' => 'string'],
			'attribs' => ['maxlength' => 255],
			'section' => 'ADMIN_SITE_EMAIL',
			'tab' => 'settings',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'smtpuser',
			'type' => 'text',
			'label' => 'ADMIN_SMTP_USER',
			'format' => ['type' => 'string'],
			'attribs' => ['maxlength' => 255, 'autocomplete' => 'off'],
			'section' => 'ADMIN_SITE_EMAIL',
			'tab' => 'settings',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'smtppass',
			'type' => 'password',
			'label' => 'ADMIN_SMTP_PASSWORD',
			'attribs' => ['autocomplete' => 'new-password', 'maxlength' => DEEC_Mail_Credentials::MAX_PASSWORD],
			'section' => 'ADMIN_SITE_EMAIL',
			'tab' => 'settings',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'smtppassremove',
			'type' => 'checkbox',
			'label' => 'ADMIN_SMTP_PASSWORD_REMOVE',
			'format' => ['type' => 'bool'],
			'section' => 'ADMIN_SITE_EMAIL',
			'tab' => 'settings',
			'col' => 6,
		]);

		$this->addElement([
			'name' => 'analytics',
			'type' => 'textarea',
			'label' => 'ADMIN_ANALYTICS',
			'description' => 'ADMIN_ANALYTICS_INFO',
			'format' => ['type' => 'string'],
			'attribs' => ['rows' => 12],
			'section' => 'ADMIN_ANALYTICS',
			'tab' => 'settings',
			'col' => 12,
		]);
	}

	protected function validateFormattedValue(array $element, $value): bool
	{
		if (!parent::validateFormattedValue($element, $value)) return false;
		if (in_array($element['name'], ['albisthreshold', 'albisfeenet'], true)) {
			$parsed = DEEC_Filter::applyAll(['amount' => $value], ['amount' => $element['format']], $this->getLocale());
			return $parsed['amount'] !== null && $parsed['amount'] >= 0 && $parsed['amount'] <= 99999999;
		}
		return true;
	}

	// Themes are the stylesheets in css/themes; each only overrides the website theme properties of css/shop.css.
	public static function themes(): array
	{
		$themes = ['default' => 'ADMIN_THEME_DEFAULT'];
		foreach (glob(dirname(__DIR__, 4) . '/css/themes/*.css') ?: [] as $file) {
			$name = basename($file, '.css');
			if (preg_match('/^[a-z0-9_-]+$/', $name) && $name !== 'default') $themes[$name] = $name;
		}
		return $themes;
	}
}
