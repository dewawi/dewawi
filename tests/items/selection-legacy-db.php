<?php

// Legacy files pin the attribute rows they were prepared from: build them from the rows as they are now (after the re-imports above).
technicalContext(50,500); $service->save($adminSite,$input,$load()['sha256']); $stored = $load();
$import = new Admin_Service_SelectionImport();
foreach([[1,'published'],[2,'published'],[2,'revoked'],[2,'expired'],[3,'published'],[3,'revoked'],[3,'empty']] as [$version,$state]) {
	$_SERVER['REMOTE_ADDR'] = '198.51.100.'.($version*10+strlen($state));
	$id = $newForm('Synthetic legacy '.$version.' '.$state); $config = json_decode($loadForm($id)['fields'],true);
	$legacy = json_decode(json_encode($stored['payload']->publication)); $document = json_decode(json_encode($stored['payload']->catalog));
	$legacy->format_version = $version; $legacy->publication_key = 'synthetic:legacy:'.$id; $legacy->revision = 42; $legacy->status = $state === 'revoked' || $state === 'empty' ? 'revoked' : 'published';
	$legacy->configuration->formid = $id; $legacy->configuration->enabled = (int)($legacy->status === 'published');
	$legacy->catalog->catalog_key = $document->catalog->catalog_key = 'synthetic:legacy:catalog:'.$id;
	if($version < 3) {
		$legacy->valid_from = gmdate('Y-m-d\TH:i:s\Z',time()-7200); $legacy->expires_at = gmdate('Y-m-d\TH:i:s\Z',time()+3600);
		if($state === 'expired') { $legacy->valid_from = '2000-01-01T00:00:00Z'; $legacy->expires_at = '2000-01-02T00:00:00Z'; }
		$legacy->rights = (object)['reference' => 'SYNTHETIC RIGHTS ONLY','verified_by' => 'Synthetic reviewer','verified_at' => $legacy->valid_from,'source_sha256s' => $legacy->provenance->source_sha256s];
		unset($legacy->validity,$legacy->operator_decision,$legacy->configuration,$legacy->provenance,$legacy->rights_records);
	}
	$legacy->catalog->sha256 = hash('sha256',Items_Service_TechnicalJson::encode((new Items_Service_Bergcold())->catalog($document->catalog)));
	$catalogPath = $path.'/500-'.hash('sha256',$legacy->catalog->catalog_key).'-r'.$legacy->catalog->revision.'.json';
	$catalogBytes = Items_Service_TechnicalJson::encode($version === 1 ? $document->catalog : $document);
	file_put_contents($catalogPath,$catalogBytes);
	$config['_settings']['selection'] += ['publication_key' => $legacy->publication_key,'catalog_key' => $legacy->catalog->catalog_key,'catalog_revision' => $legacy->catalog->revision,'catalog_sha256' => $legacy->catalog->sha256];
	if($state === 'empty') {
		unset($legacy->catalog); $legacy->machines = []; $legacy->provenance->source_sha256s = [];
		foreach(['catalog_key','catalog_revision','catalog_sha256'] as $name) unset($config['_settings']['selection'][$name]);
		// Historical unbound disabled files are deliberately inventoried by the explicit import service.
		$config['_settings']['selection']['storage'] = 'legacy_file';
	}
	$manifestPath = $path.'/500-'.$adminSite.'-'.hash('sha256',$legacy->publication_key).'.json'; $bytes = Items_Service_TechnicalJson::encode($legacy);
	if($version === 2 && $state === 'published') $bytes = str_replace('"min":"0.1"','"min":0.1',$bytes);
	file_put_contents($manifestPath,$bytes);
	$db->update('shopinquiryform',['fields' => json_encode($config)],['id = ?' => $id]); $legacySettings = $config['_settings']['selection'];

	$beforePublic = null;
	if($state === 'published') { $scope(500,$adminSite); $beforePublic = $adapter->compare($legacySettings,$publicInput); technicalContext(50,500); }
	$beforeForm = $loadForm($id)['fields']; $plan = $import->run($adminSite,$id);
	$check($plan['status'] === 'review_required' && $loadForm($id)['fields'] === $beforeForm && hash_file('sha256',$manifestPath) === hash('sha256',$bytes),'Legacy dry run modified sources or bindings');
	$expected = array_intersect_key($plan,array_flip(['manifest_sha256','catalog_file_sha256']));
	$bad = clone $legacy; $bad->ownerid = 200; file_put_contents($manifestPath,Items_Service_TechnicalJson::encode($bad));
	$reject(fn() => $import->run($adminSite,$id),'Foreign owner in legacy source accepted'); file_put_contents($manifestPath,$bytes);
	if($version < 3 && $state === 'published') {
		$badCatalog = json_decode($catalogBytes); $assignments = $version === 1 ? $badCatalog : $badCatalog->catalog;
		$assignments->machines[0]->compressors[0]->manufacturersku = 'SYNTHETIC-WRONG-REFERENCE';
		$badManifest = clone $legacy; $badManifest->catalog = clone $legacy->catalog;
		$badManifest->catalog->sha256 = hash('sha256',Items_Service_TechnicalJson::encode((new Items_Service_Bergcold())->catalog($assignments)));
		file_put_contents($catalogPath,Items_Service_TechnicalJson::encode($badCatalog)); file_put_contents($manifestPath,Items_Service_TechnicalJson::encode($badManifest));
		$reject(fn() => $import->run($adminSite,$id),'Contradictory legacy compressor reference accepted');
		file_put_contents($catalogPath,$catalogBytes); file_put_contents($manifestPath,$bytes);
	}
	if($state !== 'empty') {
		file_put_contents($catalogPath,$catalogBytes.' ');
		$reject(fn() => $import->run($adminSite,$id,true,$expected),'Changed reviewed catalog bytes accepted'); file_put_contents($catalogPath,$catalogBytes);
	}

	$reject(fn() => $import->run($adminSite,$id,true,array_replace($expected,['manifest_sha256' => str_repeat('0',64)])),'Forged legacy review checksum accepted');
	$copied = $import->run($adminSite,$id,true,$expected); $reference = $mapping($id);
	$check($copied['status'] === 'imported' && $copied['enabled'] === (int)($legacy->status === 'published') && file_get_contents($manifestPath) === $bytes && file_get_contents($catalogPath) === $catalogBytes,'Legacy takeover changed activation or source bytes');
	$loadedLegacy = $store->find(500,$adminSite,$id,$reference['configuration_key']);
	$check($loadedLegacy['payload']->publication->revision === 42 && $loadedLegacy['payload']->origin->manifest_sha256 === hash('sha256',$bytes) && $loadedLegacy['row']['expires_at'] === ($version < 3 ? str_replace(['T','Z'],[' ',''],$legacy->expires_at) : null),'Legacy revision/hash/expiry lost');
	$reject(fn() => $import->run($adminSite,$id,true,$expected),'Duplicate takeover accepted');
	$duplicateId = $newForm('Conflicting legacy authority'); $duplicate = $config;
	$db->update('shopinquiryform',['fields' => json_encode($duplicate)],['id = ?' => $duplicateId]);
	$reject(fn() => $import->run($adminSite,$duplicateId),'Competing legacy form accepted');

	$scope(500,$adminSite); $reject(fn() => $adapter->compare($legacySettings,$publicInput),'Taken-over file remained a competing authority');
	if($state === 'published') {
		$check($adapter->compare($reference,$publicInput) === $beforePublic && count($beforePublic['candidates']) === 3,'Imported active manifest changed results/choice identities');
		$identity = Shops_Service_BergcoldPublication::with($reference,fn($publication) => $publication->identity());
		$check($identity['sha256'] === hash('sha256',$bytes) && $identity['revision'] === 42,'Imported public hash identity changed');
		if($version === 3) {
			// An imported legacy document keeps its pinned rows until an operator saves it: no silent widening.
			$db->insert('itematr',['parentid' => $ids[0],'itemid' => $ids[0],'atrsetid' => 0,'title' => 'Synthetic legacy note','description' => 'x','clientid' => 500]); $note = (int)$db->lastInsertId();
			$reject(fn() => $adapter->compare($reference,$publicInput),'Imported legacy publication followed changed rows');
			technicalContext(50,500); $check($service->options($adminSite,$id)['status'] === 'needs_refresh','Pinned legacy publication change not explained');
			$db->delete('itematr',['id = ?' => $note]); $scope(500,$adminSite);
			$check($adapter->compare($reference,$publicInput) === $beforePublic,'Restored rows did not restore the imported publication');
		}
	} else $reject(fn() => $adapter->compare($reference,$publicInput),'Revoked/expired imported publication activated');
	technicalContext(50,500);
	$off = array_replace($input,['formid' => $id]); $service->save($adminSite,$off,$loadedLegacy['sha256']);
	$new = $store->find(500,$adminSite,$id,$reference['configuration_key']);
	$check($new['payload']->publication->revision === 43 && $new['row']['expires_at'] === null,'Explicit post-import save did not append next revision');
	if($version === 2 && $state === 'published') {
		// After an operator save the configuration uses current data, but the explicit former rights still bound the sources.
		$service->save($adminSite,array_replace($enabled,['formid' => $id]),$new['sha256']); $resaved = $store->find(500,$adminSite,$id,$reference['configuration_key']);
		$scope(500,$adminSite); $current = $mapping($id); $allowed = $legacy->rights->source_sha256s[0];
		$record = fn($hash) => (object)['source' => (object)['sha256' => $hash],'data' => (object)['operating_envelope' => (object)['vertices' => []]]];
		$rules = Shops_Service_BergcoldPublication::with($current,fn($publication) => [$publication->recordReason($record(str_repeat('a',64))),$publication->recordReason($record($allowed))]);
		$check($resaved['payload']->publication->rights_records && $rules === ['source_not_released',null] && count($adapter->compare($current,$publicInput)['candidates']) === 3,'Former explicit rights no longer bound the current sources');
		technicalContext(50,500); $service->save($adminSite,$off,$resaved['sha256']);
	}
	$reject(fn() => (new Admin_Service_BergcoldPublication())->revoke($adminSite,$id),'Legacy writer overwrote DB authority');
	echo 'PASS: controlled legacy v'.$version.' '.$state." dry-run/import, source preservation, exact identity/expiry, authoritative takeover and duplicate denial\n";
}
