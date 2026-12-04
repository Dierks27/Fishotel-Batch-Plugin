<?php
/**
 * Words staff read in order notes and in e-mails to the shop say what to
 * do in plain words. The words "release" / "released" are not used for an
 * order: an order is "taken off hold".
 *
 *   php tests/staff-words-test.php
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

echo "Notes and e-mails about an order that was put on hold\n";
foreach ( [ 'class-woocommerce.php', 'class-ajax.php', 'class-pickup.php', 'class-pay-day.php' ] as $file ) {
    $found = [];
    foreach ( file( $root . '/includes/' . $file ) as $n => $line ) {
        // text inside quotes that speaks of releasing an order
        if ( preg_match( '/[\'"][^\'"]*\b(before releasing|release (the|these|it)|released?\b[^\'"]*order)[^\'"]*[\'"]/i', $line ) ) {
            $found[] = ( $n + 1 ) . ': ' . trim( $line );
        }
    }
    check( "{$file}: no note or e-mail says \"release\"", [] === $found, $found );
}
$wc = (string) file_get_contents( $root . '/includes/class-woocommerce.php' );
check( 'the missing-delivery-day note says what to do next', false !== strpos( $wc, 'then take the order off hold' ) );

echo "\n" . ( $failures ? "{$failures} FAILED\n" : "all passed\n" );
exit( $failures ? 1 : 0 );
