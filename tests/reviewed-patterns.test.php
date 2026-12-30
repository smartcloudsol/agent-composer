<?php
declare(strict_types=1);

use SmartCloud\AgentComposer\Execution\{Page_Validator, Synced_Structural_Pattern_Service, Execution_Exception};
use SmartCloud\AgentComposer\Application\Configuration\ConfigSetValidator;
function absint( $v ) { return abs( (int) $v ); }
function sanitize_title( $v ) { return $v; }
foreach ( [ 'Execution/Execution_Exception', 'Execution/Page_Validator', 'Execution/Synced_Structural_Pattern_Service', 'Application/Configuration/ConfigSetValidator' ] as $file ) {
	require_once dirname( __DIR__ ) . '/src/' . $file . '.php';
}
function check_review( bool $ok ): void {
	if ( ! $ok ) throw new RuntimeException( 'Compatibility check failed.' );
}
$validator = ( new ReflectionClass( Page_Validator::class ) )->newInstanceWithoutConstructor();
$method = new ReflectionMethod( $validator, 'match_unmarked_group' );
$rule = [ 'class' => 'document', 'pattern' => 'site/section', 'children' => [ 'h1', 'p' ] ];
$root = [ 'blockName' => 'core/group', 'attrs' => [ 'className' => 'document' ], 'innerBlocks' => [
	[ 'blockName' => 'core/heading', 'attrs' => [ 'level' => 1 ] ], [ 'blockName' => 'core/paragraph' ],
] ];
check_review( [ 'site/section' ] === $method->invoke( $validator, [ $root ], $rule ) );
foreach ( [ [ $root, $root ], [ $root, [ 'blockName' => null, 'innerHTML' => 'extra' ] ],
	[ array_replace_recursive( $root, [ 'attrs' => [ 'className' => 'other' ] ] ) ],
	[ array_replace_recursive( $root, [ 'attrs' => [ 'metadata' => [ 'name' => 'site/no' ] ] ] ) ],
	[ array_replace_recursive( $root, [ 'innerBlocks' => [ 1 => [ 'blockName' => 'core/html' ] ] ] ) ],
	[ array_replace_recursive( $root, [ 'innerBlocks' => [ [ 'attrs' => [ 'level' => 2 ] ] ] ] ) ],
] as $blocks ) check_review( [] === $method->invoke( $validator, $blocks, $rule ) );

$service = ( new ReflectionClass( Synced_Structural_Pattern_Service::class ) )->newInstanceWithoutConstructor();
$test = new ReflectionMethod( $service, 'assert_instance_contract' );
$old = str_repeat( 'a', 64 );
$new = str_repeat( 'b', 64 );
$pair = [ 'from_version' => 2, 'from_hash' => 'sha256:' . $old, 'to_hash' => 'sha256:' . $new ];
$definition = [ 'version' => 3, 'content_hash' => 'sha256:' . $new ];
$resolved = [ 'post_id' => 8, 'hash' => $new ];
$block = [ 'attrs' => [ 'ref' => 8, 'metadata' => [ 'wpsuiteAgentComposer' => [ 'patternName' => 'site/card', 'patternHash' => $old, 'patternVersion' => 2 ] ] ] ];
$accepted = static function ( $b, $d, $r ) use ( $test, $service ) {
	try { $test->invoke( $service, $b, 'site/card', $d, $r ); return true; }
	catch ( Execution_Exception $e ) { return false; }
};
check_review( ! $accepted( $block, $definition, $resolved ) );
$compat = $definition + [ 'compatible_revision' => $pair ];
check_review( $accepted( $block, $compat, $resolved ) );
check_review( ! $accepted( $block, $compat, [ 'hash' => $old ] + $resolved ) );
check_review( ! $accepted( $block, $compat, [ 'post_id' => 9 ] + $resolved ) );
foreach ( [ 'patternName' => 'site/other', 'patternVersion' => 1, 'patternHash' => $new ] as $k => $v ) {
	$bad = $block;
	$bad['attrs']['metadata']['wpsuiteAgentComposer'][ $k ] = $v;
	check_review( ! $accepted( $bad, $compat, $resolved ) );
}
$checker = ( new ReflectionClass( ConfigSetValidator::class ) )->newInstanceWithoutConstructor();
$validate = new ReflectionMethod( $checker, 'validate_synced_structural_patterns' );
$errors = [];
$bad = [ 'key' => 'guide', 'payload' => [ 'compatible_pattern_revisions' => [ 'site/unbound' => $pair ], 'unmarked_group_pattern' => $rule ] ];
$validate->invokeArgs( $checker, [ [], [ $bad ], &$errors ] );
check_review( 2 === count( $errors ) );
echo "Reviewed group and pattern compatibility PASS\n";
