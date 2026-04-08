'use strict' ;
const querystring = require( 'querystring' ) ;

exports.handler = (event, context, callback) => {
    const request = event.Records[0].cf.request ;

    const params = querystring.parse( request.querystring ) ;

    if( params[ 'ur' ] ){
        const match = params[ 'ur' ].match( /^([^/]*)(\/.*)$/ ) ;
        const opfHost = match[ 1 ] ;
        const opfUri = match[ 2 ] ;
    
        request.uri = opfUri ;
        request.headers[ 'host' ] = [{ 
            key: 'Host', 
            value: opfHost
        }] ;
        request.origin = {
            "custom": {
                "protocol": "https",
                "port": 443,
                "domainName": opfHost,
                "path": "",
                "sslProtocols": [
                    "SSLv3",
                    "TLSv1",
                    "TLSv1.1",
                    "TLSv1.2"
                ],
                "keepaliveTimeout": 5,
                "readTimeout": 60
            }
        } ;
        console.log( 'OPF Origin', JSON.stringify( request ) ) ;    
    }
    
    callback( null, request ) ;
}