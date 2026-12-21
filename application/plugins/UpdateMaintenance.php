<?php

class Application_Plugin_UpdateMaintenance extends Zend_Controller_Plugin_Abstract
{
    public function preDispatch(Zend_Controller_Request_Abstract $request)
    {
        if (!DEEC_UpdateMaintenance::dispatchAllowed($request)) DEEC_UpdateMaintenance::refuse(new RuntimeException('maintenance'));
    }
}
