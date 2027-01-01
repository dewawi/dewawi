<?php

class Admin_Model_Service_ClientInitializer
{
	// $template and $warehouse: the names of the default template and warehouse, in the language of who creates the tenant.
	public function initialize(int $clientId, string $template, string $warehouse): void
	{
		$this->createDefaultCategories($clientId);
		$this->createDefaultConfig($clientId);
		$this->createDefaultCurrencies($clientId);
		$this->createDefaultFilenames($clientId);
		$this->createDefaultIncrements($clientId);
		$this->createDefaultLanguages($clientId);
		$this->createDefaultTaxrates($clientId);
		$this->createDefaultTemplate($clientId, $template);
		$this->createDefaultTextblocks($clientId);
		$this->createDefaultUoms($clientId);
		$this->createDefaultWarehouse($clientId, $warehouse);
	}

	private function createDefaultCategories(int $clientId): void
	{
		$db = new Admin_Model_DbTable_Category();

		$items = [
			['shopid' => 0, 'title' => 'Privatkunden', 'type' => 'contact', 'ordering' => 1, 'parentid' => 0],
			['shopid' => 0, 'title' => 'Geschäftskunden', 'type' => 'contact', 'ordering' => 2, 'parentid' => 0],
			['shopid' => 0, 'title' => 'Lieferanten', 'type' => 'contact', 'ordering' => 3, 'parentid' => 0],
		];

		foreach ($items as $item) {
			$db->addCategory($item, $clientId);
		}
	}

	private function createDefaultConfig(int $clientId): void
	{
		$db = new Admin_Model_DbTable_Config();

		$db->addConfig([
			'timezone' => 'Europe/Berlin',
			'language' => 'de_DE',
		], $clientId);
	}

	private function createDefaultCurrencies(int $clientId): void
	{
		$db = new Admin_Model_DbTable_Currency();

		$items = [
			['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'ordering' => 1],
			['code' => 'USD', 'name' => 'US Dollar', 'symbol' => '$', 'ordering' => 2],
		];

		foreach ($items as $item) {
			$db->addCurrency($item, $clientId);
		}
	}

	private function createDefaultFilenames(int $clientId): void
	{
		$db = new Admin_Model_DbTable_Filename();

		$db->addFilename([
			'creditnote' => 'Gutschrift-%NUMBER%.pdf',
			'deliveryorder' => 'Lieferschein-%NUMBER%.pdf',
			'invoice' => 'Rechnung-%NUMBER%.pdf',
			'purchaseorder' => 'Bestellung-%NUMBER%.pdf',
			'quote' => 'Angebot-%NUMBER%.pdf',
			'quoterequest' => 'Anfrage-%NUMBER%.pdf',
			'reminder' => 'Mahnung-%NUMBER%.pdf',
			'salesorder' => 'Auftragsbestaetigung-%NUMBER%.pdf',
		], $clientId);
	}

	private function createDefaultIncrements(int $clientId): void
	{
		$db = new Admin_Model_DbTable_Increment();

		$db->addIncrement([
			'clientid' => $clientId,
			'contactid' => 10000,
			'creditnoteid' => 10000,
			'deliveryorderid' => 10000,
			'invoiceid' => 10000,
			'purchaseorderid' => 10000,
			'quoteid' => 10000,
			'quoterequestid' => 10000,
			'reminderid' => 10000,
			'salesorderid' => 10000,
			'shoporderid' => 10000,
		], $clientId);
	}

	private function createDefaultLanguages(int $clientId): void
	{
		$db = new Admin_Model_DbTable_Language();

		$items = [
			['code' => 'de_DE', 'name' => 'Deutsch'],
			['code' => 'en_US', 'name' => 'Englisch'],
		];

		foreach ($items as $item) {
			$db->addLanguage($item, $clientId);
		}
	}

	private function createDefaultTaxrates(int $clientId): void
	{
		$db = new Admin_Model_DbTable_Taxrate();

		$items = [
			['name' => 'MwSt (19%)', 'rate' => 19.0000, 'ordering' => 1],
			['name' => 'MwSt (7%)', 'rate' => 7.0000, 'ordering' => 2],
		];

		foreach ($items as $item) {
			$db->addTaxrate($item, $clientId);
		}
	}

	private function createDefaultTemplate(int $clientId, string $description): void
	{
		$db = new Admin_Model_DbTable_Template();

		$db->addTemplate([
			'description' => $description,
			'default' => 1,
		], $clientId);
	}

	private function createDefaultTextblocks(int $clientId): void
	{
		$db = new Admin_Model_DbTable_Textblock();

		// The same texts as the installation (install/config/data.sql, text blocks 1–16): a change belongs in both places.
		$items = [
			['module' => 'sales', 'controller' => 'quote', 'section' => 'header', 'ordering' => 1, 'text' => "<p>Sehr geehrte Damen und Herren,</p>\n<p>vielen Dank f&uuml;r Ihre Anfrage und dem damit verbundenen Interesse. Gerne m&ouml;chten wir Ihnen folgendes Angebot unterbreiten;</p>"],
			['module' => 'sales', 'controller' => 'quote', 'section' => 'footer', 'ordering' => 2, 'text' => "<p>Wir w&uuml;rden uns freuen Ihren Auftrag zu erhalten. Bei Fragen z&ouml;gern Sie nicht uns zu kontaktieren.<br />Wir hoffen auf Ihre Zustimmung und freuen uns auf die Zusammenarbeit.</p>\n<p><strong>Lieferung:</strong> Frei Baustelle Deutschland, ausgenommen deutsche Inseln. Abladen bauseits.<br /><strong>Lieferung:</strong> EXW ab Werk inkl. Verpackung gem&auml;&szlig; Incoterms 2010<br /><strong>Lieferung:</strong> CIP Bestimmungsort innerhalb Deutschlands gem&auml;&szlig; Incoterms 2010, ausgenommen Ost- und Nordseeinseln</p>\n<p><strong>Lieferzeit:</strong> 3-4 Werktage nach Zahlungseingang und technischer Kl&auml;rung<br /><strong>Lieferzeit:</strong> 4-5 Wochen nach Zahlungseingang und Kl&auml;rung aller technischen Fragen und Einzelheiten</p>\n<p><strong>Zahlungsbedingungen:</strong> Vorkasse ohne Abzug<br /><strong>Zahlungsbedingungen:</strong> 50% Vorkasse, Rest bei Fertigstellung jedoch vor Verladung der Ware ohne Abzug</p>\n<p>Die allgemeinen Gesch&auml;ftsbedingungen finden Sie auf unserer Homepage.<br />Irrt&uuml;mer, &Auml;nderungen und Zwischenverkauf vorbehalten.</p>"],
			['module' => 'sales', 'controller' => 'salesorder', 'section' => 'header', 'ordering' => 1, 'text' => "<p>Sehr geehrte Damen und Herren,</p>\n<p>Wir bedanken uns f&uuml;r Ihren Auftrag. Gem&auml;&szlig; unseren allgemeinen Gesch&auml;ftsbedingungen bet&auml;tigen wir den Eingang des Auftrages (evtl. entgegenstehenden Einkaufsbedingungen wird hiermit widersprochen):</p>\n<p>Bitte &uuml;berpr&uuml;fen Sie Ihre Adressdaten auf Richtigkeit, da sp&auml;tere &Auml;nderungen auf der Rechnung nicht m&ouml;glich sind.</p>"],
			['module' => 'sales', 'controller' => 'salesorder', 'section' => 'footer', 'ordering' => 2, 'text' => "<p>Bei R&uuml;ckfragen stehen wir Ihnen selbstverst&auml;ndlich jederzeit gerne zur Verf&uuml;gung.</p>\n<p><strong>Lieferung:</strong> Frei Baustelle Deutschland, ausgenommen deutsche Inseln. Abladen bauseits.<br /><strong>Lieferung:</strong> EXW ab Werk inkl. Verpackung gem&auml;&szlig; Incoterms 2010<br /><strong>Lieferung:</strong> CIP Bestimmungsort innerhalb Deutschlands gem&auml;&szlig; Incoterms 2010, ausgenommen Ost- und Nordseeinseln</p>\n<p><strong>Lieferzeit:</strong> 3-4 Werktage nach Zahlungseingang und technischer Kl&auml;rung<br /><strong>Lieferzeit:</strong> 4-5 Wochen nach Zahlungseingang und Kl&auml;rung aller technischen Fragen und Einzelheiten</p>\n<p><strong>Zahlungsbedingungen:</strong> Vorkasse ohne Abzug<br /><strong>Zahlungsbedingungen:</strong> 50% Vorkasse, Rest bei Fertigstellung jedoch vor Verladung der Ware ohne Abzug</p>\n<p>Die allgemeinen Gesch&auml;ftsbedingungen finden Sie auf unserer Homepage.<br />Irrt&uuml;mer, &Auml;nderungen und Zwischenverkauf vorbehalten.</p>"],
			['module' => 'sales', 'controller' => 'invoice', 'section' => 'header', 'ordering' => 1, 'text' => "<p>Sehr geehrte Damen und Herren,</p>\n<p>vielen Dank f&uuml;r Ihr Vertrauen in unser Unternehmen. Hiermit stellen wir Ihnen folgende Leistungen in Rechnung;</p>"],
			['module' => 'sales', 'controller' => 'invoice', 'section' => 'footer', 'ordering' => 2, 'text' => "<p>Die Rechnung ist sofort f&auml;llig. Bitte &uuml;berweisen Sie den Rechnungsbetrag ohne Abz&uuml;ge auf unser Bankkonto.</p>\n<p>Zahlung innerhalb von 14 Tagen ab Rechnungseingang ohne Abz&uuml;ge an die unten angegebene Bankverbindung.</p>\n<p>Der Rechnungbetrag wird in den n&auml;chsten Tagen von Ihrem uns bekannten Bankkonto eingezogen.</p>\n<p>Betrag dankend per &Uuml;berweisung erhalten. / Der Betrag wurde per PayPal beglichen</p>\n<p>Bei R&uuml;ckfragen stehen wir Ihnen wie gewohnt jederzeit zur Verf&uuml;gung.</p>"],
			['module' => 'sales', 'controller' => 'deliveryorder', 'section' => 'header', 'ordering' => 1, 'text' => "<p>Sehr geehrte Damen und Herren,</p>\n<p>wir bedanken uns f&uuml;r die gute Zusammenarbeit und liefern Ihnen vereinbarungsgem&auml;&szlig; folgende Waren;</p>"],
			['module' => 'sales', 'controller' => 'deliveryorder', 'section' => 'footer', 'ordering' => 2, 'text' => "<p>ACHTUNG: Reklamationsverhalten<br />Sollte es bei einer Anlieferung durch eine Spedition zu einem Transportschaden kommen, lassen Sie diesen bitte direkt auf den Papieren der Spedition vermerken. Sollte der Schaden nicht auf den Papieren der Spedition vermerkt sein, wird dieser von uns nicht anerkannt.</p>\n<p>Die gelieferte Ware bleibt bis zur vollst&auml;ndigen Bezahlung unser Eigentum.</p>\n<p>&nbsp;</p>\n<p>Ware ordnungsgem&auml;&szlig; erhalten: <br /><br /><br />___________________________<br />Datum, Unterschrift</p>"],
			['module' => 'sales', 'controller' => 'creditnote', 'section' => 'header', 'ordering' => 1, 'text' => "<p>Sehr geehrte Damen und Herren,</p>\n<p>gem&auml;&szlig; unserer Vereinbarung schreiben wir Ihnen folgende Leistungen gut;</p>"],
			['module' => 'sales', 'controller' => 'creditnote', 'section' => 'footer', 'ordering' => 2, 'text' => "<p>Wir &uuml;berweisen Ihnen den Gutschriftbetrag in den n&auml;chsten Tagen auf Ihr Bankkonto.</p>\n<p>F&uuml;r weitere Fragen stehen wir Ihnen sehr gerne zur Verf&uuml;gung.</p>"],
			['module' => 'sales', 'controller' => 'reminder', 'section' => 'header', 'ordering' => 1, 'text' => null],
			['module' => 'sales', 'controller' => 'reminder', 'section' => 'footer', 'ordering' => 2, 'text' => null],
			['module' => 'purchases', 'controller' => 'quoterequest', 'section' => 'header', 'ordering' => 1, 'text' => "<p>Sehr geehrte Damen und Herren,</p>\n<p>bitte erstellen Sie uns ein Angebot f&uuml;r die folgende Produkte/Leistungen;</p>"],
			['module' => 'purchases', 'controller' => 'quoterequest', 'section' => 'footer', 'ordering' => 2, 'text' => "<p>Bitte erstellen Sie uns ein ausf&uuml;hrliches Angebot mit genauer Angabe zu den Preisen, den Zahlungs- und Lieferungsbedingungen und der k&uuml;rzesten Lieferfrist.</p>\n<p>Geben Sie uns bitte Ihre Lieferzeit, Gew&auml;hrleistung und Zahlungsbedingungen an.</p>\n<p>Wir ben&ouml;tigen die Ware sp&auml;testens in 10 Tagen nach Auftragserteilung.</p>\n<p>Bitte nennen Sie uns Ihre Zahlungsbedingungen.</p>\n<p>Wir freuen uns auf Ihre baldige Antwort.</p>"],
			['module' => 'purchases', 'controller' => 'purchaseorder', 'section' => 'header', 'ordering' => 1, 'text' => "<p>Sehr geehrte Damen und Herren,</p>\n<p>vielen Dank f&uuml;r Ihr Angebot, hiermit bestellen wir nachfolgende Positionen;</p>"],
			['module' => 'purchases', 'controller' => 'purchaseorder', 'section' => 'footer', 'ordering' => 2, 'text' => "<p>Wir bitten um schnellstm&ouml;gliche Lieferung.</p>"],
		];

		foreach ($items as $item) {
			$db->addTextblock($item, $clientId);
		}
	}

	private function createDefaultUoms(int $clientId): void
	{
		$db = new Admin_Model_DbTable_Uom();

		foreach (['Stück', 'Pack.', 'Std.', 'kg', 'm'] as $title) {
			$db->addUom([
				'title' => $title,
				'default' => (int)($title === 'Stück'),
			], $clientId);
		}
	}

	private function createDefaultWarehouse(int $clientId, string $title): void
	{
		$db = new Admin_Model_DbTable_Warehouse();

		// The active default warehouse, as a tenant from the registration gets it.
		$db->setClientId($clientId)->create([
			'code' => 'MAIN',
			'title' => $title,
			'description' => $title,
			'default' => 1,
			'activated' => 1,
		]);
	}
}
