<?php

/**
 * The operator of the installation (updates, storage, tenants, global modules, server information): an active
 * administrator whose account the server operator designated explicitly (`user.systemoperator`, migration 1.2.0/038,
 * docs/operators.md). Administrators without the mark administer their tenant only. No account is operator before that
 * migration created the column; until then every active administrator may still run the update (updater()), as in 1.1.9.
 */
class DEEC_SystemOperator
{
    public const COLUMN = 'systemoperator';

    // The operator signed in to this request.
    public static function allowed(): bool
    {
        return self::session(static fn(array $user): bool => self::account($user));
    }

    // The account signed in to this request may open the update page and approve updates (updater()).
    public static function updatesAllowed(): bool
    {
        return self::session(static fn(array $user): bool => self::updater($user));
    }

    // Whether an account is an active operator: a stored row or a copy (the registry); without the mark the answer is no.
    public static function account(array $row): bool
    {
        return self::marked($row) && self::active($row);
    }

    // Whether an account holds the operator role, active or not: an administrator whose mark is 1.
    public static function marked(array $row): bool
    {
        return in_array($row[self::COLUMN] ?? null, [1, '1', true], true) && in_array($row['admin'] ?? null, [1, '1', true], true);
    }

    /**
     * Whether an account may approve an update: the operator, and every active administrator while the column does not
     * exist yet (before migration 038). $stored: a row read with SELECT * from the user table, where the column is missing;
     * copied user arrays (the registry) carry the key as NULL then, and without the key the answer is no.
     */
    public static function updater(array $row, bool $stored = false): bool
    {
        $missing = $stored ? !array_key_exists(self::COLUMN, $row) : array_key_exists(self::COLUMN, $row) && $row[self::COLUMN] === null;
        return self::account($row) || $missing && in_array($row['admin'] ?? null, [1, '1', true], true) && self::active($row);
    }

    /**
     * Whether the stored account that approved an update keeps running it: an updater, and the active administrator that
     * approved it while no operator is designated yet (after migration 038 and before the server operator designates
     * one). New approvals need updater().
     */
    public static function approver(array $row, Zend_Db_Adapter_Abstract $db): bool
    {
        return self::updater($row, true) || in_array($row['admin'] ?? null, [1, '1', true], true) && self::active($row) && self::count($db) === 0;
    }

    /**
     * Whether a stored account administers a tenant (its client row): the operator every tenant, other active administrators
     * their own tenant and its children (as listed by Application_Model_DbTable_Client::getAdministeredClients()), not a
     * parent selected for its shared data, where an administrator has the permissions of any user.
     */
    public static function administers(array $account, array $client): bool
    {
        if (!in_array($account['admin'] ?? null, [1, '1', true], true) || !self::active($account) || !isset($client['id']) || !empty($client['deleted'])) return false;
        return self::account($account) || in_array((int)$account['clientid'], [(int)$client['id'], (int)($client['parentid'] ?? 0)], true);
    }

    // Active operator accounts of the installation, read now (the column may not exist yet); $lock: locking read in a transaction.
    public static function count(Zend_Db_Adapter_Abstract $db, bool $lock = false): int
    {
        $rows = $db->fetchAll('SELECT * FROM user WHERE admin = 1 AND activated = 1 AND deleted = 0' . ($lock ? ' FOR UPDATE' : ''));
        return count(array_filter($rows, static fn(array $row): bool => self::account($row)));
    }

    private static function active(array $row): bool
    {
        return in_array($row['activated'] ?? null, [1, '1', true], true) && in_array($row['deleted'] ?? null, [0, '0', false], true);
    }

    // The current account of the authenticated identity (Bootstrap), checked by $rule.
    private static function session(callable $rule): bool
    {
        $auth = Zend_Auth::getInstance();
        if (!$auth->hasIdentity() || !Zend_Registry::isRegistered('User')) return false;
        $user = Zend_Registry::get('User');
        $identity = $auth->getIdentity();
        if (!is_array($user) || !is_object($identity) || !$rule($user)) return false;
        $id = filter_var($user['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id !== false && (string)$id === (string)($identity->id ?? '');
    }
}
