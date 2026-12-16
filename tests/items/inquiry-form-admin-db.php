<?php

// Inquiry form administration: plain text and checked field changes of the bound 45-machine form, broken and foreign forms,
// protected bindings, the maintained hydraulic field mapping, precise errors, rights, tenant and concurrency, public link and
// label snapshots of old inquiries.
(function() use ($db,$adminSite,$formId,$browserForm,$equipmentFixture,$check,$service) {
	technicalContext(50,500);
	$forms = new Admin_Service_InquiryForms();
	$row = fn(int $id) => $db->fetchRow('SELECT * FROM shopinquiryform WHERE id = ?',[$id]);
	$revisions = fn() => (int)$db->fetchOne('SELECT COUNT(*) FROM selectionrevision');
	$state = fn(int $id) => Admin_Service_InquiryForms::state($row($id));
	$save = fn(int $id, array $values) => $forms->save($adminSite,$id,$values + ['title' => $row($id)['title'],'description' => (string)$row($id)['description'],'fields' => $row($id)['fields'],'state' => $state($id)]);
	$errors = function(int $id, array $values) use ($save,$row): array {
		$before = $row($id);
		try { $save($id,$values); } catch(Admin_Service_InquiryFormsException $e) { if($row($id) !== $before) throw new RuntimeException('Rejected inquiry form change was partly stored'); return $e->errors; }
		throw new RuntimeException('Invalid inquiry form change was stored');
	};
	$denied = function(callable $call, int $code, string $message) {
		try { $call(); } catch(DomainException $e) { if($e->getCode() === $code) return; throw new RuntimeException($message.': '.$e->getMessage()); }
		throw new RuntimeException($message);
	};
	$selection = fn(int $id) => json_decode($row($id)['fields'],true)['_settings'];

	$original = $row($formId);
	// Listing reaches every form of the shop, also without selection method and with broken JSON.
	$db->insert('shopinquiryform',['clientid' => 500,'shopid' => $adminSite,'title' => 'Kontakt <b>alt</b>','language' => 'de','fields' => '{"1": [{"name": "nachricht", "type": "textarea"}],']); $broken = (int)$db->lastInsertId();
	$db->insert('shopinquiryform',['clientid' => 500,'shopid' => $adminSite,'title' => 'Gelöscht','fields' => '{}','deleted' => 1]); $deleted = (int)$db->lastInsertId();
	$listed = array_column($forms->forms($adminSite)['forms'],'title','id');
	$check(isset($listed[$formId],$listed[$broken],$listed[$browserForm],$listed[$equipmentFixture['formid']]) && !isset($listed[$deleted]),'Inquiry form list misses broken, unbound or selection forms or shows deleted ones');
	$opened = $forms->load($adminSite,$broken);
	$check($opened['fields'] === $row($broken)['fields'] && $opened['errors'][0][0] === 'ERROR_JSON' && $opened['url'] === '','Broken form not shown exactly as stored with its error');

	// Text-only changes keep the stored field bytes, the publication and its 45 machines.
	$before = $service->options($adminSite,$formId); $fields = $row($formId)['fields']; $count = $revisions();
	$check(!$before['load_error'] && count($before['selected']) === 45,'Bound 45-machine form not loadable before the text change: '.$before['status'].' '.$before['load_error'].' '.count($before['selected']));
	$stored = $save($formId,['title' => '  Kaltwassersatz auslegen und anfragen ','description' => "Geben Sie Kühlbedarf an.\r\nAnschließend wählen Sie ein Modell."]);
	$check($stored['title'] === 'Kaltwassersatz auslegen und anfragen' && $stored['description'] === "Geben Sie Kühlbedarf an.\nAnschließend wählen Sie ein Modell." && $stored['fields'] === $fields,'Text change lost text or changed field bytes');
	$check((int)$stored['modifiedby'] === 50 && $stored['modified'] !== null && $revisions() === $count,'Text change missed modifier or wrote a selection revision');
	$after = $service->options($adminSite,$formId);
	$check(!$after['load_error'] && $after['status'] === $before['status'] && $after['values']['items'] === $before['values']['items'] && $after['etag'] === $before['etag'],'Text change touched the product selection');
	$reopened = $forms->load($adminSite,$formId);
	$check($reopened['form']['title'] === 'Kaltwassersatz auslegen und anfragen' && $reopened['errors'] === [] && json_decode($reopened['fields'],true) === json_decode($fields,true) && str_contains($reopened['fields'],"\n    "),'Reopened form lost text or readable JSON');
	// Unchanged pretty JSON and a text change of a broken form keep the stored bytes.
	$save($formId,['fields' => $reopened['fields'],'title' => 'Kaltwassersatz auslegen und anfragen']);
	$check($row($formId)['fields'] === $fields,'Unchanged readable JSON rewrote the stored field bytes');
	$brokenFields = $row($broken)['fields']; $save($broken,['title' => 'Kontakt']);
	$check($row($broken)['fields'] === $brokenFields && $row($broken)['title'] === 'Kontakt','Text change of a broken form failed or touched its fields');
	// Browsers submit the unchanged editor text with CRLF line breaks: multi-line broken JSON (stored with LF or CRLF) keeps its
	// bytes on a text-only save; a changed broken text is refused without storing the title; the stored state stays the reference.
	foreach(["{\n  \"1\": [\n    {\"name\": \"nachricht\", \"type\": \"textarea\"}\n  ],\n", "{\r\n  \"1\": [\r\n    {\"name\": \"nachricht\"}\r\n  ],"] as $n => $multiline) {
		$db->update('shopinquiryform',['fields' => $multiline],['id = ?' => $broken]);
		$opened = $forms->load($adminSite,$broken);
		$check($opened['fields'] === $multiline && $opened['errors'][0][0] === 'ERROR_JSON','Multi-line broken form not shown as stored');
		$sent = str_replace(["\r\n","\n"],["\n","\r\n"],$opened['fields']);
		$save($broken,['title' => 'Kontakt '.$n,'fields' => $sent]);
		$check($row($broken)['fields'] === $multiline && $row($broken)['title'] === 'Kontakt '.$n,'Text-only save of multi-line broken JSON failed or rewrote its bytes ('.$n.')');
		$save($broken,['title' => 'Kontakt LF '.$n,'fields' => str_replace("\r\n","\n",$multiline)]);
		$check($row($broken)['fields'] === $multiline && $row($broken)['title'] === 'Kontakt LF '.$n,'LF editor text of a CRLF definition rewrote its bytes ('.$n.')');
		$check($errors($broken,['title' => 'Nicht gespeichert','fields' => $sent.' x'])[0][0] === 'ERROR_JSON' && $row($broken)['title'] === 'Kontakt LF '.$n,'Changed broken JSON stored or title saved with it');
		$save($broken,['title' => 'Kontakt '.$n,'fields' => $sent]);
		$check($row($broken)['fields'] === $multiline,'Rejected draft became the stored reference');
	}
	$db->update('shopinquiryform',['fields' => $brokenFields],['id = ?' => $broken]);

	// A valid field change keeps every binding; the selection stays on the same machines without a new revision.
	$config = json_decode($fields,true); $first = array_key_first($config);
	$config[$first][0]['label'] = 'Austrittstemperatur Wasser'; $config[$first][0]['col'] = 4;
	$save($formId,['fields' => json_encode($config,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)]);
	$changed = json_decode($row($formId)['fields'],true);
	$check($changed[$first][0]['label'] === 'Austrittstemperatur Wasser' && $changed[$first][0]['col'] === 4 && $changed['_settings'] === $config['_settings'] && !str_contains($row($formId)['fields'],"\n"),'Valid field change not stored compactly with its bindings');
	$after = $service->options($adminSite,$formId);
	$check(!$after['load_error'] && $after['status'] === $before['status'] && count($after['selected']) === 45 && $after['etag'] === $before['etag'] && $revisions() === $count,'Field change touched the product selection');

	// The optional hydraulic fields of a cooling form are maintained here together with their mapping, checked by the selection
	// contract; the publication stays. Another selection method keeps such a setting locked.
	$beforeHydraulic = $row($formId)['fields']; $hydraulic = json_decode($beforeHydraulic,true); $calculation = (string)$hydraulic['_settings']['selection']['step'];
	$check(!isset($hydraulic['_settings']['selection']['hydraulics']),'Bound form already maps hydraulic fields');
	array_push($hydraulic[$calculation],['name' => 'erweitert_test','type' => 'checkbox','label' => 'Erweiterte Betriebsbedingungen'],
		['name' => 'druck_test','type' => 'number','label' => 'Externer Differenzdruck','unit' => 'bar','depends_on' => 'erweitert_test','depends_value' => '1','attribs' => ['step' => 'any','min' => 0]]);
	$hydraulic['_settings']['selection']['hydraulics'] = ['pressure_field' => 'druck_test'];
	$wrongUnit = $hydraulic; $wrongUnit[$calculation][count($wrongUnit[$calculation]) - 1]['unit'] = 'K';
	$check($errors($formId,['fields' => json_encode($wrongUnit,JSON_UNESCAPED_UNICODE)])[0][0] === 'ERROR_HYDRAULICS','Hydraulic field with a wrong unit accepted');
	$save($formId,['fields' => json_encode($hydraulic,JSON_UNESCAPED_UNICODE)]);
	$after = $service->options($adminSite,$formId);
	$check(json_decode($row($formId)['fields'],true)['_settings']['selection']['hydraulics'] === ['pressure_field' => 'druck_test'] && !$after['load_error'] && $after['etag'] === $before['etag'] && $revisions() === $count,'Hydraulic mapping not saved or publication touched');
	$save($formId,['fields' => Admin_Service_InquiryForms::editorText($beforeHydraulic)]);
	$check($row($formId)['fields'] === $beforeHydraulic,'Hydraulic mapping not removable');
	$catalogForm = ['1' => [['name' => 'suche','type' => 'text','label' => 'Suche']],'2' => [['name' => 'itemid','type' => 'hidden'],['name' => 'email','type' => 'email','label' => 'E-Mail']],'_settings' => ['selection' => ['method' => 'catalog','categories' => [1]]]];
	$db->insert('shopinquiryform',['clientid' => 500,'shopid' => $adminSite,'title' => 'Katalog','language' => 'de','fields' => json_encode($catalogForm)]); $catalog = (int)$db->lastInsertId();
	$catalogForm['1'][] = ['name' => 'druck_test','type' => 'number','label' => 'Druck','unit' => 'bar']; $catalogForm['_settings']['selection']['hydraulics'] = ['pressure_field' => 'druck_test'];
	$check($errors($catalog,['fields' => json_encode($catalogForm)])[0] === ['ERROR_LOCKED','selection.hydraulics'],'Hydraulic mapping accepted for another selection method');
	$check(!$forms->load($adminSite,$catalog)['adjustable'] && !$forms->load($adminSite,$formId)['adjustable'] && !$forms->load($adminSite,$equipmentFixture['formid'])['adjustable'],'Field proposal offered for a form without heat transfer medium');
	$db->delete('shopinquiryform',['id = ?' => $catalog]);

	// Precise errors, nothing stored: JSON, structure, hidden dependent fields, contracts, bindings, size and markup.
	$bound = json_decode($row($formId)['fields'],true);
	$case = function(callable $change) use ($bound) { $config = $bound; $change($config); return json_encode($config,JSON_UNESCAPED_UNICODE); };
	$check($errors($formId,['fields' => '{"1": [}'])[0][0] === 'ERROR_JSON','Invalid JSON not reported');
	$check($errors($formId,['fields' => '[1, 2]'])[0][0] === 'ERROR_ROOT','JSON list accepted as form');
	$duplicate = $errors($formId,['fields' => $case(function(&$c) use ($first) { $c[array_key_last(array_diff_key($c,['_settings' => 1]))][] = $c[$first][0]; })]);
	$check($duplicate[0][0] === 'ERROR_FIELD_DUPLICATE' && $duplicate[0][1] === $bound[$first][0]['name'],'Duplicate field not named');
	$check($errors($formId,['fields' => $case(function(&$c) use ($first) { $c[$first][0]['label'] = 'Wasser <img src=x onerror=alert(1)>'; })])[0] === ['ERROR_FIELD_TEXT',(string)$first,$bound[$first][0]['name'],'label'],'HTML label accepted');
	$check($errors($formId,['fields' => $case(function(&$c) use ($first) { $c[$first][0]['attribs']['onclick'] = 'alert(1)'; })])[0][3] === 'onclick','Event attribute accepted');
	$check($errors($formId,['fields' => $case(function(&$c) use ($first) { $c[$first][0]['onclick'] = 'x'; })])[0][0] === 'ERROR_FIELD_KEY','Unknown field key accepted');
	$check($errors($formId,['fields' => $case(function(&$c) use ($first) { $c[$first][] = ['name' => 'medium','type' => 'select','options' => ['w' => 'Wasser','g' => 'Glykol'],'depends' => ['g' => [['name' => 'anteil','type' => 'zahl']]]]; })])[0] === ['ERROR_FIELD_TYPE',(string)$first,'anteil','zahl'],'Error of a hidden dependent field not named');
	$check($errors($formId,['fields' => $case(function(&$c) use ($first) { $c[$first][] = ['name' => 'medium','type' => 'select','options' => ['w' => 'Wasser'],'depends' => ['glykol' => [['name' => 'anteil','type' => 'number']]]]; })])[0][0] === 'ERROR_FIELD_DEPENDS','Unknown dependency trigger accepted');
	$check($errors($formId,['fields' => $case(function(&$c) { $c['_settings']['selection']['configuration_sha256'] = str_repeat('a',64); })])[0] === ['ERROR_LOCKED','selection.configuration_sha256'],'Changed binding accepted');
	$check($errors($formId,['fields' => $case(function(&$c) { $c['_settings']['selection']['automatic_quote'] = true; })])[0] === ['ERROR_LOCKED','selection.automatic_quote'],'Automatic quote switched on');
	$check($errors($formId,['fields' => $case(function(&$c) { unset($c['_settings']['selection']['storage']); })])[0] === ['ERROR_LOCKED','selection.storage'],'Removed binding accepted');
	$check($errors($formId,['fields' => $case(function(&$c) { $c['_settings']['selection']['item_field'] = 'sku'; })])[0][0] === 'ERROR_LOCKED','Changed model field accepted');
	$check($errors($formId,['fields' => $case(function(&$c) use ($first) { $c[$first][0]['description'] = str_repeat('a',900); for($i = 0; $i < 80; $i++) $c[$first][] = ['name' => 'f'.$i,'type' => 'text','label' => str_repeat('x',900)]; })])[0][0] === 'ERROR_SIZE','Oversized fields accepted');
	$check($errors($formId,['fields' => $case(function(&$c) use ($first) { $c[$first][0]['label'] = "K\u{1F976}hlung"; })])[0][0] === 'ERROR_CHARACTERS','Four-byte characters accepted');
	$check($errors($formId,['title' => ''])[0][0] === 'ERROR_TITLE' && $errors($formId,['title' => str_repeat('T',256)])[0][0] === 'ERROR_TITLE','Empty or long title accepted');
	// Equipment form: orphaned hints after removing the hint field, equipment before the model step, protected rules.
	$eq = $equipmentFixture['formid']; $eqConfig = json_decode($row($eq)['fields'],true);
	$orphan = $eqConfig; $orphan['requirements'] = array_values(array_filter($orphan['requirements'],fn($field) => $field['name'] !== 'pumpe'));
	$check($errors($eq,['fields' => json_encode($orphan)])[0] === ['ERROR_HINT',1,'pumpe'],'Orphaned equipment hint not named');
	$clean = $orphan; $clean['_settings']['selection']['equipment']['hints'] = [];
	$early = $eqConfig; $early['_settings']['selection']['equipment']['step'] = 'requirements';
	$check($errors($eq,['fields' => json_encode($early)])[0] === ['ERROR_EQUIPMENT_STEP','requirements'],'Equipment before the model step accepted');
	$rules = $eqConfig; $rules['_settings']['selection']['equipment']['rules'] = [];
	$rules['_settings']['selection']['equipment']['rules'][] = ['type' => 'one_of','group' => 'Hydraulik'];
	$check(($found = $errors($eq,['fields' => json_encode($rules)]))[0][0] === 'ERROR_LOCKED' && str_starts_with($found[0][1],'selection.equipment.rules.0'),'Equipment rules changed through the text editor: '.json_encode($found));
	$save($eq,['fields' => json_encode($clean,JSON_UNESCAPED_UNICODE)]);
	$check(!isset(array_column(json_decode($row($eq)['fields'],true)['requirements'],null,'name')['pumpe']) && json_decode($row($eq)['fields'],true)['_settings']['selection']['equipment']['hints'] === [],'Field with its hint not removable together');
	// Model and equipment in one step: only the equipment step moves to the model step; bindings, rules and the model field stay.
	$combined = $eqConfig; $combined['modell'][] = $combined['ausstattung'][0]; $combined['contact'] = array_merge([$combined['ausstattung'][1]],$combined['contact']); unset($combined['ausstattung']);
	$combined['_settings']['selection']['equipment']['step'] = 'modell';
	$save($eq,['fields' => json_encode($combined,JSON_UNESCAPED_UNICODE)]);
	$stored = json_decode($row($eq)['fields'],true);
	$check(array_keys($stored) === ['requirements','modell','contact','_settings'] && $stored['_settings']['selection']['equipment']['step'] === 'modell' && array_diff_key($stored['_settings'],['selection' => 1]) === array_diff_key($eqConfig['_settings'],['selection' => 1])
		&& array_diff_key($stored['_settings']['selection'],['equipment' => 1]) === array_diff_key($eqConfig['_settings']['selection'],['equipment' => 1]),'Combined model and equipment step not saved as the only change');
	$check(Shops_Model_FormConfig::bergcoldSettings(Shops_Model_FormConfig::normalize($stored),$stored['_settings']['selection'])['equipment']['step'] === 'modell','Combined step not accepted by the selection contract');
	$requirementsStep = $combined; $requirementsStep['_settings']['selection']['equipment']['step'] = 'requirements';
	$check($errors($eq,['fields' => json_encode($requirementsStep)])[0][0] === 'ERROR_EQUIPMENT_STEP','Equipment before the model accepted');
	// A checkbox label may name one link (privacy policy); other markup and unsafe addresses stay refused.
	$privacy = fn(string $label) => $case(fn(&$c) => $c[array_key_last(array_diff_key($c,['_settings' => 1]))][] = ['name' => 'consent','type' => 'checkbox','label' => $label]);
	$save($formId,['fields' => $privacy('Ich habe die <a href="/datenschutz" target="_blank">Datenschutzerklärung</a> gelesen.')]);
	foreach(['Ich habe die <a href="javascript:alert(1)">Datenschutzerklärung</a> gelesen.','<a href="//fremd.example">x</a>','<a href="/x" onclick="y">x</a>','<a href="/a">a</a> <a href="/b">b</a>','<b>fett</b>'] as $label) $check(($errors($formId,['fields' => $privacy($label)])[0][0] ?? '') === 'ERROR_FIELD_TEXT','Unsafe checkbox label accepted: '.$label);
	$save($formId,['fields' => json_encode($bound,JSON_UNESCAPED_UNICODE)]);
	$form = new Shops_Form_DynamicForm(['k' => [['name' => 'privacy','type' => 'checkbox','required' => true,'label' => 'Ich habe die <a href="/datenschutz" target="_blank">Datenschutz &amp; AGB</a> gelesen.'],['name' => 'other','type' => 'checkbox','label' => 'Mit <b>fett</b> und <a href="javascript:x">Link</a>']]],'k');
	$html = $form->render();
	$check(str_contains($html,'Ich habe die <a href="/datenschutz" target="_blank" rel="noopener">Datenschutz &amp; AGB</a> gelesen.') && str_contains($html,'Mit &lt;b&gt;fett&lt;/b&gt; und &lt;a href=&quot;javascript:x&quot;&gt;Link&lt;/a&gt;') && !str_contains($html,'javascript:x"'),'Checkbox label link not rebuilt safely: '.$html);
	$db->update('shopinquiryform',['fields' => json_encode($eqConfig)],['id = ?' => $eq]);

	// Simple proposal for a four-step form without heat transfer medium settings (the template for cooling forms with a medium is
	// tested in inquiry-conversion-db.php): it only moves the equipment into the model step, drops the then empty step, closes
	// the numbering gap and sets equipment.step; it names the other fields of the model step for a decision.
	$eqRow = $row($eq); $require = $eqConfig['requirements']; $pump = array_values(array_filter($require,fn($field) => $field['name'] === 'pumpe'))[0];
	$fourSteps = ['1' => array_merge([['name' => 'einsatzbereich','type' => 'select','label' => 'Einsatzbereich','required' => true,'options' => ['' => 'Bitte wählen','0' => 'Prozesskühlung','1' => 'Klimakälte']],
			['name' => 'medium','type' => 'select','label' => 'Medium','required' => true,'options' => ['0' => 'Wasser','1' => 'Wasser/Glykol'],'depends' => ['1' => [['name' => 'glykol_typ','type' => 'select','label' => 'Glykolart','options' => ['0' => 'Ethylenglykol','1' => 'Propylenglykol']],['name' => 'glykol_anteil','type' => 'number','label' => 'Glykolanteil','unit' => '%','attribs' => ['min' => 0,'max' => 60,'step' => 'any']]]]]],
			array_values(array_filter($require,fn($field) => $field['name'] !== 'pumpe'))),
		'2' => array_merge($eqConfig['modell'],[$pump,['name' => 'geraeuschreduktion','type' => 'select','label' => 'Geräuschreduktion','options' => ['0' => 'Nein','1' => 'Ja'],'default' => '0'],['name' => 'freitext_optionen','type' => 'textarea','label' => 'Besondere Hinweise']]),
		'3' => [$eqConfig['ausstattung'][0]],
		'4' => [['name' => 'firma','type' => 'text','label' => 'Firma','required' => true],$eqConfig['contact'][0],['name' => 'projektname','type' => 'text','label' => 'Projekt'],$eqConfig['contact'][1]],
		'_settings' => $eqConfig['_settings']];
	$fourSteps['_settings']['selection']['step'] = '1'; $fourSteps['_settings']['selection']['equipment']['step'] = '3';
	$fourSteps['_settings']['selection']['equipment']['hints'][] = ['field' => 'geraeuschreduktion','values' => ['1'],'groups' => ['Schallschutz']];
	// Stored like an existing form (its numbered calculation step is protected in the editor), after the same checks.
	try { $db->update('shopinquiryform',['fields' => $forms->check(json_encode($fourSteps,JSON_UNESCAPED_UNICODE),json_encode($fourSteps))],['id = ?' => $eq]); }
	catch(Admin_Service_InquiryFormsException $e) { throw new RuntimeException('Four-step copy not valid: '.json_encode($e->errors)); }
	$beforeStored = $row($eq)['fields'];
	$opened = $forms->load($adminSite,$eq);
	$check($opened['combinable'] && !$opened['template'] && !$forms->load($adminSite,$formId)['combinable'] && !$forms->load($adminSite,$broken)['combinable'],'Combination proposal offered for the wrong forms');
	$proposal = Admin_Service_InquiryForms::combineProposal($opened['fields']);
	$expected = $fourSteps; $expected['2'] = array_merge([$fourSteps['2'][0],$fourSteps['3'][0]],array_slice($fourSteps['2'],1)); $expected['3'] = $fourSteps['4']; unset($expected['4']);
	$expected['_settings']['selection']['equipment']['step'] = '2';
	$check(json_decode($proposal['fields'],true) === json_decode(json_encode($expected),true) && str_contains($proposal['fields'],'"default": "0"'),'Proposal changed more than the equipment step: '.$proposal['fields']);
	$check($proposal['changes'] === [['PROPOSAL_MOVED','ausstattung','3','2','bergcold_choice'],['PROPOSAL_SETTING','3','2'],['PROPOSAL_REMOVED','3'],['PROPOSAL_RENAMED','4','3'],['PROPOSAL_OTHERS','2','sku, pumpe, geraeuschreduktion, freitext_optionen']],'Proposal changes not named: '.json_encode($proposal['changes']));
	$check($row($eq)['fields'] === $beforeStored,'Proposal stored something');
	foreach([$proposal['fields'],$row($formId)['fields'],'{"1": [','[]'] as $text) {
		try { Admin_Service_InquiryForms::combineProposal($text); $check(false,'Proposal offered twice or for a form without equipment'); } catch(Admin_Service_InquiryFormsException $e) { $check($e->errors === [['PROPOSAL_NONE']],'Unclear proposal refusal'); }
	}
	// Unknown further fields of the equipment step stay there; named steps keep their names.
	$extra = $fourSteps; $extra['3'][] = ['name' => 'aufstellort','type' => 'text','label' => 'Aufstellort'];
	$kept = json_decode(Admin_Service_InquiryForms::combineProposal(json_encode($extra))['fields'],true);
	$check(array_keys($kept) === [1,2,3,4,'_settings'] && $kept[3] === [$extra['3'][1]] && $kept['_settings']['selection']['equipment']['step'] === '2','Further field of the equipment step lost or moved');
	$named = Admin_Service_InquiryForms::combineProposal(json_encode($eqConfig));
	$check(array_keys(json_decode($named['fields'],true)) === ['requirements','modell','ausstattung','contact','_settings'] && array_column($named['changes'],0) === ['PROPOSAL_MOVED','PROPOSAL_SETTING','PROPOSAL_OTHERS'],'Named steps renamed or emptied: '.json_encode($named['changes']));
	$db->update('shopinquiryform',['fields' => json_encode($eqConfig),'title' => $eqRow['title'],'description' => $eqRow['description']],['id = ?' => $eq]);

	// Concurrency: any change after loading (also of the bound fields by a selection save) is a conflict without partial writes.
	$loaded = $state($formId); $db->update('shopinquiryform',['title' => 'Parallel geändert'],['id = ?' => $formId]); $snapshot = $row($formId);
	$denied(fn() => $forms->save($adminSite,$formId,['title' => 'Mein Entwurf','description' => '','fields' => $snapshot['fields'],'state' => $loaded]),409,'Concurrent title change overwritten');
	$check($row($formId) === $snapshot,'Conflict partly stored');
	$loaded = $state($formId); $db->update('shopinquiryform',['fields' => $snapshot['fields'].' '],['id = ?' => $formId]);
	$denied(fn() => $forms->save($adminSite,$formId,['title' => 'Mein Entwurf','description' => '','fields' => $snapshot['fields'],'state' => $loaded]),409,'Changed fields (as by a selection save) not detected as a conflict');
	$db->update('shopinquiryform',['fields' => $snapshot['fields']],['id = ?' => $formId]);

	// Rights, tenant, shop and deleted forms; unchecked input.
	$denied(fn() => $forms->load($adminSite,$deleted),404,'Deleted form opened');
	$db->insert('shop',['clientid' => 500,'title' => 'Other synthetic shop','activated' => 1]); $otherShop = (int)$db->lastInsertId();
	$denied(fn() => $forms->load($otherShop,$formId),404,'Form opened through another shop');
	$denied(fn() => $forms->save($otherShop,$formId,['title' => 'x','description' => '','fields' => '','state' => '']),404,'Form saved through another shop');
	try { $forms->save($adminSite,$formId,['title' => 'x','description' => '','fields' => '','state' => '','language' => 'en']); throw new RuntimeException('Unchecked inquiry form field accepted'); } catch(InvalidArgumentException $e) { $check($e->getMessage() === 'INQUIRY_FORM_INPUT','Unchecked field not rejected'); }
	$db->update('user',['admin' => 0],['id = ?' => 50]); technicalContext(50,500);
	$denied(fn() => $forms->forms($adminSite),403,'Non-administrator listed inquiry forms');
	$denied(fn() => $forms->save($adminSite,$formId,['title' => 'x','description' => '','fields' => '','state' => '']),403,'Non-administrator saved an inquiry form');
	$db->update('user',['admin' => 1],['id = ?' => 50]);
	technicalContext(21,200);
	$caught = null; try { $forms->load($adminSite,$formId); } catch(DomainException $e) { $caught = $e->getCode(); }
	$check(in_array($caught,[403,404],true),'Foreign tenant opened an inquiry form');
	technicalContext(50,500);

	// The link opens the saved form only when the site publishes it under exactly one inquiry address.
	$db->insert('slug',['clientid' => 500,'shopid' => $adminSite,'module' => 'shops','controller' => 'inquiry','entityid' => $formId,'slug' => 'kaltwassersatz-anfrage','parentid' => 0]);
	$check($forms->load($adminSite,$formId)['url'] === 'https://renocold.example.test/kaltwassersatz-anfrage','Saved form link missing');
	$db->insert('slug',['clientid' => 500,'shopid' => $adminSite,'module' => 'shops','controller' => 'inquiry','entityid' => $formId,'slug' => 'zweite-adresse','parentid' => 0]);
	$check($forms->load($adminSite,$formId)['url'] === '','Ambiguous form address linked');
	$db->delete('slug',['controller = ?' => 'inquiry','entityid = ?' => $formId]);
	$db->delete('shopinquiryform',['id IN (?)' => [$broken,$deleted]]); $db->delete('shop',['id = ?' => $otherShop]);
	$db->update('shopinquiryform',array_intersect_key($original,array_flip(['title','description','fields','modified','modifiedby'])),['id = ?' => $formId]);
	$check($service->options($adminSite,$formId)['status'] === $before['status'],'45-machine form not restored');

	// Old answers keep their meaning: the stored definition wins, a removed field shows its raw value marked, never as bare number.
	$view = new Contacts_Service_InquiryView();
	$config = ['1' => [['name' => 'leistung','type' => 'number','label' => 'Leistung','unit' => 'kW'],['name' => 'pumpe','type' => 'select','label' => 'Pumpe gewünscht','options' => ['0' => 'Ja','1' => 'Nein']]],'2' => [['name' => 'email','type' => 'email']]];
	$snapshot = Shops_Service_InquirySummary::definitions(Shops_Model_FormConfig::normalize($config),['leistung' => '12','pumpe' => '0','email' => 'kunde@example.test']);
	$check($snapshot['pumpe'] === ['label' => 'Pumpe gewünscht','type' => 'select','options' => ['0' => 'Ja']] && !isset($snapshot['email']['options']),'Answer definitions not stored compactly');
	$withoutPump = json_encode(['1' => [$config['1'][0]],'2' => $config['2']]);
	$fields = array_column($view->build(['data' => json_encode(['leistung' => '12','pumpe' => '0','email' => 'kunde@example.test','_fields' => $snapshot]),'form_fields' => $withoutPump,'formid' => 1])['fields'],null,'name');
	$check($fields['pumpe']['label'] === 'Pumpe gewünscht' && $fields['pumpe']['value'] === 'Ja' && $fields['pumpe']['translate_value'] && !$fields['pumpe']['removed'] && !isset($fields['_fields']),'Stored definition of a removed field not used');
	$fields = array_column($view->build(['data' => json_encode(['leistung' => '12','pumpe' => '0']),'form_fields' => $withoutPump,'formid' => 1])['fields'],null,'name');
	$check($fields['pumpe']['value'] === '0' && $fields['pumpe']['removed'] && !$fields['pumpe']['translate_value'] && !$fields['leistung']['removed'] && $fields['leistung']['unit'] === 'kW','Removed field of an old inquiry shown as bare value');
	$summary = (new Shops_Service_InquirySummary('de_DE',fn($key,$args = []) => $args ? vsprintf($key,$args) : $key))->build(json_decode($withoutPump,true),['leistung' => '12','pumpe' => '0','_fields' => $snapshot]);
	$check(in_array(['label' => 'Pumpe gewünscht','value' => 'Ja'],$summary['sections'][0]['rows'],true),'Summary ignored the stored answer definition');
	echo "PASS: inquiry form administration (text-only and checked field changes, bindings, precise errors, rights, tenant, conflicts, saved link, old answers)\n";
})();
