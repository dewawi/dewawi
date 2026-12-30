<?php

require_once(__DIR__.'/../DEEC/HtmlSanitizer.php');

// Feed generation of the eBay export; the upload is DEEC_Ebay_Sftp.
class eBay {
	// Attribute name and value pairs the article file has columns for.
	const ATTRIBUTE_PAIRS = 99;

	private int $clientId;

	// Each tenant has its own log file: the log names articles and accounts of the tenant.
	public function __construct(int $clientId) {
		if ($clientId <= 0) throw new InvalidArgumentException('eBay log needs a tenant');
		$this->clientId = $clientId;
	}

	public static function logFile(int $clientId): string {
		return BASE_PATH.'/logs/ebay-'.$clientId.'.log';
	}

	public function getProductIndex() {
		//Set product feed index
		$productIndex = array();
		$productIndex[0] = 'SKU';
		$productIndex[1] = 'Localized For';
		$productIndex[2] = 'Title';
		$productIndex[3] = 'Product Description';
		$productIndex[4] = 'EAN';
		$productIndex[5] = 'Condition';
		$productIndex[6] = 'Measurement System';
		$productIndex[7] = 'Length';
		$productIndex[8] = 'Width';
		$productIndex[9] = 'Height';
		$productIndex[10] = 'Weight Major';
		$productIndex[11] = 'Weight Minor';
		$productIndex[12] = 'Package Type';

		//Set images index
		$productIndex[13] = 'Picture URL 1';
		$productIndex[14] = 'Picture URL 2';
		$productIndex[15] = 'Picture URL 3';
		$productIndex[16] = 'Picture URL 4';
		$productIndex[17] = 'Picture URL 5';
		$productIndex[18] = 'Picture URL 6';
		$productIndex[19] = 'Picture URL 7';
		$productIndex[20] = 'Picture URL 8';
		$productIndex[21] = 'Picture URL 9';
		$productIndex[22] = 'Picture URL 10';
		$productIndex[23] = 'Picture URL 11';
		$productIndex[24] = 'Picture URL 12';
		$productIndex[25] = 'Picture URL 13';
		$productIndex[26] = 'Picture URL 14';
		$productIndex[27] = 'Picture URL 15';
		$productIndex[28] = 'Picture URL 16';
		$productIndex[29] = 'Picture URL 17';
		$productIndex[30] = 'Picture URL 18';
		$productIndex[31] = 'Picture URL 19';
		$productIndex[32] = 'Picture URL 20';
		$productIndex[33] = 'Picture URL 21';
		$productIndex[34] = 'Picture URL 22';
		$productIndex[35] = 'Picture URL 23';
		$productIndex[36] = 'Picture URL 24';

		//$productIndex[25] = 'C:Herstellernummer';
		//$productIndex[26] = 'C:Marke';

		//Set distribution feed index
		$productIndex[40] = 'Category';
		$productIndex[41] = 'Store Category Name 1';
		$productIndex[42] = 'Store Category Name 2';
		$productIndex[43] = 'Shipping Policy';
		$productIndex[44] = 'Payment Policy';
		$productIndex[45] = 'Return Policy';
		$productIndex[46] = 'List Price';
		$productIndex[47] = 'Apply Tax';
		$productIndex[48] = 'VATPercent';

		//Set inventory feed index
		$productIndex[49] = 'Total Ship To Home Quantity';

		//Set attributes
		$attributeIndex = 1;
		while($attributeIndex <= self::ATTRIBUTE_PAIRS) {
			$productIndex[($attributeIndex*2)+100] = 'Attribute Name '.$attributeIndex;
			$productIndex[($attributeIndex*2)+101] = 'Attribute Value '.$attributeIndex;
			++$attributeIndex;
		}

		return $productIndex;
	}

	public function getProductLines($connection, $account, $itemClientId) {
		$accountid = $account['id'];
		$clientid = $account['clientid'];
		$items = $this->getItems($connection, $accountid, $clientid, $itemClientId);
		$productLines = array();
		if($items) {
			require_once(BASE_PATH.'/library/DEEC/PriceRuleShop.php');
			$dir1 = substr($clientid, 0, 1);
			if(strlen($clientid) > 1) $dir2 = substr($clientid, 1, 1);
			else $dir2 = '0';
			$url = $this->url();
			$url = substr($url, 0, strpos($url, 'ebay/index'));
			$imageUrl = $url.'media/'.$dir1.'/'.$dir2.'/'.$clientid.'/images/';
			$imagePath = BASE_PATH.'/media/'.$dir1.'/'.$dir2.'/'.$clientid.'/images/';
			$template = $this->getTemplate($connection, $accountid, $clientid);
			// Tax rate and manufacturer of an item belong to the tenant that owns the item, also for items a parent shares.
			$taxRates = $this->getTaxRates($connection, $itemClientId);
			$manufacturers = $this->getManufacturers($connection, $itemClientId);
			$productCount = 0;
			foreach($items as $item) {
				$images = $this->getImages($connection, $item['itemid'], 'items', 'item');
				$attributes = $this->getAttributes($connection, $item['itemid'], (string)$account['locale']);
				if($images && count($images) && file_exists($imagePath.'/'.$images[0]['url'])) {
					list($width, $height, $type, $attr) = getimagesize($imagePath.'/'.$images[0]['url']);
					if(($width >= 500) || ($height >= 500)) {
						//Define fields
						$locale = $account['locale'];
						if($item['shippingpolicy']) {
							$shippingPolicy = $item['shippingpolicy'];
						} else {
							$shippingPolicy = $account['shippingpolicy'];
						}
						$paymentPolicy = $account['paymentpolicy'];
						$returnPolicy = $account['returnpolicy'];
						$measurementSystem = $account['measurementsystem'];

						//Define fields
						$sku = $item['sku'];
						if($item['gtin']) {
							$ean = $item['gtin'];
						} else {
							$ean = 'nichtzutreffend';
						}
						$title = $item['title'];
						$eBayTitle = $item['ebaytitle'] ? $item['ebaytitle'] : $item['title'];
						$eBayCategory1 = $item['category1'];
						$eBayCategory2 = $item['category2'];
						$eBayStoreCategory1 = $item['ebaystorecategory1'];
						$eBayStoreCategory2 = $item['ebaystorecategory2'];
						// Stored texts enter the offer as rich text: the shop texts by the rules of the website, the texts written
						// for marketplaces and by manufacturers also with tables and https pictures.
						$description = $this->descriptionHtml($item['description']);
						$ebayDescription = $this->richText($item['ebaydescription'], DEEC_HtmlSanitizer::MARKETPLACE);
						$shopDescription = $this->richText($item['shopdescription']);
						$shopDescriptionShort = $this->richText($item['shopdescriptionshort']);
						$shopDescriptionMini = $this->richText($item['shopdescriptionmini']);
						// Set for every item, so an item without manufacturer never shows the text of the previous one.
						$manufacturerDescription = $item['manufacturerid'] ? $this->richText($manufacturers[$item['manufacturerid']]['description'] ?? '', DEEC_HtmlSanitizer::MARKETPLACE) : '';
						$length = $item['length'];
						$width = $item['width'];
						$height = $item['height'];
						$packaginglength = $item['packlength'];
						$packagingwidth = $item['packwidth'];
						$packagingheight = $item['packheight'];
						$weight = $item['weight'];
						$packagingweight = $item['packweight'];
						$special = Items_Model_Entity_Item::effectiveSpecialPrice($item);
						$price = $special ?? $item['price'];
						$condition = 'NEW';
						$applyTax = 1;
						// Brand and tax rate belong to this item alone; an unknown tax rate is never guessed, the item is not listed.
						$taxRate = $item['taxid'] && isset($taxRates[$item['taxid']]) ? $taxRates[$item['taxid']] : null;
						$brand = $item['manufacturerid'] ? ($manufacturers[$item['manufacturerid']]['name'] ?? null) : null;
						//if($item['inventory']) {
						//	$quantity = $item['quantity'];
						//} else {
							$quantity = 100;
						//}

						//Check if ean is 13 digits long
						//if(preg_match("/^[0-9]{13}$/", $ean)) {
							if($title && $price && ($price > 0) && $taxRate !== null) {
								//Set options for price rules
								$options = array();
								if($item['type']) $options['itemtype'] = $item['type'];
								if($item['manufacturerid']) $options['itemmanufacturer'] = $item['manufacturerid'];

								//Use price rules
								$PriceRule = new DEEC_PriceRuleShop();
								if($special === null) $price = $PriceRule->usePricerules($item, $connection, $options);

								$listingPrice = $price;
								if($taxRate) $listingPrice = $listingPrice + ($listingPrice * $taxRate / 100);
								$listingPrice = round($listingPrice, 2);

								//Max title length 80 characters
								if(strlen($eBayTitle) > 82) $eBayTitle = substr($eBayTitle, 0, 82);

								//Create attributes table
								$attributesHtml = $this->attributesHtml($attributes ?: []);

								//Create dimensions table
								$dimensionsHtml = '';
								if($length || $weight) {
									if($width && ($weight || $packagingweight)) $dimensionsHtml = '<h2>Abmessungen & Gewicht</h2>';
									else $dimensionsHtml = '<h2>Abmessungen</h2>';
									$dimensionsHtml .= '<table id="dimensions">';
									if($length) {
										$dimensionsHtml .= '<tr>';
										$dimensionsHtml .= '<td>Tiefe</td>';
										$dimensionsHtml .= '<td>'.$length.'</td>';
										$dimensionsHtml .= '</tr>';
									}
									if($width) {
										$dimensionsHtml .= '<tr>';
										$dimensionsHtml .= '<td>Breite</td>';
										$dimensionsHtml .= '<td>'.$width.'</td>';
										$dimensionsHtml .= '</tr>';
									}
									if($height) {
										$dimensionsHtml .= '<tr>';
										$dimensionsHtml .= '<td>Höhe</td>';
										$dimensionsHtml .= '<td>'.$height.'</td>';
										$dimensionsHtml .= '</tr>';
									}
									if($packaginglength) {
										$dimensionsHtml .= '<tr>';
										$dimensionsHtml .= '<td>Tiefe inkl. Verpackung</td>';
										$dimensionsHtml .= '<td>'.$packaginglength.'</td>';
										$dimensionsHtml .= '</tr>';
									}
									if($packagingwidth) {
										$dimensionsHtml .= '<tr>';
										$dimensionsHtml .= '<td>Breite inkl. Verpackung</td>';
										$dimensionsHtml .= '<td>'.$packagingwidth.'</td>';
										$dimensionsHtml .= '</tr>';
									}
									if($packagingheight) {
										$dimensionsHtml .= '<tr>';
										$dimensionsHtml .= '<td>Höhe inkl. Verpackung</td>';
										$dimensionsHtml .= '<td>'.$packagingheight.'</td>';
										$dimensionsHtml .= '</tr>';
									}
									if($weight) {
										$dimensionsHtml .= '<tr>';
										$dimensionsHtml .= '<td>Gewicht</td>';
										$dimensionsHtml .= '<td>'.$weight.'</td>';
										$dimensionsHtml .= '</tr>';
									}
									if($packagingweight) {
										$dimensionsHtml .= '<tr>';
										$dimensionsHtml .= '<td>Gewicht inkl. Verpackung</td>';
										$dimensionsHtml .= '<td>'.$packagingweight.'</td>';
										$dimensionsHtml .= '</tr>';
									}
									$dimensionsHtml .= '</table>';
								}
								$additionalData = $attributesHtml.$dimensionsHtml;

								//Replace data in template
								$description = $this->fillTemplate((string)$template['html'], [
									'%LOGO%' => $template['logo'],
									'%TITLE%' => $this->text($title),
									'%SKU%' => $this->text($sku),
									'%IMAGE1%' => isset($images[0]['url']) ? $this->imageHtml($imageUrl.$images[0]['url']) : '',
									'%IMAGE2%' => isset($images[1]['url']) ? $this->imageHtml($imageUrl.$images[1]['url']) : '',
									'%DESCRIPTION%' => $description,
									'%EBAYDESCRIPTION%' => $ebayDescription,
									'%SHOPDESCRIPTION%' => $shopDescription,
									'%SHOPDESCRIPTIONSHORT%' => $shopDescriptionShort,
									'%SHOPDESCRIPTIONMINI%' => $shopDescriptionMini,
									'%MANUFACTURERDESCRIPTION%' => $manufacturerDescription,
									'%ADDITIONALDATA%' => $additionalData,
								]);

								//Define lines for product feed
								$productLines[$productCount][0] = $sku;
								$productLines[$productCount][1] = $locale;
								$productLines[$productCount][2] = $eBayTitle;
								$productLines[$productCount][3] = $description;
								$productLines[$productCount][4] = $ean;
								$productLines[$productCount][5] = $condition;
								$productLines[$productCount][6] = $measurementSystem;
								$productLines[$productCount][7] = ''; //Length
								$productLines[$productCount][8] = ''; //Width
								$productLines[$productCount][9] = ''; //Height
								$productLines[$productCount][10] = ''; //Weight Major
								$productLines[$productCount][11] = ''; //Weight Minor
								$productLines[$productCount][12] = ''; //Package Type

								//Set Picture URLs 1 to 24
								$productLines[$productCount][13] = $imageUrl.$images[0]['url']; //Picture URL 1
								$productLines[$productCount][14] = ''; //Picture URL 2
								$productLines[$productCount][15] = ''; //Picture URL 3
								$productLines[$productCount][16] = ''; //Picture URL 4
								$productLines[$productCount][17] = ''; //Picture URL 5
								$productLines[$productCount][18] = ''; //Picture URL 6
								$productLines[$productCount][19] = ''; //Picture URL 7
								$productLines[$productCount][20] = ''; //Picture URL 8
								$productLines[$productCount][21] = ''; //Picture URL 9
								$productLines[$productCount][22] = ''; //Picture URL 10
								$productLines[$productCount][23] = ''; //Picture URL 11
								$productLines[$productCount][24] = ''; //Picture URL 12
								$productLines[$productCount][25] = ''; //Picture URL 13
								$productLines[$productCount][26] = ''; //Picture URL 14
								$productLines[$productCount][27] = ''; //Picture URL 15
								$productLines[$productCount][28] = ''; //Picture URL 16
								$productLines[$productCount][29] = ''; //Picture URL 17
								$productLines[$productCount][30] = ''; //Picture URL 18
								$productLines[$productCount][31] = ''; //Picture URL 19
								$productLines[$productCount][32] = ''; //Picture URL 20
								$productLines[$productCount][33] = ''; //Picture URL 21
								$productLines[$productCount][34] = ''; //Picture URL 22
								$productLines[$productCount][35] = ''; //Picture URL 23
								$productLines[$productCount][36] = ''; //Picture URL 24
								$i = 13;
								foreach($images as $image) {
									if($i < 37) {
										if($image['url'] && file_exists($imagePath.'/'.$image['url'])) {
											list($width, $height, $type, $attr) = getimagesize($imagePath.'/'.$image['url']);
											if(($width >= 500) || ($height >= 500)) {
												$productLines[$productCount][$i] = $imageUrl.$image['url'];
												++$i;
											}
										}
									}
								}

								//Define lines for distribution feed
								$productLines[$productCount][40] = $eBayCategory1;
								$productLines[$productCount][41] = $eBayStoreCategory1;
								$productLines[$productCount][42] = $eBayStoreCategory2;
								$productLines[$productCount][43] = $shippingPolicy;
								$productLines[$productCount][44] = $paymentPolicy;
								$productLines[$productCount][45] = $returnPolicy;
								$productLines[$productCount][46] = $listingPrice;
								$productLines[$productCount][47] = $applyTax;
								$productLines[$productCount][48] = $taxRate;

								//Define lines for inventory feed
								$productLines[$productCount][49] = $quantity;

								//Set attributes
								if(isset($brand)) {
									$productLines[$productCount][50] = 'Marke';
									$productLines[$productCount][51] = $brand;
									$productLines[$productCount][52] = 'Herstellernummer';
									$productLines[$productCount][53] = $sku;
								}

								// The brand pairs come first; attributes beyond the columns of the file are named in the log.
								$specifics = self::specifics($attributes ?: []);
								$room = self::ATTRIBUTE_PAIRS - (isset($brand) ? 2 : 0);
								if(count($specifics) > $room) {
									$this->log('Warning: '.(count($specifics) - $room).' attributes of '.$item['sku'].' not listed, the article file takes '.self::ATTRIBUTE_PAIRS.' per item: '.implode(', ', array_keys(array_slice($specifics, $room, null, true))));
								}
								$i = 1;
								foreach(array_slice($specifics, 0, $room, true) as $name => $value) {
									$productLines[$productCount][$i+100] = $name;
									$productLines[$productCount][$i+101] = $value;
									$i = $i + 2;
								}

								$this->updateItem($connection, $accountid, $clientid, $item['id'], 1);
								++$productCount;
							} else {
								$this->updateItem($connection, $accountid, $clientid, $item['id'], 0);
								$this->log($taxRate === null ? 'Error: no tax rate set for: '.$item['sku'] : 'Error: price or title not set for: '.$item['sku']);
							}
						//} else {
						//	$this->updateItem($connection, $accountid, $clientid, $item['id'], 0);
						//	$this->log('Error: no valid gtin/ean found for: '.$item['sku']);
						//}
					} else {
						$this->updateItem($connection, $accountid, $clientid, $item['id'], 0);
						$this->log('Error: longest side of your eBay images must be a minimum of 500 pixels '.$item['sku'].': '.$width.'x'.$height.' px');
					}
				} else {
					$this->updateItem($connection, $accountid, $clientid, $item['id'], 0);
					$this->log('Error: there is no image for: '.$item['sku'].' ('.$imagePath.'/'.$images[0]['url'].')');
				}
			}
		} else {
			$this->log('There are no items to list for: '.$account['id']);
		}

		return $productLines;
	}

	// Attribute table of the offer description: titles, values and list entries are text; only the table and lists are markup.
	public function attributesHtml(array $attributes): string {
		if(!$attributes) return '';
		$text = [$this, 'text'];
		$html = '<h2>Produkteigenschaften</h2><table id="attributes">';
		foreach($attributes as $attribute) {
			if($attribute['title'] == 'Zeichnung') continue;
			$value = trim((string)$attribute['description']);
			if(strpos($value, '|') !== false) {
				$listItems = array_filter(array_map('trim', explode('|', $value)));
				$value = '<ul style="margin:0;padding-left:18px;">'.implode('', array_map(static fn($listItem): string => '<li>'.$text($listItem).'</li>', $listItems)).'</ul>';
			} else {
				$value = $text($value);
			}
			$html .= '<tr><td>'.$text(self::attributeName($attribute)).'</td><td>'.$value.'</td></tr>';
		}
		return $html.'</table>';
	}

	public function richText($html, array $policy = DEEC_HtmlSanitizer::RICH_TEXT): string {
		return DEEC_HtmlSanitizer::sanitize((string)$html, $policy);
	}

	// A description without paragraphs is plain text: sanitized first, then its lines become a paragraph.
	public function descriptionHtml($text): string {
		$html = $this->richText($text);
		if(strpos($html, '<p>') === false) $html = str_replace("\n", '<br>', '<p>'.$html.'</p>');
		return $html;
	}

	public function imageHtml(string $url): string {
		return '<img src="'.$this->text($url).'"/>';
	}

	// Text of the offer description, such as title, SKU and attributes, never becomes markup.
	public function text($value): string {
		return htmlspecialchars((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	// Fills the listing template in one pass, so text of a value that looks like a placeholder is never replaced.
	public function fillTemplate(string $html, array $values): string {
		$html = str_replace(['-tt-', "\n"], '', strtr($html, array_map('strval', $values)));
		return trim(preg_replace('/\s+/', ' ', $html));
	}

	public function getItems($connection, $accountid, $clientid, $itemClientId) {
		$query = '
				SELECT
					e.*, i.*
				FROM
					ebaylisting e
				LEFT JOIN
					item i
				ON
					i.id = e.itemid
				WHERE
					e.accountid = ?
					AND e.clientid = ?
					AND i.clientid = ?
					AND i.deleted = 0
					AND e.deleted = 0;';
		$result = mysqli_execute_query($connection, $query, [$accountid, $clientid, $itemClientId]);
		if($result && (mysqli_num_rows($result) > 0)) {
			return mysqli_fetch_all($result, MYSQLI_ASSOC);
		} else {
			return false;
		}
	}

	public function getItem($connection, $itemid, $clientid) {
		$query = '
				SELECT
					* FROM item
				WHERE
					id = ?
					AND clientid = ?
					AND deleted = 0;';
		$result = mysqli_execute_query($connection, $query, [$itemid, $clientid]);
		if($result && (mysqli_num_rows($result) > 0)) {
			return mysqli_fetch_array($result);
		} else {
			return false;
		}
	}

	// Attributes of the item's own tenant, also those without a group, that marketplaces may show
	// (Items_Service_AttributeVisibility, channel marketplace, with the release of a value's reference condition); deleted
	// groups stay out. Each carries 'condition', the public wording of its released reference condition or null without
	// one (Items_Service_AttributeConditions::released(), as customer documents), worded in $locale, the language of the
	// eBay account (VM-93), as are the titles (VM-187); a value whose release went away since the read is left out.
	function getAttributes($connection, $itemid, ?string $locale = null) {
		$query = '
				SELECT
					a.*, s.id AS groupid, s.visibility AS groupvisibility, ' . Items_Service_AttributeVisibility::conditionPublic('a') . ' AS ' . Items_Service_AttributeVisibility::CONDITION_FIELD . ' FROM itematr a
				JOIN
					item i ON i.id = a.itemid AND i.clientid = a.clientid
				LEFT JOIN
					itematrset s ON s.id = a.atrsetid AND s.parentid = a.parentid AND s.clientid = a.clientid
				WHERE
					a.itemid = ?
					AND a.deleted = 0
					AND (s.id IS NULL OR s.deleted = 0)
				ORDER
					BY a.ordering;';
		$result = mysqli_execute_query($connection, $query, [$itemid]);
		$rows = $result ? array_values(array_filter(mysqli_fetch_all($result, MYSQLI_ASSOC), static fn(array $row): bool
			=> Items_Service_AttributeVisibility::visible('marketplace', $row, $row['groupid'] === null ? null : ['visibility' => $row['groupvisibility']]))) : [];
		$released = $rows ? Items_Service_AttributeConditions::released((int)$rows[0]['clientid'], array_column($rows, 'conditionid'), $locale) : [];
		// Titles in the language of the account (VM-187); the visibility above decided on the main titles.
		$titles = $rows ? Items_Service_AttributeTitles::titles((int)$rows[0]['clientid'], $locale, array_column($rows, 'attrkey'), []) : [];
		$attributes = [];
		foreach($rows as $row) {
			$conditionId = (int)($row['conditionid'] ?? 0);
			if($conditionId && !isset($released[$conditionId])) continue;
			// The drawing is never listed (attributesHtml(), specifics()); decided here on the main title, before it is translated.
			if($row['title'] == 'Zeichnung') continue;
			$row['title'] = Items_Service_AttributeTitles::attribute($titles, $row['attrkey'], (string)$row['title']);
			$attributes[] = array_diff_key($row, ['groupid' => true, 'groupvisibility' => true, Items_Service_AttributeVisibility::CONDITION_FIELD => true])
				+ ['condition' => $conditionId ? Items_Service_AttributeConditions::publicText($released[$conditionId]) : null];
		}
		return $attributes ?: false;
	}

	// The item specifics of an offer as name => value: eBay takes names and values of up to 65 characters and each name
	// once, so a longer one and a repeated name are left out (the description table shows every value).
	public static function specifics(array $attributes): array {
		$specifics = [];
		foreach($attributes as $attribute) {
			$name = self::attributeName($attribute);
			if($attribute['title'] != 'Zeichnung' && strlen($attribute['description']) <= 65 && strlen($name) <= 65 && !isset($specifics[$name])) $specifics[$name] = $attribute['description'];
		}
		return $specifics;
	}

	// The name of an attribute on the marketplace: its title and, in brackets, the wording of its reference condition, so
	// that values of one title at different conditions keep apart.
	public static function attributeName(array $attribute): string {
		return (string)$attribute['title'].(($attribute['condition'] ?? null) !== null ? ' ('.$attribute['condition'].')' : '');
	}

	public function getImages($connection, $parentid, $module, $controller) {
		$query = '
				SELECT
					* FROM media
				WHERE
					parentid = ?
					AND module = ?
					AND controller = ?
					AND type = "image"
					AND deleted = 0
				ORDER
					BY ordering;';
		$result = mysqli_execute_query($connection, $query, [$parentid, $module, $controller]);
		if($result && (mysqli_num_rows($result) > 0)) {
			return mysqli_fetch_all($result, MYSQLI_ASSOC);
		} else {
			return false;
		}
	}

	public function getTemplate($connection, $accountid, $clientid) {
		$query = '
				SELECT
					* FROM ebaytemplate
				WHERE
					accountid = ?
					AND clientid = ?
					AND deleted = 0;';
		$result = mysqli_execute_query($connection, $query, [$accountid, $clientid]);
		if($result && (mysqli_num_rows($result) > 0)) {
			return mysqli_fetch_array($result);
		} else {
			return false;
		}
	}

	public function getTaxRates($connection, $clientid) {
		$query = '
				SELECT
					* FROM taxrate
				WHERE
					clientid = ?
					AND deleted = 0
				ORDER
					BY ordering;';
		$result = mysqli_execute_query($connection, $query, [$clientid]);
		if($result && (mysqli_num_rows($result) > 0)) {
			$taxrates = array();
			$data = mysqli_fetch_all($result, MYSQLI_ASSOC);
			foreach($data as $taxrate) {
				$taxrates[$taxrate['id']] = $taxrate['rate'];
			}
			return $taxrates;
		} else {
			return false;
		}
	}

	public function getManufacturers($connection, $clientid) {
		$query = '
				SELECT
					* FROM manufacturer
				WHERE
					clientid = ?
					AND deleted = 0
				ORDER
					BY ordering;';
		$result = mysqli_execute_query($connection, $query, [$clientid]);
		if($result && (mysqli_num_rows($result) > 0)) {
			$manufacturers = array();
			$data = mysqli_fetch_all($result, MYSQLI_ASSOC);
			foreach($data as $manufacturer) {
				$manufacturers[$manufacturer['id']] = array();
				$manufacturers[$manufacturer['id']]['name'] = $manufacturer['name'];
				$manufacturers[$manufacturer['id']]['description'] = $manufacturer['description'];
			}
			return $manufacturers;
		} else {
			return false;
		}
	}

	public function updateItem($connection, $accountid, $clientid, $itemid, $listedby) {
		$query = '
				UPDATE
					ebaylisting
				SET
					modified = ?,
					listedby = ?
				WHERE
					itemid = ?
					AND accountid = ?
					AND clientid = ?;';
		$result = mysqli_execute_query($connection, $query, [date("Y-m-d H:i:s"), $listedby, $itemid, $accountid, $clientid]);
		if($result) {
			return true;
		} else {
			return false;
		}
	}

	public function url(){
		return sprintf(
			"%s://%s%s",
			isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] != 'off' ? 'https' : 'http',
			$_SERVER['SERVER_NAME'],
			$_SERVER['REQUEST_URI']
		);
	}
	public function log($message) {
		error_log(date("Y-m-d H:i:s").' '.$message." \n", 3, self::logFile($this->clientId));
	}
}
