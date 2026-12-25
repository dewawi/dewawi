<?php

class Zend_View_Helper_Media extends Zend_View_Helper_Abstract
{
	public function Media(array $config = [])
	{
		$v = $this->view;

		$module = (string)($config['module'] ?? $v->module ?? '');
		$controller = (string)($config['controller'] ?? $v->controller ?? '');
		$type = (string)($config['type'] ?? 'image');
		$path = trim((string)($config['path'] ?? $type), '/');
		$parentId = (int)($config['parentid'] ?? $v->id ?? 0);

		$media = is_array($v->media ?? null) ? $v->media : [];
		$media = $this->filterMedia($media, $module, $controller, $type, $parentId);
		$mediaCount = count($media);

		$subfolders = is_array($v->subfolders[$path] ?? null) ? $v->subfolders[$path] : [];

		$toolbarInline = new Admin_Form_ToolbarInline();
		// A download states its kind, language, revision and validity for the shop; the languages are those of the tenant.
		$languages = $type === 'download' ? (new Application_Model_DbTable_Language())->getLanguages() : [];

		ob_start();
		?>

		<div class="media-gallery">
			<?php if ($type === 'download'): ?><p class="dw-alert dw-alert--info"><?php echo $v->escape($v->translate('MESSAGES_MEDIA_DOWNLOADS_PUBLIC')); ?></p><?php endif; ?>
			<?php if (count($media) > 0): ?>
				<div class="image-grid sortable"
					 data-sort-url="<?php echo $v->url([
						 'module' => 'default',
						 'controller' => 'media',
						 'action' => 'sort',
					 ]); ?>">
					<?php foreach ($media as $index => $file): ?>
						<?php $url = $this->mediaUrl($v, Application_Model_DbTable_Media::fileFolder($this->getMediaPath($v), $path, $file), $file); ?>

						<div class="image" data-id="<?php echo (int)($file['id'] ?? 0); ?>">
							<?php if ($type === 'image'): ?>
							<a href="<?php echo $url; ?>" target="_blank">
								<img src="<?php echo $url; ?>"
									 alt="<?php echo $v->escape($file['title'] ?? ''); ?>"
									 class="image-thumbnail" />
							</a>
							<?php endif; ?>

							<div class="image-caption">
								<?php // A download has no picture: its title opens the file. ?>
								<strong><?php if ($type === 'image'): echo $v->escape($file['title'] ?? ''); else: ?><a href="<?php echo $v->escape($url); ?>" target="_blank" rel="noopener"><?php echo $v->escape(trim((string)($file['title'] ?? '')) ?: basename((string)($file['url'] ?? ''))); ?></a><?php endif; ?></strong>
								<?php echo $v->escape($file['url'] ?? ''); ?>
							</div>

							<div class="media-edit" data-id="<?php echo (int)($file['id'] ?? 0); ?>">
								<input type="text"
									   name="title"
									   value="<?php echo $v->escape($file['title'] ?? ''); ?>"
									   placeholder="<?php echo $v->escape($v->translate('TOOLBAR_TITLE')); ?>"
									   class="media-input js-media-field" />

								<textarea name="description"
										  placeholder="<?php echo $v->escape($v->translate('MEDIA_DESCRIPTION')); ?>"
										  class="media-input js-media-field"><?php echo $v->escape($file['description'] ?? ''); ?></textarea>

								<input type="text"
									   name="target"
									   value="<?php echo $v->escape($file['target'] ?? ''); ?>"
									   placeholder="<?php echo $v->escape($v->translate('MEDIA_TARGET_URL')); ?>"
									   class="media-input js-media-field" />

								<input type="number"
									   name="ordering"
									   value="<?php echo (int)($file['ordering'] ?? 0); ?>"
									   placeholder="<?php echo $v->escape($v->translate('TOOLBAR_ORDERING')); ?>"
									   class="media-input js-media-field" />

								<?php if ($type === 'download'): ?>
									<?php echo $this->downloadFacts($v, $file, $languages); ?>
								<?php endif; ?>
							</div>

							<div class="image-actions">
								<?php echo $toolbarInline->renderElementWithAttribs('delete', [
										'data-id' => (int)$file['id'],
										'data-url' => $this->deleteUrl($v, $parentId, $file, $path),
									]); ?>

								<?php if ($index > 0): ?>
									<?php echo $toolbarInline->renderElementWithAttribs('sortup', [
											'data-id' => (int)($file['id'] ?? 0),
											'data-module' => 'default',
											'data-controller' => 'media',
										]); ?>
								<?php endif; ?>

								<?php if ($index < $mediaCount - 1): ?>
									<?php echo $toolbarInline->renderElementWithAttribs('sortdown', [
											'data-id' => (int)($file['id'] ?? 0),
											'data-module' => 'default',
											'data-controller' => 'media',
										]); ?>
								<?php endif; ?>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			<?php else: ?>
				<p><?php echo $v->translate('MEDIA_EMPTY'); ?></p>
			<?php endif; ?>
		</div>

		<form class="media-upload-form"
			action="<?php echo $v->url([
				'module' => 'default',
				'controller' => 'media',
				'action' => 'upload',
			]); ?>"
			method="post"
			enctype="multipart/form-data">

			<input type="file" name="media[]" multiple />

			<select name="subfolder">
				<option value="0"><?php echo $v->translate('MEDIA_MAIN_FOLDER'); ?></option>
				<?php foreach ($subfolders as $subfolder): ?>
					<option value="<?php echo $v->escape($subfolder); ?>">
						<?php echo $v->escape($subfolder); ?>
					</option>
				<?php endforeach; ?>
			</select>

			<input type="hidden" name="module" value="<?php echo $v->escape($module); ?>" />
			<input type="hidden" name="controller" value="<?php echo $v->escape($controller); ?>" />
			<input type="hidden" name="parentid" value="<?php echo $parentId; ?>" />
			<input type="hidden" name="type" value="<?php echo $v->escape($type); ?>" />
			<input type="hidden" name="path" value="<?php echo $v->escape($path); ?>" />
			<?php // After the upload the page returns to where it was: an administration page or the record of its module. ?>
			<?php if ((string)$v->module === 'admin'): ?><input type="hidden" name="admin" value="1" /><?php endif; ?>

			<button type="submit"><?php echo $v->translate('UPLOAD'); ?></button>
		</form>

		<?php
		return ob_get_clean();
	}

	protected function downloadFacts($v, array $file, array $languages): string
	{
		$option = fn(string $value, string $label, string $current) => '<option value="' . $v->escape($value) . '"' . ($value === $current ? ' selected' : '') . '>' . $v->escape($label) . '</option>';
		$doctype = (string)($file['doctype'] ?? '');
		$language = (string)($file['language'] ?? '');
		$html = '<label class="media-field">' . $v->escape($v->translate('MEDIA_DOCTYPE')) . '<select name="doctype" class="media-input js-media-field">' . $option('', $v->translate('MEDIA_NOT_STATED'), $doctype);
		foreach (Application_Service_Documents::DOCTYPES as $kind) $html .= $option($kind, $v->translate('DOCSTORE_KIND_' . strtoupper($kind)), $doctype);
		$html .= '</select></label><label class="media-field">' . $v->escape($v->translate('MEDIA_LANGUAGE')) . '<select name="language" class="media-input js-media-field">' . $option('', $v->translate('MEDIA_ALL_LANGUAGES'), $language);
		foreach ($languages as $code => $name) $html .= $option((string)$code, (string)$name, $language);
		$html .= '</select></label>';
		$html .= '<label class="media-field">' . $v->escape($v->translate('MEDIA_REVISION')) . '<input type="text" name="revision" maxlength="64" value="' . $v->escape($file['revision'] ?? '') . '" class="media-input js-media-field" /></label>';
		foreach (['validfrom' => 'MEDIA_VALID_FROM', 'validuntil' => 'MEDIA_VALID_UNTIL'] as $name => $label) {
			$html .= '<label class="media-field">' . $v->escape($v->translate($label)) . '<input type="date" name="' . $name . '" value="' . $v->escape($file[$name] ?? '') . '" class="media-input js-media-field" /></label>';
		}
		return $html;
	}

	protected function filterMedia(array $media, string $module, string $controller, string $type, int $parentId): array
	{
		return array_values(array_filter($media, function ($file) use ($module, $controller, $type, $parentId) {
			return ($file['module'] ?? '') === $module
				&& ($file['controller'] ?? '') === $controller
				&& (int)($file['parentid'] ?? 0) === $parentId
				&& ($file['type'] ?? '') === $type;
		}));
	}

	protected function mediaUrl($v, string $path, array $file): string
	{
		$mediaPath = $this->getMediaPath($v);

		return $v->baseUrl()
			. '/media/'
			. $mediaPath
			. '/'
			. trim($path, '/')
			. '/'
			. ltrim((string)($file['url'] ?? ''), '/');
	}

	protected function getMediaPath($v): string
	{
		$mediaPath = trim((string)($v->mediaPath ?? ''), '/');

		if ($mediaPath !== '') {
			return $mediaPath;
		}

		$clientId = (int)($v->client['id'] ?? $v->user['clientid'] ?? 0);
		$client = (string)$clientId;

		$dir1 = substr($client, 0, 1);
		$dir2 = strlen($client) > 1 ? substr($client, 1, 1) : '0';

		return $dir1 . '/' . $dir2 . '/' . $client;
	}

	protected function deleteUrl($v, int $parentId, array $file, string $path): string
	{
		return $v->url([
			'module' => 'default',
			'controller' => 'media',
			'action' => 'delete',
			'parentid' => $parentId,
			'id' => $file['id'] ?? 0,
			'path' => $path,
			'url' => $v->module . '|' . $v->controller . '|' . $v->action,
		]);
	}
}
