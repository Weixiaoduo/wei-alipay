<?php
/**
 * Profitsharing CSV formula injection protection & plugin header contracts.
 */

$root     = dirname( __DIR__ );
$failures = 0;

$check = static function( $cond, $label ) use ( &$failures ) {
	if ( ! $cond ) {
		fwrite( STDERR, "FAIL: {$label}\n" );
		++$failures;
		return;
	}
	echo "PASS: {$label}\n";
};

// Header checks.
$main_src   = (string) file_get_contents( $root . '/wei-alipay.php' );
$readme_src = (string) file_get_contents( $root . '/readme.txt' );
$check( false !== strpos( $main_src, '* Requires at least: 6.6' ), 'wei-alipay.php declares Requires at least: 6.6' );
$check( false !== strpos( $main_src, '* Tested up to: 7.2' ), 'wei-alipay.php declares Tested up to: 7.2' );
$check( false !== strpos( $main_src, '* WC requires at least: 8.3' ), 'wei-alipay.php preserves WC requires at least' );
$check( false !== strpos( $main_src, '* WC tested up to: 10.9.4' ), 'wei-alipay.php preserves WC tested up to' );
$check( false !== strpos( $readme_src, 'Requires at least: 6.6' ), 'readme.txt declares Requires at least: 6.6' );
$check( false !== strpos( $readme_src, 'Tested up to: 7.2' ), 'readme.txt declares Tested up to: 7.2' );

// Execute CSV escaping helpers in an isolated PHP process with minimal WP stubs.
$probe = <<<'EOPHP'
define( "ABSPATH", $argv[1] . "/" );
function plugin_dir_path( $f ) { return dirname( $f ) . "/"; }
function plugin_dir_url( $f ) { return "https://example.test/"; }
function add_action() {}
function add_filter() {}
function is_admin() { return false; }
function get_option( $k, $d = false ) { return $d; }
function apply_filters( $tag, $value ) { return $value; }
function wp_next_scheduled() { return true; }
function wp_schedule_event() {}
require $argv[1] . "/inc/modules/profitsharing/bootstrap.php";

$cases = array(
	"=CMD| /C calc!A0"    => "'=CMD| /C calc!A0",
	"+SUM(A1:A2)"         => "'+SUM(A1:A2)",
	"-2+3+cmd"            => "'-2+3+cmd",
	"@SUM(1+1)"           => "'@SUM(1+1)",
	"\t=1+1"              => "'\t=1+1",
	"\r=1+1"              => "'\r=1+1",
	"normal text"         => "normal text",
	""                    => "",
	"2026-12-23 00:00:00" => "2026-12-23 00:00:00",
);

$results = array( "cells" => array(), "row" => array() );
foreach ( $cases as $in => $expected ) {
	$results["cells"][] = array(
		"in"       => $in,
		"expected" => $expected,
		"actual"   => wei_alipay_ps_csv_escape_cell( $in ),
	);
}

$results["row"] = wei_alipay_ps_format_job_csv_row( array(
	"id"             => "=job_1",
	"order_id"       => 42,
	"phase"          => "+settle",
	"status"         => "-failed",
	"attempts"       => 3,
	"confirm_checks" => 1,
	"next_at"        => 1700000000,
	"updated"        => 1700000100,
	"reason"         => "@HYPERLINK(evil.example)",
	"last_error"     => "\t=1+1;bad",
) );

echo json_encode( $results );
EOPHP;

$out  = shell_exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $probe ) . ' -- ' . escapeshellarg( $root ) );
$data = json_decode( (string) $out, true );
$check( is_array( $data ) && ! empty( $data['cells'] ), 'profitsharing CSV helper loads and executes cleanly' );

if ( is_array( $data ) ) {
	foreach ( $data['cells'] as $idx => $case ) {
		$check( $case['expected'] === $case['actual'], "CSV cell escaping case #{$idx}" );
	}
	$row = $data['row'] ?? array();
	$check( "'=job_1" === ( $row[0] ?? null ), 'id column escapes leading =' );
	$check( 42 === ( $row[1] ?? null ), 'order_id column preserves integer' );
	$check( "'+settle" === ( $row[2] ?? null ), 'phase column escapes leading +' );
	$check( "'-failed" === ( $row[3] ?? null ), 'status column escapes leading -' );
	$check( "'@HYPERLINK(evil.example)" === ( $row[8] ?? null ), 'reason column escapes leading @' );
	$check( "'\t=1+1;bad" === ( $row[9] ?? null ), 'last_error column escapes leading tab' );
}

$boot_src = (string) file_get_contents( $root . '/inc/modules/profitsharing/bootstrap.php' );
$check( false !== strpos( $boot_src, 'wei_alipay_ps_format_job_csv_row(' ), 'CSV export handler uses wei_alipay_ps_format_job_csv_row' );

exit( $failures ? 1 : 0 );
