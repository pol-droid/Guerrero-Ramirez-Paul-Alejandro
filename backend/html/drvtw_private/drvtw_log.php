<?php

$d2w_logFolder = '/var/log/d2w' ;
$d2w_logHost = explode( '.', gethostname(), 2 )[ 0 ] ;
$d2w_logIdent = FALSE ;

function d2w_initlog( string $ident, int $option, int $facility ) {
    global $d2w_logIdent ;
    $d2w_logIdent = $ident ;
}

function d2w_putlog( int $priority, string $message ) {
    global $d2w_logHost, $d2w_logIdent ;
    $fpLog = d2w_openlog( $priority ) ;
    fputcsv( $fpLog, array( date( 'c' ), /*$d2w_logHost,*/ $d2w_logIdent, $message ) ) ;
    fclose( $fpLog ) ;
}

function d2w_openlog( int $priority ) {
    global $d2w_logFolder ;
    if( !file_exists( $d2w_logFolder ) ) {
        mkdir( $d2w_logFolder, 0640, TRUE ) ;
    }

    $fpLog = fopen( $d2w_logFolder . '/user.log', 'a' ) ;

    return $fpLog ;
}

?>