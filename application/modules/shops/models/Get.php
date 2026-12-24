<?php

class Shops_Model_Get
{
	protected $db;

	public function __construct()
	{
		// Initialize your database adapter
		$this->db = Zend_Db_Table::getDefaultAdapter();
	}

	public function getImages($parentid, $module, $controller)
	{
		// Fetch images from the database associated with the given item ID
		$select = $this->db->select()
						   ->from('images')
						   ->where('parentid = ?', $parentid)
						   ->where('module = ?', $module)
						   ->where('controller = ?', $controller)
						   ->where('deleted = ?', 0);

		$stmt = $this->db->query($select);
		$imagesData = $stmt->fetchAll();

		$images = [];
		foreach ($imagesData as $imageData) {
			$image = new stdClass();
			$image->url = $imageData['url'];
			$image->title = $imageData['title'];
			$images[] = $image;
		}

		return $images;
	}

	public function orders($params, $options)
	{
		(new Shops_Service_OrderWorkflow())->requirePermission('view');
		$query = new DEEC_List_Query();
		return $query->fetch($params, $options, Shops_Model_Entity_Order::listConfig());
	}
}
