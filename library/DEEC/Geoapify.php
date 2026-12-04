<?php

class DEEC_Geoapify
{
	private const NUMBER = '\d+(?: ?\p{L})?(?: ?[-\/–] ?\d+(?: ?\p{L})?)?';
	public static function text(string $value): string { return mb_strtolower(trim(preg_replace('/[\s\p{Z}]+/u', ' ', Normalizer::normalize($value, Normalizer::FORM_C))), 'UTF-8'); }
	private static function number(string $value): ?string
	{
		if (!mb_check_encoding($value, 'UTF-8') || preg_match('/[\p{Cc}\p{Cf}]/u', str_replace(["\r", "\n", "\t"], '', $value))) return null;
		$value = self::text($value);
		return preg_match('/^'.self::NUMBER.'$/uD', $value) ? str_replace([' ', '–'], ['', '-'], $value) : null;
	}

	// Canonical query formatting; stored postal values are never changed.
	public static function street(string $value): string
	{
		$value = self::text($value);
		if (preg_match('/^(.+?)\s+('.self::NUMBER.')$/uD', $value, $parts)) return $parts[1].' '.self::number($parts[2]);
		if (preg_match('/^(\d+\p{L}?(?: ?[-\/–] ?\d+\p{L}?)?)\s+(.+)$/uD', $value, $parts)) return self::number($parts[1]).' '.$parts[2];
		return $value;
	}

	public static function validPoint(array $row): bool
	{
		foreach (['latitude' => 90, 'longitude' => 180] as $field => $limit) if (!is_numeric($row[$field] ?? null) || !is_finite((float)$row[$field]) || abs((float)$row[$field]) > $limit) return false;
		return true;
	}

	public static function validate(array $result, array $fields, string $accuracy = 'strict'): array
	{
		if (!in_array($accuracy, ['strict', 'city'], true)) throw new RuntimeException('invalid_accuracy_mode');
		if ($accuracy === 'city') return self::validateCity($result, $fields);
		if (($result['type'] ?? '') !== 'FeatureCollection' || !is_array($result['features'] ?? null)) return ['rejected' => 'api_error'];
		if (!$result['features']) return ['rejected' => 'missing_or_ambiguous'];
		$eligible = []; $rejection = 'no_suitable_building';
		foreach ($result['features'] as $feature) {
			$check = self::validateFeature($feature, $fields);
			if (isset($check['point'])) $eligible[] = $check;
			else $rejection = $check['rejected'];
		}
		if (count($eligible) === 1) return $eligible[0];
		if ($eligible) return ['rejected' => 'missing_or_ambiguous'];
		return ['rejected' => count($result['features']) === 1 ? $rejection : 'no_suitable_building'];
	}

	private static function validateFeature($feature, array $fields): array
	{
		if (!is_array($feature) || !is_array($feature['properties'] ?? null) || !is_array($feature['geometry'] ?? null) || !is_array($feature['properties']['rank'] ?? null)) return ['rejected' => 'malformed_feature'];
		$p = $feature['properties']; $rank = $p['rank']; $point = self::featurePoint($feature);
		if (isset($point['rejected'])) return $point;
		if (($p['result_type'] ?? '') !== 'building' || !in_array($rank['match_type'] ?? '', ['full_match', 'match_by_building'], true)) return ['rejected' => 'imprecise'];
		foreach (['confidence', 'confidence_city_level', 'confidence_street_level', 'confidence_building_level'] as $field) if (!is_numeric($rank[$field] ?? null) || !is_finite((float)$rank[$field]) || $rank[$field] < .95 || $rank[$field] > 1) return ['rejected' => 'low_or_missing_accuracy'];
		foreach (['country_code', 'postcode', 'city', 'street', 'housenumber'] as $field) if (!is_string($p[$field] ?? null) || !mb_check_encoding($p[$field], 'UTF-8') || preg_match('/[\p{Cc}\p{Cf}]/u', $p[$field])) return ['rejected' => 'incomplete_components'];
		if (self::text($p['country_code']) !== $fields['country']) return ['rejected' => 'country_mismatch'];
		if (str_replace(' ', '', self::text($p['postcode'])) !== str_replace(' ', '', $fields['postcode'])) return ['rejected' => 'postcode_mismatch'];
		if (self::text($p['city']) !== $fields['city']) return ['rejected' => 'city_mismatch'];
		$number = self::number($p['housenumber']); $road = self::text($p['street']);
		if ($number === null || !in_array($fields['street'], [$road.' '.$number, $number.' '.$road], true)) return ['rejected' => 'street_or_number_mismatch'];
		if (!self::validBox($feature, .1)) return ['rejected' => 'invalid_bbox'];
		return $point;
	}

	private static function featurePoint(array $feature): array
	{
		$p = $feature['properties']; $coordinates = $feature['geometry']['coordinates'] ?? null;
		if (($feature['geometry']['type'] ?? '') !== 'Point' || !is_array($coordinates) || !array_is_list($coordinates) || count($coordinates) !== 2 || !self::validPoint(['latitude' => $p['lat'] ?? null, 'longitude' => $p['lon'] ?? null]) || (float)$p['lat'] === 0.0 && (float)$p['lon'] === 0.0) return ['rejected' => 'invalid_coordinates'];
		if (!self::validPoint(['longitude' => $coordinates[0], 'latitude' => $coordinates[1]]) || (float)$coordinates[0] !== (float)$p['lon'] || (float)$coordinates[1] !== (float)$p['lat']) return ['rejected' => 'geometry_mismatch'];
		return ['point' => ['latitude' => number_format((float)$p['lat'], 9, '.', ''), 'longitude' => number_format((float)$p['lon'], 9, '.', '')]];
	}

	private static function validBox(array $feature, float $span): bool
	{
		if (!isset($feature['bbox'])) return true;
		$box = $feature['bbox']; $p = $feature['properties'];
		if (!is_array($box) || !array_is_list($box) || count($box) !== 4 || count(array_filter($box, static fn($value) => is_numeric($value) && is_finite((float)$value))) !== 4) return false;
		[$west, $south, $east, $north] = array_map('floatval', $box);
		return $west >= -180 && $east <= 180 && $south >= -90 && $north <= 90 && $east - $west <= $span && $north - $south <= $span && $west <= $p['lon'] && $east >= $p['lon'] && $south <= $p['lat'] && $north >= $p['lat'];
	}

	private static function distance(array $a, array $b): float
	{
		$lat = deg2rad((float)$a['latitude']); $other = deg2rad((float)$b['latitude']);
		$arc = sin(($other - $lat) / 2) ** 2 + cos($lat) * cos($other) * sin(deg2rad((float)$b['longitude'] - (float)$a['longitude']) / 2) ** 2;
		return 6371000 * 2 * asin(sqrt(min(1, max(0, $arc))));
	}

	private static function validateCity(array $result, array $fields): array
	{
		if (($result['type'] ?? '') !== 'FeatureCollection' || !is_array($result['features'] ?? null)) return ['rejected' => 'api_error'];
		if (!$result['features'] || count($result['features']) > 3) return ['rejected' => 'missing_or_ambiguous'];
		$candidates = []; $regions = []; $minimum = 1.0;
		foreach ($result['features'] as $feature) {
			if (!is_array($feature) || !is_array($feature['properties'] ?? null) || !is_array($feature['geometry'] ?? null) || !is_array($feature['properties']['rank'] ?? null)) return ['rejected' => 'malformed_feature'];
			$p = $feature['properties']; $rank = $p['rank']; $point = self::featurePoint($feature);
			if (isset($point['rejected'])) return $point;
			if (!self::validBox($feature, 2)) return ['rejected' => 'invalid_bbox'];
			if (!in_array($p['result_type'] ?? '', ['building', 'amenity', 'street', 'suburb', 'district', 'postcode', 'city'], true) || !in_array($rank['match_type'] ?? '', ['full_match', 'inner_part', 'match_by_building', 'match_by_street', 'match_by_postcode', 'match_by_city_or_disrict'], true)) return ['rejected' => 'unsupported_city_match'];
			$confidence = $rank['confidence_city_level'] ?? null;
			if (!is_numeric($confidence) || !is_finite((float)$confidence) || $confidence < .95 || $confidence > 1) return ['rejected' => 'low_or_missing_city_accuracy'];
			$minimum = min($minimum, (float)$confidence);
			foreach (['country_code' => 'country', 'city' => 'city', 'postcode' => 'postcode'] as $property => $field) {
				$value = $p[$property] ?? null;
				if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\p{Cc}\p{Cf}]/u', $value) || trim($value) === '') return ['rejected' => 'incomplete_city_identity'];
				$value = self::text($value); $expected = $fields[$field];
				if ($field === 'postcode') { $value = str_replace(' ', '', $value); $expected = str_replace(' ', '', $expected); }
				if ($value !== $expected) return ['rejected' => $field.'_mismatch'];
			}
			foreach (['state', 'state_code', 'county'] as $region) if (isset($p[$region])) {
				if (!is_string($p[$region]) || !mb_check_encoding($p[$region], 'UTF-8') || preg_match('/[\p{Cc}\p{Cf}]/u', $p[$region])) return ['rejected' => 'invalid_region'];
				$value = self::text($p[$region]);
				if ($value !== '') { if (isset($regions[$region]) && $regions[$region] !== $value) return ['rejected' => 'region_conflict']; $regions[$region] = $value; }
			}
			$candidates[] = ['point' => $point['point'], 'city_result' => $p['result_type'] === 'city'];
		}
		$maximum = 0.0;
		foreach ($candidates as $i => &$candidate) {
			$candidate['distance_sum'] = 0.0;
			foreach ($candidates as $j => $other) if ($j !== $i) {
				$distance = self::distance($candidate['point'], $other['point']);
				if ($distance > 10000) return ['rejected' => 'geographic_conflict'];
				$maximum = max($maximum, $distance); $candidate['distance_sum'] += $distance;
			}
		}
		unset($candidate);
		$exact = self::validate($result, $fields);
		if (isset($exact['point'])) return $exact + ['accuracy' => 'building', 'decision' => 'exact_building'];
		// Prefer a city result, then the medoid; coordinate ties are independent of result order.
		usort($candidates, static fn($a, $b) => ($b['city_result'] <=> $a['city_result']) ?: ($a['distance_sum'] <=> $b['distance_sum']) ?: ($a['point'] <=> $b['point']));
		return ['point' => $candidates[0]['point'], 'accuracy' => 'city', 'decision' => 'city_postcode_consensus', 'evidence' => ['candidates' => count($candidates), 'minimum_city_confidence' => number_format($minimum, 4, '.', ''), 'maximum_distance_m' => (int)ceil($maximum)]];
	}


	public static function fields(array $row): ?array
	{
		$fields = [];
		foreach (['street', 'postcode', 'city', 'country'] as $field) {
			$value = (string)($row[$field] ?? '');
			if (!mb_check_encoding($value, 'UTF-8') || preg_match('/[\p{Cc}\p{Cf}]/u', str_replace(["\r", "\n", "\t"], '', $value))) return null;
			$fields[$field] = self::text($value);
			if ($fields[$field] === '' || mb_strlen($fields[$field]) > 255) return null;
		}
		if (!preg_match('/^[a-z]{2}$/D', $fields['country'])) return null;
		$fields['street'] = self::street($fields['street']);
		return $fields;
	}
}
