<?php

declare(strict_types=1);

use SmartCloud\AgentComposer\Execution\Design_Context_Response;
use SmartCloud\AgentComposer\Execution\Execution_Exception;

require_once dirname(__DIR__) . '/src/Execution/Execution_Exception.php';
require_once dirname(__DIR__) . '/src/Execution/Design_Context_Response.php';

function wp_json_encode(mixed $value): string|false { return json_encode($value); }

function design_context_assert(bool $condition, string $message): void {
	if (!$condition) {
		fwrite(STDERR, $message . PHP_EOL);
		exit(1);
	}
}

function adapter_response_size(array $result): int {
	$result['_request_id'] = '71cc9b58-6092-4c1b-97bf-0d67a60f085b';
	return strlen(json_encode(array('jsonrpc' => '2.0', 'id' => 1, 'result' => array(
		'content' => array(array('type' => 'text', 'text' => json_encode($result, JSON_THROW_ON_ERROR))),
		'structuredContent' => $result, 'isError' => false,
	)), JSON_THROW_ON_ERROR));
}

$small = array('composer' => array('version' => 'test'), 'theme' => array('name' => 'Fixture'),
	'settings' => array('color' => array('palette' => array('blue'))), 'styles' => array(), 'page_types' => array('article'),
	'design_policy' => array('schema_version' => 1));
design_context_assert($small === Design_Context_Response::project($small, array()), 'Small or classic themes retain the original response shape.');

$large = $small;
$large['design_policy']['catalog'] = array_fill(0, 100, str_repeat('Europe / ár "test" ', 100));
design_context_assert(adapter_response_size($large) > 265000, 'Fixture must reproduce an oversized duplicated Adapter result.');
$summary = Design_Context_Response::project($large, array());
design_context_assert($summary['design_context'] === array('complete' => false, 'omitted_sections' => array('design_policy')), 'Large omitted sections must be signaled explicitly.');
design_context_assert($summary['settings'] === $small['settings'] && $summary['page_types'] === $small['page_types'], 'Smaller sections remain available by default.');
design_context_assert(adapter_response_size($summary) < 265000, 'The summary must fit the relay.');

$section = Design_Context_Response::project($large, array('section' => 'settings'));
design_context_assert($section['complete'] && $section['value'] === $small['settings'], 'Named small sections are returned intact.');
$first = Design_Context_Response::project($large, array('section' => 'design_policy', 'path' => array('catalog')));
design_context_assert(!$first['complete'] && count($first['keys']) === 50 && $first['next_offset'] === 50, 'Large sections return bounded keys and a next offset.');
$last = Design_Context_Response::project($large, array('section' => 'design_policy', 'path' => array('catalog'), 'offset' => 50));
design_context_assert($last['keys'][0] === array('key' => '50', 'selectable' => true) && null === $last['next_offset'], 'Key pagination preserves order and terminates.');
$leaf = Design_Context_Response::project($large, array('section' => 'design_policy', 'path' => array('catalog', '50')));
design_context_assert($leaf['complete'] && $leaf['value'] === $large['design_policy']['catalog'][50], 'A selected leaf is returned without truncation.');

foreach (array(
	array(array('section' => 'unknown'), 'invalid_design_context_selection'),
	array(array('section' => 'settings', 'path' => array('missing')), 'invalid_design_context_path'),
	array(array('section' => 'design_policy', 'path' => array('schema_version'), 'offset' => 0), 'design_context_value_unavailable'),
) as [$selection, $code]) {
	try {
		Design_Context_Response::project($large, $selection);
		design_context_assert(false, 'Invalid selections must fail explicitly.');
	} catch (Execution_Exception $e) {
		design_context_assert($code === $e->get_execution_code(), 'Invalid selections must have stable diagnostic codes.');
	}
}

echo "design-context-response: ok\n";
