<?php

function bergcoldSelectionForm(stdClass $catalog): array
{
	return ['requirements' => [
		['name' => 'water', 'type' => 'number', 'label' => 'Wasseraustritt', 'required' => true, 'unit' => '°C', 'attribs' => ['step' => 'any']],
		['name' => 'ambient', 'type' => 'number', 'label' => 'Umgebung', 'required' => true, 'unit' => '°C', 'attribs' => ['step' => 'any']],
		['name' => 'load', 'type' => 'number', 'label' => 'Kältebedarf', 'required' => true, 'unit' => 'kW', 'attribs' => ['step' => 'any', 'data-min-exclusive' => '0']],
	], 'contact' => [
		['name' => 'bergcold_choice', 'type' => 'hidden'], ['name' => 'sku', 'type' => 'text', 'label' => 'Artikelwunsch'],
		['name' => 'email', 'type' => 'email', 'label' => 'E-Mail', 'required' => true], ['name' => 'privacy', 'type' => 'checkbox', 'label' => 'Datenschutz', 'required' => true],
	], '_settings' => ['selection' => ['method' => 'bergcold', 'automatic_quote' => false, 'step' => 'requirements', 'item_field' => 'bergcold_choice', 'water_field' => 'water', 'ambient_field' => 'ambient', 'capacity_field' => 'load',
		'catalog_key' => $catalog->catalog_key, 'catalog_revision' => $catalog->revision, 'catalog_sha256' => hash('sha256', Items_Service_TechnicalJson::encode((new Items_Service_Bergcold())->catalog($catalog)))]]];
}
