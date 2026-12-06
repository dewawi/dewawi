<?php

class Application_Model_DbTable_Tag extends DEEC_Model_DbTable_Entity
{
	protected $_name = 'tag';

	public static function internalController(string $module): string
	{
		if (!in_array($module, ['contacts', 'items'], true)) throw new DomainException('MESSAGES_TAG_CONTEXT_INVALID');
		return $module === 'contacts' ? 'contact' : 'item';
	}

	public static function isInternal(array $row): bool
	{
		return in_array([$row['module'] ?? '', $row['controller'] ?? ''], [['contacts', 'contact'], ['items', 'item']], true)
			&& (int)($row['shopid'] ?? 0) === 0;
	}

	public static function normalizeName(string $title): string
	{
		if (!extension_loaded('intl') || !extension_loaded('mbstring')) throw new RuntimeException('Internal tags require intl and mbstring');
		if (!mb_check_encoding($title, 'UTF-8')) throw new DomainException('MESSAGES_TAG_NAME_INVALID');
		$title = Normalizer::normalize($title, Normalizer::FORM_C);
		$title = preg_replace('/^[\p{Z}\s]+|[\p{Z}\s]+$/u', '', $title);
		// The existing utf8/utf8mb3 VARCHAR(255) must never truncate or replace input.
		if ($title === '' || mb_strlen($title, 'UTF-8') > 255 || preg_match('/[\p{C}\x{10000}-\x{10FFFF}]/u', $title)) throw new DomainException('MESSAGES_TAG_NAME_INVALID');
		// Default-ignorable letter fillers and Braille blank cannot form a visible name.
		foreach (mb_str_split($title, 1, 'UTF-8') as $character) {
			if ($character !== "\u{2800}" && preg_match('/[\p{L}\p{N}\p{P}\p{S}]/u', $character)
				&& !IntlChar::hasBinaryProperty(IntlChar::ord($character), IntlChar::PROPERTY_DEFAULT_IGNORABLE_CODE_POINT)) return $title;
		}
		throw new DomainException('MESSAGES_TAG_NAME_INVALID');
	}

	public static function nameKey(string $title): string
	{
		return Normalizer::normalize(mb_convert_case(self::normalizeName($title), MB_CASE_FOLD, 'UTF-8'), Normalizer::FORM_C);
	}

	public function lockCatalog(string $module): void
	{
		self::internalController($module);
		$db = $this->getAdapter();
		if (!$db->getConnection()->inTransaction()) throw new LogicException('Tag catalog lock requires a transaction');
		// One existing owner row serializes both internal catalogs until commit/rollback.
		if (!$db->fetchOne('SELECT id FROM client WHERE id = ? AND deleted = 0 FOR UPDATE', [$this->getClientId()])) {
			throw new DomainException('MESSAGES_TAG_CONTEXT_INVALID');
		}
	}

	public function transaction(string $module, callable $operation)
	{
		$db = $this->getAdapter();
		$own = !$db->getConnection()->inTransaction();
		if ($own) $db->beginTransaction();
		try {
			$this->lockCatalog($module);
			$result = $operation();
			if ($own) $db->commit();
			return $result;
		} catch (Throwable $error) {
			if ($own) $db->rollBack();
			throw $error;
		}
	}

	public function getCatalog(string $module, string $query = '', bool $forUpdate = false): array
	{
		$controller = self::internalController($module);
		$queryKey = $query === '' ? '' : self::nameKey($query);
		if ($forUpdate) $this->lockCatalog($module);
		$select = $this->select()->where('clientid = ?', $this->getClientId())->where('module = ?', $module)
			->where('controller = ?', $controller)->where('shopid = ?', 0)->where('deleted = ?', 0)->order('id ASC')->forUpdate($forUpdate);
		$out = [];
		foreach ($this->fetchAll($select) as $row) {
			if ($row['module'] !== $module || $row['controller'] !== $controller) continue;
			try { $key = self::nameKey((string)$row['title']); }
			catch (DomainException $error) { continue; }
			if ($queryKey !== '' && mb_strpos($key, $queryKey, 0, 'UTF-8') === false) continue;
			$out[(int)$row['id']] = (string)$row['title'];
		}
		return $out;
	}

	public function selectInternal(int $id, string $module, bool $forUpdate = false): array
	{
		$controller = self::internalController($module);
		$row = $forUpdate ? $this->getByIdForUpdate($id) : $this->getById($id);
		if (!$row || $row['module'] !== $module || $row['controller'] !== $controller || (int)$row['shopid'] !== 0) {
			throw new DomainException('MESSAGES_TAG_INVALID');
		}
		self::normalizeName((string)$row['title']);
		return $row;
	}

	public function createConfirmed(string $title, string $module): int
	{
		$title = self::normalizeName($title);
		if ((int)(Zend_Registry::get('User')['clientid'] ?? 0) !== $this->getClientId()) {
			throw new DomainException('MESSAGES_TAG_CREATE_SHARED_DENIED');
		}
		return $this->transaction($module, function() use ($title, $module): int {
			$matches = [];
			$key = self::nameKey($title);
			foreach ($this->getCatalog($module, '', true) as $id => $existing) {
				if (self::nameKey($existing) === $key) $matches[] = $id;
			}
			if (count($matches) > 1) throw new DomainException('MESSAGES_TAG_NAME_CONFLICT');
			if ($matches) return $matches[0];
			return parent::create(['shopid' => 0, 'title' => $title, 'module' => $module, 'controller' => self::internalController($module)]);
		});
	}

	public function findOrCreate(string $title, string $module, string $controller): int
	{
		throw new DomainException('MESSAGES_TAG_CONFIRM_REQUIRED');
	}

	public static function canManage(string $module): bool
	{
		self::internalController($module);
		$user = (array)Zend_Registry::get('User');
		$client = (array)Zend_Registry::get('Client');
		$owner = (int)($client['modules'][$module] ?? $user['clientid'] ?? 0);
		return !empty($user['id']) && !empty($user['admin']) && $owner > 0 && $owner === (int)($user['clientid'] ?? 0);
	}

	public function requireManagement(string $module): void
	{
		if (!self::canManage($module) || $this->getClientId() !== (int)Zend_Registry::get('User')['clientid']) {
			throw new DomainException('MESSAGES_ACCESS_DENIED', 403);
		}
	}

	private function internalDefinitions(string $module, bool $locked): array
	{
		return $this->fetchAll($this->select()->where('clientid = ?', $this->getClientId())->where('BINARY module = ?', $module)
			->where('BINARY controller = ?', self::internalController($module))->where('shopid = ?', 0)->where('deleted = ?', 0)
			->order('id ASC')->forUpdate($locked))->toArray();
	}

	public function integrityState(string $module, bool $locked = false): array
	{
		$this->requireManagement($module);
		$db = $this->getAdapter();
		$own = !$db->getConnection()->inTransaction();
		if ($own) $db->beginTransaction();
		try {
			if ($locked) $this->lockCatalog($module);
			$definitions = $this->internalDefinitions($module, $locked);
			$rows = (new Application_Model_DbTable_Tagentity())->setClientId($this->getClientId())->integrityRows($module, $locked);
			$counts = array_fill_keys(['definitions', 'used', 'unused', 'active_assignments', 'valid_pairs', 'empty', 'duplicates', 'deleted_parents',
				'missing_definitions', 'deleted_definitions', 'missing_parents', 'foreign_definitions', 'foreign_parents', 'inbound_conflicts',
				'unknown_states', 'security_conflicts', 'unresolved_references', 'invalid_names', 'name_conflict_groups', 'name_conflict_excess'], 0);
			$counts['definitions'] = count($definitions);
			$counts['active_assignments'] = count($rows['own']);
			$counts['inbound_conflicts'] = count($rows['reverse']);
			$names = $invalidNames = $conflicts = $unresolved = $used = $keepers = [];
			$previousPair = null; $keeper = null; $hasDuplicates = false;
			$candidates = ['empty' => [], 'duplicates' => [], 'deleted_parents' => []];
			foreach ($definitions as $tag) {
				try { $key = self::nameKey((string)$tag['title']); }
				catch (DomainException $error) { $invalidNames[] = ['id' => (int)$tag['id'], 'title' => (string)$tag['title']]; continue; }
				$names[$key][] = ['id' => (int)$tag['id'], 'title' => (string)$tag['title']];
			}
			foreach ($rows['reverse'] as $row) $conflicts[(int)$row['id']] = true;
			foreach ($rows['own'] as $row) {
				$id = (int)$row['id'];
				$empty = (int)$row['tagid'] === 0;
				$missingTag = !$empty && $row['definition_id'] === null;
				$deletedTag = $row['definition_id'] !== null && (int)$row['definition_deleted'] !== 0;
				$foreignTag = $row['definition_id'] !== null && ((int)$row['definition_client'] !== $this->getClientId()
					|| $row['definition_module'] !== $module || $row['definition_controller'] !== self::internalController($module) || (int)$row['definition_shop'] !== 0);
				$missingParent = $row['parent_id'] === null;
				$foreignParent = !$missingParent && (int)$row['parent_client'] !== $this->getClientId();
				$deletedParent = !$missingParent && !$foreignParent && (int)$row['parent_deleted'] === 1;
				$unknown = (!$missingParent && !in_array((int)$row['parent_deleted'], [0, 1], true))
					|| ($row['definition_id'] !== null && !in_array((int)$row['definition_deleted'], [0, 1], true)) || ($empty && $row['definition_id'] !== null);
				foreach (['empty' => $empty, 'missing_definitions' => $missingTag, 'deleted_definitions' => $deletedTag,
					'foreign_definitions' => $foreignTag, 'missing_parents' => $missingParent, 'foreign_parents' => $foreignParent,
					'deleted_parents' => $deletedParent, 'unknown_states' => $unknown] as $key => $found) if ($found) $counts[$key]++;
				if ($foreignTag || $foreignParent) $conflicts[$id] = true;
				if ($missingTag || $deletedTag || $missingParent || $unknown) $unresolved[$id] = true;
				if ($foreignTag || $foreignParent || $missingTag || $deletedTag || $missingParent || $unknown) continue;
				if ($empty) $candidates['empty'][] = $id;
				if ($deletedParent) { $candidates['deleted_parents'][] = $id; continue; }
				if ($empty) continue;
				$pair = $row['tagid'] . ':' . $row['entityid'];
				// SQL groups pairs contiguously, keeping their first row by ordering, then ID.
				if ($pair !== $previousPair) {
					$counts['valid_pairs']++; $used[(int)$row['tagid']] = true;
					$previousPair = $pair; $hasDuplicates = false;
					$keeper = ['id' => $id, 'tagid' => (int)$row['tagid'], 'entityid' => (int)$row['entityid'], 'ordering' => (int)$row['ordering']];
				} else {
					if (!$hasDuplicates) $keepers[] = $keeper;
					$hasDuplicates = true; $candidates['duplicates'][] = $id;
				}
			}
			$nameConflicts = [];
			foreach ($names as $group) if (count($group) > 1) {
				$nameConflicts[] = ['title' => self::normalizeName($group[0]['title']), 'tags' => $group];
				$counts['name_conflict_excess'] += count($group) - 1;
			}
			$counts['used'] = count($used);
			$counts['unused'] = count($definitions) - count($used);
			$counts['duplicates'] = count($candidates['duplicates']);
			$counts['invalid_names'] = count($invalidNames);
			$counts['name_conflict_groups'] = count($nameConflicts);
			$counts['security_conflicts'] = count($conflicts);
			$counts['unresolved_references'] = count($unresolved);
			$fingerprint = hash_init('sha256');
			hash_update($fingerprint, serialize([$module, $this->getClientId(), $definitions]));
			foreach ($rows as $kind => $references) {
				hash_update($fingerprint, serialize($kind));
				foreach ($references as $row) hash_update($fingerprint, serialize($row));
			}
			$result = ['report' => ['counts' => $counts, 'invalid_names' => $invalidNames, 'name_conflicts' => $nameConflicts],
				'candidates' => $candidates, 'keepers' => $keepers,
				'fingerprint' => hash_final($fingerprint)];
			if ($own) $db->commit();
			return $result;
		} catch (Throwable $error) { if ($own) $db->rollBack(); throw $error; }
	}

	private function integrityPreview(string $module, array $kinds, bool $locked): array
	{
		if (!$kinds || count($kinds) > 3 || array_filter($kinds, static fn($kind) => !is_string($kind) || !in_array($kind, ['empty', 'duplicates', 'deleted_parents'], true))) throw new DomainException('MESSAGES_TAG_CLEANUP_TYPES');
		$kinds = array_values(array_unique($kinds)); sort($kinds, SORT_STRING);
		$state = $this->integrityState($module, $locked);
		if ($state['report']['counts']['security_conflicts'] || $state['report']['counts']['unresolved_references']) throw new DomainException('MESSAGES_TAG_CLEANUP_BLOCKED', 409);
		$ids = [];
		foreach ($kinds as $kind) $ids = array_merge($ids, $state['candidates'][$kind]);
		$unique = array_values(array_unique($ids)); sort($unique, SORT_NUMERIC);
		$summary = array_fill_keys(['affected', 'active_rows', 'invalid_rows', 'duplicates', 'target_active_rows', 'target_invalid_rows', 'existing_target', 'new_target', 'redundant', 'final_uses', 'deleted_definitions'], 0);
		$summary += ['cleanup_rows' => count($unique), 'empty_rows' => in_array('empty', $kinds, true) ? count($state['candidates']['empty']) : 0,
			'duplicate_rows' => in_array('duplicates', $kinds, true) ? count($state['candidates']['duplicates']) : 0,
			'deleted_parent_rows' => in_array('deleted_parents', $kinds, true) ? count($state['candidates']['deleted_parents']) : 0,
			'overlap_rows' => count($ids) - count($unique), 'retained_rows' => in_array('duplicates', $kinds, true) ? count($state['keepers']) : 0];
		return ['operation' => 'cleanup', 'ids' => [], 'title' => '', 'targetid' => 0, 'kinds' => $kinds,
			'fingerprint' => hash('sha256', serialize([$kinds, $state['fingerprint']])), 'candidate_ids' => $unique,
			'tags' => [], 'target' => null, 'matches' => [], 'summary' => $summary,
			'retained' => in_array('duplicates', $kinds, true) ? array_slice($state['keepers'], 0, 20) : []];
	}

	public function managementList(string $module): array
	{
		$this->requireManagement($module);
		$parent = self::internalController($module);
		// Aggregate once; assignment duplicates never inflate the distinct parent count.
		$sql = "SELECT t.*, COUNT(DISTINCT CASE WHEN e.clientid=t.clientid AND BINARY e.module=BINARY t.module AND BINARY e.controller=BINARY t.controller AND p.clientid=t.clientid AND p.deleted=0 THEN p.id END) AS uses,
			COUNT(e.id) AS active_rows,
			SUM(CASE WHEN e.id IS NOT NULL AND (e.clientid<>t.clientid OR NOT(BINARY e.module<=>BINARY t.module) OR NOT(BINARY e.controller<=>BINARY t.controller) OR (p.id IS NOT NULL AND p.clientid<>t.clientid)) THEN 1 ELSE 0 END) AS foreign_rows
			FROM tag t LEFT JOIN tagentity e ON e.tagid=t.id AND e.deleted=0 LEFT JOIN $parent p ON p.id=e.entityid
			WHERE t.clientid=? AND BINARY t.module=? AND BINARY t.controller=? AND t.shopid=0 AND t.deleted=0 GROUP BY t.id ORDER BY t.id";
		return $this->getAdapter()->fetchAll($sql, [$this->getClientId(), $module, $parent]);
	}

	public function managementPreview(string $module, string $operation, array $ids = [], string $title = '', int $targetId = 0, bool $locked = false, array $kinds = []): array
	{
		$this->requireManagement($module);
		if ($operation === 'cleanup') {
			if ($ids || $title !== '' || $targetId) throw new DomainException('MESSAGES_INVALID_REQUEST');
			return $this->integrityPreview($module, $kinds, $locked);
		}
		if ($kinds) throw new DomainException('MESSAGES_INVALID_REQUEST');
		if (!in_array($operation, ['create', 'rename', 'merge', 'clear', 'delete', 'deleteunused'], true)) throw new DomainException('MESSAGES_INVALID_REQUEST');
		$ids = DEEC_Controller_Action::normalizeDeleteIds($ids);
		sort($ids, SORT_NUMERIC);
		if (($operation === 'create' && ($ids || $targetId)) || ($operation !== 'create' && !$ids)
			|| (in_array($operation, ['rename', 'clear'], true) && count($ids) !== 1)
			|| ($operation === 'merge' && ($targetId <= 0 || in_array($targetId, $ids, true)))
			|| ($operation !== 'merge' && $targetId)) throw new DomainException('MESSAGES_INVALID_REQUEST');
		if (in_array($operation, ['create', 'rename'], true)) $title = self::normalizeName($title);
		elseif ($title !== '') throw new DomainException('MESSAGES_INVALID_REQUEST');
		$db = $this->getAdapter();
		$own = !$db->getConnection()->inTransaction();
		if ($own) $db->beginTransaction();
		try {
			if ($locked) $this->lockCatalog($module);
			$controller = self::internalController($module);
			$definitions = $this->internalDefinitions($module, $locked);
			$byId = array_column($definitions, null, 'id');
			foreach (array_merge($ids, $targetId ? [$targetId] : []) as $id) if (!isset($byId[$id])) throw new DomainException('MESSAGES_TAG_INVALID');
			if ($targetId) self::normalizeName((string)$byId[$targetId]['title']);
			$matches = [];
			if (in_array($operation, ['create', 'rename'], true)) {
				$key = self::nameKey($title);
				foreach ($definitions as $row) {
					try { $same = self::nameKey((string)$row['title']) === $key; } catch (DomainException $error) { continue; }
					if ($same && !($operation === 'rename' && (int)$row['id'] === $ids[0])) $matches[] = (int)$row['id'];
				}
				if ($operation === 'rename' && $matches) throw new DomainException('MESSAGES_TAG_RENAME_CONFLICT');
				if (count($matches) > 1) throw new DomainException('MESSAGES_TAG_NAME_CONFLICT');
			}
			$selected = array_values(array_unique(array_merge($ids, $targetId ? [$targetId] : [])));
			sort($selected, SORT_NUMERIC);
			$refs = [];
			if ($selected) {
				// Read parent identity only, including corrupt references, without disclosing parent data.
				$query = $db->quoteInto("SELECT e.*, p.id AS parent_id, p.clientid AS parent_client, p.deleted AS parent_deleted FROM tagentity e LEFT JOIN $controller p ON p.id=e.entityid WHERE e.tagid IN (?) AND e.deleted=0 ORDER BY e.entityid,e.id", $selected);
				$refs = $db->fetchAll($query . ($locked ? ' FOR UPDATE' : ''));
			}
			$sourceParents = $targetParents = $pairs = [];
			$sourceRows = $targetRows = $invalid = $invalidTarget = $duplicates = $validSourceRows = 0;
			foreach ($refs as $row) {
				if ((int)$row['clientid'] !== $this->getClientId() || $row['module'] !== $module || $row['controller'] !== $controller
					|| ($row['parent_id'] !== null && (int)$row['parent_client'] !== $this->getClientId())) throw new DomainException('MESSAGES_TAG_INTEGRITY', 409);
				$isSource = in_array((int)$row['tagid'], $ids, true);
				if ($isSource) $sourceRows++; else $targetRows++;
				$pair = $row['tagid'] . ':' . $row['entityid'];
				if (isset($pairs[$pair])) $duplicates++;
				$pairs[$pair] = true;
				if ($row['parent_id'] === null || (int)$row['parent_deleted'] !== 0) { if ($isSource) $invalid++; else $invalidTarget++; continue; }
				if ($isSource) { $sourceParents[(int)$row['entityid']] = true; $validSourceRows++; }
				else $targetParents[(int)$row['entityid']] = true;
			}
			if ($operation === 'deleteunused' && $sourceRows) throw new DomainException('MESSAGES_TAG_NOT_UNUSED', 409);
			$missing = array_keys(array_diff_key($sourceParents, $targetParents));
			sort($missing, SORT_NUMERIC);
			$summary = ['affected' => count($sourceParents), 'active_rows' => $sourceRows, 'invalid_rows' => $invalid, 'duplicates' => $duplicates,
				'target_active_rows' => $targetRows, 'target_invalid_rows' => $invalidTarget,
				'existing_target' => count(array_intersect_key($sourceParents, $targetParents)), 'new_target' => count($missing),
				'redundant' => $validSourceRows - count($missing), 'final_uses' => count($sourceParents + $targetParents),
				'deleted_definitions' => in_array($operation, ['merge', 'delete', 'deleteunused'], true) ? count($ids) : 0];
			$stateDefinitions = in_array($operation, ['create', 'rename'], true) ? $definitions : array_values(array_intersect_key($byId, array_flip($selected)));
			$fingerprint = hash('sha256', serialize([$module, $this->getClientId(), $operation, $ids, $title, $targetId, $stateDefinitions, $refs]));
			$result = ['operation' => $operation, 'ids' => $ids, 'title' => $title, 'targetid' => $targetId, 'fingerprint' => $fingerprint,
				'tags' => array_map(static fn($id) => ['id' => $id, 'title' => (string)$byId[$id]['title']], $ids),
				'target' => $targetId ? ['id' => $targetId, 'title' => (string)$byId[$targetId]['title']] : null,
				'matches' => array_map(static fn($id) => ['id' => $id, 'title' => (string)$byId[$id]['title']], $matches), 'summary' => $summary, 'missing' => $missing];
			if ($own) $db->commit();
			return $result;
		} catch (Throwable $error) { if ($own) $db->rollBack(); throw $error; }
	}

	public function executeManagement(string $module, array $preview): array
	{
		$this->requireManagement($module);
		return $this->transaction($module, function() use ($module, $preview): array {
			try { $current = $this->managementPreview($module, $preview['operation'], $preview['ids'], $preview['title'], $preview['targetid'], true, $preview['kinds'] ?? []); }
			catch (DomainException $error) {
				if (in_array($error->getMessage(), ['MESSAGES_TAG_INVALID', 'MESSAGES_TAG_NAME_CONFLICT', 'MESSAGES_TAG_RENAME_CONFLICT'], true)) throw new DomainException('MESSAGES_TAG_PREVIEW_STALE', 409);
				throw $error;
			}
			if (!hash_equals($preview['fingerprint'], $current['fingerprint'])) throw new DomainException('MESSAGES_TAG_PREVIEW_STALE', 409);
			$operation = $current['operation'];
			$id = $current['targetid'];
			if ($operation === 'cleanup') (new Application_Model_DbTable_Tagentity())->setClientId($this->getClientId())->softDeleteIntegrityRows($module, $current['candidate_ids']);
			elseif ($operation === 'create') { $id = $this->createConfirmed($current['title'], $module); $this->selectInternal($id, $module, true); }
			elseif ($operation === 'rename') { $id = $current['ids'][0]; $this->updateById($id, ['title' => $current['title']]); }
			else {
				$entityDb = (new Application_Model_DbTable_Tagentity())->setClientId($this->getClientId());
				if ($operation === 'merge') $entityDb->createMergedAssignments($module, $current['missing'], $id);
				$entityDb->clearInternalTags($module, $current['ids']);
				if ($operation !== 'clear') $this->deleteByIds($current['ids']);
			}
			return ['ok' => true, 'operation' => $operation, 'tagid' => $id, 'summary' => $current['summary']];
		});
	}

	public function addTag($data)
	{
		if (self::isInternal($data)) throw new DomainException('MESSAGES_TAG_CONFIRM_REQUIRED');
		return parent::create($data);
	}

	public function getTags($module, $controller, ?int $shopId = null)
	{
		if (self::isInternal(['module' => $module, 'controller' => $controller, 'shopid' => $shopId ?? 0])) return $this->getCatalog($module);
		$where = [$this->getAdapter()->quoteInto('module = ?', $module), $this->getAdapter()->quoteInto('controller = ?', $controller),
			$this->getAdapter()->quoteInto('clientid = ?', $this->getClientId()), $this->getAdapter()->quoteInto('deleted = ?', 0)];
		if ($shopId !== null) $where[] = $this->getAdapter()->quoteInto('shopid = ?', $shopId);
		$out = [];
		foreach ($this->fetchAll($where) as $row) $out[$row['id']] = $row['title'];
		return $out;
	}

	public function getSelectOptions(string $module = '', string $controller = ''): array
	{
		$request = Zend_Controller_Front::getInstance()->getRequest();
		return $this->getTags($module ?: $request->getModuleName(), $controller ?: $request->getControllerName());
	}
}
