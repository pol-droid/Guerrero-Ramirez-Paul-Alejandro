'use strict';

function setCorsHeaders( request, response ) {
    response.headers[ 'vary' ] = [{
        key: 'Vary', value: 'Origin'
    }] ;
    response.headers[ 'access-control-allow-origin' ] = [{
        key: 'Access-Control-Allow-Origin', 
        value: request.headers[ 'origin' ] ? request.headers[ 'origin' ][ 0 ].value : '*'
    }] ;
    response.headers[ 'access-control-allow-credentials' ] = [{
        key: 'Access-Control-Allow-Credentials', value: 'false'
    }] ;
    response.headers[ 'access-control-allow-headers' ] = [{
        key: 'Access-Control-Allow-Headers', value: '*'
    }] ;
    response.headers[ 'access-control-expose-headers' ] = [{
        key: 'Access-Control-Expose-Headers', value: '*'
    }] ;
    response.headers[ 'access-control-allow-methods' ] = [{
        key: 'Access-Control-Allow-Methods', value: 'GET,HEAD'
    }] ;
    response.headers[ 'access-control-max-age' ] = [{
        key: 'Access-Control-Max-Age', value: '15552000'
    }] ;
}

exports.handler = (event, context, callback) => {
    const response = event.Records[0].cf.response ;
    const request = event.Records[0].cf.request ;

    if( '200' == response.status ) {
        response.headers[ 'cache-control' ] = [{
            key: 'Cache-Control', value: 'public, s-maxage=15552000, max-age=15552000'
        }] ;

        delete response.headers[ 'content-disposition' ] ;
        delete response.headers[ 'expires' ] ;

        if( request.headers[ 'accept' ] && request.headers[ 'accept' ][ 0 ].value.includes( 'image/' ) 
            && 'text/xml' === response.headers[ 'content-type' ][ 0 ].value ) 
            response.headers[ 'content-type' ] = [{
                key: 'Content-Type', value: 'image/svg+xml'
            }] ;

        setCorsHeaders( request, response ) ;
    }
    else if( request.headers[ 'referer' ] 
        && (
            ( '401' == response.status
                && response.headers[ 'www-authenticate' ][ 0 ].value.includes( 'Bearer' )
                && response.headers[ 'www-authenticate' ][ 0 ].value.includes( 'realm="https://accounts.google.com/"' )
                && response.headers[ 'www-authenticate' ][ 0 ].value.includes( 'error=invalid_token' ) ) 
            ||
                '403' == response.status
        ) ) {

        response.status = '302' ;
        response.statusDescription = 'Found' ;

        response.headers[ 'location' ] = [{
            key: 'Location',
            value: request.headers[ 'referer' ][ 0 ].value
        }] ;
        response.headers[ 'cache-control' ] = [{
            key: 'Cache-Control',
            value: 'no-store, stale-if-error=0' // Avoid caching infinite loop of failures
        }] ;

        delete response.headers[ 'content-type' ] ;
        delete response.headers[ 'content-encoding' ] ;

        setCorsHeaders( request, response ) ;
    }

    console.log( 'Response', JSON.stringify( response ) ) ;
    
    callback( null, response ) ;
} ;