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
    const request = event.Records[0].cf.request ;
    const response = event.Records[0].cf.response ;

    if( '200' == response.status ) {
        response.headers[ 'cache-control' ] = [{
            key: 'Cache-Control', value: 'public, s-maxage=15552000, max-age=15552000'
        }] ;
        response.headers[ 'vary' ] = [{
            key: 'Vary', value: 'Origin'
        }] ;
        
        delete response.headers[ 'expires' ] ;
        delete response.headers[ 'content-disposition' ] ;
        delete response.headers[ 'content-security-policy' ] ;
        delete response.headers[ 'access-control-allow-origin' ] ;
        delete response.headers[ 'access-control-allow-methods' ] ;
        delete response.headers[ 'access-control-allow-headers' ] ;
        delete response.headers[ 'access-control-expose-headers' ] ;
        delete response.headers[ 'access-control-max-age' ] ;

        setCorsHeaders( request, response ) ;
    }
    console.log( 'OPF Response', JSON.stringify( response ) ) ;
    
    callback( null, response ) ;
} ;