<?php
/**
 * Standalone test for the image download filter handling.
 *
 * No PHPUnit, no WordPress, no database. WordPress's hook functions are stubbed
 * with a faithful-enough implementation to answer the questions that matter:
 *
 *   - is the Accept header actually applied to our own request?
 *   - is it applied ONLY to our request?
 *   - is the filter always removed - including on the retry path and when
 *     download_url() errors or throws?
 *
 * The last one is the real point: sita_xml_importer_download_image() recurses on
 * retry, so a leaked http_request_args filter would silently attach an Accept
 * header to every later HTTP call the site makes.
 *
 * Run from the plugin root:
 *
 *     php tests/image-download-test.php
 *
 * Exits 0 when everything passes, 1 on the first failure.
 * This directory is excluded from the WordPress.org build via .distignore.
 */

if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 404 );
	exit;
}

define( 'ABSPATH', __DIR__ );

$failures = 0;
$checks   = 0;

function check( $label, $actual, $expected ) {
    global $failures, $checks;
    $checks++;

    if ( $actual === $expected ) {
        echo "  ok   $label\n";
        return;
    }

    $failures++;
    echo "  FAIL $label\n";
    echo "       expected: " . var_export( $expected, true ) . "\n";
    echo "       actual:   " . var_export( $actual, true ) . "\n";
}

/* ---------------------------------------------------------------------------
 * Minimal WordPress hook system.
 * ------------------------------------------------------------------------ */
$GLOBALS['hooks'] = [];

function add_filter( $tag, $cb, $priority = 10, $args = 1 ) {
    $GLOBALS['hooks'][ $tag ][ $priority ][] = $cb;
    return true;
}

function remove_filter( $tag, $cb, $priority = 10 ) {
    if ( empty( $GLOBALS['hooks'][ $tag ][ $priority ] ) ) {
        return false;
    }
    foreach ( $GLOBALS['hooks'][ $tag ][ $priority ] as $i => $existing ) {
        if ( $existing === $cb ) {
            unset( $GLOBALS['hooks'][ $tag ][ $priority ][ $i ] );
            return true;
        }
    }
    return false;
}

function apply_filters( $tag, $value ) {
    $extra = array_slice( func_get_args(), 2 );
    if ( empty( $GLOBALS['hooks'][ $tag ] ) ) {
        return $value;
    }
    foreach ( $GLOBALS['hooks'][ $tag ] as $callbacks ) {
        foreach ( $callbacks as $cb ) {
            $value = $cb( $value, ...$extra );
        }
    }
    return $value;
}

/** Number of callbacks currently attached to a hook. */
function hook_count( $tag ) {
    $n = 0;
    foreach ( $GLOBALS['hooks'][ $tag ] ?? [] as $callbacks ) {
        $n += count( $callbacks );
    }
    return $n;
}

/* ---------------------------------------------------------------------------
 * Stubs for the WordPress pieces the function under test touches.
 * ------------------------------------------------------------------------ */
class WP_Error {
    private $code;
    private $message;
    public function __construct( $code = '', $message = '' ) {
        $this->code    = $code;
        $this->message = $message;
    }
    public function get_error_message() {
        return $this->message;
    }
    public function get_error_code() {
        return $this->code;
    }
}

function is_wp_error( $thing ) {
    return $thing instanceof WP_Error;
}

function wp_delete_file( $file ) {
    if ( file_exists( $file ) ) {
        unlink( $file );
    }
}

// Controls what the stubbed download_url() does, and records the args each call saw.
$GLOBALS['download_behaviour'] = 'ok';
$GLOBALS['download_calls']     = [];

function download_url( $url, $timeout = 300 ) {
    // Mirror what WP_Http does: run the request args through the filter.
    $args = apply_filters( 'http_request_args', [ 'headers' => [] ], $url );

    $GLOBALS['download_calls'][] = [ 'url' => $url, 'args' => $args ];

    switch ( $GLOBALS['download_behaviour'] ) {
        case 'error':
            return new WP_Error( 'http_404', 'not found' );

        case 'throw':
            throw new RuntimeException( 'network exploded' );

        default:
            // A real temp file, big enough to pass the truncation check.
            $tmp = tempnam( sys_get_temp_dir(), 'sxi' );
            file_put_contents( $tmp, str_repeat( 'x', 1024 ) );
            return $tmp;
    }
}

function add_action( $tag, $callback ) { add_filter( $tag, $callback ); }
require __DIR__ . '/../includes/functions.php';
define( 'SITA_XML_IMPORTER_IMAGE_FAILED_META', '_sita_xml_importer_image_failed' );
function sita_xml_importer_find_attachment_by_image_url( $url ) { return 0; }
function wp_http_validate_url( $url ) { return $url; }
function sanitize_file_name( $name ) { return $name; }
function get_post_meta( $id, $key, $single ) { return $GLOBALS['failed_url'] ?? ''; }
function update_post_meta( $id, $key, $value ) { $GLOBALS['failed_url'] = $value; }
function wp_get_upload_dir() { return [ 'baseurl' => 'https://cdn.example.test/sites/36' ]; }
function wp_get_mime_types() { return [ 'jpg|jpeg' => 'image/jpeg' ]; }
function wp_get_image_mime( $path ) {
    if ( ! is_file( $path ) ) {
        throw new RuntimeException( 'Inspected a missing temp file.' );
    }
    return 'image/jpeg';
}
function wp_check_filetype_and_ext( $path, $name ) {
    return [ 'type' => wp_get_image_mime( $path ), 'ext' => 'jpg' ];
}
function is_multisite() { return false; }
function __( $message ) { return $message; }
function sita_xml_importer_run_error( $message ) { $GLOBALS['last_import_error'] = $message; }
function media_handle_sideload( $file, $id ) {
    $GLOBALS['upload_name'] = $file['name'];
    if ( 'db' === $GLOBALS['sideload_failure'] ) {
        unlink( $file['tmp_name'] );
        return new WP_Error( 'db_insert_error', 'Could not insert attachment into the database.' );
    }
    return new WP_Error( 'upload_error', 'Sorry, you are not allowed to upload this file type.' );
}

/* ---------------------------------------------------------------------------
 * Tests
 * ------------------------------------------------------------------------ */
$url = 'https://cdn.example.test/photo-676x447.webp';

echo "Successful download\n";
$GLOBALS['download_behaviour'] = 'ok';
$GLOBALS['download_calls']     = [];

$file = sita_xml_importer_download_image( $url );

check( 'returns a real file', is_string( $file ) && is_file( $file ), true );
check( 'one request made', count( $GLOBALS['download_calls'] ), 1 );
check(
    'Accept header sent on our request',
    $GLOBALS['download_calls'][0]['args']['headers']['Accept'] ?? null,
    'image/avif,image/webp,image/apng,image/*,*/*;q=0.8'
);
check( 'no filter left behind', hook_count( 'http_request_args' ), 0 );
wp_delete_file( $file );

echo "\nOther URLs are untouched during our download\n";
$GLOBALS['download_calls'] = [];
// Attach an observer that records what an unrelated request would receive while
// our filter is live. Our filter must not touch it.
$seen = null;
add_filter( 'http_request_args', static function ( $args, $request_url ) use ( &$seen ) {
    if ( 'https://other.example.test/api' === $request_url ) {
        $seen = $args;
    }
    return $args;
}, 5, 2 );

$file = sita_xml_importer_download_image( $url );
apply_filters( 'http_request_args', [ 'headers' => [] ], 'https://other.example.test/api' );

check( 'unrelated URL got no Accept header', isset( $seen['headers']['Accept'] ), false );
check( 'only our observer remains', hook_count( 'http_request_args' ), 1 );
wp_delete_file( $file );
$GLOBALS['hooks'] = [];

echo "\nDownload error, with retries\n";
$GLOBALS['download_behaviour'] = 'error';
$GLOBALS['download_calls']     = [];

$result = sita_xml_importer_download_image( $url, 2 );

check( 'returns WP_Error', is_wp_error( $result ), true );
// Initial attempt + 2 retries: the function recurses, so this is the path where a
// leaked filter would pile up one copy per attempt.
check( 'retried until exhausted', count( $GLOBALS['download_calls'] ), 3 );
check( 'no filter left behind after retries', hook_count( 'http_request_args' ), 0 );

echo "\nException mid-download\n";
$GLOBALS['download_behaviour'] = 'throw';
$threw                        = false;

try {
    sita_xml_importer_download_image( $url, 0 );
} catch ( RuntimeException $e ) {
    $threw = true;
}

check( 'exception propagates', $threw, true );
check( 'no filter left behind after exception', hook_count( 'http_request_args' ), 0 );

echo "\nFilter can disable the header\n";
$GLOBALS['download_behaviour'] = 'ok';
$GLOBALS['download_calls']     = [];
add_filter( 'sita_xml_importer_image_accept_header', static function () {
    return false;
}, 10, 2 );

$file = sita_xml_importer_download_image( $url );

check( 'no Accept header when filtered off', isset( $GLOBALS['download_calls'][0]['args']['headers']['Accept'] ), false );
check( 'nothing attached when filtered off', hook_count( 'http_request_args' ), 0 );
wp_delete_file( $file );

$long_url = 'https://cdn.example.test/' . str_repeat( 'image-', 35 ) . 'bory.jpg';
$GLOBALS['failed_url'] = $long_url; // Previous versions marked database failures as permanent.
$GLOBALS['sideload_failure'] = 'db';
sita_xml_importer_handle_thumbnail( 111590, $long_url );
check( 'moved file: original DB error logged', strpos( $GLOBALS['last_import_error'], 'Could not insert attachment' ) !== false, true );
check( 'DB error remains retryable', sita_xml_importer_image_permanently_failed( 111590, $long_url ), false );
check( 'long upload fits the GUID even on retry', strlen( wp_get_upload_dir()['baseurl'] . '/2026/10/' . $GLOBALS['upload_name'] . '-1' ) < 255, true );
check( 'shortened upload keeps its real extension', pathinfo( $GLOBALS['upload_name'], PATHINFO_EXTENSION ), 'jpg' );
$GLOBALS['sideload_failure'] = 'mime';
sita_xml_importer_handle_thumbnail( 111590, $url );
check( 'ordinary name preserved', $GLOBALS['upload_name'], '111590_photo-676x447.jpg' );
check( 'rejected type remembered for this URL', sita_xml_importer_image_permanently_failed( 111590, $url ), true );
$before = count( $GLOBALS['download_calls'] );
sita_xml_importer_handle_thumbnail( 111590, $url );
check( 'next automatic attempt does not download the same rejected file', count( $GLOBALS['download_calls'] ), $before );

echo "\n" . ( $failures ? "FAILED: $failures of $checks checks\n" : "PASSED: all $checks checks\n" );
exit( $failures ? 1 : 0 );
