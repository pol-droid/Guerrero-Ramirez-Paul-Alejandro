<?php

ini_set( 'default_charset', NULL ) ; // Remove charset=UTF-8 added since PHP 5.6
$usStart = microtime( TRUE ) ;

//
// Main
//

require "drvtw_private/drvtw_creds.php" ;
require "drvtw_private/drvtw_blacklist.php" ;
require "drvtw_private/drvtw_log.php" ;

use PHPMailer\PHPMailer\PHPMailer ;
use PHPMailer\PHPMailer\SMTP ;
use PHPMailer\PHPMailer\Exception ;

require "PHPMailer/PHPMailer.php" ;
require "PHPMailer/SMTP.php" ;
require "PHPMailer/Exception.php" ;

//
// Begin parse URL
//
$https = ( !empty( $_SERVER[ 'HTTPS' ] ) && 'off' != strtolower( $_SERVER[ 'HTTPS' ] ) 
    || ( isset( $_SERVER[ 'HTTP_X_FORWARDED_PROTO' ] ) 
        && 'https' == $_SERVER[ 'HTTP_X_FORWARDED_PROTO' ] ) 
    || ( isset( $_SERVER[ 'HTTP_CLOUDFRONT_FORWARDED_PROTO' ] ) 
        && 'https' == $_SERVER[ 'HTTP_CLOUDFRONT_FORWARDED_PROTO' ] ) ) ;

$httpHost = isset( $_SERVER[ 'HTTP_HOST' ] ) 
    ? mb_strtolower( $_SERVER[ 'HTTP_HOST' ] ) : NULL ;
$httpOrigin = isset( $_SERVER[ 'HTTP_ORIGIN' ] ) 
    ? mb_strtolower( $_SERVER[ 'HTTP_ORIGIN' ] ) : NULL ;

$requestUri = $_SERVER[ 'REQUEST_URI' ] ;
$requestMethod = $_SERVER[ 'REQUEST_METHOD' ] ;
$referrer = ( isset( $_SERVER[ 'HTTP_REFERER' ] ) 
    ? $_SERVER[ 'HTTP_REFERER' ] : NULL ) ;
$httpNoCache = ( ( isset( $_SERVER[ 'HTTP_CACHE_CONTROL' ] ) 
        && FALSE !== strpos( $_SERVER[ 'HTTP_CACHE_CONTROL' ], 'no-cache' ) ) || 
    ( isset( $_SERVER[ 'HTTP_PRAGMA' ] ) 
        && FALSE !== strpos( $_SERVER[ 'HTTP_PRAGMA' ], 'no-cache' ) ) ) ;

$get_as = isset( $_GET[ 'as' ] ) ? $_GET[ 'as' ] : NULL ;

$logTopic = substr( $requestUri, -12 ) ;
d2w_initlog( substr( $httpHost, 0, 14 - strlen( $logTopic ) ) . $logTopic
    . sprintf( '%02d', mt_rand( 0, 99 ) ), 0, LOG_USER ) ;

d2w_putlog( LOG_INFO, 'HTTP ' . $requestMethod . ' http' . ( $https ? 's' : '' )
    . '://' . $httpHost . $requestUri ) ;
d2w_putlog( LOG_INFO, 'USER ip:' 
    . ( isset( $_SERVER[ 'REMOTE_ADDR' ] ) ? $_SERVER[ 'REMOTE_ADDR' ] : '?.?.?.?' )
    . ( isset( $_COOKIE[ 'uid' ] ) ? ', uid:' . $_COOKIE[ 'uid' ] : '' )
    . ( $referrer ? ', referrer:' . $referrer : '' ) 
    . ( isset( $_SERVER[ 'HTTP_USER_AGENT' ] ) 
        ? ', ua:' . $_SERVER[ 'HTTP_USER_AGENT' ] : '' ) ) ;

// Remove my php file name if invoked explicitly
$phpPrefix = '/' . basename( __FILE__  ) . '/' ;
if( FALSE !== strpos( $requestUri, $phpPrefix ) )
    $requestUri = '/' . substr( $requestUri, strlen( $phpPrefix ) ) ;

$ok = FALSE ;

$cmd = explode( '/', strtok( $requestUri, '?' ) ) ; // $cmd should not incl query string
foreach( $cmd as &$cmdtoken )
    $cmdtoken = urldecode( $cmdtoken ) ;

// Allow only GET, HEAD, POST, and OPTION
if( !in_array( $requestMethod, array( 'GET', 'HEAD', 'POST', 'OPTIONS' ), TRUE ) ) {
    d2w_putlog( LOG_INFO, 'RESP 405' ) ;
    header( $_SERVER['SERVER_PROTOCOL'] . ' 405 Method Not Allowed', TRUE, 405 ) ;
    $html = file_get_contents( 'inline/405.html' ) ;
    $cb = strlen( $html ) ;
    header( 'Content-Length: ' . $cb ) ;
    print $html ;
    $ok = TRUE ;
}

if( 'OPTIONS' == $requestMethod && $httpOrigin ) {
    d2w_putlog( LOG_INFO, 'RESP 204 OPTIONS' ) ;
    header( $_SERVER['SERVER_PROTOCOL'] . ' 204 No Content', TRUE, 204 ) ;
    header( 'Connection: Keep-alive' ) ;
    header( 'Access-Control-Allow-Origin: ' . $httpOrigin ) ;
    header( 'Access-Control-Allow-Methods: GET, HEAD, POST, OPTIONS' ) ;
    header( 'Access-Control-Max-Age: 604800' ) ;
    $ok = TRUE ;
}

/**
 * requestUri States
 *
 * 1. Host not set => www.drv.tw
 * 2. http(s)://drv.tw
 *   a. /~username/drive/path (redirect to api.)
 *   b. /site/siteId/path
 *   c. => www.drv.tw
 * 3. http(s)://www.drv.tw
 *   a. => www.drv.tw
 * 4. http(s)://api.drv.tw
 *   a. /.a/drive/?state=/~username/drive/path&code=
 *     i. Store code as refreshToken, then proceed to URL in state
 *   b. /.b/drive/#state=/~username/drive/path?a=admin&access_token=...
 *     i. Send admin.html: leave token in hash, then proceed to URL in state
 *   c. /~username/drive/path (https only)
 *     i. ~username already authenticated: 
 *       1. If ?a=admin, send admin.html: if visitor is owner of URL, present navigation and service options
 *       2. Redirect to site URL
 *     ii. Not yet authenticated: log-in user and send to .a on success
 *   d. [TODO] POST /~username/drive/path?domain=name (https only)
 *     i. Set {name}.on.drv.tw/ as alias for URL, removing previous assignments
 *   e. @@tok
 *   f. /@@log
 *   g. /do/
 *     i. sendSiteAuth?site&email
 *   h. /abuseRerpot
 * 5. .../index.html
 * 6. http(s)://siteId.on.drv.tw/path
 * 7. cdn-of.drv.tw
 *   a. /_guf/siteName/fileId
 * 8. xxx.yyy. ... .drv.tw
 * 9. Custom domain name
 */

else if( !$httpHost ) {
    header( 'Location: https://www.drv.tw/', TRUE ) ;
    d2w_putlog( LOG_INFO, 'RESP 302 home (www.drv.tw)' ) ;
    $ok = TRUE ;
}

else if( 'drv.tw' == $httpHost ) {
    if( strlen( $cmd[ 1 ] ) > 0 && '~' == $cmd[ 1 ][ 0 ] && count( $cmd ) > 1 ) {
        header( 'Location: https://api.drv.tw' . $requestUri, TRUE, 301 ) ;
        d2w_putlog( LOG_INFO, 'RESP 301 to api.drv.tw' ) ;
        $ok = TRUE ;
    }
    else if( 'site' == $cmd[ 1 ] && count( $cmd ) > 2 ) {
        $siteName = $cmd[ 2 ] ;
        $siteUrl = 'http' . ( $https ? 's' : '' ) . '://' . $siteName . '.on.drv.tw' ;
    
        for( $i = 3; $i < count( $cmd ); $i++ )
            $siteUrl .= '/' . $cmd[ $i ] ;
    
        $q = $_SERVER[ 'QUERY_STRING' ] ;
        if( $q )
            $siteUrl .= '?' . $q ;
    
        header( "Location: $siteUrl", TRUE, 301 ) ;
        d2w_putlog( LOG_INFO, 'RESP 301 site to -on subdomain' ) ;
        $ok = TRUE ;
    }
    
    if( !$ok ) {
        header( 'Location: https://www.drv.tw' . $requestUri, TRUE, 301 ) ;
        d2w_putlog( LOG_INFO, 'RESP 301 drv.tw ?' ) ;
        $ok = TRUE ;
    }
}

else if( 'api.drv.tw' == $httpHost ) {
    if( !$https ) {
        // Must use https
        header( 'Location: https://' . $httpHost . $requestUri, TRUE ) ;
        $ok = TRUE ;
    }
    else {
        if( '.a' == $cmd[ 1 ] && count( $cmd ) > 1 ) {
            // Just finished sign-in
            if( count( $cmd ) > 2 ) {
                $service = $cmd[ 2 ] ;
        
                $q = $_SERVER[ 'QUERY_STRING' ] ;
                parse_str( $q, $args ) ;
        
                //d d2w_putlog( LOG_INFO, 'NEWU parsed as ' . var_export( $args, TRUE ) ) ;
                $nextUrl = NULL ;
                if( 'gd' == $service && isset( $args['code'] ) 
                    && isset( $args['state'] ) ) {
                    d2w_putlog( LOG_INFO, 'NEWU gd user' ) ;
                    $nextUrl = gdSetupFromAuthCode( $args['code'], $args['state'] ) ;
                }
                else if( 'od' == $service && isset( $args['code'] ) 
                    && isset( $args['state'] ) ) {
                    d2w_putlog( LOG_INFO, 'NEWU od user' ) ;
                    $nextUrl = odSetupFromAuthCode( $args['code'], $args['state'] ) ;
                }
        
                if( $nextUrl ) {
                    header( 'Location: ' . $nextUrl ) ;
                    d2w_putlog( LOG_INFO, 'RESP 302 oauth to state' ) ;
                }
                else {
                    // Failed authorization. Bring user home
                    header( 'Location: https://www.drv.tw/#errorAuth' ) ;
                    d2w_putlog( LOG_INFO, 'ERR oauth failed' ) ;
                }
        
                $ok = TRUE ;
            }
        }
        else if( '.b' == $cmd[ 1 ] && count( $cmd ) > 1 ) {
            // Just finished sign-in via a=admin
            if( count( $cmd ) > 2 ) {
                $service = $cmd[ 2 ] ;
                if( 'gd' == $service || 'od' == $service ) {
                    $adminPage = file_get_contents( 'inline/admin.html' ) ;
                    header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' ) ;
                    header( 'Content-Type: text/html' ) ;
                    header( 'Content-Length: ' . strlen( $adminPage ) ) ;
                    print( $adminPage ) ;
                    d2w_putlog( LOG_INFO, 'RESP 200 .b show admin page' ) ;
                    $ok = TRUE ;
                }
            }
        }
        else if( strlen( $cmd[ 1 ] ) > 0 && '~' == $cmd[ 1 ][ 0 ] && count( $cmd ) > 2 ) {
            // Accessing with user name
            $username = substr( $cmd[ 1 ], 1 ) ;
            $service = $cmd[ 2 ] ;

            $userId = getUserIdFromName( $username ) ;
            $token = getAccessToken( $userId, $service ) ;

            $siteName = NULL ;
            if( $token ) {
                $siteName = getSiteName( $userId, $service ) ;
                if( !$siteName ) {
                    setSiteInfo( NULL, $userId, $service, '/' ) ;
                    $siteName = getSiteName( $userId, $service ) ;
                }    
            }

            if( $siteName ) {
                // See if user is requesting a=admin action
                $q = $_SERVER[ 'QUERY_STRING' ] ;
                parse_str( $q, $args ) ;

                if( isset( $args[ 'a' ] ) ) {
                    if( 'admin' === $args[ 'a' ] ) {
                        $adminPage = file_get_contents( 'inline/admin.html' ) ;
                        header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' ) ;
                        header( 'Content-Type: text/html' ) ;
                        header( 'Content-Length: ' . strlen( $adminPage ) ) ;
                        print( $adminPage ) ;
                        d2w_putlog( LOG_INFO, 'RESP 200 ?a=admin show admin page' ) ;
                        $ok = TRUE ;    
                    }
                    else if( 'siteName' === $args[ 'a' ] ) {
                        $resp = '{"siteName": "' . $siteName . '"}' ;
                        header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' ) ;
                        header( 'Content-Type: application/json' ) ;
                        header( 'Content-Length: ' . strlen( $resp ) ) ;
                        print( $resp ) ;
                        d2w_putlog( LOG_INFO, 'RESP 200 ?a=siteName' ) ;
                        $ok = TRUE ;
                    }
                }
                else {
                    $siteUrl = 'http' . ( $https ? 's' : '' ) 
                        . '://' . $siteName . '.on.drv.tw' ;
                    for( $i = 3; $i < count( $cmd ); $i++ )
                        $siteUrl .= '/' . $cmd[ $i ] ;
                    
                    if( $q )
                        $siteUrl .= '?' . $q ;

                    header( "Location: $siteUrl", TRUE, 301 ) ;
                    d2w_putlog( LOG_INFO, 'RESP 301 resolved' ) ;
                    $ok = TRUE ;
                }
            }
            else {
                if( 'gd' === $service )
                    $url = gdGetOauthUrl( $username, $requestUri ) ;
                else if( 'od' === $service )
                    $url = odGetOauthUrl( $username, $requestUri ) ;
                else
                    $url = 'https://www.drv.tw' ;

                header( "Location: $url", TRUE ) ;
                d2w_putlog( LOG_INFO, 'RESP 302 authenticate' ) ;
                $ok = TRUE ;
            }
        }
        else if( 'do' == $cmd[ 1 ] ) {
            if( 'sendSiteAuth' == $cmd[ 2 ] ) {
                parse_str( $_SERVER[ 'QUERY_STRING' ], $args ) ;                        
                $ok = isset($args[ 'site' ]) && isset($args[ 'email' ])
                    && sendAuthCode( $args[ 'site' ], $args[ 'email' ] ) ;
            }
            else if( 'checkSiteAuth' == $cmd[ 2 ] ) {
                parse_str( $_SERVER[ 'QUERY_STRING' ], $args ) ;
                $ok = isset($args[ 'site' ]) && isset($args[ 'code' ]) && isset($args[ 'url' ])
                    && checkAuthCode( $args[ 'site' ], $args[ 'code' ], $args[ 'url' ] ) ;
            }
        }
        else if( 'abuseReport' == $cmd[ 1 ] ) {
            if( 2 == count( $cmd ) && 'POST' === $requestMethod ) {
                $params = json_decode( file_get_contents('php://input'), TRUE ) ;
                d2w_putlog( LOG_INFO, 'API POST abuseReport' ) ;
                $ok = reportAbuse($params) ;
            }
        }
        else if( '@@tok' == $cmd[ 1 ] ) {
            header( 'Access-Control-Allow-Origin: *' ) ;
            header( 'Content-Type: application/json' ) ;
            header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' ) ;
            header( 'Pragma: no-cache' ) ;
            print '{"token":"' . time_hash() . '"}' ; 
            d2w_putlog( LOG_INFO, 'HASH sent' ) ;
            $ok = TRUE ;
        }
        else if( '@@log.csv' == $cmd[ 1 ] ) {
            $ok = getLog() ;
        }
        else if( '@@backroom' == $cmd[ 1 ] ) {
            d2w_putlog( LOG_INFO, 'RESP 200' ) ;
            $htmlBackroom = file_get_contents( 'inline/backroom.html' ) ;
            header( 'Content-Type: text/html' ) ;
            header( 'Content-Length: ' . strlen( $htmlBackroom ) ) ;
            print $htmlBackroom ;
            $ok = TRUE ;
        }
    } // $https

    if( !$ok ) {
        header( 'Location: https://www.drv.tw' . $requestUri, TRUE, 301 ) ;
        $ok = TRUE ;
    }
} // if( 'api.drv.tw' == $httpHost )

else if( '/index.html' == substr( $requestUri, -strlen( '/index.html' ) ) ) {
    d2w_putlog( LOG_INFO, 'RESP 301 drop trailing index.html' ) ;
    header( 'Location: ' . substr( $requestUri, 0, 
        strlen( $requestUri ) - strlen( 'index.html' ) ), TRUE ) ;
    header( 'Cache-Control: public, s-maxage=604800, max-age=604800' ) ;
    $ok = TRUE ;
}

else if( '-on.drv.tw' == substr( $httpHost, -strlen( '-on.drv.tw' ) ) ) {
    header( 'Location: https://' . str_replace( '-on.drv.tw', '.on.drv.tw', $httpHost ) 
        . $requestUri, TRUE, 301 ) ;
    header( 'Cache-Control: public, s-maxage=604800, max-age=604800' ) ;
    d2w_putlog( LOG_INFO, 'RESP 301 moved to .on.drv.tw' ) ;

    $ok = TRUE ;
}

else if( '.on.drv.tw' == substr( $httpHost, -strlen( '.on.drv.tw' ) ) ) {

    $siteName = substr( $httpHost, 0, strlen( $httpHost ) - strlen( '.on.drv.tw' ) ) ;
    
    if( isset( $_SERVER[ 'HTTP_UPGRADE_INSECURE_REQUESTS' ] )
        && '1' == $_SERVER[ 'HTTP_UPGRADE_INSECURE_REQUESTS' ]
        && ( 'GET' == $requestMethod || 'HEAD' == $requestMethod )
        && !$https ) {

        header( 'Location: https://' . $httpHost . $requestUri, TRUE, 307 ) ;
        header( 'Vary: Upgrade-Insecure-Requests' ) ;
        header( 'Cache-Control: public, s-maxage=604800, max-age=604800' ) ;
        d2w_putlog( LOG_INFO, 'RESP 307 upgraded' ) ;

        $ok = TRUE ;
    }
    else
        $ok = resolve( $siteName, $cmd ) ;
}

else if( 'cdn-of.drv.tw' == $httpHost || 'cdn2-of.drv.tw' == $httpHost  ) {
    if( '_guf' == $cmd[ 1 ] && 4 == count( $cmd ) ) {
        $siteName = $cmd[ 2 ] ;
        $idFile = $cmd[ 3 ] ;

        $siteInfo = getSiteInfo( $siteName ) ;
        if( $siteInfo && isset( $siteInfo->userId ) ) {
            $token = gdGetAccessToken( $siteInfo->userId ) ;
    
            header( 'Cache-Control: public, s-maxage=604800, max-age=604800' ) ;
            $ok = gdSendFile( $siteInfo->userId, $token, $idFile ) ;
            d2w_putlog( LOG_INFO, 'FILE _GUF sent ' . ( $ok ? 'OK': 'FAILED' ) ) ;    
        }
    }
}

else if( substr_count( $httpHost, '.' ) > 2 
    && '.drv.tw' == substr( $httpHost, -strlen( '.drv.tw' ) ) ) {
    header( 'Location: https://www.drv.tw/', TRUE ) ;
    d2w_putlog( LOG_INFO, 'RESP 302 home (subdomain depth)' ) ;
    $ok = TRUE ;
}

else {
    // Handle custom domain name DNS records here
    $siteName = NULL ;
    $names = dns_get_record( $httpHost, DNS_TXT ) ;
    //d2w_putlog( LOG_INFO, 'names ' . print_r( $names, TRUE ) ) ;
    if( FALSE !== $names && count( $names ) > 0 ) {
        for( $i = 0; $i < count( $names ); $i++ ) {
            $rec = $names[ $i ] ;
            if( 'TXT' == $rec[ 'type' ] 
                && 'DRVTW=' == substr( $rec[ 'txt' ], 0, strlen( 'DRVTW=' ) ) ) {

                $target = mb_strtolower( $rec[ 'txt' ] ) ;
                if( '.on.drv.tw' == substr( $target, -strlen( '.on.drv.tw' ) )
                    || '-on.drv.tw' == substr( $target, -strlen( '-on.drv.tw' ) ) )
                    
                    $siteName = substr( $target, strlen( 'DRVTW=' ), 
                        strlen( $target ) - strlen( 'DRVTW=' ) 
                        - strlen( '.on.drv.tw' ) ) ;
            }
        }
    }
    else {
        $names = dns_get_record( $httpHost, DNS_CNAME ) ;
        for( $i = 0; $i < count( $names ); $i++ ) {
            $rec = $names[ $i ] ;
            if( 'CNAME' == $rec[ 'type' ] ) {
                $target = mb_strtolower( $rec[ 'target' ] ) ;
                if( '.on.drv.tw' == substr( $target, -strlen( '.on.drv.tw' ) )
                    || '-on.drv.tw' == substr( $target, -strlen( '-on.drv.tw' ) ) )
                    
                    $siteName = substr( $target, 0, 
                        strlen( $target ) - strlen( '.on.drv.tw' ) ) ;
            }
        }
    }

    if( $siteName ) {
        array_splice( $cmd, 1, 0, $httpHost ) ;
        d2w_putlog( LOG_INFO, 'VIRT prefixing ' . $httpHost . ' with ' . $siteName ) ;
        $ok = resolve( $siteName, $cmd ) ;
    }
    else {
        $maxAge = 300 + mt_rand( 0, 600 ) ;
        header( 'Cache-Control: public, s-maxage=' . $maxAge . ', max-age=' . $maxAge ) ;
        header( 'Location: https://www.drv.tw/', TRUE ) ;
        d2w_putlog( LOG_INFO, 'RESP 302 home (unknown host "' . $httpHost . '")' ) ;
        $ok = TRUE ;
    }
}

if( !$ok ) {
    d2w_putlog( LOG_INFO, 'RESP 404' ) ;
    header( $_SERVER[ 'SERVER_PROTOCOL' ] . ' 404 Not Found', TRUE, 404 ) ;

    $page404 = file_get_contents( 'inline/404.html' ) ;
    if( FALSE === strpos( $requestUri, '/404.html' ) &&
        !( isset( $_SERVER[ 'HTTP_ACCEPT' ] ) && 
            FALSE === strpos( $_SERVER[ 'HTTP_ACCEPT' ], 'text/html' ) ) ) {

        $url404 = 'http' . ( $https ? 's' : '' ) . "://$httpHost/404.html" ;
        $opts = array( 
            'http' => array(
                'protocol_version' => 1.1,
                'header' => "Host: $httpHost\r\nConnection: close\r\n"
            )) ;
        $ctx = stream_context_create( $opts ) ;
        $custom404 = @file_get_contents( $url404, FALSE, $ctx ) ;

        if( FALSE !== $custom404 ) {
            d2w_putlog( LOG_INFO, 'CONF custom 404' ) ;
            $page404 = $custom404 ;
        }
        else
            d2w_putlog( LOG_INFO, 'CONF FAILED custom 404 @ ' . $url404 ) ;
    }
    header( 'Cache-Control: public, s-maxage=604800, max-age=604800' ) ;
    header( 'Content-Type: text/html' ) ;
    header( 'Content-Length: ' . strlen( $page404 ) ) ;
    print $page404 ;
}

$usElapsed = microtime( TRUE ) - $usStart ;
d2w_putlog( LOG_INFO, 'TIME ' . str_repeat( 'X', $usElapsed * 5 ) . ' '
    . number_format( $usElapsed, 3 ) ) ;
exit ;

function time_hash( $offset = 0 ) {
    return sha1( floor( time() / 60 / 60 ) + $offset + 919 ) ; // Change hash every 60 min
}

function sendAuthCode( $site, $email ) {

    global $httpOrigin, $blacklist_email, $sesSmtpUser, $sesSmtpPassword, $smtpPassword ;

    $res = array(
        'site' => $site,
        'email' => $email
    ) ;

    $tsLastSent = getLastAuthCodeTimestamp( $site ) ;

    $sWaitTime = 0 ;

    if( $tsLastSent != NULL ) 
        $sWaitTime = 60 - ( time() - $tsLastSent ) ;

    $bEmailBlocked = false ;
    foreach( $blacklist_email as $bademail ) {
        if( FALSE !== strpos( $email, $bademail ) ) {
            $bEmailBlocked = true ;
            break ;
        }
    }

    if( $sWaitTime > 0 ) {
        $res['tip'] = "Wait $sWaitTime seconds before sending another code." ;
        $res['error'] = 'Wait' ;
        d2w_putlog( LOG_WARNING, 'SITEAUTH warn too fast' ) ;
    }
    else if( $bEmailBlocked ) {
        $res['tip'] = "Please provide an organizational (school, company, etc.) email." ;
        $res['error'] = 'Email blocked' ;
        d2w_putlog( LOG_WARNING, 'SITEAUTH warn blocked' ) ;
    }
    else if( preg_match('/@(gmail\.|live\.|outlook\.)$/i', $email) ) {
        $res['tip'] = "Please provide an organizational (school, company, etc.) email." ;
        $res['error'] = 'Email not accepted' ;
        d2w_putlog( LOG_WARNING, 'SITEAUTH warn unacceptable' ) ;
    }
    else if(!($atpos = strpos($email, '@') || !dns_get_mx(substr($email, $atpos + 1, $hosts)))) {
        $res['tip'] = 'Unable to send to the email address. Please check your spelling.' ;
        $res['error'] = 'Email not reachable' ;
        d2w_putlog( LOG_WARNING, 'SITEAUTH warn unreachable' ) ;
    }
    else
    {
        $code = sprintf( '%06d', mt_rand(0, 999999) ) ;
        setSiteAuthCode( $site, $code, $email ) ;
    
        $mailer = new PHPMailer() ;

        $mailer->isSMTP() ;
        // $mailer->SMTPDebug = SMTP::DEBUG_SERVER;
        $mailer->Host = 'email-smtp.us-east-1.amazonaws.com' ;
        $mailer->SMTPAuth = true ;
        $mailer->Username = $sesSmtpUser ;
        $mailer->Password = $sesSmtpPassword ;
        $mailer->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS ;
        $mailer->Port = 587 ;

        $mailer->setFrom('no-reply@drv.tw', 'DriveToWeb No-Reply') ;
        $mailer->addAddress($email) ;
                
        $mailer->isHTML( true ) ;
        $mailer->Subject = 'DriveToWeb authentication code';
        $mailer->Body    = "<b>$code</b> is your site authentication code. Valid for 15 minutes only.<br/>"
            . 'If you did not request it, you may ignore this safely.' ;
        $mailer->AltBody = "\"$code\" is your site authentication code. Valid for 15 minutes only.\n"
            . 'If you did not request it, you may ignore this safely.' ;
        
        try {
            $mailer->send();    
        } 
        catch( Exception $e ) {
            $res['error'] = 'Internal error: ' . $mailer->ErrorInfo ;
            d2w_putlog( LOG_WARNING, 'SITEAUTH err ' . $mailer->ErrorInfo ) ;
        }    
    
        $res['success'] = true ;
    }

    $body = json_encode( $res ) ;
    header( 'Access-Control-Allow-Origin: ' . $httpOrigin ) ;
    header( 'Content-Length: ' . strlen( $body ) ) ;
    header( 'Content-Type: application/json' ) ;
    header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' ) ;
    header( 'Pragma: no-cache' ) ;
    print $body ;
    d2w_putlog( LOG_INFO, "SITEAUTH sent for $site" . ( isset($res['error']) ? ' E ' . $res['error'] : '' ) ) ;

    return true ;
}

function checkAuthCode( $site, $code, $url ) {

    if( checkSiteAuthCode( $site, $code ) ) {        
        setSiteAuthenticate( $site, true ) ;
        d2w_putlog( LOG_INFO, 'SITEAUTH validated ' . $site ) ;
    }

    header( "Location: $url", TRUE, 302 ) ;
    header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' ) ;
    header( 'Pragma: no-cache' ) ;

    return true ;
}

/***
 * reportAbuse
 * 
 * $params['url'] required, "$URL" OR "$DOMAIN"
 * $params['attack_type'] required, "$ATTACK_TYPE"
 * $params['description'] "This attack targets $BRAND, more information can be found at $INCIDENT_REPORT_LINK"
 * $params['date'] "$DATE"
 * $params['target_brand'] "$BRAND"
 * $params['screenshot_url'] "$SCREENSHOT_URL"
 * 
 * Returns TRUE if handled
 */
function reportAbuse( $params ) {

    global $apiTokens ;

    $bHandled = TRUE ;
    $error = NULL ;
    $res = array() ;

    $apiUser = NULL ;
    $authHeader = NULL ;
    $auth = NULL ;
    if( isset($_SERVER['HTTP_AUTHORIZATION']) ) {
        $authHeader = trim($_SERVER["HTTP_AUTHORIZATION"]) ;
        if( preg_match('/Bearer\s(\S+)/', $authHeader, $matches) )
            $auth = $matches[1] ;
    }

    foreach( array_keys( $apiTokens ) as $user ) {
        if( $auth === $apiTokens[$user] ) {
            $apiUser = $user ;
            break ;
        }
    }
    if( $apiUser ) {
        if( !(isset($params['url']) || isset($params['attack_type']) ) )
            $res['error'] = "ERR_INCOMPLETE_REPORT" ;
        else {
            $abuseId = addAbuseReport( $apiUser, $params ) ;
            if( !empty( $abuseId ) )
                $res['reportId'] = $abuseId ;
            else
                $res['error'] = "ERR_FAILED" ;    
        }
    }
    else {
        $res['error'] = "ERR_AUTH_FAILED" ;
        $res['gotToken'] = $auth ;
    }

    $body = json_encode( $res ) ;
    header( 'Content-Length: ' . strlen( $body ) ) ;
    header( 'Content-Type: application/json' ) ;
    header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' ) ;
    header( 'Pragma: no-cache' ) ;
    print $body ;
    d2w_putlog( LOG_INFO, "API reportAbuse done" ) ;

    return $bHandled ;
}

function resolve( $siteName, $cmd ) {

    global $httpNoCache ;

    $ok = FALSE ;
    $siteInfo = getSiteInfo( $siteName ) ;

    if( $siteInfo && isset( $siteInfo->userId ) && isset( $siteInfo->service ) 
        && isset( $siteInfo->root ) ) {

        if( 'd2w_sw.js' === $cmd[ count( $cmd ) - 1 ] ) {
            // Make d2w_sw.js appear wherever it is needed (folder of requesting HTML)
            $fn = 'inline/d2w_sw.js' ;
            $stat = stat( $fn ) ;
            $dtLastModified = new DateTime() ;
            $dtLastModified->setTimestamp( $stat[ 'mtime' ] ) ;

            $ok = sendContent( 'file', $fn, 'application/javascript', $stat[ 'size' ], 
                NULL, $dtLastModified, $siteInfo->userId ) ;
        }
        else {
            $userId = $siteInfo->userId ;
            $service = $siteInfo->service ;
            $root = trim( $siteInfo->root, '/' ) ;
            $rootSegments = explode( '/', $root ) ;
            $bAuthenticated = true ; // Remove need to authenticate: isset( $siteInfo->bAuthenticated ) && $siteInfo->bAuthenticated ;
    
            if( 'gd' == $service ) {
                $token = gdGetAccessToken( $userId ) ;
    
                if( $token ) {
                    $path = array() ;
                    for( $i = 0; $i < count( $rootSegments ); $i++ )
                        if( $rootSegments[ $i ] )
                            array_push( $path, $rootSegments[ $i ] ) ;
                    for( $i = 1; $i < count( $cmd ); $i++ )
                        if( $i == count( $cmd ) - 1 && '' == $cmd[ $i ] )
                            array_push( $path, 'index.html' ) ;
                        else
                            array_push( $path, $cmd[ $i ] ) ;
        
                    // Invalidate cache if requested so
                    if( $httpNoCache )
                        gdInvalidateCache( $userId ) ;
        
                    $ok = gdNavigate( $userId, $token, $path, $siteName, $bAuthenticated ) ;
                }
            }
            else if( 'od' == $service ) {
                $token = odGetAccessToken( $userId ) ;
    
                if( $token ) {
                    $path = '' ;
                    for( $i = 0; $i < count( $rootSegments ); $i++ )
                        if( $rootSegments[ $i ] )
                            $path .= '/' . $rootSegments[ $i ] ;
                    for( $i = 1; $i < count( $cmd ); $i++ )
                        if( $i == count( $cmd ) - 1 && '' == $cmd[ $i ] )
                            $path .= '/index.html' ;
                        else
                            $path .= '/' . $cmd[ $i ] ;
        
                    $ok = odNavigate( $userId, $token, $path, $siteName, $bAuthenticated ) ;
                }
            }    
        }
    }
    return $ok ;
}

function gdGetOauthUrl( $username, $state ) {
    global $gdClientId ;

    $res = 'https://accounts.google.com/o/oauth2/v2/auth'
        . '?scope=' . urlencode( 'https://www.googleapis.com/auth/drive' ) 
        . '&response_type=code'
        . '&client_id=' . urlencode( $gdClientId )
        . '&redirect_uri=' . urlencode( 'https://api.drv.tw/.a/gd/' )
        . '&access_type=offline'
        . '&prompt=consent'
        . '&state=' . urlencode( $state ) ;

    if( $username )
        $res .= '&login_hint=' . urlencode( $username ) ;

    return $res ;
}

function odGetOauthUrl( $username, $state ) {
    global $odClientId ;

    $res = 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize'
        . '?scope=' . urlencode( 'User.Read Files.ReadWrite.All offline_access' ) 
        . '&client_id=' . urlencode( $odClientId )
        . '&response_type=code'
        . '&redirect_uri=' . urlencode( 'https://api.drv.tw/.a/od/' )
        . '&prompt=consent'
        . '&state=' . urlencode( $state ) ;

    if( $username )
        $res .= '&login_hint=' . urlencode( $username ) ;

    return $res ;
}

function gdGetUserInfo( $accessToken ) {
    $user = FALSE ;

    $url = 'https://www.googleapis.com/drive/v3/about?'
        . 'fields=user(displayName%2CemailAddress)' ;

    $opts = array( 'http' => array (
        'method' => 'GET',
        'header' => 'Authorization: Bearer ' . $accessToken
    ) ) ;
    $context = stream_context_create( $opts ) ;
    $result = @file_get_contents( $url, FALSE, $context ) ;

    if( $result ) {
        $userInfo = json_decode( $result ) ;
        $user = array(
            'displayName' => $userInfo->user->displayName,
            'userName'    => $userInfo->user->emailAddress
        ) ;
    }

    return $user ;
}

function odGetUserInfo( $accessToken ) {
    $user = FALSE ;

    $url = 'https://graph.microsoft.com/v1.0/me' ;

    $opts = array( 'http' => array (
        'method' => 'GET',
        'header' => 'Authorization: Bearer ' . $accessToken
    ) ) ;
    $context = stream_context_create( $opts ) ;
    $result = @file_get_contents( $url, FALSE, $context ) ;

    if( $result ) {
        $userInfo = json_decode( $result ) ;
        $user = array(
            'displayName' => $userInfo->displayName,
            'userName'    => $userInfo->userPrincipalName
        ) ;
    }

    return $user ;
}

function gdSetupFromAuthCode( $code, $state ) {
    global $gdClientId ;
    global $gdClientSecret ;

    $url = 'https://www.googleapis.com/oauth2/v4/token' ;
    $data = array( 
        'code'          => $code,
        'client_id'     => $gdClientId,
        'client_secret' => $gdClientSecret,
        'redirect_uri'  => 'https://api.drv.tw/.a/gd/',
        'grant_type'    => 'authorization_code'
    ) ;

    $options = array( 'http' => array (
        'header'  => "Content-type: application/x-www-form-urlencoded; charset=utf-8\r\n",
        'method'  => 'POST',
        'content' => http_build_query( $data )
    ) ) ;
    $context = stream_context_create( $options ) ;
    $jsonTokens = @file_get_contents( $url, FALSE, $context ) ;

    $result = FALSE ;
    if( $jsonTokens ) {
        $tokens = json_decode( $jsonTokens ) ;
        $user = gdGetUserInfo( $tokens->access_token ) ;

        if( $user ) {
            setUserInfo( $user ) ;
            d2w_putlog( LOG_INFO, 'NEWU user ' . $user[ 'userName' ] ) ;
            $userId = getUserIdFromName( $user[ 'userName' ] ) ;

            if( !getSiteName( $userId, 'gd' ) )
                setSiteInfo( NULL, $userId, 'gd', '/' ) ;

            if( isset( $tokens->refresh_token ) )
                setRefreshToken( $userId, 'gd', $tokens->refresh_token ) ;
            
            setAccessToken( $userId, 'gd', $tokens->access_token, 
                $tokens->token_type, time() + $tokens->expires_in ) ;

            $urlTail = '' ;
            $iTail = strpos( $state, '/', 1 ) ; // Find the 2nd '/'
            if( $iTail )
                $urlTail = substr( $state, $iTail ) ;

            $result = 'https://api.drv.tw/~' . $user[ 'userName' ] . $urlTail ;
        }
        else
            d2w_putlog( LOG_ERR, 'NEWU ERR get user info failed' ) ;
    }
    else {
        // TODO: handle error in case request failed (oauth hacked?)
        d2w_putlog( LOG_ERR, 'NEWU ERR no auth tokens' ) ;
    }

    return $result ;
}

function odSetupFromAuthCode( $code, $state ) {
    global $odClientId ;
    global $odClientSecret ;

    $url = 'https://login.microsoftonline.com/common/oauth2/v2.0/token' ;
    $data = array( 
        'code'          => $code,
        'client_id'     => $odClientId,
        'client_secret' => $odClientSecret,
        'redirect_uri'  => 'https://api.drv.tw/.a/od/',
        'grant_type'    => 'authorization_code'
    ) ;

    $options = array( 'http' => array (
        'header'  => "Content-type: application/x-www-form-urlencoded; charset=utf-8\r\n",
        'method'  => 'POST',
        'content' => http_build_query( $data )
    ) ) ;
    $context = stream_context_create( $options ) ;
    $jsonTokens = file_get_contents( $url, FALSE, $context ) ;
    //d print_r( $jsonTokens ) ;

    $result = FALSE ;
    if( $jsonTokens ) {
        $tokens = json_decode( $jsonTokens ) ;
        $user = odGetUserInfo( $tokens->access_token ) ;

        if( $user ) {
            setUserInfo( $user ) ;
            $userId = getUserIdFromName( $user[ 'userName' ] ) ;

            if( !getSiteName( $userId, 'od' ) )
                setSiteInfo( NULL, $userId, 'od', '/' ) ;

            if( $tokens->refresh_token )
                setRefreshToken( $userId, 'od', $tokens->refresh_token ) ;
            
            setAccessToken( $userId, 'od', $tokens->access_token, 
                $tokens->token_type, time() + $tokens->expires_in ) ;

            $urlTail = '' ;
            $iTail = strpos( $state, '/', 1 ) ; // Find the 2nd '/'
            if( $iTail )
                $urlTail = substr( $state, $iTail ) ;

            $result = 'https://api.drv.tw/~' . $user[ 'userName' ] . $urlTail ;
        }
    }
    else {
        // TODO: handle error in case request failed (oauth hacked?)
    }

    return $result ;
}

function gdGetAccessToken( $userId ) {
    global $gdClientId ;
    global $gdClientSecret ;

    $result = getAccessToken( $userId, 'gd' ) ;

    if( !$result ) {
        $refreshToken = getRefreshToken( $userId, 'gd' ) ;

        if( $refreshToken ) {
            $url = 'https://www.googleapis.com/oauth2/v4/token' ;
            $data = array( 
                'refresh_token' => $refreshToken,
                'client_id'     => $gdClientId,
                'client_secret' => $gdClientSecret,
                'grant_type'    => 'refresh_token'
            ) ;

            $options = array( 'http' => array (
                'header'  => "Content-type: application/x-www-form-urlencoded; charset=utf-8\r\n",
                'method'  => 'POST',
                'content' => http_build_query( $data )
            ) ) ;
            $context = stream_context_create( $options ) ;
            $jsonTokens = @file_get_contents( $url, FALSE, $context ) ;

            if( $jsonTokens ) {
                $tokens = json_decode( $jsonTokens ) ;

                setAccessToken( $userId, 'gd', $tokens->access_token, 
                    $tokens->token_type, time() + $tokens->expires_in ) ;

                $result = getAccessToken( $userId, 'gd' ) ;
            }
        }
        else {
            d2w_putlog( LOG_ERR, 'AUTH:err cannot get refresh token' ) ;
            $username = getUserNameFromId( $userId, 'gd' ) ;
            if( $username )
                header( "Location: https://api.drv.tw/~{$username}/gd/?a=admin", TRUE, 301 ) ;
            else
                d2w_putlog( LOG_ERR, 'AUTH:err unknown user ID' ) ;
        }
    }

    return $result ;
}

function odGetAccessToken( $userId ) {
    global $odClientId ;
    global $odClientSecret ;

    $result = getAccessToken( $userId, 'od' ) ;

    if( !$result ) {
        $refreshToken = getRefreshToken( $userId, 'od' ) ;

        if( $refreshToken ) {
            $url = 'https://login.microsoftonline.com/common/oauth2/v2.0/token' ;
            $data = array( 
                'refresh_token' => $refreshToken,
                'client_id'     => $odClientId,
                'client_secret' => $odClientSecret,
                'redirect_uri'  => 'https://api.drv.tw/.a/od/',
                'grant_type'    => 'refresh_token'
            ) ;

            $options = array( 'http' => array (
                'header'  => "Content-type: application/x-www-form-urlencoded; charset=utf-8\r\n",
                'method'  => 'POST',
                'content' => http_build_query( $data )
            ) ) ;
            $context = stream_context_create( $options ) ;
            $jsonTokens = @file_get_contents( $url, FALSE, $context ) ;

            if( !$jsonTokens ) {
                d2w_putlog( LOG_INFO, 'CPAT fallback to Live API for token' ) ;
                $url = 'https://login.live.com/oauth20_token.srf' ;
                $jsonTokens = @file_get_contents( $url, FALSE, $context ) ;
            }

            if( $jsonTokens ) {
                $tokens = json_decode( $jsonTokens ) ;

                setAccessToken( $userId, 'od', $tokens->access_token, 
                    $tokens->token_type, time() + $tokens->expires_in ) ;

                $result = getAccessToken( $userId, 'od' ) ;
            }
        }
        else
            d2w_putlog( LOG_ERR, 'AUTH:err cannot get refresh token' ) ;
    }

    return $result ;
}





function gdGetFile( $userId, $token, $idFile, $cAttempts = 0, $cacheVersion = NULL ) {
    $result = FALSE ;

    if( $cAttempts > 5 ) {
        d2w_putlog( LOG_ERR, 'BACKOUT u=' . $userId . ', f=' . $idFile ) ;
        return FALSE ;
    }

    $url = 'https://www.googleapis.com/drive/v3/files/'
        . $idFile . '?fields=size%2CmimeType%2CmodifiedTime%2CheadRevisionId' ;

    [ $response_header, $response_body ]
        = gdCallWithCache( $userId, $token, $url, $cAttempts, $cacheVersion ) ;

    $matches = array() ;
    if( $response_header && preg_match( '#HTTP/\d+.\d+ (\d+)#', $response_header[ 0 ], $matches ) ) {
        $http_response_code = $matches[ 1 ] ;

        if( '200' != $http_response_code ) {
            // Error handling
            if( '5' == $http_response_code[ 0 ] ) {
                // Server error. Re-try
                d2w_putlog( LOG_WARNING, 'RETRY on gdGetFile ' . $http_response_code ) ;
                $result = gdGetFile( $userId, $token, $idFile, ++$cAttempts, 
                    $cacheVersion ) ;
            }
        }
        else {
            $file = json_decode( $response_body ) ;
    
            $url = 'https://www.googleapis.com/drive/v3/files/'
                . $idFile . '?alt=media' ;
            $opts = array( 'http' => array (
                'method' => 'GET',
                'header' => 'Authorization: Bearer ' . $token[ 'token' ]
            ) ) ;
            $context = stream_context_create( $opts ) ;
            $result = array(
                'mimeType' => $file->mimeType,
                'size' => $file->size,
                'content' => @file_get_contents( $url, FALSE, $context )
            ) ;
    
            if( FALSE === $result[ 'content' ] ) {
                $http_response_code = NULL ;
                $responseHeader = $http_response_header ;
    
                if( $responseHeader && isset( $responseHeader[ 0 ] ) ) {
                    $matches = array() ;
                    preg_match( '#HTTP/\d+.\d+ (\d+)#', $http_response_header[ 0 ], $matches ) ;
                    $http_response_code = $matches[1] ;                    
                }
        
                if( !$http_response_code || '5' == $http_response_code[ 0 ] ) {
                    d2w_putlog( LOG_WARNING, 'RETRY on webContentLink failed to load: ' . $http_response_code ) ;
    
                    $result = gdGetFile( $userId, $token, $idFile, ++$cAttempts, 
                        $cacheVersion ) ;    
                }
                else if( '2' != $http_response_code[ 0 ] )
                    d2w_putlog( LOG_WARNING, 'ERROR gdGetFile: ' . $http_response_code ) ;
            }
        }    
    }

    return $result ;
}

function gdSendFile( $userId, $token, $idFile ) {
    $ok = FALSE ;

    $result = gdGetFile( $userId, $token, $idFile ) ;
    if( FALSE !== $result ) {
        header( 'Content-Type: ' . $result[ 'mimeType' ] ) ;
        header( 'Content-Length: ' . $result[ 'size' ] ) ;
        d2w_putlog( LOG_INFO, 'FILE to send: type ' . $result[ 'mimeType' ] 
            . ', size ' . $result[ 'size' ] ) ;

        print( $result[ 'content' ] ) ;
        $ok = TRUE ;
    }

    return $ok ;
}

function gdUnlock( $userId, $token, $idFile, $bPublic = FALSE ) {
    $ok = FALSE ;

    $url = 'https://www.googleapis.com/drive/v3/files/'
        . $idFile . '/permissions' ;

    $headers = array( 
        'Authorization: Bearer ' . $token[ 'token' ],
        'Content-Type: application/json'
    ) ;
    $postdata = '{"role":"reader","type":"anyone","allowFileDiscovery":' 
        . ( $bPublic ? 'true' : 'false' ) . '}' ;

    $ch = curl_init( $url ) ;
    curl_setopt( $ch, CURLOPT_POST, TRUE ) ;
    curl_setopt( $ch, CURLOPT_HTTPHEADER, $headers ) ;
    curl_setopt( $ch, CURLOPT_POSTFIELDS, $postdata ) ;
    curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, TRUE ) ;
    curl_setopt( $ch, CURLOPT_RETURNTRANSFER, TRUE ) ;

    $resPerm = curl_exec( $ch ) ;
    curl_close( $ch ) ;

    if( $resPerm ) {
        $url = 'https://www.googleapis.com/drive/v3/files/' . $idFile ;

        $headers = array( 
            'Authorization: Bearer ' . $token[ 'token' ],
            'Content-Type: application/json'
        ) ;
        $postdata = '{"copyRequiresWriterPermission":"false"}' ;
    
        $ch = curl_init( $url ) ;
        curl_setopt( $ch, CURLOPT_CUSTOMREQUEST, 'PATCH' ) ;
        curl_setopt( $ch, CURLOPT_HTTPHEADER, $headers ) ;
        curl_setopt( $ch, CURLOPT_POSTFIELDS, $postdata ) ;
        curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, TRUE ) ;
        curl_setopt( $ch, CURLOPT_RETURNTRANSFER, TRUE ) ;
    
        $resCopy = curl_exec( $ch ) ;
        curl_close( $ch ) ;
    
        if( $resCopy ) {
            header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' ) ;
            header( 'Pragma: no-cache' ) ;
            print( $resPerm . ' ' . $resCopy ) ;
            $ok = TRUE ;
        }
    }

    return $ok ;
}

function gdLock( $userId, $token, $idFile ) {
    $ok = FALSE ;

    $url = 'https://www.googleapis.com/drive/v3/files/'
        . $idFile . '/permissions/anyoneWithLink' ;
    
    $headers = array( 'Authorization: Bearer ' . $token[ 'token' ] ) ;

    $ch = curl_init( $url ) ;
    curl_setopt( $ch, CURLOPT_CUSTOMREQUEST, 'DELETE' ) ;
    curl_setopt( $ch, CURLOPT_HTTPHEADER, $headers ) ;
    curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, 1 ) ;

    $result = curl_exec( $ch ) ;
    $httpCode = curl_getinfo( $ch, CURLINFO_HTTP_CODE ) ;
    curl_close( $ch ) ;

    if( $httpCode ) {
        header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' ) ;
        header( 'Pragma: no-cache' ) ;
        print( $httpCode ) ;
        $ok = TRUE ;
    }

    return $ok ;
}

function gdDuplicate( $userId, $token, $idFile ) {
    $ok = FALSE ;

    $url = 'https://www.googleapis.com/drive/v3/files/'
        . $idFile . '/copy' ;

    $headers = array( 
        'Authorization: Bearer ' . $token[ 'token' ],
        'Content-Type: application/json'
    ) ;
    $postdata = '{}';

    $ch = curl_init( $url ) ;
    curl_setopt( $ch, CURLOPT_POST, TRUE ) ;
    curl_setopt( $ch, CURLOPT_HTTPHEADER, $headers ) ;
    curl_setopt( $ch, CURLOPT_POSTFIELDS, $postdata ) ;
    curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, TRUE ) ;
    curl_setopt( $ch, CURLOPT_RETURNTRANSFER, TRUE ) ;

    $result = curl_exec( $ch ) ;
    curl_close( $ch ) ;

    if( $result ) {
        header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' ) ;
        header( 'Pragma: no-cache' ) ;
        print( $result ) ;
        $ok = TRUE ;
    }

    return $ok ;
}

function gdDelete( $userId, $token, $idFile ) {
    $ok = FALSE ;

    $url = 'https://www.googleapis.com/drive/v3/files/' . $idFile ;

    $headers = array( 
        'Authorization: Bearer ' . $token[ 'token' ],
        'Content-Type: application/json'
    ) ;

    $ch = curl_init( $url ) ;
    curl_setopt( $ch, CURLOPT_CUSTOMREQUEST, "DELETE" ) ;
    curl_setopt( $ch, CURLOPT_HTTPHEADER, $headers ) ;
    curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, 1 ) ;

    $result = curl_exec( $ch ) ;
    $httpCode = curl_getinfo( $ch, CURLINFO_HTTP_CODE ) ;
    curl_close( $ch ) ;

    if( $httpCode ) {
        header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' ) ;
        header( 'Pragma: no-cache' ) ;
        print( $httpCode ) ;
        $ok = TRUE ;
    }

    return $ok ;
}

function gdMakeCache( $userId, $token, $idParent ) {
    $ok = FALSE ;

    $url = 'https://www.googleapis.com/drive/v3/files?ignoreDefaultVisibility=true' ;

    $headers = array( 
        'Authorization: Bearer ' . $token[ 'token' ],
        'Content-Type: application/json'
    ) ;
    $postdata = '{"name":".cache","description":"Temporary cache may be safely removed","parents":["' 
        . $idParent . '"],"mimeType":"application/vnd.google-apps.folder"}' ;

    $ch = curl_init( $url ) ;
    curl_setopt( $ch, CURLOPT_POST, TRUE ) ;
    curl_setopt( $ch, CURLOPT_HTTPHEADER, $headers ) ;
    curl_setopt( $ch, CURLOPT_POSTFIELDS, $postdata ) ;
    curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, TRUE ) ;
    curl_setopt( $ch, CURLOPT_RETURNTRANSFER, TRUE ) ;

    $result = curl_exec( $ch ) ;
    curl_close( $ch ) ;

    if( $result ) {
        header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' ) ;
        header( 'Pragma: no-cache' ) ;
        print( $result ) ;

        $res = json_decode( $result ) ;
        
        if( $res && $res->id ) {
            $idFile = $res->id ;

            $url = 'https://www.googleapis.com/drive/v3/files/' . $idFile . '/permissions' ;
        
            $headers = array( 
                'Authorization: Bearer ' . $token[ 'token' ],
                'Content-Type: application/json'
            ) ;
            $postdata = '{"role":"writer","type":"anyone","allowFileDiscovery":false}' ;
        
            $ch = curl_init( $url ) ;
            curl_setopt( $ch, CURLOPT_POST, TRUE ) ;
            curl_setopt( $ch, CURLOPT_HTTPHEADER, $headers ) ;
            curl_setopt( $ch, CURLOPT_POSTFIELDS, $postdata ) ;
            curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, TRUE ) ;
            curl_setopt( $ch, CURLOPT_RETURNTRANSFER, TRUE ) ;
        
            $result = curl_exec( $ch ) ;
            curl_close( $ch ) ;

            print( $result ) ;

            $ok = TRUE ;
        }
    }

    return $ok ;
}





function gdInvalidateCache( $userId ) {
    $db = openDb() ;
    $bulk = new MongoDB\Driver\BulkWrite() ;
    $bulk->delete( [
        'userId'  => new MongoDB\BSON\ObjectID( $userId )
    ] ) ;
    $db['cache']->executeBulkWrite( 'wwwdrv.cache_gd', $bulk ) ;

    d2w_putlog( LOG_INFO, 'CACH:invd user ' . $userId ) ;
}

function gdUpdateCacheVersion( $userId, $token, $cAttempts = 0 ) {

    $cacheVersion = NULL ;
    $startPageToken = NULL ;

    $url = 'https://www.googleapis.com/drive/v3/changes/startPageToken?'
        . 'fields=startPageToken' ;

    // Try to get the most recently cached startPageToken, and determine if
    // it needs updating
    $urlHash = sha1( $url ) ;
    $db = openDb() ;

    // When 'version' is null, 'result' is used to store the cached startPageToken
    $filter = [ 
        'userId'  => new MongoDB\BSON\ObjectID( $userId ),
        'version' => NULL,
        'urlHash' => $urlHash 
    ] ;
    $options = [ 'projection' => [ 'result' => 1 ] ] ;
    $query = new MongoDB\Driver\Query( $filter, $options ) ;
    $recs = $db['cache']->executeQuery( 'wwwdrv.cache_gd', $query )->toArray() ;

    $cached = NULL ; 
    if( count( $recs ) > 0 )
        $cached = $recs[ 0 ] ;
    
    if( $cached && isset( $cached->result ) ) {
        $startPageToken = $cached->result ;
        $tsCached = $cached->_id->getTimestamp() ;
        $sAge = time() - $tsCached ;

        // Use cached version if it's only a few seconds old
        // Or some of the time if it's slightly older
        if( $startPageToken
            && ( ( $sAge < 6 ) || ( $sAge < 120 && mt_rand( 1, 4 ) != 1 ) ) )
            $cacheVersion = $startPageToken ;
        else
            d2w_putlog( LOG_INFO, 'CACH:chkv @ age ' . $sAge ) ;
    }

    // If not, ask drive for the latest cacheVersion
    if( !$cacheVersion ) {

        // Exponential back-off
        $usDelay = ( pow( 2, $cAttempts ) - 1 ) * mt_rand( 0, 2000000 ) ; 
        usleep( $usDelay ) ;

        $opts = array( 'http' => array (
            'method' => 'GET',
            'header' => 'Authorization: Bearer ' . $token[ 'token' ]
        ) ) ;
        $context = stream_context_create( $opts ) ;
        $result = @file_get_contents( $url, FALSE, $context ) ;

        if( $result ) {
            $res = json_decode( $result ) ;

            // And clear all cache entries out of date
            if( $res && isset( $res->startPageToken ) ) {
                $cacheVersion = $res->startPageToken ;
                $bulk = new MongoDB\Driver\BulkWrite() ;

                // FIRST Remove all cache entries not current
                $bulk->delete( [
                    'userId'  => new MongoDB\BSON\ObjectID( $userId ),
                    'version' => [ '$ne' => $cacheVersion ]
                ] ) ;
                // THEN record current cache version (startPageToken)
                $bulk->insert( [
                    'userId'  => new MongoDB\BSON\ObjectID( $userId ),
                    'version' => NULL,
                    'urlHash' => $urlHash,
                    'result'  => $cacheVersion
                ] ) ;
                $db['cache']->executeBulkWrite( 'wwwdrv.cache_gd', $bulk ) ;
            }
        }
        else {
            // Return NULL and let caller handle re-try
            d2w_putlog( LOG_WARNING, 'CACH:fail startPageToken failed to update #' 
                . ( $cAttempts + 1 ) . ', prev=' . $startPageToken ) ;

            if( $cAttempts < 5 )
                $cacheVersion = gdUpdateCacheVersion( $userId, $token, $cAttempts + 1 ) ;
        }
    }

    return $cacheVersion ;
}

function gdCallWithCache( $userId, $token, $url, $cAttempts = 0, $cacheVersion = NULL ) {
    $responseHeader = NULL ;
    $responseBody = NULL ;
    $urlHash = sha1( $url ) ;

    $cached = NULL ;

    if( !$cacheVersion )
        $cacheVersion = gdUpdateCacheVersion( $userId, $token ) ;

    if( $cacheVersion ) {
        $db = openDb() ;
        $filter = [ 
            'userId'  => new MongoDB\BSON\ObjectID( $userId ),
            'version' => $cacheVersion,
            'urlHash' => $urlHash 
        ] ;
        $options = [ 'projection' => 
            [ 'responseHeader' => 1, 'responseBody' => 1 ] ] ;
        $query = new MongoDB\Driver\Query( $filter, $options ) ;
        $recs = $db['cache']->executeQuery( 'wwwdrv.cache_gd', $query )->toArray() ;

        if( count( $recs ) > 0 )
            $cached = $recs[ 0 ] ;
    }

    if( $cached && isset( $cached->responseHeader ) && isset( $cached->responseBody ) ) {
        // Cache hit
        //d2w_putlog( LOG_INFO, 'CACH:hit' ) ;
        $responseHeader = $cached->responseHeader ;
        $responseBody = $cached->responseBody ;
    }
    else {
        // Cache miss
        d2w_putlog( LOG_INFO, 'CACH:miss' ) ;

        // Exponential back-off
        if( $cAttempts > 0 )
            d2w_putlog( LOG_INFO, 'CALL:rtry #' . $cAttempts . ', ' . $url ) ;
        $usDelay = ( pow( 2, $cAttempts ) - 1 ) * mt_rand( 0, 2000000 ) ; 
        usleep( $usDelay ) ;
    
        $opts = array( 'http' => array (
            'method'        => 'GET',
            'header'        => 'Authorization: Bearer ' . $token[ 'token' ],
            'ignore_errors' => true
        ) ) ;
        $context = stream_context_create( $opts ) ;
        $result = @file_get_contents( $url, FALSE, $context ) ;

        if( FALSE === $result )
            d2w_putlog( LOG_WARNING, 'CALL:fail ' . $url ) ;
        else {
            $responseHeader = $http_response_header ;
            $responseBody = $result ; 
    
            $matches = array() ;
            preg_match( '#HTTP/\d+.\d+ (\d+)#', $http_response_header[0], $matches ) ;
            $http_response_code = $matches[1] ;

            if( in_array( $http_response_code[0], array( '2', '3' ) ) ) {
                if( 'NOCACHE' === $cacheVersion )
                    $cacheVersion = gdUpdateCacheVersion( $userId, $token ) ;

                if( $cacheVersion ) {
                    // Update cache if success
                    $bulk = new MongoDB\Driver\BulkWrite() ;
                    $bulk->insert( [
                        'userId'  => new MongoDB\BSON\ObjectID( $userId ),
                        'version' => $cacheVersion,
                        'urlHash' => $urlHash,
                        'responseHeader' => $responseHeader,
                        'responseBody'  => $responseBody
                    ] ) ;
                    $db['cache']->executeBulkWrite( 'wwwdrv.cache_gd', $bulk ) ;
                }
            }
            else {
                d2w_putlog( LOG_WARNING, 'CALL:err HTTP ' . $http_response_code ) ;

                if( '404' !== $http_response_code ) {
                    $res = json_decode( $responseBody ) ;
                    if( isset( $res->error ) ) {
                        if( isset( $res->error->errors ) && count( $res->error->errors ) > 0 ) {
            
                            $errorDomain = $res->error->errors[ 0 ]->domain ;
                            $errorReason = $res->error->errors[ 0 ]->reason ;
            
                            if( 'usageLimits' == $errorDomain )
                                return gdCallWithCache( $userId, $token, $url, ++$cAttempts, $cacheVersion ) ;
            
                            else if( 'authError' == $errorReason ) {
                                invalidateUserTokens( $userId, 'gd' ) ;
                                d2w_putlog( LOG_WARNING, 'CALL:err invalidated u=' . $userId ) ;
                            }
                            else {
                                d2w_putlog( LOG_WARNING, 'CALL:err unhandled ' 
                                    . $errorDomain . ': ' . $errorReason ) ;
                            }
                        }
                    }
                    else {
                        // 401 if user cancelled from https://security.google.com/settings/security/permissions 
                        d2w_putlog( LOG_WARNING, 'CALL:err ' . $http_response_code ) ;
                    }
                }
            } 
        }
    }

    return array( $responseHeader, $responseBody ) ;
}

function gdNavigate( &$userId, &$token, &$path, &$siteName, &$bAuthenticated, $depth = 0, 
    $idParent = 'root', $cAttempts = 0, $cacheVersion = NULL ) {

    global $requestMethod, $get_as, $httpHost, $httpOrigin, $https ;
    
    $ok = FALSE ;

    /**
     * Perform exponential backoff if needed
     */
    if( $cAttempts > 5 ) {
        d2w_putlog( LOG_ERR, 'BACKOUT u=' . $userId . ', ' . implode( '/', $path ) ) ;
        return FALSE ;
    }

    /**
     * Handle special commands
     */
    if( 0 == $depth || 1 == $depth ) { // Custom domains will start at depth 1
        switch( $path[ $depth ] ) {
        case '@@cache':
            return gdMakeCache( $userId, $token, $idParent ) ;
        }
    }
    
    if( isset( $path[ $depth + 1 ] ) ) {
        switch( $path[ $depth ] ) {
        case '@@download':
            return gdSendFile( $userId, $token, $path[ $depth + 1 ] ) ;
        case '@@publish':
            return gdUnlock( $userId, $token, $path[ $depth + 1 ], TRUE ) ;
        case '@@unlock':
            return gdUnlock( $userId, $token, $path[ $depth + 1 ] ) ;
        case '@@lock':
            return gdLock( $userId, $token, $path[ $depth + 1 ] ) ;
        case '@@dup':
            return gdDuplicate( $userId, $token, $path[ $depth + 1 ] ) ;
        case '@@delete':
            return gdDelete( $userId, $token, $path[ $depth + 1 ] ) ;
        }
    }

    if( ( 0 == $depth || 1 == $depth ) && !$bAuthenticated ) {
        $bEnabled = false ;
        $url = 'https://www.googleapis.com/drive/v3/about?fields=*' ;
    
        [ $response_header, $response_body ]
            = gdCallWithCache( $userId, $token, $url, $cAttempts, $cacheVersion ) ;
    
        $matches = array() ;
        preg_match( '#HTTP/\d+.\d+ (\d+)#', $response_header[ 0 ], $matches ) ;
        $http_response_code = $matches[ 1 ] ;
    
        if( '200' == $http_response_code ) {
            $res = json_decode( $response_body ) ;

            $quota = $res->storageQuota ;
            if( !isset( $quota->limit ) || (int)($quota->limit) > 16106127360 ) {
                d2w_putlog( LOG_INFO, 'AUTHENTICATE quota.limit=' 
                    . ( isset( $quota->limit ) ? $quota->limit : 'NOT_SET' ) ) ;

                setSiteAuthenticate( $siteName, true ) ;
                $bEnabled = true ;
            }
        }
        else if( '5' == $http_response_code[ 0 ] ) {
            // Server error. Re-try
            d2w_putlog( LOG_WARNING, 'RETRY on ' . $http_response_code ) ;
            return gdNavigate( $userId, $token, $path, $siteName, $bAuthenticated, 
                $depth, $idParent, ++$cAttempts, $cacheVersion ) ;
        }

        if( !$bEnabled )
            return sendNeedAuthenticate( $siteName ) ;
    }

    // Get the file for this path level
    $pathEsc = str_replace( '\'', '\\\'', $path[ $depth ] ) ;
    $q = "'$idParent' in parents and name='$pathEsc' and not trashed" ;
    $final = ( $depth == count( $path ) - 1 ) ;
    if( !$final )
        $q .= " and mimeType='application/vnd.google-apps.folder'" ;

    $url = 'https://www.googleapis.com/drive/v3/files?'
        . 'corpus=user&q=' . urlencode( $q )
        . '&fields=files(id%2CmimeType%2Cmd5Checksum%2CmodifiedTime%2C'
        . 'webContentLink%2Cpermissions%2CpermissionIds%2Cshared%2Csize%2C'
        . 'headRevisionId%2CisAppAuthorized)' ;

    [ $response_header, $response_body ]
        = gdCallWithCache( $userId, $token, $url, $cAttempts, $cacheVersion ) ;
    $res = json_decode( $response_body ) ;

    $matches = array() ;
    preg_match( '#HTTP/\d+.\d+ (\d+)#', $response_header[ 0 ], $matches ) ;
    $http_response_code = $matches[ 1 ] ;

    if( '200' != $http_response_code ) {
        // Error handling
        if( '5' == $http_response_code[ 0 ] ) {
            // Server error. Re-try
            d2w_putlog( LOG_WARNING, 'RETRY on ' . $http_response_code ) ;
            return gdNavigate( $userId, $token, $path, $siteName, $bAuthenticated, 
                $depth, $idParent, ++$cAttempts, $cacheVersion ) ;
        }
    }
    else {
        if( 'POST' == $requestMethod && $final ) {
            $idPostDb = NULL ;

            // Find target DB to POST
            for( $i = 0; !$idPostDb && $i < count( $res->files ); $i++ ){
                $file = $res->files[ $i ] ;
            
                if( 'application/vnd.google-apps.spreadsheet' == $file->mimeType 
                    && isset( $file->isAppAuthorized ) && $file->isAppAuthorized ) {

                    $idPostDb = $file->id ;
                }
            }

            // If none found, create it
            if( !$idPostDb 
                && /*debug*/ '584574ea7674fca77585b481' == $userId  ) {

                if( 'http' . ( $https ? 's' : '' ) . '://' . $httpHost == $httpOrigin ) {
                    d2w_putlog( LOG_INFO, 'POST creating DB' ) ;
                    $idPostDb = gdCreatePostDb( $token, $idParent, $path[ $depth ] ) ;
                }
                else
                    d2w_putlog( LOG_INFO, 'POST err CORS' ) ;
            }

            // DB is found earlier when processing POST
            if( $idPostDb ) {
                d2w_putlog( LOG_INFO, 'POST appending to DB' ) ;

                if( gdPostContent( $token, $idPostDb ) ) {
                    gdInvalidateCache( $userId ) ;
                    $ok = TRUE ;
                }
                else
                    d2w_putlog( LOG_INFO, 'POST failed' ) ;
            }
        }

        if( count( $res->files ) > 0 ) {
            $bServed = FALSE ;
            // Google Drive allows multiple files with the same name
    
            if( !$final ) {
                for( $i = 0; $i < count( $res->files ) && !$bServed; $i++ ) {
                    $file = $res->files[ $i ] ;
    
                    if( 'application/vnd.google-apps.folder' == $file->mimeType ) {
                        $ok = gdNavigate( $userId, $token, $path, $siteName, $bAuthenticated, 
                            $depth + 1, $file->id, 0, $cacheVersion ) ;
    
                        $bServed = TRUE ;
                    }
                }
            }
            else {
                // Serve file
                for( $i = 0; $i < count( $res->files ) && !$bServed; $i++ ){
                    $file = $res->files[ $i ] ;
    
                    if( 'application/vnd.google-apps.folder' == $file->mimeType ) {
                        $bServed = forwardDirectorySlash() ;
                    }
                    else if( 'db' == $get_as ) {
                        if( 'application/vnd.google-apps.spreadsheet' == $file->mimeType ) {
                            d2w_putlog( LOG_INFO, 'GET as js' ) ;
    
                            $bServed = sendContent( 'gd',
                                NULL, 
                                'application/vnd.google-apps.spreadsheet',
                                NULL, 
                                isset( $file->headRevisionId ) ? $file->headRevisionId : NULL,
                                isset( $file->modifiedTime ) 
                                    ? DateTime::createFromFormat( 'Y-m-d\TH:i:s.u\Z', 
                                        $file->modifiedTime ) : NULL,
                                $userId, $file->id ) ;
                        }
                    }
                    else if( isset( $file->size ) // Not set for Google Docs files
                        && isset( $file->webContentLink ) ) {
    
                        $bPublic = FALSE ;
                        if( isset( $file->permissionIds ) ) {
                            if( in_array( 'anyone', $file->permissionIds ) 
                                || in_array( 'anyoneWithLink', $file->permissionIds ) )
                                $bPublic = TRUE ;
                        }
                        else if( isset( $file->permissions ) ) {
                            for( $iPerm = 0; !$bPublic && $iPerm < count( $file->permissions ); $iPerm++ )
                                if( 'anyone' == $file->permissions[ $iPerm ]->type )
                                    $bPublic = TRUE ;
                        }
                        else
                            $bPublic = ( isset( $file->shared ) && $file->shared ) ;
    
                        if( $bPublic ) {
                            $urlContent = preg_replace( '/&export=download$/', '', $file->webContentLink ) ;
    
                            $bServed = sendContent( 'gd',
                                $urlContent,
                                isset( $file->mimeType ) ? $file->mimeType : NULL,
                                isset( $file->size ) ? $file->size : NULL,
                                isset( $file->headRevisionId ) ? $file->headRevisionId : NULL,
                                isset( $file->modifiedTime ) 
                                    ? DateTime::createFromFormat( 'Y-m-d\TH:i:s.u\Z', 
                                        $file->modifiedTime ) : NULL,
                                $userId, $file->id ) ;
                        }
                    }
                }

                if( !$bServed && $ok ) {
                    header( $_SERVER[ 'SERVER_PROTOCOL' ] . ' 200 OK' ) ;
                    header( 'Content-Type: application/json' ) ;
                    header( 'Cache-Control: no-cache' ) ;
                    $result = '{"success":true}' ;
                    header( 'Content-Length: ' . strlen( $result ) ) ;
                    print $result ;

                    $bServed = TRUE ;
                }

                if( !$bServed ) {
                    d2w_putlog( LOG_WARNING, 'RESP 403 not accessible' ) ;
    
                    header( $_SERVER[ 'SERVER_PROTOCOL' ] . ' 403 Forbidden' ) ;
                    print file_get_contents( 'inline/403.html' ) ;
                }
    
                $ok = TRUE ;
            }
        }
    } 

    return $ok ;
}

function odNavigate( &$userId, &$token, &$path, &$siteName, &$bAuthenticated ) {

    global $requestMethod ;

    $bServed = FALSE ;



    if( !$bAuthenticated )
        return sendNeedAuthenticate( $siteName ) ;

    $fields = 'id,eTag,cTag,lastModifiedDateTime,file,folder,size,shared,' 
        . '@microsoft.graph.downloadUrl' ;
    $path = implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) ) ;
    $url = 'https://graph.microsoft.com/v1.0/me/drive/root' . ( $path ? ':' . $path : '' ) 
        . '?select=' . $fields ; // Somehow '$'select does not return @microsoft.graph.downloadUrl

    $opts = array( 'http' => array (
        'method' => 'GET',
        'header' => 'Authorization: bearer ' . $token[ 'token' ]
    ) ) ;
    $context = stream_context_create( $opts ) ;
    $result = @file_get_contents( $url, FALSE, $context ) ;

    if( !$result ) {
        d2w_putlog( LOG_INFO, 'CPAT fallback to Live API for content' ) ;
        $fields = 'id,eTag,cTag,lastModifiedDateTime,file,folder,size,shared,' 
            . '@content.downloadUrl' ;
        $url = 'https://api.onedrive.com/v1.0/drive/root' . ( $path ? ':' . $path : '' ) 
            . '?select=' . $fields ;
        $result = @file_get_contents( $url, FALSE, $context ) ;
    }

    if( !$result ) {
        $matches = array() ;
        preg_match( '#HTTP/\d+.\d+ (\d+)#', $http_response_header[0], $matches ) ;
        $http_response_code = $matches[1] ;

        d2w_putlog( LOG_DEBUG, 'WARN odNavigate ' . $http_response_code ) ;
        if( '401' != $http_response_code && '404' != $http_response_code )
            print_r( $http_response_code ) ;
            // TODO: handle API error
    }
    else {
        $res = json_decode( $result ) ;

        if( isset( $res->{ '@content.downloadUrl' } ) )
            $res->{ '@microsoft.graph.downloadUrl' } 
                = $res->{ '@content.downloadUrl' } ;

        else {
            if( isset( $res->{ '@microsoft.graph.downloadUrl' } ) 
                && FALSE !== strpos( $res->{ '@microsoft.graph.downloadUrl' }, 
                    '.sharepoint.com' ) )
                d2w_putlog( LOG_INFO, 'CPAT on ODB' ) ;
            else
                d2w_putlog( LOG_INFO, 'CPAT on MSGraph' ) ;
        }
    
        if( !isset( $res->shared ) ) {
            d2w_putlog( LOG_WARNING, 'RESP 403 not shared' ) ;
            header( $_SERVER[ 'SERVER_PROTOCOL' ] . ' 403 Forbidden' ) ;
            print file_get_contents( 'inline/403.html' ) ;
            $bServed = TRUE ;
        }
        else {
            if( isset( $res->folder ) ) {
                forwardDirectorySlash() ;
                $bServed = TRUE ;
            }
            else if( isset( $res->{ '@microsoft.graph.downloadUrl' } ) ) {

                $bServed = sendContent( 'od',
                    $res->{ '@microsoft.graph.downloadUrl' },
                    ( isset( $res->file ) && isset( $res->file->mimeType ) )
                        ? $res->file->mimeType : NULL,
                    isset( $res->size ) ? $res->size : NULL,
                    isset( $res->cTag ) ? $res->cTag : NULL,
                    isset( $res->lastModifiedDateTime )  
                        ? DateTime::createFromFormat( 'Y-m-d\TH:i:s.u\Z', 
                            $res->lastModifiedDateTime ) : NULL,
                    $userId, $res->id ) ;
            }
            else
                d2w_putlog( LOG_DEBUG, 'WARN odNavigate no @microsoft.graph.downloadUrl' ) ;
        }
    }

    return $bServed ;
}

function sendNeedAuthenticate( $site ){
    header( $_SERVER[ 'SERVER_PROTOCOL' ] . ' 403 Forbidden', TRUE, 403 ) ;

    $page403auth = file_get_contents( 'inline/403-authenticate.html' ) ;
    $page403auth = str_replace( '%%DRV_SITE%%', $site, $page403auth ) ;

    header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' ) ;
    header( 'Pragma: no-cache' ) ;
    header( 'Content-Length: ' . strlen( $page403auth ) ) ;
    print $page403auth ;
    
    d2w_putlog( LOG_WARNING, 'RESP 403 needs authentication' ) ;

    return TRUE ;
}

$_mongo = FALSE ; // Driver instances
function openDb() {
    global $_mongo ;
    if( $_mongo )
        return $_mongo ;

    global $mongoRemoteConnections, $mongoLocalConnection ;

    // PHP driver does not close connections:
    //   https://github.com/mongodb/mongo-php-driver/issues/393
    try {
        $ctx = stream_context_create(array(
            'ssl' => array (
                'allow_self_signed' => TRUE,
                'verify_peer'       => FALSE,
                'verify_peer_name'  => FALSE,
                'verify_expiry'     => FALSE,
            )
        )) ;

        $mongoLocal = new MongoDB\Driver\Manager( 
            $mongoLocalConnection,
            array( 'ssl' => TRUE ),
            array( 'context' => $ctx ) ) ;

        $mongoRemotes = [] ;
        for( $i = 0; $i < count( $mongoRemoteConnections ); $i++ )
            $mongoRemotes[] = new MongoDB\Driver\Manager( $mongoRemoteConnections[ $i ] ) ;

        $mongo = [
            'remoteStores' => $mongoRemotes, 'localStore' => $mongoLocal, // Store data at multiple locations
            'main' => $mongoLocal, // Main data source. Can be either $mongoLocal or $mongoRemote
            'cache' => $mongoLocal, // Cache for quick and temporary data. Should be $mongoLocal
        ] ;
    }
    catch( Exception $err ) {
        d2w_putlog( LOG_CRIT, 'DB Mongo Manager failed' ) ;
        exit() ;
    }

    $_mongo = $mongo ;

    return $mongo ;
}

function setUserInfo( $userInfo ) {
    $ok = FALSE ;

    $db = openDb() ;
    $bulk = new MongoDB\Driver\BulkWrite() ;
    $bulk->update( [ 'username' => strtolower( $userInfo[ 'userName' ] ) ], 
        [ '$set' => [
            'displayName' => $userInfo[ 'displayName' ]
        ] ], 
        [ 'upsert' => TRUE ] ) ;

    try {
        $writeResult = $db['localStore']->executeBulkWrite( 'wwwdrv.users', $bulk ) ;
        $ok = ( NULL !== $writeResult ) ;

        for( $i = 0; $i < count( $db['remoteStores'] ); $i++ ) {
            $bulk = new MongoDB\Driver\BulkWrite() ;
            $bulk->update( [ 'username' => strtolower( $userInfo[ 'userName' ] ) ], 
                [ '$set' => [
                    'displayName' => $userInfo[ 'displayName' ]
                ] ], 
                [ 'upsert' => TRUE ] ) ;

            $db['remoteStores'][ $i ]->executeBulkWrite( 'wwwdrv.users', $bulk ) ;
        }
    }
    catch( MongoDB\Driver\Exception\Exception $e ) {
        d2w_putlog( LOG_CRIT, 'DB exception: ' . $e->getMessage() ) ;
    }
    if( !$ok )
        d2w_putlog( LOG_CRIT, 'DB set user info failed for ' . $userInfo[ 'userName' ] ) ;

    return $ok ;
}

function getUserIdFromName( $username ) {
    $userId = FALSE ;

    $db = openDb() ;
    $filter = [ 'username' => strtolower( $username ) ] ;
    $options = [
        'projection' => [ '_id'=> 1 ],
        'limit'      => 1
    ] ;
    $query = new MongoDB\Driver\Query( $filter, $options ) ;
    $recs = $db['main']->executeQuery( 'wwwdrv.users', $query )->toArray() ;

    if( count( $recs ) > 0 ) {
        $rec = $recs[ 0 ] ;
        $userId = $rec->_id->__toString() ;
    }

    return $userId ;
}

function getUserNameFromId( $userId, $service ) {
    $username = FALSE ;

    if( $userId && $service ) {
        $db = openDb() ;
        $filter = [ 
            '_id'  => new MongoDB\BSON\ObjectID( $userId )
        ] ;
        $options = [
            'projection' => [ 'username' => 1 ],
            'limit'      => 1
        ] ;
        $query = new MongoDB\Driver\Query( $filter, $options ) ;
        $recs = $db['main']->executeQuery( 'wwwdrv.users', $query )->toArray() ;
        if( count( $recs ) > 0 ) {
            $rec = $recs[ 0 ] ;
            $username = $rec->username ;
        }
    }

    return $username ;
}

function setRefreshToken( $userId, $service, $refreshToken ) {
    $ok = FALSE ;

    $db = openDb() ;
    $bulk = new MongoDB\Driver\BulkWrite() ;
    $bulk->update( [
        'userId'    => new MongoDB\BSON\ObjectID( $userId ),
        'service'   => $service
    ], [ '$set' => [
        'token' => $refreshToken
    ] ], [
        'upsert'    => TRUE
    ] ) ;

    try {
        $writeResult = $db['localStore']->executeBulkWrite( 'wwwdrv.refreshTokens', $bulk ) ;
        $ok = ( NULL !== $writeResult ) ;

        for( $i = 0; $i < count( $db['remoteStores'] ); $i++ ) {
            $bulk = new MongoDB\Driver\BulkWrite() ;
            $bulk->update( [
                'userId'    => new MongoDB\BSON\ObjectID( $userId ),
                'service'   => $service
            ], [ '$set' => [
                'token' => $refreshToken
            ] ], [
                'upsert'    => TRUE
            ] ) ;
            $db['remoteStores'][ $i ]->executeBulkWrite( 'wwwdrv.refreshTokens', $bulk ) ;
        }
    }
    catch( MongoDB\Driver\Exception\Exception $e ) {
        d2w_putlog( LOG_CRIT, 'DB exception: ' . $e->getMessage() ) ;
    }
    if( !$ok )
        d2w_putlog( LOG_CRIT, 'DB set refresh token failed for ' . $userId ) ;

    return $ok ;
}

function setAccessToken( $userId, $service, $token, $type, $secExpiresBy ) {
    $ok = FALSE ;

    $db = openDb() ;
    $bulk = new MongoDB\Driver\BulkWrite() ;
    $bulk->update( [
        'userId'      => new MongoDB\BSON\ObjectID( $userId ),
        'service'     => $service
    ], [ '$set' => [
            'token'   => $token,
            'type'    => $type,
            'expires' => new MongoDB\BSON\UTCDateTime( $secExpiresBy * 1000 )
    ] ], [
        'upsert'      => TRUE
    ] ) ;

    try {
        $db['cache']->executeBulkWrite( 'wwwdrv.accessTokens', $bulk ) ;
        $ok = TRUE ;
    }
    catch( MongoDB\Driver\Exception\Exception $e ) {
        d2w_putlog( LOG_CRIT, 'DB set access token failed for ' . $userId ) ;
    }

    return $ok ;
}

function invalidateUserTokens( $userId, $service ) {
    $ok = FALSE ;

    $db = openDb() ;
    $bulk = new MongoDB\Driver\BulkWrite() ;
    $bulk->delete( [
        'userId'  => new MongoDB\BSON\ObjectID( $userId ),
        'service' => $service
    ] ) ;

    try {
        $db['cache']->executeBulkWrite( 'wwwdrv.accessTokens', $bulk ) ;
        d2w_putlog( LOG_INFO, 'AUTH:inva u=' . $userId ) ;
        $ok = TRUE ;
    }
    catch( MongoDB\Driver\Exception\Exception $e ) {
        d2w_putlog( LOG_CRIT, 'DB invalidate access token failed for ' . $userId ) ;
    }

    $bulk = new MongoDB\Driver\BulkWrite() ;
    $bulk->delete( [
        'userId'  => new MongoDB\BSON\ObjectID( $userId ),
        'service' => $service
    ] ) ;

    try {
        d2w_putlog( LOG_INFO, 'AUTH:invr u=' . $userId ) ;
        $db['localStore']->executeBulkWrite( 'wwwdrv.refreshTokens', $bulk ) ;
        $ok = TRUE ;

        for( $i = 0; $i < count( $db['remoteStores'] ); $i++ ) {
            $bulk = new MongoDB\Driver\BulkWrite() ;
            $bulk->delete( [
                'userId'  => new MongoDB\BSON\ObjectID( $userId ),
                'service' => $service
            ] ) ;
            $db['remoteStores'][ $i ]->executeBulkWrite( 'wwwdrv.refreshTokens', $bulk ) ;
        }
    }
    catch( MongoDB\Driver\Exception\Exception $e ) {
        d2w_putlog( LOG_CRIT, 'DB ' . ( $ok ? 'backup' : 'set' ) 
            . ' invalidate refresh token failed for ' . $userId . ': ' . $e->getMessage() ) ;
    }

    return $ok ;
}

function getRefreshToken( $userId, $service ) {
    $result = FALSE ;

   if( $userId ) {
        $db = openDb() ;
        $filter = [ 
            'userId'  => new MongoDB\BSON\ObjectID( $userId ),
            'service' => $service 
        ] ;
        $options = [
            'projection' => [ 'token' => 1 ],
            'limit'      => 1
        ] ;
        $query = new MongoDB\Driver\Query( $filter, $options ) ;
        $recs = $db['main']->executeQuery( 'wwwdrv.refreshTokens', $query )->toArray() ;
        if( count( $recs ) > 0 ) {
            $rec = $recs[ 0 ] ;
            $result = $rec->token ;
        }
    }

    return $result ;
}

/**
* getAccessToken 
* Returns access token with expiration (as DateTime)
 */
function getAccessToken( $userId, $service ) {
    $result = FALSE ;

    if( $userId ) {
        // Reuse tokens valid for more than 5 minutes from now
        $dtLastsUntil = new MongoDB\BSON\UTCDateTime( ( time() + 300 ) * 1000 ) ;

        $db = openDb() ;
        $filter = [ 
            'userId'  => new MongoDB\BSON\ObjectID( $userId ),
            'service' => $service,
            'expires' => [ '$gte' => $dtLastsUntil ]
        ] ;
        $options = [
            'projection' => [
                'token'   => 1,
                'expires' => 1
            ],
            'limit' => 1
        ] ;
        $query = new MongoDB\Driver\Query( $filter, $options ) ;
        $recs = $db['cache']->executeQuery( 'wwwdrv.accessTokens', $query )->toArray() ;
        if( $recs && isset( $recs[ 0 ] ) )
            $result = [
                'token' => $recs[ 0 ]->token,
                'expires' => $recs[ 0 ]->expires->toDateTime()
            ] ;
    }
    return $result ;
}

function sendHeaderArray( $header, $values ) {
    foreach( $values as $value )
        header( $header . ': ' . $value, FALSE ) ; // Append instead of replace

    if( count( $values ) > 0 )
        d2w_putlog( LOG_NOTICE, 'HEADER ' . $header . ': ' . implode( ', ', $values ) ) ;
}

function gdGetPostDb( $token, $fileId ) {
    $ok = FALSE ;

    $url = 'https://sheets.googleapis.com/v4/spreadsheets/'
        . $fileId . '/values/A%3AZ' ;

    $opts = array( 'http' => array (
        'method' => 'GET',
        'header' => 'Authorization: Bearer ' . $token[ 'token' ]
    ) ) ;
    $context = stream_context_create( $opts ) ;
    $result = @file_get_contents( $url, FALSE, $context ) ;

    if( $result ) {
        $res = json_decode( $result ) ;
        if( $res && isset( $res->values ) 
            && is_array( $res->values ) 
            && count( $res->values ) >= 2 ) {

            $dbSpec = [ 'db' => [] ] ;
            $dbSpec[ 'db' ][ 'schema' ] = $res->values[ 0 ] ;
            array_shift( $res->values ) ; // Remove 1st entry
            $dbSpec[ 'db' ][ 'rows' ] = $res->values ;

            $out = json_encode( $dbSpec ) ;
            header( 'Cache-Control: no-cache' ) ;
            header( 'Content-Type: application/json' ) ;
            header( 'Content-Length: ' . strlen( $out ) ) ;
            print $out ;

            $ok = TRUE ;
        }
    }

    return $ok ;
}
$url = 'https://www.googleapis.com/drive/v3/files/'
. $idFile . '/permissions/anyoneWithLink' ;

$headers = array( 'Authorization: Bearer ' . $token[ 'token' ] ) ;

$ch = curl_init( $url ) ;
curl_setopt( $ch, CURLOPT_CUSTOMREQUEST, 'DELETE' ) ;
curl_setopt( $ch, CURLOPT_HTTPHEADER, $headers ) ;
curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, 1 ) ;

$result = curl_exec( $ch ) ;
$httpCode = curl_getinfo( $ch, CURLINFO_HTTP_CODE ) ;
curl_close( $ch ) ;

function gdCreatePostDb( $token, $idParent, $fileName ) {
    $idSpreadsheet = NULL ;

    $url = 'https://sheets.googleapis.com/v4/spreadsheets/' ;
    $data = array(
        'properties' => array(
            'title' => $fileName 
        ) ) ;
    $options = array( 'http' => array (
        'header'  => "Content-type: application/json\r\n"
            . 'Authorization: Bearer ' . $token[ 'token' ],
        'method'  => 'POST',
        'content' => json_encode( $data ),
        'ignore_errors' => TRUE
    ) ) ;
    
    $context = stream_context_create( $options ) ;
    $result = @file_get_contents( $url, FALSE, $context ) ;

    if( $result ) {
        $res = json_decode( $result ) ;
        if( isset( $res->spreadsheetId ) ) {

            $url = 'https://www.googleapis.com/drive/v3/files/' 
                . $res->spreadsheetId . '?addParents=' . $idParent 
                . '&removeParents=root';
            $options = array( 'http' => array (
                'header'  => 'Authorization: Bearer ' . $token[ 'token' ],
                'method'  => 'PATCH'
            ) ) ;
            
            $context = stream_context_create( $options ) ;
            $ok = @file_get_contents( $url, FALSE, $context ) ;

            // The following are ok to fail (permission may not exist)
            $url = 'https://www.googleapis.com/drive/v3/files/' 
                . $res->spreadsheetId . '/permissions/anyoneWithLink' ;
            $options = array( 'http' => array (
                'header'  => 'Authorization: Bearer ' . $token[ 'token' ],
                'method'  => 'DELETE'
            ) ) ;
            $context = stream_context_create( $options ) ;
            @file_get_contents( $url, FALSE, $context ) ;

            $url = 'https://www.googleapis.com/drive/v3/files/' 
                . $res->spreadsheetId . '/permissions/anyone' ;
            @file_get_contents( $url, FALSE, $context ) ;

            if( $ok )
                $idSpreadsheet = $res->spreadsheetId ;
            else
                d2w_putlog( LOG_INFO, 'POST FAILED initialize DB' ) ;
        }
        else
            d2w_putlog( LOG_INFO, 'POST FAILED create DB' ) ;
    }

    return $idSpreadsheet ;
}

function gdPostContent( $token, $fileId ) {
    $ok = FALSE ;

    $url = 'https://sheets.googleapis.com/v4/spreadsheets/' . $fileId 
        . '/values/A1?valueInputOption=RAW' ;

    d2w_putlog( LOG_INFO, 'POST received Content-Type: ' 
        . $_SERVER[ 'HTTP_CONTENT_TYPE' ] ) ;

    $data = array( 'values' => array( array_merge( 
        array( '_id__00_00_' ), array_keys( $_POST ) ) ) ) ;

    $options = array( 'http' => array(
        'header'  => "Content-Type: application/json\r\n"
            . 'Authorization: Bearer ' . $token[ 'token' ],
        'method'  => 'PUT',
        'content' => json_encode( $data ),
        'ignore_errors' => TRUE
    ) ) ;
    $context = stream_context_create( $options ) ;
    $result = @file_get_contents( $url, FALSE, $context ) ;

    if( $result ) {
        $res = json_decode( $result ) ;
        if( !isset( $res->error ) ) {
            $url = 'https://sheets.googleapis.com/v4/spreadsheets/' . $fileId 
                . '/values/A2:append?valueInputOption=RAW' ;
            $data = array( 'values' => array( array_merge( 
                array( time() . sprintf( '-%06d', mt_rand( 0, 999999 ) ) ), 
                array_values( $_POST ) ) ) ) ;
        
            $options = array( 'http' => array(
                'header'  => "Content-Type: application/json\r\n"
                    . 'Authorization: Bearer ' . $token[ 'token' ],
                'method'  => 'POST',
                'content' => json_encode( $data ),
                'ignore_errors' => TRUE
            ) ) ;
            $context = stream_context_create( $options ) ;
            $result = @file_get_contents( $url, FALSE, $context ) ;
        
            if( $result ) {
                $res = json_decode( $result ) ;
                $ok = !isset( $res->error ) ;
                if( $ok && isset( $res->updates ) && isset( $res->updates->updatedRange ) )
                    d2w_putlog( LOG_INFO, 'POST updated ' . $res->updates->updatedRange ) ;
                else if( isset( $res->error->message ) )
                    d2w_putlog( LOG_INFO, 'POST err ' . $res->error->message ) ;
            }
            else
                d2w_putlog( LOG_INFO, 'POST append failed' ) ;
        }
        else
            d2w_putlog( LOG_INFO, 'POST set schema failed' ) ;
    }

    return $ok ;
}

/**
 * Takes an URL, which may possible point to an HTML page that prompts for human intervention,
 * and resolve until its final link to actual content
 */
function gdUnscreenContent( $urlContent, $fileId ) {

    global $gdApiKey ;
    
    $urlScreened = FALSE ;
    $cookieNID = FALSE ;

    global $usStart ;

    $resolveConfirms = TRUE ;
    $urlNext = $urlContent ;
    $requestHeaders = array() ;
    $ckfile = tempnam( '/tmp', 'gucc' ) ;
    $maxTries = 5 ;
    $trial = 0 ;

    while( $resolveConfirms && $trial <= $maxTries ) {

        d2w_putlog( LOG_INFO, 'SCAN unscreening ' . $urlNext 
            . ' @ ' . number_format( microtime( TRUE ) - $usStart, 3 )
            . ' headers: ' . str_replace( array("\n", "\r"), '', 
            print_r( $requestHeaders, TRUE ) ) ) ;

        $trial++ ;
        $cx = curl_init( $urlNext ) ;

        preg_match( '/(^[^:]+:\/\/[^:\/\s]+)\//', $urlNext, $urlparts ) ;
        $urlBase = $urlparts[ 1 ] ;

        /*
         * Get HEAD on resource to see if it's a 302 or a 200
         */
        curl_setopt( $cx, CURLOPT_HEADER, TRUE ) ;
        curl_setopt( $cx, CURLOPT_HTTPHEADER, $requestHeaders ) ;
        curl_setopt( $cx, CURLOPT_NOBODY, TRUE ) ;
        curl_setopt( $cx, CURLOPT_COOKIEFILE, $ckfile ) ;
        curl_setopt( $cx, CURLOPT_COOKIEJAR, $ckfile ) ;
        curl_setopt( $cx, CURLOPT_RETURNTRANSFER, TRUE ) ;
        curl_setopt( $cx, CURLOPT_TIMEOUT, 60 ) ;
        curl_setopt( $cx, CURLOPT_FOLLOWLOCATION, FALSE ) ;

        /*$fLog = d2w_openlog( LOG_INFO ) ;
        curl_setopt( $cx, CURLOPT_STDERR, $fLog ) ;
        curl_setopt( $cx, CURLOPT_VERBOSE, TRUE ) ;
        fclose( $fLog ) ;*/

        $responseHeader = curl_exec( $cx ) ;
        if( FALSE === $responseHeader ) {
            d2w_putlog( LOG_WARNING, 'SCAN unscreening FAILED' ) ;
        }
        else {
            $httpCode = curl_getinfo( $cx, CURLINFO_HTTP_CODE ) ;
            $urlEffective = curl_getinfo( $cx, CURLINFO_EFFECTIVE_URL ) ;
            $httpContentType = curl_getinfo( $cx, CURLINFO_CONTENT_TYPE ) ;
            $httpLocation = curl_getinfo( $cx, CURLINFO_REDIRECT_URL ) ;
    
            d2w_putlog( LOG_DEBUG, 'SCAN ' . $httpCode 
                . ' @ ' . number_format( microtime( TRUE ) - $usStart, 3 )
                . ' effectiveURL: ' . $urlEffective
                . ' type: ' . $httpContentType
                . ' to: ' . $httpLocation ) ;

            if( 200 == $httpCode ) {

                if( FALSE === strpos( $httpContentType, 'text/html' ) ) {
                    // Not a forward nor content
                    $urlScreened = str_replace( '?e=download', '', $urlNext ) ;
                    d2w_putlog( LOG_INFO, 'SCAN result ' . $urlScreened
                        . ' @ ' . number_format( microtime( TRUE ) - $usStart, 3 ) ) ;
    
                    $resolveConfirms = FALSE ;
                }
                else {
                    $urlScreened = 'https://www.googleapis.com/drive/v3/files/' . $fileId 
                        . '?alt=media&key=' . $gdApiKey ;

                    $resolveConfirms = FALSE ;
                }
            }
            else {
                // Not error page: forward to user
                $urlScreened = $urlEffective ;

                d2w_putlog( LOG_INFO, 'SCAN result ' . $httpCode . ' ' . $urlScreened
                . ' @ ' . number_format( microtime( TRUE ) - $usStart, 3 ) ) ;

                $resolveConfirms = FALSE ;
            }
        }

        curl_close( $cx ) ;
    }
    unlink( $ckfile ) ;

    return $urlScreened ;
}

// http://php.net/manual/en/function.mb-detect-encoding.php
function detect_utf_encoding( $text ) {
    define ('UTF32_BIG_ENDIAN_BOM'   , chr(0x00) . chr(0x00) . chr(0xFE) . chr(0xFF));
    define ('UTF32_LITTLE_ENDIAN_BOM', chr(0xFF) . chr(0xFE) . chr(0x00) . chr(0x00));
    define ('UTF16_BIG_ENDIAN_BOM'   , chr(0xFE) . chr(0xFF));
    define ('UTF16_LITTLE_ENDIAN_BOM', chr(0xFF) . chr(0xFE));
    define ('UTF8_BOM'               , chr(0xEF) . chr(0xBB) . chr(0xBF));

    $first2 = substr($text, 0, 2);
    $first3 = substr($text, 0, 3);
    $first4 = substr($text, 0, 3);
    
    if ($first3 == UTF8_BOM) return 'UTF-8';
    elseif ($first4 == UTF32_BIG_ENDIAN_BOM) return 'UTF-32BE';
    elseif ($first4 == UTF32_LITTLE_ENDIAN_BOM) return 'UTF-32LE';
    elseif ($first2 == UTF16_BIG_ENDIAN_BOM) return 'UTF-16BE';
    elseif ($first2 == UTF16_LITTLE_ENDIAN_BOM) return 'UTF-16LE';
    return FALSE ;
}

function acceptQuality( $accept, $mimeType ) {
    $q = 0 ;
    $bMatched = FALSE ;

    preg_match_all( '/((?:[^,;\/\s]+)(?:\/(?:[^,;\/\s]+)?))(?:;\s*q=(\d+\.\d*))?/', 
        $accept, $matches ) ;

    $accepted = array_combine( $matches[ 1 ], $matches[ 2 ] ) ;
    if( isset( $accepted[ $mimeType ] ) ) {
        $bMatched = TRUE ;
        if( is_numeric( $accepted[ $mimeType ] ) )
            $q = floatval( $accepted[ $mimeType ] ) ;
        else
            $q = 1.0 ;
    } 
    if( !$bMatched ) {
        $mimeType = preg_replace( '/([^\/]+)\/.*/', '$1/*', $mimeType ) ;
        if( isset( $accepted[ $mimeType ] ) ) {
            $bMatched = TRUE ;
            if( is_numeric( $accepted[ $mimeType ] ) )
                $q = floatval( $accepted[ $mimeType ] ) ;
            else
                $q = 1.0 ;
        } 
    }
    if( !$bMatched ) {
        if( isset( $accepted[ '*/*' ] ) ) {
            $bMatched = TRUE ;
            if( is_numeric( $accepted[ '*/*' ] ) )
                $q = floatval( $accepted[ '*/*' ] ) ;
            else
                $q = 1.0 ;
        } 
    }
    if( !$bMatched ) {
        if( isset( $accepted[ '*' ] ) ) {
            $bMatched = TRUE ;
            if( is_numeric( $accepted[ '*' ] ) )
                $q = floatval( $accepted[ '*' ] ) ;
            else
                $q = 1.0 ;
        } 
    }

    return $q ;
}

function handleCopyrightBlacklist( $httpHost, $requestUri ) {

    global $blacklist_copyright ;

    $bHandled = FALSE ;

    for( $iRule = 0; $iRule < count( $blacklist_copyright ); $iRule++ ) {
        if( $httpHost === $blacklist_copyright[ $iRule ][ 0 ] 
            && explode( '?', $requestUri, 2 )[ 0 ]
                === $blacklist_copyright[ $iRule ][ 1 ] ) {

            $holder = $blacklist_copyright[ $iRule ][ 2 ] ;

            $page = file_get_contents( 'inline/403-complaint.html' ) ;
            $page = str_replace( '%%DRV_HOLDER%%', $holder, $page ) ;

            d2w_putlog( LOG_WARNING, 'RESP 403 copyright withhold' ) ;
            header( $_SERVER[ 'SERVER_PROTOCOL' ] . ' 403 Forbidden' ) ;
            header( 'Cache-Control: public, s-maxage=604800, max-age=604800' ) ;
            header( 'Content-type: text/html' ) ;
            header( 'Content-length: ' . strlen( $page ) ) ;
            print( $page ) ;

            $bHandled = TRUE ;
            break ;
        }
    }

    return $bHandled ;
}

function handleNotModified( $dtLastModified, $eTag ) {
    $bHandled = FALSE ;

    // Adapted from https://stackoverflow.com/questions/2021882
    $ims = isset( $_SERVER[ 'HTTP_IF_MODIFIED_SINCE' ] ) ? $_SERVER[ 'HTTP_IF_MODIFIED_SINCE' ] : NULL ;
    $inm = isset( $_SERVER[ 'HTTP_IF_NONE_MATCH' ] ) ? $_SERVER[ 'HTTP_IF_NONE_MATCH' ] : NULL ;
    $dtIms = $ims ? DateTime::createFromFormat( 'D, d M Y H:i:s \G\M\T', $ims ) : NULL ;
    if( $dtLastModified )
        $dtLastModified->setTimestamp( $dtLastModified->getTimestamp() ) ; // Truncate seconds

    $isModified = !( ( $ims && $dtIms && $dtLastModified && $dtIms >= $dtLastModified ) 
        || ( $inm && $eTag && $inm == $eTag ) ) ;

    if( !$isModified ) {
        d2w_putlog( LOG_INFO, 'RESP 304 not modified' ) ;
        header( $_SERVER[ 'SERVER_PROTOCOL' ] . ' 304 Not Modified' ) ;
        $bHandled = TRUE ;
    }

    return $bHandled ;
}

function handleAccept( &$mimeType ) {
    $bHandled = FALSE ;

    $httpAccept = $_SERVER[ 'HTTP_ACCEPT' ] ;

    $mimeConversions = [
        [ 'text/javascript', 'application/javascript', 'application/javascript' ],
        [ 'text/xml', 'image/', 'image/svg+xml' ],
        [ 'text/plain', TRUE, 'text/plain; charset=UTF-8' ],
        [ 'application/octet-stream', 'application/manifest', 'application/manifest+json' ],        
    ] ;
    foreach( $mimeConversions as $mimeConversion ) {
        if( $mimeType === $mimeConversion[ 0 ] 
            && ( TRUE === $mimeConversion[ 1 ] 
                || FALSE !== strpos( $httpAccept, $mimeConversion[ 1 ] ) ) ) {

            d2w_putlog( LOG_INFO, 'EDIT replaced MIME ' . $mimeType . ' AS ' . $mimeConversion[ 2 ] ) ; 
            $mimeType = $mimeConversion[ 2 ] ;
        }
    }

    /* This was designed to avoid loading .jpg which contains code
    $quality = acceptQuality( $httpAccept, $mimeType ) ;

    if( $quality < 0.5 )
        d2w_putlog( LOG_WARNING, 'SECU:' . ( $quality <= 0.0 ? 'acp0' : 'acpl' ) 
            . ' q=' . $quality . ' for ' . $mimeType . ' REQ: ' . $httpAccept ) ;

    if( $quality <= 0.0 ) {
        d2w_putlog( LOG_INFO, 'RESP 406 Not Acceptable' ) ;
        header( $_SERVER[ 'SERVER_PROTOCOL' ] . ' 406 Not Acceptable' ) ;
        header( 'Content-Length: 0' ) ;
        $bHandled = TRUE ; 
    }
    */

    return $bHandled ;
}

function quarantineHtml( &$html ){
    global $blacklist_signatures ;

    $bSafe = TRUE ;

    $encoding = detect_utf_encoding( $html ) ;

    if( FALSE === $encoding )
        $encoding = mb_detect_encoding( $html ) ;

    if( $encoding 
        && !( 'UTF-8' === $encoding || 'ASCII' === $encoding ) 
        && FALSE === strpos( $html, 'charset="utf-8"' ) ) {

        d2w_putlog( LOG_INFO, 'EDIT decode as ' . $encoding ) ;

        $html = mb_convert_encoding( $html, 'UTF-8', $encoding ) ;
    }

    $iSignMajor = 0 ;
    $bSafe = TRUE ;
    for( $iSignMajor = 0; $bSafe && $iSignMajor < count( $blacklist_signatures ); $iSignMajor++ ) {
        $iSignMinor = 0 ;
        $sign = $blacklist_signatures[ $iSignMajor ] ;
        if( is_array( $sign ) ) {
            $hasKey = is_array( $sign[ 0 ] )
                ? in_array( FALSE, array_map(
                    fn( $str ) => !strpos( $html, $str ), $sign[ 0 ]
                ))
                : FALSE !== strpos( $html, $sign[ 0 ] ) ;
            if( count( $sign ) > 1 && $hasKey )
                for( $iSignMinor = 0; $bSafe && $iSignMinor < count( $sign[ 1 ] ); $iSignMinor++ )
                    if( FALSE !== strpos( $html, $sign[ 1 ][ $iSignMinor ] ) )
                        $bSafe = FALSE ;
        }
        else if( FALSE !== strpos( $html, $sign ) )
            $bSafe = FALSE ;
    }

    if( !$bSafe ) {
        d2w_putlog( LOG_WARNING, 'SECU:sign ' . $iSignMajor . ':' . $iSignMinor ) ;
    }
    else if( FALSE !== stripos( $html, '<form ' ) || FALSE !== stripos( $html, '<input ' ) ) {
        // Suspicious form

        $suspSign = 'F' ;

        if( FALSE !== stripos( $html, 'password' ) ) {
            $suspSign .= 'P' ;
            if( preg_match( '/type\s*=\s*[\'"]?password[\'"]?/i', $html ) 
                || FALSE !== strpos( $html, 'text-security:' ) )
                $suspSign .= 'T' ;
            else
                $suspSign .= 't' ;
        }

        if( FALSE !== strpos( $html, 'Facebook' ) 
            || FALSE !== strpos( $html, 'Gmail' ) 
            || FALSE !== strpos( $html, 'Outlook' )
            || FALSE !== stripos( $html, 'Yahoo' ) 
            || FALSE !== stripos( $html, 'PayPal' ) 
            || FALSE !== stripos( $html, 'eBay' ) 
            || FALSE !== stripos( $html, ' bank' ) 
            || FALSE !== stripos( $html, 'Trend Micro' )
            || FALSE !== stripos( $html, 'Norton' )
            || FALSE !== stripos( $html, '&#37038;&#25919;&#38598;&#22242;' ) // 邮政集团
            || FALSE !== stripos( $html, 'DHL ' )
            || FALSE !== stripos( $html, 'DocuSign' )
            || FALSE !== stripos( $html, 'WeTransfer' ) // 200308 4tp7czunngjdzhvvjy3trg
            || FALSE !== stripos( $html, 'Avast' ) // 200806 h725zthxhislxvezjrpfpa
            || FALSE !== stripos( $html, 'staticrypt' ) // 201009 txxf5fb3akdc1qne2a9i1g
            || FALSE !== strpos( $html, 'Microsoft Exchange Systems' ) // 201118 pfpkpqpdum2gzjz5pz6y0a glwyjxclsqtwzvmay4btva qft3ews7dzhj16fxupaana
            )

            $suspSign .= 'B' ;

        //d2w_putlog( LOG_WARNING, 'SECU:susp ' . $suspSign ) ;

        if( 'FPTB' == $suspSign ) {
            $html = preg_replace( 
                //'/(<form)((?:(?!password|<\/form).)*password(?:(?!<\/form).)*<\/form)/si', 
                '/<(form|input|button|img)/si', 
                '<!-- Blocked by DriveToWeb --><WITHHELD-$1', $html, -1, $count ) ;
            d2w_putlog( LOG_WARNING, 'SECU:edit FPTB violation removed #' . $count ) ;

            if( FALSE !== stripos( $html, '//aadcdn.msauth.net/' ) )
                $bSafe = FALSE ;
        }
    }
    else if( FALSE !== strpos( $html, 'unescape' ) ) {
        $cScanned = min( 1024, strlen( $html ) ) ;
        $count = substr_count( $html, '%', 0, $cScanned ) ;
        $len = min( 1024, $cScanned ) * 0.1 ;
        if( $count > $len ) {
            $bSafe = FALSE ;
            d2w_putlog( LOG_WARNING, 'SECU:count % ' . $count . ' > ' . $len ) ;
        }
    }
    else if( strlen( $html ) < 1024 ) {
        $count = substr_count( $html, '&#' ) ;
        $len = strlen( $html ) * 0.05 ;
        if( $count > $len ) {
            $bSafe = FALSE ;
            d2w_putlog( LOG_WARNING, 'SECU:count &# ' . $count . ' > ' . $len ) ;
        }
    }

    return $bSafe ;
}

function sendContent( $service, $urlContent, $mimeType, $fileSize, $eTag, $dtLastModified, 
    $idUser = NULL, $idFile = NULL ) {

    global $https, $requestMethod, $httpHost, $requestUri, $referrer, $httpOrigin ;

    $bHandled = FALSE ;

    $bHandled = handleCopyrightBlacklist( $httpHost, $requestUri ) ;

    if( !$bHandled )
        $bHandled = handleNotModified( $dtLastModified, $eTag ) ;

    header( 'Vary: Origin, Sec-Fetch-Mode, X-Requested-Wtih' ) ;
    if( $httpOrigin ) {
        d2w_putlog( LOG_INFO, 'ORIG allow ' . $httpOrigin ) ;
        header( 'Access-Control-Allow-Origin: ' . $httpOrigin ) ;
        header( 'Access-Control-Allow-Credentials: false' ) ;
    }

    if( !$bHandled && isset( $_SERVER[ 'HTTP_ACCEPT' ] ) )
        $bHandled = handleAccept( $mimeType ) ;

    if( !$bHandled ){
        if( $eTag )
            header( 'ETag: ' . $eTag ) ;
        if( $dtLastModified )
            header( 'Last-Modified: ' . $dtLastModified->format( 
                'D, d M Y H:i:s \G\M\T' ) ) ; 
    
        $bIsHtml = ( ( 'text/html' == $mimeType 
                || 'application/javascript' == $mimeType      // Needed if loaded via XHR
                || 'application/x-javascript' == $mimeType
                || 'text/javascript' == $mimeType
                || 'text/xml' == $mimeType 
                || 'application/xslt+xml' == $mimeType )
            && $fileSize < 32 * 1024 * 1024 ) ;

        $bIsCss = ( 'text/css' == $mimeType     // CSS needs valid relative links
            && $fileSize < 4 * 1024 * 1024 ) ;

        $bIsCors = ( $httpOrigin 
            || ( isset( $_SERVER['HTTP_X_REQUESTED_WITH'] ) 
                && 'XMLHttpRequest' == $_SERVER['HTTP_X_REQUESTED_WITH'] )
            || ( isset( $_SERVER[ 'HTTP_SEC_FETCH_MODE' ] ) 
                && 'cors' == $_SERVER[ 'HTTP_SEC_FETCH_MODE' ] ) ) ;

        $bIsImgAsDoc = ( 0 === strpos( $mimeType, 'image/' ) 
            && isset( $_SERVER[ 'HTTP_SEC_FETCH_DEST' ] ) 
            && 'document' == $_SERVER[ 'HTTP_SEC_FETCH_DEST' ] ) ;
    
        $userAgent = ( isset( $_SERVER[ 'HTTP_USER_AGENT' ] )
            ? $_SERVER[ 'HTTP_USER_AGENT' ] : '' ) ;
        $bIsBotImg = ( FALSE !== strpos( $userAgent, 'bot' )  // Bot requests, serve images
            && 0 === strpos( $mimeType, 'image/' )
            && $fileSize < 8 * 1024 * 1024 ) ;

        $bIsBlob = ( ( 'application/x-gzip' == $mimeType
                && '.unityweb' == substr( $requestUri, -strlen( '.unityweb' ) ) )
            || ( 'application/octet-stream' == $mimeType
                && '.appcache' == substr( $requestUri, -strlen( '.appcache' ) ) )
            || ( 'application/octet-stream' == $mimeType
                && '.webmanifest' == substr( $requestUri, -strlen( '.webmanifest' ) ) )
            || ( 'application/x-123' == $mimeType ) )
            && $fileSize < 32 * 1024 * 1024 ;

        $bIsXmlImg = ( isset( $_SERVER[ 'HTTP_ACCEPT' ] )
            && FALSE !== strpos( $_SERVER[ 'HTTP_ACCEPT' ], 'image/' )  
            && ( 'text/xml' == $mimeType || 'image/svg+xml' == $mimeType )
            && $fileSize < 8 * 1024 * 1024 ) ; // XML <img> requests, likely SVG, need COPY
        
        $bIsPostDb = ( 'application/vnd.google-apps.spreadsheet' == $mimeType ) ;

        $bIsText = ( 0 === strpos( $mimeType, 'text/plain' ) 
            && $fileSize < 4 * 1024 * 1024 ) ;

        $bIsReplacedContent = FALSE ;
        // Font Awesome 4.7 is 404 blocked by GD
        if( FALSE !== strpos( $requestUri, 'fontawesome-webfont' ) ) {
            if( 77160 == $fileSize ) {
                $bIsReplacedContent = TRUE ;
                $urlContent = 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/4.7.0/fonts/fontawesome-webfont.woff2' ;
            }
            else if( 'application/font-woff' === $mimeType && 98024 == $fileSize ) {
                $bIsReplacedContent = TRUE ;
                $urlContent = 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/4.7.0/fonts/fontawesome-webfont.woff' ;
            }
            else if( 'application/x-font-ttf' === $mimeType && 165548 == $fileSize ) {
                $bIsReplacedContent = TRUE ;
                $urlContent = 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/4.7.0/fonts/fontawesome-webfont.ttf' ;
            }
        }

        if( $bIsReplacedContent ) {
            d2w_putlog( LOG_INFO, 'RESP 302 replaced' ) ;

            header( "Location: $urlContent" ) ;
            header( 'Cache-Control: public, s-maxage=604800, max-age=604800' ) ;
            $bHandled = TRUE ;
        }
        else if( ( ( $bIsCors && !$bIsCss ) // CSS resolves relative to effective URL, so it cannot be forwarded to CDN
                || $bIsImgAsDoc )
            && ( ( 'gd' === $service && $idUser && $idFile ) || 'od' == $service )
            && $fileSize < 2 * 1024 * 1024 // Only cache files smaller than 2MB to avoid cost 
            ) {

            // Capped at monthly 1TB/10Mtx = per 5-min 115MB/1.15Ktx and per hour 1.4GB/13Ktx
            $bCdn1 = $fileSize > 8 * 1024 && $fileSize < 1024 * 7 / 16 * 1024 ; // Send this range to CDN 1
            $bCdn2 = !$bCdn1 ; // Send the rest to CDN 2

            if( 'gd' === $service && $idUser )
                $token = gdGetAccessToken( $idUser ) ;

            if( $bCdn1 || $bCdn2 ) {
                $siteName = getSiteName( $idUser, $service ) ;

                $urlProxiedCopy = ( ( 'gd' == $service )

                    ? 'https://cdn' . ( $bCdn1 ? '' : '2' ) 
                        . '-of.drv.tw/_guf/' . $siteName . '/' . urlencode( $idFile )
                        . '?ra=' . urlencode( strrev( $token[ 'token' ] ) )

                    : 'https://cdn' . ( $bCdn1 ? '' : '2' ) 
                        . '-of.drv.tw/_opf/' . $siteName . '/' . urlencode( $idFile )
                        . '?ur=' . urldecode( substr( $urlContent, strlen( 'https://' ) ) ) ) ;
            }

            if( $urlProxiedCopy ) {
                d2w_putlog( LOG_INFO, 'RESP 302 forward CDN' . ( $bCdn1 ? '' : '2' ) . ' size=' . $fileSize . ' ' 
                    . $urlProxiedCopy ) ;
                $maxAge = ( ( 'gd' == $service )
                    ? ( $token[ 'expires' ]->getTimestamp() - time() ) // GD links are valid as long as token expiration
                    : 3600 * 24 - 10 ) ; // OD links are valid for 24 hours - 10 min
                d2w_putlog( LOG_INFO, 'MXAG ' . $maxAge ) ;

                header( "Location: $urlProxiedCopy" ) ;
                header( 'Cache-Control: public, s-maxage=' . $maxAge . ', max-age=' . $maxAge ) ;
                header( 'X-D2W-Target-Length: ' . $fileSize ) ;
                $bHandled = TRUE ;
            }
        }
        // Local copy
        else if( $bIsHtml || $bIsCss || $bIsBlob || $bIsXmlImg || $bIsText ) {

            header( 'Content-Type: ' . $mimeType ) ;
            if( 'gd' == $service && $idUser && $idFile ) {
                // For GD, use get file alt=media API which permits higher access count
                $token = gdGetAccessToken( $idUser ) ;
                $filerec = gdGetFile( $idUser, $token, $idFile ) ;
                $html = ( FALSE !== $filerec ? $html = $filerec[ 'content' ] : FALSE ) ;
            }
            else
                // For other services, use direct download API which may impose access limit
                $html = @file_get_contents( $urlContent ) ;

            // Check for content GD screener
            if( FALSE !== $html && 'gd' == $service 
                && FALSE !== strpos( $html, 'id="uc-download-link"' ) ) {

                // Too much removed, likely blocked warning 
                $urlNetContent = gdUnscreenContent( $urlContent ) ;

                if( FALSE !== $urlNetContent )
                    $html = file_get_contents( $urlNetContent ) ; 
            }

            if( FALSE !== $html ) {
                $bSafe = TRUE ;

                if( 'text/html' === $mimeType || FALSE !== strpos( $mimeType, 'javascript' ) )
                    $bSafe = quarantineHtml( $html ) ;
                
                if( $bSafe ) {
                    if( 'text/html' == $mimeType ) {
                        // Insert wd.js before the last </body>, </html>, or any tag. Script detects other libraries
                        $pos = strripos( $html, '</body>' ) ;
                        if( FALSE === $pos )
                            // For HTML w/o </body>
                            $pos = strripos( $html, '</html>' ) ;
                        if( FALSE === $pos )
                            // For HTML w/o </body> and </html>
                            $pos = strlen( $html ) ;

                        if( FALSE !== $pos ) {
                            $siteName = getSiteName( $idUser, $service ) ;

                            if( FALSE !== $siteName )
                                $html = substr_replace( $html, 
                                    '<script src="https://www.drv.tw/inc/wd.js?s=' . $siteName . '"></script>', $pos, 0 ) ;
                        }
                    }

                    // Patch known libraries for crossOrigin
                    if( FALSE !== strpos( $requestUri, 'tdvplayersw.js') && 1317 == $fileSize ) {
                        $html = str_replace( 'fetch(request)', 
                            'fetch((new URL(event.request.url).origin===self.location.origin&&\'no-cors\'==request.mode)'
                            . '?new Request(request.url):request)', $html ) ;
                        d2w_putlog( LOG_INFO, 'PATCH forcing CORS in tdvplayersw.js' ) ; 
                    }

                    $cb = strlen( $html ) ;
                    header( 'Content-Length: ' . $cb ) ;
                    $maxAge = 43200 ;
                    header( 'Cache-Control: public, s-maxage=' . $maxAge . ', max-age=' . $maxAge ) ;
                
                    // TODO: Compress result if Accept-Encoding allows
                    header( 'Vary: Accept-Encoding', FALSE ) ; // So caches don't mix comp/uncomp data

                    if( $requestMethod != 'HEAD' ) {
                        $type = ( $bIsHtml ? 'html' : 
                                ( $bIsCss ? 'csss' :
                                ( $bIsBlob ? 'blob' : 
                                ( $bIsXmlImg ? 'xmli' : 
                                ( $bIsText ? 'text' : 'unkn' ) ) ) ) ) ;

                        d2w_putlog( LOG_INFO, 'RESP 200 COPY:' . $type . '; size=' . $fileSize 
                            . ', added=' . ( $cb - $fileSize ) ) ;
                        print $html ;
                    }

                    $bHandled = TRUE ;
                }
                else {
                    if( FALSE !== strpos( $mimeType, '/javascript' ) ) {
                        d2w_putlog( LOG_WARNING, 'RESP 403 SECU script' ) ;

                        $html = 'window.location.replace("https://www.drv.tw");' ;
                        $cb = strlen( $html ) ;
                        header( 'Cache-Control: public, s-maxage=604800, max-age=604800' ) ;
                        header( 'Content-Length: ' . $cb ) ;
                        print $html ;
                        $bHandled = TRUE ;
                    }
                    else {
                        d2w_putlog( LOG_WARNING, 'RESP 403 SECU page' ) ;
                        header( $_SERVER[ 'SERVER_PROTOCOL' ] . ' 403 Forbidden' ) ;
                        header( 'Cache-Control: public, s-maxage=604800, max-age=604800' ) ;
                        $html = file_get_contents( 'inline/403-content.html' ) ;
                        $cb = strlen( $html ) ;
                        header( 'Content-Length: ' . $cb ) ;
                        print $html ;
                        $bHandled = TRUE ;
                    }
                }
            }
        }
        // Markdown support
        else if( 'text/x-markdown' == $mimeType ) {
            $html = file_get_contents( $urlContent ) ;
            $wrapped = file_get_contents( 'inline/md_wrap.html' ) ;
            $wrapped = str_replace( '%%DRV_CONTENT%%', $html, $wrapped ) ;
            $cb = strlen( $wrapped ) ;
            header( 'Content-Type: text/html' ) ;
            header( 'Content-Length: ' . $cb ) ;
            print $wrapped ;
            $bHandled = TRUE ;
        }
        // Special handling for large files on GD that may trigger excess size confirmation 
        else if( 'gd' == $service 
            && ( 'video/mp4' == $mimeType 
                || 'video/x-m4v' == $mimeType
                || 'video/x-matroska' == $mimeType
                || 'video/x-msvideo' == $mimeType
                || 'video/avi' == $mimeType
                || 'application/x-shockwave-flash' == $mimeType
                || 'application/x-iso9660-image' == $mimeType
                || 'application/x-msdownload' == $mimeType
                || 'application/x-dosexec' == $mimeType
                || 'application/x-msi' == $mimeType
                || 'application/zip' == $mimeType
                || 'application/x-apple-diskimage' == $mimeType
                ) ) {

            $urlNetContent = gdUnscreenContent( $urlContent, $idFile ) ;

            if( FALSE !== $urlNetContent ) {
                // Not error page: forward to user
                d2w_putlog( LOG_INFO, 'RESP 302 screened forward; size=' . $fileSize ) ;
                header( 'Location: ' . $urlNetContent ) ;
                header( 'Content-Type: ' . $mimeType ) ;
                $maxAge = 300 + mt_rand( 0, 600 ) ;
                header( 'Cache-Control: public, s-maxage=' . $maxAge . ', max-age=' . $maxAge ) ;
                header( 'X-D2W-Target-Length: ' . $fileSize ) ;

                $bHandled = TRUE ;
            }
            else {
                // Most likely "too many downloads". Respond either 429 503
                d2w_putlog( LOG_INFO, 'RESP 429 busy' ) ;
                header( $_SERVER[ 'SERVER_PROTOCOL' ] . ' 429 Too Many Requests' ) ;
                print file_get_contents( 'inline/429.html' ) ;
                $bHandled = TRUE ;
            }
        }
        else if( 'gd' == $service && $bIsPostDb ) {
            $token = gdGetAccessToken( $idUser ) ;
            $bHandled = gdGetPostDb( $token, $idFile ) ;
        }
        else {
            // No need to copy, just forward (cacheable)
            d2w_putlog( LOG_INFO, 'RESP 302 forward; size=' . $fileSize ) ;
            $maxAge = ( 0 === strpos( $urlContent, "https://drive.google.com/uc?id=" ) ? 604800 : 600 + mt_rand( 0, 1200 ) ) ;
            d2w_putlog( LOG_INFO, 'MXAG ' . $maxAge ) ;

            // Google blocks cross-site requests to /uc. Get /thumbnail instead
            if( 'gd' == $service && 0 === strpos( $mimeType, 'image/' ) )
                $urlContent = str_replace( 'https://drive.google.com/uc?', 
                    'https://drive.google.com/thumbnail?sz=w1000&', $urlContent ) ;

            header( "Location: $urlContent" ) ;
            header( 'Cache-Control: public, s-maxage=' . $maxAge . ', max-age=' . $maxAge ) ;
            header( 'X-D2W-Target-Length: ' . $fileSize ) ;

            $bHandled = TRUE ;
        }

        // Something failed: just send the link without caching
        if( !$bHandled ) {
            d2w_putlog( LOG_INFO, 'RESP 302 exception forward; size=' . $fileSize ) ;
            header( "Location: $urlContent" ) ;
            header( 'Cache-Control: no-cache' ) ;
            header( 'X-D2W-Target-Length: ' . $fileSize ) ;
            $bHandled = TRUE ;
        }
    }

    return $bHandled ;
}

function setSiteInfo( $siteName, $userId, $service, $root, $removePrevious = FALSE ) {
    $ok = FALSE ;

    $db = openDb() ;
    if( $removePrevious ) {
        $bulk = new MongoDB\Driver\BulkWrite() ;
        $bulk->delete( [
            'userId'  => new MongoDB\BSON\ObjectID( $userId ),
            'service' => $service,
            'root'    => $root
        ] ) ;
        $db['localStore']->executeBulkWrite( 'wwwdrv.sites', $bulk ) ;

        for( $i = 0; $i < count( $db['remoteStores'] ); $i++ ) {
            $bulk = new MongoDB\Driver\BulkWrite() ;
            $bulk->delete( [
                'userId'  => new MongoDB\BSON\ObjectID( $userId ),
                'service' => $service,
                'root'    => $root
            ] ) ;
            $db['remoteStores'][ $i ]->executeBulkWrite( 'wwwdrv.sites', $bulk ) ;
        }
    }

    if( !$siteName ) {
        // Generate hashed name based on user ID and service
        $baseId = $userId . '.' . $service ;

        $rec = [] ;
        $salt = '' ;
        $query = new MongoDB\Driver\Query( [ 'site' => $siteName ] ) ;
        do {
            $siteName = strtolower( 
                preg_replace( '/\+|\//', 'z', str_replace( '=', '', 
                base64_encode( md5( $baseId . $salt, TRUE ) ) ) ) ) ;
            $salt = (int)$salt + 1 ;

            $recs = $db['main']->executeQuery( 'wwwdrv.sites', $query )->toArray() ;
        }
        while( count( $rec ) > 0 ) ;
    }

    $bulk = new MongoDB\Driver\BulkWrite() ;
    $bulk->update( [
        'site'    => $siteName
    ], [ '$set' => [
        'userId'         => new MongoDB\BSON\ObjectID( $userId ),
        'service'        => $service,
        'root'           => $root
    ] ], [
        'upsert'         => TRUE
    ] ) ;

    try {
        $writeResult = $db['localStore']->executeBulkWrite( 'wwwdrv.sites', $bulk ) ;
        $ok = ( NULL !== $writeResult ) ;

        for( $i = 0; $i < count( $db['remoteStores'] ); $i++ ) {
            $bulk = new MongoDB\Driver\BulkWrite() ;
            $bulk->update( [
                'site'    => $siteName
            ], [ '$set' => [
                'userId'         => new MongoDB\BSON\ObjectID( $userId ),
                'service'        => $service,
                'root'           => $root
            ] ], [
                'upsert'         => TRUE
            ] ) ;
            $db['remoteStores'][ $i ]->executeBulkWrite( 'wwwdrv.sites', $bulk ) ;
        }
    }
    catch( MongoDB\Driver\Exception\Exception $e ) {
        d2w_putlog( LOG_CRIT, 'DB exception: ' . $e->getMessage() ) ;
    }
    if( !$ok )
        d2w_putlog( LOG_CRIT, 'DB set site info failed for ' . $siteName ) ;

    return $ok ;
}

function getSiteInfo( $siteName ) {
    $result = FALSE ;

    if( $siteName ) {
        $db = openDb() ;
        $filter = [ 'site' => $siteName ] ;
        $options = [
            'projection' => [
                'userId'          => 1,
                'service'         => 1,
                'root'            => 1,
                'bAuthenticated'  => 1
            ],
            'limit' => 1
        ] ;
        $query = new MongoDB\Driver\Query( $filter, $options ) ;
        $recs = [] ;
        try {
            $recs = $db['main']->executeQuery( 'wwwdrv.sites', $query )->toArray() ;
        }
        catch( MongoDB\Driver\Exception\Exception $e ) {
            d2w_putlog( LOG_CRIT, 'DB get site info failed for ' . $siteName ) ;
        }
        if( count( $recs ) > 0 )
            $result = $recs[ 0 ] ;
    }
    return $result ;
}

function setSiteAuthenticate( $siteName, $bAuthenticated ) {
    $ok = FALSE ;

    if( $siteName ) {
        $db = openDb() ;
        $bulk = new MongoDB\Driver\BulkWrite() ;
        $bulk->update( [
            'site'    => $siteName
        ], [ '$set' => [
            'bAuthenticated' => $bAuthenticated,
        ] ] ) ;
    
        try {
            $writeResult = $db['localStore']->executeBulkWrite( 'wwwdrv.sites', $bulk ) ;
            $ok = ( NULL !== $writeResult ) ;
    
            for( $i = 0; $i < count( $db['remoteStores'] ); $i++ ) {
                $bulk = new MongoDB\Driver\BulkWrite() ;
                $bulk->update( [
                    'site'    => $siteName
                ], [ '$set' => [
                    'bAuthenticated' => $bAuthenticated,
                ] ] ) ;
                $db['remoteStores'][ $i ]->executeBulkWrite( 'wwwdrv.sites', $bulk ) ;
            }
        }
        catch( MongoDB\Driver\Exception\Exception $e ) {
            d2w_putlog( LOG_CRIT, 'DB exception: ' . $e->getMessage() ) ;
        }
        if( !$ok )
            d2w_putlog( LOG_CRIT, 'DB set site bAuthenticate failed for ' . $siteName ) ;    
    }

    return $ok ;
}

/**
 * Get site name from user ID and service
 * @param string $userId
 * @param string $service ("gd" or "od")
 * @param string $root
 * @return string
 */
function getSiteName( $userId, $service, $root = '/' ) {
    $result = FALSE ;

    if( $userId && $service ) {
        $db = openDb() ;
        $filter = [ 
            'userId'  => new MongoDB\BSON\ObjectID( $userId ),
            'service' => $service,
            'root'    => $root
        ] ;
        $options = [
            'projection' => [ 'site' => 1 ],
            'sort' => [ '_id' => -1 ],
            'limit' => 1
        ] ;
        $query = new MongoDB\Driver\Query( $filter, $options ) ;
        $recs = $db['main']->executeQuery( 'wwwdrv.sites', $query )->toArray() ;
        if( count( $recs ) > 0 )
            $result = $recs[ 0 ]->site ;
    }
    return $result ;
}



function setSiteAuthCode( $siteName, $authCode, $email ) {
    $ok = FALSE ;

    $mongoNow = new MongoDB\BSON\UTCDateTime ;

    if( $siteName ) {
        try {
            $db = openDb() ;
            $bulk = new MongoDB\Driver\BulkWrite() ;
            $bulk->update( [
                'site'    => $siteName
            ], [ '$set' => [
                'code' => $authCode,
                'email' => $email,
                'ts' => $mongoNow
            ] ], [
                'upsert' => TRUE
            ] ) ;
        
            $writeResult = $db['localStore']->executeBulkWrite( 'wwwdrv.authcode', $bulk ) ;
            $ok = ( NULL !== $writeResult ) ;
    
            for( $i = 0; $i < count( $db['remoteStores'] ); $i++ ) {
                $bulk = new MongoDB\Driver\BulkWrite() ;
                $bulk->update( [
                    'site'    => $siteName
                ], [ '$set' => [
                    'code' => $authCode,
                    'email' => $email,
                    'ts' => $mongoNow
                ] ], [
                    'upsert' => TRUE
                ] ) ;
                $db['remoteStores'][ $i ]->executeBulkWrite( 'wwwdrv.authcode', $bulk ) ;
            }
        }
        catch( MongoDB\Driver\Exception\Exception $e ) {
            d2w_putlog( LOG_CRIT, 'DB exception: ' . $e->getMessage() ) ;
        }
        if( !$ok )
            d2w_putlog( LOG_CRIT, 'DB set site auth code failed for ' . $siteName ) ;    
    }

    return $ok ;
}

function getLastAuthCodeTimestamp( $siteName ) {
    $tsLastSent = NULL ;

    if( $siteName ) {
        $db = openDb() ;
        $filter = [ 
            'site' => $siteName,
        ] ;
        $options = [
            'projection' => [ 'ts' => 1 ],
            'sort' => [ '_id' => -1 ],
            'limit' => 1
        ] ;
        $query = new MongoDB\Driver\Query( $filter, $options ) ;
        $recs = $db['main']->executeQuery( 'wwwdrv.authcode', $query )->toArray() ;
        if( count( $recs ) > 0 )
            $tsLastSent = $recs[ 0 ]->ts->toDateTime()->getTimestamp() ;
    }
    return $tsLastSent ;
}

function checkSiteAuthCode( $siteName, $authCode ) {
    $checked = FALSE ;

    if( $siteName && $authCode ) {
        $db = openDb() ;
        $filter = [ 
            'site' => $siteName,
            'code' => $authCode
        ] ;
        $options = [
            'projection' => [ 'ts' => 1 ],
            'sort' => [ '_id' => -1 ],
            'limit' => 1
        ] ;
        $query = new MongoDB\Driver\Query( $filter, $options ) ;
        $recs = $db['main']->executeQuery( 'wwwdrv.authcode', $query )->toArray() ;
        if( count( $recs ) > 0 ) {
            $tsSent = $recs[ 0 ]->ts->toDateTime()->getTimestamp() ;
            $checked = ( ( time() - $tsSent ) < 15 * 60 ) ;
        }
    }
    return $checked ;
}

function forwardDirectorySlash() {
    global $requestUri ;

    header( 'Location: ' 
        . preg_replace( '/^([^\\?]*)(\\?.*)?/', '$1/$2', $requestUri ), TRUE, 301 ) ;
    d2w_putlog( LOG_INFO, 'RESP 301 DirectorySlash' ) ;

    return TRUE ;
}

function getLog() {
    $ok = FALSE ;

    $cLines = isset( $_GET[ 'l' ] ) ? intval( $_GET[ 'l' ] ) : 80 ;
    $cursor = isset( $_GET[ 'r' ] ) ? intval( $_GET[ 'r' ] ) : -1 ;
    $filter = isset( $_GET[ 'f' ] ) ? $_GET[ 'f' ] : FALSE ;
    
    $logFilePath = '/var/log/d2w/user.log' ;
    
    $fpLog = fopen( $logFilePath, 'r' ) ;
    
    if( $fpLog ) {
        $stat = fstat( $fpLog ) ;
        $cbLogFile = $stat[ 'size' ] ;
    
        $start = $cursor ;
        if( $start < 0 || $start > $cbLogFile ) {
            $start = max( 0, $cbLogFile - $cLines * 128 ) ; // Roughly 128 bytes/line 
        }
    
        fseek( $fpLog, $start ) ;
    
        $range = fread( $fpLog, min( $cbLogFile - $start, 8 * 1024 * 1024 ) ) ;
    
        if( $cursor < 0 ) {
            // No cursor given, so skip first line fragment
            $posLine = strpos( $range, "\n" ) ;
            if( FALSE !== $posLine ) {
                $range = substr( $range, $posLine + 1 ) ;
                $start += $posLine + 1 ;
            }
        }
    
        $posLastLine = -1 ;
        for( $iLine = 0; $iLine < $cLines; $iLine++ ) {
            $posNextLine = strpos( $range, "\n", $posLastLine + 1 ) ;
            if( FALSE !== $posNextLine )
                $posLastLine = $posNextLine ;
            else
                break ;
        }
    
        $range = substr( $range, 0, $posLastLine + 1 ) ;
        $nextCursor = $start + strlen( $range ) ;

        if( $filter ) {
            $lines = explode( "\n", $range ) ;
            $matches = preg_grep( '/' . preg_quote( $filter, '/' ) . '/', $lines ) ;
            $range = implode( "\n", $matches ) ;
        }
    
        $responseData = "$start,$nextCursor,$cbLogFile\n" . $range ;
    
        $cbResponse = strlen( $responseData ) ;
    
        header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' ) ;
        header( 'Pragma: no-cache' ) ;
        header( 'Content-Type: text/plain' ) ;
        header( 'Content-Length: ' . $cbResponse ) ;
        echo $responseData ;

        $ok = TRUE ;
    }
    
    return $ok ;
}

/**
 * addAbuseReport
 * 
 * @param string $apiUser required
 * @param string $params['url'] required, "$URL" OR "$DOMAIN"
 * @param string $params['attack_type'] required, "$ATTACK_TYPE"
 * @param string $params['description'] "This attack targets $BRAND, more information can be found at $INCIDENT_REPORT_LINK"
 * @param string $params['date'] "$DATE"
 * @param string $params['target_brand'] "$BRAND"
 * @param string $params['screenshot_url'] "$SCREENSHOT_URL"
 * 
 * @return string reportId if added
 */
function addAbuseReport( $apiUser, $params ) {

    $reportId = NULL ;

    $db = openDb() ;

    $bulk = new MongoDB\Driver\BulkWrite ;
    $entry = array(
        '_id' => new MongoDB\BSON\ObjectId(),
        'url' => $params['url'] 
    ) ;
    isset($params['attack_type']) ?? $entry['attackType'] = $params['attack_type'] ;
    isset($params['decription']) ?? $entry['description'] = $params['description'] ;
    isset($params['date']) ?? $entry['date'] = $params['date'] ;
    isset($params['target_brand']) ?? $entry['targetBrand'] = $params['target_brand'] ;
    isset($params['screenshot_url']) ?? $entry['screenshotUrl'] = $params['screenshot_url'] ;
    $entry['apiUser'] = $apiUser ;
    $entry['status'] = 'new' ;
    $bulk->insert( $entry ) ;

    try {
        $writeResult = $db['localStore']->executeBulkWrite( 'wwwdrv.abuses', $bulk ) ;
        d2w_putlog( LOG_INFO, 'DB upserted #: ' . $writeResult->getUpsertedCount() ) ;
        if( NULL !== $writeResult )
            $reportId = (string)$entry['_id'] ;

        for( $i = 0; $i < count( $db['remoteStores'] ); $i++ ) {
            $bulk = new MongoDB\Driver\BulkWrite() ;
            $bulk->insert( $entry ) ;
            $db['remoteStores'][ $i ]->executeBulkWrite( 'wwwdrv.abuses', $bulk ) ;
        }
    }
    catch( MongoDB\Driver\Exception\Exception $e ) {
        d2w_putlog( LOG_CRIT, 'DB exception: ' . $e->getMessage() ) ;
    }
    if( !$reportId )
        d2w_putlog( LOG_CRIT, 'DB addAbuseReport failed' ) ;

    return $reportId ;
}

?>
