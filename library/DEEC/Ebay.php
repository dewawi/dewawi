<?php

class DEEC_eBay {

	protected $basePath;

	protected $connection;

	public function __construct($basePath, $host, $username, $password, $dbname) {
		$this->basePath = $basePath;
		$this->connection = mysqli_connect($host, $username, $password, $dbname);
		// Item data is UTF-8, whatever the database server's default character set is.
		mysqli_set_charset($this->connection, 'utf8mb4');
	}

	// The caller passes an account row that is already authorized for the current tenant.
	public function listItems(array $account, int $itemClientId) {
		$userid = $account['userid'];
		require_once($this->basePath.'/library/eBay/ebay.php');
		$eBay = new eBay((int)$account['clientid']);
		$eBay->log('eBay cronjob gestartet');
		$productIndex = $eBay->getProductIndex();
		$productLines = $eBay->getProductLines($this->connection, $account, $itemClientId);

		require_once(BASE_PATH.'/library/DEEC/Directory.php');
		$Directory = new DEEC_Directory();
		$fileUrl = $Directory->getShortUrl($account['clientid']);
		$filePath = $this->basePath.'/files/ebay/'.$fileUrl;
		$productFileCsv = 'product-'.$userid.'.csv';
		$productFileZip = 'product-'.$userid.'.zip';

		//Get product data
		if(count($productLines)) {
			$eBay->log('Prepare '.count($productLines).' items for upload to account '.$userid);
			//Save data to product.csv
			array_unshift($productLines, $productIndex);
			$productFile = fopen($filePath.'/'.$productFileCsv, 'w');
			foreach($productLines as $fields) {
				// Every line has as many fields as the header, also when its last columns are empty.
				fputcsv($productFile, array_pad($fields, count($productIndex), ''), ',', '"', ''); // RFC 4180: quotes doubled, backslash not special
			}
			fclose($productFile);
			$eBay->log('CSV file created: '.$productFileCsv);

			//Create product zip archive
			$zip = new ZipArchive;
			$status = $zip->open($filePath.'/'.$productFileZip, ZipArchive::CREATE);
			if($status === TRUE) {
				$zip->addFile($filePath.'/'.$productFileCsv, $productFileCsv);
				$zip->close();
				$eBay->log('Zip file created: '.$productFileZip);
			} else {
				$eBay->log('Culdn\'t create zip file: '.$productFileZip);
			}
		}
	}

	/**
	 * Uploads the account's export archive through DEEC_Ebay_Sftp (confirmed server key, encrypted password).
	 * @throws DomainException with the message key of the reason it did not happen
	 */
	public function uploadFile(array $account): void {
		require_once($this->basePath.'/library/eBay/ebay.php');
		$eBay = new eBay((int)$account['clientid']);
		require_once(BASE_PATH.'/library/DEEC/Directory.php');
		$Directory = new DEEC_Directory();
		$productFileZip = 'product-'.$account['userid'].'.zip';
		$filePath = $this->basePath.'/files/ebay/'.$Directory->getShortUrl($account['clientid']);
		try {
			if(!is_file($filePath.'/'.$productFileZip)) throw new DomainException('EBAY_UPLOAD_FILE_MISSING');
			DEEC_Ebay_Sftp::upload($account, $filePath.'/'.$productFileZip, '/store/product/'.$productFileZip);
		} catch(DomainException $exception) {
			$eBay->log('Upload for account '.(int)$account['id'].' not done: '.$exception->getMessage());
			throw $exception;
		}
		$eBay->log('Upload for account '.(int)$account['id'].' successful: '.$productFileZip);
	}
}
