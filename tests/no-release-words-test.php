<?php
/**
 * The words "release" / "released" are not used in anything this plugin
 * shows people (buttons, stamps, help text, notes, messages) — 10.41.
 * Class names, option keys and code comments may still carry the word.
 *
 *   php tests/no-release-words-test.php
 *
 * Reads the source. CLI only.
 */

if ( 'cli' !== PHP_SAPI ) {
    exit;
}
$root     = dirname( __DIR__ );
$failures = 0;
function check( $label, $ok, $detail = '' ) {
    global $failures;
    if ( $ok ) {
        echo "  ok   {$label}\n";
    } else {
        $failures++;
        $detail = is_string( $detail ) ? $detail : json_encode( $detail );
        echo "  FAIL {$label}" . ( '' !== $detail ? ' — ' . $detail : '' ) . "\n";
    }
}

echo "Every plugin file people see (PHP and the plugin's own scripts; vendored libraries and tests left out)\n";
$files = [ $root . '/fishotel-batch-manager.php' ];
$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
foreach ( $it as $f ) {
    $p = str_replace( '\\', '/', $f->getPathname() );
    if ( ! preg_match( '/\.(php|js)$/', $p ) || preg_match( '#/(tests|vendor|\.git|node_modules)/#', $p ) || $p === $root . '/fishotel-batch-manager.php' ) {
        continue;
    }
    $files[] = $p;
}
$found = [];
foreach ( $files as $file ) {
    foreach ( file( $file ) as $n => $line ) {
        $code = preg_replace( '#^\s*(//|\*|/\*|\#).*$#', '', $line ); // a comment line
        $code = preg_replace( '#\s//.*$#', '', $code );               // a comment at the end of a line
        $code = str_replace( [ 'fhf-btn-release', "'SELECT RELEASE_LOCK( %s )'" ], '', $code ); // a CSS class name and a database function, never shown
        if ( preg_match( '/releas/i', $code ) ) {
            $found[] = substr( $file, strlen( $root ) + 1 ) . ':' . ( $n + 1 ) . ': ' . trim( $line );
        }
    }
}
check( 'no "release" / "released" left in shown text (' . count( $files ) . ' files)', [] === $found, implode( "\n", $found ) );

echo "The plugin's Description, shown on the Plugins screen (the scan above skips it as a comment line)\n";
$desc = preg_match( '/^\s*\*\s*Description:\s*(.*)$/m', (string) file_get_contents( $root . '/fishotel-batch-manager.php' ), $m ) ? trim( $m[1] ) : '';
check( 'the Description line is there', '' !== $desc );
check( 'no "release" / "released" in the Description', ! preg_match( '/releas/i', $desc ), $desc );
check( 'the Description is a brief changelog entry (300 characters or fewer)', strlen( $desc ) <= 300, strlen( $desc ) . ' characters' );

echo "The three places that used the word\n";
$admin = (string) file_get_contents( $root . '/includes/class-admin.php' );
$short = (string) file_get_contents( $root . '/includes/class-shortcodes.php' );
check( 'Last Call Rounds help says what the number does', false !== strpos( $admin, 'How many rounds the draft runs. In each round every customer on the list gets at most one fish.' ) );
check( 'the hotel stamp after quarantine reads FINISHED QT', false !== strpos( $short, "\$customs_stamp = 'FINISHED QT';" ) && false !== strpos( $short, "\$customs_stamp = 'QUARANTINE HOLD';" ) );
check( 'the button beside "Keep It" reads "Pass" (its stamp afterwards already reads PASSED) and still calls the same action', false !== strpos( $short, 'onclick="fhvPass(this)">Pass</button>' ) && false !== strpos( $short, 'fhf-stamp-passed">PASSED</span>' ) );

echo $failures ? "\n{$failures} failed.\n" : "\nAll passed.\n";
exit( $failures ? 1 : 0 );
