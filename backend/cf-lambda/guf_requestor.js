'use strict' ;
const querystring = require( 'querystring' ) ;

exports.handler = (event, context, callback) => {
    const request = event.Records[0].cf.request ;

    const uri = request.uri ;
    const params = querystring.parse( request.querystring ) ;
    const match = uri.match( /^\/_guf\/(.*)$/ ) ;

    if( match ) {
        const idFile = match[ 1 ] ;

        if( !request.headers[ 'origin' ] ) {
            const response = {
                status: '302',
                statusDescription: 'Found',
                headers: {
                    'vary': [{
                        key: 'Vary',
                        value: 'Origin'
                    }],
                    'location': [{
                        key: 'Location',
                        value: 'https://drive.google.com/uc?id=' + idFile,
                    }],
                },
            };
            callback( null, response ) ;
            return ;
        }
        else {
            // Referer tracks original request URI w/o querystring for responder to fall back in case of 403
            request.headers[ 'referer' ] = [{ 
                key: 'Referer', 
                value: ( params.ra 
                    ? 'https://cdn-of.drv.tw' + request.uri
                    : 'https://drive.google.com/uc?id=' + idFile )
            }] ;
            request.uri = `/drive/v3/files/${idFile}` ;
            request.querystring = "alt=media" ;
            request.headers[ 'host' ] = [{ 
                key: 'Host', 
                value: 'www.googleapis.com'
            }] ;
            request.origin = {
                "custom": {
                    "protocol": "https",
                    "port": 443,
                    "domainName": "www.googleapis.com",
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
        
            if( params.ra ) {
                const token = params.ra.split('').reverse().join('') ;
        
                request.origin.custom.customHeaders = {
                    "authorization": [{
                        "key": "Authorization",
                        "value": "Bearer " + token
                    }]
                } ;
            }
            else {
                request.querystring = "alt=media&key=" + process.env.GOOGLE_API_KEY ;
            }    
        }
    }
    console.log( 'Request', JSON.stringify( request ) ) ;

    callback( null, request ) ;
}