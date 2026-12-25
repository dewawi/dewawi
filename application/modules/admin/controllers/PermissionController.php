<?php

class Admin_PermissionController extends DEEC_Controller_AdminAction
{
	protected function beforeEditSave(array $values, array $row): array
	{
		$post = (array)$this->getRequest()->getPost();

		if (count($post) !== 1) {
			throw new InvalidArgumentException(
				'Invalid permission request'
			);
		}

		$field = (string)array_key_first($post);
		$enabled = !empty($post[$field]);

		$parts = explode('__', $field, 3);

		if (count($parts) !== 3) {
			throw new InvalidArgumentException(
				'Invalid permission field'
			);
		}

		[$module, $controller, $permission] = $parts;

		$purchase = $module === 'items' && $controller === 'purchaseprice';

		if (
			!in_array($module, $this->getPermissionModules(), true)
			|| !$this->isValidPermissionController($controller)
			|| !in_array(
				$permission,
				$purchase ? ['edit', 'view'] : ['add', 'edit', 'view', 'delete'],
				true
			)
		) {
			throw new InvalidArgumentException(
				'Invalid permission request'
			);
		}

		$modulePermissions = json_decode(
			(string)($row[$module] ?? ''),
			true
		);

		if (!is_array($modulePermissions)) {
			$modulePermissions = [];
		}

		// Purchase prices follow the item rights until they are set here for the first time; from then on they are kept,
		// also as an empty list, which grants nothing (DEEC_Permission::purchasePrices()).
		$controllerPermissions = $purchase && !array_key_exists($controller, $modulePermissions)
			? array_values(array_intersect(['view', 'edit'], (array)($modulePermissions['item'] ?? [])))
			: $modulePermissions[$controller] ?? [];

		if (!is_array($controllerPermissions)) {
			$controllerPermissions = [];
		}

		if ($enabled) {
			$controllerPermissions[] = $permission;
			$controllerPermissions = array_values(
				array_unique($controllerPermissions)
			);
		} else {
			$controllerPermissions = array_values(
				array_diff(
					$controllerPermissions,
					[$permission]
				)
			);
		}

		if ($controllerPermissions || $purchase) {
			$modulePermissions[$controller] =
				$controllerPermissions;
		} else {
			unset($modulePermissions[$controller]);
		}

		return [
			$module => json_encode($modulePermissions),
		];
	}

	protected function isValidPermissionController(string $controller): bool
	{
		return $controller !== ''
			&& preg_match(
				'/^[a-z][a-z0-9_-]*$/',
				$controller
			) === 1;
	}

	protected function getPermissionModules(): array
	{
		return [
			'default',
			'calendar',
			'contacts',
			'items',
			'mail',
			'processes',
			'purchases',
			'sales',
			'statistics',
		];
	}
}
