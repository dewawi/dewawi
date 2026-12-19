<?php

/**
 * The operator of the installation (updates, storage, tenants, global modules, server information): an active
 * administrator whose account is marked as operator (`user.operator`, migration 1.2.0/036). Administrators without the
 * mark administer their tenant only. Before that migration created the column, and while it fills it (NULL), every
 * administrator stays an operator, so no step of an update can lock the operators out.
 */
class DEEC_SystemOperator
{
    public static function allowed(): bool
    {
        $auth = Zend_Auth::getInstance();
        if (!$auth->hasIdentity() || !Zend_Registry::isRegistered('User')) return false;
        $user = Zend_Registry::get('User');
        $identity = $auth->getIdentity();
        if (!is_array($user) || !is_object($identity) || !self::account($user)) return false;
        $id = filter_var($user['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $id !== false && (string)$id === (string)($identity->id ?? '');
    }

    /**
     * Whether an account is an active operator. $stored: a row read from the user table, where a missing column means the
     * migration has not run (NULL). Copied user arrays (the registry) must carry the key; without it the answer is no.
     */
    public static function account(array $row, bool $stored = false): bool
    {
        return self::marked($row, $stored) && in_array($row['activated'] ?? null, [1, '1', true], true) && in_array($row['deleted'] ?? null, [0, '0', false], true);
    }

    // Whether an account holds the operator role, active or not: an administrator whose operator mark is not 0.
    public static function marked(array $row, bool $stored = false): bool
    {
        if ($stored) $row += ['operator' => null];
        return array_key_exists('operator', $row) && in_array($row['operator'], [null, 1, '1', true], true) && in_array($row['admin'] ?? null, [1, '1', true], true);
    }

    /**
     * Whether a stored account administers a tenant (its client row): the operator every tenant, other active administrators
     * their own tenant and its children (as listed by Application_Model_DbTable_Client::getAdministeredClients()), not a
     * parent selected for its shared data, where an administrator has the permissions of any user.
     */
    public static function administers(array $account, array $client): bool
    {
        if (!in_array($account['admin'] ?? null, [1, '1', true], true) || !in_array($account['activated'] ?? null, [1, '1', true], true)
            || !in_array($account['deleted'] ?? null, [0, '0', false], true) || !isset($client['id']) || !empty($client['deleted'])) return false;
        return self::account($account, true) || in_array((int)$account['clientid'], [(int)$client['id'], (int)($client['parentid'] ?? 0)], true);
    }

    // Active operator accounts of the installation, read now (the column may not exist yet); $lock: locking read in a transaction.
    public static function count(Zend_Db_Adapter_Abstract $db, bool $lock = false): int
    {
        $rows = $db->fetchAll('SELECT * FROM user WHERE admin = 1 AND activated = 1 AND deleted = 0' . ($lock ? ' FOR UPDATE' : ''));
        return count(array_filter($rows, static fn(array $row): bool => self::account($row, true)));
    }
}
