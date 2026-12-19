<?php

/**
 * Preview of a page before it is public: its draft, or the page itself while it is not published, on the website's own
 * address, through the normal templates. Only with a preview token of the administration (DEEC_Site_Preview), checked again
 * on every request; never cached or indexed. Contract: docs/cms-drafts.md, "Preview".
 */
class Shops_PreviewController extends Shops_Controller_Action
{
	public function indexAction()
	{
		$request = $this->getRequest();
		$response = $this->getResponse();
		DEEC_Site_Preview::headers($response);
		$pageId = (int)$this->_getParam('id', 0);
		$db = Zend_Db_Table::getDefaultAdapter();

		if ($request->isPost()) {
			// The administration posts the token once; from then on the cookie of this one preview path carries it.
			$token = $request->getPost('token');
			$claims = is_string($token) ? DEEC_Site_Preview::accept($db, $token, $this->_siteContext, $pageId) : null;
			if ($claims) {
				setcookie(DEEC_Site_Preview::COOKIE, $token, DEEC_Site_Preview::cookie($this->_siteContext, $pageId, $claims['expires'], $request->isSecure()));
				$this->_helper->viewRenderer->setNoRender();
				$response->setRedirect((string)parse_url($request->getRequestUri(), PHP_URL_PATH), 303);
				return;
			}
		} elseif ($request->isGet() || $request->isHead()) {
			$token = $request->getCookie(DEEC_Site_Preview::COOKIE);
			$claims = is_string($token) ? DEEC_Site_Preview::accept($db, $token, $this->_siteContext, $pageId) : null;
		} else {
			$response->setHttpResponseCode(405)->setHeader('Allow', 'GET, HEAD, POST', true);
			$claims = null;
		}

		$page = $claims ? $db->fetchRow('SELECT * FROM page WHERE id = ? AND shopid = ? AND clientid = ? AND deleted = 0', [$pageId, $claims['site'], $claims['client']]) : null;
		if (!$page) {
			$this->renderUnavailable();
			return;
		}

		// A draft preview shows the drafted fields and blocks only, never the published blocks.
		if (isset($claims['draft'])) {
			$data = json_decode((string)$db->fetchOne('SELECT data FROM pagedraft WHERE id = ? AND clientid = ?', [$claims['draft'], $claims['client']]), true);
			$page = array_replace($page, array_intersect_key(is_array($data) ? $data : [], array_flip(Admin_Service_PageDraft::FIELDS)));
			$blockDb = new Application_Model_DbTable_Pagedraftblock();
			$rows = $blockDb->fetchAll($blockDb->select()->where('draftid = ?', $claims['draft'])->where('clientid = ?', $claims['client'])
				->where('activated = ?', 1)->where('deleted = ?', 0)->order('ordering ASC')->order('id ASC'))->toArray();
			$children = [];
			foreach ($rows as $row) $children[(int)$row['parentid']][] = $row;
			$pageblocks = $children[0] ?? [];
			$this->view->pageblockChildren = $children;
			$status = 'SHOPS_PREVIEW_DRAFT';
		} else {
			$blockDb = new Application_Model_DbTable_Pageblock();
			$blockDb->setClientId($claims['client']);
			$pageblocks = $blockDb->getBlocksByPageId($pageId, true, 0);
			$status = !empty($page['activated']) ? 'SHOPS_PREVIEW_PUBLISHED' : 'SHOPS_PREVIEW_UNPUBLISHED';
		}

		$this->initSiteLayout();
		$this->view->sitePreview = ['status' => $status, 'siteActive' => !empty($this->_site['activated'])];
		if (($page['type'] ?? '') === 'home') {
			$this->assignStartPage($page, $pageblocks);
			$this->renderScript('index/index.phtml');
			return;
		}
		$this->view->page = $page;
		$this->view->pageblocks = $pageblocks;
		$this->renderScript('page/index.phtml');
	}

	// A missing, expired or foreign token shows no page, no draft and nothing of a website that is not active yet.
	private function renderUnavailable(): void
	{
		$response = $this->getResponse();
		if ($response->getHttpResponseCode() === 200) $response->setHttpResponseCode(403);
		$this->_helper->layout->disableLayout();
		if ($this->getRequest()->isHead()) {
			$this->_helper->viewRenderer->setNoRender();
			return;
		}
		$this->renderScript('preview/unavailable.phtml');
	}
}
