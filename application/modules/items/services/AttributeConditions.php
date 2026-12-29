<?php

// Reference conditions of the tenant (PD-02 P3, `itematrcondition`): a versioned condition such as "A35/W7 nach EN 14511"
// that a technical value refers to. A revision a value or another condition refers to never changes: a change becomes a
// new revision, and the values move to it only by an explicit switch with preview. Unused revisions may be edited, and
// removed (deleted = 1) while no active value refers to them. Kinds and parameters come from
// Items_Service_AttributeConditionKinds only. A condition is internal until someone marks it public (PIM-132 E-5); a new
// condition or revision starts internal.
class Items_Service_AttributeConditions
{
	public const LIMIT = 500;
	public const SHOWN = 50;
	private const COLUMNS = 'id, conditionkey, revision, supersedesid, kind, title, basis, parameters_json, deleted, published';

	private Items_Model_DbTable_Item $itemDb;
	private Zend_Db_Adapter_Abstract $db;
	private ?DEEC_Translate $translate;

	public function __construct()
	{
		$this->itemDb = new Items_Model_DbTable_Item();
		$this->db = $this->itemDb->getAdapter();
		$this->translate = Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate') : null;
	}

	// The conditions of the tenant that are not removed, by kind, key and revision, with the number of active values.
	public function all(): array
	{
		$this->requirePermission('view');
		$rows = $this->db->fetchAll('SELECT ' . self::COLUMNS . ' FROM itematrcondition WHERE clientid = ? AND deleted = 0 ORDER BY kind, conditionkey, revision', [$this->clientId()]);
		$uses = $this->db->fetchPairs('SELECT conditionid, COUNT(*) FROM itematr WHERE clientid = ? AND deleted = 0 AND conditionid IS NOT NULL GROUP BY conditionid', [$this->clientId()]);
		$latest = [];
		foreach($rows as $row) $latest[$row['conditionkey']] = max($latest[$row['conditionkey']] ?? 0, (int)$row['revision']);
		$labels = $this->labels($rows);
		$same = $this->samePoints($rows);
		return array_map(fn(array $row): array => $this->describe($row, $labels) + ['uses' => (int)($uses[$row['id']] ?? 0), 'latest' => (int)$row['revision'] === $latest[$row['conditionkey']], 'samePoint' => $same[(int)$row['id']]], $rows);
	}

	// The kinds with their parameters, as the form offers them.
	public function kinds(): array
	{
		$kinds = [];
		foreach(Items_Service_AttributeConditionKinds::KINDS as $kind => $parameters) {
			$fields = [];
			foreach($parameters as $name => $definition) {
				$field = ['name' => $name, 'type' => $definition[0], 'required' => $definition[1], 'oneOf' => in_array($name, Items_Service_AttributeConditionKinds::ONE_OF[$kind] ?? [], true), 'label' => $this->text('ITEMS_CONDITION_PARAMETER_' . strtoupper($name))];
				// A parameter that only applies with another one says so next to its range, e.g. the share of glycol.
				$note = 'ITEMS_CONDITION_NOTE_' . strtoupper($name);
				if($this->text($note) !== $note) $field['note'] = $this->text($note);
				if($definition[0] === 'number') $field += ['unit' => Items_Service_AttributeUnits::symbol($definition[2]), 'min' => $definition[3], 'max' => $definition[4]];
				if($definition[0] === 'choice') $field['choices'] = array_combine($definition[2], array_map(fn(string $choice): string => $this->choice($choice), $definition[2]));
				if($definition[0] === 'condition') $field['kinds'] = $definition[2];
				if($definition[0] === 'text') $field['maxlength'] = $definition[2];
				$fields[] = $field;
			}
			$kinds[$kind] = ['title' => $this->text('ITEMS_CONDITION_KIND_' . strtoupper($kind)), 'parameters' => $fields];
			if(isset(Items_Service_AttributeConditionKinds::ONE_OF[$kind])) $kinds[$kind]['rule'] = $this->text('ITEMS_CONDITION_ONE_OF_' . strtoupper($kind));
		}
		return $kinds;
	}

	// A new condition (revision 1); the key comes from the title unless given.
	public function create(array $input): array
	{
		$this->requirePermission('edit');
		return $this->transaction(function() use ($input) {
			$kind = (string)($input['kind'] ?? '');
			$values = $this->values($kind, $input);
			$key = $this->key($input, $values['title']);
			$this->labelFree($kind, $values, null);
			return $this->insert(['conditionkey' => $key, 'revision' => 1, 'supersedesid' => null, 'kind' => $kind] + $values);
		});
	}

	// Changes a revision nothing refers to yet; its key and kind only while it is the only revision of the key, so all
	// revisions of a key keep one kind.
	public function update(int $id, array $input): array
	{
		$this->requirePermission('edit');
		return $this->transaction(function() use ($id, $input) {
			$row = $this->locked($id);
			if($this->used($row, false)) throw new DomainException('ITEMS_CONDITION_USED');
			$kind = (string)($input['kind'] ?? $row['kind']);
			$values = $this->values($kind, $input);
			$key = $this->key($input + ['conditionkey' => $row['conditionkey']], $values['title']);
			if(($key !== $row['conditionkey'] || $kind !== $row['kind']) && (int)$this->db->fetchOne('SELECT COUNT(*) FROM itematrcondition WHERE clientid = ? AND conditionkey = ?', [$this->clientId(), $row['conditionkey']]) > 1) {
				throw new DomainException($key !== $row['conditionkey'] ? 'ITEMS_CONDITION_KEY_FIXED' : 'ITEMS_CONDITION_KIND_FIXED');
			}
			$this->labelFree($kind, $values, (int)$row['id']);
			$this->write(fn() => $this->db->update('itematrcondition', ['conditionkey' => $key, 'kind' => $kind] + $values, ['id = ?' => $id, 'clientid = ?' => $this->clientId()]));
			return $this->get($id);
		});
	}

	// A new revision of the latest revision of a key, of the same kind; the values keep the old one until switched.
	public function revise(int $id, array $input): array
	{
		$this->requirePermission('edit');
		return $this->transaction(function() use ($id, $input) {
			$row = $this->locked($id);
			$latest = (int)$this->db->fetchOne('SELECT MAX(revision) FROM itematrcondition WHERE clientid = ? AND conditionkey = ? FOR UPDATE', [$this->clientId(), $row['conditionkey']]);
			if((int)$row['revision'] !== $latest) throw new DomainException('ITEMS_CONDITION_NOT_LATEST');
			$values = $this->values($row['kind'], $input);
			$this->labelFree($row['kind'], $values, null);
			return $this->insert(['conditionkey' => $row['conditionkey'], 'revision' => $latest + 1, 'supersedesid' => (int)$row['id'], 'kind' => $row['kind']] + $values);
		});
	}

	// Marks a revision public or internal (PIM-132 E-5): only a public one shows its title and basis on site pages, beside
	// values the visibility check releases. Each revision is marked on its own, so a revised wording is never public by
	// itself.
	public function publish(int $id, bool $public): array
	{
		$this->requirePermission('edit');
		return $this->transaction(function() use ($id, $public) {
			$this->locked($id);
			$this->db->update('itematrcondition', ['published' => (int)$public], ['id = ?' => $id, 'clientid = ?' => $this->clientId()]);
			return $this->get($id);
		});
	}

	// Removes a condition no active value and no other condition refers to.
	public function remove(int $id): void
	{
		$this->requirePermission('edit');
		$this->transaction(function() use ($id) {
			$row = $this->locked($id);
			if($this->used($row, true)) throw new DomainException('ITEMS_CONDITION_USED');
			$this->db->update('itematrcondition', ['deleted' => 1], ['id = ?' => $id, 'clientid = ?' => $this->clientId()]);
			return [];
		});
	}

	// The active values a switch from one revision to a later revision of the same key would move, at most SHOWN of
	// them by item, with their total.
	public function switchPreview(int $fromId, int $toId): array
	{
		$this->requirePermission('edit');
		[$from, $to] = $this->switchPair($fromId, $toId, false);
		$count = (int)$this->db->fetchOne('SELECT COUNT(*) FROM itematr WHERE clientid = ? AND conditionid = ? AND deleted = 0', [$this->clientId(), $fromId]);
		$items = $this->db->fetchAll('SELECT i.id, i.sku, i.title, COUNT(*) AS attributes FROM itematr a JOIN item i ON i.id = a.parentid AND i.clientid = a.clientid AND i.deleted = 0 '
			. 'WHERE a.clientid = ? AND a.conditionid = ? AND a.deleted = 0 GROUP BY i.id, i.sku, i.title ORDER BY i.sku, i.id LIMIT ' . self::SHOWN, [$this->clientId(), $fromId]);
		return ['from' => $from, 'to' => $to, 'count' => $count, 'limit' => self::LIMIT, 'items' => array_map(static fn(array $item): array => ['id' => (int)$item['id'], 'sku' => (string)$item['sku'], 'title' => (string)$item['title'], 'attributes' => (int)$item['attributes']], $items)];
	}

	// Moves the active values of one revision to a later revision of the same key; $expected is the count the preview
	// showed, so a change in between is refused instead of moving values nobody saw.
	public function switchValues(int $fromId, int $toId, int $expected): int
	{
		$this->requirePermission('edit');
		return $this->transaction(function() use ($fromId, $toId, $expected) {
			$this->switchPair($fromId, $toId, true);
			$ids = $this->db->fetchCol('SELECT id FROM itematr WHERE clientid = ? AND conditionid = ? AND deleted = 0 FOR UPDATE', [$this->clientId(), $fromId]);
			if(count($ids) !== $expected) throw new DomainException('ITEMS_CONDITION_SWITCH_CHANGED');
			if(count($ids) > self::LIMIT) throw new DomainException('ITEMS_CONDITION_SWITCH_TOO_MANY');
			if($ids) $this->db->update('itematr', ['conditionid' => $toId, 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $this->userId()], [$this->db->quoteInto('id IN (?)', array_map('intval', $ids)), 'clientid = ?' => $this->clientId()]);
			return [count($ids)];
		})[0];
	}

	// A condition of the tenant that is not removed, for a write path that is about to refer to it; the caller is in a
	// transaction, the shared lock keeps the revision from changing until it commits. Unknown, foreign and removed ids are
	// refused, never created.
	public function check(int $id): array
	{
		$row = $id > 0 ? $this->db->fetchRow('SELECT ' . self::COLUMNS . ' FROM itematrcondition WHERE id = ? AND clientid = ? AND deleted = 0 LOCK IN SHARE MODE', [$id, $this->clientId()]) : null;
		if(!$row) throw new DomainException('ITEMS_CONDITION_NOT_FOUND');
		return $row;
	}

	// The newest revision of each condition key of the tenant (PIM-132 E-6), as template lines name conditions by key: the
	// newest one not removed, else the newest removed one with active false, so a line keeps its label and shows that its
	// condition is gone. $keys null: every key. No permission check: callers are checked template and item paths.
	public function latest(?array $keys = null): array
	{
		if($keys === []) return [];
		$rows = $this->db->fetchAll('SELECT ' . self::COLUMNS . ' FROM itematrcondition WHERE clientid = ?' . ($keys === null ? '' : ' AND ' . $this->db->quoteInto('conditionkey IN (?)', array_values($keys)))
			. ' ORDER BY conditionkey, deleted DESC, revision', [$this->clientId()]);
		$latest = [];
		foreach($rows as $row) $latest[$row['conditionkey']] = $row;
		$labels = $this->labels(array_values($latest));
		return array_map(static fn(array $row): array => ['id' => (int)$row['id'], 'key' => $row['conditionkey'], 'kind' => $row['kind'], 'title' => (string)$row['title'], 'basis' => $row['basis'],
			'label' => $labels[(int)$row['id']] ?? '', 'active' => !(int)$row['deleted']], $latest);
	}

	public function get(int $id): array
	{
		$this->requirePermission('view');
		$row = $this->db->fetchRow('SELECT ' . self::COLUMNS . ' FROM itematrcondition WHERE id = ? AND clientid = ? AND deleted = 0', [$id, $this->clientId()]);
		if(!$row) throw new DomainException('ITEMS_CONDITION_NOT_FOUND');
		$kindRows = $this->db->fetchAll('SELECT ' . self::COLUMNS . ' FROM itematrcondition WHERE clientid = ? AND kind = ? AND deleted = 0', [$this->clientId(), $row['kind']]);
		return $this->describe($row, $this->labels([$row])) + ['samePoint' => $this->samePoints($kindRows)[(int)$row['id']] ?? []];
	}

	// The conditions of the given ids of the tenant, id => description; removed ones too, as old values may name them.
	public function byIds(array $ids): array
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
		if(!$ids) return [];
		$rows = $this->db->fetchAll('SELECT ' . self::COLUMNS . ' FROM itematrcondition WHERE clientid = ? AND ' . $this->db->quoteInto('id IN (?)', $ids), [$this->clientId()]);
		$labels = $this->labels($rows);
		$result = [];
		foreach($rows as $row) $result[(int)$row['id']] = $this->describe($row, $labels);
		return $result;
	}

	// The public part of the conditions of the given ids for a site page: kind, title and basis of conditions of the site's
	// owner that are marked public and not removed, and the opaque point of the measurement conditions, id => values. The owner comes from
	// the site context, never from the caller; key, revision and parameters stay internal. A site compares values under
	// one wording only where all its conditions have the same point. The caller shows only values the visibility check
	// releases.
	// Static, as a site page has no signed-in user to build the service with (like AttributeFacets::definitions()).
	public static function published(array $ids): array
	{
		if(!Zend_Registry::isRegistered('SiteContext')) throw new RuntimeException('Site context missing');
		return self::released((int)Zend_Registry::get('SiteContext')->getClientId(), $ids);
	}

	// published() for the tenant $clientId of attribute rows the caller read through a reader scoped to that tenant, such
	// as a customer document (Items_Service_DocumentAttributes); the condition has to be of the same tenant as the value.
	// One query; the release is decided only by Items_Service_AttributeVisibility::conditionPublic(), over the named
	// conditions as in publicConditions().
	public static function released(int $clientId, array $ids): array
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
		if(!$ids || $clientId <= 0) return [];
		$db = Zend_Db_Table::getDefaultAdapter();
		$named = '(SELECT id AS conditionid, clientid, kind, title, basis, parameters_json FROM itematrcondition WHERE clientid = ? AND ' . $db->quoteInto('id IN (?)', $ids) . ')';
		$rows = $db->fetchAll('SELECT dw_named.conditionid AS id, dw_named.kind, dw_named.title, dw_named.basis, dw_named.parameters_json FROM ' . $named . ' dw_named WHERE '
			. Items_Service_AttributeVisibility::conditionPublic('dw_named'), [$clientId]);
		$result = [];
		foreach($rows as $row) $result[(int)$row['id']] = ['kind' => $row['kind'], 'title' => (string)$row['title'], 'basis' => $row['basis'], 'point' => self::point($row)];
		return $result;
	}

	// The one text a public page shows for a condition published() returned: its title and, in brackets, its basis. Kind,
	// key, revision, parameters and point never appear; the caller escapes it.
	public static function publicText(array $published): string
	{
		$title = trim((string)($published['title'] ?? ''));
		$basis = trim((string)($published['basis'] ?? ''));
		return $basis === '' ? $title : $title . ' (' . $basis . ')';
	}

	// The measurement conditions of a condition as an opaque value: SHA-256 of its kind and its parameters with sorted keys,
	// equal exactly for equal kind and parameters, whatever key, revision or wording.
	public static function point(array $row): string
	{
		$canonical = static function($value) use (&$canonical) {
			if(!is_array($value)) return (string)$value;
			ksort($value, SORT_STRING);
			return array_map($canonical, $value);
		};
		$parameters = json_decode((string)$row['parameters_json'], true);
		return hash('sha256', json_encode([(string)$row['kind'], $canonical(is_array($parameters) ? $parameters : [])], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
	}

	// One wording names one point: a condition of the tenant that is not removed, of the same kind, title and basis but other
	// parameters, refuses the write, so a site never compares values of different measurement conditions under one label.
	// The lock on the kind keeps a concurrent write from adding such a wording until the transaction ends.
	private function labelFree(string $kind, array $values, ?int $ownId): void
	{
		$point = self::point(['kind' => $kind] + $values);
		$rows = $this->db->fetchAll('SELECT id, kind, title, basis, parameters_json FROM itematrcondition WHERE clientid = ? AND kind = ? AND deleted = 0 FOR UPDATE', [$this->clientId(), $kind]);
		foreach($rows as $row) {
			if((int)$row['id'] === $ownId || self::point($row) === $point) continue;
			if(mb_strtolower((string)$row['title'], 'UTF-8') === mb_strtolower($values['title'], 'UTF-8') && mb_strtolower((string)$row['basis'], 'UTF-8') === mb_strtolower((string)$values['basis'], 'UTF-8')) throw new DomainException('ITEMS_CONDITION_LABEL_TAKEN');
		}
	}

	// For each row the references of conditions of other keys with the same point (PD-02 L3): a hint, as the same
	// measurement conditions under two keys are compared as two, never a refusal. id => [key@revision, ...].
	private function samePoints(array $rows): array
	{
		$byPoint = [];
		foreach($rows as $row) if(!(int)$row['deleted']) $byPoint[self::point($row)][] = $row;
		$result = [];
		foreach($rows as $row) {
			$others = array_filter($byPoint[self::point($row)] ?? [], static fn(array $other): bool => $other['conditionkey'] !== $row['conditionkey']);
			$result[(int)$row['id']] = array_values(array_unique(array_map(static fn(array $other): string => $other['conditionkey'] . '@' . (int)$other['revision'], $others)));
		}
		return $result;
	}

	private function switchPair(int $fromId, int $toId, bool $lock): array
	{
		$suffix = $lock ? ' FOR UPDATE' : '';
		$from = $this->db->fetchRow('SELECT ' . self::COLUMNS . ' FROM itematrcondition WHERE id = ? AND clientid = ?' . $suffix, [$fromId, $this->clientId()]);
		$to = $this->db->fetchRow('SELECT ' . self::COLUMNS . ' FROM itematrcondition WHERE id = ? AND clientid = ? AND deleted = 0' . $suffix, [$toId, $this->clientId()]);
		if(!$from || !$to) throw new DomainException('ITEMS_CONDITION_NOT_FOUND');
		if($from['conditionkey'] !== $to['conditionkey'] || (int)$to['revision'] <= (int)$from['revision']) throw new DomainException('ITEMS_CONDITION_SWITCH_INVALID');
		$labels = $this->labels([$from, $to]);
		return [$this->describe($from, $labels), $this->describe($to, $labels)];
	}

	// Title, basis and parameters of a kind, checked; a reference to another condition must be one of the tenant of a
	// kind the parameter accepts, which itself refers to nothing, so references never form a cycle.
	private function values(string $kind, array $input): array
	{
		$title = $this->line($input['title'] ?? '', true);
		$basis = $this->line($input['basis'] ?? '', false);
		$parameters = $input['parameters'] ?? [];
		if(!is_array($parameters)) throw new DomainException('ITEMS_CONDITION_INVALID_PARAMETER');
		$parameters = Items_Service_AttributeConditionKinds::normalize($kind, $parameters);
		foreach(Items_Service_AttributeConditionKinds::references($kind, $parameters) as $name => $id) {
			$target = $this->check($id);
			if(!in_array($target['kind'], Items_Service_AttributeConditionKinds::referenceKinds($kind, $name), true)) throw new DomainException('ITEMS_CONDITION_INVALID_REFERENCE');
		}
		return ['title' => $title, 'basis' => $basis, 'parameters_json' => json_encode((object)$parameters, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
	}

	private function key(array $input, string $title): string
	{
		$key = trim((string)($input['conditionkey'] ?? ''));
		if($key === '') $key = (string)Items_Service_AttributeIdentity::keyFromTitle($title);
		if(!preg_match(Items_Service_AttributeIdentity::KEY, $key)) throw new DomainException('ITEMS_CONDITION_INVALID_KEY');
		return $key;
	}

	private function line($value, bool $required): ?string
	{
		if(!is_string($value)) throw new DomainException('MESSAGES_INVALID_REQUEST');
		$value = trim($value);
		if($value === '') {
			if($required) throw new DomainException('ITEMS_CONDITION_TITLE_REQUIRED');
			return null;
		}
		if(!mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > 255 || preg_match('/[\x00-\x1F\x7F]/u', $value)) throw new DomainException('ITEMS_CONDITION_INVALID_TEXT');
		return $value;
	}

	private function insert(array $data): array
	{
		$id = $this->write(function() use ($data) {
			$this->db->insert('itematrcondition', $data + ['clientid' => $this->clientId(), 'created' => date('Y-m-d H:i:s'), 'createdby' => $this->userId(), 'deleted' => 0]);
			return (int)$this->db->lastInsertId();
		});
		return $this->get($id);
	}

	private function write(callable $work)
	{
		try {
			return $work();
		} catch(Zend_Db_Exception $error) {
			for($cause = $error; $cause; $cause = $cause->getPrevious()) if(str_contains($cause->getMessage(), 'client_condition_revision')) throw new DomainException('ITEMS_CONDITION_KEY_TAKEN');
			throw $error;
		}
	}

	private function locked(int $id): array
	{
		$row = $this->db->fetchRow('SELECT ' . self::COLUMNS . ' FROM itematrcondition WHERE id = ? AND clientid = ? AND deleted = 0 FOR UPDATE', [$id, $this->clientId()]);
		if(!$row) throw new DomainException('ITEMS_CONDITION_NOT_FOUND');
		return $row;
	}

	// Whether a value or another condition refers to a revision: any value, removed ones included, keeps its meaning
	// fixed; only active values and conditions keep it from being removed. Locking reads see the latest committed state.
	private function used(array $row, bool $activeOnly): bool
	{
		$active = $activeOnly ? ' AND deleted = 0' : '';
		if($this->db->fetchOne('SELECT id FROM itematr WHERE clientid = ? AND conditionid = ?' . $active . ' LIMIT 1 LOCK IN SHARE MODE', [$this->clientId(), (int)$row['id']])) return true;
		return (bool)$this->db->fetchOne("SELECT id FROM itematrcondition WHERE clientid = ? AND kind IN ('sound_power', 'sound_pressure') AND JSON_UNQUOTE(JSON_EXTRACT(parameters_json, '$.point')) = ?" . $active . ' LIMIT 1 LOCK IN SHARE MODE',
			[$this->clientId(), (string)$row['id']]);
	}

	// Technical notation of every row, with referenced points resolved within the tenant.
	private function labels(array $rows): array
	{
		$decoded = [];
		$points = [];
		foreach($rows as $row) {
			$decoded[(int)$row['id']] = $this->parameters($row);
			foreach(Items_Service_AttributeConditionKinds::references($row['kind'], $decoded[(int)$row['id']]) as $id) $points[$id] = $id;
		}
		$pointLabels = [];
		if($points) {
			foreach($this->db->fetchAll('SELECT ' . self::COLUMNS . ' FROM itematrcondition WHERE clientid = ? AND ' . $this->db->quoteInto('id IN (?)', array_values($points)), [$this->clientId()]) as $point) {
				$pointLabels[(int)$point['id']] = Items_Service_AttributeConditionKinds::label($point['kind'], $this->parameters($point));
			}
		}
		$labels = [];
		foreach($rows as $row) $labels[(int)$row['id']] = Items_Service_AttributeConditionKinds::label($row['kind'], $decoded[(int)$row['id']], $pointLabels);
		return $labels;
	}

	private function parameters(array $row): array
	{
		$parameters = json_decode((string)$row['parameters_json'], true);
		return is_array($parameters) ? $parameters : [];
	}

	private function describe(array $row, array $labels): array
	{
		return ['id' => (int)$row['id'], 'conditionkey' => $row['conditionkey'], 'revision' => (int)$row['revision'], 'supersedesid' => $row['supersedesid'] === null ? null : (int)$row['supersedesid'],
			'kind' => $row['kind'], 'kindTitle' => $this->text(Items_Service_AttributeConditionKinds::known($row['kind']) ? 'ITEMS_CONDITION_KIND_' . strtoupper($row['kind']) : 'ITEMS_CONDITION_KIND_UNKNOWN'), 'title' => (string)$row['title'], 'basis' => $row['basis'],
			'parameters' => $this->parameters($row), 'label' => $labels[(int)$row['id']] ?? '', 'reference' => $row['conditionkey'] . '@' . (int)$row['revision'], 'deleted' => (bool)$row['deleted'],
			'published' => (bool)$row['published']];
	}

	private function choice(string $choice): string
	{
		$key = 'ITEMS_CONDITION_CHOICE_' . strtoupper((string)preg_replace('/[^A-Za-z0-9]+/', '_', $choice));
		$text = $this->text($key);
		return $text === $key ? $choice : $text;
	}

	private function transaction(callable $work): array
	{
		$this->db->beginTransaction();
		try {
			$result = $work();
			$this->db->commit();
			return $result;
		} catch(Throwable $error) {
			$this->db->rollBack();
			throw $error;
		}
	}

	private function text(string $key, array $values = []): string
	{
		return $this->translate ? $this->translate->t($key, $values) : $key;
	}

	private function clientId(): int
	{
		return (int)$this->itemDb->getClientId();
	}

	private function userId(): int
	{
		return (int)(((array)Zend_Registry::get('User'))['id'] ?? 0);
	}

	private function requirePermission(string $action): void
	{
		if(!(new DEEC_Permission((array)Zend_Registry::get('User')))->hasActionPermission('items', 'item', $action)) throw new DomainException('MESSAGES_ACCESS_DENIED');
	}
}
