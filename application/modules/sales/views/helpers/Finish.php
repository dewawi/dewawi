<?php
/**
 * Class inserts necessary code for finish area
 */
class Zend_View_Helper_Finish extends Zend_View_Helper_Abstract
{
	public function finish()
	{
		$controller = $this->view->controller;
		$module = $this->view->module;
		$id = (int)$this->view->form->getValue('id');
		$revision = $module === 'sales' && $id > 0 ? (new Sales_Service_DocumentRevisionService())->relation($id, $controller, (int)Zend_Registry::get('Client')['id']) : null;
		$canFinalize = true;
		if ($revision) {
			try { (new Sales_Service_DocumentRevisionService())->context($id, $controller, 'approve'); }
			catch (RuntimeException $error) { $canFinalize = false; }
		}

		$saveUrl = $this->view->url([
			'module' => $module,
			'controller' => $controller,
			'action' => 'save',
			'id' => $id,
		]);

		$downloadUrl = $this->view->url([
			'module' => $module,
			'controller' => $controller,
			'action' => 'download',
			'id' => $id,
		]);

		$html = '';

		$html .= '<div class="dw-finish">';
		$html .= '<form id="' . $controller . '" enctype="application/x-www-form-urlencoded" action="" method="post">';
		$html .= '<div class="dw-form-layout">';

		$html .= '<div class="dw-form-row">';
		$html .= '<div class="dw-field dw-field--col-3">';
		$html .= $this->view->form->renderElement('templateid');
		$html .= '</div>';
		$html .= '<div class="dw-field dw-field--col-3">';
		$html .= $this->view->form->renderElement('language');
		$html .= '</div>';
		$html .= '</div>';

		$html .= '<div class="dw-form-row">';
		$html .= '<div class="dw-field dw-field--col-12">';
		$html .= '<div class="dw-document-validation" aria-live="polite">';
		$html .= $this->renderValidation($this->view->documentValidation ?? []);
		$html .= '</div>';
		$html .= '</div>';
		$html .= '</div>';

		$html .= '<div class="dw-form-row">';
		$html .= '<div class="dw-field dw-field--col-3">';
		$html .= $this->view->form->renderElement('pdfshowprices');
		$html .= '</div>';
		$html .= '<div class="dw-field dw-field--col-3">';
		$html .= $this->view->form->renderElement('pdfshowdiscounts');
		$html .= '</div>';
		$html .= '<div class="dw-field dw-field--col-3">';
		$html .= $this->view->form->renderElement('pdfshowoptions');
		$html .= '</div>';
		$html .= '<div class="dw-field dw-field--col-3">';
		$html .= $this->view->form->renderElement('pdfshowattributes');
		$html .= '</div>';
		$html .= '</div>';

		$html .= '<div class="dw-form-row">';
		$html .= '<div class="dw-field dw-field--col-3">';
		$html .= $this->view->form->renderElement('pdfshowcover');
		$html .= '</div>';
		$html .= '<div class="dw-field dw-field--col-3">';
		$html .= $this->view->form->renderElement('pdfshowimages');
		$html .= '</div>';
		$html .= '<div class="dw-field dw-field--col-3">';
		$html .= $this->view->form->renderElement('pdfshowpositionimages');
		$html .= '</div>';
		$html .= '</div>';

		$html .= '<div class="dw-form-row">';
		$html .= '<div class="dw-field dw-field--col-12">';
		$html .= '<div class="dw-toolbar dw-finish__actions">';
		$button = $this->view->getHelper('Button');
		$html .= $button->renderButton(['text' => $this->view->translate('DOCUMENTS_PREVIEW_PDF'), 'icon' => 'view', 'iconFormat' => 'svg'], ['type' => 'button', 'class' => 'dw-btn view', 'onclick' => 'previewPdf(this)']);
		if ($canFinalize) {
			$html .= $button->renderButton(['tag' => 'a', 'text' => $this->view->translate('DOCUMENTS_SAVE_AND_BOOK'), 'icon' => 'save', 'iconFormat' => 'svg', 'variant' => 'primary'],
				['class' => 'dw-btn save', 'data-document-finalize' => '', 'data-document-csrf' => $revision ? Sales_Service_DocumentRevisionService::token($controller, $id) : null, 'data-error-message' => $this->view->translate('DOCUMENT_VALIDATION_REQUEST_FAILED'), 'href' => $saveUrl]);
		} else $html .= '<p>' . htmlspecialchars($this->view->translate('DOCUMENT_CHANGES_ADMIN_REQUIRED')) . '</p>';
		$html .= $button->renderButton(['tag' => 'a', 'text' => $this->view->translate('DOCUMENTS_DOWNLOAD_PDF'), 'icon' => 'pdf', 'iconFormat' => 'svg'],
			['class' => 'dw-btn pdf', 'data-document-download' => '', 'href' => $downloadUrl, 'target' => '_blank', 'rel' => 'noopener']);
		$html .= '</div>';
		$html .= '</div>';
		$html .= '</div>';

		$html .= '<div class="dw-form-row">';
		$html .= '<div class="dw-field dw-field--col-12">';
		$html .= '<div id="output" class="dw-finish__preview"></div>';
		$html .= '</div>';
		$html .= '</div>';

		$html .= '</div>';
		$html .= '</form>';
		$html .= '</div>';

		return $html;
	}

	protected function renderValidation(array $validation): string
	{
		$status = $validation['status'] ?? 'success';
		$classes = ['success' => 'success', 'warning' => 'warning', 'error' => 'danger'];
		$titles = [
			'success' => 'DOCUMENT_VALIDATION_SUCCESS',
			'warning' => 'DOCUMENT_VALIDATION_WARNING',
			'error' => 'DOCUMENT_VALIDATION_ERROR',
		];
		$html = '<div class="dw-alert dw-alert--' . $classes[$status] . ' dw-document-validation__summary">';
		$html .= '<strong>' . htmlspecialchars($this->view->translate($titles[$status])) . '</strong>';
		$html .= '</div>';
		$issues = array_merge($validation['errors'] ?? [], $validation['warnings'] ?? []);
		if (!$issues) return $html;

		$html .= '<ul class="dw-document-validation__issues">';
		foreach ($issues as $issue) {
			$text = $this->view->translate($issue['message'], $issue['args'] ?? []);
			$attrs = ' href="#tab' . htmlspecialchars($issue['tab']) . '" data-document-validation-target';
			if (!empty($issue['field'])) $attrs .= ' data-field="' . htmlspecialchars($issue['field']) . '"';
			if (!empty($issue['positionId'])) $attrs .= ' data-position-id="' . (int)$issue['positionId'] . '"';
			$html .= '<li><a' . $attrs . '>' . htmlspecialchars($text) . '</a></li>';
		}
		$html .= '</ul>';
		return $html;
	}
}
