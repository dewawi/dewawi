<?php

class Admin_InfoController extends DEEC_Controller_AdminAction
{
	public function indexAction()
	{
		if($this->getRequest()->isPost()) $this->_helper->getHelper('layout')->disableLayout();

		$toolbar = new Admin_Form_Toolbar();

		// The PHP version, configuration and extensions; never the environment, server and request variables with their secrets.
		ob_start();
		phpinfo(INFO_GENERAL | INFO_CONFIGURATION | INFO_MODULES);
		$phpinfo = ob_get_contents();
		ob_end_clean();
		$phpinfo = preg_replace('%^.*<body>(.*)</body>.*$%ms', '$1', $phpinfo);
		// The Apache module also lists its environment and the request headers (cookies) among the extensions.
		$phpinfo = preg_replace('%<h2>(?:Apache Environment|HTTP Headers Information)</h2>\s*<table>.*?</table>%s', '', $phpinfo);

		$this->view->phpinfo = $phpinfo;
		$this->view->toolbar = $toolbar;
		$this->view->messages = $this->_flashMessenger->getMessages();
	}
}
