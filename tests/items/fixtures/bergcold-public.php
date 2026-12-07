<?php

function bergcoldPublicManifest(stdClass $catalog, int $siteId, array $machines): stdClass
{
	return (object)['format' => 'dewawi-bergcold-publication', 'format_version' => 1, 'publication_key' => 'fixture:public', 'revision' => 1, 'ownerid' => $catalog->ownerid, 'siteid' => $siteId, 'status' => 'published', 'usage' => 'preliminary_compressor_estimate',
		'valid_from' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600), 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400),
		'catalog' => (object)['catalog_key' => $catalog->catalog_key, 'revision' => $catalog->revision, 'sha256' => hash('sha256', Items_Service_TechnicalJson::encode((new Items_Service_Bergcold())->catalog($catalog)))],
		'rights' => (object)['reference' => 'SYNTHETIC PUBLICATION RIGHTS ONLY', 'verified_by' => 'Synthetic data reviewer', 'verified_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200), 'source_sha256s' => [$catalog->source->sha256]],
		'input_ranges' => (object)['water_outlet_degC' => (object)['min' => '-10', 'max' => '30'], 'ambient_degC' => (object)['min' => '10', 'max' => '50'], 'required_cooling_kW' => (object)['min' => '0.1', 'max' => '1000']], 'machines' => $machines];
}
