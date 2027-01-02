<?php

/**
 * One read file of a manufacturer's open processing case on the page "Herstellerunterlagen"
 * (items/item/import?format=source&file=<id>, Items_Service_SourcePage): the reviewed format rules of the manufacturer
 * per area, the proposals of new items, and the previews of technical values, item fields, list prices and the spare parts
 * or accessories of one device with one confirmation for all of them. GET only reads; every POST is checked by the CSRF plugin and takes ids only from the
 * request. Each area is read again under its lock and must give the fingerprint of the preview shown.
 */
final class Items_Service_SourceTakeoverPage
{
	// The areas in the order they are taken over: item fields after values and prices, since their titles and numbers are
	// part of what those previews show and check; the relations of the parts, which change no item, at the end.
	public const AREAS = ['attribute', 'pricelist', 'item', 'relation'];
	// The errors of a price header not entered yet.
	private const HEADER = ['ITEMS_PRICELIST_TITLE', 'ITEMS_PRICELIST_VERSION', 'ITEMS_PRICELIST_DATE', 'ITEMS_PRICELIST_CURRENCY'];

	public function __construct(private Zend_Controller_Action $controller) {}

	public function run(int $fileId): void
	{
		$view = $this->controller->view;
		$view->sourcePage = true;
		if(!Items_Service_Source::allowed()) { $view->importError = 'MESSAGES_ACCESS_DENIED'; return; }
		$file = $this->file($fileId);
		if(!$file) { $view->importError = 'ITEMS_SOURCE_NOT_FOUND'; return; }
		$request = $this->controller->getRequest();
		$formats = new Items_Service_SourceFormat();
		$rules = $this->rules($formats, $file);
		$chosen = $this->chosen((array)$request->getParam('rule', []), $rules, $request->isPost());
		[$price, $dated] = $this->price((array)$request->getParam('price', []), $file);
		$tried = $request->isPost() ? [] : $this->fit($request, $file, $rules, $chosen, $price);
		$useSku = (bool)$request->getParam('usemanufacturersku');
		$buildSku = (bool)$request->getParam('buildsku');
		$device = $this->device($request->getParam('device'), $file, $chosen, $rules);
		$state = ['result' => [], 'created' => null, 'error' => null];
		if($request->isPost()) $state = $this->post($request->getPost(), $file, $chosen, $price, $device, $formats) + $state;
		// A rule just reviewed is listed as usable and chosen for its area.
		if(isset($state['reviewed'])) {
			$rules = $this->rules($formats, $file);
			foreach($rules as $area => $list) if(in_array($state['reviewed'], array_column($list, 'id'), true)) $chosen[$area] = $state['reviewed'];
			$device = $this->device($request->getParam('device'), $file, $chosen, $rules);
		}
		$takeover = ['file' => $file, 'rules' => $rules, 'chosen' => $chosen, 'price' => $price, 'dated' => $dated, 'device' => $device, 'devices' => self::devices($chosen, $rules), 'currencies' => Items_Service_PriceList::allowed() ? (new Items_Service_PriceList())->currencies() : [],
			'usemanufacturersku' => $useSku, 'buildsku' => $buildSku, 'editable' => ['attribute' => Items_Service_SourceItems::allowed(), 'pricelist' => Items_Service_PriceList::allowed(), 'item' => Items_Service_SourceItems::allowed(), 'relation' => Items_Service_SourceRelations::allowed()]] + $state;
		// The rule editor of an area: asked for, listing other heads, or kept open with what was entered when its rule was
		// refused.
		$area = (string)$request->getParam('area', '');
		// A form of the editor cut off before its button at the input limit stays open with what arrived (SEC on VM-138).
		$step = $request->getParam('step') ?? ($request->isPost() && $request->getPost('shown') !== null ? 'rule' : null);
		if(in_array($area, self::AREAS, true) && in_array($step, ['rule', 'show'], true) && !isset($state['reviewed'])) {
			$view->sourceTakeover = $takeover + ['editor' => $this->editor($area, $file, $rules, $chosen, $request)];
			return;
		}
		[$sections, $newItems] = $this->previews($file, $rules, $chosen, $price, $device, $useSku, $buildSku, (bool)$request->getParam('preview'), $tried);
		// Item numbers entered that were refused show again with their rows marked.
		if(isset($state['newconflicts'], $newItems['preview'])) $newItems['preview'] += ['conflicts' => $state['newconflicts'], 'entered' => $state['newentered'], 'chosen' => $state['newchosen']];
		$view->sourceTakeover = ['chosen' => $chosen] + $takeover + ['sections' => $sections, 'newItems' => $newItems];
	}

	// The heads of the file's tables with the meaning a rule of the area gives them: the one asked for (from), else the
	// chosen or latest rule of the area; after a refused save what was entered. Listed are those with a meaning and those
	// the search finds (Items_Service_SourceRuleForm::shown()).
	private function editor(string $area, array $file, array $rules, array $chosen, Zend_Controller_Request_Http $request): array
	{
		$from = (int)$request->getParam('from') ?: ($chosen[$area] ?? ($rules[$area][0]['id'] ?? 0));
		$base = current(array_filter($rules[$area], static fn(array $rule) => $rule['id'] === $from)) ?: null;
		$raw = $request->getParam('models');
		// Of several layouts of the rule the editor starts with the one that fits this document, else the first (KO P-B).
		$layouts = $area === 'attribute' ? Items_Service_SourceFormat::layouts($base['rule']['models'] ?? null) : [];
		$fit = count($layouts) > 1 ? Items_Service_SourceAttributeImport::fitting((new Items_Service_Source())->result($file['id'])['tables'], $base['rule']) : null;
		$models = $area !== 'attribute' ? null : ($raw === null ? Items_Service_SourceRuleForm::stored($fit ?? $layouts[0] ?? null) : Items_Service_SourceRuleForm::models((string)$raw));
		$layout = current(array_filter($layouts, static fn(array $layout): bool => Items_Service_SourceRuleForm::stored($layout) === $models)) ?: null;
		$heads = self::heads($file, $models);
		$start = Items_Service_SourceRuleForm::start($request->isPost() ? Items_Service_SourceRuleForm::rule($area, $request->getPost(), array_column($heads, 'text')) : $base['rule'] ?? null, $request->isPost() ? null : $layout);
		$items = new Items_Model_DbTable_Item();
		$catalog = $area === 'attribute' ? Items_Service_SourceRuleForm::catalog($items->getAdapter(), $items->getClientId()) : null;
		// A new rule starts with the meanings of heads that name exactly one field or attribute, marked as proposed (KO A2);
		// nothing is stored before the user saves.
		$proposed = $base === null && !$request->isPost() ? Items_Service_SourceRuleForm::proposed($heads, $area, $catalog, $this->text()) : [];
		$start['meanings'] += $proposed;
		$search = trim((string)$request->getParam('q', ''));
		return ['area' => $area, 'name' => $request->isPost() ? trim((string)$request->getPost('name', '')) : $base['name'] ?? null, 'manufacturer' => $file['manufacturer'], 'from' => $base['id'] ?? 0,
			'heads' => $heads, 'shown' => Items_Service_SourceRuleForm::shown($heads, $start['meanings'], $search), 'search' => $search, 'models' => $models,
			// The other layouts of the rule, which a new revision of the same name keeps unless removed.
			'layouts' => $models === null ? [] : array_values(array_filter(array_map([Items_Service_SourceRuleForm::class, 'stored'], $layouts), static fn(array $other): bool => $other !== $models)),
			'fields' => Items_Service_SourceRuleForm::fields($area), 'catalog' => $catalog, 'start' => $start, 'proposed' => array_keys($proposed),
			// The series a rule's model names may be limited to: of the models of an attribute rule, of the devices a text names.
			'series' => $catalog['series'] ?? ($area === 'relation' ? Items_Service_SourceRuleForm::series($items->getAdapter(), $items->getClientId()) : [])];
	}

	// The heads of the read file as the editor lists them, the models as columns from row $models.
	private static function heads(array $file, ?array $models): array
	{
		return Items_Service_SourceRuleForm::heads((new Items_Service_Source())->result($file['id'])['tables'], $models);
	}

	// The rules of the file's manufacturer the user may use, per area, latest revision first.
	private function rules(Items_Service_SourceFormat $formats, array $file): array
	{
		$rules = array_fill_keys(self::AREAS, []);
		foreach($formats->rules($file['manufacturerid']) as $rule) $rules[$rule['rule']['area']][] = ['id' => (int)$rule['id'], 'name' => $rule['name'], 'revision' => (int)$rule['revision'],
			'reviewed' => $rule['reviewed'] !== null, 'currency' => $rule['rule']['currency'] ?? null, 'rule' => $rule['rule']];
		return $rules;
	}

	// The file of an open case of a manufacturer of the tenant, read in full or in part, that the user may read; or null. With
	// it the next such file of the case in upload order, after the last the first, for the link after a take-over (KO A3).
	private function file(int $fileId): ?array
	{
		$items = new Items_Model_DbTable_Item();
		$db = $items->getAdapter();
		$row = $db->fetchRow('SELECT f.jobid, j.manufacturerid, m.name AS manufacturer FROM sourcejobfile f JOIN sourcejob j ON j.clientid = f.clientid AND j.id = f.jobid AND j.closed IS NULL'
			.' JOIN manufacturer m ON m.clientid = j.clientid AND m.id = j.manufacturerid AND m.deleted = 0 WHERE f.clientid = ? AND f.id = ?', [$items->getClientId(), $fileId]);
		if(!$row) return null;
		// files() lists the newest first.
		$files = array_reverse(array_values(array_filter((new Items_Service_Source())->files((int)$row['jobid']), static fn(array $file): bool => $file['visible'] && in_array($file['state'], ['done', 'partial'], true))));
		$index = array_search($fileId, array_column($files, 'id'), true);
		if($index === false) return null;
		$next = count($files) > 1 ? $files[($index + 1) % count($files)] : null;
		return $files[$index] + ['jobid' => (int)$row['jobid'], 'manufacturerid' => (int)$row['manufacturerid'], 'manufacturer' => $row['manufacturer'], 'next' => $next === null ? null : ['id' => $next['id'], 'name' => $next['name']]];
	}

	// The rule chosen per area: a reviewed rule of the manufacturer named by the request, otherwise on a first visit the only
	// reviewed rule name of the area (its latest revision), otherwise none.
	private function chosen(array $request, array $rules, bool $post): array
	{
		$chosen = [];
		foreach($rules as $area => $list) {
			$reviewed = array_values(array_filter($list, static fn(array $rule) => $rule['reviewed']));
			$id = isset($request[$area]) && is_scalar($request[$area]) ? (int)$request[$area] : null;
			if($id !== null || $post) $chosen[$area] = in_array($id, array_column($reviewed, 'id'), true) ? $id : null;
			else $chosen[$area] = count(array_unique(array_column($reviewed, 'name'))) === 1 ? $reviewed[0]['id'] : null;
		}
		return $chosen;
	}

	// On a first visit an area with reviewed rules of several names takes the one whose latest revision alone finds a table in
	// this document; with several that do none is chosen and the page names them, with none it stays without rule (KO A1).
	// Returns per area the preview read for the rule chosen, or the note on several.
	private function fit(Zend_Controller_Request_Http $request, array $file, array $rules, array &$chosen, array $price): array
	{
		$tried = [];
		$asked = (array)$request->getParam('rule', []);
		foreach($rules as $area => $list) {
			if($chosen[$area] !== null || isset($asked[$area])) continue;
			$latest = [];
			foreach($list as $rule) if($rule['reviewed']) $latest[$rule['name']] ??= $rule['id'];
			if(count($latest) < 2) continue;
			$fits = [];
			foreach($latest as $name => $id) {
				$try = [$area => $id] + $chosen;
				$section = self::attempt(fn() => ['preview' => $this->preview($area, $file['id'], $id, $price, $this->device($request->getParam('device'), $file, $try, $rules))]);
				$error = $section['error'] ?? null;
				// A failure that says nothing about the document leaves the choice to the user.
				if($error === 'ITEMS_EXCEL_FAILED') continue 2;
				if($error !== 'ITEMS_SOURCE_NO_TABLE') $fits[$name] = [$id, $section];
			}
			if(count($fits) === 1) [$chosen[$area], $tried[$area]] = current($fits);
			elseif($fits) $tried[$area] = ['note' => ['ITEMS_SOURCE_TAKEOVER_SEVERAL', [implode(', ', array_keys($fits))]]];
		}
		return $tried;
	}

	// The header of the price list as entered; the title starts from the latest list of the manufacturer or the file name,
	// the price date from the one date the document names as its validity (B1). With it whether the date is that one.
	private function price(array $data, array $file): array
	{
		$text = static fn(string $key) => isset($data[$key]) && is_string($data[$key]) ? trim($data[$key]) : null;
		$title = $text('title');
		$date = $text('pricedate');
		$named = null;
		if(Items_Service_PriceList::allowed()) {
			if($title === null) {
				foreach((new Items_Service_PriceList())->lists() as $list) if((int)$list['manufacturerid'] === $file['manufacturerid'] && $list['state'] === 'active') { $title = $list['title']; break; }
				$title ??= preg_replace('/\.pdf$/i', '', (string)$file['name']);
			}
			// Several dates, or none, propose nothing.
			$dates = (new Items_Service_Source())->result($file['id'])['dates'];
			$named = count($dates) === 1 ? $dates[0] : null;
			$date ??= $named;
		}
		return [['title' => (string)$title, 'version' => (string)$text('version'), 'pricedate' => (string)$date, 'currency' => (string)$text('currency')], $named !== null && $date === $named];
	}

	// The device of the spare parts or accessories as entered, else the one the file name names (proposal()); '' for none,
	// or when the chosen rule reads the devices from the rows.
	private function device($value, array $file, array $chosen, array $rules): string
	{
		if(self::devices($chosen, $rules) !== 'file') return '';
		if(is_string($value)) return mb_substr(trim($value), 0, 255);
		return self::attempt(static fn() => ['device' => (new Items_Service_SourceRelations())->proposal($file['id'], $chosen['relation'])])['device'] ?? '';
	}

	// Where the chosen relation rule finds the devices (Items_Service_SourceRelations::mode()), null without one.
	private static function devices(array $chosen, array $rules): ?string
	{
		$rule = $chosen['relation'] === null ? null : (array_column($rules['relation'], 'rule', 'id')[$chosen['relation']] ?? null);
		return $rule === null ? null : Items_Service_SourceRelations::mode($rule);
	}

	// The previews of the chosen rules, each with its own error, and the proposals of new items from the item rule and the
	// models of the attribute rule whose preview could be read (P-C). A rule
	// that finds no table in this document is not chosen here: a manufacturer's rules of other documents are the normal case,
	// said quietly (KO VM-142). The price header is asked for quietly until it is sent with the preview button (KO VM-143),
	// the device of the parts when the file name names none (P-D). What fit() read is used as it is.
	private function previews(array $file, array $rules, array &$chosen, array $price, string $device, bool $useSku, bool $buildSku, bool $sent, array $tried): array
	{
		$sections = [];
		foreach(self::AREAS as $area) {
			if($chosen[$area] === null) {
				if(isset($tried[$area])) $sections[$area] = $tried[$area];
				continue;
			}
			$section = $tried[$area] ?? self::attempt(fn() => ['preview' => $this->preview($area, $file['id'], $chosen[$area], $price, $device)]);
			$error = $section['error'] ?? null;
			if($error === 'ITEMS_SOURCE_NO_TABLE') {
				$rule = current(array_filter($rules[$area], static fn(array $rule) => $rule['id'] === $chosen[$area]));
				$section = ['note' => ['ITEMS_SOURCE_TAKEOVER_NO_TABLE', [$rule['name']]]];
				$chosen[$area] = null;
			} elseif(!$sent && in_array($error, self::HEADER, true) || $error === 'ITEMS_SOURCE_RELATION_DEVICE') $section = ['note' => [$error, []]];
			$sections[$area] = $section;
		}
		$models = isset($sections['attribute']['preview']) ? $chosen['attribute'] : null;
		$newItems = ($chosen['item'] !== null || $models !== null) && Items_Service_SourceNewItems::allowed()
			? self::attempt(static fn() => ['preview' => (new Items_Service_SourceNewItems())->preview($file['id'], $chosen['item'], $useSku, $models, $buildSku)]) : null;
		if($newItems && isset($newItems['preview']) && !$newItems['preview']['summary']['rows']) $newItems = null;
		return [$sections, $newItems];
	}

	private function preview(string $area, int $fileId, int $formatId, array $price, string $device): array
	{
		return match($area) {
			'relation' => (new Items_Service_SourceRelations())->preview($fileId, $formatId, $device, $this->text()),
			'attribute' => (new Items_Service_SourceAttributeImport())->preview($fileId, $formatId),
			'item' => (new Items_Service_SourceItems())->preview($fileId, $formatId),
			'pricelist' => (new Items_Service_SourcePrices())->preview($fileId, $formatId, array_filter($price, 'strlen')),
		};
	}

	// The translation of a text key with its arguments, for the note a relation keeps of its document.
	private function text(): callable
	{
		$view = $this->controller->view;
		return static fn(string $key, array $args = []): string => (string)$view->translate($key, $args);
	}

	// A step of the page with its error as a text key: known codes as they are, anything else logged and shown as failed.
	private static function attempt(callable $step): array
	{
		try {
			return $step();
		} catch(InvalidArgumentException | DomainException $e) {
			return ['error' => $e->getMessage()];
		} catch(Throwable $e) {
			error_log('Source take-over failed: '.$e->getMessage());
			return ['error' => 'ITEMS_EXCEL_FAILED'];
		}
	}

	private function post(array $data, array $file, array $chosen, array $price, string $device, Items_Service_SourceFormat $formats): array
	{
		$step = $data['step'] ?? '';
		// Without its button the editor form did not arrive in full: nothing is stored.
		if($step === '' && isset($data['shown'])) return ['error' => 'ITEMS_SOURCE_RULE_INCOMPLETE'];
		if($step === 'review') {
			$id = (int)filter_var($data['formatid'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'default' => 0]]);
			// Only a rule of this file's manufacturer is reviewed here.
			$own = array_filter($formats->rules($file['manufacturerid']), static fn(array $rule) => (int)$rule['id'] === $id);
			return self::attempt(static function() use ($formats, $id, $own) {
				if(!$own) throw new DomainException('ITEMS_SOURCE_RULE_NOT_FOUND');
				$formats->review($id);
				return ['reviewed' => $id];
			});
		}
		// Listing other heads of the editor writes nothing; the editor shows again with what was entered.
		if($step === 'show') return [];
		if($step === 'rule') {
			// A rule built on the page is stored and reviewed in one step: the user has just looked at every column.
			$area = (string)($data['area'] ?? '');
			if(!in_array($area, self::AREAS, true)) return ['error' => 'ITEMS_EXCEL_EXPIRED'];
			return self::attempt(static function() use ($formats, $file, $area, $data) {
				$models = $area === 'attribute' ? Items_Service_SourceRuleForm::models($data['models'] ?? null) : null;
				$heads = array_column(self::heads($file, $models), 'text');
				// Every head listed must have arrived: a form cut off at the input limit is refused, not stored in part.
				$shown = is_string($data['shown'] ?? null) && $data['shown'] !== '' ? explode(',', $data['shown']) : [];
				$meanings = is_array($data['meaning'] ?? null) ? $data['meaning'] : [];
				foreach($shown as $index) if(!ctype_digit($index) || !isset($heads[(int)$index]) || !array_key_exists((int)$index, $meanings)) throw new DomainException('ITEMS_SOURCE_RULE_INCOMPLETE');
				if(count($shown) !== count($meanings)) throw new DomainException('ITEMS_SOURCE_RULE_INCOMPLETE');
				// A new revision of the reviewed rule it started from keeps that rule's heads of other documents: heads the user
				// does not see here come only from a rule a user has reviewed (SEC on VM-138).
				$from = (int)($data['from'] ?? 0);
				$base = current(array_filter($formats->rules($file['manufacturerid']), static fn(array $rule) => (int)$rule['id'] === $from && $rule['reviewed'] !== null && $rule['rule']['area'] === $area)) ?: null;
				$name = is_string($data['name'] ?? null) ? $data['name'] : '';
				// Another layout of the same rule is added to it (KO P-B); models as columns and one row per item are not combined.
				$same = $base && trim($name) === $base['name'] && (($base['rule']['models'] ?? null) === null) === ($models === null);
				$rule = Items_Service_SourceRuleForm::rule($area, $data, $heads, $same ? $base['rule'] : null);
				// What the numbers of a model row without label are must be chosen; refused here, not in rule(), so that the editor
				// shows the form again with what was entered (KO VM-186).
				if($models !== null && $models['bare'] && !in_array(Items_Service_SourceFormat::layouts($rule['models'])[0]['field'] ?? null, Items_Service_SourceFormat::BARE, true)) throw new DomainException('ITEMS_SOURCE_RULE_MODELS_FIELD');
				// The one choice of the page the rule check only refuses in general: say which (KO VM-136).
				if(($rule['number'] ?? null) !== null && $rule['number']['decimal'] === $rule['number']['thousands']) throw new DomainException('ITEMS_SOURCE_RULE_SIGNS');
				if(($rule['devices'] ?? null) === 'matrix' && isset($rule['columns']['fits'])) throw new DomainException('ITEMS_SOURCE_RULE_DEVICES_FITS');
				if(($rule['devices'] ?? null) === 'heading' && (isset($rule['columns']['fits']) || isset($rule['columns']['devicetext']))) throw new DomainException('ITEMS_SOURCE_RULE_DEVICES_HEADING');
				if(isset($rule['columns']['devicetext']) && (($rule['devices'] ?? null) === 'matrix' || isset($rule['columns']['fits']))) throw new DomainException('ITEMS_SOURCE_RULE_DEVICES_TEXT');
				$id = $formats->save($file['manufacturerid'], $name, $rule);
				$formats->review($id);
				return ['reviewed' => $id, 'saved' => true];
			});
		}
		if($step === 'new') {
			if($chosen['item'] === null && $chosen['attribute'] === null) return ['error' => 'ITEMS_EXCEL_EXPIRED'];
			$choice = is_array($data['new'] ?? null) ? $data['new'] : [];
			// The models of the attribute rule only when its preview gave them (modelrule); the fingerprint holds whether it did.
			$models = $chosen['attribute'] !== null && (string)($choice['modelrule'] ?? '') === (string)$chosen['attribute'] ? $chosen['attribute'] : null;
			$created = self::attempt(static fn() => ['created' => (new Items_Service_SourceNewItems())->create($file['id'], $chosen['item'], $choice, is_string($choice['fingerprint'] ?? null) ? $choice['fingerprint'] : '', $models)]);
			// Refused for numbers entered: the rows keep their numbers and the section its category, tax rate and group.
			if(isset($created['created']['conflicts'])) return ['error' => 'ITEMS_SOURCE_NEW_SKU_CONFLICT', 'newconflicts' => $created['created']['conflicts'], 'newentered' => $created['created']['entered'],
				'newchosen' => array_map(static fn($value): int => is_scalar($value) ? (int)$value : 0, array_intersect_key($choice, array_flip(['catid', 'taxid', 'techgroupid'])))];
			return $created;
		}
		if($step !== 'confirm') return ['error' => 'ITEMS_EXCEL_EXPIRED'];
		$take = array_values(array_filter(self::AREAS, static fn(string $area) => !empty($data['take'][$area]) && $chosen[$area] !== null));
		$prints = is_array($data['fingerprint'] ?? null) ? $data['fingerprint'] : [];
		if(!$take) return ['error' => 'ITEMS_SOURCE_NOTHING'];
		// Every area taken must still read as shown before any is written; each save checks again under its lock.
		foreach($take as $area) {
			$check = self::attempt(fn() => ['preview' => $this->preview($area, $file['id'], $chosen[$area], $price, $device)]);
			if(isset($check['error'])) return ['error' => $check['error']];
			if(!is_string($prints[$area] ?? null) || !hash_equals($check['preview']['fingerprint'], $prints[$area])) return ['error' => 'ITEMS_EXCEL_CHANGED'];
		}
		$result = [];
		foreach($take as $area) {
			$result[$area] = self::attempt(fn() => ['saved' => match($area) {
				'attribute' => (new Items_Service_SourceAttributeImport())->save($file['id'], $chosen[$area], $prints[$area]),
				'item' => (new Items_Service_SourceItems())->save($file['id'], $chosen[$area], $prints[$area]),
				'pricelist' => (new Items_Service_SourcePrices())->save($file['id'], $chosen[$area], array_filter($price, 'strlen'), $prints[$area]),
				'relation' => (new Items_Service_SourceRelations())->save($file['id'], $chosen[$area], $device, $this->text(), $prints[$area]),
			}]);
		}
		return ['result' => $result];
	}
}
